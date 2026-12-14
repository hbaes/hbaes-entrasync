<?php
/**
 * Anmeldung mit Microsoft (OpenID Connect, Authorization-Code-Flow mit PKCE).
 *
 * @package HbaesAzureSync
 */

namespace Hbaes\AzureSync;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Button „Mit Microsoft anmelden“ auf wp-login.php, Rückruf über wp-login.php?action=azuresync_sso.
 *
 * Sicherheit: state (Cookie + einmaliger Transient) gegen Login-CSRF, nonce im ID-Token gegen Replay, PKCE (S256) gegen
 * abgefangene Codes. Das ID-Token kommt direkt vom Token-Endpunkt des Mandanten (TLS, Client-Secret). Nach OpenID
 * Connect Core 3.1.3.7 ersetzt das die Signaturprüfung. Geprüft werden aud, iss, tid, exp, nbf und nonce.
 */
final class Sso {

	/** Aktion auf wp-login.php (Start und Rückruf). */
	public const AKTION = 'azuresync_sso';

	/** Cookie mit dem state (bindet den Rückruf an den Browser, der die Anmeldung gestartet hat). */
	public const COOKIE = 'hbaes_azuresync_sso';

	/** Präfix des Transients je state (Verifier, nonce, Ziel). */
	private const TRANSIENT = 'hbaes_azuresync_sso_';

	/** So lange darf die Anmeldung bei Microsoft dauern. */
	private const GUELTIGKEIT = 10 * MINUTE_IN_SECONDS;

	/** Erlaubte Uhrenabweichung bei exp/nbf. */
	private const TOLERANZ = 5 * MINUTE_IN_SECONDS;

	/** Query-Parameter für Fehlermeldungen auf wp-login.php. */
	private const FEHLER_PARAMETER = 'azuresync_fehler';

	/**
	 * Konstruktor.
	 *
	 * @param Einstellungen    $einstellungen    Einstellungen.
	 * @param GraphClient      $graph            Graph-Client.
	 * @param Synchronisierung $synchronisierung Synchronisierung (Konto anlegen bzw. verknüpfen).
	 */
	public function __construct(
		private readonly Einstellungen $einstellungen,
		private readonly GraphClient $graph,
		private readonly Synchronisierung $synchronisierung
	) {
	}

	/**
	 * Registriert die Hooks (nur wenn SSO eingeschaltet ist und die Zugangsdaten vollständig sind).
	 *
	 * @return void
	 */
	public function registrieren(): void {
		if ( ! $this->aktiv() ) {
			return;
		}
		add_action( 'login_form', array( $this, 'button' ) );
		add_action( 'login_form_' . self::AKTION, array( $this, 'behandeln' ) );
		add_filter( 'wp_login_errors', array( $this, 'fehler_anzeigen' ) );
	}

	/**
	 * Ob SSO aktiv ist.
	 *
	 * @return bool
	 */
	public function aktiv(): bool {
		return (bool) $this->einstellungen->wert( 'sso_aktiv' ) && $this->einstellungen->vollstaendig();
	}

	/**
	 * Redirect-URI, die in der App-Registrierung (Plattform „Web“) eingetragen sein muss.
	 *
	 * @return string
	 */
	public static function redirect_uri(): string {
		return add_query_arg( 'action', self::AKTION, site_url( 'wp-login.php', 'login' ) );
	}

	/**
	 * Button unter dem Anmeldeformular.
	 *
	 * @return void
	 */
	public function button(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nur Weitergabe des Ziels, wird beim Rückruf geprüft.
		$ziel = isset( $_REQUEST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ) : '';
		$url  = add_query_arg( 'redirect_to', rawurlencode( $ziel ), self::redirect_uri() );
		?>
		<p class="hbaes-azuresync-sso" style="margin:0 0 16px;text-align:center">
			<a class="button button-large" style="width:100%;text-align:center" href="<?php echo esc_url( '' !== $ziel ? $url : self::redirect_uri() ); ?>">
				<?php esc_html_e( 'Mit Microsoft anmelden', 'hbaes-azuresync' ); ?>
			</a>
		</p>
		<p style="margin:0 0 16px;text-align:center;color:#646970"><?php esc_html_e( 'oder mit Benutzername und Passwort:', 'hbaes-azuresync' ); ?></p>
		<?php
	}

	/**
	 * Behandelt wp-login.php?action=azuresync_sso: ohne code → Weiterleitung zu Microsoft, mit code/error → Rückruf.
	 *
	 * @return void
	 */
	public function behandeln(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- state (Cookie + Transient) ersetzt die Nonce.
		$get = array_map( static fn( $wert ) => is_string( $wert ) ? sanitize_text_field( wp_unslash( $wert ) ) : '', $_GET );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! isset( $get['code'] ) && ! isset( $get['error'] ) ) {
			$start = $this->start( isset( $_GET['redirect_to'] ) ? esc_url_raw( wp_unslash( $_GET['redirect_to'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$this->cookie_setzen( $start['state'], time() + self::GUELTIGKEIT );
			wp_redirect( $start['url'] ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Externe Microsoft-URL.
			exit;
		}

		$cookie = isset( $_COOKIE[ self::COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '';
		$this->cookie_setzen( '', time() - HOUR_IN_SECONDS );
		$ergebnis = $this->rueckruf( $get, $cookie );

		if ( is_wp_error( $ergebnis ) ) {
			wp_safe_redirect( add_query_arg( self::FEHLER_PARAMETER, $ergebnis->get_error_code(), wp_login_url() ) );
			exit;
		}

		$benutzer = $ergebnis['benutzer'];
		wp_set_current_user( $benutzer->ID );
		wp_set_auth_cookie( $benutzer->ID, false, is_ssl() );
		/** Dokumentiert in wp-includes/user.php (löst u. a. den Einzelabgleich aus). */
		do_action( 'wp_login', $benutzer->user_login, $benutzer ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Kern-Hook.

		/** Dokumentiert in wp-login.php. */
		$ziel = apply_filters( 'login_redirect', $ergebnis['ziel'], $ergebnis['ziel'], $benutzer ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Kern-Hook.
		wp_safe_redirect( self::ziel( (string) $ziel, $benutzer ) );
		exit;
	}

	/**
	 * Ziel nach der Anmeldung wie in wp-login.php: geprüftes redirect_to, sonst Backend, ohne edit_posts das Profil,
	 * ohne read die Startseite. Nie leer (wp_validate_redirect( '' ) liefert '', wp_redirect( '' ) leitet nicht weiter).
	 *
	 * @param string        $ziel     Gewünschtes Ziel.
	 * @param \WP_User|null $benutzer Angemeldeter Benutzer.
	 * @return string
	 */
	public static function ziel( string $ziel, ?\WP_User $benutzer = null ): string {
		$ziel = '' !== trim( $ziel ) ? wp_validate_redirect( $ziel, '' ) : '';
		if ( '' === $ziel || admin_url() === $ziel ) {
			$ziel = admin_url();
			if ( $benutzer && ! $benutzer->has_cap( 'edit_posts' ) ) {
				$ziel = $benutzer->has_cap( 'read' ) ? admin_url( 'profile.php' ) : home_url( '/' );
			}
		}
		return $ziel;
	}

	/**
	 * Erzeugt state, nonce und PKCE-Verifier, merkt sie sich und liefert die Autorisierungs-URL.
	 *
	 * @param string $ziel Ziel nach der Anmeldung (redirect_to).
	 * @return array{url: string, state: string}
	 */
	public function start( string $ziel ): array {
		$state    = wp_generate_password( 32, false, false );
		$nonce    = wp_generate_password( 32, false, false );
		$verifier = wp_generate_password( 64, false, false );
		set_transient(
			self::TRANSIENT . $state,
			array(
				'nonce'    => $nonce,
				'verifier' => $verifier,
				'ziel'     => '' !== trim( $ziel ) ? wp_validate_redirect( $ziel, '' ) : '',
			),
			self::GUELTIGKEIT
		);

		$url = add_query_arg(
			array_map(
				'rawurlencode',
				array(
					'client_id'             => (string) $this->einstellungen->wert( 'client_id' ),
					'response_type'         => 'code',
					'response_mode'         => 'query',
					'redirect_uri'          => self::redirect_uri(),
					'scope'                 => 'openid profile email',
					'state'                 => $state,
					'nonce'                 => $nonce,
					'code_challenge'        => self::base64url( hash( 'sha256', $verifier, true ) ),
					'code_challenge_method' => 'S256',
					'prompt'                => 'select_account',
				)
			),
			$this->graph->anmelde_url( 'authorize' )
		);
		return array(
			'url'   => $url,
			'state' => $state,
		);
	}

	/**
	 * Verarbeitet den Rückruf von Microsoft.
	 *
	 * @param array<string, string> $get    Query-Parameter (code, state oder error).
	 * @param string                $cookie state aus dem Cookie.
	 * @return array{benutzer: \WP_User, ziel: string}|\WP_Error
	 */
	public function rueckruf( array $get, string $cookie ): array|\WP_Error {
		$state = (string) ( $get['state'] ?? '' );
		$daten = '' !== $state ? get_transient( self::TRANSIENT . $state ) : false;
		if ( '' !== $state ) {
			delete_transient( self::TRANSIENT . $state ); // Nur einmal verwendbar.
		}
		if ( ! is_array( $daten ) || '' === $cookie || ! hash_equals( $state, $cookie ) ) {
			return new \WP_Error( 'sso_status' );
		}
		if ( isset( $get['error'] ) ) {
			return new \WP_Error( 'sso_microsoft' );
		}

		try {
			$id_token = $this->graph->code_einloesen( (string) ( $get['code'] ?? '' ), (string) $daten['verifier'], self::redirect_uri() );
		} catch ( GraphFehler ) {
			return new \WP_Error( 'sso_token' );
		}
		$claims = $this->id_token_pruefen( $id_token, (string) $daten['nonce'] );
		if ( is_wp_error( $claims ) ) {
			return $claims;
		}

		$benutzer = $this->synchronisierung->sso_benutzer( (string) $claims['oid'] );
		if ( is_wp_error( $benutzer ) ) {
			return $benutzer;
		}
		return array(
			'benutzer' => $benutzer,
			'ziel'     => (string) $daten['ziel'],
		);
	}

	/**
	 * Prüft die Claims des ID-Tokens.
	 *
	 * @param string $jwt   ID-Token.
	 * @param string $nonce Erwartete nonce.
	 * @return array<string, mixed>|\WP_Error Claims oder Fehler 'sso_token'.
	 */
	public function id_token_pruefen( string $jwt, string $nonce ): array|\WP_Error {
		$teile  = explode( '.', $jwt );
		$claims = 3 === count( $teile ) ? json_decode( (string) self::base64url_dekodieren( $teile[1] ), true ) : null;
		if ( ! is_array( $claims ) ) {
			return new \WP_Error( 'sso_token' );
		}

		$tid     = (string) ( $claims['tid'] ?? '' );
		$mandant = strtolower( (string) $this->einstellungen->wert( 'mandant_id' ) );
		$jetzt   = time();
		$gueltig = '' !== $tid
			&& ( $claims['aud'] ?? '' ) === (string) $this->einstellungen->wert( 'client_id' )
			&& ( $claims['iss'] ?? '' ) === 'https://login.microsoftonline.com/' . $tid . '/v2.0'
			// Ist der Mandant als GUID eingetragen, muss er passen. Eine Domäne kann hier nicht verglichen werden, der
			// Token-Endpunkt ist dann aber schon mandantenspezifisch.
			&& ( ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $mandant ) || strtolower( $tid ) === $mandant )
			&& (int) ( $claims['exp'] ?? 0 ) >= $jetzt - self::TOLERANZ
			&& (int) ( $claims['nbf'] ?? 0 ) <= $jetzt + self::TOLERANZ
			&& '' !== $nonce && hash_equals( $nonce, (string) ( $claims['nonce'] ?? '' ) )
			&& '' !== (string) ( $claims['oid'] ?? '' );

		return $gueltig ? $claims : new \WP_Error( 'sso_token' );
	}

	/**
	 * Fehlermeldung auf wp-login.php nach einem gescheiterten Rückruf.
	 *
	 * @param \WP_Error $fehler Fehler der Anmeldeseite.
	 * @return \WP_Error
	 */
	public function fehler_anzeigen( $fehler ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nur Anzeige eines festen Textes.
		$code = isset( $_GET[ self::FEHLER_PARAMETER ] ) ? sanitize_key( wp_unslash( $_GET[ self::FEHLER_PARAMETER ] ) ) : '';
		$text = self::meldung( $code );
		if ( '' !== $text && $fehler instanceof \WP_Error ) {
			$fehler->add( 'hbaes_azuresync_' . $code, $text );
		}
		return $fehler;
	}

	/**
	 * Text zu einem Fehlercode.
	 *
	 * @param string $code Fehlercode.
	 * @return string
	 */
	public static function meldung( string $code ): string {
		return match ( $code ) {
			'sso_status'       => __( 'Die Anmeldung mit Microsoft ist abgelaufen oder ungültig. Bitte erneut versuchen.', 'hbaes-azuresync' ),
			'sso_microsoft'    => __( 'Die Anmeldung bei Microsoft wurde abgebrochen oder abgelehnt.', 'hbaes-azuresync' ),
			'sso_token'        => __( 'Die Antwort von Microsoft konnte nicht bestätigt werden.', 'hbaes-azuresync' ),
			'sso_kein_konto'   => __( 'Für dieses Microsoft-Konto gibt es kein WordPress-Konto.', 'hbaes-azuresync' ),
			'sso_deaktiviert'  => __( 'Dieses Konto ist in Microsoft Entra ID deaktiviert.', 'hbaes-azuresync' ),
			'sso_nicht_verfuegbar' => __( 'Microsoft Entra ID ist gerade nicht erreichbar. Bitte später erneut versuchen.', 'hbaes-azuresync' ),
			default            => '',
		};
	}

	/**
	 * Setzt bzw. löscht das state-Cookie (nur für wp-login.php, HttpOnly, SameSite=Lax für den Rückruf von Microsoft).
	 *
	 * @param string $wert    state.
	 * @param int    $ablauf  Ablaufzeit.
	 * @return void
	 */
	private function cookie_setzen( string $wert, int $ablauf ): void {
		if ( headers_sent() ) {
			return;
		}
		setcookie(
			self::COOKIE,
			$wert,
			array(
				'expires'  => $ablauf,
				'path'     => SITECOOKIEPATH,
				'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}

	/**
	 * Base64url ohne Padding.
	 *
	 * @param string $daten Binärdaten.
	 * @return string
	 */
	private static function base64url( string $daten ): string {
		return rtrim( strtr( base64_encode( $daten ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Dekodiert Base64url.
	 *
	 * @param string $text Base64url-Text.
	 * @return string|false
	 */
	private static function base64url_dekodieren( string $text ): string|false {
		return base64_decode( strtr( $text, '-_', '+/' ) . str_repeat( '=', ( 4 - strlen( $text ) % 4 ) % 4 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
	}
}
