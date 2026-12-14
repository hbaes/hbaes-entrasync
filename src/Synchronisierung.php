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

	/** Unix-Zeit der Deaktivierung (Grundlage der Löschfrist). */
	public const META_DEAKTIVIERT_SEIT = 'hbaes_azuresync_deaktiviert_seit';

	/** Deaktivierte Benutzer werden frühestens nach so vielen Tagen gelöscht (Filter hbaes_azuresync_loeschfrist). */
	public const LOESCHFRIST_TAGE = 30;

	/** Option als Sperre gegen parallele Läufe (Cron + Admin + CLI). */
	public const SPERRE = 'hbaes_azuresync_sperre';

	/** Nach dieser Zeit gilt eine Sperre als verwaist. */
	private const SPERRE_DAUER = 15 * MINUTE_IN_SECONDS;

	/**
	 * Anzahl der Benutzer, denen im laufenden Abgleich die Standardrolle ergänzt wurde (für den Hinweis).
	 *
	 * @var int
	 */
	private int $rollen_ergaenzt = 0;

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
	 * @return array{status: string, angelegt: int, aktualisiert: int, deaktiviert: int, reaktiviert: int, geloescht: int, unveraendert: int, fehler: string[], hinweise: string[], gruppen: array<string, int>|null, probelauf: bool}
	 */
	public function ausfuehren( string $ausloeser, bool $probelauf = false ): array {
		$ergebnis              = self::leeres_ergebnis( $probelauf );
		$this->rollen_ergaenzt = 0;

		if ( ! $this->sperre_setzen() ) {
			$ergebnis['status']   = 'uebersprungen';
			$ergebnis['fehler'][] = 'Es läuft bereits eine Synchronisierung.';
			$this->protokoll->schreiben( $ausloeser, $ergebnis );
			return $ergebnis;
		}

		try {
			$alle  = $this->graph->benutzer_abrufen();
			$entra = array_values( array_filter( $alle, array( $this->einstellungen, 'benutzer_zugelassen' ) ) );
			if ( count( $entra ) < count( $alle ) ) {
				$ergebnis['hinweise'][] = sprintf( 'Benutzer: %d von %d durch White-/Blacklist ausgeschlossen.', count( $alle ) - count( $entra ), count( $alle ) );
			}
			$gesehen        = array();
			$nicht_angelegt = 0;
			foreach ( $entra as $eintrag ) {
				if ( '' === $eintrag['objekt_id'] ) {
					continue;
				}
				$gesehen[ $eintrag['objekt_id'] ] = true;
				try {
					$aktion = $this->abgleichen( $eintrag, $probelauf );
					if ( 'nicht_angelegt' === $aktion ) {
						++$nicht_angelegt;
						$aktion = 'unveraendert';
					}
					++$ergebnis[ $aktion ];
				} catch ( \Throwable $fehler ) {
					$ergebnis['fehler'][] = $eintrag['upn'] . ': ' . $fehler->getMessage();
				}
			}
			if ( $nicht_angelegt > 0 ) {
				$ergebnis['hinweise'][] = sprintf( 'Benutzer: %d ohne WordPress-Konto nicht angelegt (Option „Neue Benutzer anlegen“ ist aus).', $nicht_angelegt );
			}
			if ( $this->rollen_ergaenzt > 0 ) {
				$ergebnis['hinweise'][] = sprintf( 'Benutzer: %d ohne Rolle bekamen die Standardrolle „%s“.', $this->rollen_ergaenzt, (string) $this->einstellungen->wert( 'standardrolle' ) );
			}

			if ( $this->einstellungen->wert( 'fehlende_deaktivieren' ) ) {
				if ( array() === $entra ) {
					// Leere Antwort (falsche Gruppe, fehlende Berechtigung, Tippfehler in der Whitelist …) würde sonst alle
					// Benutzer sperren.
					$ergebnis['fehler'][] = array() === $alle
						? 'Graph lieferte keine Benutzer – Deaktivierung fehlender Benutzer übersprungen.'
						: 'White-/Blacklist schließt alle Benutzer aus – Deaktivierung fehlender Benutzer übersprungen.';
				} else {
					foreach ( $this->verknuepfte_benutzer() as $benutzer_id => $objekt_id ) {
						if ( ! isset( $gesehen[ $objekt_id ] ) && $this->deaktivieren( get_userdata( $benutzer_id ), $probelauf ) ) {
							++$ergebnis['deaktiviert'];
						}
					}
				}
			}

			// Deaktivierte Benutzer ohne Rolle und ohne Inhalte löschen (nach dem Deaktivieren, vor den Gruppen).
			if ( $this->einstellungen->wert( 'deaktivierte_loeschen' ) ) {
				$geloescht             = $this->deaktivierte_loeschen( $probelauf );
				$ergebnis['geloescht'] = count( $geloescht );
				if ( $geloescht ) {
					$ergebnis['hinweise'][] = sprintf( 'Gelöscht (seit mindestens %d Tagen deaktiviert, ohne Inhalte): ', intdiv( self::loeschfrist(), DAY_IN_SECONDS ) ) . implode( ', ', $geloescht );
				}
			}

			// Gruppen als Rollen: nach den Benutzern, damit neu angelegte Benutzer ihre Rollen gleich bekommen.
			if ( $this->einstellungen->wert( 'gruppen_als_rollen' ) ) {
				$this->gruppen_schritt( $ergebnis, $probelauf );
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
	 * Nur Gruppenabgleich: Azure-Rollen und Zuweisungen der vorhandenen, verknüpften Benutzer. Benutzer werden weder
	 * angelegt noch aktualisiert oder deaktiviert.
	 *
	 * @param string $ausloeser Auslöser: 'admin', 'cli' oder 'test'.
	 * @param bool   $probelauf Nur zählen, nichts ändern.
	 * @return array<string, mixed> Ergebnis wie ausfuehren(), mit 'nur_gruppen' => true.
	 */
	public function gruppen_ausfuehren( string $ausloeser, bool $probelauf = false ): array {
		$ergebnis                = self::leeres_ergebnis( $probelauf );
		$ergebnis['nur_gruppen'] = true;

		if ( ! $this->einstellungen->wert( 'gruppen_als_rollen' ) ) {
			$ergebnis['status']   = 'fehler';
			$ergebnis['fehler'][] = 'Gruppen als Rollen ist ausgeschaltet.';
			return $ergebnis;
		}
		if ( ! $this->sperre_setzen() ) {
			$ergebnis['status']   = 'uebersprungen';
			$ergebnis['fehler'][] = 'Es läuft bereits eine Synchronisierung.';
			$this->protokoll->schreiben( $ausloeser, $ergebnis );
			return $ergebnis;
		}

		try {
			$ergebnis['hinweise'][] = 'Nur Gruppenabgleich.';
			$this->gruppen_schritt( $ergebnis, $probelauf );
			if ( null === $ergebnis['gruppen'] ) {
				$ergebnis['status'] = 'fehler';
			} elseif ( $ergebnis['fehler'] ) {
				$ergebnis['status'] = 'teilweise';
			}
		} finally {
			$this->sperre_loesen();
		}

		$this->protokoll->schreiben( $ausloeser, $ergebnis );
		return $ergebnis;
	}

	/**
	 * Leeres Ergebnis eines Laufs.
	 *
	 * @param bool $probelauf Probelauf.
	 * @return array<string, mixed>
	 */
	private static function leeres_ergebnis( bool $probelauf ): array {
		return array(
			'status'       => 'erfolg',
			'angelegt'     => 0,
			'aktualisiert' => 0,
			'deaktiviert'  => 0,
			'reaktiviert'  => 0,
			'geloescht'    => 0,
			'unveraendert' => 0,
			'fehler'       => array(),
			'hinweise'     => array(),
			'gruppen'      => null, // Zähler des Gruppenabgleichs, null wenn ausgeschaltet oder nicht gelaufen.
			'nur_gruppen'  => false,
			'probelauf'    => $probelauf,
		);
	}

	/**
	 * Gruppenabgleich als Teil eines Laufs. Ein Graph-Fehler landet in den Fehlern, 'gruppen' bleibt dann null.
	 *
	 * @param array<string, mixed> $ergebnis  Ergebnis (wird ergänzt).
	 * @param bool                 $probelauf Nichts ändern.
	 * @return void
	 */
	private function gruppen_schritt( array &$ergebnis, bool $probelauf ): void {
		try {
			$gruppen             = $this->gruppen->abgleichen( $this->verknuepfte_benutzer(), $probelauf );
			$ergebnis['fehler']  = array_merge( $ergebnis['fehler'], $gruppen['warnungen'] );
			$ergebnis['gruppen'] = array_diff_key( $gruppen, array( 'warnungen' => true ) );
			if ( $gruppen['ausgeschlossen'] > 0 ) {
				$ergebnis['hinweise'][] = sprintf( 'Gruppen: %d durch White-/Blacklist ausgeschlossen.', $gruppen['ausgeschlossen'] );
			}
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

		// Durch White-/Blacklist ausgeschlossene Benutzer behandelt nur der vollständige Abgleich.
		if ( null !== $eintrag && ! $this->einstellungen->benutzer_zugelassen( $eintrag ) ) {
			return 'unveraendert';
		}

		$hinweise = array();
		if ( null === $eintrag ) {
			$aktion = $this->einstellungen->wert( 'fehlende_deaktivieren' ) && $this->deaktivieren( $benutzer, false )
				? 'deaktiviert'
				: 'unveraendert';
		} else {
			$aktion = $this->abgleichen( $eintrag, false );

			// Azure-Rollen dieses Benutzers (Gruppen per transitiveMemberOf). Fehler dürfen die Anmeldung nicht stören.
			if ( $this->einstellungen->wert( 'gruppen_als_rollen' ) && 'deaktiviert' !== $aktion ) {
				try {
					$z = $this->gruppen->benutzer_abgleichen( get_userdata( $benutzer->ID ), $objekt_id, false );
					if ( $z['angelegt'] + $z['zugewiesen'] + $z['entzogen'] > 0 ) {
						$hinweise[] = sprintf( 'Gruppen: Azure-Rollen %d angelegt; %d zugewiesen, %d entzogen.', $z['angelegt'], $z['zugewiesen'], $z['entzogen'] );
						$aktion     = 'unveraendert' === $aktion ? 'aktualisiert' : $aktion;
					}
				} catch ( GraphFehler ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
					// Anmeldung nicht von Graph abhängig machen, der nächste vollständige Abgleich holt es nach.
				}
			}
		}

		if ( 'unveraendert' !== $aktion ) {
			$ergebnis = array(
				'status'   => 'erfolg',
				$aktion    => 1,
				'fehler'   => array( $benutzer->user_login . ': ' . $aktion ),
				'hinweise' => $hinweise,
			);
			$this->protokoll->schreiben( $ausloeser, $ergebnis );
		}
		return $aktion;
	}

	/**
	 * SSO: WordPress-Konto zu einer Entra-Objekt-ID. Ein verknüpftes Konto wird direkt verwendet. Sonst wird wie beim
	 * Abgleich verknüpft oder angelegt, nur wenn der Benutzer die Filter passiert (Gruppe, White-/Blacklist) und
	 * „Neue Benutzer anlegen“ an ist.
	 *
	 * @param string $objekt_id Objekt-ID aus dem ID-Token (oid).
	 * @return \WP_User|\WP_Error Fehlercodes: sso_deaktiviert, sso_kein_konto, sso_nicht_verfuegbar.
	 */
	public function sso_benutzer( string $objekt_id ): \WP_User|\WP_Error {
		$benutzer = $this->benutzer_zu_objekt_id( $objekt_id );
		if ( ! $benutzer ) {
			try {
				$benutzer = $this->sso_verknuepfen( $objekt_id );
			} catch ( GraphFehler ) {
				return new \WP_Error( 'sso_nicht_verfuegbar' );
			} catch ( \RuntimeException ) {
				// Anlegen gescheitert (z. B. keine gültige E-Mail) oder nur das Profilfoto: dann gibt es das Konto schon.
				$benutzer = $this->benutzer_zu_objekt_id( $objekt_id );
			}
		}
		if ( ! $benutzer ) {
			return new \WP_Error( 'sso_kein_konto' );
		}
		if ( self::ist_deaktiviert( $benutzer->ID ) ) {
			return new \WP_Error( 'sso_deaktiviert' );
		}
		return $benutzer;
	}

	/**
	 * SSO: verknüpft bzw. legt das Konto zu einer Objekt-ID an, wenn die Filter es zulassen.
	 *
	 * @param string $objekt_id Objekt-ID.
	 * @return \WP_User|null
	 * @throws GraphFehler       Wenn Graph nicht erreichbar ist.
	 * @throws \RuntimeException Wenn das Anlegen scheitert.
	 */
	private function sso_verknuepfen( string $objekt_id ): ?\WP_User {
		$eintrag = $this->graph->benutzer_holen( $objekt_id );
		if ( null === $eintrag || ! $eintrag['aktiv'] || ! $this->einstellungen->benutzer_zugelassen( $eintrag ) ) {
			return null;
		}
		$gruppe = strtolower( (string) $this->einstellungen->wert( 'gruppe_id' ) );
		if ( '' !== $gruppe && ! in_array( $gruppe, array_map( static fn( $g ) => strtolower( $g['objekt_id'] ), $this->graph->benutzer_gruppen( $objekt_id ) ), true ) ) {
			return null;
		}

		$aktion = $this->abgleichen( $eintrag, false );
		if ( 'nicht_angelegt' === $aktion ) {
			return null;
		}
		$benutzer = $this->benutzer_zu_objekt_id( $objekt_id );
		if ( $benutzer && 'unveraendert' !== $aktion ) {
			$this->protokoll->schreiben(
				'sso',
				array(
					'status' => 'erfolg',
					$aktion  => 1,
					'fehler' => array( $benutzer->user_login . ': ' . $aktion . ' (Anmeldung mit Microsoft)' ),
				)
			);
		}
		return $benutzer;
	}

	/**
	 * Verknüpftes Konto zu einer Objekt-ID.
	 *
	 * @param string $objekt_id Objekt-ID.
	 * @return \WP_User|null
	 */
	private function benutzer_zu_objekt_id( string $objekt_id ): ?\WP_User {
		if ( '' === $objekt_id ) {
			return null;
		}
		$treffer = get_users(
			array(
				'meta_key'   => self::META_OBJEKT_ID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $objekt_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'number'     => 1,
			)
		);
		return $treffer ? $treffer[0] : null;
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
			if ( ! $this->einstellungen->wert( 'benutzer_anlegen' ) ) {
				return 'nicht_angelegt';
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
		// Im Probelauf hat ein (noch) deaktivierter Benutzer keine Rollen, die Reaktivierung stellt sie erst her.
		$rolle     = ! ( $reaktiviert && $probelauf ) && $this->hauptrolle_ergaenzen( $benutzer, $probelauf );
		$profil    = $this->profil_aktualisieren( $benutzer, $eintrag, $probelauf );
		$zusatz    = $this->zusatz_aktualisieren( $benutzer->ID, $eintrag, $probelauf );
		$geaendert = $rolle || $profil || $zusatz;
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
	 * Sucht den WordPress-Benutzer zu einem Entra-Eintrag. Reihenfolge: Objekt-ID (Meta), Kontenzuordnung aus den
	 * Einstellungen, E-Mail, Benutzername (nur mit Option „login_zuordnen“). Ein Treffer ohne Objekt-ID wird verknüpft
	 * (nicht im Probelauf). Bereits mit einem anderen Entra-Objekt verknüpfte Konten werden nie übernommen.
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

		$benutzer = $this->kandidat( $eintrag );
		if ( ! $benutzer || '' !== (string) get_user_meta( $benutzer->ID, self::META_OBJEKT_ID, true ) ) {
			return null;
		}
		if ( ! $probelauf ) {
			update_user_meta( $benutzer->ID, self::META_OBJEKT_ID, $eintrag['objekt_id'] );
		}
		return $benutzer;
	}

	/**
	 * Kandidat für die Verknüpfung (ohne Prüfung, ob er schon verknüpft ist).
	 *
	 * @param array<string, mixed> $eintrag Normalisierter Eintrag.
	 * @return \WP_User|null
	 */
	private function kandidat( array $eintrag ): ?\WP_User {
		// 1. Kontenzuordnung aus den Einstellungen (explizit, hat Vorrang).
		$zuordnung = $this->einstellungen->kontenzuordnung();
		foreach ( array( $eintrag['objekt_id'], $eintrag['upn'], $eintrag['email'] ) as $schluessel ) {
			$schluessel = strtolower( (string) $schluessel );
			if ( '' !== $schluessel && isset( $zuordnung[ $schluessel ] ) ) {
				$benutzer = get_user_by( 'login', $zuordnung[ $schluessel ] );
				return $benutzer ? $benutzer : null;
			}
		}

		// 2. E-Mail.
		$benutzer = '' !== $eintrag['email'] ? get_user_by( 'email', $eintrag['email'] ) : false;
		if ( $benutzer ) {
			return $benutzer;
		}

		// 3. Benutzername = UPN oder Teil des UPN vor dem @ (nur wenn eindeutig).
		if ( ! $this->einstellungen->wert( 'login_zuordnen' ) || '' === $eintrag['upn'] ) {
			return null;
		}
		$treffer = array();
		foreach ( array_unique( array( $eintrag['upn'], (string) strstr( $eintrag['upn'], '@', true ) ) ) as $login ) {
			$benutzer = '' !== $login ? get_user_by( 'login', $login ) : false;
			if ( $benutzer ) {
				$treffer[ $benutzer->ID ] = $benutzer;
			}
		}
		return 1 === count( $treffer ) ? reset( $treffer ) : null;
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
			update_user_meta( $benutzer->ID, self::META_DEAKTIVIERT_SEIT, time() );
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
			delete_user_meta( $benutzer->ID, self::META_DEAKTIVIERT_SEIT );
		}
		return true;
	}

	/**
	 * Ergänzt die Standardrolle, wenn ein aktiver, verknüpfter Benutzer keine Rolle außer Azure-Rollen hat.
	 * Vorhandene Rollen bleiben unverändert.
	 *
	 * @param \WP_User $benutzer  WordPress-Benutzer.
	 * @param bool     $probelauf Nichts ändern.
	 * @return bool Ob die Rolle ergänzt wurde (bzw. würde).
	 */
	private function hauptrolle_ergaenzen( \WP_User $benutzer, bool $probelauf ): bool {
		$rolle = (string) $this->einstellungen->wert( 'standardrolle' );
		if ( ! wp_roles()->is_role( $rolle ) || self::ist_deaktiviert( $benutzer->ID ) || is_super_admin( $benutzer->ID ) ) {
			return false;
		}
		foreach ( $benutzer->roles as $vorhanden ) {
			if ( ! str_starts_with( (string) $vorhanden, Gruppen::ROLLEN_PRAEFIX ) ) {
				return false;
			}
		}
		if ( ! $probelauf ) {
			$benutzer->add_role( $rolle );
		}
		++$this->rollen_ergaenzt;
		return true;
	}

	/**
	 * Löschfrist in Sekunden.
	 *
	 * @return int
	 */
	public static function loeschfrist(): int {
		/**
		 * Filtert, wie lange ein Benutzer mindestens deaktiviert sein muss, bevor er gelöscht wird.
		 *
		 * @param int $sekunden Standard: LOESCHFRIST_TAGE Tage.
		 */
		return max( 0, (int) apply_filters( 'hbaes_azuresync_loeschfrist', self::LOESCHFRIST_TAGE * DAY_IN_SECONDS ) );
	}

	/**
	 * Löscht verknüpfte Benutzer, die durch das Plugin seit mindestens loeschfrist() deaktiviert sind, keine Rolle haben
	 * und keine Inhalte (Beiträge aller Typen und Status, Kommentare). Administratoren und Super-Admins nie.
	 *
	 * Deaktivierte ohne Zeitpunkt (deaktiviert vor Version 1.2.0) bekommen ihn jetzt, die Frist beginnt also erst hier.
	 *
	 * @param bool $probelauf Nur ermitteln, nichts löschen.
	 * @return string[] Login-Namen der gelöschten (bzw. zu löschenden) Benutzer.
	 */
	public function deaktivierte_loeschen( bool $probelauf ): array {
		require_once ABSPATH . 'wp-admin/includes/user.php';

		$geloescht = array();
		foreach ( array_keys( $this->verknuepfte_benutzer() ) as $benutzer_id ) {
			$benutzer = get_userdata( $benutzer_id );
			if ( ! $benutzer || ! self::ist_deaktiviert( $benutzer->ID ) || $benutzer->roles || $this->geschuetzt( $benutzer ) ) {
				continue;
			}
			$seit = (int) get_user_meta( $benutzer->ID, self::META_DEAKTIVIERT_SEIT, true );
			if ( $seit <= 0 ) {
				if ( ! $probelauf ) {
					update_user_meta( $benutzer->ID, self::META_DEAKTIVIERT_SEIT, time() );
				}
				continue;
			}
			if ( time() - $seit < self::loeschfrist() || self::hat_inhalte( $benutzer->ID ) ) {
				continue;
			}
			// Ohne Inhalte gibt es nichts neu zuzuordnen. Das Profilfoto entfernt Profilfoto über delete_user.
			if ( $probelauf || wp_delete_user( $benutzer->ID ) ) {
				$geloescht[] = $benutzer->user_login;
			}
		}
		return $geloescht;
	}

	/**
	 * Ob ein Benutzer Inhalte hat: Beiträge (alle Typen und Status, auch Seiten, Medien, Entwürfe) oder Kommentare.
	 *
	 * @param int $benutzer_id Benutzer-ID.
	 * @return bool
	 */
	public static function hat_inhalte( int $benutzer_id ): bool {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$inhalte = (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE post_author = %d LIMIT 1', $wpdb->posts, $benutzer_id ) )
			|| (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE user_id = %d LIMIT 1', $wpdb->comments, $benutzer_id ) );
		// phpcs:enable

		/**
		 * Filtert, ob ein deaktivierter Benutzer Inhalte hat und deshalb nicht gelöscht wird.
		 *
		 * @param bool $inhalte     Beiträge oder Kommentare vorhanden.
		 * @param int  $benutzer_id Benutzer-ID.
		 */
		return (bool) apply_filters( 'hbaes_azuresync_hat_inhalte', $inhalte, $benutzer_id );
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
