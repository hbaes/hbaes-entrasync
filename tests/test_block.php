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

// Gewählter Benutzer.
$html = az_block( array( array( 'feld' => 'name' ), array( 'feld' => 'position' ) ), $ben_id );
az_pruefen( str_contains( $html, 'Ben Test' ) && str_contains( $html, 'Trainer' ) && ! str_contains( $html, 'Anna' ), 'Gewählter Benutzer Ben statt Autor' );

// Deaktivierte Benutzer werden nie angezeigt.
update_user_meta( $anna_id, Synchronisierung::META_DEAKTIVIERT, 1 );
$html = az_block( array( array( 'feld' => 'name' ), array( 'feld' => 'position' ) ) );
az_pruefen( '' === trim( $html ), 'Deaktivierte Anna: keine Ausgabe' );

// Unbekannter Benutzer.
$html = az_block( array( array( 'feld' => 'name' ) ), 999999999 );
az_pruefen( '' === trim( $html ), 'Unbekannter Benutzer: keine Ausgabe' );

wp_delete_post( $beitrag_id, true );
