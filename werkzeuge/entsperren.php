<?php
/**
 * Entsperrt Benutzer, die die Deinstallation von Sync for Microsoft Entra ID gesperrt hat, ohne das Plugin.
 *
 * Bei der Deinstallation bekommen übrige deaktivierte Benutzer ein zufälliges Passwort und die E-Mail-Adresse
 * deaktiviert-<ID>@entrasync.invalid, ihre Spur steht in den Metas hbaes_entrasync_gesperrt_*. Dieses Skript setzt
 * die ursprüngliche E-Mail-Adresse und die gemerkten Rollen zurück und löscht die Spur. Das Passwort bleibt zufällig,
 * mit „mail“ bekommen die Benutzer die WordPress-Mail „Passwort zurücksetzen“.
 *
 * Bleiben gesperrte Benutzer übrig, kopiert die Deinstallation diese Datei nach
 * wp-content/uploads/hbaes-entrasync-entsperren/entsperren.php (der Plugin-Ordner wird gelöscht). Sonst aus dem
 * Repository laden. Aufruf (in Studio mit „studio wp“):
 *
 *   wp eval-file entsperren.php                     Gesperrte Benutzer auflisten
 *   wp eval-file entsperren.php alle                Alle entsperren
 *   wp eval-file entsperren.php max anna mail       Einzelne entsperren und Mail „Passwort zurücksetzen“ senden
 *   wp eval-file entsperren.php alle probelauf      Nur anzeigen, was passieren würde
 *
 * Läuft nur über WP-CLI und nicht, solange Sync for Microsoft Entra ID aktiv ist (dann „wp entrasync gesperrte“ verwenden).
 *
 * @package HbaesEntraSync
 */

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Nur über WP-CLI (wp eval-file).
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

const HBAES_ENTRASYNC_ENTSPERREN_METAS = array(
	'objekt_id' => 'hbaes_entrasync_gesperrt_objekt_id',
	'email'     => 'hbaes_entrasync_gesperrt_email',
	'rollen'    => 'hbaes_entrasync_gesperrt_rollen',
	'seit'      => 'hbaes_entrasync_gesperrt_seit',
);

/**
 * Bei der Deinstallation gesperrte Benutzer (mit Spur).
 *
 * @return array<int, WP_User> Benutzer-ID => Benutzer.
 */
function hbaes_entrasync_entsperren_gesperrte(): array {
	$treffer = array();
	$abfrage = array(
		'meta_key' => HBAES_ENTRASYNC_ENTSPERREN_METAS['objekt_id'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		'orderby'  => 'login',
	);
	foreach ( get_users( $abfrage ) as $benutzer ) {
		$treffer[ $benutzer->ID ] = $benutzer;
	}
	return $treffer;
}

/**
 * Ob eine Adresse die Sperradresse der Deinstallation ist.
 *
 * @param string $email Adresse.
 * @return bool
 */
function hbaes_entrasync_entsperren_ist_sperradresse( string $email ): bool {
	return (bool) preg_match( '/^deaktiviert-\d+@entrasync\.invalid$/i', $email );
}

/**
 * Rollen, die ein Benutzer beim Entsperren bekommt: gemerkte Rollen, die es noch gibt, ohne Entra-Rollen und
 * Administrator, sonst die Standardrolle der Site.
 *
 * @param WP_User $benutzer Benutzer.
 * @return string[]
 */
function hbaes_entrasync_entsperren_rollen( WP_User $benutzer ): array {
	$gemerkt = get_user_meta( $benutzer->ID, HBAES_ENTRASYNC_ENTSPERREN_METAS['rollen'], true );
	$rollen  = array();
	foreach ( is_array( $gemerkt ) ? $gemerkt : array() as $rolle ) {
		$rolle = (string) $rolle;
		if ( '' !== $rolle && 'administrator' !== $rolle && ! str_starts_with( $rolle, 'entra_' ) && wp_roles()->is_role( $rolle ) ) {
			$rollen[] = $rolle;
		}
	}
	if ( ! $rollen ) {
		$standard = (string) get_option( 'default_role', 'subscriber' );
		$rollen[] = wp_roles()->is_role( $standard ) && 'administrator' !== $standard ? $standard : 'subscriber';
	}
	return array_values( array_unique( $rollen ) );
}

/**
 * Entsperrt einen Benutzer: ursprüngliche E-Mail-Adresse (nur wenn noch die Sperradresse gesetzt ist), Rollen, Spur
 * löschen, optional Mail „Passwort zurücksetzen“.
 *
 * @param WP_User $benutzer  Benutzer.
 * @param bool    $mail      Mail „Passwort zurücksetzen“ senden.
 * @param bool    $probelauf Nichts ändern.
 * @return true|string True oder Grund, warum nicht entsperrt wurde.
 */
function hbaes_entrasync_entsperren_benutzer( WP_User $benutzer, bool $mail = false, bool $probelauf = false ): bool|string {
	$email = $benutzer->user_email;
	if ( hbaes_entrasync_entsperren_ist_sperradresse( $email ) ) {
		$email = strtolower( trim( (string) get_user_meta( $benutzer->ID, HBAES_ENTRASYNC_ENTSPERREN_METAS['email'], true ) ) );
		if ( ! is_email( $email ) ) {
			return 'keine gültige ursprüngliche E-Mail-Adresse gespeichert';
		}
		$besitzer = email_exists( $email );
		if ( $besitzer && (int) $besitzer !== $benutzer->ID ) {
			return 'E-Mail-Adresse ' . $email . ' gehört inzwischen einem anderen Benutzer';
		}
	}
	if ( $probelauf ) {
		return true;
	}

	if ( $email !== $benutzer->user_email ) {
		add_filter( 'send_email_change_email', '__return_false' );
		$ergebnis = wp_update_user(
			array(
				'ID'         => $benutzer->ID,
				'user_email' => $email,
			)
		);
		remove_filter( 'send_email_change_email', '__return_false' );
		if ( is_wp_error( $ergebnis ) ) {
			return $ergebnis->get_error_message();
		}
	}

	$rollen   = hbaes_entrasync_entsperren_rollen( $benutzer );
	$benutzer = new WP_User( $benutzer->ID );
	$benutzer->set_role( array_shift( $rollen ) );
	foreach ( $rollen as $rolle ) {
		$benutzer->add_role( $rolle );
	}
	foreach ( HBAES_ENTRASYNC_ENTSPERREN_METAS as $schluessel ) {
		delete_user_meta( $benutzer->ID, $schluessel );
	}

	if ( $mail ) {
		$gesendet = retrieve_password( $benutzer->user_login );
		if ( is_wp_error( $gesendet ) ) {
			return 'entsperrt, aber Mail nicht gesendet: ' . $gesendet->get_error_message();
		}
	}
	return true;
}

/**
 * Hauptprogramm: auflisten bzw. entsperren.
 *
 * @param string[] $eingaben Logins und die Wörter alle, mail, probelauf.
 * @return void
 */
function hbaes_entrasync_entsperren_ausfuehren( array $eingaben ): void {
	if ( class_exists( 'Hbaes\EntraSync\Plugin' ) ) {
		WP_CLI::error( 'Sync for Microsoft Entra ID ist aktiv. Gesperrte Benutzer stellt dann „wp entrasync gesperrte“ bzw. der nächste Abgleich wieder her.' );
	}
	$alle      = in_array( 'alle', $eingaben, true );
	$mail      = in_array( 'mail', $eingaben, true );
	$probelauf = in_array( 'probelauf', $eingaben, true );
	$logins    = array_values( array_diff( $eingaben, array( 'alle', 'mail', 'probelauf' ) ) );
	$gesperrte = hbaes_entrasync_entsperren_gesperrte();

	if ( ! $alle && ! $logins ) {
		if ( ! $gesperrte ) {
			WP_CLI::success( 'Keine gesperrten Benutzer.' );
			return;
		}
		$zeilen = array();
		foreach ( $gesperrte as $benutzer ) {
			$seit     = (int) get_user_meta( $benutzer->ID, HBAES_ENTRASYNC_ENTSPERREN_METAS['seit'], true );
			$zeilen[] = array(
				'login'  => $benutzer->user_login,
				'email'  => (string) get_user_meta( $benutzer->ID, HBAES_ENTRASYNC_ENTSPERREN_METAS['email'], true ),
				'rollen' => implode( ', ', hbaes_entrasync_entsperren_rollen( $benutzer ) ),
				'seit'   => $seit ? wp_date( 'Y-m-d', $seit ) : '',
			);
		}
		WP_CLI\Utils\format_items( 'table', $zeilen, array( 'login', 'email', 'rollen', 'seit' ) );
		WP_CLI::log( 'Entsperren: wp eval-file entsperren.php alle (oder Logins), optional mail und probelauf.' );
		return;
	}

	$ziele = array();
	if ( $alle ) {
		$ziele = $gesperrte;
	} else {
		foreach ( $logins as $login ) {
			$benutzer = get_user_by( 'login', $login );
			if ( ! $benutzer || ! isset( $gesperrte[ $benutzer->ID ] ) ) {
				WP_CLI::warning( $login . ': kein gesperrter Benutzer.' );
				continue;
			}
			$ziele[ $benutzer->ID ] = $benutzer;
		}
	}

	$fehler = 0;
	foreach ( $ziele as $benutzer ) {
		$ergebnis = hbaes_entrasync_entsperren_benutzer( $benutzer, $mail, $probelauf );
		if ( true === $ergebnis ) {
			WP_CLI::log( $benutzer->user_login . ': ' . ( $probelauf ? 'würde entsperrt' : 'entsperrt' . ( $mail ? ', Mail „Passwort zurücksetzen“ gesendet' : '' ) ) );
		} else {
			++$fehler;
			WP_CLI::warning( $benutzer->user_login . ': ' . $ergebnis );
		}
	}
	if ( $fehler > 0 || count( $ziele ) < count( $logins ) ) {
		WP_CLI::error( 'Nicht alle Benutzer entsperrt.' );
	}
	WP_CLI::success( count( $ziele ) . ' Benutzer ' . ( $probelauf ? 'geprüft (Probelauf).' : 'entsperrt.' ) );
}

// Tests laden nur die Funktionen.
if ( ! defined( 'HBAES_ENTRASYNC_ENTSPERREN_NUR_LADEN' ) ) {
	// $args kommt von „wp eval-file“.
	hbaes_entrasync_entsperren_ausfuehren( isset( $args ) && is_array( $args ) ? array_map( 'strval', $args ) : array() );
}
