<?php
/**
 * Schutz der Rollen, die der Abgleich setzt, gegen Änderungen von Hand und aus fremdem Code.
 *
 * @package HbaesAzureSync
 */

namespace Hbaes\AzureSync;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hält die gesperrten Rollen (Profilfelder::gesperrte_rollen()) eines Benutzers beim Schreiben der Capabilities fest.
 *
 * Alle Rollenänderungen von WordPress (set_role(), add_role(), remove_role(), Profil, Massenaktionen des Kerns und von
 * Members, WP-CLI) schreiben das Meta <prefix>capabilities. Der Filter update_user_metadata vergleicht den neuen Wert
 * mit dem gespeicherten: Eine entzogene gesperrte Rolle kommt zurück, eine neu vergebene fällt weg, andere Rollen bleiben
 * frei. Weil gegen die Datenbank verglichen wird, kann auch ein veraltetes WP_User-Objekt nichts überschreiben.
 *
 * Eigene Änderungen des Plugins laufen über frei().
 */
final class Rollenschutz {

	/**
	 * Tiefe der laufenden frei()-Aufrufe.
	 *
	 * @var int
	 */
	private static int $frei = 0;

	/**
	 * Schreibt gerade selbst (gegen Rekursion).
	 *
	 * @var bool
	 */
	private bool $schreibt = false;

	/**
	 * Konstruktor.
	 *
	 * @param Profilfelder $profilfelder Liefert die gesperrten Rollen.
	 */
	public function __construct( private readonly Profilfelder $profilfelder ) {
	}

	/**
	 * Registriert den Filter (Frontend, Backend, REST und WP-CLI).
	 *
	 * @return void
	 */
	public function registrieren(): void {
		add_filter( 'update_user_metadata', array( $this, 'pruefen' ), 10, 4 );
	}

	/**
	 * Führt eine Rollenänderung des Plugins ohne Schutz aus (Abgleich, Gruppen, Deaktivieren, Reaktivieren).
	 *
	 * @param callable $aufruf Änderung.
	 * @return mixed Rückgabe des Aufrufs.
	 */
	public static function frei( callable $aufruf ): mixed {
		++self::$frei;
		try {
			return $aufruf();
		} finally {
			--self::$frei;
		}
	}

	/**
	 * Filter update_user_metadata: korrigiert neue Capabilities, die gesperrte Rollen ändern würden.
	 *
	 * @param null|bool $pruefen     Bisheriges Ergebnis (null = normal speichern).
	 * @param int       $benutzer_id Benutzer-ID.
	 * @param string    $schluessel  Meta-Schlüssel.
	 * @param mixed     $wert        Neuer Wert.
	 * @return null|bool
	 */
	public function pruefen( $pruefen, $benutzer_id, $schluessel, $wert ) {
		global $wpdb;
		if ( null !== $pruefen || self::$frei > 0 || $this->schreibt || ! is_array( $wert ) || $wpdb->get_blog_prefix() . 'capabilities' !== $schluessel ) {
			return $pruefen;
		}
		// Gespeicherter Stand (der Meta-Cache ist noch nicht aktualisiert).
		$benutzer = get_userdata( (int) $benutzer_id );
		if ( ! $benutzer ) {
			return $pruefen;
		}
		$neu = $wert;
		foreach ( $this->profilfelder->gesperrte_rollen( $benutzer ) as $rolle ) {
			/**
			 * Ob eine gesperrte Rolle eines Benutzers geschützt wird (false = Änderung zulassen).
			 *
			 * @param bool     $schuetzen Standard true.
			 * @param \WP_User $benutzer  Benutzer (gespeicherter Stand).
			 * @param string   $rolle     Rollen-Slug.
			 */
			if ( ! apply_filters( 'hbaes_azuresync_rollenschutz', true, $benutzer, $rolle ) ) {
				continue;
			}
			$war = ! empty( $benutzer->caps[ $rolle ] );
			$ist = ! empty( $neu[ $rolle ] );
			if ( $war && ! $ist ) {
				$neu[ $rolle ] = true;
			} elseif ( ! $war && $ist ) {
				unset( $neu[ $rolle ] );
			}
		}
		if ( $neu === $wert ) {
			return $pruefen;
		}
		$this->schreibt = true;
		try {
			update_user_meta( $benutzer->ID, $schluessel, $neu );
		} finally {
			$this->schreibt = false;
		}
		return true;
	}
}
