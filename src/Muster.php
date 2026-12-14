<?php
/**
 * White- und Blacklists mit Platzhaltern (* und %).
 *
 * @package HbaesAzureSync
 */

namespace Hbaes\AzureSync;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Mustervergleich: * und % stehen für beliebig viele Zeichen (auch keine), sonst zählt der ganze Wert.
 * Groß-/Kleinschreibung wird ignoriert.
 */
final class Muster {

	/** Höchstzahl an Einträgen je Liste. */
	public const MAX_EINTRAEGE = 500;

	/** Höchstlänge eines Eintrags. */
	public const MAX_LAENGE = 200;

	/**
	 * Ob ein Wert auf ein Muster passt.
	 *
	 * @param string $wert   Zu prüfender Wert.
	 * @param string $muster Muster mit * oder % als Platzhalter.
	 * @return bool
	 */
	public static function passt( string $wert, string $muster ): bool {
		$regex = '/^' . str_replace( array( '\*', '%' ), '.*', preg_quote( $muster, '/' ) ) . '$/iu';
		return 1 === preg_match( $regex, $wert );
	}

	/**
	 * Ob mindestens einer der Werte auf mindestens eines der Muster passt.
	 *
	 * @param string[] $werte  Werte (leere werden übergangen).
	 * @param string[] $muster Muster.
	 * @return bool
	 */
	public static function trifft( array $werte, array $muster ): bool {
		foreach ( $muster as $m ) {
			foreach ( $werte as $wert ) {
				if ( '' !== (string) $wert && self::passt( (string) $wert, (string) $m ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Whitelist/Blacklist: Mit gefüllter Whitelist muss ein Wert passen. Ein Treffer in der Blacklist schließt immer aus.
	 *
	 * @param string[] $werte     Werte des Eintrags (z. B. UPN, E-Mail, Anzeigename).
	 * @param string[] $whitelist Muster der Whitelist (leer = alle).
	 * @param string[] $blacklist Muster der Blacklist.
	 * @return bool Ob der Eintrag zugelassen ist.
	 */
	public static function zugelassen( array $werte, array $whitelist, array $blacklist ): bool {
		if ( $whitelist && ! self::trifft( $werte, $whitelist ) ) {
			return false;
		}
		return ! self::trifft( $werte, $blacklist );
	}

	/**
	 * Bereinigt eine Liste aus einem Textfeld (eine Zeile je Eintrag) oder einem Array.
	 *
	 * @param mixed $eingabe Text oder Array.
	 * @return string[] Eindeutige, nicht leere Einträge.
	 */
	public static function liste_bereinigen( mixed $eingabe ): array {
		$zeilen = is_array( $eingabe ) ? $eingabe : preg_split( '/\R/u', (string) $eingabe );
		$liste  = array();
		foreach ( (array) $zeilen as $zeile ) {
			$zeile = mb_substr( trim( sanitize_text_field( (string) $zeile ) ), 0, self::MAX_LAENGE );
			if ( '' !== $zeile && ! in_array( $zeile, $liste, true ) ) {
				$liste[] = $zeile;
			}
		}
		return array_slice( $liste, 0, self::MAX_EINTRAEGE );
	}
}
