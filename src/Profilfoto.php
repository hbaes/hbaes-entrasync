<?php
/**
 * Profilfoto aus Entra ID als WordPress-Profilbild (Avatar).
 *
 * @package HbaesEntraSync
 */

namespace Hbaes\EntraSync;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lädt Fotos nur bei geändertem ETag, speichert sie verkleinert unter uploads/hbaes-entrasync/fotos/
 * (Dateiname mit Zufallsteil) und liefert sie über pre_get_avatar_data aus.
 */
final class Profilfoto {

	/** Dateipfad relativ zum Upload-Basisordner. */
	public const META_DATEI = 'hbaes_entrasync_foto';

	/** ETag des übernommenen Fotos. */
	public const META_ETAG = 'hbaes_entrasync_foto_etag';

	/** Zeitpunkt (Unix-Zeit) der letzten Foto-Prüfung bei Graph. */
	public const META_GEPRUEFT = 'hbaes_entrasync_foto_geprueft';

	/** Ordner relativ zum Upload-Basisordner. */
	public const ORDNER = 'hbaes-entrasync/fotos';

	/** Kantenlänge des gespeicherten Fotos in Pixeln (quadratisch zugeschnitten). */
	public const GROESSE = 256;

	/** Erlaubte Bildtypen => Dateiendung. */
	private const TYPEN = array(
		IMAGETYPE_JPEG => 'jpg',
		IMAGETYPE_PNG  => 'png',
		IMAGETYPE_GIF  => 'gif',
		IMAGETYPE_WEBP => 'webp',
	);

	/**
	 * Konstruktor.
	 *
	 * @param Einstellungen $einstellungen Einstellungen.
	 * @param GraphClient   $graph         Graph-Client.
	 */
	public function __construct(
		private readonly Einstellungen $einstellungen,
		private readonly GraphClient $graph
	) {
	}

	/**
	 * Registriert Avatar-Filter und Aufräumen beim Löschen eines Benutzers.
	 *
	 * @return void
	 */
	public function registrieren(): void {
		add_filter( 'pre_get_avatar_data', array( $this, 'avatar_daten' ), 10, 2 );
		add_action( 'delete_user', array( $this, 'loeschen' ) );
	}

	/**
	 * Gleicht das Foto ab: neu laden bei geändertem ETag, entfernen wenn es in Entra ID keines mehr gibt.
	 *
	 * @param int    $benutzer_id Benutzer-ID.
	 * @param string $objekt_id   Objekt-ID in Entra ID.
	 * @param bool   $probelauf   Nichts ändern (der ETag wird trotzdem abgefragt).
	 * @return bool Ob sich etwas geändert hat (bzw. ändern würde).
	 * @throws GraphFehler       Bei Fehlern der Graph-Abfrage.
	 * @throws \RuntimeException Wenn das Foto kein gültiges Bild ist oder nicht gespeichert werden kann.
	 */
	public function aktualisieren( int $benutzer_id, string $objekt_id, bool $probelauf ): bool {
		$datei = $this->datei( $benutzer_id );

		// Nur alle foto_intervall_stunden bei Graph nachfragen (0 = bei jedem Lauf). Fehlt die Datei, sofort prüfen.
		$intervall = $this->intervall();
		$geprueft  = (int) get_user_meta( $benutzer_id, self::META_GEPRUEFT, true );
		if ( $intervall > 0 && $geprueft > 0 && time() - $geprueft < $intervall && ( '' === $datei || file_exists( $this->pfad( $datei ) ) ) ) {
			return false;
		}

		$etag      = $this->graph->foto_etag( $objekt_id );
		$geaendert = $this->etag_anwenden( $benutzer_id, $objekt_id, $etag, $datei, $probelauf );
		if ( ! $probelauf ) {
			update_user_meta( $benutzer_id, self::META_GEPRUEFT, time() );
		}
		return $geaendert;
	}

	/**
	 * Prüfintervall in Sekunden.
	 *
	 * @return int
	 */
	public function intervall(): int {
		$sekunden = (int) $this->einstellungen->wert( 'foto_intervall_stunden' ) * HOUR_IN_SECONDS;

		/**
		 * Filtert, wie lange nach einer Foto-Prüfung nicht erneut bei Graph nachgefragt wird.
		 *
		 * @param int $sekunden Sekunden (0 = bei jedem Lauf).
		 */
		return max( 0, (int) apply_filters( 'hbaes_entrasync_foto_intervall', $sekunden ) );
	}

	/**
	 * Lädt, ersetzt oder löscht das Foto je nach ETag.
	 *
	 * @param int         $benutzer_id Benutzer-ID.
	 * @param string      $objekt_id   Objekt-ID.
	 * @param string|null $etag        ETag aus Graph, null = kein Foto.
	 * @param string      $datei       Gespeicherte Datei (relativ).
	 * @param bool        $probelauf   Nichts ändern.
	 * @return bool Ob sich etwas geändert hat (bzw. ändern würde).
	 * @throws GraphFehler       Wenn das Foto nicht geladen werden kann.
	 * @throws \RuntimeException Wenn das Foto nicht gespeichert werden kann.
	 */
	private function etag_anwenden( int $benutzer_id, string $objekt_id, ?string $etag, string $datei, bool $probelauf ): bool {
		if ( null === $etag ) {
			if ( '' === $datei ) {
				return false;
			}
			if ( ! $probelauf ) {
				$this->loeschen( $benutzer_id );
			}
			return true;
		}

		$alter_etag = (string) get_user_meta( $benutzer_id, self::META_ETAG, true );
		if ( '' !== $datei && $alter_etag === $etag && file_exists( $this->pfad( $datei ) ) ) {
			return false;
		}
		if ( ! $probelauf ) {
			$this->speichern( $benutzer_id, $this->graph->foto_laden( $objekt_id ), $etag );
		}
		return true;
	}

	/**
	 * Filter pre_get_avatar_data: setzt die URL des übernommenen Fotos.
	 *
	 * @param array<string, mixed> $args        Avatar-Argumente.
	 * @param mixed                $id_or_email Benutzer-ID, E-Mail, WP_User, WP_Post oder WP_Comment.
	 * @return array<string, mixed>
	 */
	public function avatar_daten( $args, $id_or_email ) {
		if ( ! is_array( $args ) || ! $this->einstellungen->wert( 'profilfoto_uebernehmen' ) ) {
			return $args;
		}
		$benutzer_id = self::benutzer_id( $id_or_email );
		$datei       = $benutzer_id ? $this->datei( $benutzer_id ) : '';
		if ( '' === $datei ) {
			return $args;
		}
		$args['url']          = trailingslashit( wp_get_upload_dir()['baseurl'] ) . $datei;
		$args['found_avatar'] = true;
		return $args;
	}

	/**
	 * Entfernt Datei und Metas eines Benutzers (auch Action delete_user).
	 *
	 * @param int $benutzer_id Benutzer-ID.
	 * @return void
	 */
	public function loeschen( $benutzer_id ): void {
		$benutzer_id = (int) $benutzer_id;
		$datei       = $this->datei( $benutzer_id );
		if ( '' !== $datei ) {
			wp_delete_file( $this->pfad( $datei ) );
		}
		delete_user_meta( $benutzer_id, self::META_DATEI );
		delete_user_meta( $benutzer_id, self::META_ETAG );
	}

	/**
	 * Entfernt den ganzen Fotoordner (Deinstallation).
	 *
	 * @return void
	 */
	public function ordner_loeschen(): void {
		$ordner = $this->pfad( self::ORDNER );
		foreach ( (array) glob( $ordner . '/*' ) as $datei ) {
			wp_delete_file( (string) $datei );
		}
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- leere Ordner, kein WP_Filesystem nötig.
		@rmdir( $ordner ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		@rmdir( dirname( $ordner ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		// phpcs:enable
	}

	/**
	 * Gespeicherter Dateipfad (relativ zum Upload-Basisordner), '' wenn keiner.
	 *
	 * @param int $benutzer_id Benutzer-ID.
	 * @return string
	 */
	public function datei( int $benutzer_id ): string {
		return (string) get_user_meta( $benutzer_id, self::META_DATEI, true );
	}

	/**
	 * Absoluter Pfad zu einem Pfad relativ zum Upload-Basisordner.
	 *
	 * @param string $relativ Relativer Pfad.
	 * @return string
	 */
	public function pfad( string $relativ ): string {
		return trailingslashit( wp_get_upload_dir()['basedir'] ) . $relativ;
	}

	/**
	 * Prüft, verkleinert und speichert das Foto, löscht das vorherige.
	 *
	 * @param int    $benutzer_id Benutzer-ID.
	 * @param string $daten       Bilddaten.
	 * @param string $etag        ETag aus Graph.
	 * @return void
	 * @throws \RuntimeException Bei ungültigem Bild oder Schreibfehler.
	 */
	private function speichern( int $benutzer_id, string $daten, string $etag ): void {
		$info = '' !== $daten ? getimagesizefromstring( $daten ) : false;
		if ( ! $info || ! isset( self::TYPEN[ $info[2] ] ) ) {
			throw new \RuntimeException( 'Profilfoto ist kein gültiges Bild (JPEG, PNG, GIF, WebP).' );
		}

		$ordner = $this->pfad( self::ORDNER );
		if ( ! wp_mkdir_p( $ordner ) ) {
			throw new \RuntimeException( 'Fotoordner kann nicht angelegt werden.' );
		}
		if ( ! file_exists( $ordner . '/index.php' ) ) {
			// Verzeichnisauflistung verhindern.
			file_put_contents( $ordner . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		// Zufallsteil im Namen: Die URL ist öffentlich, soll aber nicht über die Benutzer-ID erratbar sein.
		$name = $benutzer_id . '-' . wp_generate_password( 20, false ) . '.' . self::TYPEN[ $info[2] ];
		$pfad = $ordner . '/' . $name;
		if ( false === file_put_contents( $pfad, $daten ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			throw new \RuntimeException( 'Profilfoto kann nicht gespeichert werden.' );
		}

		// Verkleinern und quadratisch zuschneiden. Scheitert der Editor, bleibt das Original.
		// Das Ausgabeformat kann per Filter image_editor_output_format abweichen (z. B. JPEG → AVIF/WebP durch
		// webp-uploads). Dann gilt die vom Editor geschriebene Datei, das Original wird gelöscht.
		$editor = wp_get_image_editor( $pfad );
		if ( ! is_wp_error( $editor ) && ! is_wp_error( $editor->resize( self::GROESSE, self::GROESSE, true ) ) ) {
			$gespeichert = $editor->save( $pfad );
			if ( is_array( $gespeichert ) && ! empty( $gespeichert['path'] ) && wp_normalize_path( $gespeichert['path'] ) !== wp_normalize_path( $pfad ) ) {
				wp_delete_file( $pfad );
				$name = wp_basename( $gespeichert['path'] );
			}
		}

		$alt = $this->datei( $benutzer_id );
		if ( '' !== $alt ) {
			wp_delete_file( $this->pfad( $alt ) );
		}
		update_user_meta( $benutzer_id, self::META_DATEI, self::ORDNER . '/' . $name );
		update_user_meta( $benutzer_id, self::META_ETAG, $etag );
	}

	/**
	 * Benutzer-ID aus den Varianten, die get_avatar() akzeptiert.
	 *
	 * @param mixed $id_or_email Benutzer-ID, E-Mail, WP_User, WP_Post oder WP_Comment.
	 * @return int 0 wenn kein Benutzer.
	 */
	private static function benutzer_id( $id_or_email ): int {
		if ( is_numeric( $id_or_email ) ) {
			return (int) $id_or_email;
		}
		if ( $id_or_email instanceof \WP_User ) {
			return $id_or_email->ID;
		}
		if ( $id_or_email instanceof \WP_Post ) {
			return (int) $id_or_email->post_author;
		}
		if ( $id_or_email instanceof \WP_Comment ) {
			if ( (int) $id_or_email->user_id > 0 ) {
				return (int) $id_or_email->user_id;
			}
			$id_or_email = $id_or_email->comment_author_email;
		}
		if ( is_string( $id_or_email ) && is_email( $id_or_email ) ) {
			$benutzer = get_user_by( 'email', $id_or_email );
			return $benutzer ? $benutzer->ID : 0;
		}
		return 0;
	}
}
