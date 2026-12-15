<?php
/**
 * Plugin Name:       Azure-Sync
 * Description:       Synchronisiert WordPress-Benutzer mit Microsoft Entra ID (Azure AD) über Microsoft Graph.
 * Version:           1.15.0
 * Requires at least: 6.8
 * Requires PHP:      8.2
 * Requires Plugins:  members
 * Author:            Harald Bäs-Fischlmair
 * Author URI:        https://cdata.de
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       hbaes-azuresync
 * Domain Path:       /languages
 *
 * @package HbaesAzureSync
 */

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'HBAES_AZURESYNC_VERSION', '1.15.0' );
define( 'HBAES_AZURESYNC_FILE', __FILE__ );
define( 'HBAES_AZURESYNC_DIR', plugin_dir_path( __FILE__ ) );

require_once HBAES_AZURESYNC_DIR . 'src/autoload.php';

register_activation_hook( __FILE__, array( \Hbaes\AzureSync\Plugin::instanz(), 'aktivieren' ) );
register_deactivation_hook( __FILE__, array( \Hbaes\AzureSync\Plugin::instanz(), 'deaktivieren' ) );

\Hbaes\AzureSync\Plugin::instanz()->starten();
