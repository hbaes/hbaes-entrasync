<?php
/**
 * Protokoll des E-Mail-Versands über Microsoft Graph (getrennt vom Protokoll der Synchronisierung).
 *
 * @package HbaesAzureSync
 */

namespace Hbaes\AzureSync;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ein Eintrag je Mail (gesendet oder gescheitert) in {prefix}hbaes_azuresync_mail_protokoll: Empfänger, Betreff,
 * Anhänge, Verfahren und Fehler, nie der Inhalt. Die Tabelle legt Protokoll::tabelle_anlegen() mit an (gemeinsame
 * Schema-Version), aufgeräumt wird wie das Sync-Protokoll nach Protokoll::AUFBEWAHRUNG_MONATE.
 */
final class MailProtokoll {

	/** Status: Graph hat die Mail angenommen. */
	public const GESENDET = 'gesendet';

	/** Status: Versand gescheitert (wp_mail() lieferte false). */
	public const FEHLER = 'fehler';

	/**
	 * Tabellenname mit Präfix.
	 *
	 * @return string
	 */
	public static function tabelle(): string {
		global $wpdb;
		return $wpdb->prefix . 'hbaes_azuresync_mail_protokoll';
	}

	/**
	 * CREATE TABLE für dbDelta() (INT, kein UNSIGNED; Zeitpunkt in UTC).
	 *
	 * @return string
	 */
	public static function sql(): string {
		global $wpdb;
		$tabelle = self::tabelle();
		return "CREATE TABLE {$tabelle} (
			id INT NOT NULL AUTO_INCREMENT,
			zeitpunkt DATETIME NOT NULL,
			ausloeser VARCHAR(20) NOT NULL DEFAULT '',
			status VARCHAR(20) NOT NULL DEFAULT '',
			verfahren VARCHAR(20) NOT NULL DEFAULT '',
			absender VARCHAR(190) NOT NULL DEFAULT '',
			empfaenger TEXT NULL,
			betreff VARCHAR(255) NOT NULL DEFAULT '',
			anhaenge INT NOT NULL DEFAULT 0,
			groesse INT NOT NULL DEFAULT 0,
			dauer_ms INT NOT NULL DEFAULT 0,
			meldung TEXT NULL,
			PRIMARY KEY  (id),
			KEY zeitpunkt (zeitpunkt)
		) {$wpdb->get_charset_collate()};";
	}

	/**
	 * Schreibt einen Eintrag.
	 *
	 * @param array<string, mixed> $eintrag Schlüssel: ausloeser, status, verfahren, absender, empfaenger (string[]),
	 *                                      betreff, anhaenge, groesse (Bytes), dauer_ms, meldung.
	 * @return int ID des Eintrags (0 bei Fehler).
	 */
	public function schreiben( array $eintrag ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$ok = $wpdb->insert(
			self::tabelle(),
			array(
				'zeitpunkt'  => current_time( 'mysql', true ),
				'ausloeser'  => substr( (string) ( $eintrag['ausloeser'] ?? 'wp_mail' ), 0, 20 ),
				'status'     => substr( (string) ( $eintrag['status'] ?? '' ), 0, 20 ),
				'verfahren'  => substr( (string) ( $eintrag['verfahren'] ?? '' ), 0, 20 ),
				'absender'   => mb_substr( (string) ( $eintrag['absender'] ?? '' ), 0, 190 ),
				'empfaenger' => mb_substr( implode( ', ', (array) ( $eintrag['empfaenger'] ?? array() ) ), 0, 10000 ),
				'betreff'    => mb_substr( (string) ( $eintrag['betreff'] ?? '' ), 0, 255 ),
				'anhaenge'   => (int) ( $eintrag['anhaenge'] ?? 0 ),
				'groesse'    => min( 2147483647, (int) ( $eintrag['groesse'] ?? 0 ) ),
				'dauer_ms'   => (int) ( $eintrag['dauer_ms'] ?? 0 ),
				'meldung'    => mb_substr( (string) ( $eintrag['meldung'] ?? '' ), 0, 10000 ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s' )
		);
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Die letzten Einträge, neueste zuerst.
	 *
	 * @param int $anzahl Anzahl.
	 * @return array<int, object>
	 */
	public function letzte( int $anzahl = 50 ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (array) $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d', self::tabelle(), max( 1, $anzahl ) )
		);
	}

	/**
	 * Löscht Einträge älter als Protokoll::AUFBEWAHRUNG_MONATE.
	 *
	 * @return int Anzahl gelöschter Einträge.
	 */
	public function aufraeumen(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE zeitpunkt < %s', self::tabelle(), Protokoll::grenze() ) );
	}

	/**
	 * Entfernt die Tabelle (Deinstallation).
	 *
	 * @return void
	 */
	public function tabelle_loeschen(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::tabelle() ) );
	}
}
