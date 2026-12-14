<?php
/**
 * Bereinigung der Einstellungen (Sanitize-Callback), ohne die echte Option zu speichern.
 *
 * @package HbaesAzureSync
 */

use Hbaes\AzureSync\Plugin;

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
