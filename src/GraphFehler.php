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

	/**
	 * Konstruktor.
	 *
	 * @param string          $message         Meldung.
	 * @param int             $code            HTTP-Status (0 bei Verbindungsfehlern).
	 * @param \Throwable|null $previous        Ursache.
	 * @param int             $wiederholen_nach Sekunden, nach denen Graph einen neuen Versuch erlaubt (Drosselung mit
	 *                                         langem Retry-After), 0 = unbekannt bzw. kein Abbruch wegen Drosselung.
	 */
	public function __construct( string $message = '', int $code = 0, ?\Throwable $previous = null, private readonly int $wiederholen_nach = 0 ) {
		parent::__construct( $message, $code, $previous );
	}

	/**
	 * Sekunden bis zu einem neuen Versuch (nur bei Abbruch wegen Drosselung, sonst 0).
	 *
	 * @return int
	 */
	public function wiederholen_nach(): int {
		return $this->wiederholen_nach;
	}
}
