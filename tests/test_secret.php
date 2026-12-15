<?php
/**
 * Ablauf des Client-Secrets: Abfrage über Graph (gemockt), Zuordnung über hint, Cache, Datum von Hand, Warnung.
 *
 * @package HbaesAzureSync
 */

use Hbaes\AzureSync\Plugin;
use Hbaes\AzureSync\SecretAblauf;

require __DIR__ . '/bootstrap.php';

$ablauf = Plugin::instanz()->secretablauf;
$ablauf->zuruecksetzen();

/**
 * Secret wie von Graph (passwordCredentials).
 *
 * @param string $name    Beschreibung.
 * @param string $hinweis Erste drei Zeichen.
 * @param int    $ende    Ablauf (Unix-Zeit).
 * @return array<string, string>
 */
function az_secret( string $name, string $hinweis, int $ende ): array {
	return array(
		'displayName'   => $name,
		'hint'          => $hinweis,
		'keyId'         => wp_generate_uuid4(),
		'startDateTime' => gmdate( 'Y-m-d\TH:i:s.v\Z', time() - 30 * DAY_IN_SECONDS ),
		'endDateTime'   => gmdate( 'Y-m-d\TH:i:s.v\Z', $ende ),
	);
}

/**
 * Gibt die Warnung im Backend als Text zurück.
 *
 * @return string
 */
function az_warnung(): string {
	ob_start();
	Plugin::instanz()->secretablauf->warnung();
	return (string) ob_get_clean();
}

// Hinweis des verwendeten Secrets (aus der Option oder aus HBAES_AZURESYNC_CLIENT_SECRET), wird nie ausgegeben.
$h                      = substr( Plugin::instanz()->einstellungen->client_secret(), 0, 3 );
$GLOBALS['az_secrets']  = array(
	az_secret( 'neu', $h, time() + 400 * DAY_IN_SECONDS + HOUR_IN_SECONDS ),
	az_secret( 'fremd', '§§§', time() + 5 * DAY_IN_SECONDS ),
	az_secret( 'alt', $h, time() + 10 * DAY_IN_SECONDS + HOUR_IN_SECONDS ),
);
$GLOBALS['az_anfragen'] = array();
$a                      = $ablauf->ablauf();
$url                    = (string) end( $GLOBALS['az_anfragen'] );
az_pruefen( str_contains( rawurldecode( $url ), "/applications(appId='aztest-client')" ) && str_contains( rawurldecode( $url ), '$select=passwordCredentials' ), 'Abfrage der eigenen App-Registrierung' );
az_pruefen( null !== $a && 'graph' === $a['quelle'] && 'alt' === $a['name'] && 10 === $a['tage'], 'Verwendetes Secret über hint, bei mehreren das zuerst ablaufende' );
az_pruefen( array( 'fremd', 'alt', 'neu' ) === array_column( $ablauf->stand( false )['secrets'], 'name' ), 'Secrets nach Ablauf sortiert' );
$anzahl = count( $GLOBALS['az_anfragen'] );
$ablauf->ablauf();
az_pruefen( count( $GLOBALS['az_anfragen'] ) === $anzahl, 'Zweiter Aufruf aus dem Cache (keine Abfrage)' );

// Warnung.
$admin = wp_insert_user(
	array(
		'user_login' => 'aztest_secretadmin',
		'user_pass'  => wp_generate_password(),
		'user_email' => 'aztest_secretadmin@example.test',
		'role'       => 'administrator',
	)
);
wp_set_current_user( $admin );
$text = az_warnung();
az_pruefen( str_contains( $text, 'notice-warning' ) && str_contains( $text, 'in 10 Tagen' ), 'Warnung 10 Tage vor Ablauf' );
add_filter( 'hbaes_azuresync_secret_warntage', static fn(): int => 5 );
az_pruefen( '' === az_warnung(), 'Warnschwelle per Filter' );
remove_all_filters( 'hbaes_azuresync_secret_warntage' );
wp_set_current_user( 0 );
az_pruefen( '' === az_warnung(), 'Keine Warnung ohne manage_options' );
wp_set_current_user( $admin );

$GLOBALS['az_secrets'] = array( az_secret( 'neu', $h, time() + 400 * DAY_IN_SECONDS ) );
$ablauf->aktualisieren();
az_pruefen( '' === az_warnung(), 'Keine Warnung bei 400 Tagen' );
$GLOBALS['az_secrets'] = array( az_secret( 'alt', $h, time() - DAY_IN_SECONDS ) );
$ablauf->aktualisieren();
$text = az_warnung();
az_pruefen( str_contains( $text, 'notice-error' ) && str_contains( $text, 'abgelaufen' ) && $ablauf->ablauf( false )['tage'] < 0, 'Abgelaufenes Secret als Fehler' );

// Verwendetes Secret fehlt in Entra ID: Datum von Hand.
$GLOBALS['az_secrets'] = array( az_secret( 'fremd', '§§§', time() + 5 * DAY_IN_SECONDS ) );
$ablauf->aktualisieren();
az_pruefen( null === $ablauf->ablauf( false ) && '' === az_warnung(), 'Fremdes Secret zählt nicht, ohne Datum keine Warnung' );
$GLOBALS['az_einstellungen']['secret_ablauf'] = wp_date( 'Y-m-d', time() + 20 * DAY_IN_SECONDS );
$a = $ablauf->ablauf( false );
az_pruefen( null !== $a && 'manuell' === $a['quelle'] && in_array( $a['tage'], array( 19, 20 ), true ) && str_contains( az_warnung(), 'notice-warning' ), 'Datum von Hand als Ersatz, mit Warnung' );

// Ohne Application.Read.All: Fehler mit Hinweis, Datum von Hand gilt.
$GLOBALS['az_fehler'] = array( '#/applications\(#' => 403 );
$stand                = $ablauf->aktualisieren();
az_pruefen( str_contains( $stand['fehler'], '403' ) && str_contains( $stand['fehler'], 'Application.Read.All' ), '403: Fehler nennt Application.Read.All' );
az_pruefen( 'manuell' === $ablauf->ablauf( false )['quelle'], '403: Datum von Hand gilt' );
$GLOBALS['az_fehler']                         = array();
$GLOBALS['az_einstellungen']['secret_ablauf'] = '';

// Veralteter Stand wird beim nächsten Aufruf mit Abruf neu geholt, ohne Abruf nicht.
$GLOBALS['az_secrets'] = array( az_secret( 'neu', $h, time() + 400 * DAY_IN_SECONDS ) );
$alt                   = $ablauf->aktualisieren();
$alt['zeit']          -= 2 * DAY_IN_SECONDS;
set_transient( $ablauf->transient(), $alt, DAY_IN_SECONDS );
$anzahl = count( $GLOBALS['az_anfragen'] );
$ablauf->stand( false );
az_pruefen( count( $GLOBALS['az_anfragen'] ) === $anzahl, 'Ohne Abruf keine Abfrage (Warnung beim Seitenaufruf)' );
$ablauf->stand();
az_pruefen( count( $GLOBALS['az_anfragen'] ) > $anzahl, 'Veralteter Stand wird neu abgefragt' );

// Zurücksetzen beim Speichern der Einstellungen und täglicher Abruf.
az_pruefen( false !== has_action( 'update_option_' . \Hbaes\AzureSync\Einstellungen::OPTION, array( $ablauf, 'zuruecksetzen' ) ), 'Neues Secret verwirft den Stand (update_option)' );
$ablauf->zuruecksetzen();
az_pruefen( null === $ablauf->stand( false ), 'zuruecksetzen() löscht den Stand' );
// Nur den Abruf auslösen, nicht das Aufräumen der echten Protokolle.
remove_action( Plugin::AUFRAEUMEN_HOOK, array( Plugin::instanz()->protokoll, 'aufraeumen' ) );
remove_action( Plugin::AUFRAEUMEN_HOOK, array( Plugin::instanz()->mailprotokoll, 'aufraeumen' ) );
do_action( Plugin::AUFRAEUMEN_HOOK );
az_pruefen( null !== $ablauf->stand( false ), 'Täglicher Cron fragt den Ablauf ab' );

// Datum von Hand: Bereinigung.
$einstellungen = Plugin::instanz()->einstellungen;
$w             = $einstellungen->bereinigen(
	array(
		'_tab'          => 'konfiguration',
		'secret_ablauf' => '2027-05-01',
	)
);
az_pruefen( '2027-05-01' === $w['secret_ablauf'], 'Gültiges Datum übernommen' );
az_pruefen(
	'' === $einstellungen->bereinigen(
		array(
			'_tab'          => 'konfiguration',
			'secret_ablauf' => '2027-02-30',
		)
	)['secret_ablauf'] && '' === $einstellungen->bereinigen(
		array(
			'_tab'          => 'konfiguration',
			'secret_ablauf' => 'morgen',
		)
	)['secret_ablauf'],
	'Ungültiges Datum verworfen'
);
az_pruefen( null === SecretAblauf::datum( '' ) && null !== SecretAblauf::datum( '2027-05-01' ), 'datum()' );
wp_set_current_user( 0 );
