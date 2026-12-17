<?php
/**
 * Protokoll des E-Mail-Versands über Microsoft Graph (getrennt vom Protokoll der Synchronisierung).
 *
 * @package HbaesEntraSync
 */

namespace Hbaes\EntraSync;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ein Eintrag je Mail (gesendet oder gescheitert) in {prefix}hbaes_entrasync_mail_protokoll: Empfänger, Betreff,
 * Anhänge, Verfahren und Fehler, nie der Inhalt. Die Tabelle legt Protokoll::tabelle_anlegen() mit an (gemeinsame
 * Schema-Version), aufgeräumt wird wie das Sync-Protokoll nach Protokoll::AUFBEWAHRUNG_MONATE.
 */
final class MailProtokoll {

	/** Status: Graph hat die Mail angenommen. */
	public const GESENDET = 'gesendet';

	/** Status: Versand gescheitert (wp_mail() lieferte false). */
	public const FEHLER = 'fehler';

	/** So viele Tage bleibt der Inhalt einer nicht zugestellten Mail gespeichert (danach nur der Protokolleintrag). */
	public const ABLAGE_TAGE = 30;

	/**
	 * Tabellenname mit Präfix.
	 *
	 * @return string
	 */
	public static function tabelle(): string {
		global $wpdb;
		return $wpdb->prefix . 'hbaes_entrasync_mail_protokoll';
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
			inhalt LONGTEXT NULL,
			versuche INT NOT NULL DEFAULT 0,
			naechster_versuch DATETIME NULL,
			PRIMARY KEY  (id),
			KEY zeitpunkt (zeitpunkt),
			KEY naechster_versuch (naechster_versuch)
		) {$wpdb->get_charset_collate()};";
	}

	/**
	 * Schreibt einen Eintrag.
	 *
	 * @param array<string, mixed> $eintrag Schlüssel: ausloeser, status, verfahren, absender, empfaenger (string[]),
	 *                                      betreff, anhaenge, groesse (Bytes), dauer_ms, meldung, inhalt
	 *                                      (verschlüsselt, nur bei nicht zugestellten Mails), naechster_versuch
	 *                                      (Unix-Zeit der automatischen Wiederholung).
	 * @return int ID des Eintrags (0 bei Fehler).
	 */
	public function schreiben( array $eintrag ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$ok = $wpdb->insert(
			self::tabelle(),
			array(
				'zeitpunkt'         => current_time( 'mysql', true ),
				'ausloeser'         => substr( (string) ( $eintrag['ausloeser'] ?? 'wp_mail' ), 0, 20 ),
				'status'            => substr( (string) ( $eintrag['status'] ?? '' ), 0, 20 ),
				'verfahren'         => substr( (string) ( $eintrag['verfahren'] ?? '' ), 0, 20 ),
				'absender'          => mb_substr( (string) ( $eintrag['absender'] ?? '' ), 0, 190 ),
				'empfaenger'        => mb_substr( implode( ', ', (array) ( $eintrag['empfaenger'] ?? array() ) ), 0, 10000 ),
				'betreff'           => mb_substr( (string) ( $eintrag['betreff'] ?? '' ), 0, 255 ),
				'anhaenge'          => (int) ( $eintrag['anhaenge'] ?? 0 ),
				'groesse'           => min( 2147483647, (int) ( $eintrag['groesse'] ?? 0 ) ),
				'dauer_ms'          => (int) ( $eintrag['dauer_ms'] ?? 0 ),
				'meldung'           => mb_substr( wp_specialchars_decode( (string) ( $eintrag['meldung'] ?? '' ), ENT_QUOTES ), 0, 10000 ),
				'inhalt'            => '' !== (string) ( $eintrag['inhalt'] ?? '' ) ? (string) $eintrag['inhalt'] : null,
				'naechster_versuch' => ! empty( $eintrag['naechster_versuch'] ) ? gmdate( 'Y-m-d H:i:s', (int) $eintrag['naechster_versuch'] ) : null,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s' )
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
			$wpdb->prepare( 'SELECT id, zeitpunkt, ausloeser, status, verfahren, absender, empfaenger, betreff, anhaenge, groesse, dauer_ms, meldung, versuche, naechster_versuch, (inhalt IS NOT NULL) AS gespeichert FROM %i ORDER BY id DESC LIMIT %d', self::tabelle(), max( 1, $anzahl ) )
		);
	}

	/**
	 * Nicht zugestellte Mails mit gespeichertem Inhalt, neueste zuerst (ohne den Inhalt selbst).
	 *
	 * @param int $anzahl Anzahl.
	 * @return array<int, object>
	 */
	public function nicht_zugestellt( int $anzahl = 100 ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (array) $wpdb->get_results(
			$wpdb->prepare( 'SELECT id, zeitpunkt, ausloeser, status, verfahren, absender, empfaenger, betreff, anhaenge, groesse, dauer_ms, meldung, versuche, naechster_versuch, (inhalt IS NOT NULL) AS gespeichert FROM %i WHERE inhalt IS NOT NULL ORDER BY id DESC LIMIT %d', self::tabelle(), max( 1, $anzahl ) )
		);
	}

	/**
	 * Anzahl der nicht zugestellten Mails mit gespeichertem Inhalt.
	 *
	 * @return int
	 */
	public function anzahl_nicht_zugestellt(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE inhalt IS NOT NULL', self::tabelle() ) );
	}

	/**
	 * Ein Eintrag mit gespeichertem Inhalt (verschlüsselt, Spalte inhalt).
	 *
	 * @param int $id ID.
	 * @return object|null
	 */
	public function ablage( int $id ): ?object {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$zeile = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d AND inhalt IS NOT NULL', self::tabelle(), $id ) );
		return is_object( $zeile ) ? $zeile : null;
	}

	/**
	 * Löscht den gespeicherten Inhalt eines Eintrags (der Protokolleintrag bleibt) und ergänzt die Meldung.
	 *
	 * @param int    $id     ID.
	 * @param string $zusatz Zeile, die an die Meldung angehängt wird (z. B. „Erneut gesendet …“).
	 * @return bool
	 */
	public function ablage_loeschen( int $id, string $zusatz = '' ): bool {
		return $this->ablage_aendern( $id, array( 'inhalt' => null ), $zusatz );
	}

	/**
	 * Ändert einen Eintrag mit gespeichertem Inhalt und hängt eine Zeile an die Meldung an. Erlaubte Felder: status,
	 * verfahren, dauer_ms, inhalt (null = löschen), versuche, naechster_versuch (Unix-Zeit, 0/null = keiner).
	 *
	 * @param int                  $id     ID.
	 * @param array<string, mixed> $felder Felder.
	 * @param string               $zusatz Zeile für die Meldung.
	 * @return bool false, wenn es den Eintrag (mit Inhalt) nicht gibt.
	 */
	public function ablage_aendern( int $id, array $felder, string $zusatz = '' ): bool {
		global $wpdb;
		$zeile = $this->ablage( $id );
		if ( null === $zeile ) {
			return false;
		}
		$werte = array();
		foreach ( array( 'status', 'verfahren', 'dauer_ms', 'inhalt', 'versuche', 'naechster_versuch' ) as $feld ) {
			if ( array_key_exists( $feld, $felder ) ) {
				$werte[ $feld ] = $felder[ $feld ];
			}
		}
		if ( array_key_exists( 'naechster_versuch', $werte ) ) {
			$werte['naechster_versuch'] = ! empty( $werte['naechster_versuch'] ) ? gmdate( 'Y-m-d H:i:s', (int) $werte['naechster_versuch'] ) : null;
		}
		if ( array_key_exists( 'inhalt', $werte ) && null === $werte['inhalt'] ) {
			$werte['naechster_versuch'] = null;
		}
		if ( '' !== $zusatz ) {
			$meldung          = (string) $zeile->meldung;
			$werte['meldung'] = mb_substr( ( '' !== $meldung ? $meldung . "\n" : '' ) . wp_specialchars_decode( $zusatz, ENT_QUOTES ), 0, 10000 );
		}
		if ( ! $werte ) {
			return true;
		}
		$formate = array_map( static fn( string $feld ): string => in_array( $feld, array( 'dauer_ms', 'versuche' ), true ) ? '%d' : '%s', array_keys( $werte ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return false !== $wpdb->update( self::tabelle(), $werte, array( 'id' => $id ), $formate, array( '%d' ) );
	}

	/**
	 * Fällige automatische Wiederholungen (IDs), älteste zuerst.
	 *
	 * @param int $anzahl Höchstens so viele.
	 * @return int[]
	 */
	public function faellige( int $anzahl = 20 ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE inhalt IS NOT NULL AND naechster_versuch IS NOT NULL AND naechster_versuch <= %s ORDER BY naechster_versuch, id LIMIT %d',
				self::tabelle(),
				gmdate( 'Y-m-d H:i:s' ),
				max( 1, $anzahl )
			)
		);
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Zeitpunkt der nächsten geplanten Wiederholung.
	 *
	 * @return int Unix-Zeit, 0 = keine.
	 */
	public function naechste_wiederholung(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$zeit = $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(naechster_versuch) FROM %i WHERE inhalt IS NOT NULL AND naechster_versuch IS NOT NULL', self::tabelle() ) );
		return $zeit ? (int) strtotime( (string) $zeit . ' UTC' ) : 0;
	}

	/**
	 * Löscht Einträge älter als Protokoll::AUFBEWAHRUNG_MONATE und Inhalte älter als ABLAGE_TAGE.
	 *
	 * @return int Anzahl gelöschter Einträge.
	 */
	public function aufraeumen(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET inhalt = NULL, naechster_versuch = NULL WHERE inhalt IS NOT NULL AND zeitpunkt < %s', self::tabelle(), gmdate( 'Y-m-d H:i:s', time() - self::ABLAGE_TAGE * DAY_IN_SECONDS ) ) );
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
