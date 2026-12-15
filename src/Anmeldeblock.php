<?php
/**
 * Block „Entra-Anmeldung“: Anmeldung auf einer beliebigen Seite (Microsoft und wahlweise Passwort).
 *
 * @package HbaesAzureSync
 */

namespace Hbaes\AzureSync;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registriert und rendert den Block. Die Anmeldung selbst läuft wie gewohnt über wp-login.php (SSO-Start bzw.
 * Formular von wp_login_form()), der Block baut nur die Oberfläche.
 */
final class Anmeldeblock {

	/**
	 * Zähler für eindeutige IDs, wenn mehrere Blöcke auf einer Seite stehen.
	 *
	 * @var int
	 */
	private static int $nummer = 0;

	/**
	 * Registriert die Hooks.
	 *
	 * @return void
	 */
	public function registrieren(): void {
		add_action( 'init', array( $this, 'block_registrieren' ) );
	}

	/**
	 * Registriert den Block aus blocks/anmeldung.
	 *
	 * @return void
	 */
	public function block_registrieren(): void {
		register_block_type( HBAES_AZURESYNC_DIR . 'blocks/anmeldung' );
		wp_set_script_translations( generate_block_asset_handle( 'hbaes-azuresync/anmeldung', 'editorScript' ), 'hbaes-azuresync', HBAES_AZURESYNC_DIR . 'languages' );
	}

	/**
	 * Bereinigte Attribute mit Standardwerten.
	 *
	 * @param array<string, mixed> $a Attribute aus dem Block.
	 * @return array{passwort: string, merken: bool, ziel: string, angemeldet: string}
	 */
	public static function attribute( array $a ): array {
		$passwort = (string) ( $a['passwort'] ?? 'aufklappbar' );
		return array(
			'passwort'   => in_array( $passwort, array( 'aufklappbar', 'immer', 'nie' ), true ) ? $passwort : 'aufklappbar',
			'merken'     => (bool) ( $a['merken'] ?? true ),
			'ziel'       => trim( (string) ( $a['ziel'] ?? '' ) ),
			'angemeldet' => 'nichts' === ( $a['angemeldet'] ?? '' ) ? 'nichts' : 'abmelden',
		);
	}

	/**
	 * Ob gerade die Vorschau im Editor rendert (ServerSideRender, REST mit context=edit). Dann zeigt der Block die
	 * Ansicht für Besucher, auch wenn der Redakteur angemeldet ist.
	 *
	 * @return bool
	 */
	public static function vorschau(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nur Darstellung.
		return defined( 'REST_REQUEST' ) && REST_REQUEST && isset( $_GET['context'] ) && 'edit' === $_GET['context'];
	}

	/**
	 * Ziel nach der Anmeldung: eingetragene Adresse (nur eigene Site), sonst die aktuelle Seite.
	 *
	 * @param string $ziel Eingetragenes Ziel.
	 * @return string
	 */
	public static function ziel( string $ziel ): string {
		if ( '' !== $ziel ) {
			$geprueft = wp_validate_redirect( esc_url_raw( $ziel ), '' );
			if ( '' !== $geprueft ) {
				return $geprueft;
			}
		}
		$pfad = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		return self::vorschau() ? home_url( '/' ) : home_url( $pfad );
	}

	/**
	 * HTML des Blocks.
	 *
	 * @param array<string, mixed> $attribute Attribute aus dem Block.
	 * @return string
	 */
	public static function html( array $attribute ): string {
		$a    = self::attribute( $attribute );
		$ziel = self::ziel( $a['ziel'] );

		if ( is_user_logged_in() && ! self::vorschau() ) {
			if ( 'nichts' === $a['angemeldet'] ) {
				return '';
			}
			$benutzer = wp_get_current_user();
			return sprintf(
				'<div %1$s><p class="hbaes-azuresync-anmeldung-angemeldet">%2$s <a href="%3$s">%4$s</a></p></div>',
				get_block_wrapper_attributes(),
				sprintf(
					/* translators: %s: Anzeigename */
					esc_html__( 'Angemeldet als %s.', 'hbaes-azuresync' ),
					'<strong>' . esc_html( $benutzer->display_name ) . '</strong>'
				),
				esc_url( wp_logout_url( $ziel ) ),
				esc_html__( 'Abmelden', 'hbaes-azuresync' )
			);
		}

		$sso    = Plugin::instanz()->sso->aktiv();
		$nummer = ++self::$nummer;
		$teile  = array();

		if ( $sso ) {
			$teile[] = sprintf(
				'<a class="hbaes-azuresync-sso-button" href="%1$s"><svg xmlns="http://www.w3.org/2000/svg" width="21" height="21" viewBox="0 0 21 21" aria-hidden="true" focusable="false"><rect x="1" y="1" width="9" height="9" fill="#f25022"/><rect x="11" y="1" width="9" height="9" fill="#7fba00"/><rect x="1" y="11" width="9" height="9" fill="#00a4ef"/><rect x="11" y="11" width="9" height="9" fill="#ffb900"/></svg><span>%2$s</span></a>',
				esc_url( add_query_arg( 'redirect_to', rawurlencode( $ziel ), Sso::redirect_uri() ) ),
				esc_html__( 'Mit Microsoft anmelden', 'hbaes-azuresync' )
			);
		}

		// Ohne SSO gibt es nur das Formular, sonst wäre der Block leer.
		$passwort = $sso ? $a['passwort'] : 'immer';
		if ( 'nie' !== $passwort ) {
			$formular  = wp_login_form(
				array(
					'echo'           => false,
					'redirect'       => $ziel,
					'remember'       => $a['merken'],
					'form_id'        => 'hbaes-azuresync-anmeldung-' . $nummer,
					'id_username'    => 'hbaes-azuresync-benutzer-' . $nummer,
					'id_password'    => 'hbaes-azuresync-passwort-' . $nummer,
					'id_remember'    => 'hbaes-azuresync-merken-' . $nummer,
					'id_submit'      => 'hbaes-azuresync-senden-' . $nummer,
					'label_username' => __( 'Benutzername oder E-Mail-Adresse', 'hbaes-azuresync' ),
				)
			);
			$formular .= sprintf(
				'<p class="hbaes-azuresync-anmeldung-vergessen"><a href="%1$s">%2$s</a></p>',
				esc_url( wp_lostpassword_url( $ziel ) ),
				esc_html__( 'Passwort vergessen?', 'hbaes-azuresync' )
			);
			if ( $sso ) {
				$teile[] = '<div class="hbaes-azuresync-sso-trenner">' . esc_html__( 'oder', 'hbaes-azuresync' ) . '</div>';
			}
			$teile[] = 'aufklappbar' === $passwort
				? '<details class="hbaes-azuresync-anmeldung-passwort"><summary>' . esc_html__( 'Mit Benutzername und Passwort anmelden', 'hbaes-azuresync' ) . '</summary>' . $formular . '</details>'
				: '<div class="hbaes-azuresync-anmeldung-passwort">' . $formular . '</div>';
		}

		return '<div ' . get_block_wrapper_attributes() . '>' . implode( '', $teile ) . '</div>';
	}

	/**
	 * Setzt die Nummerierung zurück (Tests).
	 *
	 * @return void
	 */
	public static function nummer_zuruecksetzen(): void {
		self::$nummer = 0;
	}
}
