<?php
/**
 * Erscheinungsbild der Anmeldeseite (wp-login.php): Logo der Site, Farben und Stil des Microsoft-Buttons.
 *
 * @package HbaesAzureSync
 */

namespace Hbaes\AzureSync;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Setzt Logo, Link und Farben der Anmeldeseite und liefert das CSS für den Button „Mit Microsoft anmelden“.
 */
final class Loginseite {

	/** Handle des Inline-Stylesheets. */
	public const HANDLE = 'hbaes-azuresync-login';

	/**
	 * Konstruktor.
	 *
	 * @param Einstellungen $einstellungen Einstellungen.
	 */
	public function __construct( private readonly Einstellungen $einstellungen ) {
	}

	/**
	 * Registriert die Hooks der Anmeldeseite.
	 *
	 * @return void
	 */
	public function registrieren(): void {
		add_action( 'login_enqueue_scripts', array( $this, 'stil' ) );
		if ( $this->einstellungen->wert( 'login_logo' ) ) {
			add_filter( 'login_headerurl', array( $this, 'logo_link' ) );
			add_filter( 'login_headertext', array( $this, 'logo_text' ) );
		}
	}

	/**
	 * Link des Logos: Startseite statt wordpress.org.
	 *
	 * @return string
	 */
	public function logo_link(): string {
		return home_url( '/' );
	}

	/**
	 * Text des Logos (für Screenreader): Name der Site.
	 *
	 * @return string
	 */
	public function logo_text(): string {
		return wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
	}

	/**
	 * Adresse des Logos: Website-Logo, sonst Website-Icon, sonst leer (WordPress-Logo bleibt).
	 *
	 * @return string
	 */
	public static function logo_url(): string {
		foreach ( array( (int) get_theme_mod( 'custom_logo' ), (int) get_option( 'site_logo' ) ) as $bild ) {
			if ( $bild > 0 ) {
				$url = wp_get_attachment_image_url( $bild, 'medium' );
				if ( $url ) {
					return (string) $url;
				}
			}
		}
		return (string) get_site_icon_url( 192 );
	}

	/**
	 * Adresse des Hintergrundbilds (volle Größe), leer ohne gültiges Bild.
	 *
	 * @param int $bild Anhang-ID.
	 * @return string
	 */
	public static function hintergrundbild_url( int $bild ): string {
		if ( $bild <= 0 || ! wp_attachment_is_image( $bild ) ) {
			return '';
		}
		return (string) wp_get_attachment_image_url( $bild, 'full' );
	}

	/**
	 * Hängt das CSS der Anmeldeseite ein.
	 *
	 * @return void
	 */
	public function stil(): void {
		wp_register_style( self::HANDLE, false, array( 'login' ), HBAES_AZURESYNC_VERSION );
		wp_enqueue_style( self::HANDLE );
		wp_add_inline_style( self::HANDLE, $this->css() );
	}

	/**
	 * CSS der Anmeldeseite: Microsoft-Button, Trenner, zugeklappte Passwortanmeldung, Logo und Farben.
	 *
	 * @return string
	 */
	public function css(): string {
		$css = '.hbaes-azuresync-sso{margin:0 0 16px}'
			. '.hbaes-azuresync-sso-button{display:flex;align-items:center;justify-content:center;gap:12px;box-sizing:border-box;width:100%;min-height:41px;padding:0 12px;background:#fff;border:1px solid #8c8c8c;border-radius:2px;color:#5e5e5e;font-family:"Segoe UI",system-ui,-apple-system,sans-serif;font-size:15px;font-weight:600;line-height:1.2;text-decoration:none}'
			. '.hbaes-azuresync-sso-button:hover{background:#f3f3f3;color:#5e5e5e}'
			. '.hbaes-azuresync-sso-button:focus{color:#5e5e5e;outline:2px solid #2271b1;outline-offset:2px;box-shadow:none}'
			. '.hbaes-azuresync-sso-button svg{flex:0 0 auto}'
			. '.hbaes-azuresync-sso-trenner{display:flex;align-items:center;gap:10px;margin:18px 0 0;color:#646970;font-size:13px}'
			. '.hbaes-azuresync-sso-trenner::before,.hbaes-azuresync-sso-trenner::after{content:"";flex:1;border-top:1px solid #dcdcde}'
			. '.hbaes-azuresync-passwort-zeigen{display:none}'
			. 'body.js.hbaes-azuresync-zu .hbaes-azuresync-passwort-zeigen{display:block;width:100%;margin-top:12px;text-align:center}'
			. 'body.js.hbaes-azuresync-zu #loginform>:not(.hbaes-azuresync-sso),body.js.hbaes-azuresync-zu #nav{display:none}'
			. 'body.js.hbaes-azuresync-zu .hbaes-azuresync-sso{margin-bottom:0}';

		if ( $this->einstellungen->wert( 'login_logo' ) ) {
			$logo = self::logo_url();
			if ( '' !== $logo ) {
				$css .= '.login h1 a{background-image:url("' . esc_url( $logo ) . '");background-size:contain;background-position:center;width:100%;max-width:320px;height:84px}';
			}
		}

		$hintergrund = (string) $this->einstellungen->wert( 'login_hintergrund' );
		$bild        = self::hintergrundbild_url( (int) $this->einstellungen->wert( 'login_hintergrundbild' ) );
		if ( '' !== $bild ) {
			// Bild füllt die Seite, die Farbe liegt darunter (sichtbar, solange das Bild lädt).
			$css .= 'body.login{background:' . ( '' !== $hintergrund ? $hintergrund : '#1d2327' ) . ' url("' . esc_url( $bild ) . '") center/cover no-repeat fixed}'
				// Links unter dem Kasten auf einer hellen Fläche, damit sie auf jedem Bild lesbar sind.
				. '.login #nav,.login #backtoblog,.login .privacy-policy-page-link,.login .language-switcher{box-sizing:border-box;background:rgba(255,255,255,.88);border-radius:2px}'
				. '.login #nav,.login #backtoblog{margin:12px 0 0;padding:10px 24px}'
				// „Passwort vergessen?“ und „Zurück zu …“ als eine Fläche (#nav fehlt bei zugeklappter Passwortanmeldung).
				. '.login #nav{padding-bottom:4px;border-radius:2px 2px 0 0}'
				. '.login #nav~#backtoblog{margin-top:0;padding-top:4px;border-radius:0 0 2px 2px}'
				. 'body.js.hbaes-azuresync-zu #backtoblog{margin-top:12px;padding-top:10px;border-radius:2px}'
				. '.login .privacy-policy-page-link{width:fit-content;margin:16px auto 0;padding:6px 12px}'
				. '.login .language-switcher{width:fit-content;margin:16px auto 0;padding:8px 12px}';
		} elseif ( '' !== $hintergrund ) {
			$css .= 'body.login{background:' . $hintergrund . '}';
			if ( self::dunkel( $hintergrund ) ) {
				// Links und Texte außerhalb des weißen Kastens lesbar halten.
				$css .= '.login #nav a,.login #backtoblog a,.login .privacy-policy-page-link a,.login #nav,.login .language-switcher label{color:#f0f0f1}'
					. '.login #nav a:hover,.login #backtoblog a:hover{color:#fff}';
			}
		}

		$akzent = (string) $this->einstellungen->wert( 'login_akzent' );
		if ( '' !== $akzent ) {
			$text = self::dunkel( $akzent ) ? '#fff' : '#1d2327';
			$css .= '.wp-core-ui .button-primary,.wp-core-ui .button-primary:hover,.wp-core-ui .button-primary:focus{background:' . $akzent . ';border-color:' . $akzent . ';color:' . $text . '}'
				. '.wp-core-ui .button-primary:hover{filter:brightness(.92)}'
				. '.login form a:not(.hbaes-azuresync-sso-button),.login .button-link,.login .message a,.login .notice a{color:' . $akzent . '}'
				. '.login input[type=text]:focus,.login input[type=password]:focus,.login input[type=email]:focus,.login input[type=checkbox]:focus{border-color:' . $akzent . ';box-shadow:0 0 0 1px ' . $akzent . '}'
				. '.hbaes-azuresync-sso-button:focus,.wp-core-ui .button-primary:focus{outline-color:' . $akzent . '}';
		}
		return $css;
	}

	/**
	 * Ob eine Farbe dunkel ist (weißer Text darauf erreicht 4,5:1 oder hat mehr Kontrast als schwarzer), für lesbaren Text darauf.
	 *
	 * @param string $farbe Farbe als #rrggbb oder #rgb.
	 * @return bool
	 */
	public static function dunkel( string $farbe ): bool {
		$hex = ltrim( $farbe, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		if ( 6 !== strlen( $hex ) || ! ctype_xdigit( $hex ) ) {
			return false;
		}
		$kanal        = static function ( string $teil ): float {
			$wert = hexdec( $teil ) / 255;
			return $wert <= 0.03928 ? $wert / 12.92 : ( ( $wert + 0.055 ) / 1.055 ) ** 2.4;
		};
		$leuchtdichte = 0.2126 * $kanal( substr( $hex, 0, 2 ) ) + 0.7152 * $kanal( substr( $hex, 2, 2 ) ) + 0.0722 * $kanal( substr( $hex, 4, 2 ) );
		// Weißer Text, wenn er WCAG AA (4,5:1) erreicht, sonst der Text mit dem höheren Kontrast.
		return 1.05 / ( $leuchtdichte + 0.05 ) >= 4.5 || $leuchtdichte < 0.179;
	}
}
