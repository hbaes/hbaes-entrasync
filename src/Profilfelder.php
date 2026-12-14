<?php
/**
 * Zusätzliche Profilfelder aus Entra ID (Telefon, Position, Abteilung, Adresse, Manager).
 *
 * @package HbaesAzureSync
 */

namespace Hbaes\AzureSync;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Speichert die Felder als Benutzer-Metas (hbaes_azuresync_<feld>) und zeigt sie schreibgeschützt im Benutzerprofil.
 */
final class Profilfelder {

	/** Präfix der Meta-Schlüssel. */
	public const PRAEFIX = 'hbaes_azuresync_';

	/** Feld im normalisierten Eintrag (GraphClient::normalisieren()) => Bezeichnung. */
	public const FELDER = array(
		'position'          => 'Position',
		'abteilung'         => 'Abteilung',
		'telefon'           => 'Telefon',
		'mobiltelefon'      => 'Mobiltelefon',
		'strasse'           => 'Straße',
		'plz'               => 'PLZ',
		'ort'               => 'Ort',
		'bundesland'        => 'Bundesland',
		'land'              => 'Land',
		'manager_objekt_id' => 'Manager (Objekt-ID)',
		'manager_name'      => 'Manager',
	);

	/**
	 * Meta-Schlüssel eines Felds.
	 *
	 * @param string $feld Schlüssel aus FELDER.
	 * @return string
	 */
	public static function meta_schluessel( string $feld ): string {
		return self::PRAEFIX . $feld;
	}

	/**
	 * Ein gespeicherter Wert ('' wenn leer).
	 *
	 * @param int    $benutzer_id Benutzer-ID.
	 * @param string $feld        Schlüssel aus FELDER.
	 * @return string
	 */
	public static function wert( int $benutzer_id, string $feld ): string {
		return (string) get_user_meta( $benutzer_id, self::meta_schluessel( $feld ), true );
	}

	/**
	 * Registriert die Anzeige im Benutzerprofil (nur Backend).
	 *
	 * @return void
	 */
	public function registrieren(): void {
		add_action( 'show_user_profile', array( $this, 'anzeigen' ) );
		add_action( 'edit_user_profile', array( $this, 'anzeigen' ) );
	}

	/**
	 * Übernimmt die Felder. Leere Werte in Entra ID löschen das Meta.
	 *
	 * @param int                  $benutzer_id Benutzer-ID.
	 * @param array<string, mixed> $eintrag     Normalisierter Eintrag.
	 * @param bool                 $probelauf   Nichts ändern.
	 * @return bool Ob sich etwas geändert hat (bzw. ändern würde).
	 */
	public function aktualisieren( int $benutzer_id, array $eintrag, bool $probelauf ): bool {
		$geaendert = false;
		foreach ( array_keys( self::FELDER ) as $feld ) {
			$soll = sanitize_text_field( (string) ( $eintrag[ $feld ] ?? '' ) );
			if ( self::wert( $benutzer_id, $feld ) === $soll ) {
				continue;
			}
			$geaendert = true;
			if ( $probelauf ) {
				continue;
			}
			if ( '' === $soll ) {
				delete_user_meta( $benutzer_id, self::meta_schluessel( $feld ) );
			} else {
				update_user_meta( $benutzer_id, self::meta_schluessel( $feld ), $soll );
			}
		}
		return $geaendert;
	}

	/**
	 * Entfernt alle Felder eines Benutzers.
	 *
	 * @param int $benutzer_id Benutzer-ID.
	 * @return void
	 */
	public function loeschen( int $benutzer_id ): void {
		foreach ( array_keys( self::FELDER ) as $feld ) {
			delete_user_meta( $benutzer_id, self::meta_schluessel( $feld ) );
		}
	}

	/**
	 * Der WordPress-Benutzer zu einer Entra-Objekt-ID (z. B. des Managers).
	 *
	 * @param string $objekt_id Objekt-ID.
	 * @return \WP_User|null
	 */
	public static function benutzer_zu_objekt_id( string $objekt_id ): ?\WP_User {
		if ( '' === $objekt_id ) {
			return null;
		}
		$treffer = get_users(
			array(
				'meta_key'   => Synchronisierung::META_OBJEKT_ID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $objekt_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'number'     => 1,
			)
		);
		return $treffer[0] ?? null;
	}

	/**
	 * Abschnitt „Microsoft Entra ID“ im Benutzerprofil (schreibgeschützt).
	 *
	 * @param \WP_User $benutzer Angezeigter Benutzer.
	 * @return void
	 */
	public function anzeigen( \WP_User $benutzer ): void {
		if ( '' === (string) get_user_meta( $benutzer->ID, Synchronisierung::META_OBJEKT_ID, true ) ) {
			return;
		}
		$w       = static fn( string $feld ): string => self::wert( $benutzer->ID, $feld );
		$ort     = trim( $w( 'plz' ) . ' ' . $w( 'ort' ) );
		$adresse = implode( ', ', array_filter( array( $w( 'strasse' ), $ort, $w( 'bundesland' ), $w( 'land' ) ) ) );
		$zeilen  = array(
			__( 'Position', 'hbaes-azuresync' )     => esc_html( $w( 'position' ) ),
			__( 'Abteilung', 'hbaes-azuresync' )    => esc_html( $w( 'abteilung' ) ),
			__( 'Telefon', 'hbaes-azuresync' )      => esc_html( $w( 'telefon' ) ),
			__( 'Mobiltelefon', 'hbaes-azuresync' ) => esc_html( $w( 'mobiltelefon' ) ),
			__( 'Adresse', 'hbaes-azuresync' )      => esc_html( $adresse ),
			__( 'Manager', 'hbaes-azuresync' )      => $this->manager_html( $w( 'manager_objekt_id' ), $w( 'manager_name' ) ),
		);
		?>
		<h2><?php esc_html_e( 'Microsoft Entra ID', 'hbaes-azuresync' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Diese Angaben werden aus Microsoft Entra ID übernommen und beim nächsten Abgleich überschrieben.', 'hbaes-azuresync' ); ?></p>
		<table class="form-table" role="presentation">
			<?php foreach ( $zeilen as $bezeichnung => $html ) : ?>
				<tr>
					<th scope="row"><?php echo esc_html( $bezeichnung ); ?></th>
					<td><?php echo '' !== $html ? $html : '–'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- oben escaped. ?></td>
				</tr>
			<?php endforeach; ?>
		</table>
		<?php
	}

	/**
	 * Manager als Text, mit Link auf sein Profil, wenn er ein WordPress-Konto hat und der Betrachter es bearbeiten darf.
	 *
	 * @param string $objekt_id Objekt-ID des Managers.
	 * @param string $name      Anzeigename aus Entra ID.
	 * @return string Escaptes HTML.
	 */
	private function manager_html( string $objekt_id, string $name ): string {
		if ( '' === $name ) {
			return '';
		}
		$manager = self::benutzer_zu_objekt_id( $objekt_id );
		if ( $manager && current_user_can( 'edit_user', $manager->ID ) ) {
			return sprintf( '<a href="%s">%s</a>', esc_url( get_edit_user_link( $manager->ID ) ), esc_html( $name ) );
		}
		return esc_html( $name );
	}
}
