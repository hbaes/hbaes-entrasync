<?php
/**
 * Fehler bei der Anmeldung an oder Abfrage von Microsoft Graph.
 *
 * @package HbaesAzureSync
 */

namespace Hbaes\AzureSync;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Code = HTTP-Status (0 bei Verbindungsfehlern).
 */
final class GraphFehler extends \RuntimeException {
}
