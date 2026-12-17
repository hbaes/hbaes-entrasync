<?php
/**
 * Protokolltabelle der Synchronisierungsläufe.
 *
 * @package HbaesEntraSync
 */

namespace Hbaes\EntraSync;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Schema (dbDelta) und Zugriff auf {prefix}hbaes_entrasync_protokoll.
 */
final class Protokoll {

	/** Bei jeder Schemaänderung erhöhen. */
	public const SCHEMA_VERSION = 8;

	public const OPTION_SCHEMA = 'hbaes_entrasync_schema_version';

	/** Einträge älter als diese Anzahl Monate löscht aufraeumen() (täglicher Cron). */
	public const AUFBEWAHRUNG_MONATE = 3;

	/** Höchstlänge der Spalte meldung in Bytes (Spaltentyp TEXT fasst 65 535 Bytes). */
	public const MAX_MELDUNG_BYTES = 60000;

	/**
	 * Tabellenname mit Präfix.
	 *
	 * @return string
	 */
	public function tabelle(): string {
		global $wpdb;
		return $wpdb->prefix . 'hbaes_entrasync_protokoll';
	}

	/**
	 * Legt die Tabelle an bzw. passt sie an, wenn sich SCHEMA_VERSION geändert hat.
	 *
	 * @return void
	 */
	public function schema_aktualisieren(): void {
		if ( (int) get_option( self::OPTION_SCHEMA ) !== self::SCHEMA_VERSION ) {
			$this->tabelle_anlegen();
		}
	}

	/**
	 * Legt die Tabelle per dbDelta() an (INT, kein UNSIGNED; Zeitpunkt in UTC). Das Mail-Protokoll aus 2.x gehört jetzt
	 * zu Graph Mail for Microsoft Entra ID, das die alte Tabelle übernimmt und löscht.
	 *
	 * @return void
	 */
	public function tabelle_anlegen(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$sql = "CREATE TABLE {$this->tabelle()} (
			id INT NOT NULL AUTO_INCREMENT,
			zeitpunkt DATETIME NOT NULL,
			ausloeser VARCHAR(20) NOT NULL DEFAULT '',
			status VARCHAR(20) NOT NULL DEFAULT '',
			angelegt INT NOT NULL DEFAULT 0,
			aktualisiert INT NOT NULL DEFAULT 0,
			deaktiviert INT NOT NULL DEFAULT 0,
			reaktiviert INT NOT NULL DEFAULT 0,
			geloescht INT NOT NULL DEFAULT 0,
			unveraendert INT NOT NULL DEFAULT 0,
			probelauf TINYINT NOT NULL DEFAULT 0,
			meldung TEXT NULL,
			PRIMARY KEY  (id),
			KEY zeitpunkt (zeitpunkt)
		) {$wpdb->get_charset_collate()};";

		dbDelta( $sql );
		update_option( self::OPTION_SCHEMA, self::SCHEMA_VERSION, false );
	}

	/**
	 * Schreibt einen Eintrag.
	 *
	 * @param string               $ausloeser Auslöser.
	 * @param array<string, mixed> $ergebnis  Ergebnis aus Synchronisierung::ausfuehren().
	 * @return int ID des Eintrags (0 bei Fehler).
	 */
	public function schreiben( string $ausloeser, array $ergebnis ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$ok = $wpdb->insert(
			$this->tabelle(),
			array(
				'zeitpunkt'    => current_time( 'mysql', true ),
				'ausloeser'    => substr( $ausloeser, 0, 20 ),
				'status'       => substr( (string) ( $ergebnis['status'] ?? '' ), 0, 20 ),
				'angelegt'     => (int) ( $ergebnis['angelegt'] ?? 0 ),
				'aktualisiert' => (int) ( $ergebnis['aktualisiert'] ?? 0 ),
				'deaktiviert'  => (int) ( $ergebnis['deaktiviert'] ?? 0 ),
				'reaktiviert'  => (int) ( $ergebnis['reaktiviert'] ?? 0 ),
				'geloescht'    => (int) ( $ergebnis['geloescht'] ?? 0 ),
				'unveraendert' => (int) ( $ergebnis['unveraendert'] ?? 0 ),
				'probelauf'    => empty( $ergebnis['probelauf'] ) ? 0 : 1,
				'meldung'      => self::meldung( $ergebnis ),
			),
			array( '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%s' )
		);
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Text der Spalte meldung: Fehler, Hinweise, dann die Einzelheiten. Gekürzt auf MAX_MELDUNG_BYTES (TEXT fasst
	 * 65 535 Bytes), abgeschnitten werden also zuerst die Einzelheiten.
	 *
	 * @param array<string, mixed> $ergebnis Ergebnis des Laufs.
	 * @return string
	 */
	public static function meldung( array $ergebnis ): string {
		// Fehlertexte aus Exceptions sind HTML-maskiert (esc_html beim Werfen), gespeichert wird Klartext, maskiert wird bei der Ausgabe.
		$text = wp_specialchars_decode(
			implode(
				"\n",
				array_merge(
					(array) ( $ergebnis['fehler'] ?? array() ),
					(array) ( $ergebnis['hinweise'] ?? array() ),
					(array) ( $ergebnis['details'] ?? array() )
				)
			),
			ENT_QUOTES
		);
		if ( strlen( $text ) <= self::MAX_MELDUNG_BYTES ) {
			return $text;
		}
		return mb_strcut( $text, 0, self::MAX_MELDUNG_BYTES - 20, 'UTF-8' ) . ' … (gekürzt)';
	}

	/**
	 * Die letzten Einträge, neueste zuerst.
	 *
	 * @param int $anzahl Anzahl.
	 * @return array<int, object>
	 */
	public function letzte( int $anzahl = 20 ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (array) $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d', $this->tabelle(), max( 1, $anzahl ) )
		);
	}

	/**
	 * Löscht Einträge älter als AUFBEWAHRUNG_MONATE.
	 *
	 * @return int Anzahl gelöschter Einträge.
	 */
	public function aufraeumen(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE zeitpunkt < %s', $this->tabelle(), self::grenze() ) );
	}

	/**
	 * Zeitpunkt (UTC), vor dem Einträge gelöscht werden.
	 *
	 * @return string
	 */
	public static function grenze(): string {
		return ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) )
			->modify( sprintf( '-%d months', self::AUFBEWAHRUNG_MONATE ) )
			->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Entfernt die Tabelle (Deinstallation).
	 *
	 * @return void
	 */
	public function tabelle_loeschen(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $this->tabelle() ) );
	}
	/**
	 * Löscht Mail-Protokolle aus 1.x und 2.x, die Graph Mail for Microsoft Entra ID nicht übernommen hat
	 * (Deinstallation).
	 *
	 * @return void
	 */
	public function alte_mailtabellen_loeschen(): void {
		global $wpdb;
		foreach ( array( Migration::NEU_PRAEFIX, Migration::ALT_PRAEFIX ) as $praefix ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $praefix . 'mail_protokoll' ) );
		}
	}
}
