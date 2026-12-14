<?php
/**
 * Entra-Gruppen als WordPress-Rollen „Azure: <Gruppenname>“.
 *
 * @package HbaesAzureSync
 */

namespace Hbaes\AzureSync;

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
	public const ROLLEN_PRAEFIX = 'azure_';

	/** Präfix der Rollennamen. */
	public const NAMEN_PRAEFIX = 'Azure: ';

	/**
	 * Konstruktor.
	 *
	 * @param GraphClient $graph Graph-Client.
	 */
	public function __construct( private readonly GraphClient $graph ) {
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
	 * @return array{angelegt: int, umbenannt: int, geloescht: int, zugewiesen: int, entzogen: int, gruppen: int, warnungen: string[]}
	 * @throws GraphFehler Wenn Gruppen oder Mitglieder nicht gelesen werden können.
	 */
	public function abgleichen( array $verknuepft, bool $probelauf ): array {
		$z = array(
			'angelegt'   => 0,
			'umbenannt'  => 0,
			'geloescht'  => 0,
			'zugewiesen' => 0,
			'entzogen'   => 0,
			'gruppen'    => 0,
			'warnungen'  => array(),
		);

		$gruppen      = $this->graph->gruppen_abrufen();
		$z['gruppen'] = count( $gruppen );
		$vorhanden    = $this->verwaltete_rollen();

		if ( array() === $gruppen ) {
			// Leere Antwort (fehlende Berechtigung o. Ä.) darf nicht alle Azure-Rollen löschen.
			if ( $vorhanden ) {
				$z['warnungen'][] = 'Graph lieferte keine Gruppen – Azure-Rollen nicht verändert.';
			}
			return $z;
		}

		// Soll-Zustand: Rollen und je Benutzer die Azure-Rollen.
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
				if ( ! $probelauf ) {
					add_role( $slug, $name, array() );
				}
			} elseif ( $vorhanden[ $slug ] !== $name ) {
				++$z['umbenannt'];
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
			$ist = array_values( array_filter( $benutzer->roles, static fn( $r ) => isset( $vorhanden[ $r ] ) || isset( $soll_rollen[ $r ] ) ) );
			foreach ( array_diff( $soll, $ist ) as $slug ) {
				++$z['zugewiesen'];
				if ( ! $probelauf ) {
					$benutzer->add_role( $slug );
				}
			}
			foreach ( array_diff( $ist, $soll ) as $slug ) {
				++$z['entzogen'];
				if ( ! $probelauf ) {
					$benutzer->remove_role( $slug );
				}
			}
		}

		// Rollen gelöschter Gruppen entziehen und entfernen.
		foreach ( array_diff_key( $vorhanden, $soll_rollen ) as $slug => $name ) {
			++$z['geloescht'];
			if ( ! $probelauf ) {
				$this->rolle_entfernen( $slug );
			}
		}

		return $z;
	}

	/**
	 * Entfernt alle Azure-Rollen (Deinstallation).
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
		 * Filtert die Azure-Rollen, die der Abgleich verändern oder löschen darf (Tests schränken hier auf Testrollen ein).
		 *
		 * @param array<string, string> $rollen Slug => Name.
		 */
		return (array) apply_filters( 'hbaes_azuresync_verwaltete_rollen', $rollen );
	}

	/**
	 * Entzieht eine Rolle allen Benutzern und löscht sie.
	 *
	 * @param string $slug Rollen-Slug.
	 * @return void
	 */
	private function rolle_entfernen( string $slug ): void {
		foreach ( get_users( array( 'role' => $slug ) ) as $benutzer ) {
			$benutzer->remove_role( $slug );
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
