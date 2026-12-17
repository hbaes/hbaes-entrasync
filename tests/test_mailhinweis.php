<?php
/**
 * Mail-Einstellungen aus 2.x: bleiben beim Speichern eines Tabs stehen, lassen sich durch ein anderes Plugin entfernen,
 * Hinweis auf Graph Mail for Microsoft Entra ID.
 *
 * @package HbaesEntraSync
 */

use Hbaes\EntraSync\Admin\Mailhinweis;
use Hbaes\EntraSync\Einstellungen;
use Hbaes\EntraSync\Plugin;
use Hbaes\EntraSync\Protokoll;

require __DIR__ . '/bootstrap.php';

$einstellungen = Plugin::instanz()->einstellungen;
$hinweis       = new Mailhinweis( $einstellungen );
add_filter( 'pre_option_' . Mailhinweis::OPTION, static fn() => $GLOBALS['az_ausgeblendet'] );
$GLOBALS['az_ausgeblendet'] = 0;

az_pruefen( ! $einstellungen->alter_mailversand() && ! $hinweis->noetig( false ), 'Ohne alten Mailversand: kein Hinweis' );
$GLOBALS['az_einstellungen']['mail_aktiv']    = true;
$GLOBALS['az_einstellungen']['mail_absender'] = 'aztest-postfach@example.test';
$GLOBALS['az_einstellungen']['smtp_passwort'] = 'v1:aztest';
az_pruefen( $hinweis->noetig( false ), 'Alter Mailversand ohne Graph Mail: Hinweis' );
az_pruefen( ! $hinweis->noetig( true ), 'Graph Mail aktiv: kein Hinweis' );
$GLOBALS['az_ausgeblendet'] = 1;
az_pruefen( ! $hinweis->noetig( false ), 'Ausgeblendet: kein Hinweis' );

// Formular eines Tabs: alte Werte bleiben, können aber nicht über das Formular geändert werden.
$w = $einstellungen->bereinigen(
	array(
		'_tab'          => 'bericht',
		'mail_absender' => 'fremd@example.test',
	)
);
az_pruefen( true === ( $w['mail_aktiv'] ?? null ) && 'aztest-postfach@example.test' === ( $w['mail_absender'] ?? '' ) && 'v1:aztest' === ( $w['smtp_passwort'] ?? '' ), 'Speichern eines Tabs behält die alten Mail-Einstellungen' );

// Übernahme durch Graph Mail: Option ohne diese Schlüssel speichern.
$ohne = array_diff_key( $w, array_flip( array( 'mail_aktiv', 'mail_absender', 'smtp_passwort' ) ) );
$w2   = $einstellungen->bereinigen( $ohne );
az_pruefen( ! array_filter( array_keys( $w2 ), static fn( $s ) => str_starts_with( $s, 'mail_' ) || str_starts_with( $s, 'smtp_' ) ), 'Speichern ohne _tab und ohne Mail-Schlüssel entfernt sie' );
az_pruefen( array_keys( $ohne ) === array_keys( $w2 ) && $ohne['intervall'] === $w2['intervall'] && $ohne['mandant_id'] === $w2['mandant_id'], 'Die übrigen Einstellungen bleiben erhalten' );
az_pruefen( ! array_key_exists( 'mail', Einstellungen::TABS ), 'Kein Tab E-Mail mehr' );

// Fehlertexte stehen als Klartext im Protokoll (nicht doppelt maskiert).
az_pruefen( "a'b" === Protokoll::meldung( array( 'fehler' => array( esc_html( "a'b" ) ) ) ), 'Abgleichsprotokoll: Klartext' );
