<?php
/**
 * Ablauf des Client-Secrets: aus Entra ID (Application.Read.All) oder von Hand eingetragen, mit Warnung im Backend.
 *
 * @package HbaesEntraSync
 */

namespace Hbaes\EntraSync;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Liest die Secrets der App-Registrierung einmal täglich (Transient), erkennt das verwendete Secret an den ersten drei
 * Zeichen (Feld `hint` in Graph) und warnt Administratoren vor dem Ablauf.
 */
final class SecretAblauf {

	/** Präfix des Transients (dazu md5 aus Mandant und Client-ID). */
	public const TRANSIENT = 'hbaes_entrasync_secret_';

	/** Ab so vielen Tagen vor Ablauf warnen (Filter hbaes_entrasync_secret_warntage). */
	public const WARNTAGE = 30;

	/** Ab so vielen Tagen vor Ablauf täglich eine Erinnerungsmail an die eingestellten Adressen. */
	public const ERINNERUNG_TAGE = 14;

	/** Ab so vielen Tagen vor Ablauf geht die Erinnerung zusätzlich an alle Administratoren. */
	public const ADMIN_TAGE = 7;

	/** Option mit dem Datum (JJJJ-MM-TT, Zeitzone der Site) der letzten Erinnerung, damit es nur eine je Tag gibt. */
	public const OPTION_ERINNERT = 'hbaes_entrasync_secret_erinnert';

	/** Nach so vielen Sekunden gilt der gespeicherte Stand als veraltet (die Seite fragt dann neu). */
	private const ALTER = DAY_IN_SECONDS;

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
	 * Registriert die Hooks: tägliche Abfrage (Aufräum-Cron), Zurücksetzen beim Speichern der Einstellungen, Warnung.
	 *
	 * @return void
	 */
	public function registrieren(): void {
		add_action(
			Plugin::AUFRAEUMEN_HOOK,
			function (): void {
				if ( $this->einstellungen->vollstaendig() ) {
					$this->aktualisieren();
					$this->erinnern();
				}
			}
		);
		// Neues Secret oder andere App: den gespeicherten Stand verwerfen (nicht bei jedem Speichern eines Tabs).
		add_action( 'update_option_' . Einstellungen::OPTION, array( $this, 'bei_aenderung' ), 10, 2 );
		if ( is_admin() ) {
			add_action( 'admin_notices', array( $this, 'warnung' ) );
		}
	}

	/**
	 * Name des Transients für Mandant und Client-ID.
	 *
	 * @return string
	 */
	public function transient(): string {
		return self::transient_name( (string) $this->einstellungen->wert( 'mandant_id' ), (string) $this->einstellungen->wert( 'client_id' ) );
	}

	/**
	 * Name des Transients zu Mandant und Client-ID.
	 *
	 * @param string $mandant   Mandanten-ID.
	 * @param string $client_id Client-ID.
	 * @return string
	 */
	private static function transient_name( string $mandant, string $client_id ): string {
		return self::TRANSIENT . md5( $mandant . '|' . $client_id );
	}

	/**
	 * Verwirft den gespeicherten Stand.
	 *
	 * @return void
	 */
	public function zuruecksetzen(): void {
		delete_transient( $this->transient() );
	}

	/**
	 * Beim Speichern der Einstellungen: Stand nur verwerfen, wenn sich Mandant, Client-ID oder Secret geändert haben.
	 * Andere Tabs speichern dieselbe Option, sonst stünde in der Statusübersicht bis zum nächsten Abruf
	 * „Ablauf unbekannt“.
	 *
	 * @param mixed $alt Bisheriger Wert der Option.
	 * @param mixed $neu Neuer Wert der Option.
	 * @return void
	 */
	public function bei_aenderung( mixed $alt, mixed $neu ): void {
		$alt = is_array( $alt ) ? $alt : array();
		$neu = is_array( $neu ) ? $neu : array();
		foreach ( array( 'mandant_id', 'client_id', 'client_secret' ) as $schluessel ) {
			if ( (string) ( $alt[ $schluessel ] ?? '' ) !== (string) ( $neu[ $schluessel ] ?? '' ) ) {
				// Beide Namen löschen: Bei geändertem Mandanten bzw. Client gehört der alte Stand zur alten App.
				delete_transient( self::transient_name( (string) ( $alt['mandant_id'] ?? '' ), (string) ( $alt['client_id'] ?? '' ) ) );
				delete_transient( self::transient_name( (string) ( $neu['mandant_id'] ?? '' ), (string) ( $neu['client_id'] ?? '' ) ) );
				return;
			}
		}
	}

	/**
	 * Fragt die Secrets bei Graph ab und speichert das Ergebnis (bei Fehlern mit Fehlertext).
	 *
	 * @return array{secrets: array<int, array<string, mixed>>, fehler: string, zeit: int}
	 */
	public function aktualisieren(): array {
		$stand = array(
			'secrets' => array(),
			'fehler'  => '',
			'zeit'    => time(),
		);
		try {
			// Im Backend (Tab Entra ID, „Jetzt prüfen“) nur kurz warten, im Aufräum-Cron und per WP-CLI länger.
			$ausloeser = wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ? 'cron' : 'admin';
			$this->graph->wartezeit_zuruecksetzen( Synchronisierung::wartezeit( $ausloeser ) );
			$stand['secrets'] = $this->graph->secrets_abrufen();
		} catch ( GraphFehler $e ) {
			$stand['fehler'] = $e->getMessage();
		}
		// Länger als ALTER halten, damit die Warnung bis zur nächsten täglichen Abfrage bleibt.
		set_transient( $this->transient(), $stand, 2 * self::ALTER );
		return $stand;
	}

	/**
	 * Gespeicherter Stand, ohne gespeicherten (oder bei veraltetem) Stand optional neu abgefragt.
	 *
	 * @param bool $abrufen Bei fehlendem oder veraltetem Stand Graph fragen (nicht bei jedem Seitenaufruf).
	 * @return array{secrets: array<int, array<string, mixed>>, fehler: string, zeit: int}|null
	 */
	public function stand( bool $abrufen = true ): ?array {
		$stand = get_transient( $this->transient() );
		$stand = is_array( $stand ) && isset( $stand['secrets'], $stand['zeit'] ) ? $stand : null;
		if ( $abrufen && $this->einstellungen->vollstaendig() && ( null === $stand || time() - (int) $stand['zeit'] > self::ALTER ) ) {
			$stand = $this->aktualisieren();
		}
		return $stand;
	}

	/**
	 * Secrets, die zum verwendeten Secret passen (gleiche ersten drei Zeichen wie `hint`).
	 *
	 * @param array<int, array<string, mixed>> $secrets Secrets aus Graph.
	 * @return array<int, array<string, mixed>>
	 */
	public function verwendete( array $secrets ): array {
		$hinweis = substr( $this->einstellungen->client_secret(), 0, 3 );
		if ( '' === $hinweis ) {
			return array();
		}
		return array_values( array_filter( $secrets, static fn( array $s ): bool => (string) $s['hinweis'] === $hinweis ) );
	}

	/**
	 * Ablauf des verwendeten Secrets: aus Entra ID, sonst das von Hand eingetragene Datum. Passen mehrere Secrets
	 * (gleiche ersten Zeichen), gilt das, das zuerst abläuft.
	 *
	 * @param bool $abrufen Siehe stand().
	 * @return array{ende: int, tage: int, quelle: string, name: string}|null Quelle 'graph' oder 'manuell'.
	 */
	public function ablauf( bool $abrufen = true ): ?array {
		$stand     = $this->stand( $abrufen );
		$verwendet = null !== $stand ? $this->verwendete( $stand['secrets'] ) : array();
		if ( $verwendet ) {
			return array(
				'ende'   => (int) $verwendet[0]['ende'],
				'tage'   => self::tage( (int) $verwendet[0]['ende'] ),
				'quelle' => 'graph',
				'name'   => (string) $verwendet[0]['name'],
			);
		}
		$manuell = self::datum( (string) $this->einstellungen->wert( 'secret_ablauf' ) );
		if ( null === $manuell ) {
			return null;
		}
		return array(
			'ende'   => $manuell,
			'tage'   => self::tage( $manuell ),
			'quelle' => 'manuell',
			'name'   => '',
		);
	}

	/**
	 * Unix-Zeit zu einem Datum „JJJJ-MM-TT“ (Beginn des Tages in der Zeitzone der Site).
	 *
	 * @param string $datum Datum.
	 * @return int|null Null bei leerem oder ungültigem Datum.
	 */
	public static function datum( string $datum ): ?int {
		$zeit = \DateTimeImmutable::createFromFormat( '!Y-m-d', $datum, wp_timezone() );
		return false !== $zeit && $zeit->format( 'Y-m-d' ) === $datum ? $zeit->getTimestamp() : null;
	}

	/**
	 * Volle Tage bis zum Ablauf (negativ, wenn abgelaufen).
	 *
	 * @param int $ende Ablauf (Unix-Zeit).
	 * @return int
	 */
	public static function tage( int $ende ): int {
		return (int) floor( ( $ende - time() ) / DAY_IN_SECONDS );
	}

	/**
	 * Ab wie vielen Tagen vor Ablauf gewarnt wird.
	 *
	 * @return int
	 */
	public static function warntage(): int {
		/**
		 * Filtert, ab wie vielen Tagen vor Ablauf des Client-Secrets im Backend gewarnt wird.
		 *
		 * @param int $tage Tage (Standard WARNTAGE).
		 */
		return max( 0, (int) apply_filters( 'hbaes_entrasync_secret_warntage', self::WARNTAGE ) );
	}

	/**
	 * Empfänger der Erinnerung: eingestellte Adressen (leer = Administrator-Adresse der Site), ab ADMIN_TAGE vor Ablauf
	 * dazu alle Administratoren. Ohne Sperradressen und ohne Duplikate.
	 *
	 * @param int $tage Tage bis zum Ablauf (negativ = abgelaufen).
	 * @return string[]
	 */
	public function empfaenger( int $tage ): array {
		$liste = array_map( 'strval', (array) $this->einstellungen->wert( 'secret_erinnerung_an' ) );
		if ( ! $liste ) {
			$liste[] = (string) get_option( 'admin_email' );
		}
		if ( $tage <= self::ADMIN_TAGE ) {
			foreach ( get_users(
				array(
					'role'   => 'administrator',
					'fields' => array( 'user_email' ),
				)
			) as $admin ) {
				$liste[] = (string) $admin->user_email;
			}
		}
		$ergebnis = array();
		foreach ( $liste as $adresse ) {
			$adresse = strtolower( trim( $adresse ) );
			if ( is_email( $adresse ) && ! str_ends_with( $adresse, '@entrasync.invalid' ) ) {
				$ergebnis[ $adresse ] = $adresse;
			}
		}
		return array_values( $ergebnis );
	}

	/**
	 * Tägliche Erinnerungsmail ab ERINNERUNG_TAGE vor Ablauf, auch nach Ablauf, bis ein neues Secret eingetragen ist.
	 * Höchstens eine je Tag (OPTION_ERINNERT). Liest nur den gespeicherten Stand.
	 *
	 * @return string[] Empfänger, an die gesendet wurde (leer, wenn nichts zu tun war oder der Versand scheiterte).
	 */
	public function erinnern(): array {
		if ( ! $this->einstellungen->wert( 'secret_erinnerung' ) || ! $this->einstellungen->vollstaendig() ) {
			return array();
		}
		$ablauf = $this->ablauf( false );
		$heute  = wp_date( 'Y-m-d' );
		if ( null === $ablauf || $ablauf['tage'] > self::ERINNERUNG_TAGE || get_option( self::OPTION_ERINNERT ) === $heute ) {
			return array();
		}
		$an = $this->empfaenger( $ablauf['tage'] );
		if ( ! $an ) {
			return array();
		}

		$seite      = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$datum      = wp_date( (string) get_option( 'date_format' ), $ablauf['ende'] );
		$abgelaufen = $ablauf['ende'] <= time();
		$betreff    = $abgelaufen
			? sprintf( /* translators: %s: Name der Site */ __( '[%s] Sync for Microsoft Entra ID: Das Client-Secret ist abgelaufen', 'hbaes-entrasync' ), $seite )
			: sprintf( /* translators: 1: Name der Site, 2: Anzahl Tage */ _n( '[%1$s] Sync for Microsoft Entra ID: Das Client-Secret läuft in %2$d Tag ab', '[%1$s] Sync for Microsoft Entra ID: Das Client-Secret läuft in %2$d Tagen ab', $ablauf['tage'], 'hbaes-entrasync' ), $seite, $ablauf['tage'] );
		$zeilen     = array(
			$abgelaufen
				? sprintf( /* translators: 1: Name der Site, 2: Adresse der Site, 3: Datum */ __( 'Das Client-Secret der App-Registrierung, mit der Sync for Microsoft Entra ID auf „%1$s“ (%2$s) auf Microsoft Entra ID zugreift, ist am %3$s abgelaufen. Abgleich und Anmeldung mit Microsoft funktionieren nicht mehr, ebenso der E-Mail-Versand mit Graph Mail, wenn es diese Zugangsdaten verwendet.', 'hbaes-entrasync' ), $seite, home_url( '/' ), $datum )
				: sprintf( /* translators: 1: Name der Site, 2: Adresse der Site, 3: Datum */ __( 'Das Client-Secret der App-Registrierung, mit der Sync for Microsoft Entra ID auf „%1$s“ (%2$s) auf Microsoft Entra ID zugreift, läuft am %3$s ab. Danach funktionieren Abgleich und Anmeldung mit Microsoft nicht mehr, ebenso der E-Mail-Versand mit Graph Mail, wenn es diese Zugangsdaten verwendet.', 'hbaes-entrasync' ), $seite, home_url( '/' ), $datum ),
		);
		if ( '' !== $ablauf['name'] ) {
			/* translators: %s: Beschreibung des Secrets in Entra ID */
			$zeilen[] = sprintf( __( 'Secret in Entra ID: „%s“', 'hbaes-entrasync' ), $ablauf['name'] );
		}
		$zeilen[] = __( 'So wird es erneuert:', 'hbaes-entrasync' ) . "\n"
			. __( '1. In Microsoft Entra ID unter „App-Registrierungen“ die App öffnen, dann „Zertifikate & Geheimnisse“ → „Neuer geheimer Clientschlüssel“.', 'hbaes-entrasync' ) . "\n"
			. __( '2. Den neuen Wert in wp-config.php (HBAES_ENTRASYNC_CLIENT_SECRET) bzw. auf dem Tab „Entra ID“ eintragen.', 'hbaes-entrasync' ) . "\n"
			. __( '3. Das alte Secret in Entra ID löschen.', 'hbaes-entrasync' );
		$zeilen[] = __( 'Einstellungen:', 'hbaes-entrasync' ) . ' ' . admin_url( 'options-general.php?page=hbaes-entrasync&tab=konfiguration' );
		$zeilen[] = __( 'Diese Erinnerung kommt täglich, bis ein neues Secret eingetragen ist. Abschalten lässt sie sich auf dem Tab „Entra ID“.', 'hbaes-entrasync' );

		if ( ! wp_mail( $an, $betreff, implode( "\n\n", $zeilen ) ) ) {
			return array();
		}
		update_option( self::OPTION_ERINNERT, $heute, false );
		return $an;
	}

	/**
	 * Warnung für Administratoren im Backend, wenn das Secret bald abläuft oder abgelaufen ist. Liest nur den
	 * gespeicherten Stand (keine Graph-Abfrage beim Seitenaufruf).
	 *
	 * @return void
	 */
	public function warnung(): void {
		if ( ! current_user_can( 'manage_options' ) || ! $this->einstellungen->vollstaendig() ) {
			return;
		}
		$ablauf = $this->ablauf( false );
		if ( null === $ablauf || $ablauf['tage'] > self::warntage() ) {
			return;
		}
		$datum = wp_date( (string) get_option( 'date_format' ), $ablauf['ende'] );
		$text  = $ablauf['ende'] <= time()
			? sprintf( /* translators: %s: Datum */ __( 'Sync for Microsoft Entra ID: Das Client-Secret ist am %s abgelaufen. Abgleich und SSO funktionieren nicht mehr, ebenso Graph Mail mit diesen Zugangsdaten.', 'hbaes-entrasync' ), $datum )
			: sprintf( /* translators: 1: Datum, 2: Anzahl Tage */ _n( 'Sync for Microsoft Entra ID: Das Client-Secret läuft am %1$s ab (in %2$d Tag).', 'Sync for Microsoft Entra ID: Das Client-Secret läuft am %1$s ab (in %2$d Tagen).', $ablauf['tage'], 'hbaes-entrasync' ), $datum, $ablauf['tage'] );
		printf(
			'<div class="notice %1$s"><p>%2$s <a href="%3$s">%4$s</a></p></div>',
			esc_attr( $ablauf['ende'] <= time() ? 'notice-error' : 'notice-warning' ),
			esc_html( $text ),
			esc_url( admin_url( 'options-general.php?page=hbaes-entrasync&tab=konfiguration' ) ),
			esc_html__( 'Neues Secret in Entra ID anlegen und hier eintragen', 'hbaes-entrasync' )
		);
	}
}
