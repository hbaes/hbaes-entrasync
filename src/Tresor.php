<?php
/**
 * Verschlüsselung gespeicherter Daten (z. B. Inhalte nicht zugestellter Mails) mit AES-256-GCM.
 *
 * @package HbaesEntraSync
 */

namespace Hbaes\EntraSync;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ver- und entschlüsselt Texte. Der Schlüssel kommt aus der Konstante HBAES_ENTRASYNC_SCHLUESSEL in wp-config.php,
 * sonst wird er aus den Salts von WordPress abgeleitet. Ändert sich der Schlüssel (z. B. neue Salts), sind gespeicherte
 * Daten nicht mehr lesbar. Ein Datenbank-Dump allein verrät die Inhalte nicht.
 */
final class Tresor {

	/** Konstante für einen eigenen Schlüssel (beliebiger, langer Text). */
	public const KONSTANTE = 'HBAES_ENTRASYNC_SCHLUESSEL';

	/** Präfix des gespeicherten Formats (Version 1: komprimiert, AES-256-GCM). */
	private const PRAEFIX = 'v1:';

	/** Verfahren für OpenSSL. */
	private const VERFAHREN = 'aes-256-gcm';

	/**
	 * Ob verschlüsselt werden kann (OpenSSL mit AES-256-GCM und zlib vorhanden).
	 *
	 * @return bool
	 */
	public static function verfuegbar(): bool {
		return function_exists( 'openssl_encrypt' )
			&& function_exists( 'gzcompress' )
			&& in_array( self::VERFAHREN, openssl_get_cipher_methods(), true );
	}

	/**
	 * Ob der Schlüssel aus der eigenen Konstante kommt (sonst aus den Salts).
	 *
	 * @return bool
	 */
	public static function eigener_schluessel(): bool {
		return defined( self::KONSTANTE ) && '' !== (string) constant( self::KONSTANTE );
	}

	/**
	 * Schlüssel (32 Bytes).
	 *
	 * @return string
	 */
	private static function schluessel(): string {
		$quelle = self::eigener_schluessel() ? (string) constant( self::KONSTANTE ) : wp_salt( 'auth' ) . wp_salt( 'secure_auth' );
		// Bewusst der alte Name aus Version 1.x: Ein anderer Text würde gespeicherte Inhalte unlesbar machen.
		return hash_hmac( 'sha256', 'hbaes-azuresync-tresor', $quelle, true );
	}

	/**
	 * Verschlüsselt einen Text (vorher komprimiert).
	 *
	 * @param string $klartext Text.
	 * @return string Gespeichertes Format, leer wenn nicht verschlüsselt werden kann.
	 */
	public static function verschluesseln( string $klartext ): string {
		if ( ! self::verfuegbar() ) {
			return '';
		}
		$iv      = random_bytes( 12 );
		$tag     = '';
		$daten   = (string) gzcompress( $klartext, 6 );
		$chiffre = openssl_encrypt( $daten, self::VERFAHREN, self::schluessel(), OPENSSL_RAW_DATA, $iv, $tag, '', 16 );
		if ( false === $chiffre ) {
			return '';
		}
		return self::PRAEFIX . base64_encode( $iv . $tag . $chiffre ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binärdaten speichern.
	}

	/**
	 * Entschlüsselt einen gespeicherten Text.
	 *
	 * @param string $gespeichert Format aus verschluesseln().
	 * @return string|null Klartext, null wenn nicht lesbar (falscher Schlüssel, verändert, anderes Format).
	 */
	public static function entschluesseln( string $gespeichert ): ?string {
		if ( ! self::verfuegbar() || ! str_starts_with( $gespeichert, self::PRAEFIX ) ) {
			return null;
		}
		$roh = base64_decode( substr( $gespeichert, strlen( self::PRAEFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binärdaten lesen.
		if ( false === $roh || strlen( $roh ) < 29 ) {
			return null;
		}
		$daten = openssl_decrypt( substr( $roh, 28 ), self::VERFAHREN, self::schluessel(), OPENSSL_RAW_DATA, substr( $roh, 0, 12 ), substr( $roh, 12, 16 ) );
		if ( false === $daten ) {
			return null;
		}
		$klartext = @gzuncompress( $daten ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Kaputte Daten liefern false.
		return false === $klartext ? null : $klartext;
	}
}
