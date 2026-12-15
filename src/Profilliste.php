<?php
/**
 * Gutenberg-Block „Entra-Profilliste“: Tabelle oder Karten der verknüpften Benutzer mit Filter, Suche und Detailseite.
 *
 * @package HbaesAzureSync
 */

namespace Hbaes\AzureSync;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registriert den dynamischen Block hbaes-azuresync/profilliste und rendert ihn.
 *
 * Angezeigt werden nur mit Entra ID verknüpfte, nicht deaktivierte Benutzer. Feste Filter (Abteilung, Ort, WordPress-Rolle,
 * Entra-Gruppe) legt der Redakteur im Editor fest. Suche und Auswahl für Besucher filtern ohne Neuladen (view.js) die
 * schon ausgegebenen Einträge. Der Details-Button führt auf eine Seite mit dem Block „Entra-Profil“ und ?profil=<ID>.
 */
final class Profilliste {

	/** Darstellungen. */
	public const DARSTELLUNGEN = array( 'tabelle', 'karten' );

	/** Sortierungen. */
	public const SORTIERUNGEN = array( 'nachname', 'name', 'abteilung', 'position', 'ort' );

	/** Felder, nach denen Besucher per Auswahlliste filtern können. */
	public const AUSWAHL = array( 'abteilung', 'ort', 'position' );

	/** Standardspalten. */
	public const STANDARD_SPALTEN = array( 'foto', 'name', 'position', 'abteilung', 'telefon' );

	/** Höchstens so viele Einträge je Block. */
	public const MAX_ANZAHL = 1000;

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
		register_block_type( HBAES_AZURESYNC_DIR . 'blocks/profilliste' );
		wp_set_script_translations( generate_block_asset_handle( 'hbaes-azuresync/profilliste', 'editorScript' ), 'hbaes-azuresync', HBAES_AZURESYNC_DIR . 'languages' );
	}

	/**
	 * REST-Route für die Auswahlwerte im Editor: GET /hbaes-azuresync/v1/filterwerte (nur mit edit_posts).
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
	 * und Entra-Gruppen (Azure-Rollen).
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
	 * Vorhandene Werte eines Profilfelds bei verknüpften Benutzern.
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
		$werte = array_values( array_unique( array_map( 'strval', $werte ) ) );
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
			'darstellung'  => in_array( $attribute['darstellung'] ?? '', self::DARSTELLUNGEN, true ) ? $attribute['darstellung'] : 'tabelle',
			'spalten'      => $spalten ? $spalten : array( 'name' ),
			'abteilungen'  => $liste( $attribute['abteilungen'] ?? array() ),
			'orte'         => $liste( $attribute['orte'] ?? array() ),
			'rolle'        => sanitize_key( (string) ( $attribute['rolle'] ?? '' ) ),
			'gruppe'       => sanitize_key( (string) ( $attribute['gruppe'] ?? '' ) ),
			'sortierung'   => in_array( $attribute['sortierung'] ?? '', self::SORTIERUNGEN, true ) ? $attribute['sortierung'] : 'nachname',
			'anzahl'       => min( self::MAX_ANZAHL, max( 0, (int) ( $attribute['anzahl'] ?? 0 ) ) ),
			'suche'        => ! isset( $attribute['suche'] ) || ! empty( $attribute['suche'] ),
			'auswahl'      => array_values( array_intersect( $liste( $attribute['auswahl'] ?? array() ), self::AUSWAHL ) ),
			'detailseite'  => max( 0, (int) ( $attribute['detailseite'] ?? 0 ) ),
			'detailText'   => trim( (string) ( $attribute['detailText'] ?? '' ) ),
			'sichtbarkeit' => 'angemeldet' === ( $attribute['sichtbarkeit'] ?? 'alle' ) ? 'angemeldet' : 'alle',
			'fotoGroesse'  => min( 256, max( 16, (int) ( $attribute['fotoGroesse'] ?? 48 ) ) ),
			'verlinken'    => ! isset( $attribute['verlinken'] ) || ! empty( $attribute['verlinken'] ),
		);
	}

	/**
	 * Benutzer der Liste: verknüpft, nicht deaktiviert, nach den festen Filtern, sortiert und begrenzt.
	 *
	 * @param array<string, mixed> $a Bereinigte Attribute (attribute()).
	 * @return \WP_User[]
	 */
	public static function benutzer( array $a ): array {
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
		foreach ( array(
			'abteilung' => $a['abteilungen'],
			'ort'       => $a['orte'],
		) as $feld => $werte ) {
			if ( $werte ) {
				$meta[] = array(
					'key'     => Profilfelder::meta_schluessel( $feld ),
					'value'   => $werte,
					'compare' => 'IN',
				);
			}
		}
		$abfrage = array(
			'fields'     => 'all_with_meta',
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
		$abfrage  = (array) apply_filters( 'hbaes_azuresync_profilliste_abfrage', $abfrage, $a );
		$benutzer = array_values( ( new \WP_User_Query( $abfrage ) )->get_results() );

		$schluessel = static function ( \WP_User $b ) use ( $a ): string {
			$nachname = trim( $b->last_name . ' ' . $b->first_name );
			$name     = '' !== $nachname ? $nachname : $b->display_name;
			$wert     = match ( $a['sortierung'] ) {
				'name'      => $b->display_name,
				'nachname'  => $name,
				default     => Profilfelder::wert( $b->ID, $a['sortierung'] ) . "\x01" . $name,
			};
			return strtolower( remove_accents( $wert ) );
		};
		usort( $benutzer, static fn( \WP_User $x, \WP_User $y ): int => strnatcmp( $schluessel( $x ), $schluessel( $y ) ) );

		return $a['anzahl'] > 0 ? array_slice( $benutzer, 0, $a['anzahl'] ) : array_slice( $benutzer, 0, self::MAX_ANZAHL );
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
		$a = self::attribute( $attribute );
		if ( ! Profilblock::sichtbar( $a ) ) {
			return '';
		}
		$benutzer     = self::benutzer( $a );
		$bezeichnung  = Profilblock::bezeichnungen();
		$detail_text  = '' !== $a['detailText'] ? $a['detailText'] : __( 'Details', 'hbaes-azuresync' );
		$feld_attribs = array(
			'groesse'   => $a['fotoGroesse'],
			'verlinken' => $a['verlinken'],
		);

		$eintraege = array();
		$optionen  = array_fill_keys( $a['auswahl'], array() );
		foreach ( $benutzer as $b ) {
			$werte = array();
			foreach ( $a['spalten'] as $feld ) {
				$werte[ $feld ] = Profilblock::wert_html( $b, $feld, $feld_attribs );
			}
			$url = self::detail_url( $a['detailseite'], $b->ID );
			if ( '' !== $url && '' !== ( $werte['name'] ?? '' ) ) {
				$werte['name'] = sprintf( '<a href="%s">%s</a>', esc_url( $url ), $werte['name'] );
			}
			$daten = array(
				'suche' => mb_strtolower( implode( ' ', array( $b->display_name, Profilfelder::wert( $b->ID, 'position' ), Profilfelder::wert( $b->ID, 'abteilung' ), Profilfelder::wert( $b->ID, 'ort' ) ) ) ),
			);
			foreach ( $a['auswahl'] as $feld ) {
				$daten[ $feld ] = Profilfelder::wert( $b->ID, $feld );
				if ( '' !== $daten[ $feld ] ) {
					$optionen[ $feld ][ $daten[ $feld ] ] = true;
				}
			}
			$attr = '';
			foreach ( $daten as $name => $wert ) {
				$attr .= sprintf( ' data-%s="%s"', esc_attr( $name ), esc_attr( $wert ) );
			}
			$eintraege[] = array(
				'werte' => $werte,
				'url'   => $url,
				'attr'  => $attr,
			);
		}

		$html  = self::filter_html( $a, $optionen );
		$html .= 'karten' === $a['darstellung']
			? self::karten_html( $a, $eintraege, $bezeichnung, $detail_text )
			: self::tabelle_html( $a, $eintraege, $bezeichnung, $detail_text );
		$html .= sprintf(
			'<p class="hbaes-azuresync-profilliste-leer"%s>%s</p>',
			$eintraege ? ' hidden' : '',
			esc_html__( 'Keine Einträge gefunden.', 'hbaes-azuresync' )
		);

		return sprintf(
			'<div %s>%s</div>',
			get_block_wrapper_attributes( array( 'class' => 'hbaes-azuresync-profilliste-' . $a['darstellung'] ) ),
			$html
		);
	}

	/**
	 * Suchfeld und Auswahllisten für Besucher.
	 *
	 * @param array<string, mixed>               $a        Bereinigte Attribute.
	 * @param array<string, array<string, true>> $optionen Feld => vorhandene Werte.
	 * @return string
	 */
	private static function filter_html( array $a, array $optionen ): string {
		if ( ! $a['suche'] && ! $a['auswahl'] ) {
			return '';
		}
		$html = '';
		if ( $a['suche'] ) {
			$html .= sprintf(
				'<input type="search" class="hbaes-azuresync-profilliste-suche" placeholder="%1$s" aria-label="%1$s">',
				esc_attr__( 'Suchen …', 'hbaes-azuresync' )
			);
		}
		$alle = array(
			'abteilung' => __( 'Alle Abteilungen', 'hbaes-azuresync' ),
			'ort'       => __( 'Alle Orte', 'hbaes-azuresync' ),
			'position'  => __( 'Alle Positionen', 'hbaes-azuresync' ),
		);
		foreach ( $a['auswahl'] as $feld ) {
			$werte = array_keys( $optionen[ $feld ] ?? array() );
			natcasesort( $werte );
			$html .= sprintf(
				'<select class="hbaes-azuresync-profilliste-auswahl" data-filter="%s" aria-label="%s"><option value="">%s</option>',
				esc_attr( $feld ),
				esc_attr( Profilblock::bezeichnungen()[ $feld ] ),
				esc_html( $alle[ $feld ] )
			);
			foreach ( $werte as $wert ) {
				$html .= sprintf( '<option value="%1$s">%2$s</option>', esc_attr( (string) $wert ), esc_html( (string) $wert ) );
			}
			$html .= '</select>';
		}
		return '<div class="hbaes-azuresync-profilliste-filter">' . $html . '</div>';
	}

	/**
	 * Darstellung als Tabelle.
	 *
	 * @param array<string, mixed>             $a           Bereinigte Attribute.
	 * @param array<int, array<string, mixed>> $eintraege   Einträge (werte, url, attr).
	 * @param array<string, string>            $bezeichnung Feldbezeichnungen.
	 * @param string                           $detail_text Text des Buttons.
	 * @return string
	 */
	private static function tabelle_html( array $a, array $eintraege, array $bezeichnung, string $detail_text ): string {
		$kopf = '';
		foreach ( $a['spalten'] as $feld ) {
			$kopf .= 'foto' === $feld
				? '<th class="hbaes-azuresync-feld-foto"><span class="screen-reader-text">' . esc_html( $bezeichnung['foto'] ) . '</span></th>'
				: '<th class="hbaes-azuresync-feld-' . esc_attr( $feld ) . '">' . esc_html( $bezeichnung[ $feld ] ) . '</th>';
		}
		if ( $a['detailseite'] > 0 ) {
			$kopf .= '<th><span class="screen-reader-text">' . esc_html( $detail_text ) . '</span></th>';
		}
		$zeilen = '';
		foreach ( $eintraege as $e ) {
			$zeilen .= '<tr class="hbaes-azuresync-profilliste-eintrag"' . $e['attr'] . '>';
			foreach ( $a['spalten'] as $feld ) {
				// Werte sind in Profilblock::wert_html() escaped.
				$zeilen .= '<td class="hbaes-azuresync-feld-' . esc_attr( $feld ) . '">' . $e['werte'][ $feld ] . '</td>';
			}
			if ( $a['detailseite'] > 0 ) {
				$zeilen .= '<td>' . self::button_html( $e['url'], $detail_text ) . '</td>';
			}
			$zeilen .= '</tr>';
		}
		return '<table class="hbaes-azuresync-profilliste-tabelle"><thead><tr>' . $kopf . '</tr></thead><tbody>' . $zeilen . '</tbody></table>';
	}

	/**
	 * Darstellung als Karten.
	 *
	 * @param array<string, mixed>             $a           Bereinigte Attribute.
	 * @param array<int, array<string, mixed>> $eintraege   Einträge (werte, url, attr).
	 * @param array<string, string>            $bezeichnung Feldbezeichnungen.
	 * @param string                           $detail_text Text des Buttons.
	 * @return string
	 */
	private static function karten_html( array $a, array $eintraege, array $bezeichnung, string $detail_text ): string {
		$html = '';
		foreach ( $eintraege as $e ) {
			$html .= '<li class="hbaes-azuresync-profilliste-eintrag"' . $e['attr'] . '>';
			foreach ( $a['spalten'] as $feld ) {
				if ( '' === $e['werte'][ $feld ] ) {
					continue;
				}
				$beschriftung = in_array( $feld, array( 'foto', 'name', 'position' ), true )
					? ''
					: '<span class="hbaes-azuresync-beschriftung">' . esc_html( $bezeichnung[ $feld ] ) . ': </span>';
				$html        .= '<div class="hbaes-azuresync-feld-' . esc_attr( $feld ) . '">' . $beschriftung . $e['werte'][ $feld ] . '</div>';
			}
			if ( $a['detailseite'] > 0 ) {
				$html .= self::button_html( $e['url'], $detail_text );
			}
			$html .= '</li>';
		}
		return '<ul class="hbaes-azuresync-profilliste-karten">' . $html . '</ul>';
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
			'<a class="wp-element-button hbaes-azuresync-profilliste-details" href="%s">%s</a>',
			esc_url( $url ),
			esc_html( $text )
		);
	}
}
