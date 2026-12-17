<?php
/**
 * Ausgabe des Blocks „Entra-Anmeldung“. WordPress stellt $attributes bereit.
 *
 * @package HbaesEntraSync
 */

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

echo \Hbaes\EntraSync\Anmeldeblock::html( $attributes ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- In Anmeldeblock escaped.
