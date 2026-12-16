<?php
/**
 * Entsperr-Skript für Benutzer, die die Deinstallation gesperrt hat (werkzeuge/entsperren.php).
 *
 * Der Zustand nach der Deinstallation wird an Testbenutzern nachgebaut, deaktivierte_sperren() läuft hier nicht.
 *
 * @package HbaesAzureSync
 */

use Hbaes\AzureSync\Synchronisierung;

require __DIR__ . '/bootstrap.php';

define( 'HBAES_AZURESYNC_ENTSPERREN_NUR_LADEN', true );
require dirname( __DIR__ ) . '/werkzeuge/entsperren.php';

/**
 * Legt einen Testbenutzer im Zustand „nach der Deinstallation gesperrt“ an.
 *
 * @param string $kurz   Kurzname.
 * @param array  $rollen Gemerkte Rollen.
 * @return WP_User
 */
function az_gesperrt_anlegen( string $kurz, array $rollen ): WP_User {
	$email = 'aztest_' . $kurz . '@example.test';
	$id    = wp_insert_user(
		array(
			'user_login' => 'aztest_' . $kurz,
			'user_email' => $email,
			'user_pass'  => wp_generate_password( 32 ),
			'role'       => '',
		)
	);
	wp_update_user(
		array(
			'ID'         => $id,
			'user_email' => Synchronisierung::gesperrte_email( $id ),
		)
	);
	update_user_meta( $id, Synchronisierung::META_GESPERRT_OBJEKT_ID, 'aztest-' . $kurz );
	update_user_meta( $id, Synchronisierung::META_GESPERRT_EMAIL, $email );
	update_user_meta( $id, Synchronisierung::META_GESPERRT_ROLLEN, $rollen );
	update_user_meta( $id, Synchronisierung::META_GESPERRT_SEIT, time() - DAY_IN_SECONDS );
	clean_user_cache( $id );
	return new WP_User( $id );
}

$az_plugin_metas = array(
	'objekt_id' => Synchronisierung::META_GESPERRT_OBJEKT_ID,
	'email'     => Synchronisierung::META_GESPERRT_EMAIL,
	'rollen'    => Synchronisierung::META_GESPERRT_ROLLEN,
	'seit'      => Synchronisierung::META_GESPERRT_SEIT,
);
az_pruefen( HBAES_AZURESYNC_ENTSPERREN_METAS === $az_plugin_metas, 'Skript nutzt dieselben Meta-Schlüssel wie das Plugin' );
az_pruefen( hbaes_azuresync_entsperren_ist_sperradresse( Synchronisierung::gesperrte_email( 42 ) ) && ! hbaes_azuresync_entsperren_ist_sperradresse( 'max@example.test' ), 'Sperradresse wird erkannt' );

$tom = az_gesperrt_anlegen( 'ent_tom', array( 'editor', 'azure_aztestgruppe', 'administrator', 'gibtesnicht' ) );
$ida = az_gesperrt_anlegen( 'ent_ida', array() );
az_pruefen( isset( hbaes_azuresync_entsperren_gesperrte()[ $tom->ID ], hbaes_azuresync_entsperren_gesperrte()[ $ida->ID ] ), 'Gesperrte Testbenutzer werden gefunden' );
az_pruefen( array( 'editor' ) === hbaes_azuresync_entsperren_rollen( $tom ), 'Rollen: nur vorhandene, ohne Azure-Rollen und Administrator' );
$standard = (string) get_option( 'default_role', 'subscriber' );
az_pruefen( array( 'administrator' === $standard ? 'subscriber' : $standard ) === hbaes_azuresync_entsperren_rollen( $ida ), 'Ohne gemerkte Rollen: Standardrolle der Site' );

// Probelauf ändert nichts.
az_pruefen( true === hbaes_azuresync_entsperren_benutzer( $tom, false, true ) && hbaes_azuresync_entsperren_ist_sperradresse( get_userdata( $tom->ID )->user_email ), 'Probelauf: nichts geändert' );

// Entsperren ohne Mail.
$mails = array();
add_filter(
	'pre_wp_mail',
	static function ( $wert, $atts ) use ( &$mails ) {
		$mails[] = $atts['to'];
		return $wert;
	},
	4,
	2
);
$ergebnis = hbaes_azuresync_entsperren_benutzer( $tom );
clean_user_cache( $tom->ID );
$tom = get_userdata( $tom->ID );
az_pruefen( true === $ergebnis && 'aztest_ent_tom@example.test' === $tom->user_email, 'Ursprüngliche E-Mail-Adresse zurück' );
az_pruefen( array( 'editor' ) === array_values( $tom->roles ), 'Gemerkte Rolle zurück' );
az_pruefen( '' === (string) get_user_meta( $tom->ID, Synchronisierung::META_GESPERRT_OBJEKT_ID, true ) && '' === (string) get_user_meta( $tom->ID, Synchronisierung::META_GESPERRT_EMAIL, true ), 'Spur gelöscht' );
az_pruefen( array() === $mails, 'Ohne mail: keine Mail' );
az_pruefen( ! isset( hbaes_azuresync_entsperren_gesperrte()[ $tom->ID ] ), 'Entsperrter Benutzer gilt nicht mehr als gesperrt' );

// Entsperren mit Mail „Passwort zurücksetzen“.
$ergebnis = hbaes_azuresync_entsperren_benutzer( $ida, true );
az_pruefen( true === $ergebnis && in_array( 'aztest_ent_ida@example.test', $mails, true ), 'Mit mail: Mail „Passwort zurücksetzen“ an die ursprüngliche Adresse' );

// Ursprüngliche Adresse inzwischen vergeben: bleibt gesperrt.
$ute      = az_gesperrt_anlegen( 'ent_ute', array( 'author' ) );
$neuer    = wp_insert_user(
	array(
		'user_login' => 'aztest_ent_neu',
		'user_email' => 'aztest_ent_ute@example.test',
		'user_pass'  => wp_generate_password( 32 ),
	)
);
$ergebnis = hbaes_azuresync_entsperren_benutzer( $ute );
az_pruefen( is_string( $ergebnis ) && str_contains( $ergebnis, 'anderen Benutzer' ) && hbaes_azuresync_entsperren_ist_sperradresse( get_userdata( $ute->ID )->user_email ), 'Adresse vergeben: Benutzer bleibt gesperrt, mit Grund' );
az_pruefen( '' !== (string) get_user_meta( $ute->ID, Synchronisierung::META_GESPERRT_OBJEKT_ID, true ), 'Adresse vergeben: Spur bleibt' );
