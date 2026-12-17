<?php
/**
 * Entra-Gruppen als WordPress-Rollen „Entra: <Gruppenname>“.
 *
 * @package HbaesEntraSync
 */

namespace Hbaes\EntraSync;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Legt je Gruppe eine Rolle ohne Rechte an (Slug aus der Objekt-ID, Name aus dem Gruppennamen) und weist sie den
 * verknüpften Benutzern zusätzlich zu ihrer Hauptrolle zu (transitive Mitgliedschaft). Rollen gelöschter Gruppen werden
 * entzogen und entfernt. Nur Rollen mit dem Präfix ROLLEN_PRAEFIX werden je angefasst.
 */
final class Gruppen {

	/** Präfix der Rollen-Slugs. */
	public const ROLLEN_PRAEFIX = 'entra_';

	/** Präfix der Rollennamen. */
	public const NAMEN_PRAEFIX = 'Entra: ';

	/**
	 * Konstruktor.
	 *
	 * @param Einstellungen $einstellungen Einstellungen (Gruppen-White-/Blacklist).
	 * @param GraphClient   $graph         Graph-Client.
	 */
	public function __construct(
		private readonly Einstellungen $einstellungen,
		private readonly GraphClient $graph
	) {
	}

	/**
	 * Rollen-Slug zu einer Gruppen-Objekt-ID.
	 *
	 * @param string $objekt_id Objekt-ID der Gruppe.
	 * @return string
	 */
	public static function rollen_slug( string $objekt_id ): string {
		return self::ROLLEN_PRAEFIX . strtolower( (string) preg_replace( '/[^A-Za-z0-9]/', '', $objekt_id ) );
	}

	/**
	 * Gleicht Rollen und Zuweisungen ab.
	 *
	 * @param array<int, string> $verknuepft  Verknüpfte Benutzer: Benutzer-ID => Objekt-ID.
	 * @param bool               $probelauf   Nur zählen, nichts ändern.
	 * @return array{angelegt: int, umbenannt: int, geloescht: int, zugewiesen: int, entzogen: int, gruppen: int, ausgeschlossen: int, warnungen: string[], details: array<string, string[]>}
	 * @throws GraphFehler Wenn Gruppen oder Mitglieder nicht gelesen werden können.
	 */
	public function abgleichen( array $verknuepft, bool $probelauf ): array {
		$z = array(
			'angelegt'       => 0,
			'umbenannt'      => 0,
			'geloescht'      => 0,
			'zugewiesen'     => 0,
			'entzogen'       => 0,
			'gruppen'        => 0,
			'ausgeschlossen' => 0,
			'warnungen'      => array(),
			'details'        => array(), // Art => Einträge für das Protokoll.
		);

		$alle                = $this->graph->gruppen_abrufen();
		$gruppen             = array_values( array_filter( $alle, array( $this->einstellungen, 'gruppe_zugelassen' ) ) );
		$z['gruppen']        = count( $gruppen );
		$z['ausgeschlossen'] = count( $alle ) - count( $gruppen );
		$vorhanden           = $this->verwaltete_rollen();

		if ( array() === $gruppen ) {
			// Leere Antwort (fehlende Berechtigung, Tippfehler in der Whitelist …) darf nicht alle Entra-Rollen löschen.
			if ( $vorhanden ) {
				$z['warnungen'][] = array() === $alle
					? 'Graph lieferte keine Gruppen – Entra-Rollen nicht verändert.'
					: 'White-/Blacklist schließt alle Gruppen aus – Entra-Rollen nicht verändert.';
			}
			return $z;
		}

		// Soll-Zustand: Rollen und je Benutzer die Entra-Rollen.
		$benutzer_zu_objekt = array_flip( $verknuepft );
		$soll_rollen        = array();
		$soll_benutzer      = array_fill_keys( array_keys( $verknuepft ), array() );
		foreach ( $gruppen as $gruppe ) {
			$slug                 = self::rollen_slug( $gruppe['objekt_id'] );
			$soll_rollen[ $slug ] = self::NAMEN_PRAEFIX . ( '' !== $gruppe['name'] ? $gruppe['name'] : $gruppe['objekt_id'] );
			foreach ( $this->graph->gruppenmitglieder( $gruppe['objekt_id'] ) as $objekt_id ) {
				if ( isset( $benutzer_zu_objekt[ $objekt_id ] ) ) {
					$soll_benutzer[ $benutzer_zu_objekt[ $objekt_id ] ][] = $slug;
				}
			}
		}

		// Rollen anlegen bzw. umbenennen.
		foreach ( $soll_rollen as $slug => $name ) {
			if ( ! isset( $vorhanden[ $slug ] ) ) {
				++$z['angelegt'];
				$z['details']['Entra-Rollen angelegt'][] = $name;
				if ( ! $probelauf ) {
					add_role( $slug, $name, array() );
				}
			} elseif ( $vorhanden[ $slug ] !== $name ) {
				++$z['umbenannt'];
				$z['details']['Entra-Rollen umbenannt'][] = $vorhanden[ $slug ] . ' → ' . $name;
				if ( ! $probelauf ) {
					$this->umbenennen( $slug, $name );
				}
			}
		}

		// Zuweisungen. Deaktivierte Benutzer haben bewusst keine Rollen.
		foreach ( $soll_benutzer as $benutzer_id => $soll ) {
			$benutzer = get_userdata( $benutzer_id );
			if ( ! $benutzer || Synchronisierung::ist_deaktiviert( $benutzer_id ) ) {
				continue;
			}
			$ist   = array_values( array_filter( $benutzer->roles, static fn( $r ) => isset( $vorhanden[ $r ] ) || isset( $soll_rollen[ $r ] ) ) );
			$namen = $soll_rollen + $vorhanden;
			$neu   = array_values( array_diff( $soll, $ist ) );
			$weg   = array_values( array_diff( $ist, $soll ) );
			foreach ( $neu as $slug ) {
				++$z['zugewiesen'];
				if ( ! $probelauf ) {
					Rollenschutz::frei( static fn() => $benutzer->add_role( $slug ) );
				}
			}
			foreach ( $weg as $slug ) {
				++$z['entzogen'];
				if ( ! $probelauf ) {
					Rollenschutz::frei( static fn() => $benutzer->remove_role( $slug ) );
				}
			}
			self::details_rollen( $z['details'], $benutzer->user_login, $neu, $weg, $namen );
		}

		// Rollen gelöschter Gruppen entziehen und entfernen.
		foreach ( array_diff_key( $vorhanden, $soll_rollen ) as $slug => $name ) {
			++$z['geloescht'];
			$z['details']['Entra-Rollen gelöscht'][] = $name;
			if ( ! $probelauf ) {
				$this->rolle_entfernen( $slug );
			}
		}

		return $z;
	}

	/**
	 * Gleicht die Entra-Rollen eines einzelnen verknüpften Benutzers ab (z. B. bei der Anmeldung).
	 *
	 * Fehlende Rollen werden angelegt, Rollen werden hier aber weder umbenannt noch gelöscht. Das bleibt dem
	 * vollständigen Abgleich vorbehalten, weil nur er alle Gruppen kennt.
	 *
	 * @param \WP_User                                                $benutzer  Verknüpfter WordPress-Benutzer.
	 * @param string                                                  $objekt_id Objekt-ID in Entra ID.
	 * @param bool                                                    $probelauf Nur zählen, nichts ändern.
	 * @param array<int, array{objekt_id: string, name: string}>|null $gruppen   Schon gelesene Gruppen des Benutzers
	 *                                                                     (GraphClient::benutzer_gruppen()), null = lesen.
	 * @return array{angelegt: int, zugewiesen: int, entzogen: int, details: array<string, string[]>}
	 * @throws GraphFehler Wenn die Gruppen nicht gelesen werden können.
	 */
	public function benutzer_abgleichen( \WP_User $benutzer, string $objekt_id, bool $probelauf, ?array $gruppen = null ): array {
		$z = array(
			'angelegt'   => 0,
			'zugewiesen' => 0,
			'entzogen'   => 0,
			'details'    => array(), // Art => Einträge für das Protokoll.
		);
		if ( Synchronisierung::ist_deaktiviert( $benutzer->ID ) ) {
			return $z;
		}

		$vorhanden = $this->verwaltete_rollen();
		$soll      = array();
		foreach ( $gruppen ?? $this->graph->benutzer_gruppen( $objekt_id ) as $gruppe ) {
			if ( ! $this->einstellungen->gruppe_zugelassen( $gruppe ) ) {
				continue;
			}
			$slug          = self::rollen_slug( $gruppe['objekt_id'] );
			$soll[ $slug ] = self::NAMEN_PRAEFIX . ( '' !== $gruppe['name'] ? $gruppe['name'] : $gruppe['objekt_id'] );
			if ( ! wp_roles()->is_role( $slug ) ) {
				++$z['angelegt'];
				$z['details']['Entra-Rollen angelegt'][] = $soll[ $slug ];
				if ( ! $probelauf ) {
					add_role( $slug, $soll[ $slug ], array() );
				}
			}
		}

		$ist = array_values( array_filter( $benutzer->roles, static fn( $r ) => isset( $vorhanden[ $r ] ) || isset( $soll[ $r ] ) ) );
		$neu = array_values( array_diff( array_keys( $soll ), $ist ) );
		$weg = array_values( array_diff( $ist, array_keys( $soll ) ) );
		foreach ( $neu as $slug ) {
			++$z['zugewiesen'];
			if ( ! $probelauf ) {
				Rollenschutz::frei( static fn() => $benutzer->add_role( $slug ) );
			}
		}
		foreach ( $weg as $slug ) {
			++$z['entzogen'];
			if ( ! $probelauf ) {
				Rollenschutz::frei( static fn() => $benutzer->remove_role( $slug ) );
			}
		}
		self::details_rollen( $z['details'], $benutzer->user_login, $neu, $weg, $soll + $vorhanden );
		return $z;
	}

	/**
	 * Merkt sich zugewiesene und entzogene Entra-Rollen eines Benutzers für das Protokoll („login: Entra: A, Entra: B“).
	 *
	 * @param array<string, string[]> $details Details (werden ergänzt).
	 * @param string                  $login   Login des Benutzers.
	 * @param string[]                $neu     Zugewiesene Slugs.
	 * @param string[]                $weg     Entzogene Slugs.
	 * @param array<string, string>   $namen   Slug => Rollenname.
	 * @return void
	 */
	private static function details_rollen( array &$details, string $login, array $neu, array $weg, array $namen ): void {
		$name = static fn( string $slug ): string => $namen[ $slug ] ?? $slug;
		if ( $neu ) {
			$details['Entra-Rollen zugewiesen'][] = $login . ': ' . implode( ', ', array_map( $name, $neu ) );
		}
		if ( $weg ) {
			$details['Entra-Rollen entzogen'][] = $login . ': ' . implode( ', ', array_map( $name, $weg ) );
		}
	}

	/**
	 * Entfernt alle Entra-Rollen (Deinstallation).
	 *
	 * @return void
	 */
	public function alle_entfernen(): void {
		foreach ( array_keys( $this->verwaltete_rollen() ) as $slug ) {
			$this->rolle_entfernen( $slug );
		}
	}

	/**
	 * Vorhandene Rollen mit dem Präfix: Slug => Name.
	 *
	 * @return array<string, string>
	 */
	public function verwaltete_rollen(): array {
		$rollen = array();
		foreach ( wp_roles()->get_names() as $slug => $name ) {
			if ( str_starts_with( (string) $slug, self::ROLLEN_PRAEFIX ) ) {
				$rollen[ (string) $slug ] = (string) $name;
			}
		}

		/**
		 * Filtert die Entra-Rollen, die der Abgleich verändern oder löschen darf (Tests schränken hier auf Testrollen ein).
		 *
		 * @param array<string, string> $rollen Slug => Name.
		 */
		return (array) apply_filters( 'hbaes_entrasync_verwaltete_rollen', $rollen );
	}

	/**
	 * Entzieht eine Rolle allen Benutzern und löscht sie.
	 *
	 * @param string $slug Rollen-Slug.
	 * @return void
	 */
	private function rolle_entfernen( string $slug ): void {
		foreach ( get_users( array( 'role' => $slug ) ) as $benutzer ) {
			Rollenschutz::frei( static fn() => $benutzer->remove_role( $slug ) );
		}
		remove_role( $slug );
	}

	/**
	 * Benennt eine Rolle um (WordPress hat dafür keine API).
	 *
	 * @param string $slug Rollen-Slug.
	 * @param string $name Neuer Name.
	 * @return void
	 */
	private function umbenennen( string $slug, string $name ): void {
		$wp_roles = wp_roles();
		if ( ! isset( $wp_roles->roles[ $slug ] ) ) {
			return;
		}
		$wp_roles->roles[ $slug ]['name'] = $name;
		$wp_roles->role_names[ $slug ]    = $name;
		if ( $wp_roles->use_db ) {
			update_option( $wp_roles->role_key, $wp_roles->roles );
		}
		$wp_roles->for_site();
	}
}
