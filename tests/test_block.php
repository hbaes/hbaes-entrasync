<?php
/**
 * Gutenberg-Block „Entra-Profil“ mit Unterblöcken je Profilfeld (Ausgabe über render.php).
 *
 * @package HbaesAzureSync
 */

use Hbaes\AzureSync\Profilfelder;
use Hbaes\AzureSync\Synchronisierung;

require __DIR__ . '/bootstrap.php';

$registry = WP_Block_Type_Registry::get_instance();
az_pruefen( $registry->is_registered( 'hbaes-azuresync/profil' ) && $registry->is_registered( 'hbaes-azuresync/profilfeld' ), 'Beide Blöcke sind registriert' );
$feld_typ = $registry->get_registered( 'hbaes-azuresync/profilfeld' );
az_pruefen( array( 'hbaes-azuresync/profil' ) === $feld_typ->parent, 'Profilfeld nur innerhalb von Entra-Profil' );
az_pruefen( in_array( 'hbaes-azuresync/benutzerId', $feld_typ->uses_context, true ), 'Profilfeld nutzt den Kontext benutzerId' );
$profil_typ = $registry->get_registered( 'hbaes-azuresync/profil' );
az_pruefen( ! empty( $profil_typ->editor_script_handles ) && wp_script_is( $profil_typ->editor_script_handles[0], 'registered' ), 'Editor-Skript ist registriert' );

/**
 * Legt einen verknüpften Testbenutzer mit Profilfeldern an.
 *
 * @param string               $kurz   Kurzname.
 * @param array<string,string> $felder Profilfelder.
 * @return int Benutzer-ID.
 */
function az_profil( string $kurz, array $felder ): int {
	$id = wp_insert_user(
		array(
			'user_login'   => 'aztest_' . $kurz,
			'user_pass'    => wp_generate_password(),
			'user_email'   => 'aztest_' . $kurz . '@example.test',
			'display_name' => ucfirst( $kurz ) . ' Test',
			'role'         => 'author',
		)
	);
	update_user_meta( $id, Synchronisierung::META_OBJEKT_ID, 'aztest-' . $kurz );
	foreach ( $felder as $feld => $wert ) {
		update_user_meta( $id, Profilfelder::meta_schluessel( $feld ), $wert );
	}
	return $id;
}

$anna_id = az_profil(
	'anna',
	array(
		'position'     => 'Kassenwartin',
		'telefon'      => '+49 89 123, +49 89 456',
		'mobiltelefon' => '0170 1234567',
		'strasse'      => 'Hauptstraße 1',
		'plz'          => '85301',
		'ort'          => 'Schweitenkirchen',
		'land'         => 'Deutschland',
		'manager_name' => 'Bernd <Boss>',
	)
);
$ben_id  = az_profil( 'ben', array( 'position' => 'Trainer' ) );

$beitrag_id               = wp_insert_post(
	array(
		'post_title'  => 'AZTEST-Block',
		'post_status' => 'draft',
		'post_author' => $anna_id,
	)
);
$GLOBALS['az_beitrag_id'] = $beitrag_id;

/**
 * Rendert den Elternblock mit Unterblöcken im Kontext des Testbeitrags.
 *
 * @param array<int, array<string, mixed>> $felder     Attribute je Unterblock.
 * @param int                              $benutzer_id Gewählter Benutzer (0 = Autor).
 * @return string
 */
function az_block( array $felder, int $benutzer_id = 0 ): string {
	global $post;
	$post  = get_post( $GLOBALS['az_beitrag_id'] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	$innen = '';
	foreach ( $felder as $attribute ) {
		$innen .= '<!-- wp:hbaes-azuresync/profilfeld ' . wp_json_encode( $attribute ) . ' /-->';
	}
	$aussen = $benutzer_id ? ' ' . wp_json_encode( array( 'benutzerId' => $benutzer_id ) ) : '';
	return do_blocks( '<!-- wp:hbaes-azuresync/profil' . $aussen . ' --><div class="wp-block-hbaes-azuresync-profil">' . $innen . '</div><!-- /wp:hbaes-azuresync/profil -->' );
}

// Autor des Beitrags.
$html = az_block(
	array(
		array( 'feld' => 'name' ),
		array(
			'feld'         => 'position',
			'beschriftung' => true,
		),
		array( 'feld' => 'telefon' ),
		array(
			'feld'      => 'mobiltelefon',
			'verlinken' => false,
		),
		array( 'feld' => 'adresse' ),
		array( 'feld' => 'manager' ),
		array( 'feld' => 'abteilung' ),
		array(
			'feld'    => 'foto',
			'groesse' => 64,
		),
	)
);
az_pruefen( str_contains( $html, 'class="wp-block-hbaes-azuresync-profil' ), 'Elternblock gibt den Wrapper aus' );
az_pruefen( str_contains( $html, 'Anna Test' ), 'Ohne Auswahl: Profil des Beitragsautors (Name)' );
az_pruefen( (bool) preg_match( '#<span class="hbaes-azuresync-beschriftung">Position: </span>Kassenwartin#', $html ), 'Position mit Beschriftung' );
az_pruefen( str_contains( $html, '<a href="tel:+4989123">+49 89 123</a>, <a href="tel:+4989456">+49 89 456</a>' ), 'Telefon: mehrere Nummern als tel:-Links' );
az_pruefen( str_contains( $html, '0170 1234567' ) && ! str_contains( $html, 'tel:01701234567' ), 'Mobiltelefon ohne Link (verlinken aus)' );
az_pruefen( str_contains( $html, 'Hauptstraße 1<br>85301 Schweitenkirchen<br>Deutschland' ), 'Adresse zeilenweise' );
az_pruefen( str_contains( $html, 'Bernd &lt;Boss&gt;' ) && ! str_contains( $html, '<Boss>' ), 'Manager escaped' );
az_pruefen( ! str_contains( $html, 'hbaes-azuresync-feld-abteilung' ), 'Leere Abteilung gibt nichts aus' );
az_pruefen( (bool) preg_match( '#hbaes-azuresync-feld-foto[^>]*>\s*<img[^>]+(width|height)=.64.#', $html ), 'Foto als Avatar mit 64 Pixeln' );

// E-Mail (user_email): mailto:-Link, gegen Adresssammler kodiert, wahlweise ohne Link.
$html = az_block(
	array(
		array(
			'feld'         => 'email',
			'beschriftung' => true,
		),
	)
);
$text = html_entity_decode( $html, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
az_pruefen( str_contains( $text, '<a href="mailto:aztest_anna@example.test">aztest_anna@example.test</a>' ) && str_contains( $text, 'E-Mail: ' ), 'E-Mail als mailto:-Link mit Beschriftung' );
az_pruefen( ! str_contains( $html, 'aztest_anna@example.test' ), 'E-Mail im HTML kodiert (antispambot)' );
$text = html_entity_decode(
	az_block(
		array(
			array(
				'feld'      => 'email',
				'verlinken' => false,
			),
		)
	),
	ENT_QUOTES | ENT_HTML5,
	'UTF-8'
);
az_pruefen( str_contains( $text, 'aztest_anna@example.test' ) && ! str_contains( $text, 'mailto:' ), 'E-Mail ohne Link (verlinken aus)' );
wp_update_user(
	array(
		'ID'         => $ben_id,
		'user_email' => Synchronisierung::gesperrte_email( $ben_id ),
	)
);
az_pruefen( ! str_contains( az_block( array( array( 'feld' => 'email' ) ), $ben_id ), 'hbaes-azuresync-feld-email' ), 'Sperradresse (…@azuresync.invalid) wird nicht ausgegeben' );
wp_update_user(
	array(
		'ID'         => $ben_id,
		'user_email' => 'aztest_ben@example.test',
	)
);

// Mehrere Abteilungen (kommagetrennt) einheitlich verbunden.
update_user_meta( $anna_id, Profilfelder::meta_schluessel( 'abteilung' ), 'Vorstand,Jugend ,  , Vorstand' );
az_pruefen( str_contains( az_block( array( array( 'feld' => 'abteilung' ) ) ), '>Vorstand, Jugend</div>' ), 'Abteilungen getrimmt, ohne Leere und Duplikate' );
az_pruefen(
	str_contains(
		az_block(
			array(
				array(
					'feld'     => 'abteilung',
					'alsListe' => true,
				),
			)
		),
		'<ul class="hbaes-azuresync-abteilungen"><li>Vorstand</li><li>Jugend</li></ul>'
	),
	'Abteilungen wahlweise als Liste'
);
update_user_meta( $anna_id, Profilfelder::meta_schluessel( 'abteilung' ), 'Vorstand <b>' );
$html = az_block(
	array(
		array(
			'feld'     => 'abteilung',
			'alsListe' => true,
		),
	)
);
az_pruefen( str_contains( $html, '>Vorstand &lt;b&gt;</div>' ) && ! str_contains( $html, '<ul' ), 'Eine Abteilung bleibt Text (escaped), auch mit Liste' );
update_user_meta( $anna_id, Profilfelder::meta_schluessel( 'abteilung' ), 'Vorstand,Jugend ,  , Vorstand' );
az_pruefen( array( 'Vorstand', 'Jugend' ) === Profilfelder::werte_liste( $anna_id, 'abteilung' ) && array( 'A, B' ) === Profilfelder::teilen( 'A, B', 'position' ), 'werte_liste() teilt nur Mehrfachfelder' );
delete_user_meta( $anna_id, Profilfelder::meta_schluessel( 'abteilung' ) );

// Gewählter Benutzer.
$html = az_block( array( array( 'feld' => 'name' ), array( 'feld' => 'position' ) ), $ben_id );
az_pruefen( str_contains( $html, 'Ben Test' ) && str_contains( $html, 'Trainer' ) && ! str_contains( $html, 'Anna' ), 'Gewählter Benutzer Ben statt Autor' );

// Vorschau im Editor über die REST-Route (nur mit edit_posts).
$rest = static function ( array $parameter ): WP_REST_Response {
	$anfrage = new WP_REST_Request( 'GET', '/hbaes-azuresync/v1/profil' );
	$anfrage->set_query_params( $parameter );
	return rest_do_request( $anfrage );
};
wp_set_current_user( 0 );
az_pruefen( in_array( $rest( array( 'benutzer' => $anna_id ) )->get_status(), array( 401, 403 ), true ), 'REST-Vorschau ohne Anmeldung abgelehnt' );
$abo_id = wp_insert_user(
	array(
		'user_login' => 'aztest_abo',
		'user_pass'  => wp_generate_password(),
		'user_email' => 'aztest_abo@example.test',
		'role'       => 'subscriber',
	)
);
wp_set_current_user( $abo_id );
az_pruefen( 403 === $rest( array( 'benutzer' => $anna_id ) )->get_status(), 'REST-Vorschau ohne edit_posts abgelehnt' );
wp_set_current_user( $ben_id ); // Autor (edit_posts), darf Annas Beitrag aber nicht bearbeiten.
$daten = $rest( array( 'benutzer' => $anna_id ) )->get_data();
az_pruefen( true === $daten['gefunden'] && 'Kassenwartin' === $daten['felder']['position'] && str_contains( $daten['felder']['telefon'], 'tel:+4989123' ), 'REST-Vorschau: Felder wie im Frontend' );
az_pruefen( 'Bernd &lt;Boss&gt;' === $daten['felder']['manager'] && '' === $daten['felder']['abteilung'] && '' !== $daten['foto'], 'REST-Vorschau: escaped, leere Felder leer, Foto-URL' );
az_pruefen( str_contains( html_entity_decode( $daten['felder']['email'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ), 'mailto:aztest_anna@example.test' ), 'REST-Vorschau: E-Mail' );
az_pruefen( false === $rest( array( 'beitrag' => $beitrag_id ) )->get_data()['gefunden'], 'REST-Vorschau: Autor fremder Beiträge nur mit edit_post' );
wp_set_current_user( $anna_id );
az_pruefen( 'Anna Test' === $rest( array( 'beitrag' => $beitrag_id ) )->get_data()['felder']['name'], 'REST-Vorschau: ohne Benutzer der Autor des eigenen Beitrags' );
wp_set_current_user( 0 );

// Deaktivierte Benutzer werden nie angezeigt.
update_user_meta( $anna_id, Synchronisierung::META_DEAKTIVIERT, 1 );
az_pruefen( false === \Hbaes\AzureSync\Profilblock::vorschau( \Hbaes\AzureSync\Profilblock::benutzer( $anna_id, array() ) )['gefunden'], 'REST-Vorschau: deaktivierte Benutzer nicht gefunden' );
$html = az_block( array( array( 'feld' => 'name' ), array( 'feld' => 'position' ) ) );
az_pruefen( '' === trim( $html ), 'Deaktivierte Anna: keine Ausgabe' );

// Unbekannter Benutzer.
$html = az_block( array( array( 'feld' => 'name' ) ), 999999999 );
az_pruefen( '' === trim( $html ), 'Unbekannter Benutzer: keine Ausgabe' );

wp_delete_post( $beitrag_id, true );
