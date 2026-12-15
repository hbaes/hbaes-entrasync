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
 * abgefangene Codes. Das ID-Token wird mit den Schlüsseln des Mandanten (JWKS, RS256) geprüft, dazu aud, iss, tid, exp,
 * nbf und nonce.
 *
 * Abmeldung in beide Richtungen (Option sso_abmelden): Wer sich per SSO angemeldet hat und sich in WordPress abmeldet,
 * wird zu Microsoft weitergeleitet und dort abgemeldet. Meldet man sich bei Microsoft ab, ruft Microsoft die
 * Front-Channel-Logout-URL mit der Sitzungs-ID (sid) auf, die WordPress-Sitzungen dieser sid werden beendet.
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

	/** Aktion auf wp-login.php für den Front-Channel-Logout von Microsoft. */
	public const AKTION_ABMELDEN = 'azuresync_abmelden';

	/** Cookie: diese Sitzung ist per SSO entstanden (für die Abmeldung bei Microsoft). */
	public const COOKIE_SITZUNG = 'hbaes_azuresync_sso_sitzung';

	/** Benutzer-Meta (mehrfach): Sitzungs-IDs (sid) von Microsoft, für den Front-Channel-Logout. */
	public const META_SID = 'hbaes_azuresync_sso_sid';

	/** Schlüssel der sid in den Sitzungsdaten von WordPress (WP_Session_Tokens). */
	public const SITZUNG_SID = 'hbaes_azuresync_sid';

	/** Höchstens so viele sid je Benutzer merken. */
	private const MAX_SIDS = 20;

	/**
	 * Die sid der gerade entstehenden Sitzung (für attach_session_information).
	 *
	 * @var string
	 */
	private string $neue_sid = '';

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
		add_filter( 'login_body_class', array( $this, 'body_klasse' ), 10, 2 );
		add_action( 'login_form_' . self::AKTION, array( $this, 'behandeln' ) );
		add_filter( 'wp_login_errors', array( $this, 'fehler_anzeigen' ) );
		add_filter( 'attach_session_information', array( $this, 'sitzung_ergaenzen' ) );
		if ( $this->einstellungen->wert( 'sso_abmelden' ) ) {
			add_filter( 'logout_redirect', array( $this, 'abmelde_weiterleitung' ), 100, 1 );
			add_action( 'login_form_' . self::AKTION_ABMELDEN, array( $this, 'frontchannel_behandeln' ) );
		}
	}

	/**
	 * Abmelde-Ziel nach der Abmeldung bei Microsoft (post_logout_redirect_uri). Muss in der App-Registrierung als
	 * Redirect-URI eingetragen sein.
	 *
	 * @return string
	 */
	public static function abmelde_ziel(): string {
		return add_query_arg( 'loggedout', 'true', site_url( 'wp-login.php', 'login' ) );
	}

	/**
	 * Front-Channel-Logout-URL, die in der App-Registrierung einzutragen ist.
	 *
	 * @return string
	 */
	public static function abmelde_uri(): string {
		return add_query_arg( 'action', self::AKTION_ABMELDEN, site_url( 'wp-login.php', 'login' ) );
	}

	/**
	 * Filter attach_session_information: merkt die sid der SSO-Anmeldung in der neuen WordPress-Sitzung.
	 *
	 * @param array<string, mixed> $info Sitzungsdaten.
	 * @return array<string, mixed>
	 */
	public function sitzung_ergaenzen( $info ) {
		if ( '' !== $this->neue_sid && is_array( $info ) ) {
			$info[ self::SITZUNG_SID ] = $this->neue_sid;
		}
		return $info;
	}

	/**
	 * Filter logout_redirect: Wer sich per SSO angemeldet hat, wird nach der Abmeldung in WordPress zu Microsoft
	 * weitergeleitet und dort ebenfalls abgemeldet. Danach geht es zurück auf abmelde_ziel().
	 *
	 * @param string $ziel Ziel von WordPress.
	 * @return string
	 */
	public function abmelde_weiterleitung( $ziel ) {
		if ( empty( $_COOKIE[ self::COOKIE_SITZUNG ] ) ) {
			return $ziel;
		}
		unset( $_COOKIE[ self::COOKIE_SITZUNG ] );
		$this->sitzungscookie_setzen( false );
		// wp-login.php leitet mit wp_safe_redirect() weiter, das braucht den Host von Microsoft als erlaubtes Ziel.
		add_filter( 'allowed_redirect_hosts', static fn( $hosts ) => array_merge( (array) $hosts, array( 'login.microsoftonline.com' ) ) );
		return add_query_arg(
			'post_logout_redirect_uri',
			rawurlencode( self::abmelde_ziel() ),
			'https://login.microsoftonline.com/' . rawurlencode( (string) $this->einstellungen->wert( 'mandant_id' ) ) . '/oauth2/v2.0/logout'
		);
	}

	/**
	 * Behandelt wp-login.php?action=azuresync_abmelden (Front-Channel-Logout, Aufruf durch Microsoft im iframe).
	 *
	 * @return void
	 */
	public function frontchannel_behandeln(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Aufruf durch Microsoft, die sid ist das Geheimnis.
		$sid = isset( $_GET['sid'] ) ? sanitize_text_field( wp_unslash( $_GET['sid'] ) ) : '';
		$iss = isset( $_GET['iss'] ) ? esc_url_raw( wp_unslash( $_GET['iss'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$this->frontchannel_abmelden( $sid, $iss );
		nocache_headers();
		status_header( 200 );
		exit;
	}

	/**
	 * Beendet alle WordPress-Sitzungen mit einer sid von Microsoft.
	 *
	 * @param string $sid Sitzungs-ID aus dem Front-Channel-Logout.
	 * @param string $iss Aussteller (wenn angegeben, muss er von login.microsoftonline.com stammen).
	 * @return int Anzahl beendeter Sitzungen.
	 */
	public function frontchannel_abmelden( string $sid, string $iss = '' ): int {
		if ( '' === $sid || ( '' !== $iss && ! str_starts_with( $iss, 'https://login.microsoftonline.com/' ) ) ) {
			return 0;
		}
		$beendet  = 0;
		$benutzer = get_users(
			array(
				'meta_key'   => self::META_SID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $sid, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'fields'     => 'ID',
			)
		);
		foreach ( $benutzer as $id ) {
			$id = (int) $id;
			delete_user_meta( $id, self::META_SID, $sid );
			$sitzungen = get_user_meta( $id, 'session_tokens', true );
			if ( ! is_array( $sitzungen ) ) {
				continue;
			}
			$rest = array_filter( $sitzungen, static fn( $sitzung ) => ! is_array( $sitzung ) || ( $sitzung[ self::SITZUNG_SID ] ?? '' ) !== $sid );
			if ( count( $rest ) === count( $sitzungen ) ) {
				continue;
			}
			$beendet += count( $sitzungen ) - count( $rest );
			if ( $rest ) {
				update_user_meta( $id, 'session_tokens', $rest );
			} else {
				delete_user_meta( $id, 'session_tokens' );
			}
		}
		return $beendet;
	}

	/**
	 * Merkt sich die sid einer SSO-Anmeldung am Benutzer (höchstens MAX_SIDS, älteste fallen weg).
	 *
	 * @param int    $benutzer_id Benutzer-ID.
	 * @param string $sid         Sitzungs-ID.
	 * @return void
	 */
	public static function sid_merken( int $benutzer_id, string $sid ): void {
		if ( '' === $sid ) {
			return;
		}
		$alle = array_values( array_diff( array_map( 'strval', (array) get_user_meta( $benutzer_id, self::META_SID, false ) ), array( $sid ) ) );
		foreach ( array_slice( $alle, 0, max( 0, count( $alle ) - self::MAX_SIDS + 1 ) ) as $alt ) {
			delete_user_meta( $benutzer_id, self::META_SID, $alt );
		}
		add_user_meta( $benutzer_id, self::META_SID, $sid );
	}

	/**
	 * Setzt bzw. löscht das Cookie „per SSO angemeldet“ (Sitzungscookie, HttpOnly).
	 *
	 * @param bool $setzen Setzen oder löschen.
	 * @return void
	 */
	private function sitzungscookie_setzen( bool $setzen ): void {
		if ( headers_sent() ) {
			return;
		}
		setcookie(
			self::COOKIE_SITZUNG,
			$setzen ? '1' : '',
			array(
				'expires'  => $setzen ? 0 : time() - HOUR_IN_SECONDS,
				'path'     => COOKIEPATH,
				'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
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
		<div class="hbaes-azuresync-sso">
			<a class="hbaes-azuresync-sso-button" href="<?php echo esc_url( '' !== $ziel ? $url : self::redirect_uri() ); ?>">
				<svg xmlns="http://www.w3.org/2000/svg" width="21" height="21" viewBox="0 0 21 21" aria-hidden="true" focusable="false"><rect x="1" y="1" width="9" height="9" fill="#f25022"/><rect x="11" y="1" width="9" height="9" fill="#7fba00"/><rect x="1" y="11" width="9" height="9" fill="#00a4ef"/><rect x="11" y="11" width="9" height="9" fill="#ffb900"/></svg>
				<span><?php esc_html_e( 'Mit Microsoft anmelden', 'hbaes-azuresync' ); ?></span>
			</a>
			<div class="hbaes-azuresync-sso-trenner"><?php esc_html_e( 'oder', 'hbaes-azuresync' ); ?></div>
			<button type="button" class="button-link hbaes-azuresync-passwort-zeigen" aria-expanded="false"><?php esc_html_e( 'Mit Benutzername und Passwort anmelden', 'hbaes-azuresync' ); ?></button>
		</div>
		<script>
		( function () {
			var block = document.currentScript.previousElementSibling, form = block.parentNode;
			// Microsoft-Anmeldung an den Anfang des Formulars (ohne JavaScript bleibt sie unter dem Passwort).
			form.insertBefore( block, form.firstChild );
			block.querySelector( '.hbaes-azuresync-passwort-zeigen' ).addEventListener( 'click', function () {
				document.body.classList.remove( 'hbaes-azuresync-zu' );
				this.setAttribute( 'aria-expanded', 'true' );
				var feld = document.getElementById( 'user_login' );
				if ( feld ) {
					feld.focus();
				}
			} );
		} )();
		</script>
		<?php
	}

	/**
	 * Body-Klasse der Anmeldeseite: Passwortanmeldung zugeklappt (nur mit JavaScript, siehe CSS in Loginseite), außer
	 * nach einem gescheiterten Anmeldeversuch, bei Fehlern der SSO-Anmeldung, im Anmeldedialog (interim-login) und mit
	 * ?passwort=1.
	 *
	 * @param string[] $klassen Klassen.
	 * @param string   $aktion  Aktion von wp-login.php.
	 * @return string[]
	 */
	public function body_klasse( array $klassen, string $aktion ): array {
		if ( self::passwort_zuklappen( $aktion ) ) {
			$klassen[] = 'hbaes-azuresync-zu';
		}
		return $klassen;
	}

	/**
	 * Ob die Passwortanmeldung zugeklappt startet.
	 *
	 * @param string $aktion Aktion von wp-login.php.
	 * @return bool
	 */
	public static function passwort_zuklappen( string $aktion ): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Nur Darstellung.
		$offen = 'login' !== $aktion
			|| 'POST' === sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) )
			|| ! empty( $_REQUEST['interim-login'] )
			|| ! empty( $_GET['passwort'] )
			|| ! empty( $_GET[ self::FEHLER_PARAMETER ] );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return ! $offen;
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
		self::sid_merken( $benutzer->ID, $ergebnis['sid'] );
		$this->neue_sid = $ergebnis['sid'];
		wp_set_auth_cookie( $benutzer->ID, false, is_ssl() );
		$this->neue_sid = '';
		$this->sitzungscookie_setzen( true );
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
	 * @return array{benutzer: \WP_User, ziel: string, sid: string}|\WP_Error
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
			'sid'      => (string) ( $claims['sid'] ?? '' ),
		);
	}

	/**
	 * Prüft Signatur (RS256 mit den Schlüsseln des Mandanten) und Claims des ID-Tokens.
	 *
	 * @param string $jwt   ID-Token.
	 * @param string $nonce Erwartete nonce.
	 * @return array<string, mixed>|\WP_Error Claims oder Fehler 'sso_token'.
	 */
	public function id_token_pruefen( string $jwt, string $nonce ): array|\WP_Error {
		$teile  = explode( '.', $jwt );
		$claims = 3 === count( $teile ) ? json_decode( (string) self::base64url_dekodieren( $teile[1] ), true ) : null;
		if ( ! is_array( $claims ) || ! $this->signatur_gueltig( $teile ) ) {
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
	 * Prüft die Signatur eines JWT: Algorithmus RS256, Schlüssel-ID (kid) aus den JWKS des Mandanten. Fehlt die kid im
	 * Cache, werden die Schlüssel einmal neu geladen (Schlüsselwechsel bei Microsoft).
	 *
	 * @param string[] $teile Kopf, Nutzdaten, Signatur (Base64url).
	 * @return bool
	 */
	private function signatur_gueltig( array $teile ): bool {
		$kopf     = json_decode( (string) self::base64url_dekodieren( $teile[0] ), true );
		$signatur = self::base64url_dekodieren( $teile[2] );
		$kid      = is_array( $kopf ) ? (string) ( $kopf['kid'] ?? '' ) : '';
		if ( ! is_array( $kopf ) || 'RS256' !== ( $kopf['alg'] ?? '' ) || '' === $kid || false === $signatur || '' === $signatur ) {
			return false;
		}
		try {
			$schluessel = $this->graph->signaturschluessel();
			if ( ! isset( $schluessel[ $kid ] ) ) {
				$schluessel = $this->graph->signaturschluessel( true );
			}
		} catch ( GraphFehler ) {
			return false;
		}
		if ( ! isset( $schluessel[ $kid ] ) ) {
			return false;
		}
		$oeffentlich = openssl_pkey_get_public( $schluessel[ $kid ] );
		return false !== $oeffentlich && 1 === openssl_verify( $teile[0] . '.' . $teile[1], $signatur, $oeffentlich, OPENSSL_ALGO_SHA256 );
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
