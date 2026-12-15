<?php
/**
 * Gutenberg-Block „Entra-Profil“ mit Unterblöcken je Profilfeld.
 *
 * @package HbaesAzureSync
 */

namespace Hbaes\AzureSync;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registriert die dynamischen Blöcke hbaes-azuresync/profil (Benutzer wählen, ohne Auswahl der Autor des Beitrags) und
 * hbaes-azuresync/profilfeld (ein Feld: Name, Foto, Position, Abteilung, Telefon, Mobiltelefon, E-Mail, Adresse, Manager).
 * Ausgegeben wird nur, was gespeichert ist. Deaktivierte Benutzer werden nie angezeigt.
 */
final class Profilblock {

	/** Felder der Unterblöcke. */
	public const FELDER = array( 'name', 'foto', 'position', 'abteilung', 'telefon', 'mobiltelefon', 'email', 'adresse', 'manager' );

	/** Namensraum der REST-Route für die Vorschau im Editor. */
	public const REST_NAMENSRAUM = 'hbaes-azuresync/v1';

	/** Parameter der Detailseite (?profil=<Benutzer-ID>), gesetzt vom Block „Entra-Profilliste“. */
	public const PARAMETER = 'profil';

	/** Grenzen für die Fotogröße in Pixeln. */
	private const FOTO_MIN = 16;
	private const FOTO_MAX = 512;

	/**
	 * Registriert die Hooks.
	 *
	 * @return void
	 */
	public function registrieren(): void {
		add_action( 'init', array( $this, 'bloecke_registrieren' ) );
		add_action( 'rest_api_init', array( $this, 'route_registrieren' ) );
	}

	/**
	 * REST-Route für die Vorschau im Editor: GET /hbaes-azuresync/v1/profil?benutzer=ID&beitrag=ID (nur mit edit_posts).
	 *
	 * @return void
	 */
	public function route_registrieren(): void {
		register_rest_route(
			self::REST_NAMENSRAUM,
			'/profil',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'vorschau_antwort' ),
				'permission_callback' => static fn(): bool => current_user_can( 'edit_posts' ),
				'args'                => array(
					'benutzer' => array(
						'type'              => 'integer',
						'default'           => 0,
						'sanitize_callback' => 'absint',
					),
					'beitrag'  => array(
						'type'              => 'integer',
						'default'           => 0,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	/**
	 * Antwort der REST-Route: die Feldwerte wie im Frontend (escaptes HTML, Foto als URL).
	 *
	 * @param \WP_REST_Request $anfrage Anfrage.
	 * @return \WP_REST_Response
	 */
	public function vorschau_antwort( \WP_REST_Request $anfrage ): \WP_REST_Response {
		$beitrag = (int) $anfrage->get_param( 'beitrag' );
		// Autor nur zu Beiträgen, die der Benutzer bearbeiten darf.
		if ( $beitrag > 0 && ! current_user_can( 'edit_post', $beitrag ) ) {
			$beitrag = 0;
		}
		$benutzer = self::benutzer( (int) $anfrage->get_param( 'benutzer' ), array( 'postId' => $beitrag ) );
		return new \WP_REST_Response( self::vorschau( $benutzer ) );
	}

	/**
	 * Vorschauwerte eines Benutzers: gefunden, Felder als escaptes HTML (Telefon mit Links), Foto als URL.
	 *
	 * @param \WP_User|null $benutzer Benutzer (null = keiner bzw. deaktiviert).
	 * @return array{gefunden: bool, felder: array<string, string>, foto: string}
	 */
	public static function vorschau( ?\WP_User $benutzer ): array {
		if ( ! $benutzer ) {
			return array(
				'gefunden' => false,
				'felder'   => array(),
				'foto'     => '',
			);
		}
		$felder = array();
		foreach ( array_diff( self::FELDER, array( 'foto' ) ) as $feld ) {
			$felder[ $feld ] = self::wert_html( $benutzer, $feld, array() );
		}
		return array(
			'gefunden' => true,
			'felder'   => $felder,
			'foto'     => (string) get_avatar_url( $benutzer->ID, array( 'size' => self::FOTO_MAX ) ),
		);
	}

	/**
	 * Registriert beide Blöcke aus block.json. Das Editor-Skript des Elternblocks registriert auch den Unterblock.
	 *
	 * @return void
	 */
	public function bloecke_registrieren(): void {
		register_block_type( HBAES_AZURESYNC_DIR . 'blocks/profil' );
		register_block_type( HBAES_AZURESYNC_DIR . 'blocks/profilfeld' );
		// Übersetzungen des Editor-Skripts liegen im Plugin, nicht in wp-content/languages.
		wp_set_script_translations( generate_block_asset_handle( 'hbaes-azuresync/profil', 'editorScript' ), 'hbaes-azuresync', HBAES_AZURESYNC_DIR . 'languages' );
	}

	/**
	 * Bezeichnungen der Felder.
	 *
	 * @return array<string, string>
	 */
	public static function bezeichnungen(): array {
		return array(
			'name'         => __( 'Name', 'hbaes-azuresync' ),
			'foto'         => __( 'Foto', 'hbaes-azuresync' ),
			'position'     => __( 'Position', 'hbaes-azuresync' ),
			'abteilung'    => __( 'Abteilung', 'hbaes-azuresync' ),
			'telefon'      => __( 'Telefon', 'hbaes-azuresync' ),
			'mobiltelefon' => __( 'Mobiltelefon', 'hbaes-azuresync' ),
			'email'        => __( 'E-Mail', 'hbaes-azuresync' ),
			'adresse'      => __( 'Adresse', 'hbaes-azuresync' ),
			'manager'      => __( 'Manager', 'hbaes-azuresync' ),
		);
	}

	/**
	 * Benutzer, dessen Profil angezeigt wird: mit „Benutzer aus der Adresse“ der aus ?profil= (nur verknüpfte
	 * Benutzer), sonst der gewählte, sonst der Autor des Beitrags. Null bei deaktivierten oder unbekannten Benutzern.
	 *
	 * @param int                  $benutzer_id Gewählter Benutzer (0 = Autor des Beitrags).
	 * @param array<string, mixed> $kontext     Blockkontext (postId, hbaes-azuresync/ausAdresse).
	 * @return \WP_User|null
	 */
	public static function benutzer( int $benutzer_id, array $kontext ): ?\WP_User {
		$adresse = self::adress_benutzer( ! empty( $kontext['hbaes-azuresync/ausAdresse'] ) );
		if ( null !== $adresse ) {
			return $adresse ? $adresse : null;
		}
		if ( $benutzer_id <= 0 ) {
			$beitrag     = (int) ( $kontext['postId'] ?? get_the_ID() );
			$benutzer_id = $beitrag > 0 ? (int) get_post_field( 'post_author', $beitrag ) : 0;
		}
		$benutzer = $benutzer_id > 0 ? get_userdata( $benutzer_id ) : false;
		if ( ! $benutzer || Synchronisierung::ist_deaktiviert( $benutzer->ID ) ) {
			return null;
		}
		return $benutzer;
	}

	/**
	 * Benutzer aus ?profil= (Detailseite der Profilliste). Nur verknüpfte, aktive Benutzer, damit über die Adresse keine
	 * anderen WordPress-Konten angezeigt werden.
	 *
	 * @param bool $aktiv Option „Benutzer aus der Adresse“ des Blocks.
	 * @return \WP_User|false|null Benutzer, false bei ungültigem Parameter, null ohne Parameter bzw. Option.
	 */
	private static function adress_benutzer( bool $aktiv ): \WP_User|false|null {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nur lesend, öffentliche Detailseite.
		if ( ! $aktiv || ! isset( $_GET[ self::PARAMETER ] ) ) {
			return null;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nur lesend, öffentliche Detailseite.
		$benutzer = get_userdata( absint( wp_unslash( $_GET[ self::PARAMETER ] ) ) );
		if ( ! $benutzer || '' === (string) get_user_meta( $benutzer->ID, Synchronisierung::META_OBJEKT_ID, true ) || Synchronisierung::ist_deaktiviert( $benutzer->ID ) ) {
			return false;
		}
		return $benutzer;
	}

	/**
	 * Ob ein Block mit der Sichtbarkeit „nur angemeldete Besucher“ für den aktuellen Besucher ausgegeben wird.
	 *
	 * @param array<string, mixed> $attribute Attribute (sichtbarkeit).
	 * @return bool
	 */
	public static function sichtbar( array $attribute ): bool {
		return 'angemeldet' !== ( $attribute['sichtbarkeit'] ?? 'alle' ) || is_user_logged_in();
	}

	/**
	 * Ausgabe des Elternblocks (render.php).
	 *
	 * @param array<string, mixed> $attribute Attribute (benutzerId).
	 * @param string               $inhalt    Ausgabe der Unterblöcke.
	 * @param \WP_Block            $block     Block.
	 * @return string
	 */
	public static function profil_html( array $attribute, string $inhalt, \WP_Block $block ): string {
		$kontext = array_merge( $block->context, array( 'hbaes-azuresync/ausAdresse' => ! empty( $attribute['ausAdresse'] ) ) );
		if ( ! self::sichtbar( $attribute ) || ! self::benutzer( (int) ( $attribute['benutzerId'] ?? 0 ), $kontext ) || '' === trim( $inhalt ) ) {
			return '';
		}
		return sprintf( '<div %s>%s</div>', get_block_wrapper_attributes(), $inhalt );
	}

	/**
	 * Ausgabe eines Unterblocks (render.php). Leere Felder geben nichts aus.
	 *
	 * @param array<string, mixed> $attribute Attribute (feld, beschriftung, groesse, verlinken).
	 * @param \WP_Block            $block     Block mit Kontext hbaes-azuresync/benutzerId und postId.
	 * @return string
	 */
	public static function feld_html( array $attribute, \WP_Block $block ): string {
		$benutzer = self::benutzer( (int) ( $block->context['hbaes-azuresync/benutzerId'] ?? 0 ), $block->context );
		$feld     = (string) ( $attribute['feld'] ?? 'name' );
		if ( ! $benutzer || ! in_array( $feld, self::FELDER, true ) ) {
			return '';
		}
		$wert = self::wert_html( $benutzer, $feld, $attribute );
		if ( '' === $wert ) {
			return '';
		}
		$beschriftung = ! empty( $attribute['beschriftung'] ) && 'foto' !== $feld
			? '<span class="hbaes-azuresync-beschriftung">' . esc_html( self::bezeichnungen()[ $feld ] ) . ': </span>'
			: '';
		return sprintf(
			'<div %s>%s%s</div>',
			get_block_wrapper_attributes( array( 'class' => 'hbaes-azuresync-feld-' . $feld ) ),
			$beschriftung,
			$wert
		);
	}

	/**
	 * Wert eines Felds als escaptes HTML ('' wenn leer). Auch für den Block „Entra-Profilliste“.
	 *
	 * @param \WP_User             $benutzer  Benutzer.
	 * @param string               $feld      Feld aus FELDER.
	 * @param array<string, mixed> $attribute Attribute des Unterblocks.
	 * @return string
	 */
	public static function wert_html( \WP_User $benutzer, string $feld, array $attribute ): string {
		$w = static fn( string $f ): string => Profilfelder::wert( $benutzer->ID, $f );
		switch ( $feld ) {
			case 'name':
				return esc_html( $benutzer->display_name );
			case 'foto':
				$groesse = min( self::FOTO_MAX, max( self::FOTO_MIN, (int) ( $attribute['groesse'] ?? 96 ) ) );
				return (string) get_avatar( $benutzer->ID, $groesse, '', $benutzer->display_name );
			case 'telefon':
			case 'mobiltelefon':
				return self::telefon_html( $w( $feld ), ! isset( $attribute['verlinken'] ) || ! empty( $attribute['verlinken'] ) );
			case 'email':
				return self::email_html( $benutzer->user_email, ! isset( $attribute['verlinken'] ) || ! empty( $attribute['verlinken'] ) );
			case 'abteilung':
				return self::abteilungen_html( Profilfelder::werte_liste( $benutzer->ID, 'abteilung' ), ! empty( $attribute['alsListe'] ) );
			case 'adresse':
				$zeilen = array_filter( array( $w( 'strasse' ), trim( $w( 'plz' ) . ' ' . $w( 'ort' ) ), $w( 'bundesland' ), $w( 'land' ) ) );
				return implode( '<br>', array_map( 'esc_html', $zeilen ) );
			case 'manager':
				return esc_html( $w( 'manager_name' ) );
			default:
				return esc_html( $w( $feld ) );
		}
	}

	/**
	 * Abteilungen mit „, “ verbunden oder als Aufzählung (<ul>, nur bei mehr als einer Abteilung).
	 *
	 * @param string[] $abteilungen Abteilungen (Profilfelder::werte_liste()).
	 * @param bool     $als_liste   Als Aufzählung ausgeben.
	 * @return string
	 */
	private static function abteilungen_html( array $abteilungen, bool $als_liste ): string {
		if ( ! $als_liste || count( $abteilungen ) < 2 ) {
			return esc_html( implode( ', ', $abteilungen ) );
		}
		return '<ul class="hbaes-azuresync-abteilungen"><li>' . implode( '</li><li>', array_map( 'esc_html', $abteilungen ) ) . '</li></ul>';
	}

	/**
	 * E-Mail-Adresse, wahlweise als mailto:-Link. Gegen Adresssammler mit antispambot() als HTML-Entitäten kodiert.
	 * Ungültige Adressen und die Adresse gesperrter Benutzer (…@azuresync.invalid) werden nicht ausgegeben.
	 *
	 * @param string $email     Adresse (user_email).
	 * @param bool   $verlinken Als Link ausgeben.
	 * @return string
	 */
	private static function email_html( string $email, bool $verlinken ): string {
		if ( ! is_email( $email ) || str_ends_with( strtolower( $email ), '@azuresync.invalid' ) ) {
			return '';
		}
		// antispambot() liefert nur Zeichen der (geprüften) Adresse und Entitäten, esc_html()/esc_attr() kodieren
		// vorhandene Entitäten nicht doppelt.
		$text = esc_html( antispambot( $email ) );
		return $verlinken ? sprintf( '<a href="%s">%s</a>', esc_attr( 'mailto:' . antispambot( $email ) ), $text ) : $text;
	}

	/**
	 * Telefonnummern (in Entra ID mit „, “ verbunden), wahlweise als tel:-Links.
	 *
	 * @param string $nummern   Nummern.
	 * @param bool   $verlinken Als Link ausgeben.
	 * @return string
	 */
	private static function telefon_html( string $nummern, bool $verlinken ): string {
		$teile = array();
		foreach ( array_filter( array_map( 'trim', explode( ',', $nummern ) ) ) as $nummer ) {
			$ziel    = (string) preg_replace( '/[^0-9+]/', '', $nummer );
			$teile[] = $verlinken && '' !== $ziel
				? sprintf( '<a href="%s">%s</a>', esc_url( 'tel:' . $ziel, array( 'tel' ) ), esc_html( $nummer ) )
				: esc_html( $nummer );
		}
		return implode( ', ', $teile );
	}
}
