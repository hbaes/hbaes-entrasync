<?php
/**
 * Bereinigung der Einstellungen (Sanitize-Callback), ohne die echte Option zu speichern.
 *
 * @package HbaesEntraSync
 */

use Hbaes\EntraSync\Admin\Einstellungsseite;
use Hbaes\EntraSync\Plugin;

require __DIR__ . '/bootstrap.php';

$einstellungen = Plugin::instanz()->einstellungen;

$w = $einstellungen->bereinigen(
	array(
		'mandant_id'    => 'contoso.onmicrosoft.com<script>',
		'client_id'     => '11111111-2222-3333-4444-555555555555',
		'client_secret' => '',
		'gruppe_id'     => 'keine-guid',
		'standardrolle' => 'administrator',
		'intervall'     => 'minütlich',
	)
);
az_pruefen( 'contoso.onmicrosoft.comscript' === $w['mandant_id'], 'Mandant: nur erlaubte Zeichen' );
az_pruefen( '11111111-2222-3333-4444-555555555555' === $w['client_id'], 'Client-ID als GUID übernommen' );
az_pruefen( '' === $w['gruppe_id'], 'Ungültige Gruppen-ID verworfen' );
az_pruefen( 'subscriber' === $w['standardrolle'], 'Administrator als Standardrolle abgelehnt' );
az_pruefen( 'aus' === $w['intervall'], 'Ungültiges Intervall → aus' );
az_pruefen( 'aztest-secret' === $w['client_secret'], 'Leeres Secret-Feld behält gespeichertes Secret' );
az_pruefen( false === $w['fehlende_deaktivieren'] && false === $w['bei_login_aktualisieren'] && false === $w['profilfoto_uebernehmen'] && false === $w['gruppen_als_rollen'], 'Fehlende Checkboxen → false' );

$w = $einstellungen->bereinigen( array( 'client_secret' => ' neu ' ) );
az_pruefen( 'neu' === $w['client_secret'], 'Neues Secret wird übernommen (getrimmt)' );

az_pruefen( $einstellungen->vollstaendig(), 'Testeinstellungen sind vollständig' );

// Listen: eine Zeile je Eintrag, getrimmt, ohne Leerzeilen und Duplikate.
$w = $einstellungen->bereinigen( array( 'benutzer_blacklist' => " *#EXT#* \n\nraum-%\r\n*#EXT#*\n<b>x</b>" ) );
az_pruefen( array( '*#EXT#*', 'raum-%', 'x' ) === $w['benutzer_blacklist'], 'Liste bereinigt (Zeilen, Duplikate, HTML)' );
az_pruefen( array() === $w['gruppen_whitelist'], 'Leere Liste → leeres Array' );

// Tab-weises Speichern: nur die Felder des Tabs ändern sich.
$GLOBALS['az_einstellungen']['gruppen_blacklist'] = array( 'Alle*' );
$w = $einstellungen->bereinigen(
	array(
		'_tab'       => 'konfiguration',
		'mandant_id' => 'neu.onmicrosoft.com',
	)
);
az_pruefen( 'neu.onmicrosoft.com' === $w['mandant_id'] && true === $w['profilfoto_uebernehmen'] && array( 'Alle*' ) === $w['gruppen_blacklist'], 'Tab Entra ID lässt Synchronisierungsfelder unverändert' );
az_pruefen( ! array_key_exists( '_tab', $w ), 'Tab-Kennung wird nicht gespeichert' );
$GLOBALS['az_einstellungen']['sso_aktiv'] = true;
$w                                        = $einstellungen->bereinigen(
	array(
		'_tab'       => 'konfiguration',
		'mandant_id' => 'neu.onmicrosoft.com',
	)
);
az_pruefen( true === $w['sso_aktiv'], 'Tab Entra ID lässt SSO unverändert' );
$w = $einstellungen->bereinigen(
	array(
		'_tab'       => 'sso',
		'mandant_id' => 'boese.onmicrosoft.com',
	)
);
az_pruefen( 'aztest-mandant' === $w['mandant_id'] && false === $w['sso_aktiv'], 'Tab SSO speichert nur SSO-Felder' );
unset( $GLOBALS['az_einstellungen']['sso_aktiv'] );
$w = $einstellungen->bereinigen(
	array(
		'_tab'              => 'synchronisierung',
		'gruppen_blacklist' => "A\nB",
	)
);
az_pruefen( 'aztest-mandant' === $w['mandant_id'] && 'aztest-secret' === $w['client_secret'] && array( 'A', 'B' ) === $w['gruppen_blacklist'] && false === $w['profilfoto_uebernehmen'], 'Tab Synchronisierung lässt Zugangsdaten unverändert' );

// Kontenzuordnung.
$w = $einstellungen->bereinigen( array( 'kontenzuordnung' => "hbaes = Harald@Firma.de\nkaputt\n = x\nanna=aaaa-bbbb" ) );
az_pruefen( array( 'hbaes = harald@firma.de', 'anna = aaaa-bbbb' ) === $w['kontenzuordnung'], 'Kontenzuordnung bereinigt' );
az_pruefen( false === $w['benutzer_anlegen'] && false === $w['login_zuordnen'], 'Fehlende Checkboxen „anlegen“/„Login zuordnen“ → false' );

// Zeitpunkte in der Oberfläche im Format der Site (nicht fest deutsch).
add_filter( 'pre_option_date_format', static fn() => 'Y/m/d' );
add_filter( 'pre_option_time_format', static fn() => 'g:i a' );
$utc = '2001-02-03 04:05:06';
az_pruefen( wp_date( 'Y/m/d g:i a', (int) strtotime( $utc . ' UTC' ) ) === Einstellungsseite::zeitpunkt_utc( $utc ), 'Zeitpunkt aus UTC im Format der Site' );
az_pruefen( '' === Einstellungsseite::zeitpunkt_utc( 'kaputt' ), 'Unlesbarer Zeitpunkt → leer' );
az_pruefen( wp_date( 'g:i a', time() ) === Einstellungsseite::zeitpunkt_kurz( time() ), 'Kurzform heute: nur Uhrzeit' );
az_pruefen( Einstellungsseite::zeitpunkt( time() - 3 * DAY_IN_SECONDS ) === Einstellungsseite::zeitpunkt_kurz( time() - 3 * DAY_IN_SECONDS ), 'Kurzform an anderen Tagen: Datum und Uhrzeit' );
remove_all_filters( 'pre_option_date_format' );
remove_all_filters( 'pre_option_time_format' );
