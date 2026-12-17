<?php
/**
 * Ausgabe des Blocks „Entra-Profil“. WordPress stellt $attributes, $content und $block bereit.
 *
 * @package HbaesEntraSync
 */

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

echo \Hbaes\EntraSync\Profilblock::profil_html( $attributes, $content, $block ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Inhalt ist in Profilblock bzw. den Unterblöcken escaped.
