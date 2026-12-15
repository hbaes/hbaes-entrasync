<?php
/**
 * Anmeldung mit Microsoft (SSO) und Foto-Intervall.
 *
 * @package HbaesAzureSync
 */

use Hbaes\AzureSync\Plugin;
use Hbaes\AzureSync\Profilfoto;
use Hbaes\AzureSync\Sso;
use Hbaes\AzureSync\Synchronisierung;

require __DIR__ . '/bootstrap.php';

$sso = Plugin::instanz()->sso;

/**
 * Startet eine Anmeldung und liefert state und nonce wie Microsoft sie zurückgeben würde.
 *
 * @param string $ziel redirect_to.
 * @return array{state: string, nonce: string, url: string}
 */
function az_sso_start( string $ziel = '' ): array {
	$start = Plugin::instanz()->sso->start( $ziel );
	wp_parse_str( (string) wp_parse_url( $start['url'], PHP_URL_QUERY ), $parameter );
	return array(
		'state' => $start['state'],
		'nonce' => (string) $parameter['nonce'],
		'url'   => $start['url'],
	);
}

// Aktivierung nur mit Option und vollständigen Zugangsdaten.
az_pruefen( ! $sso->aktiv(), 'SSO standardmäßig aus' );
$GLOBALS['az_einstellungen']['sso_aktiv'] = true;
az_pruefen( $sso->aktiv(), 'SSO aktiv mit Option' );

// Start: Autorisierungs-URL mit PKCE.
$s = az_sso_start( admin_url( 'profile.php' ) );
wp_parse_str( (string) wp_parse_url( $s['url'], PHP_URL_QUERY ), $p );
az_pruefen( str_starts_with( $s['url'], 'https://login.microsoftonline.com/aztest-mandant/oauth2/v2.0/authorize?' ), 'Autorisierungs-URL des Mandanten' );
az_pruefen( 'aztest-client' === $p['client_id'] && 'code' === $p['response_type'] && Sso::redirect_uri() === $p['redirect_uri'] && 'S256' === $p['code_challenge_method'] && $p['state'] === $s['state'], 'Parameter: client_id, code, redirect_uri, PKCE, state' );
az_pruefen( str_contains( Sso::redirect_uri(), 'wp-login.php?action=azuresync_sso' ), 'Redirect-URI auf wp-login.php' );

// Bestehender, verknüpfter Benutzer meldet sich an.
$GLOBALS['az_entra'] = array( az_entra_benutzer( 'anna' ), az_entra_benutzer( 'bert' ) );
az_sync();
$GLOBALS['az_id_token'] = az_id_token( array( 'nonce' => $s['nonce'] ) );
$e                      = $sso->rueckruf(
	array(
		'code'  => 'AZTEST-CODE',
		'state' => $s['state'],
	),
	$s['state']
);
az_pruefen( is_array( $e ) && az_wp_benutzer( 'anna' )->ID === $e['benutzer']->ID && admin_url( 'profile.php' ) === $e['ziel'], 'Anna angemeldet, Ziel übernommen' );
az_pruefen( 'AZTEST-CODE' === $GLOBALS['az_token_body']['code'] && rtrim( strtr( base64_encode( hash( 'sha256', $GLOBALS['az_token_body']['code_verifier'], true ) ), '+/', '-_' ), '=' ) === $p['code_challenge'], 'Code und passender PKCE-Verifier eingelöst' );

// Ohne redirect_to: Ziel nie leer (sonst weiße Seite statt Weiterleitung).
$s                      = az_sso_start();
$GLOBALS['az_id_token'] = az_id_token( array( 'nonce' => $s['nonce'] ) );
$e                      = $sso->rueckruf(
	array(
		'code'  => 'X',
		'state' => $s['state'],
	),
	$s['state']
);
az_pruefen( is_array( $e ) && '' === $e['ziel'], 'Ohne redirect_to: kein Ziel gespeichert' );
$anna = az_wp_benutzer( 'anna' );
az_pruefen( admin_url( 'profile.php' ) === Sso::ziel( '', $anna ), 'Ohne Ziel, Abonnent: Profil' );
$anna->add_cap( 'edit_posts' );
az_pruefen( admin_url() === Sso::ziel( '', $anna ), 'Ohne Ziel, mit edit_posts: Backend' );
$anna->remove_cap( 'edit_posts' );
az_pruefen( admin_url() === Sso::ziel( 'https://fremd.example/', null ) && home_url( '/x' ) === Sso::ziel( home_url( '/x' ), $anna ), 'Fremdes Ziel → Backend, eigenes bleibt' );

// state ist nur einmal gültig.
$s = az_sso_start( admin_url( 'profile.php' ) );
wp_parse_str( (string) wp_parse_url( $s['url'], PHP_URL_QUERY ), $p );
$GLOBALS['az_id_token'] = az_id_token( array( 'nonce' => $s['nonce'] ) );
$sso->rueckruf(
	array(
		'code'  => 'AZTEST-CODE',
		'state' => $s['state'],
	),
	$s['state']
);
$e = $sso->rueckruf(
	array(
		'code'  => 'AZTEST-CODE',
		'state' => $s['state'],
	),
	$s['state']
);
az_pruefen( is_wp_error( $e ) && 'sso_status' === $e->get_error_code(), 'Wiederholter Rückruf abgelehnt' );

// Cookie passt nicht (Login-CSRF).
$s = az_sso_start();
$e = $sso->rueckruf(
	array(
		'code'  => 'AZTEST-CODE',
		'state' => $s['state'],
	),
	'anderer-state'
);
az_pruefen( is_wp_error( $e ) && 'sso_status' === $e->get_error_code(), 'Fremder state im Cookie abgelehnt' );

// Fehler von Microsoft.
$s = az_sso_start();
$e = $sso->rueckruf(
	array(
		'error' => 'access_denied',
		'state' => $s['state'],
	),
	$s['state']
);
az_pruefen( is_wp_error( $e ) && 'sso_microsoft' === $e->get_error_code(), 'Abbruch bei Microsoft' );

// Token-Prüfungen.
$faelle = array(
	'falsche aud'       => array( 'aud' => 'andere-app' ),
	'falscher iss'      => array( 'iss' => 'https://login.microsoftonline.com/fremd/v2.0' ),
	'abgelaufen'        => array( 'exp' => time() - 3600 ),
	'noch nicht gültig' => array( 'nbf' => time() + 3600 ),
	'falsche nonce'     => array( 'nonce' => 'falsch' ),
	'ohne oid'          => array( 'oid' => null ),
);
foreach ( $faelle as $name => $claims ) {
	$s                      = az_sso_start();
	$GLOBALS['az_id_token'] = az_id_token( $claims + array( 'nonce' => $s['nonce'] ) );
	$e                      = $sso->rueckruf(
		array(
			'code'  => 'X',
			'state' => $s['state'],
		),
		$s['state']
	);
	az_pruefen( is_wp_error( $e ) && 'sso_token' === $e->get_error_code(), 'ID-Token abgelehnt: ' . $name );
}
$GLOBALS['az_id_token'] = '';
$s                      = az_sso_start();
$e                      = $sso->rueckruf(
	array(
		'code'  => 'X',
		'state' => $s['state'],
	),
	$s['state']
);
az_pruefen( is_wp_error( $e ) && 'sso_token' === $e->get_error_code(), 'Code-Einlösung fehlgeschlagen → sso_token' );

// Mandant als GUID: tid muss passen.
$GLOBALS['az_einstellungen']['mandant_id'] = '11111111-2222-3333-4444-555555555555';
delete_transient( Plugin::instanz()->graph->signaturschluessel_transient() ); // Schlüssel eines früheren Testlaufs.
az_pruefen( is_wp_error( $sso->id_token_pruefen( az_id_token( array( 'nonce' => 'n' ) ), 'n' ) ), 'GUID-Mandant: fremde tid abgelehnt' );
az_pruefen(
	is_array(
		$sso->id_token_pruefen(
			az_id_token(
				array(
					'nonce' => 'n',
					'tid'   => '11111111-2222-3333-4444-555555555555',
					'iss'   => 'https://login.microsoftonline.com/11111111-2222-3333-4444-555555555555/v2.0',
				)
			),
			'n'
		)
	),
	'GUID-Mandant: eigene tid akzeptiert'
);
delete_transient( Plugin::instanz()->graph->signaturschluessel_transient() );
$GLOBALS['az_einstellungen']['mandant_id'] = 'aztest-mandant';

// Neues Konto bei der Anmeldung.
$GLOBALS['az_entra'][]  = az_entra_benutzer( 'carl' );
$s                      = az_sso_start();
$GLOBALS['az_id_token'] = az_id_token(
	array(
		'nonce' => $s['nonce'],
		'oid'   => 'aztest-carl',
	)
);
$e                      = $sso->rueckruf(
	array(
		'code'  => 'X',
		'state' => $s['state'],
	),
	$s['state']
);
$carl                   = az_wp_benutzer( 'carl' );
az_pruefen( is_array( $e ) && $carl && $carl->ID === $e['benutzer']->ID && in_array( 'subscriber', $carl->roles, true ), 'Carl bei der Anmeldung angelegt (Standardrolle)' );
$zeile = Plugin::instanz()->protokoll->letzte( 1 )[0] ?? null;
az_pruefen( $zeile && 'sso' === $zeile->ausloeser && 1 === (int) $zeile->angelegt, 'Protokolleintrag mit Auslöser sso' );

// Blacklist bzw. „Neue Benutzer anlegen“ aus → kein Konto.
$GLOBALS['az_entra'][]                             = az_entra_benutzer( 'dora' );
$GLOBALS['az_einstellungen']['benutzer_blacklist'] = array( 'aztest_dora*' );
az_pruefen( 'sso_kein_konto' === Plugin::instanz()->synchronisierung->sso_benutzer( 'aztest-dora' )->get_error_code() && ! az_wp_benutzer( 'dora' ), 'Blacklist: kein Konto' );
$GLOBALS['az_einstellungen']['benutzer_blacklist'] = array();
$GLOBALS['az_einstellungen']['benutzer_anlegen']   = false;
az_pruefen( 'sso_kein_konto' === Plugin::instanz()->synchronisierung->sso_benutzer( 'aztest-dora' )->get_error_code(), '„Neue Benutzer anlegen“ aus: kein Konto' );
$GLOBALS['az_einstellungen']['benutzer_anlegen'] = true;

// Gruppenfilter: nur Mitglieder.
$GLOBALS['az_einstellungen']['gruppe_id'] = 'aztest-wp';
$GLOBALS['az_gruppen']                    = array(
	'aztest-wp' => array(
		'name'       => 'WP',
		'mitglieder' => array( 'aztest-anna' ),
	),
);
az_pruefen( 'sso_kein_konto' === Plugin::instanz()->synchronisierung->sso_benutzer( 'aztest-dora' )->get_error_code(), 'Gruppenfilter: Nichtmitglied abgelehnt' );
$GLOBALS['az_gruppen']['aztest-wp']['mitglieder'][] = 'aztest-dora';
az_pruefen( Plugin::instanz()->synchronisierung->sso_benutzer( 'aztest-dora' ) instanceof WP_User, 'Gruppenfilter: Mitglied angelegt' );
$GLOBALS['az_einstellungen']['gruppe_id'] = '';

// Unbekannt in Entra ID bzw. deaktiviert.
az_pruefen( 'sso_kein_konto' === Plugin::instanz()->synchronisierung->sso_benutzer( 'aztest-gibtsnicht' )->get_error_code(), 'Unbekannte Objekt-ID: kein Konto' );
update_user_meta( az_wp_benutzer( 'bert' )->ID, Synchronisierung::META_DEAKTIVIERT, 1 );
az_pruefen( 'sso_deaktiviert' === Plugin::instanz()->synchronisierung->sso_benutzer( 'aztest-bert' )->get_error_code(), 'Deaktivierter Benutzer abgelehnt' );
$GLOBALS['az_http_code'] = 500;
az_pruefen( 'sso_nicht_verfuegbar' === Plugin::instanz()->synchronisierung->sso_benutzer( 'aztest-neu' )->get_error_code(), 'Graph-Fehler → sso_nicht_verfuegbar' );
$GLOBALS['az_http_code'] = 200;
az_pruefen( '' !== Sso::meldung( 'sso_kein_konto' ) && '' === Sso::meldung( 'unbekannt' ), 'Fehlermeldungen' );

// Foto-Intervall: innerhalb des Intervalls keine Graph-Abfrage.
$GLOBALS['az_einstellungen']['foto_intervall_stunden'] = 6;
$anna = az_wp_benutzer( 'anna' );
update_user_meta( $anna->ID, Profilfoto::META_GEPRUEFT, time() - HOUR_IN_SECONDS );
$GLOBALS['az_anfragen'] = array();
az_sync();
az_pruefen( ! array_filter( $GLOBALS['az_anfragen'], static fn( $u ) => str_contains( $u, 'aztest-anna/photo' ) ), 'Foto vor 1 h geprüft: keine Abfrage' );
az_pruefen( (bool) array_filter( $GLOBALS['az_anfragen'], static fn( $u ) => str_contains( $u, 'aztest-carl/photo' ) ) || (int) get_user_meta( az_wp_benutzer( 'carl' )->ID, Profilfoto::META_GEPRUEFT, true ) > time() - 60, 'Andere Benutzer werden geprüft bzw. wurden eben geprüft' );
update_user_meta( $anna->ID, Profilfoto::META_GEPRUEFT, time() - 7 * HOUR_IN_SECONDS );
$GLOBALS['az_anfragen'] = array();
az_sync();
az_pruefen( (bool) array_filter( $GLOBALS['az_anfragen'], static fn( $u ) => str_contains( $u, 'aztest-anna/photo' ) ), 'Foto vor 7 h geprüft: neue Abfrage' );
az_pruefen( (int) get_user_meta( $anna->ID, Profilfoto::META_GEPRUEFT, true ) > time() - 60, 'Prüfzeitpunkt aktualisiert' );

$w = Plugin::instanz()->einstellungen->bereinigen(
	array(
		'_tab'                   => 'synchronisierung',
		'foto_intervall_stunden' => '999',
	)
);
az_pruefen( 168 === $w['foto_intervall_stunden'], 'Foto-Intervall auf 168 h begrenzt' );

// --- Signatur des ID-Tokens (JWKS) ------------------------------------------------------------------------------

$graph = Plugin::instanz()->graph;
delete_transient( $graph->signaturschluessel_transient() );
$GLOBALS['az_anfragen'] = array();
az_pruefen( is_array( $sso->id_token_pruefen( az_id_token( array( 'nonce' => 'n' ) ), 'n' ) ), 'Signiertes Token mit passendem Schlüssel akzeptiert' );
az_pruefen( is_array( $sso->id_token_pruefen( az_id_token( array( 'nonce' => 'n' ) ), 'n' ) ), 'Zweites Token geprüft' );
az_pruefen( 1 === count( array_keys( $GLOBALS['az_anfragen'], 'jwks', true ) ), 'Schlüssel nur einmal geladen (Cache)' );

$teile    = explode( '.', az_id_token( array( 'nonce' => 'n' ) ) );
$b64      = static fn( string $s ): string => rtrim( strtr( base64_encode( $s ), '+/', '-_' ), '=' );
$teile[1] = $b64(
	(string) wp_json_encode(
		array(
			'aud'   => 'aztest-client',
			'iss'   => 'https://login.microsoftonline.com/aztest-tid/v2.0',
			'tid'   => 'aztest-tid',
			'exp'   => time() + 3600,
			'nbf'   => time() - 60,
			'oid'   => 'aztest-admin',
			'nonce' => 'n',
		)
	)
);
az_pruefen( is_wp_error( $sso->id_token_pruefen( implode( '.', $teile ), 'n' ) ), 'Veränderte Claims (Signatur passt nicht) abgelehnt' );
az_pruefen( is_wp_error( $sso->id_token_pruefen( az_id_token( array( 'nonce' => 'n' ), array( 'alg' => 'HS256' ) ), 'n' ) ), 'Anderer Algorithmus (HS256) abgelehnt' );
az_pruefen( is_wp_error( $sso->id_token_pruefen( az_id_token( array( 'nonce' => 'n' ), array( 'kid' => null ) ), 'n' ) ), 'Token ohne Schlüssel-ID (kid) abgelehnt' );
$GLOBALS['az_anfragen'] = array();
az_pruefen( is_wp_error( $sso->id_token_pruefen( az_id_token( array( 'nonce' => 'n' ), array( 'kid' => 'unbekannt' ) ), 'n' ) ), 'Unbekannte Schlüssel-ID abgelehnt' );
az_pruefen( 1 === count( array_keys( $GLOBALS['az_anfragen'], 'jwks', true ) ), 'Unbekannte Schlüssel-ID: Schlüssel einmal neu geladen (Schlüsselwechsel)' );
$teile    = explode( '.', az_id_token( array( 'nonce' => 'n' ) ) );
$teile[2] = '';
az_pruefen( is_wp_error( $sso->id_token_pruefen( implode( '.', $teile ), 'n' ) ), 'Token ohne Signatur abgelehnt' );

$pem  = $graph::rsa_pem( openssl_pkey_get_details( az_testschluessel() )['rsa']['n'], openssl_pkey_get_details( az_testschluessel() )['rsa']['e'] );
$soll = openssl_pkey_get_details( az_testschluessel() )['key'];
az_pruefen( openssl_pkey_get_details( openssl_pkey_get_public( $pem ) )['key'] === $soll, 'PEM aus Modulus und Exponent entspricht dem Schlüssel' ); // phpcs:ignore WordPress.PHP.YodaConditions.NotYoda

// --- Abmeldung in beide Richtungen ------------------------------------------------------------------------------

$GLOBALS['az_einstellungen']['sso_abmelden'] = true;
$s                      = az_sso_start();
$GLOBALS['az_id_token'] = az_id_token(
	array(
		'nonce' => $s['nonce'],
		'sid'   => 'aztest-sid-1',
	)
);
$e                      = $sso->rueckruf(
	array(
		'code'  => 'X',
		'state' => $s['state'],
	),
	$s['state']
);
az_pruefen( is_array( $e ) && 'aztest-sid-1' === $e['sid'], 'Rückruf liefert die sid aus dem ID-Token' );

// WordPress → Microsoft.
unset( $_COOKIE[ Sso::COOKIE_SITZUNG ] );
az_pruefen( 'https://ziel.example.test/' === $sso->abmelde_weiterleitung( 'https://ziel.example.test/' ), 'Ohne SSO-Sitzung: Abmeldung wie gewohnt' );
$_COOKIE[ Sso::COOKIE_SITZUNG ] = '1';
$ziel                           = $sso->abmelde_weiterleitung( 'https://ziel.example.test/' );
wp_parse_str( (string) wp_parse_url( $ziel, PHP_URL_QUERY ), $p );
az_pruefen( str_starts_with( $ziel, 'https://login.microsoftonline.com/aztest-mandant/oauth2/v2.0/logout?' ) && Sso::abmelde_ziel() === ( $p['post_logout_redirect_uri'] ?? '' ), 'SSO-Sitzung: Weiterleitung zum Logout von Microsoft mit Rücksprung' );
az_pruefen( 'https://login.microsoftonline.com/x' === wp_validate_redirect( 'https://login.microsoftonline.com/x', '' ) && ! isset( $_COOKIE[ Sso::COOKIE_SITZUNG ] ), 'Microsoft als Weiterleitungsziel erlaubt, Cookie entfernt' );

// Microsoft → WordPress (Front-Channel): nur Sitzungen mit dieser sid enden.
$anna_id = az_wp_benutzer( 'anna' )->ID;
$mit_sid = static fn( array $info ): array => $info + array( Sso::SITZUNG_SID => 'aztest-sid-2' );
add_filter( 'attach_session_information', $mit_sid );
WP_Session_Tokens::get_instance( $anna_id )->create( time() + HOUR_IN_SECONDS );
remove_filter( 'attach_session_information', $mit_sid );
WP_Session_Tokens::get_instance( $anna_id )->create( time() + HOUR_IN_SECONDS );
Sso::sid_merken( $anna_id, 'aztest-sid-2' );
$vorher = count( WP_Session_Tokens::get_instance( $anna_id )->get_all() );
az_pruefen( 0 === $sso->frontchannel_abmelden( 'aztest-sid-2', 'https://boese.example.test/' ), 'Fremder Aussteller: nichts beendet' );
az_pruefen( 0 === $sso->frontchannel_abmelden( '' ), 'Ohne sid: nichts beendet' );
az_pruefen( 1 === $sso->frontchannel_abmelden( 'aztest-sid-2', 'https://login.microsoftonline.com/aztest-tid/v2.0' ), 'Front-Channel-Logout beendet die Sitzung mit der sid' );
$nachher = count( WP_Session_Tokens::get_instance( $anna_id )->get_all() );
az_pruefen( $nachher + 1 === $vorher && ! in_array( 'aztest-sid-2', get_user_meta( $anna_id, Sso::META_SID, false ), true ), 'Andere Sitzungen bleiben, sid entfernt' ); // phpcs:ignore WordPress.PHP.YodaConditions.NotYoda
az_pruefen( 0 === $sso->frontchannel_abmelden( 'aztest-sid-2' ), 'Zweiter Aufruf: nichts mehr zu beenden' );

for ( $i = 1; $i <= 25; $i++ ) {
	Sso::sid_merken( $anna_id, 'aztest-sid-x' . $i );
}
$sids = get_user_meta( $anna_id, Sso::META_SID, false );
az_pruefen( 20 === count( $sids ) && in_array( 'aztest-sid-x25', $sids, true ) && ! in_array( 'aztest-sid-x1', $sids, true ), 'Höchstens 20 sid je Benutzer, älteste fallen weg' );
az_pruefen( str_contains( Sso::abmelde_uri(), 'wp-login.php?action=azuresync_abmelden' ) && str_contains( Sso::abmelde_ziel(), 'loggedout=true' ), 'Front-Channel-URL und Rücksprung auf wp-login.php' );
