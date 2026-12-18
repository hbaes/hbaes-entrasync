<?php
/**
 * Block „Entra-Profilliste“ (Filter, Sortierung, Darstellung, Detailseite, Sichtbarkeit) und „Benutzer aus der Adresse“
 * im Block „Entra-Profil“.
 *
 * @package HbaesEntraSync
 */

use Hbaes\EntraSync\Profilblock;
use Hbaes\EntraSync\Profilfelder;
use Hbaes\EntraSync\Profilliste;
use Hbaes\EntraSync\Rollenschutz;
use Hbaes\EntraSync\Synchronisierung;

require __DIR__ . '/bootstrap.php';

az_pruefen( WP_Block_Type_Registry::get_instance()->is_registered( 'hbaes-entrasync/profilliste' ), 'Block Entra-Profilliste ist registriert' );

// Nur Testbenutzer anzeigen (die echte Site hat verknüpfte Benutzer).
add_filter(
	'hbaes_entrasync_profilliste_abfrage',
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
	Profilliste::nummer_zuruecksetzen();
	return do_blocks( '<!-- wp:hbaes-entrasync/profilliste ' . wp_json_encode( (object) $attribute ) . ' /-->' );
}

// Standard: Tabelle, nach Nachname, nur verknüpfte und aktive Benutzer.
$html = az_liste();
az_pruefen( array( 'Bernd Albrecht', 'Clara Meier', 'Anna Zeller' ) === az_namen( $html ), 'Nach Nachname sortiert, ohne Deaktivierte und Unverknüpfte' );
az_pruefen( str_contains( $html, '<table class="hbaes-entrasync-profilliste-tabelle">' ) && str_contains( $html, '<th class="hbaes-entrasync-feld-position">Position</th>' ), 'Tabelle mit Spaltenköpfen' );
az_pruefen( str_contains( $html, 'Kassenwartin &lt;b&gt;' ) && ! str_contains( $html, 'Kassenwartin <b>' ), 'Werte escaped' );
az_pruefen( str_contains( $html, 'href="tel:+49891"' ), 'Telefon als tel:-Link' );
az_pruefen( str_contains( $html, 'class="hbaes-entrasync-profilliste-suche"' ) && ! str_contains( $html, '<select' ), 'Suchfeld standardmäßig an, keine Auswahllisten' );
az_pruefen( str_contains( $html, 'name="liste1_suche"' ) && str_contains( $html, 'data-liste="1" data-praefix="liste1_"' ), 'Suchfeld mit Parameter je Block' );
az_pruefen( str_contains( $html, '<p class="hbaes-entrasync-profilliste-anzahl" role="status">3 Einträge</p>' ) && ! str_contains( $html, 'profilliste-seiten' ), 'Anzahl, ohne Seiten keine Seitenlinks' );
az_pruefen( ! str_contains( $html, 'profilliste-details' ), 'Ohne Detailseite kein Button' );

// Index: nur die Werte für Suche, Auswahl und Sortierung, keine Benutzerobjekte. benutzer() und filtern() passen dazu.
$index = Profilliste::index( Profilliste::attribute( array() ) );
az_pruefen( array( $bernd, $clara, $anna ) === array_column( $index, 'id' ), 'index(): sortiert, ohne Deaktivierte und Unverknüpfte' );
az_pruefen( 'Zeller Anna' === $index[2]['name'] && 'Anna Zeller' === $index[2]['anzeigename'] && 'Schweitenkirchen' === $index[2]['felder']['ort'] && 'AZTEST-Vorstand' === $index[2]['felder']['abteilung'], 'index(): Name, Anzeigename und Profilfelder' );
az_pruefen( ! isset( $index[2]['felder']['telefon'] ), 'index(): keine Felder außerhalb von Suche, Auswahl und Sortierung' );
$objekte = Profilliste::benutzer( Profilliste::attribute( array() ) );
az_pruefen( array( $bernd, $clara, $anna ) === array_map( static fn( WP_User $b ): int => $b->ID, $objekte ), 'benutzer(): dieselbe Reihenfolge wie index()' );
$gefiltert = Profilliste::filtern(
	$objekte,
	array(
		'suche'   => 'schweitenkirchen schrift',
		'seite'   => 1,
		'auswahl' => array( 'abteilung' => 'AZTEST-Vorstand' ),
	)
);
az_pruefen( array( $clara ) === array_map( static fn( WP_User $b ): int => $b->ID, $gefiltert ), 'filtern(): Suche (alle Wörter, ohne Akzente) und Auswahl auf Benutzerobjekten' );
$sortiert = Profilliste::index( Profilliste::attribute( array( 'sortierung' => 'position' ) ) );
az_pruefen( array( $anna, $clara, $bernd ) === array_column( $sortiert, 'id' ), 'index(): Sortierung nach Position' );

// Feste Filter.
az_pruefen( array( 'Clara Meier', 'Anna Zeller' ) === az_namen( az_liste( array( 'abteilungen' => array( 'AZTEST-Vorstand' ) ) ) ), 'Filter Abteilung' );
az_pruefen( array( 'Bernd Albrecht' ) === az_namen( az_liste( array( 'orte' => array( 'Pfaffenhofen' ) ) ) ), 'Filter Ort' );
az_pruefen( array( 'Bernd Albrecht' ) === az_namen( az_liste( array( 'rolle' => 'editor' ) ) ), 'Filter WordPress-Rolle' );
add_role( 'entra_aztestliste', 'Entra: AZTEST-Liste', array() );
Rollenschutz::frei( static fn() => get_userdata( $clara )->add_role( 'entra_aztestliste' ) );
az_pruefen( array( 'Clara Meier' ) === az_namen( az_liste( array( 'gruppe' => 'entra_aztestliste' ) ) ), 'Filter Entra-Gruppe (Entra-Rolle)' );
az_pruefen(
	array() === az_namen(
		az_liste(
			array(
				'gruppe' => 'entra_aztestliste',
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
az_pruefen( str_contains( $html, '<ul class="hbaes-entrasync-profilliste-karten">' ) && 3 === substr_count( $html, '<li class="hbaes-entrasync-profilliste-eintrag"' ), 'Karten mit drei Einträgen' );
az_pruefen( ! str_contains( $html, 'profilliste-suche' ) && str_contains( $html, 'data-filter="abteilung"' ) && str_contains( $html, 'data-filter="ort"' ), 'Auswahllisten statt Suchfeld' );
az_pruefen( str_contains( $html, 'data-filter="ort" aria-label="Ort"' ), 'Auswahlliste Ort mit Bezeichnung' );
$warnungen = array();
set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
	static function ( int $nummer, string $text ) use ( &$warnungen ): bool {
		$warnungen[] = $text;
		return true;
	}
);
az_liste(
	array(
		'auswahl'  => array( 'abteilung', 'ort', 'position' ),
		'proSeite' => 1,
	)
);
restore_error_handler();
az_pruefen( array() === $warnungen, 'Rendern mit allen Auswahllisten und Seiten ohne PHP-Warnung' . ( $warnungen ? ': ' . implode( '; ', $warnungen ) : '' ) );
az_pruefen( 1 === substr_count( $html, '<option value="AZTEST-Vorstand">' ) && str_contains( $html, '<option value="AZTEST-Jugend">' ), 'Auswahl enthält jeden Wert einmal' );
az_pruefen( str_contains( $html, '<span class="hbaes-entrasync-beschriftung">Abteilung: </span>' ), 'Karten mit Beschriftung' );

// Suche, Auswahl und Seiten für Besucher: serverseitig über GET-Parameter je Block.
/**
 * Rendert die Liste mit GET-Parametern unter der Adresse /team/.
 *
 * @param array<string, string> $get       Parameter.
 * @param array<string, mixed>  $attribute Attribute.
 * @param string                $inhalt    Block-Markup statt einer einzelnen Liste.
 * @return string
 */
function az_liste_get( array $get, array $attribute = array(), string $inhalt = '' ): string {
	$uri                    = $_SERVER['REQUEST_URI'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Nur sichern und zurücksetzen.
	$_SERVER['REQUEST_URI'] = add_query_arg( $get, '/team/' );
	$_GET                   = $get;
	if ( '' === $inhalt ) {
		$html = az_liste( $attribute );
	} else {
		Profilliste::nummer_zuruecksetzen();
		$html = do_blocks( $inhalt );
	}
	$_GET = array();
	if ( null === $uri ) {
		unset( $_SERVER['REQUEST_URI'] );
	} else {
		$_SERVER['REQUEST_URI'] = $uri;
	}
	return $html;
}
az_pruefen( array( 'Anna Zeller' ) === az_namen( az_liste_get( array( 'liste1_suche' => 'kassen  SCHWEITEN' ) ) ), 'Suche: alle Wörter, Groß-/Kleinschreibung egal' );
$html = az_liste_get( array( 'liste1_suche' => 'gibtsnicht' ) );
az_pruefen( array() === az_namen( $html ) && str_contains( $html, 'Keine Einträge gefunden.' ) && str_contains( $html, '>0 Einträge</p>' ), 'Suche ohne Treffer: Hinweis und Anzahl 0' );
az_pruefen( str_contains( $html, 'value="gibtsnicht"' ), 'Suchfeld behält den Suchtext' );
az_pruefen( str_contains( az_liste_get( array( 'liste1_suche' => '"><script>x</script>' ) ), 'value="&quot;&gt;' ), 'Suchtext im Feld escaped' );
az_pruefen( 3 === count( az_namen( az_liste_get( array( 'liste1_suche' => 'kassen' ), array( 'suche' => false ) ) ) ), 'Ohne Suchfeld wird der Parameter ignoriert' );
az_pruefen( 3 === count( az_namen( az_liste_get( array( 'liste2_suche' => 'kassen' ) ) ) ), 'Parameter einer anderen Liste wirkt nicht' );

$attr = array( 'auswahl' => array( 'abteilung' ) );
$html = az_liste_get( array( 'liste1_abteilung' => 'AZTEST-Vorstand' ), $attr );
az_pruefen( array( 'Clara Meier', 'Anna Zeller' ) === az_namen( $html ), 'Auswahl Abteilung filtert serverseitig' );
az_pruefen( str_contains( $html, '<option value="AZTEST-Vorstand" selected=\'selected\'>' ) && str_contains( $html, '<option value="AZTEST-Jugend">' ), 'Auswahl: gewählter Wert markiert, alle Werte bleiben wählbar' );
az_pruefen( 3 === count( az_namen( az_liste_get( array( 'liste1_abteilung' => 'Erfunden' ), $attr ) ) ), 'Unbekannter Auswahlwert wird ignoriert' );
az_pruefen( 3 === count( az_namen( az_liste_get( array( 'liste1_ort' => 'Pfaffenhofen' ), $attr ) ) ), 'Auswahl ohne Liste im Block wird ignoriert' );

$attr = array( 'proSeite' => 2 );
$html = az_liste_get( array( 'page_id' => '5' ), $attr );
az_pruefen( array( 'Bernd Albrecht', 'Clara Meier' ) === az_namen( $html ) && str_contains( $html, '>3 Einträge</p>' ), 'Seite 1: zwei Einträge, Anzahl aller Treffer' );
az_pruefen( str_contains( $html, 'aria-current="page">1</span>' ) && str_contains( $html, 'href="/team/?page_id=5&#038;liste1_seite=2">2</a>' ), 'Seitenlinks behalten andere Parameter' );
az_pruefen( str_contains( $html, '<input type="hidden" name="page_id" value="5">' ), 'Formular behält andere Parameter' );
$html = az_liste_get( array( 'liste1_seite' => '2' ), $attr );
az_pruefen( array( 'Anna Zeller' ) === az_namen( $html ) && str_contains( $html, 'href="/team/">« Zurück</a>' ) && ! str_contains( $html, 'Weiter »' ), 'Seite 2: letzter Eintrag, Zurück ohne Parameter' );
az_pruefen( ! str_contains( $html, 'name="liste1_seite"' ), 'Neue Suche beginnt auf Seite 1' );
az_pruefen( array( 'Anna Zeller' ) === az_namen( az_liste_get( array( 'liste1_seite' => '99' ), $attr ) ), 'Zu große Seite: letzte Seite' );
az_pruefen(
	array( 'Anna Zeller' ) === az_namen(
		az_liste_get(
			array(
				'liste1_seite' => '2',
				'liste1_suche' => 'a',
			),
			$attr
		)
	),
	'Seiten und Suche zusammen'
);

$zwei = '<!-- wp:hbaes-entrasync/profilliste /--><!-- wp:hbaes-entrasync/profilliste {"darstellung":"karten"} /-->';
$html = az_liste_get( array( 'liste2_suche' => 'trainer' ), array(), $zwei );
az_pruefen( str_contains( $html, 'data-liste="1"' ) && str_contains( $html, 'data-liste="2"' ) && 1 === substr_count( $html, '<li class="hbaes-entrasync-profilliste-eintrag"' ) && 3 === substr_count( $html, '<tr class="hbaes-entrasync-profilliste-eintrag"' ), 'Zwei Listen auf einer Seite filtern getrennt' );

// Abteilung mit mehreren Werten (kommagetrennt).
update_user_meta( $bernd, Profilfelder::meta_schluessel( 'abteilung' ), 'AZTEST-Jugend, AZTEST-Vorstand' );
az_pruefen( array( 'Bernd Albrecht', 'Clara Meier', 'Anna Zeller' ) === az_namen( az_liste( array( 'abteilungen' => array( 'AZTEST-Vorstand' ) ) ) ), 'Fester Filter: eine von mehreren Abteilungen passt' );
az_pruefen( array( 'Bernd Albrecht' ) === az_namen( az_liste( array( 'abteilungen' => array( 'AZTEST-Jugend, AZTEST-Vorstand' ) ) ) ), 'Fester Filter mit ganzer Angabe (vor 1.9.0) passt weiter' );
$attr = array(
	'auswahl' => array( 'abteilung' ),
	'spalten' => array( 'name', 'abteilung', 'email' ),
);
$html = az_liste( $attr );
az_pruefen( 1 === substr_count( $html, '<option value="AZTEST-Vorstand">' ) && 1 === substr_count( $html, '<option value="AZTEST-Jugend">' ) && ! str_contains( $html, '<option value="AZTEST-Jugend, AZTEST-Vorstand">' ), 'Auswahl listet Abteilungen einzeln' );
az_pruefen( array( 'Bernd Albrecht', 'Clara Meier', 'Anna Zeller' ) === az_namen( az_liste_get( array( 'liste1_abteilung' => 'AZTEST-Vorstand' ), $attr ) ), 'Auswahl: eine von mehreren Abteilungen passt' );
az_pruefen( array( 'Bernd Albrecht' ) === az_namen( az_liste_get( array( 'liste1_abteilung' => 'AZTEST-Jugend' ), $attr ) ), 'Auswahl: zweite Abteilung passt' );
az_pruefen( in_array( 'AZTEST-Jugend', Profilliste::filterwerte()['abteilungen'], true ) && ! in_array( 'AZTEST-Jugend, AZTEST-Vorstand', Profilliste::filterwerte()['abteilungen'], true ), 'Filterwerte im Editor: Abteilungen einzeln' );
$text = html_entity_decode( $html, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
az_pruefen( str_contains( $text, '<th class="hbaes-entrasync-feld-email">E-Mail</th>' ) && str_contains( $text, 'href="mailto:aztest_bernd@example.test"' ), 'Spalte E-Mail mit mailto:-Link' );
az_pruefen( str_contains( $html, '>AZTEST-Jugend, AZTEST-Vorstand</td>' ) && ! str_contains( $html, 'hbaes-entrasync-abteilungen' ), 'Abteilungen standardmäßig mit Komma' );
$attr['abteilungAlsListe'] = true;
$html                      = az_liste( $attr );
az_pruefen( str_contains( $html, '<ul class="hbaes-entrasync-abteilungen"><li>AZTEST-Jugend</li><li>AZTEST-Vorstand</li></ul>' ) && str_contains( $html, '>AZTEST-Vorstand</td>' ), 'Abteilungen als Liste, einzelne bleiben Text' );
$html = az_liste( $attr + array( 'darstellung' => 'karten' ) );
az_pruefen( str_contains( $html, 'Abteilung: </span><ul class="hbaes-entrasync-abteilungen">' ), 'Karten: Beschriftung und Liste' );
update_user_meta( $bernd, Profilfelder::meta_schluessel( 'abteilung' ), 'AZTEST-Jugend' );

// Detailseite.
$seite = wp_insert_post(
	array(
		'post_title'   => 'AZTEST-Detail',
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_content' => '<!-- wp:hbaes-entrasync/profil {"ausAdresse":true} --><div class="wp-block-hbaes-entrasync-profil"><!-- wp:hbaes-entrasync/profilfeld {"feld":"name"} /--><!-- wp:hbaes-entrasync/profilfeld {"feld":"position"} /--></div><!-- /wp:hbaes-entrasync/profil -->',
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
$ohne                           = do_blocks( '<!-- wp:hbaes-entrasync/profil {"benutzerId":' . $clara . '} --><div class="wp-block-hbaes-entrasync-profil"><!-- wp:hbaes-entrasync/profilfeld {"feld":"name"} /--></div><!-- /wp:hbaes-entrasync/profil -->' );
$_GET[ Profilblock::PARAMETER ] = (string) $bernd;
$ohne_param                     = do_blocks( '<!-- wp:hbaes-entrasync/profil {"benutzerId":' . $clara . '} --><div class="wp-block-hbaes-entrasync-profil"><!-- wp:hbaes-entrasync/profilfeld {"feld":"name"} /--></div><!-- /wp:hbaes-entrasync/profil -->' );
unset( $_GET[ Profilblock::PARAMETER ] );
az_pruefen( str_contains( $ohne, 'Clara Meier' ) && str_contains( $ohne_param, 'Clara Meier' ) && ! str_contains( $ohne_param, 'Bernd' ), 'Ohne Option wird ?profil= ignoriert' );

// Sichtbarkeit.
wp_set_current_user( 0 );
az_pruefen( '' === trim( az_liste( array( 'sichtbarkeit' => 'angemeldet' ) ) ), 'Liste „nur angemeldete“: Gäste sehen nichts' );
az_pruefen( '' !== trim( az_liste() ), 'Liste „alle“: Gäste sehen sie' );
az_pruefen( '' === trim( do_blocks( '<!-- wp:hbaes-entrasync/profil {"benutzerId":' . $clara . ',"sichtbarkeit":"angemeldet"} --><div class="wp-block-hbaes-entrasync-profil"><!-- wp:hbaes-entrasync/profilfeld {"feld":"name"} /--></div><!-- /wp:hbaes-entrasync/profil -->' ) ), 'Profil „nur angemeldete“: Gäste sehen nichts' );
wp_set_current_user( $anna );
az_pruefen( 3 === count( az_namen( az_liste( array( 'sichtbarkeit' => 'angemeldet' ) ) ) ), 'Angemeldet: Liste sichtbar' );
wp_set_current_user( 0 );

// Filterwerte für den Editor.
$werte = Profilliste::filterwerte();
az_pruefen( in_array( 'AZTEST-Vorstand', $werte['abteilungen'], true ) && in_array( 'Pfaffenhofen', $werte['orte'], true ) && in_array( 'Trainer', $werte['positionen'], true ), 'Filterwerte: Abteilungen, Orte, Positionen' );
az_pruefen( in_array( 'editor', wp_list_pluck( $werte['rollen'], 'value' ), true ) && ! in_array( 'entra_aztestliste', wp_list_pluck( $werte['rollen'], 'value' ), true ), 'Filterwerte: Rollen ohne Entra-Rollen' );
az_pruefen( in_array( 'entra_aztestliste', wp_list_pluck( $werte['gruppen'], 'value' ), true ), 'Filterwerte: Entra-Rollen als Gruppen' );
$anfrage = new WP_REST_Request( 'GET', '/hbaes-entrasync/v1/filterwerte' );
az_pruefen( in_array( rest_do_request( $anfrage )->get_status(), array( 401, 403 ), true ), 'REST-Filterwerte ohne Anmeldung abgelehnt' );

wp_delete_post( $seite, true );
remove_role( 'entra_aztestliste' );
