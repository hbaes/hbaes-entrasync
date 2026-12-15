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
 * hbaes-azuresync/profilfeld (ein Feld: Name, Foto, Position, Abteilung, Telefon, Mobiltelefon, Adresse, Manager).
 * Ausgegeben wird nur, was gespeichert ist. Deaktivierte Benutzer werden nie angezeigt.
 */
final class Profilblock {

	/** Felder der Unterblöcke. */
	public const FELDER = array( 'name', 'foto', 'position', 'abteilung', 'telefon', 'mobiltelefon', 'adresse', 'manager' );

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
			'adresse'      => __( 'Adresse', 'hbaes-azuresync' ),
			'manager'      => __( 'Manager', 'hbaes-azuresync' ),
		);
	}

	/**
	 * Benutzer, dessen Profil angezeigt wird: der gewählte, sonst der Autor des Beitrags. Null bei deaktivierten oder
	 * unbekannten Benutzern.
	 *
	 * @param int                  $benutzer_id Gewählter Benutzer (0 = Autor des Beitrags).
	 * @param array<string, mixed> $kontext     Blockkontext (postId).
	 * @return \WP_User|null
	 */
	public static function benutzer( int $benutzer_id, array $kontext ): ?\WP_User {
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
	 * Ausgabe des Elternblocks (render.php).
	 *
	 * @param array<string, mixed> $attribute Attribute (benutzerId).
	 * @param string               $inhalt    Ausgabe der Unterblöcke.
	 * @param \WP_Block            $block     Block.
	 * @return string
	 */
	public static function profil_html( array $attribute, string $inhalt, \WP_Block $block ): string {
		if ( ! self::benutzer( (int) ( $attribute['benutzerId'] ?? 0 ), $block->context ) || '' === trim( $inhalt ) ) {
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
	 * Wert eines Felds als escaptes HTML ('' wenn leer).
	 *
	 * @param \WP_User             $benutzer  Benutzer.
	 * @param string               $feld      Feld aus FELDER.
	 * @param array<string, mixed> $attribute Attribute des Unterblocks.
	 * @return string
	 */
	private static function wert_html( \WP_User $benutzer, string $feld, array $attribute ): string {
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
