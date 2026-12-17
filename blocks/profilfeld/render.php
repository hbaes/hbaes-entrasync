<?php
/**
 * Ausgabe eines Unterblocks „Entra-Profilfeld“. WordPress stellt $attributes und $block bereit.
 *
 * @package HbaesEntraSync
 */

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

echo \Hbaes\EntraSync\Profilblock::feld_html( $attributes, $block ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- In Profilblock escaped.
