<?php
/**
 * PSR-4-Autoloader für den Namespace Hbaes\AzureSync (src/). Ohne Composer, damit das Plugin ohne vendor/ läuft.
 *
 * @package HbaesAzureSync
 */

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

spl_autoload_register(
	static function ( string $klasse ): void {
		$praefix = 'Hbaes\\AzureSync\\';
		if ( ! str_starts_with( $klasse, $praefix ) ) {
			return;
		}
		$datei = __DIR__ . '/' . str_replace( '\\', '/', substr( $klasse, strlen( $praefix ) ) ) . '.php';
		if ( is_readable( $datei ) ) {
			require_once $datei;
		}
	}
);
