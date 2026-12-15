<?php
/**
 * Anmeldeseite: Microsoft-Button, zugeklappte Passwortanmeldung, Logo, Farben.
 *
 * @package HbaesAzureSync
 */

// phpcs:disable WordPress.Security.NonceVerification -- Test setzt $_GET/$_REQUEST gezielt.

use Hbaes\AzureSync\Loginseite;
use Hbaes\AzureSync\Plugin;
use Hbaes\AzureSync\Sso;

require __DIR__ . '/bootstrap.php';

$plugin = Plugin::instanz();
$login  = $plugin->loginseite;

// Button im Microsoft-Stil, Block wird per Skript an den Anfang des Formulars gesetzt.
ob_start();
$plugin->sso->button();
$html = (string) ob_get_clean();
az_pruefen( str_contains( $html, 'class="hbaes-azuresync-sso-button"' ) && str_contains( $html, '<svg' ) && 4 === substr_count( $html, '<rect' ), 'Button mit Microsoft-Logo (vier Quadrate)' );
az_pruefen( str_contains( $html, 'Mit Microsoft anmelden' ) && str_contains( $html, 'action=' . Sso::AKTION ), 'Button verlinkt auf den SSO-Start' );
az_pruefen( str_contains( $html, 'hbaes-azuresync-passwort-zeigen' ) && str_contains( $html, 'aria-expanded="false"' ) && str_contains( $html, 'insertBefore' ), 'Aufklapp-Button und Skript zum Verschieben' );

// Zugeklappt nur beim ersten Aufruf der Anmeldung.
$methode                   = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : null;
$_SERVER['REQUEST_METHOD'] = 'GET';
az_pruefen( Sso::passwort_zuklappen( 'login' ), 'Passwortanmeldung startet zugeklappt' );
az_pruefen( ! Sso::passwort_zuklappen( 'lostpassword' ), 'Andere Aktionen (Passwort vergessen) nicht zugeklappt' );
$_GET['passwort'] = '1';
az_pruefen( ! Sso::passwort_zuklappen( 'login' ), '?passwort=1 öffnet die Passwortanmeldung' );
unset( $_GET['passwort'] );
$_GET['azuresync_fehler'] = 'sso_token';
az_pruefen( ! Sso::passwort_zuklappen( 'login' ), 'Nach einem SSO-Fehler offen' );
unset( $_GET['azuresync_fehler'] );
$_REQUEST['interim-login'] = '1';
az_pruefen( ! Sso::passwort_zuklappen( 'login' ), 'Anmeldedialog (interim-login) offen' );
unset( $_REQUEST['interim-login'] );
$_SERVER['REQUEST_METHOD'] = 'POST';
az_pruefen( ! Sso::passwort_zuklappen( 'login' ), 'Nach einem Fehlversuch (POST) offen' );
$_SERVER['REQUEST_METHOD'] = 'GET';
az_pruefen( in_array( 'hbaes-azuresync-zu', $plugin->sso->body_klasse( array( 'login' ), 'login' ), true ), 'Body-Klasse hbaes-azuresync-zu' );
if ( null === $methode ) {
	unset( $_SERVER['REQUEST_METHOD'] );
} else {
	$_SERVER['REQUEST_METHOD'] = $methode;
}

// Logo.
$GLOBALS['az_einstellungen']['login_logo'] = true;
$logo                                      = Loginseite::logo_url();
$css                                       = $login->css();
az_pruefen( '' === $logo || str_contains( $css, 'background-image:url("' . esc_url( $logo ) . '")' ), 'Logo der Website im CSS' );
az_pruefen( home_url( '/' ) === $login->logo_link() && wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) === $login->logo_text(), 'Logo verlinkt auf die Startseite, Text = Name der Site' );
$GLOBALS['az_einstellungen']['login_logo'] = false;
az_pruefen( ! str_contains( $login->css(), 'background-image' ), 'Ohne Option bleibt das WordPress-Logo' );

// Farben.
az_pruefen( Loginseite::dunkel( '#000' ) && Loginseite::dunkel( '#2271b1' ) && ! Loginseite::dunkel( '#ffffff' ) && ! Loginseite::dunkel( '#ffb900' ) && ! Loginseite::dunkel( 'kaputt' ), 'dunkel(): Leuchtdichte' );
$GLOBALS['az_einstellungen']['login_hintergrund'] = '#1d2327';
$GLOBALS['az_einstellungen']['login_akzent']      = '#0078d4';
$css = $login->css();
az_pruefen( str_contains( $css, 'body.login{background:#1d2327}' ) && str_contains( $css, '#backtoblog a' ), 'Dunkler Hintergrund mit hellen Links' );
az_pruefen( str_contains( $css, 'background:#0078d4;border-color:#0078d4;color:#fff' ), 'Dunkle Akzentfarbe mit weißem Text' );
az_pruefen( str_contains( $css, '.login form a:not(.hbaes-azuresync-sso-button)' ), 'Akzentfarbe färbt den Microsoft-Button nicht' );
$GLOBALS['az_einstellungen']['login_hintergrund'] = '#f6f7f7';
$GLOBALS['az_einstellungen']['login_akzent']      = '#ffb900';
$css = $login->css();
az_pruefen( ! str_contains( $css, '#f0f0f1' ) && str_contains( $css, 'color:#1d2327' ), 'Heller Hintergrund ohne helle Links, helle Akzentfarbe mit dunklem Text' );
$GLOBALS['az_einstellungen']['login_hintergrund'] = '';
$GLOBALS['az_einstellungen']['login_akzent']      = '';
az_pruefen( ! str_contains( $login->css(), 'body.login{background' ) && ! str_contains( $login->css(), 'button-primary' ), 'Ohne Farben: nur das CSS des Buttons' );

// Hintergrundbild (vorhandenes Bild der Mediathek, wird nur gelesen).
$bilder = get_posts(
	array(
		'post_type'      => 'attachment',
		'post_mime_type' => 'image',
		'post_status'    => 'inherit',
		'numberposts'    => 1,
		'fields'         => 'ids',
	)
);
if ( $bilder ) {
	$bild = (int) $bilder[0];
	$GLOBALS['az_einstellungen']['login_hintergrund']     = '#1d2327';
	$GLOBALS['az_einstellungen']['login_hintergrundbild'] = $bild;
	$css = $login->css();
	az_pruefen( str_contains( $css, 'body.login{background:#1d2327 url("' . esc_url( (string) wp_get_attachment_image_url( $bild, 'full' ) ) . '") center/cover' ), 'Hintergrundbild füllt die Seite, Farbe darunter' );
	az_pruefen( str_contains( $css, '.login #nav,.login #backtoblog' ) && str_contains( $css, 'rgba(255,255,255,.88)' ) && ! str_contains( $css, '#f0f0f1' ), 'Mit Bild: Links auf heller Fläche statt heller Schrift' );
	$GLOBALS['az_einstellungen']['login_hintergrundbild'] = 999999999;
	az_pruefen( ! str_contains( $login->css(), 'url("' . esc_url( (string) wp_get_attachment_image_url( $bild, 'full' ) ) ), 'Ungültiges Bild: nur die Farbe' );
	$w = $plugin->einstellungen->bereinigen(
		array(
			'_tab'                  => 'konfiguration',
			'login_hintergrundbild' => (string) $bild,
		)
	);
	az_pruefen(
		$bild === $w['login_hintergrundbild'] && 0 === $plugin->einstellungen->bereinigen(
			array(
				'_tab'                  => 'konfiguration',
				'login_hintergrundbild' => '999999999',
			)
		)['login_hintergrundbild'],
		'Hintergrundbild bereinigt (nur Bilder der Mediathek)'
	);
	$GLOBALS['az_einstellungen']['login_hintergrund']     = '';
	$GLOBALS['az_einstellungen']['login_hintergrundbild'] = 0;
} else {
	echo "Hinweis: keine Bilder in der Mediathek, Hintergrundbild nicht geprüft\n";
}

// Bereinigung.
$w = $plugin->einstellungen->bereinigen(
	array(
		'_tab'              => 'konfiguration',
		'login_logo'        => '1',
		'login_hintergrund' => '#ABCDEF',
		'login_akzent'      => 'rot',
	)
);
az_pruefen( true === $w['login_logo'] && '#abcdef' === $w['login_hintergrund'] && '' === $w['login_akzent'], 'Farben bereinigt (klein, ungültig = leer)' );
