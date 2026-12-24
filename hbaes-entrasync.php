<?php
/**
 * Plugin Name:       Sync for Microsoft Entra ID
 * Description:       Synchronisiert WordPress-Benutzer mit Microsoft Entra ID (Azure AD) über Microsoft Graph.
 * Version:           3.3.1
 * Requires at least: 6.8
 * Requires PHP:      8.2
 * Requires Plugins:  members
 * Author:            Harald Bäs-Fischlmair
 * Author URI:        https://cdata.de
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       hbaes-entrasync
 * Domain Path:       /languages
 *
 * @package HbaesEntraSync
 */

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'HBAES_ENTRASYNC_VERSION', '3.3.1' );
define( 'HBAES_ENTRASYNC_FILE', __FILE__ );
define( 'HBAES_ENTRASYNC_DIR', plugin_dir_path( __FILE__ ) );

require_once HBAES_ENTRASYNC_DIR . 'src/autoload.php';

register_activation_hook( __FILE__, array( \Hbaes\EntraSync\Plugin::instanz(), 'aktivieren' ) );
register_deactivation_hook( __FILE__, array( \Hbaes\EntraSync\Plugin::instanz(), 'deaktivieren' ) );

\Hbaes\EntraSync\Plugin::instanz()->starten();
