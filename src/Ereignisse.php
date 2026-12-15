<?php
/**
 * Ereignisgesteuerte Teile: Anmeldesperre und Abgleich bei der Anmeldung.
 *
 * @package HbaesAzureSync
 */

namespace Hbaes\AzureSync;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hooks rund um die Anmeldung.
 */
final class Ereignisse {

	/**
	 * Konstruktor.
	 *
	 * @param Einstellungen    $einstellungen    Einstellungen.
	 * @param Synchronisierung $synchronisierung Synchronisierung.
	 */
	public function __construct(
		private readonly Einstellungen $einstellungen,
		private readonly Synchronisierung $synchronisierung
	) {
	}

	/**
	 * Registriert die Hooks.
	 *
	 * @return void
	 */
	public function registrieren(): void {
		// Spät, damit alle Anmeldeverfahren (Passwort, E-Mail, Anwendungspasswort) schon gelaufen sind.
		add_filter( 'authenticate', array( $this, 'anmeldung_pruefen' ), 100 );
		// Anwendungspasswörter (REST, XML-RPC) prüft WordPress ohne den Filter authenticate.
		add_action( 'wp_authenticate_application_password_errors', array( $this, 'anwendungspasswort_pruefen' ), 10, 2 );
		add_action( 'wp_login', array( $this, 'nach_anmeldung' ), 10, 2 );
	}

	/**
	 * Verweigert deaktivierten Benutzern die Anmeldung mit einem Anwendungspasswort.
	 *
	 * @param \WP_Error $fehler   Fehlersammlung (wird ergänzt).
	 * @param \WP_User  $benutzer Benutzer.
	 * @return void
	 */
	public function anwendungspasswort_pruefen( \WP_Error $fehler, \WP_User $benutzer ): void {
		if ( Synchronisierung::ist_deaktiviert( $benutzer->ID ) ) {
			$fehler->add( 'hbaes_azuresync_deaktiviert', __( 'Dieses Konto ist in Microsoft Entra ID deaktiviert.', 'hbaes-azuresync' ) );
		}
	}

	/**
	 * Verweigert die Anmeldung deaktivierter Benutzer.
	 *
	 * @param \WP_User|\WP_Error|null $benutzer Ergebnis der bisherigen Anmeldung.
	 * @return \WP_User|\WP_Error|null
	 */
	public function anmeldung_pruefen( $benutzer ) {
		if ( $benutzer instanceof \WP_User && Synchronisierung::ist_deaktiviert( $benutzer->ID ) ) {
			return new \WP_Error(
				'hbaes_azuresync_deaktiviert',
				__( 'Dieses Konto ist in Microsoft Entra ID deaktiviert.', 'hbaes-azuresync' )
			);
		}
		return $benutzer;
	}

	/**
	 * Aktualisiert verknüpfte Benutzer nach der Anmeldung aus Entra ID.
	 *
	 * @param string   $login    Login.
	 * @param \WP_User $benutzer Benutzer.
	 * @return void
	 */
	public function nach_anmeldung( string $login, \WP_User $benutzer ): void {
		if ( $this->einstellungen->wert( 'bei_login_aktualisieren' ) && $this->einstellungen->vollstaendig() ) {
			$this->synchronisierung->benutzer_aktualisieren( $benutzer, 'login' );
		}
	}
}
