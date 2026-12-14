<?php
/**
 * Zugriff auf die Plugin-Einstellungen (eine Option als Array).
 *
 * @package HbaesAzureSync
 */

namespace Hbaes\AzureSync;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Liest, prüft und bereinigt die Einstellungen.
 */
final class Einstellungen {

	/** Name der Option (Autoload aus, enthält ggf. das Client-Secret). */
	public const OPTION = 'hbaes_azuresync_einstellungen';

	/** Erlaubte Cron-Intervalle ('aus' = kein zeitgesteuerter Abgleich). */
	public const INTERVALLE = array( 'aus', 'hourly', 'twicedaily', 'daily' );

	/** Standardwerte. */
	private const STANDARD = array(
		'mandant_id'               => '',
		'client_id'                => '',
		'client_secret'            => '',
		'gruppe_id'                => '',
		'standardrolle'            => 'subscriber',
		'intervall'                => 'aus',
		'fehlende_deaktivieren'    => false,
		'deaktivierte_loeschen'    => false,
		'bei_login_aktualisieren'  => true,
		'profilfoto_uebernehmen'   => true,
		'gruppen_als_rollen'       => true,
		'benutzer_whitelist'       => array(),
		'benutzer_blacklist'       => array(),
		'gruppen_whitelist'        => array(),
		'gruppen_blacklist'        => array(),
		'benutzer_anlegen'         => true,
		'login_zuordnen'           => false,
		'kontenzuordnung'          => array(),
		'sso_aktiv'                => false,
		'foto_intervall_stunden'   => 6,
		'mail_aktiv'               => false,
		'mail_absender'            => '',
		'mail_gesendete_speichern' => true,
	);

	/** Höchstwert für foto_intervall_stunden (eine Woche). */
	public const FOTO_INTERVALL_MAX = 168;

	/** Felder je Tab der Einstellungsseite (bereinigen() übernimmt nur die Felder des abgeschickten Tabs). */
	public const TABS = array(
		'konfiguration'    => array( 'mandant_id', 'client_id', 'client_secret', 'sso_aktiv' ),
		'synchronisierung' => array(
			'gruppe_id',
			'benutzer_whitelist',
			'benutzer_blacklist',
			'benutzer_anlegen',
			'login_zuordnen',
			'kontenzuordnung',
			'standardrolle',
			'intervall',
			'fehlende_deaktivieren',
			'deaktivierte_loeschen',
			'bei_login_aktualisieren',
			'profilfoto_uebernehmen',
			'foto_intervall_stunden',
			'gruppen_als_rollen',
			'gruppen_whitelist',
			'gruppen_blacklist',
		),
		'mail'             => array( 'mail_aktiv', 'mail_absender', 'mail_gesendete_speichern' ),
	);

	/**
	 * Alle Einstellungen, mit Standardwerten ergänzt.
	 *
	 * @return array<string, mixed>
	 */
	public function alle(): array {
		$werte = get_option( self::OPTION, array() );
		return array_merge( self::STANDARD, is_array( $werte ) ? $werte : array() );
	}

	/**
	 * Ein einzelner Wert.
	 *
	 * @param string $schluessel Schlüssel aus STANDARD.
	 * @return mixed
	 */
	public function wert( string $schluessel ): mixed {
		return $this->alle()[ $schluessel ] ?? null;
	}

	/**
	 * Client-Secret: die Konstante HBAES_AZURESYNC_CLIENT_SECRET (wp-config.php) hat Vorrang vor der Option.
	 *
	 * @return string
	 */
	public function client_secret(): string {
		if ( $this->secret_aus_konstante() ) {
			return (string) constant( 'HBAES_AZURESYNC_CLIENT_SECRET' );
		}
		return (string) $this->wert( 'client_secret' );
	}

	/**
	 * Ob das Secret aus wp-config.php kommt.
	 *
	 * @return bool
	 */
	public function secret_aus_konstante(): bool {
		return defined( 'HBAES_AZURESYNC_CLIENT_SECRET' ) && '' !== (string) constant( 'HBAES_AZURESYNC_CLIENT_SECRET' );
	}

	/**
	 * Ob alle Zugangsdaten für Graph vorhanden sind.
	 *
	 * @return bool
	 */
	public function vollstaendig(): bool {
		return '' !== $this->wert( 'mandant_id' ) && '' !== $this->wert( 'client_id' ) && '' !== $this->client_secret();
	}

	/**
	 * Ob ein Entra-Benutzer die Benutzer-White-/Blacklist passiert (verglichen mit UPN, E-Mail und Anzeigename).
	 *
	 * @param array<string, mixed> $eintrag Normalisierter Eintrag (GraphClient::normalisieren()).
	 * @return bool
	 */
	public function benutzer_zugelassen( array $eintrag ): bool {
		return Muster::zugelassen(
			array( (string) ( $eintrag['upn'] ?? '' ), (string) ( $eintrag['email'] ?? '' ), (string) ( $eintrag['anzeigename'] ?? '' ) ),
			(array) $this->wert( 'benutzer_whitelist' ),
			(array) $this->wert( 'benutzer_blacklist' )
		);
	}

	/**
	 * Ob eine Gruppe die Gruppen-White-/Blacklist passiert (verglichen mit Name und Objekt-ID).
	 *
	 * @param array{objekt_id: string, name: string} $gruppe Gruppe.
	 * @return bool
	 */
	public function gruppe_zugelassen( array $gruppe ): bool {
		return Muster::zugelassen(
			array( $gruppe['name'], $gruppe['objekt_id'] ),
			(array) $this->wert( 'gruppen_whitelist' ),
			(array) $this->wert( 'gruppen_blacklist' )
		);
	}

	/**
	 * Sanitize-Callback der Settings API. Ein leeres Secret-Feld behält das gespeicherte Secret.
	 *
	 * Enthält die Eingabe `_tab`, werden nur die Felder dieses Tabs übernommen, alle anderen bleiben, wie sie sind
	 * (sonst würde z. B. das Speichern der Konfiguration alle Checkboxen der Synchronisierung ausschalten).
	 *
	 * @param mixed $eingabe Formulardaten.
	 * @return array<string, mixed>
	 */
	public function bereinigen( mixed $eingabe ): array {
		$eingabe = is_array( $eingabe ) ? $eingabe : array();
		$alt     = $this->alle();
		$tab     = (string) ( $eingabe['_tab'] ?? '' );
		$felder  = self::TABS[ $tab ] ?? array_merge( ...array_values( self::TABS ) );

		$secret = isset( $eingabe['client_secret'] ) ? trim( (string) $eingabe['client_secret'] ) : '';
		$rolle  = sanitize_key( (string) ( $eingabe['standardrolle'] ?? '' ) );
		if ( 'administrator' === $rolle || null === get_role( $rolle ) ) {
			$rolle = self::STANDARD['standardrolle'];
		}
		$intervall = (string) ( $eingabe['intervall'] ?? 'aus' );

		$neu = array(
			// Mandant: GUID oder Domäne (contoso.onmicrosoft.com).
			'mandant_id'               => (string) preg_replace( '/[^A-Za-z0-9.\-]/', '', (string) ( $eingabe['mandant_id'] ?? '' ) ),
			'client_id'                => self::guid( $eingabe['client_id'] ?? '' ),
			'client_secret'            => '' !== $secret ? $secret : (string) $alt['client_secret'],
			'gruppe_id'                => self::guid( $eingabe['gruppe_id'] ?? '' ),
			'standardrolle'            => $rolle,
			'intervall'                => in_array( $intervall, self::INTERVALLE, true ) ? $intervall : 'aus',
			'fehlende_deaktivieren'    => ! empty( $eingabe['fehlende_deaktivieren'] ),
			'deaktivierte_loeschen'    => ! empty( $eingabe['deaktivierte_loeschen'] ),
			'bei_login_aktualisieren'  => ! empty( $eingabe['bei_login_aktualisieren'] ),
			'profilfoto_uebernehmen'   => ! empty( $eingabe['profilfoto_uebernehmen'] ),
			'gruppen_als_rollen'       => ! empty( $eingabe['gruppen_als_rollen'] ),
			'benutzer_whitelist'       => Muster::liste_bereinigen( $eingabe['benutzer_whitelist'] ?? '' ),
			'benutzer_blacklist'       => Muster::liste_bereinigen( $eingabe['benutzer_blacklist'] ?? '' ),
			'gruppen_whitelist'        => Muster::liste_bereinigen( $eingabe['gruppen_whitelist'] ?? '' ),
			'gruppen_blacklist'        => Muster::liste_bereinigen( $eingabe['gruppen_blacklist'] ?? '' ),
			'benutzer_anlegen'         => ! empty( $eingabe['benutzer_anlegen'] ),
			'login_zuordnen'           => ! empty( $eingabe['login_zuordnen'] ),
			'kontenzuordnung'          => self::zuordnung_bereinigen( $eingabe['kontenzuordnung'] ?? '' ),
			'sso_aktiv'                => ! empty( $eingabe['sso_aktiv'] ),
			'foto_intervall_stunden'   => isset( $eingabe['foto_intervall_stunden'] ) && '' !== $eingabe['foto_intervall_stunden']
				? min( self::FOTO_INTERVALL_MAX, absint( $eingabe['foto_intervall_stunden'] ) )
				: self::STANDARD['foto_intervall_stunden'],
			'mail_aktiv'               => ! empty( $eingabe['mail_aktiv'] ),
			'mail_absender'            => strtolower( (string) sanitize_email( (string) ( $eingabe['mail_absender'] ?? '' ) ) ),
			'mail_gesendete_speichern' => ! empty( $eingabe['mail_gesendete_speichern'] ),
		);

		// Nur die Felder des Tabs übernehmen, den Rest aus dem gespeicherten Stand.
		$ergebnis = array();
		foreach ( array_keys( self::STANDARD ) as $schluessel ) {
			$ergebnis[ $schluessel ] = in_array( $schluessel, $felder, true ) ? $neu[ $schluessel ] : $alt[ $schluessel ];
		}
		return $ergebnis;
	}

	/**
	 * Kontenzuordnung: Zeilen „wp-benutzername = upn, E-Mail oder Objekt-ID“. Ungültige Zeilen werden verworfen.
	 *
	 * @param mixed $eingabe Text oder Array von Zeilen.
	 * @return string[] Normalisierte Zeilen „login = ziel“ (Ziel klein geschrieben).
	 */
	private static function zuordnung_bereinigen( mixed $eingabe ): array {
		$zeilen = array();
		foreach ( Muster::liste_bereinigen( $eingabe ) as $zeile ) {
			$teile = array_map( 'trim', explode( '=', $zeile, 2 ) );
			if ( 2 === count( $teile ) && '' !== $teile[0] && '' !== $teile[1] ) {
				$zeilen[] = $teile[0] . ' = ' . strtolower( $teile[1] );
			}
		}
		return $zeilen;
	}

	/**
	 * Kontenzuordnung als Array: Ziel (UPN, E-Mail oder Objekt-ID, klein) => WordPress-Benutzername.
	 *
	 * @return array<string, string>
	 */
	public function kontenzuordnung(): array {
		$zuordnung = array();
		foreach ( (array) $this->wert( 'kontenzuordnung' ) as $zeile ) {
			$teile = array_map( 'trim', explode( '=', (string) $zeile, 2 ) );
			if ( 2 === count( $teile ) && '' !== $teile[0] && '' !== $teile[1] ) {
				$zuordnung[ strtolower( $teile[1] ) ] = $teile[0];
			}
		}
		return $zuordnung;
	}

	/**
	 * Lässt nur eine GUID durch, sonst ''.
	 *
	 * @param mixed $wert Eingabe.
	 * @return string
	 */
	private static function guid( mixed $wert ): string {
		$wert = strtolower( trim( (string) $wert ) );
		return preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $wert ) ? $wert : '';
	}
}
