<?php
/**
 * Abgleich der Entra-ID-Benutzer mit den WordPress-Benutzern.
 *
 * @package HbaesAzureSync
 */

namespace Hbaes\AzureSync;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Legt Benutzer an, aktualisiert, deaktiviert und reaktiviert sie.
 *
 * Zuordnung: zuerst über das Meta META_OBJEKT_ID, sonst über die E-Mail-Adresse (nur wenn der WordPress-Benutzer
 * noch mit keinem anderen Entra-Objekt verknüpft ist). Administratoren werden nie deaktiviert.
 */
final class Synchronisierung {

	public const META_OBJEKT_ID   = 'hbaes_azuresync_objekt_id';
	public const META_DEAKTIVIERT = 'hbaes_azuresync_deaktiviert';
	public const META_ROLLEN      = 'hbaes_azuresync_vorherige_rollen';

	/** Option als Sperre gegen parallele Läufe (Cron + Admin + CLI). */
	public const SPERRE = 'hbaes_azuresync_sperre';

	/** Nach dieser Zeit gilt eine Sperre als verwaist. */
	private const SPERRE_DAUER = 15 * MINUTE_IN_SECONDS;

	/**
	 * Konstruktor.
	 *
	 * @param Einstellungen $einstellungen Einstellungen.
	 * @param GraphClient   $graph         Graph-Client.
	 * @param Protokoll     $protokoll     Protokoll.
	 * @param Profilfelder  $profilfelder  Zusätzliche Profilfelder.
	 * @param Profilfoto    $profilfoto    Profilfoto.
	 * @param Gruppen       $gruppen       Gruppen als Rollen.
	 */
	public function __construct(
		private readonly Einstellungen $einstellungen,
		private readonly GraphClient $graph,
		private readonly Protokoll $protokoll,
		private readonly Profilfelder $profilfelder,
		private readonly Profilfoto $profilfoto,
		private readonly Gruppen $gruppen
	) {
	}

	/**
	 * Vollständiger Abgleich.
	 *
	 * @param string $ausloeser Auslöser: 'cron', 'admin', 'cli', 'login' oder 'test'.
	 * @param bool   $probelauf Nur zählen, nichts ändern.
	 * @return array{status: string, angelegt: int, aktualisiert: int, deaktiviert: int, reaktiviert: int, unveraendert: int, fehler: string[], hinweise: string[], gruppen: array<string, int>|null, probelauf: bool}
	 */
	public function ausfuehren( string $ausloeser, bool $probelauf = false ): array {
		$ergebnis = array(
			'status'       => 'erfolg',
			'angelegt'     => 0,
			'aktualisiert' => 0,
			'deaktiviert'  => 0,
			'reaktiviert'  => 0,
			'unveraendert' => 0,
			'fehler'       => array(),
			'hinweise'     => array(),
			'gruppen'      => null, // Zähler des Gruppenabgleichs, null wenn ausgeschaltet oder nicht gelaufen.
			'probelauf'    => $probelauf,
		);

		if ( ! $this->sperre_setzen() ) {
			$ergebnis['status']   = 'uebersprungen';
			$ergebnis['fehler'][] = 'Es läuft bereits eine Synchronisierung.';
			$this->protokoll->schreiben( $ausloeser, $ergebnis );
			return $ergebnis;
		}

		try {
			$entra   = $this->graph->benutzer_abrufen();
			$gesehen = array();
			foreach ( $entra as $eintrag ) {
				if ( '' === $eintrag['objekt_id'] ) {
					continue;
				}
				$gesehen[ $eintrag['objekt_id'] ] = true;
				try {
					++$ergebnis[ $this->abgleichen( $eintrag, $probelauf ) ];
				} catch ( \Throwable $fehler ) {
					$ergebnis['fehler'][] = $eintrag['upn'] . ': ' . $fehler->getMessage();
				}
			}

			if ( $this->einstellungen->wert( 'fehlende_deaktivieren' ) ) {
				if ( array() === $entra ) {
					// Leere Antwort (falsche Gruppe, fehlende Berechtigung …) würde sonst alle Benutzer sperren.
					$ergebnis['fehler'][] = 'Graph lieferte keine Benutzer – Deaktivierung fehlender Benutzer übersprungen.';
				} else {
					foreach ( $this->verknuepfte_benutzer() as $benutzer_id => $objekt_id ) {
						if ( ! isset( $gesehen[ $objekt_id ] ) && $this->deaktivieren( get_userdata( $benutzer_id ), $probelauf ) ) {
							++$ergebnis['deaktiviert'];
						}
					}
				}
			}

			// Gruppen als Rollen: nach den Benutzern, damit neu angelegte Benutzer ihre Rollen gleich bekommen.
			if ( $this->einstellungen->wert( 'gruppen_als_rollen' ) ) {
				try {
					$gruppen                = $this->gruppen->abgleichen( $this->verknuepfte_benutzer(), $probelauf );
					$ergebnis['fehler']     = array_merge( $ergebnis['fehler'], $gruppen['warnungen'] );
					$ergebnis['gruppen']    = array_diff_key( $gruppen, array( 'warnungen' => true ) );
					$ergebnis['hinweise'][] = sprintf(
						'Gruppen: %d; Azure-Rollen %d angelegt, %d umbenannt, %d gelöscht; %d zugewiesen, %d entzogen.',
						$gruppen['gruppen'],
						$gruppen['angelegt'],
						$gruppen['umbenannt'],
						$gruppen['geloescht'],
						$gruppen['zugewiesen'],
						$gruppen['entzogen']
					);
				} catch ( GraphFehler $fehler ) {
					$ergebnis['fehler'][] = 'Gruppen: ' . $fehler->getMessage();
				}
			}

			if ( $ergebnis['fehler'] ) {
				$ergebnis['status'] = 'teilweise';
			}
		} catch ( GraphFehler $fehler ) {
			$ergebnis['status']   = 'fehler';
			$ergebnis['fehler'][] = $fehler->getMessage();
		} finally {
			$this->sperre_loesen();
		}

		$this->protokoll->schreiben( $ausloeser, $ergebnis );

		/**
		 * Nach jedem vollständigen Abgleich.
		 *
		 * @param array  $ergebnis  Zähler, Status und Fehler.
		 * @param string $ausloeser Auslöser.
		 */
		do_action( 'hbaes_azuresync_abgeschlossen', $ergebnis, $ausloeser );

		return $ergebnis;
	}

	/**
	 * Gleicht einen einzelnen, bereits verknüpften Benutzer ab (z. B. bei der Anmeldung).
	 * Graph-Fehler werden geschluckt, damit die Anmeldung nicht davon abhängt.
	 *
	 * @param \WP_User $benutzer  WordPress-Benutzer.
	 * @param string   $ausloeser Auslöser fürs Protokoll.
	 * @return string Aktion ('aktualisiert', 'deaktiviert', 'unveraendert' …) oder '' wenn nicht verknüpft/Fehler.
	 */
	public function benutzer_aktualisieren( \WP_User $benutzer, string $ausloeser = 'login' ): string {
		$objekt_id = (string) get_user_meta( $benutzer->ID, self::META_OBJEKT_ID, true );
		if ( '' === $objekt_id ) {
			return '';
		}
		try {
			$eintrag = $this->graph->benutzer_holen( $objekt_id );
		} catch ( GraphFehler ) {
			return '';
		}

		if ( null === $eintrag ) {
			$aktion = $this->einstellungen->wert( 'fehlende_deaktivieren' ) && $this->deaktivieren( $benutzer, false )
				? 'deaktiviert'
				: 'unveraendert';
		} else {
			$aktion = $this->abgleichen( $eintrag, false );
		}

		if ( 'unveraendert' !== $aktion ) {
			$ergebnis = array(
				'status' => 'erfolg',
				$aktion  => 1,
				'fehler' => array( $benutzer->user_login . ': ' . $aktion ),
			);
			$this->protokoll->schreiben( $ausloeser, $ergebnis );
		}
		return $aktion;
	}

	/**
	 * Ob ein Benutzer durch die Synchronisierung deaktiviert ist.
	 *
	 * @param int $benutzer_id Benutzer-ID.
	 * @return bool
	 */
	public static function ist_deaktiviert( int $benutzer_id ): bool {
		return (bool) get_user_meta( $benutzer_id, self::META_DEAKTIVIERT, true );
	}

	/**
	 * Gleicht einen Entra-Eintrag ab.
	 *
	 * @param array<string, mixed> $eintrag   Normalisierter Eintrag (GraphClient::normalisieren()).
	 * @param bool                 $probelauf Nichts ändern.
	 * @return string Name des Zählers im Ergebnis.
	 * @throws \RuntimeException Wenn der Benutzer nicht angelegt oder aktualisiert werden kann.
	 */
	private function abgleichen( array $eintrag, bool $probelauf ): string {
		$benutzer = $this->benutzer_finden( $eintrag, $probelauf );

		if ( ! $benutzer ) {
			if ( ! $eintrag['aktiv'] ) {
				return 'unveraendert';
			}
			if ( ! is_email( $eintrag['email'] ) ) {
				throw new \RuntimeException( 'keine gültige E-Mail-Adresse' );
			}
			if ( ! $probelauf ) {
				$this->zusatz_aktualisieren( $this->anlegen( $eintrag ), $eintrag, false );
			}
			return 'angelegt';
		}

		if ( ! $eintrag['aktiv'] ) {
			return $this->deaktivieren( $benutzer, $probelauf ) ? 'deaktiviert' : 'unveraendert';
		}

		$reaktiviert = $this->reaktivieren( $benutzer, $probelauf );
		$profil      = $this->profil_aktualisieren( $benutzer, $eintrag, $probelauf );
		$zusatz      = $this->zusatz_aktualisieren( $benutzer->ID, $eintrag, $probelauf );
		$geaendert   = $profil || $zusatz;
		if ( $reaktiviert ) {
			return 'reaktiviert';
		}
		return $geaendert ? 'aktualisiert' : 'unveraendert';
	}

	/**
	 * Übernimmt die zusätzlichen Profilfelder und (falls eingeschaltet) das Profilfoto.
	 *
	 * @param int                  $benutzer_id Benutzer-ID.
	 * @param array<string, mixed> $eintrag     Normalisierter Eintrag.
	 * @param bool                 $probelauf   Nichts ändern.
	 * @return bool Ob sich etwas geändert hat (bzw. ändern würde).
	 * @throws \RuntimeException Wenn das Profilfoto nicht übernommen werden kann (Profilfelder sind dann schon gespeichert).
	 */
	private function zusatz_aktualisieren( int $benutzer_id, array $eintrag, bool $probelauf ): bool {
		$geaendert = $this->profilfelder->aktualisieren( $benutzer_id, $eintrag, $probelauf );
		if ( ! $this->einstellungen->wert( 'profilfoto_uebernehmen' ) ) {
			return $geaendert;
		}
		try {
			return $this->profilfoto->aktualisieren( $benutzer_id, $eintrag['objekt_id'], $probelauf ) || $geaendert;
		} catch ( \RuntimeException $fehler ) {
			throw new \RuntimeException( esc_html( 'Profilfoto: ' . $fehler->getMessage() ), 0, $fehler ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- $fehler ist nur die Ursache.
		}
	}

	/**
	 * Sucht den WordPress-Benutzer zu einem Entra-Eintrag und verknüpft ihn bei Treffer über die E-Mail.
	 *
	 * @param array<string, mixed> $eintrag   Normalisierter Eintrag.
	 * @param bool                 $probelauf Nicht verknüpfen.
	 * @return \WP_User|null
	 */
	private function benutzer_finden( array $eintrag, bool $probelauf ): ?\WP_User {
		$treffer = get_users(
			array(
				'meta_key'   => self::META_OBJEKT_ID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $eintrag['objekt_id'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'number'     => 1,
			)
		);
		if ( $treffer ) {
			return $treffer[0];
		}

		$benutzer = '' !== $eintrag['email'] ? get_user_by( 'email', $eintrag['email'] ) : false;
		if ( ! $benutzer || '' !== (string) get_user_meta( $benutzer->ID, self::META_OBJEKT_ID, true ) ) {
			return null;
		}
		if ( ! $probelauf ) {
			update_user_meta( $benutzer->ID, self::META_OBJEKT_ID, $eintrag['objekt_id'] );
		}
		return $benutzer;
	}

	/**
	 * Legt einen WordPress-Benutzer an (zufälliges Passwort, keine E-Mail).
	 *
	 * @param array<string, mixed> $eintrag Normalisierter Eintrag.
	 * @return int Benutzer-ID.
	 * @throws \RuntimeException Bei Fehlern von wp_insert_user().
	 */
	private function anlegen( array $eintrag ): int {
		$id = wp_insert_user(
			array(
				'user_login'   => $this->login_ermitteln( $eintrag ),
				'user_pass'    => wp_generate_password( 32, true, true ),
				'user_email'   => $eintrag['email'],
				'first_name'   => $eintrag['vorname'],
				'last_name'    => $eintrag['nachname'],
				'display_name' => '' !== $eintrag['anzeigename'] ? $eintrag['anzeigename'] : $eintrag['email'],
				'role'         => (string) $this->einstellungen->wert( 'standardrolle' ),
			)
		);
		if ( is_wp_error( $id ) ) {
			throw new \RuntimeException( esc_html( $id->get_error_message() ) );
		}
		update_user_meta( $id, self::META_OBJEKT_ID, $eintrag['objekt_id'] );
		return $id;
	}

	/**
	 * Eindeutiger Login aus dem UPN (max. 60 Zeichen).
	 *
	 * @param array<string, mixed> $eintrag Normalisierter Eintrag.
	 * @return string
	 */
	private function login_ermitteln( array $eintrag ): string {
		$basis = substr( sanitize_user( '' !== $eintrag['upn'] ? $eintrag['upn'] : $eintrag['email'], true ), 0, 55 );
		$login = $basis;
		$i     = 2;
		while ( username_exists( $login ) ) {
			$login = $basis . '-' . $i;
			++$i;
		}
		return $login;
	}

	/**
	 * Übernimmt Name und E-Mail aus Entra ID.
	 *
	 * @param \WP_User             $benutzer  WordPress-Benutzer.
	 * @param array<string, mixed> $eintrag   Normalisierter Eintrag.
	 * @param bool                 $probelauf Nichts ändern.
	 * @return bool Ob sich etwas geändert hat (bzw. ändern würde).
	 * @throws \RuntimeException Wenn die E-Mail schon einem anderen Benutzer gehört oder das Speichern scheitert.
	 */
	private function profil_aktualisieren( \WP_User $benutzer, array $eintrag, bool $probelauf ): bool {
		$soll = array(
			'first_name'   => $eintrag['vorname'],
			'last_name'    => $eintrag['nachname'],
			'display_name' => '' !== $eintrag['anzeigename'] ? $eintrag['anzeigename'] : $benutzer->display_name,
		);
		if ( is_email( $eintrag['email'] ) ) {
			$soll['user_email'] = $eintrag['email'];
		}

		$aenderungen = array();
		foreach ( $soll as $feld => $wert ) {
			if ( (string) $benutzer->get( $feld ) !== (string) $wert ) {
				$aenderungen[ $feld ] = $wert;
			}
		}
		if ( ! $aenderungen || $probelauf ) {
			return (bool) $aenderungen;
		}

		if ( isset( $aenderungen['user_email'] ) ) {
			$besitzer = email_exists( $aenderungen['user_email'] );
			if ( $besitzer && $besitzer !== $benutzer->ID ) {
				throw new \RuntimeException( 'E-Mail-Adresse gehört bereits einem anderen Benutzer' );
			}
		}

		// Keine „E-Mail geändert“-Benachrichtigung an den Benutzer.
		add_filter( 'send_email_change_email', '__return_false' );
		$ergebnis = wp_update_user( array( 'ID' => $benutzer->ID ) + $aenderungen );
		remove_filter( 'send_email_change_email', '__return_false' );
		if ( is_wp_error( $ergebnis ) ) {
			throw new \RuntimeException( esc_html( $ergebnis->get_error_message() ) );
		}
		return true;
	}

	/**
	 * Entzieht alle Rollen, merkt sie sich und beendet alle Sitzungen. Administratoren bleiben unangetastet.
	 *
	 * @param \WP_User|false $benutzer  WordPress-Benutzer.
	 * @param bool           $probelauf Nichts ändern.
	 * @return bool Ob deaktiviert wurde (bzw. würde).
	 */
	private function deaktivieren( \WP_User|false $benutzer, bool $probelauf ): bool {
		if ( ! $benutzer || self::ist_deaktiviert( $benutzer->ID ) || $this->geschuetzt( $benutzer ) ) {
			return false;
		}
		if ( ! $probelauf ) {
			update_user_meta( $benutzer->ID, self::META_ROLLEN, array_values( $benutzer->roles ) );
			$benutzer->set_role( '' );
			update_user_meta( $benutzer->ID, self::META_DEAKTIVIERT, 1 );
			\WP_Session_Tokens::get_instance( $benutzer->ID )->destroy_all();
		}
		return true;
	}

	/**
	 * Stellt die gemerkten Rollen wieder her (sonst die Standardrolle).
	 *
	 * @param \WP_User $benutzer  WordPress-Benutzer.
	 * @param bool     $probelauf Nichts ändern.
	 * @return bool Ob reaktiviert wurde (bzw. würde).
	 */
	private function reaktivieren( \WP_User $benutzer, bool $probelauf ): bool {
		if ( ! self::ist_deaktiviert( $benutzer->ID ) ) {
			return false;
		}
		if ( ! $probelauf ) {
			$rollen = get_user_meta( $benutzer->ID, self::META_ROLLEN, true );
			$rollen = is_array( $rollen ) && $rollen ? $rollen : array( (string) $this->einstellungen->wert( 'standardrolle' ) );
			$benutzer->set_role( '' );
			foreach ( $rollen as $rolle ) {
				// Rollen, die es inzwischen nicht mehr gibt (z. B. Azure-Rolle einer gelöschten Gruppe), auslassen.
				if ( wp_roles()->is_role( (string) $rolle ) ) {
					$benutzer->add_role( (string) $rolle );
				}
			}
			delete_user_meta( $benutzer->ID, self::META_ROLLEN );
			delete_user_meta( $benutzer->ID, self::META_DEAKTIVIERT );
		}
		return true;
	}

	/**
	 * Administratoren (und Super-Admins) werden nie deaktiviert.
	 *
	 * @param \WP_User $benutzer WordPress-Benutzer.
	 * @return bool
	 */
	private function geschuetzt( \WP_User $benutzer ): bool {
		return in_array( 'administrator', $benutzer->roles, true ) || is_super_admin( $benutzer->ID );
	}

	/**
	 * Alle mit Entra ID verknüpften WordPress-Benutzer.
	 *
	 * @return array<int, string> Benutzer-ID => Objekt-ID.
	 */
	private function verknuepfte_benutzer(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$zeilen    = $wpdb->get_results(
			$wpdb->prepare( "SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s", self::META_OBJEKT_ID )
		);
		$zuordnung = array();
		foreach ( (array) $zeilen as $zeile ) {
			$zuordnung[ (int) $zeile->user_id ] = (string) $zeile->meta_value;
		}

		/**
		 * Filtert die Benutzer, die bei „fehlende deaktivieren“ geprüft werden (Tests schränken hier auf Testbenutzer ein).
		 *
		 * @param array<int, string> $zuordnung Benutzer-ID => Objekt-ID.
		 */
		return (array) apply_filters( 'hbaes_azuresync_verknuepfte_benutzer', $zuordnung );
	}

	/**
	 * Setzt die Sperre atomar über add_option(); räumt verwaiste Sperren ab.
	 *
	 * @return bool Ob die Sperre gesetzt wurde.
	 */
	private function sperre_setzen(): bool {
		if ( add_option( self::SPERRE, time(), '', false ) ) {
			return true;
		}
		$seit = (int) get_option( self::SPERRE );
		if ( $seit > 0 && time() - $seit > self::SPERRE_DAUER ) {
			delete_option( self::SPERRE );
			return add_option( self::SPERRE, time(), '', false );
		}
		return false;
	}

	/**
	 * Hebt die Sperre auf.
	 *
	 * @return void
	 */
	private function sperre_loesen(): void {
		delete_option( self::SPERRE );
	}
}
