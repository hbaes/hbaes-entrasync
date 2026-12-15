<?php
/**
 * Ablauf des Client-Secrets: aus Entra ID (Application.Read.All) oder von Hand eingetragen, mit Warnung im Backend.
 *
 * @package HbaesAzureSync
 */

namespace Hbaes\AzureSync;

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
	public const TRANSIENT = 'hbaes_azuresync_secret_';

	/** Ab so vielen Tagen vor Ablauf warnen (Filter hbaes_azuresync_secret_warntage). */
	public const WARNTAGE = 30;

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
				}
			}
		);
		// Neues Secret oder andere App: den gespeicherten Stand verwerfen.
		add_action( 'update_option_' . Einstellungen::OPTION, array( $this, 'zuruecksetzen' ), 10, 0 );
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
		return self::TRANSIENT . md5( $this->einstellungen->wert( 'mandant_id' ) . '|' . $this->einstellungen->wert( 'client_id' ) );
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
			$this->graph->wartezeit_zuruecksetzen();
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
		return max( 0, (int) apply_filters( 'hbaes_azuresync_secret_warntage', self::WARNTAGE ) );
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
			/* translators: %s: Datum */
			? sprintf( __( 'Azure-Sync: Das Client-Secret ist am %s abgelaufen. Abgleich, SSO und E-Mail-Versand funktionieren nicht mehr.', 'hbaes-azuresync' ), $datum )
			/* translators: 1: Datum, 2: Anzahl Tage */
			: sprintf( _n( 'Azure-Sync: Das Client-Secret läuft am %1$s ab (in %2$d Tag).', 'Azure-Sync: Das Client-Secret läuft am %1$s ab (in %2$d Tagen).', $ablauf['tage'], 'hbaes-azuresync' ), $datum, $ablauf['tage'] );
		printf(
			'<div class="notice %1$s"><p>%2$s <a href="%3$s">%4$s</a></p></div>',
			esc_attr( $ablauf['ende'] <= time() ? 'notice-error' : 'notice-warning' ),
			esc_html( $text ),
			esc_url( admin_url( 'options-general.php?page=hbaes-azuresync&tab=konfiguration' ) ),
			esc_html__( 'Neues Secret in Entra ID anlegen und hier eintragen', 'hbaes-azuresync' )
		);
	}
}
