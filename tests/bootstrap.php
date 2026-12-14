<?php
/**
 * Gemeinsamer Start aller Testskripte: Schutzabfrage, Graph-Mock, Sicherheitsnetz und Hilfsfunktionen.
 *
 * Ausführen nur über WP-CLI (`studio wp eval-file …` bzw. tests/alle-tests.ps1) und nur in einer lokalen oder
 * Entwicklungsumgebung. Es gibt keine echten Aufrufe an Entra ID: pre_http_request beantwortet Token- und
 * Graph-Anfragen aus $GLOBALS['az_entra'] (Rohdaten wie von Graph). Die Einstellungen kommen per
 * pre_option-Filter, die echte Option bleibt unangetastet.
 *
 * Sicherheitsnetz beim Skriptende (auch nach Abbruch): löscht Benutzer „aztest_…“, Protokolleinträge mit
 * Auslöser „test“ nach dem Start, das Test-Token und eine vom Test gesetzte Sperre. Nie mehr.
 *
 * @package HbaesAzureSync
 */

use Hbaes\AzureSync\Plugin;
use Hbaes\AzureSync\Synchronisierung;

// Nur im WordPress-Kontext über WP-CLI.
if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) {
	echo 'Abbruch: Die Tests laufen nur in einer lokalen oder Entwicklungsumgebung, nicht in „' . wp_get_environment_type() . '“.' . PHP_EOL;
	exit( 1 );
}

if ( ! class_exists( Plugin::class ) ) {
	echo 'Abbruch: Plugin hbaes-azuresync ist nicht aktiv.' . PHP_EOL;
	exit( 1 );
}

global $wpdb;
require_once ABSPATH . 'wp-admin/includes/user.php';

$GLOBALS['az_start_log'] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(MAX(id), 0) FROM %i', Plugin::instanz()->protokoll->tabelle() ) );
$GLOBALS['az_entra']     = array();  // Rohdaten wie von Graph (id, displayName, givenName, surname, mail, userPrincipalName, accountEnabled).
$GLOBALS['az_http_code'] = 200;      // Für Fehlertests auf z. B. 500 setzen.
$GLOBALS['az_anfragen']  = array();  // Protokoll der gemockten URLs.

// Testeinstellungen statt der echten Option.
$GLOBALS['az_einstellungen'] = array(
	'mandant_id'              => 'aztest-mandant',
	'client_id'               => 'aztest-client',
	'client_secret'           => 'aztest-secret',
	'gruppe_id'               => '',
	'standardrolle'           => 'subscriber',
	'intervall'               => 'aus',
	'fehlende_deaktivieren'   => true,
	'bei_login_aktualisieren' => true,
);
add_filter( 'pre_option_hbaes_azuresync_einstellungen', static fn() => $GLOBALS['az_einstellungen'] );

// „Fehlende deaktivieren“ nur auf Testbenutzer anwenden, nie auf echte verknüpfte Benutzer.
add_filter(
	'hbaes_azuresync_verknuepfte_benutzer',
	static function ( array $zuordnung ): array {
		return array_filter( $zuordnung, static fn( $objekt_id ) => str_starts_with( (string) $objekt_id, 'aztest-' ) );
	}
);

// Keine E-Mails.
add_filter( 'pre_wp_mail', '__return_true', 5 );

// Graph-Mock.
add_filter(
	'pre_http_request',
	static function ( $vorher, array $argumente, string $url ) {
		$antwort = static fn( int $code, array $daten ) => array(
			'headers'  => array(),
			'body'     => wp_json_encode( $daten ),
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);

		if ( str_starts_with( $url, 'https://login.microsoftonline.com/' ) ) {
			$GLOBALS['az_anfragen'][] = 'token';
			return $antwort(
				200,
				array(
					'access_token' => 'AZTEST-TOKEN',
					'expires_in'   => 3600,
				)
			);
		}
		if ( ! str_starts_with( $url, 'https://graph.microsoft.com/' ) ) {
			return $vorher;
		}

		$GLOBALS['az_anfragen'][] = $url;
		if ( 200 !== $GLOBALS['az_http_code'] ) {
			return $antwort( $GLOBALS['az_http_code'], array( 'error' => array( 'message' => 'AZTEST-Fehler' ) ) );
		}
		if ( preg_match( '#/v1\.0/users/([^?/]+)#', $url, $treffer ) ) {
			foreach ( $GLOBALS['az_entra'] as $eintrag ) {
				if ( rawurlencode( $eintrag['id'] ) === $treffer[1] ) {
					return $antwort( 200, $eintrag );
				}
			}
			return $antwort( 404, array( 'error' => array( 'message' => 'Not found' ) ) );
		}
		return $antwort( 200, array( 'value' => array_values( $GLOBALS['az_entra'] ) ) );
	},
	10,
	3
);

register_shutdown_function(
	static function (): void {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->users} WHERE user_login LIKE %s", $wpdb->esc_like( 'aztest_' ) . '%' ) );
		foreach ( $ids as $id ) {
			wp_delete_user( (int) $id );
		}
		$wpdb->query(
			$wpdb->prepare( 'DELETE FROM %i WHERE id > %d AND ausloeser = %s', Plugin::instanz()->protokoll->tabelle(), $GLOBALS['az_start_log'], 'test' )
		);
		delete_transient( Plugin::instanz()->graph->token_schluessel() );
		if ( ! empty( $GLOBALS['az_sperre_gesetzt'] ) ) {
			delete_option( Synchronisierung::SPERRE );
		}
	}
);

/**
 * Gibt eine Prüfzeile aus.
 *
 * @param bool   $bedingung Ergebnis.
 * @param string $text      Beschreibung.
 * @return void
 */
function az_pruefen( bool $bedingung, string $text ): void {
	echo ( $bedingung ? 'OK ' : 'FEHLER ' ) . $text . PHP_EOL;
}

/**
 * Rohdaten eines Entra-Testbenutzers.
 *
 * @param string $kurz  Kurzname (anna → aztest_anna@example.test).
 * @param array  $extra Abweichende Felder.
 * @return array
 */
function az_entra_benutzer( string $kurz, array $extra = array() ): array {
	return array_merge(
		array(
			'id'                => 'aztest-' . $kurz,
			'displayName'       => ucfirst( $kurz ) . ' Test',
			'givenName'         => ucfirst( $kurz ),
			'surname'           => 'Test',
			'mail'              => 'aztest_' . $kurz . '@example.test',
			'userPrincipalName' => 'aztest_' . $kurz . '@example.test',
			'accountEnabled'    => true,
		),
		$extra
	);
}

/**
 * WordPress-Benutzer zu einem Testbenutzer (frisch aus der Datenbank).
 *
 * @param string $kurz Kurzname.
 * @return WP_User|false
 */
function az_wp_benutzer( string $kurz ) {
	clean_user_cache( (int) email_exists( 'aztest_' . $kurz . '@example.test' ) );
	return get_user_by( 'email', 'aztest_' . $kurz . '@example.test' );
}

/**
 * Führt einen Abgleich mit Auslöser „test“ aus.
 *
 * @param bool $probelauf Probelauf.
 * @return array
 */
function az_sync( bool $probelauf = false ): array {
	return Plugin::instanz()->synchronisierung->ausfuehren( 'test', $probelauf );
}
