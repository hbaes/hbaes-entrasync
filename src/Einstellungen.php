<?php
/**
 * Zugriff auf die Plugin-Einstellungen (eine Option als Array).
 *
 * @package HbaesAzureSync
 */

namespace Hbaes\AzureSync;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Liest, prüft und bereinigt die Einstellungen.
 */
final class Einstellungen {

	/** Name der Option (Autoload aus, enthält ggf. das Client-Secret). */
	public const OPTION = 'hbaes_azuresync_einstellungen';

	/** Erlaubte Cron-Intervalle ('aus' = kein zeitgesteuerter Abgleich). */
	public const INTERVALLE = array( 'aus', 'hourly', 'twicedaily', 'daily' );

	/** Standardwerte. */
	private const STANDARD = array(
		'mandant_id'              => '',
		'client_id'               => '',
		'client_secret'           => '',
		'gruppe_id'               => '',
		'standardrolle'           => 'subscriber',
		'intervall'               => 'aus',
		'fehlende_deaktivieren'   => false,
		'bei_login_aktualisieren' => true,
		'profilfoto_uebernehmen'  => true,
		'gruppen_als_rollen'      => true,
	);

	/**
	 * Alle Einstellungen, mit Standardwerten ergänzt.
	 *
	 * @return array<string, mixed>
	 */
	public function alle(): array {
		$werte = get_option( self::OPTION, array() );
		return array_merge( self::STANDARD, is_array( $werte ) ? $werte : array() );
	}

	/**
	 * Ein einzelner Wert.
	 *
	 * @param string $schluessel Schlüssel aus STANDARD.
	 * @return mixed
	 */
	public function wert( string $schluessel ): mixed {
		return $this->alle()[ $schluessel ] ?? null;
	}

	/**
	 * Client-Secret: die Konstante HBAES_AZURESYNC_CLIENT_SECRET (wp-config.php) hat Vorrang vor der Option.
	 *
	 * @return string
	 */
	public function client_secret(): string {
		if ( $this->secret_aus_konstante() ) {
			return (string) constant( 'HBAES_AZURESYNC_CLIENT_SECRET' );
		}
		return (string) $this->wert( 'client_secret' );
	}

	/**
	 * Ob das Secret aus wp-config.php kommt.
	 *
	 * @return bool
	 */
	public function secret_aus_konstante(): bool {
		return defined( 'HBAES_AZURESYNC_CLIENT_SECRET' ) && '' !== (string) constant( 'HBAES_AZURESYNC_CLIENT_SECRET' );
	}

	/**
	 * Ob alle Zugangsdaten für Graph vorhanden sind.
	 *
	 * @return bool
	 */
	public function vollstaendig(): bool {
		return '' !== $this->wert( 'mandant_id' ) && '' !== $this->wert( 'client_id' ) && '' !== $this->client_secret();
	}

	/**
	 * Sanitize-Callback der Settings API. Ein leeres Secret-Feld behält das gespeicherte Secret.
	 *
	 * @param mixed $eingabe Formulardaten.
	 * @return array<string, mixed>
	 */
	public function bereinigen( mixed $eingabe ): array {
		$eingabe = is_array( $eingabe ) ? $eingabe : array();
		$alt     = $this->alle();

		$secret = isset( $eingabe['client_secret'] ) ? trim( (string) $eingabe['client_secret'] ) : '';
		$rolle  = sanitize_key( (string) ( $eingabe['standardrolle'] ?? '' ) );
		if ( 'administrator' === $rolle || null === get_role( $rolle ) ) {
			$rolle = self::STANDARD['standardrolle'];
		}
		$intervall = (string) ( $eingabe['intervall'] ?? 'aus' );

		return array(
			// Mandant: GUID oder Domäne (contoso.onmicrosoft.com).
			'mandant_id'              => (string) preg_replace( '/[^A-Za-z0-9.\-]/', '', (string) ( $eingabe['mandant_id'] ?? '' ) ),
			'client_id'               => self::guid( $eingabe['client_id'] ?? '' ),
			'client_secret'           => '' !== $secret ? $secret : (string) $alt['client_secret'],
			'gruppe_id'               => self::guid( $eingabe['gruppe_id'] ?? '' ),
			'standardrolle'           => $rolle,
			'intervall'               => in_array( $intervall, self::INTERVALLE, true ) ? $intervall : 'aus',
			'fehlende_deaktivieren'   => ! empty( $eingabe['fehlende_deaktivieren'] ),
			'bei_login_aktualisieren' => ! empty( $eingabe['bei_login_aktualisieren'] ),
			'profilfoto_uebernehmen'  => ! empty( $eingabe['profilfoto_uebernehmen'] ),
			'gruppen_als_rollen'      => ! empty( $eingabe['gruppen_als_rollen'] ),
		);
	}

	/**
	 * Lässt nur eine GUID durch, sonst ''.
	 *
	 * @param mixed $wert Eingabe.
	 * @return string
	 */
	private static function guid( mixed $wert ): string {
		$wert = strtolower( trim( (string) $wert ) );
		return preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $wert ) ? $wert : '';
	}
}
