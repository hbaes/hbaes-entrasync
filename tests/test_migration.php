<?php
/**
 * Migration der Daten aus Version 1.x (Präfix hbaes_azuresync_, Rollen azure_…).
 *
 * Die echte Migration ist auf dieser Site schon gelaufen. Der Test legt alte Daten nur für Testbenutzer, eine Testrolle,
 * eine Testoption, einen Test-Cron, einen Testentwurf und eine alte Testtabelle an und ruft ausfuehren() direkt auf.
 *
 * @package HbaesEntraSync
 */

use Hbaes\EntraSync\Migration;
use Hbaes\EntraSync\Plugin;
use Hbaes\EntraSync\Profilfoto;
use Hbaes\EntraSync\Synchronisierung;

require __DIR__ . '/bootstrap.php';

global $wpdb;
$migration = Plugin::instanz()->migration;
$alt_rolle = 'azure_aztestmig';
$neu_rolle = 'entra_aztestmig';
$alt_cron  = 'hbaes_azuresync_aztest_cron';
$neu_cron  = 'hbaes_entrasync_aztest_cron';
$alt_tab   = $wpdb->prefix . 'hbaes_azuresync_protokoll';
$neu_tab   = Plugin::instanz()->protokoll->tabelle();

// --- Alte Daten anlegen ----------------------------------------------------------------------------------------------
add_role( $alt_rolle, 'Azure: Testgruppe Migration', array() );
$id = wp_insert_user(
	array(
		'user_login' => 'aztest_mig',
		'user_email' => 'aztest_mig@example.test',
		'user_pass'  => wp_generate_password( 32 ),
		'role'       => 'author',
	)
);
( new WP_User( $id ) )->add_role( $alt_rolle );
update_user_meta( $id, 'hbaes_azuresync_objekt_id', 'aztest-mig' );
update_user_meta( $id, 'hbaes_azuresync_foto', 'hbaes-azuresync/fotos/' . $id . '-abc.jpg' );
update_user_meta( $id, 'hbaes_azuresync_vorherige_rollen', array( $alt_rolle, 'editor' ) );
update_user_meta(
	$id,
	'session_tokens',
	array(
		'aztest' => array(
			'expiration'          => time() + HOUR_IN_SECONDS,
			'hbaes_azuresync_sid' => 'aztest-sid',
		),
	)
);

$gesperrt = wp_insert_user(
	array(
		'user_login' => 'aztest_migsperre',
		'user_email' => 'aztest_migsperre@example.test',
		'user_pass'  => wp_generate_password( 32 ),
		'role'       => '',
	)
);
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->update( $wpdb->users, array( 'user_email' => 'deaktiviert-' . $gesperrt . '@azuresync.invalid' ), array( 'ID' => $gesperrt ) );

update_option( 'hbaes_azuresync_aztest', array( 'wert' => 42 ), false );
set_transient( 'hbaes_azuresync_aztest_tr', 1, HOUR_IN_SECONDS );
$cron_zeit = time() + 3 * HOUR_IN_SECONDS;
wp_schedule_single_event( $cron_zeit, $alt_cron, array( 42 ) );

$beitrag = wp_insert_post(
	array(
		'post_title'   => 'aztest Migration',
		'post_status'  => 'draft',
		'post_content' => '<!-- wp:hbaes-azuresync/profil {"benutzerId":1} --><div class="wp-block-hbaes-azuresync-profil"></div><!-- /wp:hbaes-azuresync/profil -->',
	)
);

// Alte Tabelle mit einem Eintrag. Die neue Tabelle hat schon Einträge: Die alte muss stehen bleiben.
// phpcs:disable WordPress.DB.DirectDatabaseQuery
$wpdb->query( $wpdb->prepare( 'CREATE TABLE %i (id INT NOT NULL AUTO_INCREMENT, zeitpunkt DATETIME NOT NULL, ausloeser VARCHAR(20) NOT NULL DEFAULT \'\', meldung TEXT NULL, PRIMARY KEY  (id))', $alt_tab ) );
$wpdb->insert(
	$alt_tab,
	array(
		'zeitpunkt' => '2001-01-01 00:00:00',
		'ausloeser' => 'test',
		'meldung'   => 'aztest_migration',
	)
);
$neu_vorher = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $neu_tab ) );
// phpcs:enable

// --- Migration -------------------------------------------------------------------------------------------------------
$ergebnis = $migration->ausfuehren();
clean_user_cache( $id );
clean_user_cache( $gesperrt );
wp_cache_flush();

$benutzer = get_userdata( $id );
az_pruefen( 'aztest-mig' === get_user_meta( $id, Synchronisierung::META_OBJEKT_ID, true ) && '' === get_user_meta( $id, 'hbaes_azuresync_objekt_id', true ), 'Meta-Schlüssel umbenannt' );
az_pruefen( get_user_meta( $id, Profilfoto::META_DATEI, true ) === 'hbaes-entrasync/fotos/' . $id . '-abc.jpg', 'Fotopfad angepasst' );
az_pruefen( array( $neu_rolle, 'editor' ) === get_user_meta( $id, Synchronisierung::META_ROLLEN, true ), 'Gemerkte Rollen angepasst (serialisiert lesbar)' );
az_pruefen( in_array( $neu_rolle, $benutzer->roles, true ) && ! in_array( $alt_rolle, $benutzer->roles, true ) && in_array( 'author', $benutzer->roles, true ), 'Rollenzuweisung umgehängt, andere Rollen bleiben' );
$rolle = get_role( $neu_rolle );
az_pruefen( null !== $rolle && null === get_role( $alt_rolle ), 'Rolle umbenannt' );
az_pruefen( 'Entra: Testgruppe Migration' === ( wp_roles()->get_names()[ $neu_rolle ] ?? '' ), 'Rollenname „Entra: …“' );
$tokens = get_user_meta( $id, 'session_tokens', true );
az_pruefen( 'aztest-sid' === ( $tokens['aztest']['hbaes_entrasync_sid'] ?? '' ), 'sid in der Sitzung umbenannt' );
az_pruefen( Synchronisierung::gesperrte_email( $gesperrt ) === get_userdata( $gesperrt )->user_email, 'Sperradresse auf @entrasync.invalid umgestellt' );
az_pruefen( array( 'wert' => 42 ) === get_option( 'hbaes_entrasync_aztest' ) && false === get_option( 'hbaes_azuresync_aztest' ), 'Option umbenannt' );
az_pruefen( false === get_transient( 'hbaes_azuresync_aztest_tr' ) && false === get_transient( 'hbaes_entrasync_aztest_tr' ), 'Transient gelöscht' );
az_pruefen( wp_next_scheduled( $neu_cron, array( 42 ) ) === $cron_zeit && false === wp_next_scheduled( $alt_cron, array( 42 ) ), 'Cron mit Zeitpunkt und Argumenten umgehängt' );
$inhalt = get_post_field( 'post_content', $beitrag, 'raw' );
az_pruefen( str_contains( $inhalt, '<!-- wp:hbaes-entrasync/profil' ) && str_contains( $inhalt, 'wp-block-hbaes-entrasync-profil' ) && ! str_contains( $inhalt, 'azuresync' ), 'Block-Markup umbenannt' );
// phpcs:disable WordPress.DB.DirectDatabaseQuery
az_pruefen( $alt_tab === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $alt_tab ) ) ) && $neu_vorher === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $neu_tab ) ), 'Neue Tabelle mit Einträgen: alte bleibt, nichts kopiert' );
// phpcs:enable
az_pruefen( false === $ergebnis['fertig'], 'Dann nicht fertig (erneuter Versuch beim nächsten Laden)' );

// Ohne alte Daten ändert ein zweiter Lauf nichts.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $alt_tab ) );
$zweiter = $migration->ausfuehren();
az_pruefen( true === $zweiter['fertig'] && 0 === array_sum( array_diff_key( $zweiter, array( 'fertig' => 1 ) ) ), 'Zweiter Lauf: nichts zu tun, fertig' );
az_pruefen( '' !== (string) get_option( Migration::OPTION ), 'Merker gesetzt' );

// Noch aktive Version 1.x: wird still deaktiviert, die Migration wartet bei plugins_loaded auf den nächsten Aufruf.
$aktive = get_option( 'active_plugins' );
delete_option( Migration::OPTION );
update_option( 'active_plugins', array_merge( (array) $aktive, array( Migration::ALT_PLUGIN ) ) );
az_pruefen( $migration->alte_version_aktiv(), '1.x als aktiv erkannt' );
$migration->bei_bedarf();
az_pruefen( ! $migration->alte_version_aktiv() && ! in_array( Migration::ALT_PLUGIN, (array) get_option( 'active_plugins' ), true ), '1.x deaktiviert' );
az_pruefen( false === get_option( Migration::OPTION ), 'plugins_loaded: Migration erst im nächsten Aufruf' );
az_pruefen( (array) get_option( 'active_plugins' ) === (array) $aktive, 'Andere aktive Plugins unverändert' );
ob_start();
$migration->hinweis();
az_pruefen( '' === ob_get_clean(), 'Hinweis nur für Benutzer mit activate_plugins' );
$vorher_benutzer = get_current_user_id();
$admins          = get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
		'fields' => 'ID',
	)
);
wp_set_current_user( (int) $admins[0] );
ob_start();
$migration->hinweis();
az_pruefen( str_contains( (string) ob_get_clean(), 'hbaes-azuresync' ), 'Hinweis für Administratoren' );
ob_start();
$migration->hinweis();
az_pruefen( '' === ob_get_clean() && false === get_option( Migration::OPTION_HINWEIS ), 'Hinweis nur einmal' );
wp_set_current_user( $vorher_benutzer );
$migration->bei_bedarf();
az_pruefen( '' !== (string) get_option( Migration::OPTION ), 'Nächster Aufruf: Migration gelaufen' );
// Bei der Aktivierung (sofort): deaktivieren und gleich migrieren.
delete_option( Migration::OPTION );
update_option( 'active_plugins', array_merge( (array) $aktive, array( Migration::ALT_PLUGIN ) ) );
$migration->bei_bedarf( true );
az_pruefen( ! $migration->alte_version_aktiv() && '' !== (string) get_option( Migration::OPTION ), 'Aktivierung: 1.x deaktiviert und sofort migriert' );
delete_option( Migration::OPTION_HINWEIS );
update_option( 'active_plugins', $aktive );

// --- Aufräumen (Benutzer und entra_aztest…-Rollen entfernt das Sicherheitsnetz) ---------------------------------------
wp_delete_post( $beitrag, true );
delete_option( 'hbaes_entrasync_aztest' );
wp_unschedule_hook( $neu_cron );
remove_role( $neu_rolle );
