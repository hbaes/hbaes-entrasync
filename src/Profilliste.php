<?php
/**
 * Gutenberg-Block „Entra-Profilliste“: Tabelle oder Karten der verknüpften Benutzer mit Filter, Suche und Detailseite.
 *
 * @package HbaesEntraSync
 */

namespace Hbaes\EntraSync;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registriert den dynamischen Block hbaes-entrasync/profilliste und rendert ihn.
 *
 * Die Abteilung kann mehrere, kommagetrennte Werte haben (Profilfelder::MEHRFACH): Filter und Auswahl prüfen, ob eine
 * davon passt, die Auswahllisten zeigen jede Abteilung einzeln.
 *
 * Angezeigt werden nur mit Entra ID verknüpfte, nicht deaktivierte Benutzer. Feste Filter (Abteilung, Ort, WordPress-Rolle,
 * Entra-Gruppe) legt der Redakteur im Editor fest. Suche, Auswahl und Seite für Besucher kommen als GET-Parameter je
 * Block (liste<n>_suche, liste<n>_seite, liste<n>_<feld>) und werden serverseitig ausgewertet. Ohne JavaScript ist das
 * ein normales Formular mit Seitenlinks, view.js lädt die Seite im Hintergrund und tauscht nur das Ergebnis aus. Der
 * Details-Button führt auf eine Seite mit dem Block „Entra-Profil“ und ?profil=<ID>.
 */
final class Profilliste {

	/** Darstellungen. */
	public const DARSTELLUNGEN = array( 'tabelle', 'karten' );

	/** Sortierungen. */
	public const SORTIERUNGEN = array( 'nachname', 'name', 'abteilung', 'position', 'ort' );

	/** Felder, nach denen Besucher per Auswahlliste filtern können. */
	public const AUSWAHL = array( 'abteilung', 'ort', 'position' );

	/** Profilfelder im Index (Suche, Auswahl, Sortierung). Muss AUSWAHL und die Felder aus SORTIERUNGEN enthalten. */
	private const INDEX_FELDER = array( 'position', 'abteilung', 'ort' );

	/** Standardspalten. */
	public const STANDARD_SPALTEN = array( 'foto', 'name', 'position', 'abteilung', 'telefon' );

	/** Höchstens so viele Einträge je Block ohne Seiten. */
	public const MAX_ANZAHL = 1000;

	/** Höchstens so viele Einträge je Seite. */
	public const MAX_PRO_SEITE = 100;

	/** Präfix der GET-Parameter, dazu die Nummer des Blocks auf der Seite (liste1_suche). */
	public const PARAMETER_PRAEFIX = 'liste';

	/** Höchstlänge des Suchtexts. */
	private const MAX_SUCHE = 100;

	/**
	 * Nummer des zuletzt gerenderten Blocks auf dieser Seite.
	 *
	 * @var int
	 */
	private static int $nummer = 0;

	/**
	 * Registriert die Hooks.
	 *
	 * @return void
	 */
	public function registrieren(): void {
		add_action( 'init', array( $this, 'block_registrieren' ) );
		add_action( 'rest_api_init', array( $this, 'route_registrieren' ) );
	}

	/**
	 * Registriert den Block aus block.json.
	 *
	 * @return void
	 */
	public function block_registrieren(): void {
		register_block_type( HBAES_ENTRASYNC_DIR . 'blocks/profilliste' );
		wp_set_script_translations( generate_block_asset_handle( 'hbaes-entrasync/profilliste', 'editorScript' ), 'hbaes-entrasync', HBAES_ENTRASYNC_DIR . 'languages' );
	}

	/**
	 * REST-Route für die Auswahlwerte im Editor: GET /hbaes-entrasync/v1/filterwerte (nur mit edit_posts).
	 *
	 * @return void
	 */
	public function route_registrieren(): void {
		register_rest_route(
			Profilblock::REST_NAMENSRAUM,
			'/filterwerte',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => static fn(): \WP_REST_Response => new \WP_REST_Response( self::filterwerte() ),
				'permission_callback' => static fn(): bool => current_user_can( 'edit_posts' ),
			)
		);
	}

	/**
	 * Werte für die Filter im Editor: vorhandene Abteilungen, Orte und Positionen verknüpfter Benutzer, WordPress-Rollen
	 * und Entra-Gruppen (Entra-Rollen).
	 *
	 * @return array{abteilungen: string[], orte: string[], positionen: string[], rollen: array<int, array{value: string, label: string}>, gruppen: array<int, array{value: string, label: string}>}
	 */
	public static function filterwerte(): array {
		$rollen  = array();
		$gruppen = array();
		foreach ( wp_roles()->get_names() as $slug => $name ) {
			$eintrag = array(
				'value' => (string) $slug,
				'label' => translate_user_role( $name ),
			);
			if ( str_starts_with( (string) $slug, Gruppen::ROLLEN_PRAEFIX ) ) {
				$gruppen[] = $eintrag;
			} else {
				$rollen[] = $eintrag;
			}
		}
		$sortieren = static fn( array $a, array $b ): int => strnatcasecmp( $a['label'], $b['label'] );
		usort( $rollen, $sortieren );
		usort( $gruppen, $sortieren );
		return array(
			'abteilungen' => self::werte( 'abteilung' ),
			'orte'        => self::werte( 'ort' ),
			'positionen'  => self::werte( 'position' ),
			'rollen'      => $rollen,
			'gruppen'     => $gruppen,
		);
	}

	/**
	 * Vorhandene Werte eines Profilfelds bei verknüpften Benutzern (Mehrfachfelder wie die Abteilung einzeln).
	 *
	 * @param string $feld Feld aus Profilfelder::FELDER.
	 * @return string[]
	 */
	private static function werte( string $feld ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Nur im Editor, Werte ändern sich mit jedem Abgleich.
		$werte = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT m.meta_value FROM %i m INNER JOIN %i o ON o.user_id = m.user_id AND o.meta_key = %s WHERE m.meta_key = %s AND m.meta_value <> %s',
				$wpdb->usermeta,
				$wpdb->usermeta,
				Synchronisierung::META_OBJEKT_ID,
				Profilfelder::meta_schluessel( $feld ),
				''
			)
		);
		$liste = array();
		foreach ( $werte as $wert ) {
			foreach ( Profilfelder::teilen( (string) $wert, $feld ) as $teil ) {
				$liste[ $teil ] = true;
			}
		}
		$werte = array_map( 'strval', array_keys( $liste ) );
		natcasesort( $werte );
		return array_values( $werte );
	}

	/**
	 * Bereinigt die Attribute des Blocks.
	 *
	 * @param array<string, mixed> $attribute Attribute aus block.json.
	 * @return array<string, mixed>
	 */
	public static function attribute( array $attribute ): array {
		$liste   = static fn( $wert ): array => array_values( array_filter( array_map( 'strval', (array) $wert ), static fn( string $w ): bool => '' !== trim( $w ) ) );
		$spalten = array_values( array_intersect( $liste( $attribute['spalten'] ?? self::STANDARD_SPALTEN ), Profilblock::FELDER ) );
		return array(
			'darstellung'       => in_array( $attribute['darstellung'] ?? '', self::DARSTELLUNGEN, true ) ? $attribute['darstellung'] : 'tabelle',
			'spalten'           => $spalten ? $spalten : array( 'name' ),
			'abteilungen'       => $liste( $attribute['abteilungen'] ?? array() ),
			'orte'              => $liste( $attribute['orte'] ?? array() ),
			'rolle'             => sanitize_key( (string) ( $attribute['rolle'] ?? '' ) ),
			'gruppe'            => sanitize_key( (string) ( $attribute['gruppe'] ?? '' ) ),
			'sortierung'        => in_array( $attribute['sortierung'] ?? '', self::SORTIERUNGEN, true ) ? $attribute['sortierung'] : 'nachname',
			'anzahl'            => min( self::MAX_ANZAHL, max( 0, (int) ( $attribute['anzahl'] ?? 0 ) ) ),
			'proSeite'          => min( self::MAX_PRO_SEITE, max( 0, (int) ( $attribute['proSeite'] ?? 0 ) ) ),
			'suche'             => ! isset( $attribute['suche'] ) || ! empty( $attribute['suche'] ),
			'auswahl'           => array_values( array_intersect( $liste( $attribute['auswahl'] ?? array() ), self::AUSWAHL ) ),
			'detailseite'       => max( 0, (int) ( $attribute['detailseite'] ?? 0 ) ),
			'detailText'        => trim( (string) ( $attribute['detailText'] ?? '' ) ),
			'sichtbarkeit'      => 'angemeldet' === ( $attribute['sichtbarkeit'] ?? 'alle' ) ? 'angemeldet' : 'alle',
			'fotoGroesse'       => min( 256, max( 16, (int) ( $attribute['fotoGroesse'] ?? 48 ) ) ),
			'verlinken'         => ! isset( $attribute['verlinken'] ) || ! empty( $attribute['verlinken'] ),
			'abteilungAlsListe' => ! empty( $attribute['abteilungAlsListe'] ),
		);
	}

	/**
	 * Benutzer der Liste: verknüpft, nicht deaktiviert, nach den festen Filtern, sortiert und auf `anzahl` begrenzt.
	 * Suche und Auswahl der Besucher wendet filtern() an. Lädt alle Benutzer vollständig, html() nutzt deshalb index().
	 *
	 * @param array<string, mixed> $a Bereinigte Attribute (attribute()).
	 * @return \WP_User[]
	 */
	public static function benutzer( array $a ): array {
		return self::laden( array_column( self::index( $a ), 'id' ) );
	}

	/**
	 * Schlanker Index der Liste: je Benutzer nur die Werte für Suche, Auswahl und Sortierung, nach den festen Filtern,
	 * sortiert und auf `anzahl` begrenzt. Vollständige Benutzerobjekte braucht nur die angezeigte Seite (laden()).
	 *
	 * @param array<string, mixed> $a Bereinigte Attribute (attribute()).
	 * @return array<int, array{id: int, anzeigename: string, name: string, felder: array<string, string>}>
	 */
	public static function index( array $a ): array {
		$meta = array(
			'relation' => 'AND',
			array(
				'key'     => Synchronisierung::META_OBJEKT_ID,
				'compare' => 'EXISTS',
			),
			array(
				'key'     => Synchronisierung::META_DEAKTIVIERT,
				'compare' => 'NOT EXISTS',
			),
		);
		// Die Abteilung hat mehrere Werte und wird deshalb nach der Abfrage gefiltert.
		if ( $a['orte'] ) {
			$meta[] = array(
				'key'     => Profilfelder::meta_schluessel( 'ort' ),
				'value'   => $a['orte'],
				'compare' => 'IN',
			);
		}
		$abfrage = array(
			'fields'     => 'ID',
			'meta_query' => $meta, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		);
		// Mehrere Rollen: Der Benutzer muss alle haben (WordPress-Rolle und Entra-Gruppe).
		$rollen = array_values( array_filter( array( $a['rolle'], $a['gruppe'] ), static fn( string $r ): bool => '' !== $r && wp_roles()->is_role( $r ) ) );
		if ( $rollen ) {
			$abfrage['role'] = $rollen;
		}

		/**
		 * Abfrage der Profilliste (WP_User_Query-Argumente) vor der Ausführung.
		 *
		 * @param array<string, mixed> $abfrage   Argumente.
		 * @param array<string, mixed> $attribute Bereinigte Blockattribute.
		 */
		$abfrage           = (array) apply_filters( 'hbaes_entrasync_profilliste_abfrage', $abfrage, $a );
		$abfrage['fields'] = 'ID';
		$zeilen            = self::zeilen( array_map( 'intval', ( new \WP_User_Query( $abfrage ) )->get_results() ) );
		if ( $a['abteilungen'] ) {
			$zeilen = array_values( array_filter( $zeilen, static fn( array $z ): bool => self::abteilung_passt( $z['felder']['abteilung'], $a['abteilungen'] ) ) );
		}

		$schluessel = static function ( array $z ) use ( $a ): string {
			$wert = match ( $a['sortierung'] ) {
				'name'     => $z['anzeigename'],
				'nachname' => $z['name'],
				default    => ( $z['felder'][ $a['sortierung'] ] ?? '' ) . "\x01" . $z['name'],
			};
			return strtolower( remove_accents( $wert ) );
		};
		foreach ( $zeilen as $i => $z ) {
			$zeilen[ $i ]['schluessel'] = $schluessel( $z );
		}
		usort( $zeilen, static fn( array $x, array $y ): int => strnatcmp( $x['schluessel'], $y['schluessel'] ) );
		$zeilen = array_map(
			static function ( array $z ): array {
				unset( $z['schluessel'] );
				return $z;
			},
			$zeilen
		);

		return $a['anzahl'] > 0 ? array_slice( $zeilen, 0, $a['anzahl'] ) : $zeilen;
	}

	/**
	 * Index-Zeilen zu Benutzer-IDs: Anzeigename, Name zum Sortieren (Nachname Vorname, sonst Anzeigename) und die
	 * Profilfelder aus INDEX_FELDER. Zwei Abfragen je 1000 Benutzer statt aller Benutzerobjekte mit allen Metas.
	 *
	 * @param int[] $ids Benutzer-IDs.
	 * @return array<int, array{id: int, anzeigename: string, name: string, felder: array<string, string>}>
	 */
	private static function zeilen( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$schluessel = array( 'first_name', 'last_name' );
		foreach ( self::INDEX_FELDER as $feld ) {
			$schluessel[] = Profilfelder::meta_schluessel( $feld );
		}
		$namen = array();
		$meta  = array();
		foreach ( array_chunk( $ids, 1000 ) as $teil ) {
			$ids_platz = implode( ',', array_fill( 0, count( $teil ), '%d' ) );
			$key_platz = implode( ',', array_fill( 0, count( $schluessel ), '%s' ) );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Platzhalter je Wert, Index wird je Aufruf neu gebildet.
			foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT ID, display_name FROM %i WHERE ID IN ($ids_platz)", $wpdb->users, ...$teil ) ) as $zeile ) {
				$namen[ (int) $zeile->ID ] = (string) $zeile->display_name;
			}
			foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT user_id, meta_key, meta_value FROM %i WHERE user_id IN ($ids_platz) AND meta_key IN ($key_platz) ORDER BY umeta_id", $wpdb->usermeta, ...$teil, ...$schluessel ) ) as $zeile ) {
				// Wie get_user_meta( …, true ): bei mehreren Einträgen gilt der erste.
				$meta[ (int) $zeile->user_id ][ $zeile->meta_key ] ??= (string) $zeile->meta_value;
			}
			// phpcs:enable
		}

		$zeilen = array();
		foreach ( $ids as $id ) {
			if ( ! isset( $namen[ $id ] ) ) {
				continue;
			}
			$m      = $meta[ $id ] ?? array();
			$felder = array();
			foreach ( self::INDEX_FELDER as $feld ) {
				$felder[ $feld ] = $m[ Profilfelder::meta_schluessel( $feld ) ] ?? '';
			}
			$zeilen[] = self::zeile( $id, $namen[ $id ], $m['first_name'] ?? '', $m['last_name'] ?? '', $felder );
		}
		return $zeilen;
	}

	/**
	 * Eine Index-Zeile.
	 *
	 * @param int                   $id          Benutzer-ID.
	 * @param string                $anzeigename Anzeigename.
	 * @param string                $vorname     Vorname.
	 * @param string                $nachname    Nachname.
	 * @param array<string, string> $felder      Profilfelder aus INDEX_FELDER (gespeicherte Werte).
	 * @return array{id: int, anzeigename: string, name: string, felder: array<string, string>}
	 */
	private static function zeile( int $id, string $anzeigename, string $vorname, string $nachname, array $felder ): array {
		$name = trim( $nachname . ' ' . $vorname );
		return array(
			'id'          => $id,
			'anzeigename' => $anzeigename,
			'name'        => '' !== $name ? $name : $anzeigename,
			'felder'      => $felder,
		);
	}

	/**
	 * Vollständige Benutzerobjekte zu IDs in derselben Reihenfolge, Metas gesammelt vorgeladen.
	 *
	 * @param int[] $ids Benutzer-IDs.
	 * @return \WP_User[]
	 */
	private static function laden( array $ids ): array {
		if ( ! $ids ) {
			return array();
		}
		cache_users( $ids );
		return array_values( array_filter( array_map( 'get_userdata', $ids ) ) );
	}

	/**
	 * Ob eine der Abteilungen eines Benutzers im festen Filter steht. Ein Filterwert darf auch die ganze, kommagetrennte
	 * Angabe sein (so gespeichert vor 1.9.0).
	 *
	 * @param string   $abteilung Gespeicherte Abteilung des Benutzers.
	 * @param string[] $filter    Abteilungen aus dem Attribut.
	 * @return bool
	 */
	private static function abteilung_passt( string $abteilung, array $filter ): bool {
		$werte   = Profilfelder::teilen( $abteilung, 'abteilung' );
		$werte[] = $abteilung;
		return (bool) array_intersect( array_map( 'trim', $filter ), $werte );
	}

	/**
	 * Setzt die Nummerierung der Blöcke zurück (Tests, mehrere Seiten in einem Aufruf).
	 *
	 * @return void
	 */
	public static function nummer_zuruecksetzen(): void {
		self::$nummer = 0;
	}

	/**
	 * Name eines GET-Parameters eines Blocks.
	 *
	 * @param int    $nummer Nummer des Blocks auf der Seite (ab 1).
	 * @param string $name   suche, seite oder ein Feld aus AUSWAHL.
	 * @return string
	 */
	public static function parameter( int $nummer, string $name ): string {
		return self::PARAMETER_PRAEFIX . $nummer . '_' . $name;
	}

	/**
	 * Eingaben der Besucher aus der Adresse: Suchtext, Seite und Auswahl (nur bekannte Werte).
	 *
	 * @param array<string, mixed>               $a        Bereinigte Attribute.
	 * @param int                                $nummer   Nummer des Blocks.
	 * @param array<string, array<string, true>> $optionen Feld => vorhandene Werte.
	 * @return array{suche: string, seite: int, auswahl: array<string, string>}
	 */
	public static function eingaben( array $a, int $nummer, array $optionen ): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Öffentliche Suche, nur lesend.
		$lesen   = static function ( string $name ) use ( $nummer ): string {
			$parameter = self::parameter( $nummer, $name );
			return isset( $_GET[ $parameter ] ) && is_string( $_GET[ $parameter ] ) ? sanitize_text_field( wp_unslash( $_GET[ $parameter ] ) ) : '';
		};
		$auswahl = array();
		foreach ( $a['auswahl'] as $feld ) {
			$wert = $lesen( $feld );
			if ( '' !== $wert && isset( $optionen[ $feld ][ $wert ] ) ) {
				$auswahl[ $feld ] = $wert;
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return array(
			'suche'   => $a['suche'] ? mb_substr( $lesen( 'suche' ), 0, self::MAX_SUCHE ) : '',
			'seite'   => max( 1, absint( $lesen( 'seite' ) ) ),
			'auswahl' => $auswahl,
		);
	}

	/**
	 * Text für Vergleiche: klein, ohne Akzente.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function normalisieren( string $text ): string {
		return mb_strtolower( remove_accents( $text ) );
	}

	/**
	 * Wendet Suche (alle Wörter in Name, Position, Abteilung oder Ort) und Auswahl der Besucher an.
	 *
	 * @param \WP_User[]                                                       $benutzer Benutzer aus benutzer().
	 * @param array{suche: string, seite: int, auswahl: array<string, string>} $eingaben Eingaben aus eingaben().
	 * @return \WP_User[]
	 */
	public static function filtern( array $benutzer, array $eingaben ): array {
		$zeilen = array();
		foreach ( $benutzer as $b ) {
			$felder = array();
			foreach ( self::INDEX_FELDER as $feld ) {
				$felder[ $feld ] = Profilfelder::wert( $b->ID, $feld );
			}
			$zeilen[] = self::zeile( $b->ID, $b->display_name, $b->first_name, $b->last_name, $felder );
		}
		$ids = array_flip( array_column( self::treffer( $zeilen, $eingaben ), 'id' ) );
		return array_values( array_filter( $benutzer, static fn( \WP_User $b ): bool => isset( $ids[ $b->ID ] ) ) );
	}

	/**
	 * Wendet Suche und Auswahl der Besucher auf Index-Zeilen an (siehe filtern()).
	 *
	 * @param array<int, array{id: int, anzeigename: string, name: string, felder: array<string, string>}> $zeilen   Zeilen aus index().
	 * @param array{suche: string, seite: int, auswahl: array<string, string>}                             $eingaben Eingaben aus eingaben().
	 * @return array<int, array{id: int, anzeigename: string, name: string, felder: array<string, string>}>
	 */
	private static function treffer( array $zeilen, array $eingaben ): array {
		$woerter = array_filter( (array) preg_split( '/\s+/u', self::normalisieren( $eingaben['suche'] ) ) );
		if ( ! $woerter && ! $eingaben['auswahl'] ) {
			return $zeilen;
		}
		return array_values(
			array_filter(
				$zeilen,
				static function ( array $z ) use ( $woerter, $eingaben ): bool {
					foreach ( $eingaben['auswahl'] as $feld => $wert ) {
						if ( ! in_array( $wert, Profilfelder::teilen( $z['felder'][ $feld ] ?? '', $feld ), true ) ) {
							return false;
						}
					}
					$text = self::normalisieren( implode( ' ', array( $z['anzeigename'], $z['felder']['position'], $z['felder']['abteilung'], $z['felder']['ort'] ) ) );
					foreach ( $woerter as $wort ) {
						if ( ! str_contains( $text, $wort ) ) {
							return false;
						}
					}
					return true;
				}
			)
		);
	}

	/**
	 * Adresse der Detailseite für einen Benutzer ('' ohne veröffentlichte Detailseite).
	 *
	 * @param int $seite       Seiten-ID.
	 * @param int $benutzer_id Benutzer-ID.
	 * @return string
	 */
	public static function detail_url( int $seite, int $benutzer_id ): string {
		if ( $seite <= 0 || 'publish' !== get_post_status( $seite ) ) {
			return '';
		}
		$link = get_permalink( $seite );
		return $link ? add_query_arg( Profilblock::PARAMETER, $benutzer_id, $link ) : '';
	}

	/**
	 * Ausgabe des Blocks (render.php).
	 *
	 * @param array<string, mixed> $attribute Attribute.
	 * @return string
	 */
	public static function html( array $attribute ): string {
		$nummer = ++self::$nummer;
		$a      = self::attribute( $attribute );
		if ( ! Profilblock::sichtbar( $a ) ) {
			return '';
		}
		$alle = self::index( $a );

		// Werte der Auswahllisten aus allen Einträgen der festen Filter, nicht nur der aktuellen Seite.
		$optionen = array_fill_keys( $a['auswahl'], array() );
		foreach ( $alle as $z ) {
			foreach ( $a['auswahl'] as $feld ) {
				foreach ( Profilfelder::teilen( $z['felder'][ $feld ] ?? '', $feld ) as $wert ) {
					$optionen[ $feld ][ $wert ] = true;
				}
			}
		}
		$eingaben = self::eingaben( $a, $nummer, $optionen );
		$treffer  = self::treffer( $alle, $eingaben );
		$gesamt   = count( $treffer );
		$seiten   = 1;
		$seite    = 1;
		if ( $a['proSeite'] > 0 ) {
			$seiten  = max( 1, (int) ceil( $gesamt / $a['proSeite'] ) );
			$seite   = min( $eingaben['seite'], $seiten );
			$treffer = array_slice( $treffer, ( $seite - 1 ) * $a['proSeite'], $a['proSeite'] );
		} else {
			$treffer = array_slice( $treffer, 0, self::MAX_ANZAHL );
		}

		$bezeichnung  = Profilblock::bezeichnungen();
		$detail_text  = '' !== $a['detailText'] ? $a['detailText'] : __( 'Details', 'hbaes-entrasync' );
		$feld_attribs = array(
			'groesse'   => $a['fotoGroesse'],
			'verlinken' => $a['verlinken'],
			'alsListe'  => $a['abteilungAlsListe'],
		);
		$eintraege    = array();
		// Vollständige Benutzerobjekte nur für die angezeigten Einträge.
		foreach ( self::laden( array_column( $treffer, 'id' ) ) as $b ) {
			$werte = array();
			foreach ( $a['spalten'] as $feld ) {
				$werte[ $feld ] = Profilblock::wert_html( $b, $feld, $feld_attribs );
			}
			$url = self::detail_url( $a['detailseite'], $b->ID );
			if ( '' !== $url && '' !== ( $werte['name'] ?? '' ) ) {
				$werte['name'] = sprintf( '<a href="%s">%s</a>', esc_url( $url ), $werte['name'] );
			}
			$eintraege[] = array(
				'werte' => $werte,
				'url'   => $url,
			);
		}

		$ergebnis = '';
		if ( $eintraege ) {
			$ergebnis .= 'karten' === $a['darstellung']
				? self::karten_html( $a, $eintraege, $bezeichnung, $detail_text )
				: self::tabelle_html( $a, $eintraege, $bezeichnung, $detail_text );
		} else {
			$ergebnis .= '<p class="hbaes-entrasync-profilliste-leer">' . esc_html__( 'Keine Einträge gefunden.', 'hbaes-entrasync' ) . '</p>';
		}
		$ergebnis .= self::seiten_html( $nummer, $seite, $seiten );

		$html = self::filter_html( $a, $optionen, $eingaben, $nummer );
		if ( '' !== $html || $seiten > 1 ) {
			$html .= sprintf(
				'<p class="hbaes-entrasync-profilliste-anzahl" role="status">%s</p>',
				esc_html(
					sprintf(
						/* translators: %d: Anzahl der gefundenen Einträge */
						_n( '%d Eintrag', '%d Einträge', $gesamt, 'hbaes-entrasync' ),
						$gesamt
					)
				)
			);
		}
		$html .= '<div class="hbaes-entrasync-profilliste-ergebnis">' . $ergebnis . '</div>';

		return sprintf(
			'<div %s data-liste="%d" data-praefix="%s">%s</div>',
			get_block_wrapper_attributes( array( 'class' => 'hbaes-entrasync-profilliste-' . $a['darstellung'] ) ),
			$nummer,
			esc_attr( self::parameter( $nummer, '' ) ),
			$html
		);
	}

	/**
	 * Aktuelle Adresse (relativ), Grundlage für Formular und Seitenlinks.
	 *
	 * @return string
	 */
	private static function adresse(): string {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		return '' !== $uri ? $uri : '/';
	}

	/**
	 * Formular mit Suchfeld und Auswahllisten für Besucher. Andere Parameter der Adresse (z. B. page_id, andere Listen)
	 * bleiben als versteckte Felder erhalten, die Seite dieser Liste fällt weg (neue Suche = Seite 1).
	 *
	 * @param array<string, mixed>                                             $a        Bereinigte Attribute.
	 * @param array<string, array<string, true>>                               $optionen Feld => vorhandene Werte.
	 * @param array{suche: string, seite: int, auswahl: array<string, string>} $eingaben Eingaben.
	 * @param int                                                              $nummer   Nummer des Blocks.
	 * @return string
	 */
	private static function filter_html( array $a, array $optionen, array $eingaben, int $nummer ): string {
		if ( ! $a['suche'] && ! $a['auswahl'] ) {
			return '';
		}
		$eigene = array_map( static fn( string $n ): string => self::parameter( $nummer, $n ), array_merge( array( 'suche', 'seite' ), self::AUSWAHL ) );
		$html   = '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nur zum Weiterreichen der Adresse.
		foreach ( $_GET as $name => $wert ) {
			if ( ! is_string( $wert ) || in_array( (string) $name, $eigene, true ) ) {
				continue;
			}
			$html .= sprintf( '<input type="hidden" name="%s" value="%s">', esc_attr( (string) $name ), esc_attr( wp_unslash( $wert ) ) );
		}
		if ( $a['suche'] ) {
			$html .= sprintf(
				'<input type="search" class="hbaes-entrasync-profilliste-suche" name="%1$s" value="%2$s" maxlength="%3$d" placeholder="%4$s" aria-label="%4$s">',
				esc_attr( self::parameter( $nummer, 'suche' ) ),
				esc_attr( $eingaben['suche'] ),
				self::MAX_SUCHE,
				esc_attr__( 'Suchen …', 'hbaes-entrasync' )
			);
		}
		// Ort ist kein Feld des Profilblocks und hat deshalb dort keine Bezeichnung.
		$bezeichnung = Profilblock::bezeichnungen() + array( 'ort' => __( 'Ort', 'hbaes-entrasync' ) );
		$alle        = array(
			'abteilung' => __( 'Alle Abteilungen', 'hbaes-entrasync' ),
			'ort'       => __( 'Alle Orte', 'hbaes-entrasync' ),
			'position'  => __( 'Alle Positionen', 'hbaes-entrasync' ),
		);
		foreach ( $a['auswahl'] as $feld ) {
			$werte = array_map( 'strval', array_keys( $optionen[ $feld ] ?? array() ) );
			natcasesort( $werte );
			$html .= sprintf(
				'<select class="hbaes-entrasync-profilliste-auswahl" name="%s" data-filter="%s" aria-label="%s"><option value="">%s</option>',
				esc_attr( self::parameter( $nummer, $feld ) ),
				esc_attr( $feld ),
				esc_attr( $bezeichnung[ $feld ] ),
				esc_html( $alle[ $feld ] )
			);
			foreach ( $werte as $wert ) {
				$html .= sprintf(
					'<option value="%1$s"%2$s>%3$s</option>',
					esc_attr( $wert ),
					selected( $eingaben['auswahl'][ $feld ] ?? '', $wert, false ),
					esc_html( $wert )
				);
			}
			$html .= '</select>';
		}
		$html .= '<button type="submit" class="wp-element-button hbaes-entrasync-profilliste-senden">' . esc_html__( 'Suchen', 'hbaes-entrasync' ) . '</button>';
		return sprintf(
			'<form class="hbaes-entrasync-profilliste-filter" method="get" action="%s" role="search">%s</form>',
			esc_url( strtok( self::adresse(), '?' ) ),
			$html
		);
	}

	/**
	 * Seitenlinks: Zurück, erste, letzte und die Seiten um die aktuelle, Weiter ('' bei nur einer Seite).
	 *
	 * @param int $nummer Nummer des Blocks.
	 * @param int $seite  Aktuelle Seite.
	 * @param int $seiten Anzahl der Seiten.
	 * @return string
	 */
	private static function seiten_html( int $nummer, int $seite, int $seiten ): string {
		if ( $seiten <= 1 ) {
			return '';
		}
		$parameter = self::parameter( $nummer, 'seite' );
		$adresse   = remove_query_arg( $parameter, self::adresse() );
		$link      = static function ( int $n, string $text, string $klasse = '' ) use ( $parameter, $adresse ): string {
			$url = 1 === $n ? $adresse : add_query_arg( $parameter, $n, $adresse );
			return sprintf( '<a class="hbaes-entrasync-profilliste-seite%s" href="%s">%s</a>', $klasse, esc_url( $url ), $text );
		};
		$teile     = array();
		if ( $seite > 1 ) {
			$teile[] = $link( $seite - 1, esc_html__( '« Zurück', 'hbaes-entrasync' ), ' hbaes-entrasync-profilliste-zurueck' );
		}
		$luecke = false;
		for ( $n = 1; $n <= $seiten; $n++ ) {
			if ( 1 !== $n && $seiten !== $n && abs( $n - $seite ) > 1 ) {
				if ( ! $luecke ) {
					$teile[] = '<span class="hbaes-entrasync-profilliste-luecke">…</span>';
					$luecke  = true;
				}
				continue;
			}
			$luecke  = false;
			$teile[] = $n === $seite
				? '<span class="hbaes-entrasync-profilliste-seite" aria-current="page">' . $n . '</span>'
				: $link( $n, (string) $n );
		}
		if ( $seite < $seiten ) {
			$teile[] = $link( $seite + 1, esc_html__( 'Weiter »', 'hbaes-entrasync' ), ' hbaes-entrasync-profilliste-weiter' );
		}
		return sprintf(
			'<nav class="hbaes-entrasync-profilliste-seiten" aria-label="%s">%s</nav>',
			esc_attr__( 'Seiten', 'hbaes-entrasync' ),
			implode( ' ', $teile )
		);
	}

	/**
	 * Darstellung als Tabelle.
	 *
	 * @param array<string, mixed>             $a           Bereinigte Attribute.
	 * @param array<int, array<string, mixed>> $eintraege   Einträge (werte, url).
	 * @param array<string, string>            $bezeichnung Feldbezeichnungen.
	 * @param string                           $detail_text Text des Buttons.
	 * @return string
	 */
	private static function tabelle_html( array $a, array $eintraege, array $bezeichnung, string $detail_text ): string {
		$kopf = '';
		foreach ( $a['spalten'] as $feld ) {
			$kopf .= 'foto' === $feld
				? '<th class="hbaes-entrasync-feld-foto"><span class="screen-reader-text">' . esc_html( $bezeichnung['foto'] ) . '</span></th>'
				: '<th class="hbaes-entrasync-feld-' . esc_attr( $feld ) . '">' . esc_html( $bezeichnung[ $feld ] ) . '</th>';
		}
		if ( $a['detailseite'] > 0 ) {
			$kopf .= '<th><span class="screen-reader-text">' . esc_html( $detail_text ) . '</span></th>';
		}
		$zeilen = '';
		foreach ( $eintraege as $e ) {
			$zeilen .= '<tr class="hbaes-entrasync-profilliste-eintrag">';
			foreach ( $a['spalten'] as $feld ) {
				// Werte sind in Profilblock::wert_html() escaped.
				$zeilen .= '<td class="hbaes-entrasync-feld-' . esc_attr( $feld ) . '">' . $e['werte'][ $feld ] . '</td>';
			}
			if ( $a['detailseite'] > 0 ) {
				$zeilen .= '<td>' . self::button_html( $e['url'], $detail_text ) . '</td>';
			}
			$zeilen .= '</tr>';
		}
		return '<table class="hbaes-entrasync-profilliste-tabelle"><thead><tr>' . $kopf . '</tr></thead><tbody>' . $zeilen . '</tbody></table>';
	}

	/**
	 * Darstellung als Karten.
	 *
	 * @param array<string, mixed>             $a           Bereinigte Attribute.
	 * @param array<int, array<string, mixed>> $eintraege   Einträge (werte, url).
	 * @param array<string, string>            $bezeichnung Feldbezeichnungen.
	 * @param string                           $detail_text Text des Buttons.
	 * @return string
	 */
	private static function karten_html( array $a, array $eintraege, array $bezeichnung, string $detail_text ): string {
		$html = '';
		foreach ( $eintraege as $e ) {
			$html .= '<li class="hbaes-entrasync-profilliste-eintrag">';
			foreach ( $a['spalten'] as $feld ) {
				if ( '' === $e['werte'][ $feld ] ) {
					continue;
				}
				$beschriftung = in_array( $feld, array( 'foto', 'name', 'position' ), true )
					? ''
					: '<span class="hbaes-entrasync-beschriftung">' . esc_html( $bezeichnung[ $feld ] ) . ': </span>';
				$html        .= '<div class="hbaes-entrasync-feld-' . esc_attr( $feld ) . '">' . $beschriftung . $e['werte'][ $feld ] . '</div>';
			}
			if ( $a['detailseite'] > 0 ) {
				$html .= self::button_html( $e['url'], $detail_text );
			}
			$html .= '</li>';
		}
		return '<ul class="hbaes-entrasync-profilliste-karten">' . $html . '</ul>';
	}

	/**
	 * Details-Button ('' ohne Adresse).
	 *
	 * @param string $url  Adresse der Detailseite.
	 * @param string $text Text.
	 * @return string
	 */
	private static function button_html( string $url, string $text ): string {
		if ( '' === $url ) {
			return '';
		}
		return sprintf(
			'<a class="wp-element-button hbaes-entrasync-profilliste-details" href="%s">%s</a>',
			esc_url( $url ),
			esc_html( $text )
		);
	}
}
