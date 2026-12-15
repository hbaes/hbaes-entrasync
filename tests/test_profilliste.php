<?php
/**
 * Block „Entra-Profilliste“ (Filter, Sortierung, Darstellung, Detailseite, Sichtbarkeit) und „Benutzer aus der Adresse“
 * im Block „Entra-Profil“.
 *
 * @package HbaesAzureSync
 */

use Hbaes\AzureSync\Profilblock;
use Hbaes\AzureSync\Profilfelder;
use Hbaes\AzureSync\Profilliste;
use Hbaes\AzureSync\Synchronisierung;

require __DIR__ . '/bootstrap.php';

az_pruefen( WP_Block_Type_Registry::get_instance()->is_registered( 'hbaes-azuresync/profilliste' ), 'Block Entra-Profilliste ist registriert' );

// Nur Testbenutzer anzeigen (die echte Site hat verknüpfte Benutzer).
add_filter(
	'hbaes_azuresync_profilliste_abfrage',
	static function ( array $abfrage ): array {
		$abfrage['search']         = 'aztest_*';
		$abfrage['search_columns'] = array( 'user_login' );
		return $abfrage;
	}
);

/**
 * Legt einen Testbenutzer an.
 *
 * @param string               $kurz      Kurzname.
 * @param string               $vorname   Vorname.
 * @param string               $nachname  Nachname.
 * @param array<string,string> $felder    Profilfelder.
 * @param string               $rolle     Rolle.
 * @param bool                 $verknuepft Mit Entra ID verknüpft.
 * @return int
 */
function az_listenbenutzer( string $kurz, string $vorname, string $nachname, array $felder, string $rolle = 'author', bool $verknuepft = true ): int {
	$id = wp_insert_user(
		array(
			'user_login'   => 'aztest_' . $kurz,
			'user_pass'    => wp_generate_password(),
			'user_email'   => 'aztest_' . $kurz . '@example.test',
			'first_name'   => $vorname,
			'last_name'    => $nachname,
			'display_name' => $vorname . ' ' . $nachname,
			'role'         => $rolle,
		)
	);
	if ( $verknuepft ) {
		update_user_meta( $id, Synchronisierung::META_OBJEKT_ID, 'aztest-' . $kurz );
	}
	foreach ( $felder as $feld => $wert ) {
		update_user_meta( $id, Profilfelder::meta_schluessel( $feld ), $wert );
	}
	return $id;
}

$anna  = az_listenbenutzer(
	'anna',
	'Anna',
	'Zeller',
	array(
		'abteilung' => 'AZTEST-Vorstand',
		'position'  => 'Kassenwartin <b>',
		'ort'       => 'Schweitenkirchen',
		'telefon'   => '+49 89 1',
	)
);
$bernd = az_listenbenutzer(
	'bernd',
	'Bernd',
	'Albrecht',
	array(
		'abteilung' => 'AZTEST-Jugend',
		'position'  => 'Trainer',
		'ort'       => 'Pfaffenhofen',
	),
	'editor'
);
$clara = az_listenbenutzer(
	'clara',
	'Clara',
	'Meier',
	array(
		'abteilung' => 'AZTEST-Vorstand',
		'position'  => 'Schriftführerin',
		'ort'       => 'Schweitenkirchen',
	)
);
$dora  = az_listenbenutzer( 'dora', 'Dora', 'Deaktiviert', array( 'abteilung' => 'AZTEST-Vorstand' ) );
update_user_meta( $dora, Synchronisierung::META_DEAKTIVIERT, 1 );
$emil = az_listenbenutzer( 'emil', 'Emil', 'Ohneentra', array( 'abteilung' => 'AZTEST-Vorstand' ), 'author', false );

/**
 * Namen in der Reihenfolge der Ausgabe.
 *
 * @param string $html Ausgabe.
 * @return string[]
 */
function az_namen( string $html ): array {
	preg_match_all( '#(Anna Zeller|Bernd Albrecht|Clara Meier|Dora Deaktiviert|Emil Ohneentra)#', $html, $m );
	return array_values( array_unique( $m[1] ) );
}

/**
 * Rendert die Liste.
 *
 * @param array<string, mixed> $attribute Attribute.
 * @return string
 */
function az_liste( array $attribute = array() ): string {
	return do_blocks( '<!-- wp:hbaes-azuresync/profilliste ' . wp_json_encode( (object) $attribute ) . ' /-->' );
}

// Standard: Tabelle, nach Nachname, nur verknüpfte und aktive Benutzer.
$html = az_liste();
az_pruefen( array( 'Bernd Albrecht', 'Clara Meier', 'Anna Zeller' ) === az_namen( $html ), 'Nach Nachname sortiert, ohne Deaktivierte und Unverknüpfte' );
az_pruefen( str_contains( $html, '<table class="hbaes-azuresync-profilliste-tabelle">' ) && str_contains( $html, '<th class="hbaes-azuresync-feld-position">Position</th>' ), 'Tabelle mit Spaltenköpfen' );
az_pruefen( str_contains( $html, 'Kassenwartin &lt;b&gt;' ) && ! str_contains( $html, 'Kassenwartin <b>' ), 'Werte escaped' );
az_pruefen( str_contains( $html, 'href="tel:+49891"' ), 'Telefon als tel:-Link' );
az_pruefen( str_contains( $html, 'class="hbaes-azuresync-profilliste-suche"' ) && ! str_contains( $html, '<select' ), 'Suchfeld standardmäßig an, keine Auswahllisten' );
az_pruefen( str_contains( $html, 'data-suche="anna zeller kassenwartin <b> aztest-vorstand schweitenkirchen"' ) === false && str_contains( $html, 'data-suche="anna zeller kassenwartin &lt;b&gt; aztest-vorstand schweitenkirchen"' ), 'Suchtext in Kleinbuchstaben, escaped' );
az_pruefen( ! str_contains( $html, 'profilliste-details' ), 'Ohne Detailseite kein Button' );

// Feste Filter.
az_pruefen( array( 'Clara Meier', 'Anna Zeller' ) === az_namen( az_liste( array( 'abteilungen' => array( 'AZTEST-Vorstand' ) ) ) ), 'Filter Abteilung' );
az_pruefen( array( 'Bernd Albrecht' ) === az_namen( az_liste( array( 'orte' => array( 'Pfaffenhofen' ) ) ) ), 'Filter Ort' );
az_pruefen( array( 'Bernd Albrecht' ) === az_namen( az_liste( array( 'rolle' => 'editor' ) ) ), 'Filter WordPress-Rolle' );
add_role( 'azure_aztestliste', 'Azure: AZTEST-Liste', array() );
get_userdata( $clara )->add_role( 'azure_aztestliste' );
az_pruefen( array( 'Clara Meier' ) === az_namen( az_liste( array( 'gruppe' => 'azure_aztestliste' ) ) ), 'Filter Entra-Gruppe (Azure-Rolle)' );
az_pruefen(
	array() === az_namen(
		az_liste(
			array(
				'gruppe' => 'azure_aztestliste',
				'rolle'  => 'editor',
			)
		)
	),
	'Rolle und Gruppe: beide müssen passen'
);
az_pruefen( str_contains( az_liste( array( 'abteilungen' => array( 'AZTEST-Gibtsnicht' ) ) ), 'Keine Einträge gefunden.' ), 'Ohne Treffer: Hinweis' );

// Sortierung und Anzahl.
az_pruefen( array( 'Bernd Albrecht', 'Clara Meier', 'Anna Zeller' ) === az_namen( az_liste( array( 'sortierung' => 'abteilung' ) ) ), 'Nach Abteilung, dann Nachname' );
az_pruefen( array( 'Anna Zeller', 'Bernd Albrecht', 'Clara Meier' ) === az_namen( az_liste( array( 'sortierung' => 'name' ) ) ), 'Nach Anzeigename' );
az_pruefen( array( 'Bernd Albrecht' ) === az_namen( az_liste( array( 'anzahl' => 1 ) ) ), 'Höchstens 1 Eintrag' );

// Auswahllisten für Besucher und Karten.
$html = az_liste(
	array(
		'darstellung' => 'karten',
		'suche'       => false,
		'auswahl'     => array( 'abteilung', 'ort' ),
		'spalten'     => array( 'name', 'abteilung' ),
	)
);
az_pruefen( str_contains( $html, '<ul class="hbaes-azuresync-profilliste-karten">' ) && 3 === substr_count( $html, '<li class="hbaes-azuresync-profilliste-eintrag"' ), 'Karten mit drei Einträgen' );
az_pruefen( ! str_contains( $html, 'profilliste-suche' ) && str_contains( $html, 'data-filter="abteilung"' ) && str_contains( $html, 'data-filter="ort"' ), 'Auswahllisten statt Suchfeld' );
az_pruefen( 1 === substr_count( $html, '<option value="AZTEST-Vorstand">' ) && str_contains( $html, '<option value="AZTEST-Jugend">' ), 'Auswahl enthält jeden Wert einmal' );
az_pruefen( str_contains( $html, 'data-abteilung="AZTEST-Jugend"' ) && str_contains( $html, 'data-ort="Pfaffenhofen"' ), 'Einträge tragen die Auswahlwerte' );
az_pruefen( str_contains( $html, '<span class="hbaes-azuresync-beschriftung">Abteilung: </span>' ), 'Karten mit Beschriftung' );

// Detailseite.
$seite = wp_insert_post(
	array(
		'post_title'   => 'AZTEST-Detail',
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_content' => '<!-- wp:hbaes-azuresync/profil {"ausAdresse":true} --><div class="wp-block-hbaes-azuresync-profil"><!-- wp:hbaes-azuresync/profilfeld {"feld":"name"} /--><!-- wp:hbaes-azuresync/profilfeld {"feld":"position"} /--></div><!-- /wp:hbaes-azuresync/profil -->',
	)
);
$html  = az_liste(
	array(
		'detailseite' => $seite,
		'detailText'  => 'Mehr',
	)
);
$url   = Profilliste::detail_url( $seite, $anna );
az_pruefen( str_contains( $url, Profilblock::PARAMETER . '=' . $anna ), 'Detail-Adresse mit ?profil=<ID>' );
az_pruefen( str_contains( $html, 'href="' . esc_url( $url ) . '">Mehr</a>' ) && str_contains( $html, '<a href="' . esc_url( $url ) . '">Anna Zeller</a>' ), 'Button und Name verlinken auf die Detailseite' );
az_pruefen( '' === Profilliste::detail_url( 999999999, $anna ), 'Unbekannte Detailseite: keine Adresse' );

// Profilblock mit „Benutzer aus der Adresse“.
$detail = static function ( $profil ) use ( $seite ): string {
	global $post;
	$post = get_post( $seite ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	if ( null === $profil ) {
		unset( $_GET[ Profilblock::PARAMETER ] );
	} else {
		$_GET[ Profilblock::PARAMETER ] = (string) $profil;
	}
	$html = do_blocks( $post->post_content );
	unset( $_GET[ Profilblock::PARAMETER ] );
	return $html;
};
$html   = $detail( $bernd );
az_pruefen( str_contains( $html, 'Bernd Albrecht' ) && str_contains( $html, 'Trainer' ), 'Detailseite zeigt den Benutzer aus ?profil=' );
az_pruefen( '' === trim( $detail( $emil ) ), 'Nicht verknüpfter Benutzer über die Adresse: keine Ausgabe' );
az_pruefen( '' === trim( $detail( $dora ) ), 'Deaktivierter Benutzer über die Adresse: keine Ausgabe' );
az_pruefen( '' === trim( $detail( 'abc' ) ), 'Ungültiger Parameter: keine Ausgabe' );
$ohne                           = do_blocks( '<!-- wp:hbaes-azuresync/profil {"benutzerId":' . $clara . '} --><div class="wp-block-hbaes-azuresync-profil"><!-- wp:hbaes-azuresync/profilfeld {"feld":"name"} /--></div><!-- /wp:hbaes-azuresync/profil -->' );
$_GET[ Profilblock::PARAMETER ] = (string) $bernd;
$ohne_param                     = do_blocks( '<!-- wp:hbaes-azuresync/profil {"benutzerId":' . $clara . '} --><div class="wp-block-hbaes-azuresync-profil"><!-- wp:hbaes-azuresync/profilfeld {"feld":"name"} /--></div><!-- /wp:hbaes-azuresync/profil -->' );
unset( $_GET[ Profilblock::PARAMETER ] );
az_pruefen( str_contains( $ohne, 'Clara Meier' ) && str_contains( $ohne_param, 'Clara Meier' ) && ! str_contains( $ohne_param, 'Bernd' ), 'Ohne Option wird ?profil= ignoriert' );

// Sichtbarkeit.
wp_set_current_user( 0 );
az_pruefen( '' === trim( az_liste( array( 'sichtbarkeit' => 'angemeldet' ) ) ), 'Liste „nur angemeldete“: Gäste sehen nichts' );
az_pruefen( '' !== trim( az_liste() ), 'Liste „alle“: Gäste sehen sie' );
az_pruefen( '' === trim( do_blocks( '<!-- wp:hbaes-azuresync/profil {"benutzerId":' . $clara . ',"sichtbarkeit":"angemeldet"} --><div class="wp-block-hbaes-azuresync-profil"><!-- wp:hbaes-azuresync/profilfeld {"feld":"name"} /--></div><!-- /wp:hbaes-azuresync/profil -->' ) ), 'Profil „nur angemeldete“: Gäste sehen nichts' );
wp_set_current_user( $anna );
az_pruefen( 3 === count( az_namen( az_liste( array( 'sichtbarkeit' => 'angemeldet' ) ) ) ), 'Angemeldet: Liste sichtbar' );
wp_set_current_user( 0 );

// Filterwerte für den Editor.
$werte = Profilliste::filterwerte();
az_pruefen( in_array( 'AZTEST-Vorstand', $werte['abteilungen'], true ) && in_array( 'Pfaffenhofen', $werte['orte'], true ) && in_array( 'Trainer', $werte['positionen'], true ), 'Filterwerte: Abteilungen, Orte, Positionen' );
az_pruefen( in_array( 'editor', wp_list_pluck( $werte['rollen'], 'value' ), true ) && ! in_array( 'azure_aztestliste', wp_list_pluck( $werte['rollen'], 'value' ), true ), 'Filterwerte: Rollen ohne Azure-Rollen' );
az_pruefen( in_array( 'azure_aztestliste', wp_list_pluck( $werte['gruppen'], 'value' ), true ), 'Filterwerte: Azure-Rollen als Gruppen' );
$anfrage = new WP_REST_Request( 'GET', '/hbaes-azuresync/v1/filterwerte' );
az_pruefen( in_array( rest_do_request( $anfrage )->get_status(), array( 401, 403 ), true ), 'REST-Filterwerte ohne Anmeldung abgelehnt' );

wp_delete_post( $seite, true );
remove_role( 'azure_aztestliste' );
