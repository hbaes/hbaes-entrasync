<?php
/**
 * Ablauf des Client-Secrets: Abfrage über Graph (gemockt), Zuordnung über hint, Cache, Datum von Hand, Warnung.
 *
 * @package HbaesEntraSync
 */

use Hbaes\EntraSync\Plugin;
use Hbaes\EntraSync\SecretAblauf;

require __DIR__ . '/bootstrap.php';

$ablauf = Plugin::instanz()->secretablauf;
$ablauf->zuruecksetzen();

// Datum der letzten echten Erinnerung sichern: Der Test (auch der Cron-Aufruf) darf sie nicht verändern.
$GLOBALS['az_erinnert_vorher'] = get_option( SecretAblauf::OPTION_ERINNERT, null );
register_shutdown_function(
	static function (): void {
		if ( null === $GLOBALS['az_erinnert_vorher'] ) {
			delete_option( SecretAblauf::OPTION_ERINNERT );
		} else {
			update_option( SecretAblauf::OPTION_ERINNERT, $GLOBALS['az_erinnert_vorher'], false );
		}
	}
);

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

// Hinweis des verwendeten Secrets (aus der Option oder aus HBAES_ENTRASYNC_CLIENT_SECRET), wird nie ausgegeben.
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
add_filter( 'hbaes_entrasync_secret_warntage', static fn(): int => 5 );
az_pruefen( '' === az_warnung(), 'Warnschwelle per Filter' );
remove_all_filters( 'hbaes_entrasync_secret_warntage' );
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
az_pruefen( false !== has_action( 'update_option_' . \Hbaes\EntraSync\Einstellungen::OPTION, array( $ablauf, 'bei_aenderung' ) ), 'Speichern der Einstellungen prüft den Stand (update_option)' );
// Die echte Option wird nicht gespeichert: bei_aenderung() direkt mit altem und neuem Wert aufrufen.
$basis = array(
	'mandant_id'    => (string) $GLOBALS['az_einstellungen']['mandant_id'],
	'client_id'     => (string) $GLOBALS['az_einstellungen']['client_id'],
	'client_secret' => '',
	'intervall'     => 'aus',
);
$ablauf->aktualisieren();
$ablauf->bei_aenderung( $basis, array_merge( $basis, array( 'intervall' => 'daily' ) ) );
az_pruefen( null !== $ablauf->stand( false ), 'Speichern eines anderen Felds behält den Stand (Statusübersicht)' );
$ablauf->bei_aenderung( $basis, array_merge( $basis, array( 'client_secret' => 'neues-secret' ) ) );
az_pruefen( null === $ablauf->stand( false ), 'Neues Secret verwirft den Stand' );
$ablauf->aktualisieren();
$ablauf->bei_aenderung( array_merge( $basis, array( 'client_id' => '00000000-0000-0000-0000-000000000000' ) ), $basis );
az_pruefen( null === $ablauf->stand( false ), 'Geänderte Client-ID verwirft den Stand' );
$ablauf->aktualisieren();
$ablauf->zuruecksetzen();
az_pruefen( null === $ablauf->stand( false ), 'zuruecksetzen() löscht den Stand' );
// Nur den Abruf auslösen, nicht das Aufräumen der echten Protokolle.
remove_action( Plugin::AUFRAEUMEN_HOOK, array( Plugin::instanz()->protokoll, 'aufraeumen' ) );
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
// Erinnerungsmail: Mails mitschneiden (der Bootstrap unterdrückt danach jeden Versand).
$GLOBALS['az_erinnerungen'] = array();
add_filter(
	'pre_wp_mail',
	static function ( $vorher, array $atts ) {
		$GLOBALS['az_erinnerungen'][] = $atts;
		return $vorher;
	},
	4,
	2
);

/**
 * Setzt das verwendete Secret auf einen Ablauf in $tage Tagen und ruft erinnern() auf.
 *
 * @param float $tage         Tage bis zum Ablauf (negativ = abgelaufen).
 * @param bool  $neuer_tag    Merker der letzten Erinnerung löschen.
 * @return string[]
 */
function az_erinnern( float $tage, bool $neuer_tag = true ): array {
	$h                          = substr( Plugin::instanz()->einstellungen->client_secret(), 0, 3 );
	$GLOBALS['az_secrets']      = array( az_secret( 'aztest-erinnerung', $h, (int) ( time() + $tage * DAY_IN_SECONDS + HOUR_IN_SECONDS ) ) );
	$GLOBALS['az_erinnerungen'] = array();
	Plugin::instanz()->secretablauf->zuruecksetzen();
	Plugin::instanz()->secretablauf->aktualisieren();
	if ( $neuer_tag ) {
		delete_option( SecretAblauf::OPTION_ERINNERT );
	}
	return Plugin::instanz()->secretablauf->erinnern();
}

$GLOBALS['az_einstellungen']['secret_ablauf']        = '';
$GLOBALS['az_einstellungen']['secret_erinnerung']    = true;
$GLOBALS['az_einstellungen']['secret_erinnerung_an'] = array( 'aztest_it@example.test' );
az_pruefen( array() === az_erinnern( 20 ) && array() === $GLOBALS['az_erinnerungen'], 'Erinnerung: 20 Tage vor Ablauf keine Mail' );
$an   = az_erinnern( 10 );
$mail = $GLOBALS['az_erinnerungen'][0] ?? array();
az_pruefen( array( 'aztest_it@example.test' ) === $an && 1 === count( $GLOBALS['az_erinnerungen'] ), 'Erinnerung: 10 Tage vor Ablauf an die eingestellte Adresse, ohne Administratoren' );
az_pruefen( str_contains( (string) ( $mail['subject'] ?? '' ), 'in 10 Tagen' ) && str_contains( (string) ( $mail['message'] ?? '' ), 'aztest-erinnerung' ) && str_contains( (string) ( $mail['message'] ?? '' ), 'tab=konfiguration' ), 'Erinnerung: Betreff, Name des Secrets, Link' );
az_pruefen( ! str_contains( (string) ( $mail['message'] ?? '' ), Plugin::instanz()->einstellungen->client_secret() ), 'Erinnerung enthält das Secret nicht' );
az_pruefen( array() === az_erinnern( 10, false ) && array() === $GLOBALS['az_erinnerungen'], 'Erinnerung: höchstens eine je Tag' );
$an = az_erinnern( 5 );
az_pruefen( in_array( 'aztest_it@example.test', $an, true ) && in_array( 'aztest_secretadmin@example.test', $an, true ), 'Erinnerung: 5 Tage vor Ablauf auch an alle Administratoren' );
$an   = az_erinnern( -2 );
$mail = $GLOBALS['az_erinnerungen'][0] ?? array();
az_pruefen( in_array( 'aztest_secretadmin@example.test', $an, true ) && str_contains( (string) ( $mail['subject'] ?? '' ), 'abgelaufen' ), 'Erinnerung: nach Ablauf weiter täglich, Betreff „abgelaufen“' );
$GLOBALS['az_einstellungen']['secret_erinnerung_an'] = array();
az_pruefen( in_array( strtolower( (string) get_option( 'admin_email' ) ), az_erinnern( 12 ), true ), 'Erinnerung: ohne Adresse an die Administrator-Adresse der Site' );
$GLOBALS['az_einstellungen']['secret_erinnerung'] = false;
az_pruefen( array() === az_erinnern( 3 ) && array() === $GLOBALS['az_erinnerungen'], 'Erinnerung abgeschaltet: keine Mail' );
$GLOBALS['az_einstellungen']['secret_erinnerung'] = true;
add_filter( 'pre_wp_mail', '__return_false', 9 );
az_pruefen( array() === az_erinnern( 3 ) && false === get_option( SecretAblauf::OPTION_ERINNERT ), 'Erinnerung: gescheiterter Versand setzt den Merker nicht' );
remove_filter( 'pre_wp_mail', '__return_false', 9 );
$w = Plugin::instanz()->einstellungen->bereinigen(
	array(
		'_tab'                 => 'konfiguration',
		'secret_erinnerung'    => '1',
		'secret_erinnerung_an' => 'AZTEST_IT@example.test, kaputt',
	)
);
az_pruefen( true === $w['secret_erinnerung'] && array( 'aztest_it@example.test' ) === $w['secret_erinnerung_an'], 'Erinnerung: Einstellungen bereinigt' );
$GLOBALS['az_einstellungen']['secret_erinnerung_an'] = array();
Plugin::instanz()->secretablauf->zuruecksetzen();

wp_set_current_user( 0 );
