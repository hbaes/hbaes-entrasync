<?php
/**
 * Ausgabe des Blocks „Entra-Profilliste“. WordPress stellt $attributes bereit.
 *
 * @package HbaesAzureSync
 */

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

echo \Hbaes\AzureSync\Profilliste::html( $attributes ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- In Profilliste bzw. Profilblock escaped.
