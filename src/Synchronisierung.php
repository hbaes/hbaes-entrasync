<?php
/**
 * Abgleich der Entra-ID-Benutzer mit den WordPress-Benutzern.
 *
 * @package HbaesEntraSync
 */

namespace Hbaes\EntraSync;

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

	public const META_OBJEKT_ID   = 'hbaes_entrasync_objekt_id';
	public const META_DEAKTIVIERT = 'hbaes_entrasync_deaktiviert';
	public const META_ROLLEN      = 'hbaes_entrasync_vorherige_rollen';

	/** Unix-Zeit der Deaktivierung (Grundlage der Löschfrist). */
	public const META_DEAKTIVIERT_SEIT = 'hbaes_entrasync_deaktiviert_seit';

	/**
	 * Spur gesperrter Benutzer: bleibt bei der Deinstallation stehen, damit eine Neuinstallation das Konto wieder
	 * verknüpfen kann, statt ein zweites anzulegen.
	 */
	public const META_GESPERRT_OBJEKT_ID = 'hbaes_entrasync_gesperrt_objekt_id';
	public const META_GESPERRT_EMAIL     = 'hbaes_entrasync_gesperrt_email';
	public const META_GESPERRT_ROLLEN    = 'hbaes_entrasync_gesperrt_rollen';
	public const META_GESPERRT_SEIT      = 'hbaes_entrasync_gesperrt_seit';

	/** Deaktivierte Benutzer werden frühestens nach so vielen Tagen gelöscht (Filter hbaes_entrasync_loeschfrist). */
	public const LOESCHFRIST_TAGE = 30;

	/** Option als Sperre gegen parallele Läufe (Cron + Admin + CLI). */
	public const SPERRE = 'hbaes_entrasync_sperre';

	/** Nach dieser Zeit gilt eine Sperre als verwaist. */
	private const SPERRE_DAUER = 15 * MINUTE_IN_SECONDS;

	/** Höchstens so viele Einträge je Detailzeile im Protokoll, der Rest wird nur gezählt. */
	public const MAX_DETAILS = 100;

	/** Auslöser, nach deren Abbruch wegen Drosselung ein Nachlauf geplant wird (nicht bei Tests und Anmeldung). */
	public const NACHLAUF_AUSLOESER = array( 'cron', 'admin', 'cli', 'nachlauf' );

	/** Auslöser des Einzelabgleichs, die nach Drosselung einen Nachlauf je Benutzer planen (nie test). */
	public const EINZEL_NACHLAUF_AUSLOESER = array( 'login', 'nachlauf' );

	/** Auslöser, bei denen ein Mensch auf die Antwort wartet: bei Drosselung nie warten, sondern abbrechen. */
	public const SOFORT_AUSLOESER = array( 'login', 'sso' );

	/** Höchste Wartezeit bei Drosselung in Sekunden, wenn ein Administrator im Backend wartet (Tab Entra ID). */
	public const ADMIN_WARTEZEIT = 10;

	/** Einmaliger Cron für den Button „Jetzt synchronisieren“ (Argumente: Benutzer-ID, nur Gruppen, Probelauf). */
	public const HINTERGRUND_HOOK = 'hbaes_entrasync_hintergrund';

	/** Transient: Button-Lauf im Hintergrund geplant oder unterwegs (Benutzer, Art, Startzeit). */
	public const HINTERGRUND_MERKER = 'hbaes_entrasync_hintergrund';

	/** Präfix des Transients mit dem Ergebnis eines Button-Laufs (+ Benutzer-ID). */
	public const ERGEBNIS_TRANSIENT = 'hbaes_entrasync_ergebnis_';

	/** Reihenfolge der Detailzeilen im Protokoll (weitere Arten, z. B. aus Gruppen, folgen danach). */
	private const DETAIL_ARTEN = array( 'Angelegt', 'Wiederhergestellt', 'Reaktiviert', 'Aktualisiert', 'Deaktiviert', 'Standardrolle ergänzt', 'Rollen zugewiesen', 'Rollen entzogen' );

	/**
	 * Anzahl der Benutzer, denen im laufenden Abgleich die Standardrolle ergänzt wurde (für den Hinweis).
	 *
	 * @var int
	 */
	private int $rollen_ergaenzt = 0;

	/**
	 * Durch die Rollenzuordnung im laufenden Abgleich zugewiesene bzw. entzogene Rollen (für den Hinweis).
	 *
	 * @var array{zugewiesen: int, entzogen: int}
	 */
	private array $rollen_zaehler = array(
		'zugewiesen' => 0,
		'entzogen'   => 0,
	);

	/**
	 * Einzelheiten des laufenden Abgleichs für das Protokoll: Art (z. B. „Rollen entzogen“) => Einträge.
	 *
	 * @var array<string, string[]>
	 */
	private array $details = array();

	/**
	 * Sekunden bis zu einem neuen Versuch, wenn Graph im laufenden Abgleich wegen Drosselung abgebrochen hat (0 = nein).
	 *
	 * @var int
	 */
	private int $nachlauf = 0;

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
		$ergebnis = self::leeres_ergebnis( $probelauf );
		$this->rollen_zaehler_zuruecksetzen();
		$this->graph->wartezeit_zuruecksetzen( self::wartezeit( $ausloeser ) );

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
			$mitglieder     = $this->zuordnungs_mitglieder( $ergebnis );
			foreach ( $entra as $eintrag ) {
				if ( '' === $eintrag['objekt_id'] ) {
					continue;
				}
				$gesehen[ $eintrag['objekt_id'] ] = true;
				try {
					$aktion = $this->abgleichen( $eintrag, $probelauf, self::gruppen_von( $mitglieder, $eintrag['objekt_id'] ) );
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
			$this->rollen_hinweise( $ergebnis );

			if ( $this->einstellungen->wert( 'fehlende_deaktivieren' ) ) {
				if ( array() === $entra ) {
					// Leere Antwort (falsche Gruppe, fehlende Berechtigung, Tippfehler in der Whitelist …) würde sonst alle
					// Benutzer sperren.
					$ergebnis['fehler'][] = array() === $alle
						? 'Graph lieferte keine Benutzer – Deaktivierung fehlender Benutzer übersprungen.'
						: 'White-/Blacklist schließt alle Benutzer aus – Deaktivierung fehlender Benutzer übersprungen.';
				} else {
					foreach ( $this->verknuepfte_benutzer() as $benutzer_id => $objekt_id ) {
						$benutzer = get_userdata( $benutzer_id );
						if ( ! isset( $gesehen[ $objekt_id ] ) && $this->deaktivieren( $benutzer, $probelauf ) ) {
							++$ergebnis['deaktiviert'];
							$this->detail( 'Deaktiviert', $benutzer->user_login . ' (fehlt in Entra ID)' );
						}
					}
				}
			}

			// Deaktivierte Benutzer ohne Rolle und ohne Inhalte löschen (nach dem Deaktivieren, vor den Gruppen).
			if ( $this->einstellungen->wert( 'deaktivierte_loeschen' ) ) {
				$geloescht             = $this->deaktivierte_loeschen( $probelauf );
				$ergebnis['geloescht'] = count( $geloescht );
				if ( $geloescht ) {
					$ergebnis['hinweise'][] = sprintf( 'Gelöscht (seit mindestens %d Tagen deaktiviert, ohne Inhalte): ', intdiv( $this->aktuelle_loeschfrist(), DAY_IN_SECONDS ) ) . implode( ', ', $geloescht );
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
			$this->drosselung_merken( $fehler );
		} finally {
			$this->sperre_loesen();
		}

		if ( $this->nachlauf > 0 && in_array( $ausloeser, self::NACHLAUF_AUSLOESER, true ) && ! $probelauf ) {
			$zeitpunkt              = self::nachlauf_planen( $this->nachlauf );
			$ergebnis['hinweise'][] = sprintf( 'Graph drosselt: Nachlauf geplant für %s UTC.', gmdate( 'Y-m-d H:i', $zeitpunkt ) );
		}
		$ergebnis['details'] = $this->details_zeilen();
		$this->protokoll->schreiben( $ausloeser, $ergebnis );

		/**
		 * Nach jedem vollständigen Abgleich.
		 *
		 * @param array  $ergebnis  Zähler, Status und Fehler.
		 * @param string $ausloeser Auslöser.
		 */
		do_action( 'hbaes_entrasync_abgeschlossen', $ergebnis, $ausloeser );

		return $ergebnis;
	}

	/**
	 * Nur Gruppenabgleich: Entra-Rollen, Zuweisungen und Rollenzuordnung der vorhandenen, verknüpften Benutzer.
	 * Benutzer werden weder angelegt noch aktualisiert oder deaktiviert.
	 *
	 * @param string $ausloeser Auslöser: 'admin', 'cli' oder 'test'.
	 * @param bool   $probelauf Nur zählen, nichts ändern.
	 * @return array<string, mixed> Ergebnis wie ausfuehren(), mit 'nur_gruppen' => true.
	 */
	public function gruppen_ausfuehren( string $ausloeser, bool $probelauf = false ): array {
		$ergebnis                = self::leeres_ergebnis( $probelauf );
		$ergebnis['nur_gruppen'] = true;
		$this->rollen_zaehler_zuruecksetzen();
		$this->graph->wartezeit_zuruecksetzen( self::wartezeit( $ausloeser ) );

		$als_rollen = (bool) $this->einstellungen->wert( 'gruppen_als_rollen' );
		$zuordnung  = (bool) $this->einstellungen->rollenzuordnung();
		if ( ! $als_rollen && ! $zuordnung ) {
			$ergebnis['status']   = 'fehler';
			$ergebnis['fehler'][] = 'Gruppen als Rollen ist ausgeschaltet und die Rollenzuordnung ist leer.';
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
			$erfolg                 = false;
			if ( $als_rollen ) {
				$this->gruppen_schritt( $ergebnis, $probelauf );
				$erfolg = null !== $ergebnis['gruppen'];
			}
			if ( $zuordnung ) {
				$erfolg = $this->rollen_schritt( $ergebnis, $probelauf ) || $erfolg;
				$this->rollen_hinweise( $ergebnis );
			}
			if ( ! $erfolg ) {
				$ergebnis['status'] = 'fehler';
			} elseif ( $ergebnis['fehler'] ) {
				$ergebnis['status'] = 'teilweise';
			}
		} finally {
			$this->sperre_loesen();
		}

		if ( $this->nachlauf > 0 && in_array( $ausloeser, self::NACHLAUF_AUSLOESER, true ) && ! $probelauf ) {
			$zeitpunkt              = self::nachlauf_planen( $this->nachlauf, true );
			$ergebnis['hinweise'][] = sprintf( 'Graph drosselt: Nachlauf geplant für %s UTC.', gmdate( 'Y-m-d H:i', $zeitpunkt ) );
		}
		$ergebnis['details'] = $this->details_zeilen();
		$this->protokoll->schreiben( $ausloeser, $ergebnis );
		return $ergebnis;
	}

	/**
	 * Rollenzuordnung für alle verknüpften Benutzer (nur Gruppenabgleich).
	 *
	 * @param array<string, mixed> $ergebnis  Ergebnis (wird ergänzt).
	 * @param bool                 $probelauf Nichts ändern.
	 * @return bool Ob die Mitgliedschaften gelesen werden konnten.
	 */
	private function rollen_schritt( array &$ergebnis, bool $probelauf ): bool {
		$mitglieder = $this->zuordnungs_mitglieder( $ergebnis );
		if ( null === $mitglieder ) {
			return false;
		}
		foreach ( $this->verknuepfte_benutzer() as $benutzer_id => $objekt_id ) {
			$benutzer = get_userdata( $benutzer_id );
			if ( $benutzer ) {
				$this->rollen_anpassen( $benutzer, self::gruppen_von( $mitglieder, $objekt_id ), $probelauf );
			}
		}
		return true;
	}

	/**
	 * Mitglieder der Gruppen aus der Rollenzuordnung (transitiv, eine Graph-Abfrage je Gruppe).
	 *
	 * @param array<string, mixed> $ergebnis Ergebnis (bekommt bei Fehlern eine Meldung).
	 * @return array<string, array<string, true>>|null Gruppe => Objekt-IDs der Mitglieder (als Schlüssel), array() ohne
	 *                                                 Zuordnung, null wenn eine Gruppe nicht gelesen werden konnte.
	 */
	private function zuordnungs_mitglieder( array &$ergebnis ): ?array {
		$mitglieder = array();
		try {
			foreach ( array_keys( $this->einstellungen->rollenzuordnung() ) as $gruppe ) {
				$mitglieder[ $gruppe ] = array_fill_keys( $this->graph->gruppenmitglieder( $gruppe ), true );
			}
		} catch ( GraphFehler $fehler ) {
			// Ohne vollständige Mitgliedschaften würde der Abgleich Rollen fälschlich entziehen.
			$this->drosselung_merken( $fehler );
			$ergebnis['fehler'][] = 'Rollenzuordnung: ' . $fehler->getMessage() . ' – Rollen werden in diesem Lauf nur ergänzt, nicht angepasst.';
			return null;
		}
		return $mitglieder;
	}

	/**
	 * Gruppen aus der Rollenzuordnung, in denen ein Benutzer Mitglied ist.
	 *
	 * @param array<string, array<string, true>>|null $mitglieder Ergebnis von zuordnungs_mitglieder().
	 * @param string                                  $objekt_id  Objekt-ID des Benutzers.
	 * @return string[]|null null, wenn die Mitgliedschaften unbekannt sind.
	 */
	private static function gruppen_von( ?array $mitglieder, string $objekt_id ): ?array {
		if ( null === $mitglieder ) {
			return null;
		}
		return array_keys( array_filter( $mitglieder, static fn( array $ids ): bool => isset( $ids[ $objekt_id ] ) ) );
	}

	/**
	 * Setzt die Rollenzähler für einen neuen Lauf zurück.
	 *
	 * @return void
	 */
	private function rollen_zaehler_zuruecksetzen(): void {
		$this->rollen_ergaenzt = 0;
		$this->rollen_zaehler  = array(
			'zugewiesen' => 0,
			'entzogen'   => 0,
		);
		$this->details         = array();
		$this->nachlauf        = 0;
	}

	/**
	 * Höchste Wartezeit bei Drosselung je Auslöser (Budget für GraphClient::wartezeit_zuruecksetzen()): Anmeldung und
	 * SSO warten nie (SOFORT_AUSLOESER), das Backend höchstens ADMIN_WARTEZEIT, alles im Hintergrund (Cron, CLI,
	 * Nachlauf, Test, Button-Lauf per WP-Cron) höchstens GraphClient::MAX_WARTEZEIT_GESAMT. Darüber bricht der Client
	 * ab, der Aufrufer plant ggf. einen Nachlauf.
	 *
	 * @param string $ausloeser Auslöser.
	 * @return int Sekunden.
	 */
	public static function wartezeit( string $ausloeser ): int {
		if ( in_array( $ausloeser, self::SOFORT_AUSLOESER, true ) ) {
			return 0;
		}
		// Der Button läuft im Hintergrund (WP-Cron), dort wartet niemand.
		return 'admin' === $ausloeser && ! wp_doing_cron() ? self::ADMIN_WARTEZEIT : GraphClient::MAX_WARTEZEIT_GESAMT;
	}

	/**
	 * Plant den Button-Lauf als einmaliges WP-Cron-Ereignis und stößt WP-Cron an. Die Seite muss so nicht auf Graph
	 * warten, das Ergebnis legt hintergrund_ausfuehren() im Transient ERGEBNIS_TRANSIENT ab.
	 *
	 * @param int  $benutzer_id Administrator, der das Ergebnis sehen soll.
	 * @param bool $nur_gruppen Nur Gruppenabgleich.
	 * @param bool $probelauf   Probelauf.
	 * @return bool false, wenn schon ein Button-Lauf geplant ist oder läuft bzw. das Planen scheitert.
	 */
	public function hintergrund_starten( int $benutzer_id, bool $nur_gruppen, bool $probelauf ): bool {
		if ( self::hintergrund_laeuft() ) {
			return false;
		}
		$args = array( $benutzer_id, $nur_gruppen, $probelauf );
		if ( true !== wp_schedule_single_event( time(), self::HINTERGRUND_HOOK, $args, true ) ) {
			return false;
		}
		set_transient(
			self::HINTERGRUND_MERKER,
			array(
				'benutzer'    => $benutzer_id,
				'nur_gruppen' => $nur_gruppen,
				'probelauf'   => $probelauf,
				'zeit'        => time(),
			),
			self::SPERRE_DAUER
		);
		delete_transient( self::ERGEBNIS_TRANSIENT . $benutzer_id );
		// Nur aus dem Backend anstoßen (WP-CLI, z. B. Tests, soll keinen echten Lauf auslösen).
		if ( ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			spawn_cron();
		}
		return true;
	}

	/**
	 * Cron-Callback des Button-Laufs: Abgleich bzw. Gruppenabgleich mit Auslöser admin, Ergebnis für den Hinweis im
	 * Backend speichern (eine Stunde).
	 *
	 * @param int  $benutzer_id Administrator.
	 * @param bool $nur_gruppen Nur Gruppenabgleich.
	 * @param bool $probelauf   Probelauf.
	 * @return array<string, mixed> Ergebnis.
	 */
	public function hintergrund_ausfuehren( int $benutzer_id, bool $nur_gruppen = false, bool $probelauf = false ): array {
		try {
			$ergebnis = $nur_gruppen ? $this->gruppen_ausfuehren( 'admin', $probelauf ) : $this->ausfuehren( 'admin', $probelauf );
			set_transient( self::ERGEBNIS_TRANSIENT . $benutzer_id, $ergebnis, HOUR_IN_SECONDS );
			return $ergebnis;
		} finally {
			delete_transient( self::HINTERGRUND_MERKER );
		}
	}

	/**
	 * Ob ein Button-Lauf geplant ist oder läuft (Merker höchstens 15 Minuten, wie die Sperre).
	 *
	 * @return array<string, mixed>|null Merker oder null.
	 */
	public static function hintergrund_laeuft(): ?array {
		$merker = get_transient( self::HINTERGRUND_MERKER );
		return is_array( $merker ) ? $merker : null;
	}

	/**
	 * Merkt sich einen Abbruch wegen Drosselung (für den Nachlauf).
	 *
	 * @param GraphFehler $fehler Fehler.
	 * @return void
	 */
	private function drosselung_merken( GraphFehler $fehler ): void {
		$this->nachlauf = max( $this->nachlauf, $fehler->wiederholen_nach() );
	}

	/**
	 * Plant einen einmaligen Nachlauf, frühestens nach $sekunden, mindestens eine Minute: Plugin::NACHLAUF_HOOK
	 * (vollständiger Abgleich) bzw. Plugin::NACHLAUF_GRUPPEN_HOOK (nur Gruppen). Ist schon einer geplant, bleibt es bei
	 * diesem. Ein geplanter vollständiger Nachlauf deckt auch die Gruppen ab.
	 *
	 * @param int  $sekunden    Wartezeit aus Retry-After.
	 * @param bool $nur_gruppen Nachlauf für den Gruppenabgleich.
	 * @return int Unix-Zeit des (geplanten bzw. schon vorhandenen) Nachlaufs.
	 */
	public static function nachlauf_planen( int $sekunden, bool $nur_gruppen = false ): int {
		$hooks = $nur_gruppen ? array( Plugin::NACHLAUF_HOOK, Plugin::NACHLAUF_GRUPPEN_HOOK ) : array( Plugin::NACHLAUF_HOOK );
		foreach ( $hooks as $hook ) {
			$geplant = wp_next_scheduled( $hook );
			if ( $geplant ) {
				return (int) $geplant;
			}
		}
		$zeitpunkt = time() + max( MINUTE_IN_SECONDS, $sekunden );
		wp_schedule_single_event( $zeitpunkt, $nur_gruppen ? Plugin::NACHLAUF_GRUPPEN_HOOK : Plugin::NACHLAUF_HOOK );
		return $zeitpunkt;
	}

	/**
	 * Plant einen einmaligen Einzelabgleich für einen Benutzer (Plugin::NACHLAUF_BENUTZER_HOOK), frühestens nach
	 * $sekunden, mindestens eine Minute. Ist für ihn schon einer geplant, bleibt es dabei. Ein geplanter vollständiger
	 * Nachlauf deckt ihn ab.
	 *
	 * @param int $benutzer_id Benutzer-ID.
	 * @param int $sekunden    Wartezeit aus Retry-After.
	 * @return int Unix-Zeit des (geplanten bzw. schon vorhandenen) Nachlaufs.
	 */
	public static function benutzer_nachlauf_planen( int $benutzer_id, int $sekunden ): int {
		foreach ( array( wp_next_scheduled( Plugin::NACHLAUF_HOOK ), wp_next_scheduled( Plugin::NACHLAUF_BENUTZER_HOOK, array( $benutzer_id ) ) ) as $geplant ) {
			if ( $geplant ) {
				return (int) $geplant;
			}
		}
		$zeitpunkt = time() + max( MINUTE_IN_SECONDS, $sekunden );
		wp_schedule_single_event( $zeitpunkt, Plugin::NACHLAUF_BENUTZER_HOOK, array( $benutzer_id ) );
		return $zeitpunkt;
	}

	/**
	 * Geplante Einzel-Nachläufe (für Status und Tests).
	 *
	 * @return array<int,int> Benutzer-ID => Unix-Zeit.
	 */
	public static function benutzer_nachlaeufe(): array {
		$liste = array();
		foreach ( (array) _get_cron_array() as $zeit => $hooks ) {
			foreach ( (array) ( $hooks[ Plugin::NACHLAUF_BENUTZER_HOOK ] ?? array() ) as $ereignis ) {
				$id = (int) ( $ereignis['args'][0] ?? 0 );
				if ( $id > 0 ) {
					$liste[ $id ] = (int) $zeit;
				}
			}
		}
		return $liste;
	}

	/**
	 * Cron: Einzelabgleich nach Drosselung (Auslöser nachlauf). Nicht mehr vorhandene Benutzer werden übersprungen.
	 *
	 * @param int $benutzer_id Benutzer-ID.
	 * @return void
	 */
	public function benutzer_nachlauf( int $benutzer_id ): void {
		$benutzer = get_userdata( $benutzer_id );
		if ( $benutzer ) {
			$this->benutzer_aktualisieren( $benutzer, 'nachlauf' );
		}
	}

	/**
	 * Merkt sich eine Einzelheit für das Protokoll.
	 *
	 * @param string $art     Art, z. B. „Rollen entzogen“.
	 * @param string $eintrag Eintrag, z. B. „max: editor“.
	 * @return void
	 */
	private function detail( string $art, string $eintrag ): void {
		$this->details[ $art ][] = $eintrag;
	}

	/**
	 * Übernimmt Einzelheiten aus einem anderen Dienst (z. B. Gruppen).
	 *
	 * @param array<string, string[]> $details Art => Einträge.
	 * @return void
	 */
	private function details_uebernehmen( array $details ): void {
		foreach ( $details as $art => $eintraege ) {
			foreach ( $eintraege as $eintrag ) {
				$this->detail( (string) $art, (string) $eintrag );
			}
		}
	}

	/**
	 * Detailzeilen des laufenden Abgleichs, je Art eine Zeile.
	 *
	 * @return string[]
	 */
	private function details_zeilen(): array {
		return self::details_formatieren( $this->details, self::DETAIL_ARTEN );
	}

	/**
	 * Formatiert Einzelheiten zu Protokollzeilen: „Art (n): a; b; c … und m weitere“.
	 *
	 * @param array<string, string[]> $details     Art => Einträge.
	 * @param string[]                $reihenfolge Diese Arten zuerst, die übrigen in der gemerkten Reihenfolge.
	 * @return string[]
	 */
	public static function details_formatieren( array $details, array $reihenfolge = array() ): array {
		$arten  = array_merge( array_intersect( $reihenfolge, array_keys( $details ) ), array_diff( array_keys( $details ), $reihenfolge ) );
		$zeilen = array();
		foreach ( $arten as $art ) {
			$eintraege = array_values( array_unique( $details[ $art ] ) );
			if ( ! $eintraege ) {
				continue;
			}
			$zeile = sprintf( '%s (%d): %s', $art, count( $eintraege ), implode( '; ', array_slice( $eintraege, 0, self::MAX_DETAILS ) ) );
			if ( count( $eintraege ) > self::MAX_DETAILS ) {
				$zeile .= sprintf( ' … und %d weitere', count( $eintraege ) - self::MAX_DETAILS );
			}
			$zeilen[] = $zeile;
		}
		return $zeilen;
	}

	/**
	 * Hinweise zu ergänzten bzw. per Rollenzuordnung angepassten Rollen.
	 *
	 * @param array<string, mixed> $ergebnis Ergebnis (wird ergänzt).
	 * @return void
	 */
	private function rollen_hinweise( array &$ergebnis ): void {
		if ( $this->rollen_ergaenzt > 0 ) {
			$ergebnis['hinweise'][] = sprintf( 'Benutzer: %d ohne Rolle bekamen die Standardrolle „%s“.', $this->rollen_ergaenzt, (string) $this->einstellungen->wert( 'standardrolle' ) );
		}
		if ( $this->rollen_zaehler['zugewiesen'] + $this->rollen_zaehler['entzogen'] > 0 ) {
			$ergebnis['hinweise'][] = sprintf( 'Rollenzuordnung: %d Rollen zugewiesen, %d entzogen.', $this->rollen_zaehler['zugewiesen'], $this->rollen_zaehler['entzogen'] );
		}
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
			'details'      => array(), // string[]: Einzelheiten für das Protokoll (wer, welche Rollen).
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
			$ergebnis['gruppen'] = array_diff_key(
				$gruppen,
				array(
					'warnungen' => true,
					'details'   => true,
				)
			);
			$this->details_uebernehmen( $gruppen['details'] );
			if ( $gruppen['ausgeschlossen'] > 0 ) {
				$ergebnis['hinweise'][] = sprintf( 'Gruppen: %d durch White-/Blacklist ausgeschlossen.', $gruppen['ausgeschlossen'] );
			}
			$ergebnis['hinweise'][] = sprintf(
				'Gruppen: %d; Entra-Rollen %d angelegt, %d umbenannt, %d gelöscht; %d zugewiesen, %d entzogen.',
				$gruppen['gruppen'],
				$gruppen['angelegt'],
				$gruppen['umbenannt'],
				$gruppen['geloescht'],
				$gruppen['zugewiesen'],
				$gruppen['entzogen']
			);
		} catch ( GraphFehler $fehler ) {
			$this->drosselung_merken( $fehler );
			$ergebnis['fehler'][] = 'Gruppen: ' . $fehler->getMessage();
		}
	}

	/**
	 * Gleicht einen einzelnen, bereits verknüpften Benutzer ab (z. B. bei der Anmeldung).
	 * Graph-Fehler werden geschluckt, damit die Anmeldung nicht davon abhängt. Bei Drosselung wird bei der Anmeldung
	 * nicht gewartet (wartezeit()). Bricht der Abgleich deshalb ab (Benutzer oder Gruppen), planen die Auslöser
	 * aus EINZEL_NACHLAUF_AUSLOESER einen Nachlauf für diesen Benutzer.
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
		$this->graph->wartezeit_zuruecksetzen( self::wartezeit( $ausloeser ) );
		$nachlauf = in_array( $ausloeser, self::EINZEL_NACHLAUF_AUSLOESER, true );
		try {
			$eintrag = $this->graph->benutzer_holen( $objekt_id );
		} catch ( GraphFehler $fehler ) {
			if ( $nachlauf && $fehler->wiederholen_nach() > 0 ) {
				self::benutzer_nachlauf_planen( $benutzer->ID, $fehler->wiederholen_nach() );
			}
			return '';
		}

		// Durch White-/Blacklist ausgeschlossene Benutzer behandelt nur der vollständige Abgleich.
		if ( null !== $eintrag && ! $this->einstellungen->benutzer_zugelassen( $eintrag ) ) {
			return 'unveraendert';
		}

		$hinweise = array();
		$this->rollen_zaehler_zuruecksetzen();
		if ( null === $eintrag ) {
			$aktion = $this->einstellungen->wert( 'fehlende_deaktivieren' ) && $this->deaktivieren( $benutzer, false )
				? 'deaktiviert'
				: 'unveraendert';
			if ( 'deaktiviert' === $aktion ) {
				$this->detail( 'Deaktiviert', $benutzer->user_login . ' (fehlt in Entra ID)' );
			}
		} else {
			// Gruppen dieses Benutzers (transitiveMemberOf), einmal für Entra-Rollen und Rollenzuordnung. Fehler dürfen die
			// Anmeldung nicht stören: Rollen werden dann nur ergänzt, der nächste vollständige Abgleich holt den Rest nach.
			$als_rollen = (bool) $this->einstellungen->wert( 'gruppen_als_rollen' );
			$gruppen    = null;
			if ( $als_rollen || $this->einstellungen->rollenzuordnung() ) {
				try {
					$gruppen = $this->graph->benutzer_gruppen( $objekt_id );
				} catch ( GraphFehler $fehler ) {
					$gruppen = null;
					if ( $nachlauf && $fehler->wiederholen_nach() > 0 ) {
						self::benutzer_nachlauf_planen( $benutzer->ID, $fehler->wiederholen_nach() );
					}
				}
			}
			$ids    = null === $gruppen ? null : array_map( static fn( array $g ): string => strtolower( $g['objekt_id'] ), $gruppen );
			$aktion = $this->abgleichen( $eintrag, false, $ids );

			if ( $als_rollen && null !== $gruppen && 'deaktiviert' !== $aktion ) {
				$z = $this->gruppen->benutzer_abgleichen( get_userdata( $benutzer->ID ), $objekt_id, false, $gruppen );
				if ( $z['angelegt'] + $z['zugewiesen'] + $z['entzogen'] > 0 ) {
					$hinweise[] = sprintf( 'Gruppen: Entra-Rollen %d angelegt; %d zugewiesen, %d entzogen.', $z['angelegt'], $z['zugewiesen'], $z['entzogen'] );
					$this->details_uebernehmen( $z['details'] );
					$aktion = 'unveraendert' === $aktion ? 'aktualisiert' : $aktion;
				}
			}
		}

		if ( 'unveraendert' !== $aktion ) {
			$ergebnis = array(
				'status'   => 'erfolg',
				$aktion    => 1,
				'fehler'   => array( $benutzer->user_login . ': ' . $aktion ),
				'hinweise' => $hinweise,
				'details'  => $this->details_zeilen(),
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
				$this->graph->wartezeit_zuruecksetzen( self::wartezeit( 'sso' ) );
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
	 * @param string[]|null        $gruppen   Gruppen des Benutzers (Objekt-IDs, klein) für die Rollenzuordnung, null wenn
	 *                                        unbekannt (dann wird nur die Standardrolle ergänzt).
	 * @return string Name des Zählers im Ergebnis.
	 * @throws \RuntimeException Wenn der Benutzer nicht angelegt oder aktualisiert werden kann.
	 */
	private function abgleichen( array $eintrag, bool $probelauf, ?array $gruppen = null ): string {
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
			if ( $probelauf ) {
				$this->detail( 'Angelegt', $eintrag['upn'] );
			} else {
				$id = $this->anlegen( $eintrag );
				$this->detail( 'Angelegt', get_userdata( $id )->user_login );
				$this->rollen_anpassen( get_userdata( $id ), $gruppen, false );
				$this->zusatz_aktualisieren( $id, $eintrag, false );
			}
			return 'angelegt';
		}

		if ( ! $eintrag['aktiv'] ) {
			if ( ! $this->deaktivieren( $benutzer, $probelauf ) ) {
				return 'unveraendert';
			}
			$this->detail( 'Deaktiviert', $benutzer->user_login . ' (in Entra ID deaktiviert)' );
			return 'deaktiviert';
		}

		$reaktiviert = $this->reaktivieren( $benutzer, $probelauf );
		// Im Probelauf hat ein (noch) deaktivierter Benutzer keine Rollen, die Reaktivierung stellt sie erst her.
		$rolle   = ! ( $reaktiviert && $probelauf ) && $this->rollen_anpassen( $benutzer, $gruppen, $probelauf );
		$profil  = $this->profil_aktualisieren( $benutzer, $eintrag, $probelauf );
		$zusatz  = $this->zusatz_aktualisieren( $benutzer->ID, $eintrag, $probelauf );
		$gruende = array_merge( $profil, $zusatz, $rolle ? array( 'Rollen' ) : array() );
		if ( $reaktiviert ) {
			$this->detail( 'Reaktiviert', $benutzer->user_login );
			return 'reaktiviert';
		}
		if ( ! $gruende ) {
			return 'unveraendert';
		}
		$this->detail( 'Aktualisiert', $benutzer->user_login . ' (' . implode( ', ', $gruende ) . ')' );
		return 'aktualisiert';
	}

	/**
	 * Übernimmt die zusätzlichen Profilfelder und (falls eingeschaltet) das Profilfoto.
	 *
	 * @param int                  $benutzer_id Benutzer-ID.
	 * @param array<string, mixed> $eintrag     Normalisierter Eintrag.
	 * @param bool                 $probelauf   Nichts ändern.
	 * @return string[] Was sich geändert hat (bzw. ändern würde): „Profilfelder“, „Foto“.
	 * @throws \RuntimeException Wenn das Profilfoto nicht übernommen werden kann (Profilfelder sind dann schon gespeichert).
	 */
	private function zusatz_aktualisieren( int $benutzer_id, array $eintrag, bool $probelauf ): array {
		$gruende = $this->profilfelder->aktualisieren( $benutzer_id, $eintrag, $probelauf ) ? array( 'Profilfelder' ) : array();
		if ( ! $this->einstellungen->wert( 'profilfoto_uebernehmen' ) ) {
			return $gruende;
		}
		try {
			if ( $this->profilfoto->aktualisieren( $benutzer_id, $eintrag['objekt_id'], $probelauf ) ) {
				$gruende[] = 'Foto';
			}
			return $gruende;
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

		// Nach einer Neuinstallation: bei der Deinstallation gesperrtes Konto wieder verknüpfen.
		$gesperrt = self::gesperrte( $eintrag['objekt_id'] );
		if ( $gesperrt ) {
			$benutzer = reset( $gesperrt );
			$this->detail( 'Wiederhergestellt', $benutzer->user_login );
			if ( ! $probelauf ) {
				$this->wiederherstellen( $benutzer );
			}
			return $benutzer;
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
	 * @return string[] Geänderte Felder (bzw. die sich ändern würden): Vorname, Nachname, Anzeigename, E-Mail.
	 * @throws \RuntimeException Wenn die E-Mail schon einem anderen Benutzer gehört oder das Speichern scheitert.
	 */
	private function profil_aktualisieren( \WP_User $benutzer, array $eintrag, bool $probelauf ): array {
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
		$namen  = array(
			'first_name'   => 'Vorname',
			'last_name'    => 'Nachname',
			'display_name' => 'Anzeigename',
			'user_email'   => 'E-Mail',
		);
		$felder = array_values( array_intersect_key( $namen, $aenderungen ) );
		if ( ! $aenderungen || $probelauf ) {
			return $felder;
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
		return $felder;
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
			Rollenschutz::frei( static fn() => $benutzer->set_role( '' ) );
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
			Rollenschutz::frei(
				static function () use ( $benutzer, $rollen ): void {
					$benutzer->set_role( '' );
					foreach ( $rollen as $rolle ) {
						// Rollen, die es inzwischen nicht mehr gibt (z. B. Entra-Rolle einer gelöschten Gruppe), auslassen.
						if ( wp_roles()->is_role( (string) $rolle ) ) {
							$benutzer->add_role( (string) $rolle );
						}
					}
				}
			);
			delete_user_meta( $benutzer->ID, self::META_ROLLEN );
			delete_user_meta( $benutzer->ID, self::META_DEAKTIVIERT );
			delete_user_meta( $benutzer->ID, self::META_DEAKTIVIERT_SEIT );
		}
		return true;
	}

	/**
	 * Passt die Rollen eines aktiven, verknüpften Benutzers an. Administratoren und Super-Admins bleiben unberührt.
	 *
	 * Verwaltet werden nur die Rollen aus der Rollenzuordnung und die Standardrolle: Wer Mitglied einer zugeordneten
	 * Gruppe ist, bekommt deren Rollen, alle anderen verwalteten Rollen werden entzogen. Ohne zugeordnete Rolle gilt die
	 * Standardrolle, außer der Benutzer hat eine andere, von Hand vergebene Rolle (dann bleibt die Standardrolle, wie sie
	 * ist). Andere Rollen und Entra-Rollen werden nie verändert.
	 *
	 * Ohne Rollenzuordnung oder bei unbekannten Mitgliedschaften wird nur die Standardrolle ergänzt, wenn der Benutzer
	 * keine Rolle außer Entra-Rollen hat.
	 *
	 * @param \WP_User|false $benutzer  WordPress-Benutzer.
	 * @param string[]|null  $gruppen   Gruppen des Benutzers (Objekt-IDs, klein), null wenn unbekannt.
	 * @param bool           $probelauf Nichts ändern.
	 * @return bool Ob sich etwas geändert hat (bzw. ändern würde).
	 */
	private function rollen_anpassen( \WP_User|false $benutzer, ?array $gruppen, bool $probelauf ): bool {
		if ( ! $benutzer || self::ist_deaktiviert( $benutzer->ID ) || $this->geschuetzt( $benutzer ) ) {
			return false;
		}
		$standard  = (string) $this->einstellungen->wert( 'standardrolle' );
		$standard  = wp_roles()->is_role( $standard ) ? $standard : '';
		$zuordnung = $this->einstellungen->rollenzuordnung();
		$eigene    = array_values( array_filter( array_map( 'strval', $benutzer->roles ), static fn( string $r ): bool => ! str_starts_with( $r, Gruppen::ROLLEN_PRAEFIX ) ) );

		if ( null === $gruppen || ! $zuordnung ) {
			if ( $eigene || '' === $standard ) {
				return false;
			}
			if ( ! $probelauf ) {
				Rollenschutz::frei( static fn() => $benutzer->add_role( $standard ) );
			}
			++$this->rollen_ergaenzt;
			$this->detail( 'Standardrolle ergänzt', $benutzer->user_login . ': ' . $standard );
			return true;
		}

		$verwaltet = array_filter( array_unique( array_merge( array_merge( ...array_values( $zuordnung ) ), array( $standard ) ) ) );
		$soll      = array();
		foreach ( $gruppen as $gruppe ) {
			foreach ( $zuordnung[ $gruppe ] ?? array() as $rolle ) {
				$soll[ $rolle ] = true;
			}
		}
		$soll = array_keys( $soll );
		$ist  = array_values( array_intersect( $eigene, $verwaltet ) );
		if ( ! $soll ) {
			// Von Hand vergebene Rolle vorhanden: Standardrolle weder ergänzen noch entziehen.
			$soll = array_diff( $eigene, $verwaltet ) ? array_values( array_intersect( $ist, array( $standard ) ) ) : array_filter( array( $standard ) );
		}

		$neu = array_values( array_diff( $soll, $ist ) );
		$weg = array_values( array_diff( $ist, $soll ) );
		if ( ! $neu && ! $weg ) {
			return false;
		}
		if ( ! $probelauf ) {
			Rollenschutz::frei(
				static function () use ( $benutzer, $neu, $weg ): void {
					foreach ( $neu as $rolle ) {
						$benutzer->add_role( $rolle );
					}
					foreach ( $weg as $rolle ) {
						$benutzer->remove_role( $rolle );
					}
				}
			);
		}
		if ( ! $eigene && array( $standard ) === $neu ) {
			++$this->rollen_ergaenzt;
			$this->detail( 'Standardrolle ergänzt', $benutzer->user_login . ': ' . $standard );
		} else {
			$this->rollen_zaehler['zugewiesen'] += count( $neu );
			$this->rollen_zaehler['entzogen']   += count( $weg );
			if ( $neu ) {
				$this->detail( 'Rollen zugewiesen', $benutzer->user_login . ': ' . implode( ', ', $neu ) );
			}
			if ( $weg ) {
				$this->detail( 'Rollen entzogen', $benutzer->user_login . ': ' . implode( ', ', $weg ) );
			}
		}
		return true;
	}

	/**
	 * Löschfrist in Sekunden.
	 *
	 * @param int $tage Tage aus der Einstellung loeschfrist_tage (Standard LOESCHFRIST_TAGE).
	 * @return int
	 */
	public static function loeschfrist( int $tage = self::LOESCHFRIST_TAGE ): int {
		/**
		 * Filtert, wie lange ein Benutzer mindestens deaktiviert sein muss, bevor er gelöscht wird.
		 *
		 * @param int $sekunden Standard: Tage aus der Einstellung „Löschfrist“.
		 */
		return max( 0, (int) apply_filters( 'hbaes_entrasync_loeschfrist', max( 0, $tage ) * DAY_IN_SECONDS ) );
	}

	/**
	 * Löschfrist in Sekunden nach der Einstellung loeschfrist_tage.
	 *
	 * @return int
	 */
	public function aktuelle_loeschfrist(): int {
		return self::loeschfrist( (int) $this->einstellungen->wert( 'loeschfrist_tage' ) );
	}

	/**
	 * Sperrt deaktivierte, verknüpfte Benutzer dauerhaft (bei der Deinstallation, wenn die Anmeldesperre des Plugins
	 * entfällt): zufälliges Passwort, unbrauchbare E-Mail-Adresse (kein „Passwort vergessen“), keine Sitzungen und keine
	 * Anwendungspasswörter. Konto und Inhalte bleiben. Es werden keine E-Mails verschickt.
	 *
	 * @return string[] Login-Namen der gesperrten Benutzer.
	 */
	public function deaktivierte_sperren(): array {
		$gesperrt = array();
		add_filter( 'send_email_change_email', '__return_false' );
		add_filter( 'send_password_change_email', '__return_false' );
		foreach ( array_keys( $this->verknuepfte_benutzer() ) as $benutzer_id ) {
			$benutzer = get_userdata( $benutzer_id );
			if ( ! $benutzer || ! self::ist_deaktiviert( $benutzer->ID ) || $this->geschuetzt( $benutzer ) ) {
				continue;
			}
			$email    = $benutzer->user_email;
			$ergebnis = wp_update_user(
				array(
					'ID'         => $benutzer->ID,
					'user_email' => self::gesperrte_email( $benutzer->ID ),
				)
			);
			if ( is_wp_error( $ergebnis ) ) {
				continue;
			}
			// Spur für eine Neuinstallation (wird bei der Deinstallation nicht gelöscht).
			$rollen = get_user_meta( $benutzer->ID, self::META_ROLLEN, true );
			update_user_meta( $benutzer->ID, self::META_GESPERRT_OBJEKT_ID, (string) get_user_meta( $benutzer->ID, self::META_OBJEKT_ID, true ) );
			update_user_meta( $benutzer->ID, self::META_GESPERRT_EMAIL, $email );
			update_user_meta( $benutzer->ID, self::META_GESPERRT_ROLLEN, is_array( $rollen ) ? $rollen : array() );
			update_user_meta( $benutzer->ID, self::META_GESPERRT_SEIT, (int) get_user_meta( $benutzer->ID, self::META_DEAKTIVIERT_SEIT, true ) );
			// wp_set_password() leert auch den Schlüssel für „Passwort vergessen“.
			wp_set_password( wp_generate_password( 64, true, true ), $benutzer->ID );
			\WP_Session_Tokens::get_instance( $benutzer->ID )->destroy_all();
			\WP_Application_Passwords::delete_all_application_passwords( $benutzer->ID );
			$gesperrt[] = $benutzer->user_login;
		}
		remove_filter( 'send_email_change_email', '__return_false' );
		remove_filter( 'send_password_change_email', '__return_false' );
		return $gesperrt;
	}

	/**
	 * Bei einer Deinstallation gesperrte Benutzer (mit Spur), optional nur zu einer Objekt-ID.
	 *
	 * @param string $objekt_id Objekt-ID ('' = alle).
	 * @return array<int, \WP_User> Benutzer-ID => Benutzer.
	 */
	public static function gesperrte( string $objekt_id = '' ): array {
		$abfrage = array(
			'meta_key' => self::META_GESPERRT_OBJEKT_ID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'orderby'  => 'login',
		);
		if ( '' !== $objekt_id ) {
			$abfrage['meta_value'] = $objekt_id; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		}
		$treffer = array();
		foreach ( get_users( $abfrage ) as $benutzer ) {
			// Schon wieder verknüpfte Konten (Objekt-ID gesetzt) zählen nicht mehr.
			if ( '' === (string) get_user_meta( $benutzer->ID, self::META_OBJEKT_ID, true ) ) {
				$treffer[ $benutzer->ID ] = $benutzer;
			}
		}
		return $treffer;
	}

	/**
	 * Verknüpft einen bei der Deinstallation gesperrten Benutzer wieder: Objekt-ID, Original-E-Mail (wenn frei) und die
	 * gemerkten Rollen. Er gilt danach als vom Plugin deaktiviert, der nächste Abgleich reaktiviert ihn, wenn er in
	 * Entra ID aktiv ist. Das zufällige Passwort bleibt (Anmeldung per SSO oder „Passwort vergessen“).
	 *
	 * @param \WP_User $benutzer Benutzer mit Spur (gesperrte()).
	 * @return bool Ob er wiederhergestellt wurde.
	 */
	public function wiederherstellen( \WP_User $benutzer ): bool {
		$objekt_id = (string) get_user_meta( $benutzer->ID, self::META_GESPERRT_OBJEKT_ID, true );
		if ( '' === $objekt_id || $this->benutzer_zu_objekt_id( $objekt_id ) ) {
			return false;
		}
		$email = (string) get_user_meta( $benutzer->ID, self::META_GESPERRT_EMAIL, true );
		if ( is_email( $email ) && ! email_exists( $email ) && self::gesperrte_email( $benutzer->ID ) === $benutzer->user_email ) {
			add_filter( 'send_email_change_email', '__return_false' );
			wp_update_user(
				array(
					'ID'         => $benutzer->ID,
					'user_email' => $email,
				)
			);
			remove_filter( 'send_email_change_email', '__return_false' );
		}
		$rollen = get_user_meta( $benutzer->ID, self::META_GESPERRT_ROLLEN, true );
		$seit   = (int) get_user_meta( $benutzer->ID, self::META_GESPERRT_SEIT, true );
		update_user_meta( $benutzer->ID, self::META_OBJEKT_ID, $objekt_id );
		update_user_meta( $benutzer->ID, self::META_DEAKTIVIERT, 1 );
		update_user_meta( $benutzer->ID, self::META_DEAKTIVIERT_SEIT, $seit > 0 ? $seit : time() );
		if ( is_array( $rollen ) && $rollen ) {
			update_user_meta( $benutzer->ID, self::META_ROLLEN, $rollen );
		}
		foreach ( array( self::META_GESPERRT_OBJEKT_ID, self::META_GESPERRT_EMAIL, self::META_GESPERRT_ROLLEN, self::META_GESPERRT_SEIT ) as $schluessel ) {
			delete_user_meta( $benutzer->ID, $schluessel );
		}
		clean_user_cache( $benutzer->ID );
		return true;
	}

	/**
	 * Unbrauchbare, aber eindeutige E-Mail-Adresse für einen gesperrten Benutzer (.invalid ist reserviert, RFC 2606).
	 *
	 * @param int $benutzer_id Benutzer-ID.
	 * @return string
	 */
	public static function gesperrte_email( int $benutzer_id ): string {
		return sprintf( 'deaktiviert-%d@entrasync.invalid', $benutzer_id );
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
			if ( time() - $seit < $this->aktuelle_loeschfrist() || self::hat_inhalte( $benutzer->ID ) ) {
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
		return (bool) apply_filters( 'hbaes_entrasync_hat_inhalte', $inhalte, $benutzer_id );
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
		return (array) apply_filters( 'hbaes_entrasync_verknuepfte_benutzer', $zuordnung );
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
