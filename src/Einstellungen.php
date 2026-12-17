<?php
/**
 * Zugriff auf die Plugin-Einstellungen (eine Option als Array).
 *
 * @package HbaesEntraSync
 */

namespace Hbaes\EntraSync;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Liest, prüft und bereinigt die Einstellungen.
 */
final class Einstellungen {

	/** Name der Option (Autoload aus, enthält ggf. das Client-Secret). */
	public const OPTION = 'hbaes_entrasync_einstellungen';

	/** Erlaubte Cron-Intervalle ('aus' = kein zeitgesteuerter Abgleich). */
	public const INTERVALLE = array( 'aus', 'hourly', 'twicedaily', 'daily' );

	/** Standardwerte. */
	private const STANDARD = array(
		'mandant_id'               => '',
		'client_id'                => '',
		'client_secret'            => '',
		'secret_ablauf'            => '',
		'secret_erinnerung'        => true,
		'secret_erinnerung_an'     => array(),
		'gruppe_id'                => '',
		'standardrolle'            => 'subscriber',
		'intervall'                => 'aus',
		'fehlende_deaktivieren'    => false,
		'deaktivierte_loeschen'    => false,
		'loeschfrist_tage'         => 30,
		'rollenzuordnung'          => array(),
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
		'sso_abmelden'             => true,
		'login_logo'               => true,
		'login_hintergrund'        => '',
		'login_hintergrundbild'    => 0,
		'login_akzent'             => '',
		'foto_intervall_stunden'   => 6,
		'mail_aktiv'               => false,
		'mail_absender'            => '',
		'mail_gesendete_speichern' => true,
		'mail_immer_cc'            => array(),
		'mail_immer_bcc'           => array(),
		'bericht_intervall'        => 'aus',
		'bericht_stunde'           => 7,
		'bericht_an'               => array(),
		'bericht_nur_fehler'       => false,
		'mail_wiederholen'         => true,
		'mail_wiederholungen'      => 3,
		'mail_wiederholen_minuten' => 5,
		'smtp_aktiv'               => false,
		'smtp_host'                => '',
		'smtp_port'                => 587,
		'smtp_verschluesselung'    => 'tls',
		'smtp_benutzer'            => '',
		'smtp_passwort'            => '',
		'smtp_absender'            => '',
		'smtp_alle_zertifikate'    => false,
		'smtp_sofort'              => false,
	);

	/** Höchstzahl automatischer Wiederholungen einer nicht zugestellten Mail. */
	public const MAX_WIEDERHOLUNGEN = 5;

	/** Gültige Werte für bericht_intervall. */
	public const BERICHT_INTERVALLE = array( 'aus', 'taeglich', 'woechentlich' );

	/** Höchstwert für foto_intervall_stunden (eine Woche). */
	public const FOTO_INTERVALL_MAX = 168;

	/** Grenzen für loeschfrist_tage. */
	public const LOESCHFRIST_MIN = 1;
	public const LOESCHFRIST_MAX = 365;

	/** Höchstzahl der Zeilen in der Rollenzuordnung. */
	public const ROLLENZUORDNUNG_MAX = 200;

	/** Höchstzahl Adressen je Liste „Immer CC“ bzw. „Immer BCC“. */
	public const MAX_IMMER_ADRESSEN = 20;

	/** Felder je Tab der Einstellungsseite (bereinigen() übernimmt nur die Felder des abgeschickten Tabs). */
	public const TABS = array(
		'konfiguration'    => array( 'mandant_id', 'client_id', 'client_secret', 'secret_ablauf', 'secret_erinnerung', 'secret_erinnerung_an' ),
		'sso'              => array( 'sso_aktiv', 'sso_abmelden', 'login_logo', 'login_hintergrund', 'login_hintergrundbild', 'login_akzent' ),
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
			'loeschfrist_tage',
			'rollenzuordnung',
			'bei_login_aktualisieren',
			'profilfoto_uebernehmen',
			'foto_intervall_stunden',
			'gruppen_als_rollen',
			'gruppen_whitelist',
			'gruppen_blacklist',
		),
		'mail'             => array( 'mail_aktiv', 'mail_absender', 'mail_gesendete_speichern', 'mail_immer_cc', 'mail_immer_bcc', 'bericht_intervall', 'bericht_stunde', 'bericht_an', 'bericht_nur_fehler', 'mail_wiederholen', 'mail_wiederholungen', 'mail_wiederholen_minuten', 'smtp_aktiv', 'smtp_host', 'smtp_port', 'smtp_verschluesselung', 'smtp_benutzer', 'smtp_passwort', 'smtp_absender', 'smtp_alle_zertifikate', 'smtp_sofort' ),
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
	 * Client-Secret: die Konstante HBAES_ENTRASYNC_CLIENT_SECRET (wp-config.php) hat Vorrang vor der Option.
	 *
	 * @return string
	 */
	public function client_secret(): string {
		if ( $this->secret_aus_konstante() ) {
			return (string) constant( 'HBAES_ENTRASYNC_CLIENT_SECRET' );
		}
		return (string) $this->wert( 'client_secret' );
	}

	/**
	 * Ob das Secret aus wp-config.php kommt.
	 *
	 * @return bool
	 */
	public function secret_aus_konstante(): bool {
		return defined( 'HBAES_ENTRASYNC_CLIENT_SECRET' ) && '' !== (string) constant( 'HBAES_ENTRASYNC_CLIENT_SECRET' );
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

		// SMTP-Passwort: leeres Feld behält das gespeicherte, gespeichert wird es nur verschlüsselt.
		$smtp_passwort = (string) $alt['smtp_passwort'];
		if ( ! empty( $eingabe['smtp_passwort_loeschen'] ) ) {
			$smtp_passwort = '';
		} elseif ( isset( $eingabe['smtp_passwort'] ) && '' !== (string) $eingabe['smtp_passwort'] ) {
			// Schon verschlüsselt (WordPress ruft den Callback beim ersten Speichern zweimal auf): unverändert lassen.
			$smtp_passwort = null !== Tresor::entschluesseln( (string) $eingabe['smtp_passwort'] )
				? (string) $eingabe['smtp_passwort']
				: Tresor::verschluesseln( (string) $eingabe['smtp_passwort'] );
			if ( '' === $smtp_passwort ) {
				add_settings_error( self::OPTION, 'hbaes_entrasync_smtp_passwort', __( 'Das SMTP-Passwort konnte nicht verschlüsselt werden (OpenSSL fehlt) und wurde nicht gespeichert.', 'hbaes-entrasync' ) );
			}
		}
		$rolle = sanitize_key( (string) ( $eingabe['standardrolle'] ?? '' ) );
		if ( 'administrator' === $rolle || null === get_role( $rolle ) ) {
			$rolle = self::STANDARD['standardrolle'];
		}
		$intervall = (string) ( $eingabe['intervall'] ?? 'aus' );

		$neu = array(
			// Mandant: GUID oder Domäne (contoso.onmicrosoft.com).
			'mandant_id'               => (string) preg_replace( '/[^A-Za-z0-9.\-]/', '', (string) ( $eingabe['mandant_id'] ?? '' ) ),
			'client_id'                => self::guid( $eingabe['client_id'] ?? '' ),
			'client_secret'            => '' !== $secret ? $secret : (string) $alt['client_secret'],
			// Ablauf von Hand (JJJJ-MM-TT), nur wenn Entra ID ihn nicht liefert.
			'secret_ablauf'            => null !== SecretAblauf::datum( trim( (string) ( $eingabe['secret_ablauf'] ?? '' ) ) ) ? trim( (string) $eingabe['secret_ablauf'] ) : '',
			'gruppe_id'                => self::guid( $eingabe['gruppe_id'] ?? '' ),
			'standardrolle'            => $rolle,
			'intervall'                => in_array( $intervall, self::INTERVALLE, true ) ? $intervall : 'aus',
			'fehlende_deaktivieren'    => ! empty( $eingabe['fehlende_deaktivieren'] ),
			'deaktivierte_loeschen'    => ! empty( $eingabe['deaktivierte_loeschen'] ),
			'loeschfrist_tage'         => isset( $eingabe['loeschfrist_tage'] ) && '' !== $eingabe['loeschfrist_tage']
				? min( self::LOESCHFRIST_MAX, max( self::LOESCHFRIST_MIN, absint( $eingabe['loeschfrist_tage'] ) ) )
				: self::STANDARD['loeschfrist_tage'],
			'rollenzuordnung'          => in_array( 'rollenzuordnung', $felder, true ) ? self::rollenzuordnung_bereinigen( $eingabe['rollenzuordnung'] ?? array() ) : array(),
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
			'secret_erinnerung'        => ! empty( $eingabe['secret_erinnerung'] ),
			'secret_erinnerung_an'     => in_array( 'secret_erinnerung_an', $felder, true ) ? self::adressen_bereinigen( $eingabe['secret_erinnerung_an'] ?? '', __( 'Erinnerung an', 'hbaes-entrasync' ) ) : array(),
			'sso_aktiv'                => ! empty( $eingabe['sso_aktiv'] ),
			'sso_abmelden'             => ! empty( $eingabe['sso_abmelden'] ),
			'login_logo'               => ! empty( $eingabe['login_logo'] ),
			'login_hintergrund'        => strtolower( (string) sanitize_hex_color( trim( (string) ( $eingabe['login_hintergrund'] ?? '' ) ) ) ),
			'login_hintergrundbild'    => wp_attachment_is_image( absint( $eingabe['login_hintergrundbild'] ?? 0 ) ) ? absint( $eingabe['login_hintergrundbild'] ) : 0,
			'login_akzent'             => strtolower( (string) sanitize_hex_color( trim( (string) ( $eingabe['login_akzent'] ?? '' ) ) ) ),
			'foto_intervall_stunden'   => isset( $eingabe['foto_intervall_stunden'] ) && '' !== $eingabe['foto_intervall_stunden']
				? min( self::FOTO_INTERVALL_MAX, absint( $eingabe['foto_intervall_stunden'] ) )
				: self::STANDARD['foto_intervall_stunden'],
			'mail_aktiv'               => ! empty( $eingabe['mail_aktiv'] ),
			'mail_absender'            => strtolower( (string) sanitize_email( (string) ( $eingabe['mail_absender'] ?? '' ) ) ),
			'mail_gesendete_speichern' => ! empty( $eingabe['mail_gesendete_speichern'] ),
			'mail_immer_cc'            => in_array( 'mail_immer_cc', $felder, true ) ? self::adressen_bereinigen( $eingabe['mail_immer_cc'] ?? '', __( 'Immer CC', 'hbaes-entrasync' ) ) : array(),
			'mail_immer_bcc'           => in_array( 'mail_immer_bcc', $felder, true ) ? self::adressen_bereinigen( $eingabe['mail_immer_bcc'] ?? '', __( 'Immer BCC', 'hbaes-entrasync' ) ) : array(),
			'bericht_intervall'        => in_array( (string) ( $eingabe['bericht_intervall'] ?? '' ), self::BERICHT_INTERVALLE, true ) ? (string) $eingabe['bericht_intervall'] : 'aus',
			'bericht_stunde'           => min( 23, absint( $eingabe['bericht_stunde'] ?? self::STANDARD['bericht_stunde'] ) ),
			'bericht_an'               => in_array( 'bericht_an', $felder, true ) ? self::adressen_bereinigen( $eingabe['bericht_an'] ?? '', __( 'Zusammenfassung an', 'hbaes-entrasync' ) ) : array(),
			'bericht_nur_fehler'       => ! empty( $eingabe['bericht_nur_fehler'] ),
			'mail_wiederholen'         => ! empty( $eingabe['mail_wiederholen'] ),
			'mail_wiederholungen'      => max( 1, min( self::MAX_WIEDERHOLUNGEN, absint( $eingabe['mail_wiederholungen'] ?? self::STANDARD['mail_wiederholungen'] ) ) ),
			'mail_wiederholen_minuten' => max( 1, min( 60, absint( $eingabe['mail_wiederholen_minuten'] ?? self::STANDARD['mail_wiederholen_minuten'] ) ) ),
			'smtp_aktiv'               => ! empty( $eingabe['smtp_aktiv'] ),
			'smtp_host'                => strtolower( (string) preg_replace( '/[^A-Za-z0-9.\-]/', '', (string) ( $eingabe['smtp_host'] ?? '' ) ) ),
			'smtp_port'                => max( 1, min( 65535, absint( $eingabe['smtp_port'] ?? self::STANDARD['smtp_port'] ) ) ),
			'smtp_verschluesselung'    => in_array( (string) ( $eingabe['smtp_verschluesselung'] ?? '' ), SmtpVersand::VERSCHLUESSELUNGEN, true ) ? (string) $eingabe['smtp_verschluesselung'] : 'tls',
			'smtp_benutzer'            => sanitize_text_field( (string) ( $eingabe['smtp_benutzer'] ?? '' ) ),
			'smtp_passwort'            => $smtp_passwort,
			'smtp_absender'            => strtolower( (string) sanitize_email( (string) ( $eingabe['smtp_absender'] ?? '' ) ) ),
			'smtp_alle_zertifikate'    => ! empty( $eingabe['smtp_alle_zertifikate'] ),
			'smtp_sofort'              => ! empty( $eingabe['smtp_sofort'] ),
		);

		// Nur die Felder des Tabs übernehmen, den Rest aus dem gespeicherten Stand.
		$ergebnis = array();
		foreach ( array_keys( self::STANDARD ) as $schluessel ) {
			$ergebnis[ $schluessel ] = in_array( $schluessel, $felder, true ) ? $neu[ $schluessel ] : $alt[ $schluessel ];
		}
		return $ergebnis;
	}

	/**
	 * Adressliste (Immer CC/BCC): getrennt durch Komma, Semikolon, Leerzeichen oder Zeilenumbruch. Gültige Adressen klein
	 * und ohne Duplikate, höchstens MAX_IMMER_ADRESSEN. Ungültige werden verworfen und gemeldet.
	 *
	 * @param mixed  $eingabe Text oder Array.
	 * @param string $feld    Bezeichnung für die Meldung.
	 * @return string[]
	 */
	public static function adressen_bereinigen( mixed $eingabe, string $feld = '' ): array {
		$text      = is_array( $eingabe ) ? implode( ',', array_map( 'strval', $eingabe ) ) : (string) $eingabe;
		$teile     = preg_split( '/[\s,;]+/', $text, -1, PREG_SPLIT_NO_EMPTY );
		$liste     = array();
		$verworfen = array();
		foreach ( (array) $teile as $teil ) {
			$adresse = strtolower( (string) sanitize_email( (string) $teil ) );
			if ( '' === $adresse || ! is_email( $adresse ) ) {
				$verworfen[] = sanitize_text_field( (string) $teil );
				continue;
			}
			$liste[ $adresse ] = $adresse;
		}
		$liste = array_slice( array_values( $liste ), 0, self::MAX_IMMER_ADRESSEN );
		if ( $verworfen && '' !== $feld && function_exists( 'add_settings_error' ) ) {
			add_settings_error(
				self::OPTION,
				'hbaes_entrasync_' . sanitize_key( $feld ),
				sprintf(
					/* translators: 1: Feld (Immer CC/BCC), 2: verworfene Einträge */
					__( '%1$s: ungültige Adressen verworfen: %2$s', 'hbaes-entrasync' ),
					$feld,
					implode( ', ', $verworfen )
				)
			);
		}
		return $liste;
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
	 * Rollenzuordnung aus dem Formular: Zeilen mit Gruppe (Objekt-ID) und Rolle. Leere Zeilen werden still verworfen,
	 * ungültige (keine GUID, unbekannte Rolle, Administrator, Entra-Rolle) mit einem Hinweis auf der Einstellungsseite.
	 *
	 * @param mixed $eingabe Array von Zeilen array( 'gruppe' => …, 'rolle' => … ).
	 * @return array<int, array{gruppe: string, rolle: string}>
	 */
	public static function rollenzuordnung_bereinigen( mixed $eingabe ): array {
		$zeilen    = array();
		$ungueltig = 0;
		$gesehen   = array();
		$eingabe   = is_array( $eingabe ) ? $eingabe : array();
		foreach ( $eingabe as $zeile ) {
			$gruppe_roh = trim( (string) ( is_array( $zeile ) ? ( $zeile['gruppe'] ?? '' ) : '' ) );
			$rolle      = sanitize_key( (string) ( is_array( $zeile ) ? ( $zeile['rolle'] ?? '' ) : '' ) );
			if ( '' === $gruppe_roh && '' === $rolle ) {
				continue;
			}
			$gruppe = self::guid( $gruppe_roh );
			if ( '' === $gruppe || ! self::zuordenbare_rolle( $rolle ) ) {
				++$ungueltig;
				continue;
			}
			if ( isset( $gesehen[ $gruppe . '|' . $rolle ] ) || count( $zeilen ) >= self::ROLLENZUORDNUNG_MAX ) {
				continue;
			}
			$gesehen[ $gruppe . '|' . $rolle ] = true;
			$zeilen[]                          = array(
				'gruppe' => $gruppe,
				'rolle'  => $rolle,
			);
		}
		if ( $ungueltig > 0 && function_exists( 'add_settings_error' ) ) {
			add_settings_error(
				self::OPTION,
				'hbaes_entrasync_rollenzuordnung',
				sprintf(
					/* translators: %d: Anzahl Zeilen */
					_n(
						'Rollenzuordnung: %d ungültige Zeile verworfen (die Gruppe muss eine Objekt-ID sein, die Rolle muss existieren, Administrator ist nicht erlaubt).',
						'Rollenzuordnung: %d ungültige Zeilen verworfen (die Gruppe muss eine Objekt-ID sein, die Rolle muss existieren, Administrator ist nicht erlaubt).',
						$ungueltig,
						'hbaes-entrasync'
					),
					$ungueltig
				),
				'warning'
			);
		}
		return $zeilen;
	}

	/**
	 * Ob eine Rolle in der Rollenzuordnung erlaubt ist: vorhanden, nicht Administrator, keine Entra-Rolle.
	 *
	 * @param string $rolle Rollen-Slug.
	 * @return bool
	 */
	public static function zuordenbare_rolle( string $rolle ): bool {
		return '' !== $rolle && 'administrator' !== $rolle && ! str_starts_with( $rolle, Gruppen::ROLLEN_PRAEFIX ) && null !== get_role( $rolle );
	}

	/**
	 * Rollenzuordnung für den Abgleich: Gruppen-Objekt-ID (klein) => Rollen. Rollen, die es nicht (mehr) gibt, fehlen.
	 *
	 * @return array<string, string[]>
	 */
	public function rollenzuordnung(): array {
		$zuordnung = array();
		foreach ( (array) $this->wert( 'rollenzuordnung' ) as $zeile ) {
			$gruppe = strtolower( trim( (string) ( $zeile['gruppe'] ?? '' ) ) );
			$rolle  = (string) ( $zeile['rolle'] ?? '' );
			if ( '' !== $gruppe && self::zuordenbare_rolle( $rolle ) && ! in_array( $rolle, $zuordnung[ $gruppe ] ?? array(), true ) ) {
				$zuordnung[ $gruppe ][] = $rolle;
			}
		}
		return $zuordnung;
	}

	/**
	 * Rollen, die die Rollenzuordnung verwaltet (vergibt und entzieht): alle zugeordneten Rollen und die Standardrolle.
	 * Leer, solange die Rollenzuordnung leer ist.
	 *
	 * @return string[]
	 */
	public function verwaltete_rollen(): array {
		$zuordnung = $this->rollenzuordnung();
		if ( ! $zuordnung ) {
			return array();
		}
		$rollen   = array_merge( ...array_values( $zuordnung ) );
		$rollen[] = (string) $this->wert( 'standardrolle' );
		return array_values( array_unique( array_filter( $rollen, static fn( string $r ): bool => wp_roles()->is_role( $r ) ) ) );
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
