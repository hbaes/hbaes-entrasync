<?php
/**
 * Hinweis nach dem Update von 2.x: Der Mailversand über Graph ist jetzt ein eigenes Plugin.
 *
 * @package HbaesEntraSync
 */

namespace Hbaes\EntraSync\Admin;

use Hbaes\EntraSync\Einstellungen;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Erscheint nur, wenn der Versand über Graph in 2.x eingeschaltet war und Graph Mail for Microsoft Entra ID nicht aktiv
 * ist. Sonst fiele nicht auf, dass WordPress wieder über den Server sendet. Lässt sich ausblenden.
 */
final class Mailhinweis {

	/** Merker: ausgeblendet. */
	public const OPTION = 'hbaes_entrasync_mailhinweis_aus';

	/** Plugin, das den Mailversand übernimmt. */
	public const PLUGIN = 'hbaes-entra-graphmail/hbaes-entra-graphmail.php';

	private const AKTION = 'hbaes_entrasync_mailhinweis';

	/**
	 * Konstruktor.
	 *
	 * @param Einstellungen $einstellungen Einstellungen.
	 */
	public function __construct( private readonly Einstellungen $einstellungen ) {}

	/**
	 * Registriert die Hooks.
	 *
	 * @return void
	 */
	public function registrieren(): void {
		add_action( 'admin_notices', array( $this, 'anzeigen' ) );
		add_action( 'admin_post_' . self::AKTION, array( $this, 'ausblenden' ) );
	}

	/**
	 * Ob der Hinweis nötig ist.
	 *
	 * @param bool $graphmail_aktiv Ob Graph Mail for Microsoft Entra ID aktiv ist.
	 * @return bool
	 */
	public function noetig( bool $graphmail_aktiv ): bool {
		return ! $graphmail_aktiv && $this->einstellungen->alter_mailversand() && ! get_option( self::OPTION );
	}

	/**
	 * Gibt den Hinweis aus (nur für Benutzer, die Plugins aktivieren dürfen).
	 *
	 * @return void
	 */
	public function anzeigen(): void {
		if ( ! current_user_can( 'activate_plugins' ) || ! $this->noetig( defined( 'HBAES_ENTRA_GRAPHMAIL_VERSION' ) ) ) {
			return;
		}
		$text = file_exists( WP_PLUGIN_DIR . '/' . self::PLUGIN )
			? __( 'Bitte das Plugin Graph Mail for Microsoft Entra ID aktivieren.', 'hbaes-entrasync' )
			: __( 'Bitte das Plugin Graph Mail for Microsoft Entra ID installieren und aktivieren.', 'hbaes-entrasync' );
		printf(
			'<div class="notice notice-warning"><p>%1$s %2$s %3$s</p><p><a href="%4$s">%5$s</a> | <a href="%6$s">%7$s</a></p></div>',
			esc_html__( 'Sync for Microsoft Entra ID verschickt ab Version 3 keine Mails mehr über Microsoft Graph, WordPress sendet sie wieder über den Server.', 'hbaes-entrasync' ),
			esc_html( $text ),
			esc_html__( 'Es übernimmt Einstellungen, Mail-Protokoll und nicht zugestellte Mails automatisch.', 'hbaes-entrasync' ),
			esc_url( admin_url( 'plugins.php' ) ),
			esc_html__( 'Zu den Plugins', 'hbaes-entrasync' ),
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::AKTION ), self::AKTION ) ),
			esc_html__( 'Nicht mehr anzeigen', 'hbaes-entrasync' )
		);
	}

	/**
	 * Blendet den Hinweis dauerhaft aus (admin-post.php).
	 *
	 * @return void
	 */
	public function ausblenden(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			wp_die( esc_html__( 'Keine Berechtigung.', 'hbaes-entrasync' ), 403 );
		}
		check_admin_referer( self::AKTION );
		update_option( self::OPTION, 1, false );
		$zurueck = wp_get_referer();
		wp_safe_redirect( $zurueck ? $zurueck : admin_url() );
		exit;
	}
}
