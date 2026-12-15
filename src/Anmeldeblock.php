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

	/** Verstecktes Feld im Formular: Nummer des Blocks, markiert die Anmeldung als aus dem Block. */
	public const FELD_BLOCK = 'hbaes_azuresync_block';

	/** Verstecktes Feld im Formular: Seite mit dem Block (Rücksprung bei Fehlern). */
	public const FELD_ZURUECK = 'hbaes_azuresync_zurueck';

	/** GET-Parameter mit dem Fehlercode nach einer gescheiterten Anmeldung. */
	public const PARAMETER_FEHLER = 'azuresync_anmeldung';

	/** GET-Parameter mit der Nummer des Blocks, der die Meldung zeigt. */
	public const PARAMETER_BLOCK = 'azuresync_block';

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
		add_action( 'login_form_login', array( $this, 'anmelden' ) );
	}

	/**
	 * Anmeldung aus dem Block (wp-login.php, POST mit FELD_BLOCK): wie wp-login.php über wp_signon(), aber bei Fehlern
	 * zurück auf die Seite mit dem Block statt auf wp-login.php.
	 *
	 * @return void
	 */
	public function anmelden(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Wie das Anmeldeformular von WordPress (ohne Nonce).
		if ( 'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) || ! isset( $_POST[ self::FELD_BLOCK ] ) ) {
			return;
		}
		$ziel = self::verarbeiten( wp_unslash( $_POST ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		wp_safe_redirect( $ziel );
		exit;
	}

	/**
	 * Meldet an und liefert die Adresse für die Weiterleitung: bei Erfolg das Ziel (Filter login_redirect), sonst die
	 * Seite mit dem Block samt Fehlercode.
	 *
	 * @param array<string, mixed> $post Formulardaten (ohne Slashes).
	 * @return string
	 */
	public static function verarbeiten( array $post ): string {
		$nummer  = max( 1, absint( $post[ self::FELD_BLOCK ] ?? 1 ) );
		$zurueck = wp_validate_redirect( esc_url_raw( (string) ( $post[ self::FELD_ZURUECK ] ?? '' ) ), home_url( '/' ) );
		$zurueck = remove_query_arg( array( self::PARAMETER_FEHLER, self::PARAMETER_BLOCK ), $zurueck );
		$ziel    = wp_validate_redirect( esc_url_raw( (string) ( $post['redirect_to'] ?? '' ) ), $zurueck );

		$benutzer = wp_signon(
			array(
				'user_login'    => sanitize_user( (string) ( $post['log'] ?? '' ) ),
				'user_password' => (string) ( $post['pwd'] ?? '' ),
				'remember'      => ! empty( $post['rememberme'] ),
			),
			is_ssl()
		);
		if ( is_wp_error( $benutzer ) ) {
			return add_query_arg(
				array(
					self::PARAMETER_FEHLER => self::fehlercode( $benutzer ),
					self::PARAMETER_BLOCK  => $nummer,
				),
				$zurueck
			) . '#hbaes-azuresync-fehler-' . $nummer;
		}
		/** Dieser Filter ist in wp-login.php dokumentiert. */
		$ziel = (string) apply_filters( 'login_redirect', $ziel, $ziel, $benutzer ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Kern-Hook.
		return wp_validate_redirect( $ziel, $zurueck );
	}

	/**
	 * Fehlercode für die Adresse (nur feste Codes, nie Text aus der Anmeldung).
	 *
	 * @param \WP_Error $fehler Fehler von wp_signon().
	 * @return string
	 */
	public static function fehlercode( \WP_Error $fehler ): string {
		$codes = $fehler->get_error_codes();
		if ( in_array( 'hbaes_azuresync_deaktiviert', $codes, true ) ) {
			return 'deaktiviert';
		}
		if ( array_intersect( array( 'empty_username', 'empty_password' ), $codes ) ) {
			return 'leer';
		}
		if ( array_intersect( array( 'invalid_username', 'invalid_email', 'incorrect_password' ), $codes ) ) {
			return 'falsch';
		}
		return 'fehler';
	}

	/**
	 * Text zu einem Fehlercode.
	 *
	 * @param string $code Fehlercode aus fehlercode().
	 * @return string
	 */
	public static function meldung( string $code ): string {
		return match ( $code ) {
			'leer'        => __( 'Bitte Benutzername und Passwort eingeben.', 'hbaes-azuresync' ),
			'falsch'      => __( 'Benutzername oder Passwort ist falsch.', 'hbaes-azuresync' ),
			'deaktiviert' => __( 'Dieses Konto ist in Microsoft Entra ID deaktiviert.', 'hbaes-azuresync' ),
			'fehler'      => __( 'Die Anmeldung ist fehlgeschlagen. Bitte erneut versuchen.', 'hbaes-azuresync' ),
			default       => '',
		};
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
		// Fehlercode einer vorherigen Anmeldung nicht ins Ziel übernehmen.
		return self::vorschau() ? home_url( '/' ) : remove_query_arg( array( self::PARAMETER_FEHLER, self::PARAMETER_BLOCK ), home_url( $pfad ) );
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

		// Meldung nach einer gescheiterten Anmeldung aus diesem Block (feste Texte, nie Text aus der Adresse).
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Nur Anzeige.
		$meldung = isset( $_GET[ self::PARAMETER_FEHLER ], $_GET[ self::PARAMETER_BLOCK ] ) && absint( $_GET[ self::PARAMETER_BLOCK ] ) === $nummer
			? self::meldung( sanitize_key( wp_unslash( $_GET[ self::PARAMETER_FEHLER ] ) ) )
			: '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( '' !== $meldung ) {
			$teile[] = '<div class="hbaes-azuresync-anmeldung-fehler" id="hbaes-azuresync-fehler-' . $nummer . '" role="alert">' . esc_html( $meldung ) . '</div>';
		}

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
			$formular = wp_login_form(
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
			// Markierung und Rücksprung: Fehler landen wieder auf dieser Seite (Anmeldeblock::anmelden()).
			$formular  = str_replace(
				'</form>',
				'<input type="hidden" name="' . esc_attr( self::FELD_BLOCK ) . '" value="' . esc_attr( (string) $nummer ) . '">'
					. '<input type="hidden" name="' . esc_attr( self::FELD_ZURUECK ) . '" value="' . esc_url( self::ziel( '' ) ) . '"></form>',
				$formular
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
				? '<details class="hbaes-azuresync-anmeldung-passwort"' . ( '' !== $meldung ? ' open' : '' ) . '><summary>' . esc_html__( 'Mit Benutzername und Passwort anmelden', 'hbaes-azuresync' ) . '</summary>' . $formular . '</details>'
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
