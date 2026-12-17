<?php
/**
 * Zusammenfassung per E-Mail: täglich oder wöchentlich Abgleiche, Benutzeränderungen, Ablauf des Secrets und (mit Graph
 * Mail for Microsoft Entra ID) Mails.
 *
 * @package HbaesEntraSync
 */

namespace Hbaes\EntraSync;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Liest das Protokoll eines Zeitraums und verschickt daraus eine Textmail. Die Mails des Zeitraums liefert ein Filter.
 * Gesendet wird nur, wenn im Zeitraum etwas passiert ist (Änderungen, Fehler, Mails) oder das Secret bald abläuft.
 */
final class Bericht {

	/** Cron-Hook der Zusammenfassung. */
	public const HOOK = 'hbaes_entrasync_bericht';

	/** Auslöser der Zusammenfassung im Mail-Protokoll von Graph Mail (zählt selbst nicht als Ereignis). */
	public const AUSLOESER = 'bericht';

	/** Höchstzahl aufgeführter Einträge je Abschnitt (Fehler, Benutzer, Mails). */
	public const MAX_EINTRAEGE = 50;

	/** Arten der Protokoll-Einzelheiten, die als Benutzeränderung zählen. */
	private const ARTEN = array( 'Angelegt', 'Reaktiviert', 'Deaktiviert' );

	/**
	 * Konstruktor.
	 *
	 * @param Einstellungen $einstellungen Einstellungen.
	 * @param Protokoll     $protokoll     Abgleichsprotokoll.
	 * @param SecretAblauf  $secretablauf  Ablauf des Client-Secrets.
	 */
	public function __construct(
		private readonly Einstellungen $einstellungen,
		private readonly Protokoll $protokoll,
		private readonly SecretAblauf $secretablauf
	) {}

	/**
	 * Hooks registrieren.
	 *
	 * @return void
	 */
	public function registrieren(): void {
		add_action( self::HOOK, array( $this, 'cron' ) );
		add_action( 'add_option_' . Einstellungen::OPTION, array( $this, 'planen' ), 10, 0 );
		add_action( 'update_option_' . Einstellungen::OPTION, array( $this, 'planen' ), 10, 0 );
		add_action( 'init', array( $this, 'nachplanen' ) );
	}

	/**
	 * Plant den Cron passend zu Intervall und Uhrzeit neu (aus = kein Cron).
	 *
	 * @return void
	 */
	public function planen(): void {
		wp_clear_scheduled_hook( self::HOOK );
		$intervall = (string) $this->einstellungen->wert( 'bericht_intervall' );
		if ( 'aus' === $intervall ) {
			return;
		}
		wp_schedule_event(
			self::naechster_termin( $intervall, (int) $this->einstellungen->wert( 'bericht_stunde' ), time() ),
			'woechentlich' === $intervall ? 'weekly' : 'daily',
			self::HOOK
		);
	}

	/**
	 * Plant den Cron, falls er fehlt (z. B. nach einem Update ohne Speichern der Einstellungen).
	 *
	 * @return void
	 */
	public function nachplanen(): void {
		if ( 'aus' !== $this->einstellungen->wert( 'bericht_intervall' ) && ! wp_next_scheduled( self::HOOK ) ) {
			$this->planen();
		}
	}

	/**
	 * Nächster Termin (Unix-Zeit) zur vollen Stunde in der Zeitzone der Site, wöchentlich am Montag.
	 *
	 * @param string $intervall taeglich oder woechentlich.
	 * @param int    $stunde    Stunde 0–23.
	 * @param int    $jetzt     Unix-Zeit.
	 * @return int
	 */
	public static function naechster_termin( string $intervall, int $stunde, int $jetzt ): int {
		$termin = ( new \DateTimeImmutable( '@' . $jetzt ) )->setTimezone( wp_timezone() )->setTime( max( 0, min( 23, $stunde ) ), 0 );
		while ( $termin->getTimestamp() <= $jetzt || ( 'woechentlich' === $intervall && '1' !== $termin->format( 'N' ) ) ) {
			$termin = $termin->modify( '+1 day' );
		}
		return $termin->getTimestamp();
	}

	/**
	 * Cron: Zusammenfassung des abgelaufenen Zeitraums senden.
	 *
	 * @return void
	 */
	public function cron(): void {
		$intervall = (string) $this->einstellungen->wert( 'bericht_intervall' );
		if ( 'aus' === $intervall ) {
			return;
		}
		$bis = time();
		$this->senden( $bis - self::dauer( $intervall ), $bis );
	}

	/**
	 * Länge des Zeitraums in Sekunden.
	 *
	 * @param string $intervall taeglich oder woechentlich.
	 * @return int
	 */
	public static function dauer( string $intervall ): int {
		return 'woechentlich' === $intervall ? WEEK_IN_SECONDS : DAY_IN_SECONDS;
	}

	/**
	 * Empfänger: eingestellte Adressen, sonst die Administrator-Adresse.
	 *
	 * @return string[]
	 */
	public function empfaenger(): array {
		$an = (array) $this->einstellungen->wert( 'bericht_an' );
		if ( ! $an ) {
			$an = array( (string) get_option( 'admin_email' ) );
		}
		return array_values( array_filter( $an, 'is_email' ) );
	}

	/**
	 * Sammelt die Daten eines Zeitraums.
	 *
	 * @param int $von Beginn (Unix-Zeit, einschließlich).
	 * @param int $bis Ende (Unix-Zeit, ausschließlich).
	 * @return array<string, mixed>
	 */
	public function daten( int $von, int $bis ): array {
		global $wpdb;
		$v = gmdate( 'Y-m-d H:i:s', $von );
		$b = gmdate( 'Y-m-d H:i:s', $bis );

		$daten = array(
			'von'         => $von,
			'bis'         => $bis,
			'laeufe'      => 0,
			'status'      => array(),
			'summen'      => array_fill_keys( array( 'angelegt', 'aktualisiert', 'deaktiviert', 'reaktiviert', 'geloescht' ), 0 ),
			'fehler'      => array(),
			'benutzer'    => array_fill_keys( array_merge( self::ARTEN, array( 'Gelöscht' ) ), array() ),
			'gesendet'    => null, // Anzahl, null = kein Mail-Protokoll vorhanden.
			'gescheitert' => array(),
			'secret'      => null,
		);

		// Abgleiche ohne Tests und Probeläufe (Auslöser „mail“: Mailfehler bis Version 1.5.0, stehen nicht hierher).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$laeufe = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE zeitpunkt >= %s AND zeitpunkt < %s AND ausloeser NOT IN ('test', 'mail') AND probelauf = 0 ORDER BY id",
				$this->protokoll->tabelle(),
				$v,
				$b
			)
		);
		foreach ( $laeufe as $lauf ) {
			++$daten['laeufe'];
			$daten['status'][ $lauf->status ] = ( $daten['status'][ $lauf->status ] ?? 0 ) + 1;
			foreach ( array_keys( $daten['summen'] ) as $zaehler ) {
				$daten['summen'][ $zaehler ] += (int) $lauf->$zaehler;
			}
			$zeilen = '' === (string) $lauf->meldung ? array() : explode( "\n", (string) $lauf->meldung );
			if ( in_array( $lauf->status, array( 'fehler', 'teilweise' ), true ) && $zeilen ) {
				$daten['fehler'][] = array(
					'zeitpunkt' => strtotime( $lauf->zeitpunkt . ' UTC' ),
					'ausloeser' => (string) $lauf->ausloeser,
					'text'      => mb_strimwidth( $zeilen[0], 0, 300, '…' ),
				);
			}
			foreach ( $zeilen as $zeile ) {
				self::benutzer_aus_zeile( $zeile, $daten['benutzer'] );
			}
		}

		/**
		 * Filtert die Mails des Zeitraums (ohne die Zusammenfassungen selbst). Graph Mail for Microsoft Entra ID liefert
		 * sie aus seinem Mail-Protokoll. Ohne Antwort (null) entfällt der Abschnitt.
		 *
		 * @param array{gesendet: int, gescheitert: array<int, array<string, mixed>>}|null $mails Gesendete (Anzahl) und
		 *                                          gescheiterte Mails (zeitpunkt, empfaenger, betreff, meldung).
		 * @param int                                                                      $von   Beginn (Unix-Zeit).
		 * @param int                                                                      $bis   Ende (Unix-Zeit).
		 */
		$mails = apply_filters( 'hbaes_entrasync_bericht_mails', null, $von, $bis );
		if ( is_array( $mails ) ) {
			$daten['gesendet'] = (int) ( $mails['gesendet'] ?? 0 );
			foreach ( (array) ( $mails['gescheitert'] ?? array() ) as $mail ) {
				$daten['gescheitert'][] = array(
					'zeitpunkt'  => (int) ( $mail['zeitpunkt'] ?? 0 ),
					'empfaenger' => (string) strtok( (string) ( $mail['empfaenger'] ?? '' ), "\n" ),
					'betreff'    => (string) ( $mail['betreff'] ?? '' ),
					'meldung'    => mb_strimwidth( (string) ( $mail['meldung'] ?? '' ), 0, 300, '…' ),
				);
			}
		}

		if ( $this->einstellungen->vollstaendig() ) {
			$daten['secret'] = $this->secretablauf->ablauf( false );
		}
		foreach ( $daten['benutzer'] as $art => $eintraege ) {
			$daten['benutzer'][ $art ] = array_values( array_unique( $eintraege ) );
		}
		return $daten;
	}

	/**
	 * Liest Benutzer aus einer Zeile der Protokoll-Einzelheiten („Art (n): a; b“) bzw. dem Hinweis „Gelöscht (…): a, b“.
	 *
	 * @param string                  $zeile    Zeile aus der Spalte meldung.
	 * @param array<string, string[]> $benutzer Gesammelte Benutzer je Art (wird ergänzt).
	 * @return void
	 */
	private static function benutzer_aus_zeile( string $zeile, array &$benutzer ): void {
		if ( preg_match( '/^(' . implode( '|', self::ARTEN ) . ') \(\d+\): (.+)$/u', $zeile, $treffer ) ) {
			$liste = preg_replace( '/ … und \d+ weitere$/u', '', $treffer[2] );
			foreach ( explode( '; ', (string) $liste ) as $eintrag ) {
				$benutzer[ $treffer[1] ][] = trim( $eintrag );
			}
			return;
		}
		if ( preg_match( '/^Gelöscht \([^)]*\): (.+)$/u', $zeile, $treffer ) ) {
			foreach ( explode( ', ', $treffer[1] ) as $eintrag ) {
				$benutzer['Gelöscht'][] = trim( $eintrag );
			}
		}
	}

	/**
	 * Ob im Zeitraum etwas passiert ist, das eine Zusammenfassung lohnt.
	 *
	 * @param array<string, mixed> $daten      Daten aus daten().
	 * @param bool                 $nur_fehler Nur Probleme zählen (Option bericht_nur_fehler).
	 * @return bool
	 */
	public static function hat_ereignisse( array $daten, bool $nur_fehler = false ): bool {
		if ( self::hat_probleme( $daten ) ) {
			return true;
		}
		return ! $nur_fehler && ( array_sum( $daten['summen'] ) > 0 || (int) $daten['gesendet'] > 0 );
	}

	/**
	 * Ob es im Zeitraum Probleme gab: Abgleiche mit Fehler oder teilweise, gescheiterte Mails oder ein Client-Secret,
	 * das innerhalb der Warntage abläuft bzw. abgelaufen ist.
	 *
	 * @param array<string, mixed> $daten Daten aus daten().
	 * @return bool
	 */
	public static function hat_probleme( array $daten ): bool {
		$secret = $daten['secret'];
		return ! empty( $daten['status']['fehler'] )
			|| ! empty( $daten['status']['teilweise'] )
			|| ! empty( $daten['fehler'] )
			|| ! empty( $daten['gescheitert'] )
			|| ( is_array( $secret ) && $secret['tage'] <= SecretAblauf::warntage() );
	}

	/**
	 * Betreff und Text der Zusammenfassung.
	 *
	 * @param array<string, mixed> $daten Daten aus daten().
	 * @return array{betreff: string, text: string}
	 */
	public static function mail( array $daten ): array {
		$seite    = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$format   = (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' );
		$zeit     = static fn( int $t ): string => wp_date( $format, $t );
		$probleme = count( $daten['fehler'] ) + count( $daten['gescheitert'] );
		$betreff  = $probleme > 0
			/* translators: 1: Name der Site, 2: Anzahl Probleme */
			? sprintf( _n( '[%1$s] Sync for Microsoft Entra ID: Zusammenfassung (%2$d Problem)', '[%1$s] Sync for Microsoft Entra ID: Zusammenfassung (%2$d Probleme)', $probleme, 'hbaes-entrasync' ), $seite, $probleme )
			/* translators: %s: Name der Site */
			: sprintf( __( '[%s] Sync for Microsoft Entra ID: Zusammenfassung', 'hbaes-entrasync' ), $seite );

		$teile = array(
			/* translators: 1: Name der Site, 2: Beginn, 3: Ende */
			sprintf( __( 'Zusammenfassung von Sync for Microsoft Entra ID auf „%1$s“ für %2$s bis %3$s.', 'hbaes-entrasync' ), $seite, $zeit( $daten['von'] ), $zeit( $daten['bis'] ) ),
		);

		// Abgleiche.
		$abschnitt = array( __( 'ABGLEICHE', 'hbaes-entrasync' ) );
		if ( 0 === $daten['laeufe'] ) {
			$abschnitt[] = __( 'Keine Abgleiche im Zeitraum.', 'hbaes-entrasync' );
		} else {
			$status = array();
			foreach ( $daten['status'] as $name => $anzahl ) {
				$status[] = $anzahl . ' × ' . $name;
			}
			/* translators: 1: Anzahl Läufe, 2: Läufe je Status */
			$abschnitt[] = sprintf( _n( '%1$d Lauf (%2$s)', '%1$d Läufe (%2$s)', $daten['laeufe'], 'hbaes-entrasync' ), $daten['laeufe'], implode( ', ', $status ) );
			$s           = $daten['summen'];
			/* translators: 1–5: Anzahl angelegt, aktualisiert, deaktiviert, reaktiviert, gelöscht */
			$abschnitt[] = sprintf( __( 'Angelegt: %1$d, aktualisiert: %2$d, deaktiviert: %3$d, reaktiviert: %4$d, gelöscht: %5$d', 'hbaes-entrasync' ), $s['angelegt'], $s['aktualisiert'], $s['deaktiviert'], $s['reaktiviert'], $s['geloescht'] );
		}
		foreach ( array_slice( $daten['fehler'], 0, self::MAX_EINTRAEGE ) as $f ) {
			$abschnitt[] = '- ' . $zeit( $f['zeitpunkt'] ) . ' (' . $f['ausloeser'] . '): ' . $f['text'];
		}
		$teile[] = implode( "\n", $abschnitt );

		// Benutzeränderungen.
		$namen     = array(
			'Angelegt'    => __( 'Angelegt', 'hbaes-entrasync' ),
			'Reaktiviert' => __( 'Reaktiviert', 'hbaes-entrasync' ),
			'Deaktiviert' => __( 'Deaktiviert', 'hbaes-entrasync' ),
			'Gelöscht'    => __( 'Gelöscht', 'hbaes-entrasync' ),
		);
		$abschnitt = array( __( 'BENUTZER', 'hbaes-entrasync' ) );
		foreach ( $namen as $art => $name ) {
			$eintraege = $daten['benutzer'][ $art ] ?? array();
			if ( ! $eintraege ) {
				continue;
			}
			$zeile = $name . ' (' . count( $eintraege ) . '): ' . implode( ', ', array_slice( $eintraege, 0, self::MAX_EINTRAEGE ) );
			if ( count( $eintraege ) > self::MAX_EINTRAEGE ) {
				/* translators: %d: Anzahl weiterer Einträge */
				$zeile .= ' ' . sprintf( __( '… und %d weitere', 'hbaes-entrasync' ), count( $eintraege ) - self::MAX_EINTRAEGE );
			}
			$abschnitt[] = $zeile;
		}
		$s    = $daten['summen'];
		$ohne = $s['angelegt'] + $s['deaktiviert'] + $s['reaktiviert'] + $s['geloescht'] - count( array_merge( ...array_values( $daten['benutzer'] ) ) );
		if ( $ohne > 0 ) {
			/* translators: %d: Anzahl Änderungen */
			$abschnitt[] = sprintf( _n( '%d Änderung ohne Namen im Protokoll (ältere Einträge oder gekürzte Einzelheiten).', '%d Änderungen ohne Namen im Protokoll (ältere Einträge oder gekürzte Einzelheiten).', $ohne, 'hbaes-entrasync' ), $ohne );
		} elseif ( 1 === count( $abschnitt ) ) {
			$abschnitt[] = __( 'Keine Benutzer angelegt, deaktiviert, reaktiviert oder gelöscht.', 'hbaes-entrasync' );
		}
		$teile[] = implode( "\n", $abschnitt );

		// Mails (nur mit Mail-Protokoll).
		if ( null !== $daten['gesendet'] ) {
			$abschnitt = array(
				__( 'E-MAILS', 'hbaes-entrasync' ),
				/* translators: 1: Anzahl gesendet, 2: Anzahl gescheitert */
				sprintf( __( 'Gesendet: %1$d, gescheitert: %2$d', 'hbaes-entrasync' ), $daten['gesendet'], count( $daten['gescheitert'] ) ),
			);
			foreach ( array_slice( $daten['gescheitert'], 0, self::MAX_EINTRAEGE ) as $m ) {
				$abschnitt[] = '- ' . $zeit( $m['zeitpunkt'] ) . ': ' . $m['empfaenger'] . ' – „' . $m['betreff'] . '“: ' . $m['meldung'];
			}
			$teile[] = implode( "\n", $abschnitt );
		}

		// Secret.
		$secret    = $daten['secret'];
		$abschnitt = array( __( 'CLIENT-SECRET', 'hbaes-entrasync' ) );
		if ( ! is_array( $secret ) ) {
			$abschnitt[] = __( 'Ablaufdatum unbekannt.', 'hbaes-entrasync' );
		} elseif ( $secret['ende'] <= $daten['bis'] ) {
			/* translators: %s: Datum */
			$abschnitt[] = sprintf( __( 'Abgelaufen am %s.', 'hbaes-entrasync' ), wp_date( (string) get_option( 'date_format' ), $secret['ende'] ) );
		} else {
			/* translators: 1: Datum, 2: Anzahl Tage */
			$abschnitt[] = sprintf( _n( 'Läuft am %1$s ab (in %2$d Tag).', 'Läuft am %1$s ab (in %2$d Tagen).', $secret['tage'], 'hbaes-entrasync' ), wp_date( (string) get_option( 'date_format' ), $secret['ende'] ), $secret['tage'] );
		}
		$teile[] = implode( "\n", $abschnitt );

		$teile[] = __( 'Protokoll und Einstellungen:', 'hbaes-entrasync' ) . ' ' . admin_url( 'options-general.php?page=hbaes-entrasync&tab=protokoll' ) . "\n"
			. __( 'Diese Zusammenfassung kommt nur, wenn im Zeitraum etwas passiert ist. Einstellen bzw. abschalten lässt sie sich auf dem Tab „Zusammenfassung“.', 'hbaes-entrasync' );

		return array(
			'betreff' => $betreff,
			'text'    => implode( "\n\n", $teile ),
		);
	}

	/**
	 * Sendet die Zusammenfassung eines Zeitraums, wenn etwas passiert ist.
	 *
	 * @param int  $von   Beginn (Unix-Zeit).
	 * @param int  $bis   Ende (Unix-Zeit).
	 * @param bool $immer Auch ohne Ereignisse senden (WP-CLI).
	 * @return string[] Empfänger, leer wenn nichts gesendet wurde.
	 */
	public function senden( int $von, int $bis, bool $immer = false ): array {
		$daten = $this->daten( $von, $bis );
		$an    = $this->empfaenger();
		if ( ! $an || ( ! $immer && ! self::hat_ereignisse( $daten, (bool) $this->einstellungen->wert( 'bericht_nur_fehler' ) ) ) ) {
			return array();
		}
		$mail = self::mail( $daten );
		// Kennzeichnet die Mail im Mail-Protokoll von Graph Mail for Microsoft Entra ID. Ohne das Plugin ohne Wirkung.
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Schnittstelle des Schwester-Plugins.
		do_action( 'hbaes_entra_graphmail_ausloeser', self::AUSLOESER );
		try {
			return wp_mail( $an, $mail['betreff'], $mail['text'] ) ? $an : array();
		} finally {
			do_action( 'hbaes_entra_graphmail_ausloeser', '' );
		}
		// phpcs:enable
	}
}
