<?php
/**
 * Gemeinsamer Start aller Testskripte: Schutzabfrage, Graph-Mock, Sicherheitsnetz und Hilfsfunktionen.
 *
 * Ausführen nur über WP-CLI (`studio wp eval-file …` bzw. tests/alle-tests.ps1) und nur in einer lokalen oder
 * Entwicklungsumgebung. Es gibt keine echten Aufrufe an Entra ID: pre_http_request beantwortet Token- und
 * Graph-Anfragen aus $GLOBALS['az_entra'] (Rohdaten wie von Graph). Die Einstellungen kommen per
 * pre_option-Filter, die echte Option bleibt unangetastet.
 *
 * Sicherheitsnetz beim Skriptende (auch nach Abbruch): löscht Benutzer „aztest_…“, Rollen „entra_aztest…“,
 * Protokolleinträge mit Auslöser „test“ nach dem Start (am Skriptanfang auch Reste früherer Läufe), das Test-Token und eine vom Test gesetzte Sperre. Nie mehr.
 * Der Gruppenabgleich sieht per Filter nur Testrollen, echte Entra-Rollen der Site bleiben unangetastet.
 *
 * @package HbaesEntraSync
 */

use Hbaes\EntraSync\MailProtokoll;
use Hbaes\EntraSync\Plugin;
use Hbaes\EntraSync\Synchronisierung;

// Nur im WordPress-Kontext über WP-CLI.
if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) {
	echo 'Abbruch: Die Tests laufen nur in einer lokalen oder Entwicklungsumgebung, nicht in „' . wp_get_environment_type() . '“.' . PHP_EOL;
	exit( 1 );
}

if ( ! class_exists( Plugin::class ) ) {
	echo 'Abbruch: Plugin hbaes-entrasync ist nicht aktiv.' . PHP_EOL;
	exit( 1 );
}

global $wpdb;
require_once ABSPATH . 'wp-admin/includes/user.php';

// Ein echter Abgleich (z. B. der stündliche Cron) hält die Sperre: Tests würden nur „uebersprungen“ melden.
$az_sperre = (int) get_option( Synchronisierung::SPERRE, 0 );
if ( $az_sperre && time() - $az_sperre < 15 * MINUTE_IN_SECONDS ) {
	echo 'Abbruch: Es läuft gerade eine echte Synchronisierung (Sperre seit ' . gmdate( 'H:i:s', $az_sperre ) . ' UTC). Bitte gleich erneut starten.' . PHP_EOL;
	exit( 1 );
}

/**
 * Entfernt Testdaten: Benutzer „aztest_…“, Rollen „entra_aztest…“ und Protokolleinträge mit Auslöser „test“ ab einer ID.
 * Läuft am Skriptanfang (Reste eines abgebrochenen Laufs, bei fatalen Fehlern beendet WP-CLI vor unserem
 * Shutdown-Handler) und am Skriptende.
 *
 * @param int $ab_id Nur Protokolleinträge mit größerer ID löschen.
 * @return void
 */
function az_testdaten_entfernen( int $ab_id ): void {
	global $wpdb;
	$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->users} WHERE user_login LIKE %s", $wpdb->esc_like( 'aztest_' ) . '%' ) );
	foreach ( $ids as $id ) {
		wp_delete_user( (int) $id );
	}
	$wpdb->query(
		$wpdb->prepare( 'DELETE FROM %i WHERE id > %d AND ausloeser = %s', Plugin::instanz()->protokoll->tabelle(), $ab_id, 'test' )
	);
	// Fehlgeschlagene Testmails schreiben mit Auslöser mail, Empfänger sind nur aztest-Adressen.
	$wpdb->query(
		$wpdb->prepare( 'DELETE FROM %i WHERE ausloeser = %s AND meldung LIKE %s', Plugin::instanz()->protokoll->tabelle(), 'mail', 'E-Mail an ' . $wpdb->esc_like( 'aztest_' ) . '%' )
	);
	// Mail-Protokoll: nur Einträge mit dem Testpostfach bzw. aztest-Empfängern.
	$wpdb->query(
		$wpdb->prepare( 'DELETE FROM %i WHERE absender = %s OR empfaenger LIKE %s', MailProtokoll::tabelle(), 'aztest-postfach@example.test', '%' . $wpdb->esc_like( 'aztest_' ) . '%' )
	);
	// SSO-Tests schreiben mit Auslöser sso, betroffen sind nur aztest-Benutzer.
	$wpdb->query(
		$wpdb->prepare( 'DELETE FROM %i WHERE ausloeser = %s AND meldung LIKE %s', Plugin::instanz()->protokoll->tabelle(), 'sso', $wpdb->esc_like( 'aztest_' ) . '%' )
	);
	foreach ( array_keys( wp_roles()->get_names() ) as $slug ) {
		if ( str_starts_with( (string) $slug, 'entra_aztest' ) ) {
			remove_role( $slug );
		}
	}
}
az_testdaten_entfernen( 0 );

$GLOBALS['az_start_log'] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(MAX(id), 0) FROM %i', Plugin::instanz()->protokoll->tabelle() ) );
$GLOBALS['az_entra']     = array();  // Rohdaten wie von Graph (id, displayName, givenName, surname, mail, userPrincipalName, accountEnabled).
$GLOBALS['az_http_code'] = 200;      // Für Fehlertests auf z. B. 500 setzen.
$GLOBALS['az_anfragen']  = array();  // Protokoll der gemockten URLs.
$GLOBALS['az_mails']     = array();  // Über den Graph-Mock gesendete Mails (postfach, methode, daten).
$GLOBALS['az_drosseln']  = array();  // Vorgeschaltete Antworten: je Eintrag array( code, Retry-After oder '' ), dann normal.
$GLOBALS['az_warten']    = array();  // Wartezeiten, die das Plugin vor Wiederholungen verlangt hat (Sekunden).
$GLOBALS['az_fehler']    = array();  // Regulärer Ausdruck => HTTP-Status für einzelne Graph-Adressen.
$GLOBALS['az_entwuerfe'] = array();  // Entwürfe im Mock-Postfach (Upload-Session): id => postfach, nachricht, anhaenge, gesendet, geloescht.
$GLOBALS['az_uploads']   = array();  // Upload-Sessions: URL => array( entwurf, name, size, empfangen, teile, token ).
$GLOBALS['az_secrets']   = array();  // passwordCredentials der App-Registrierung (Rohdaten wie von Graph).

/**
 * Test-Schlüsselpaar (RSA 2048) für signierte ID-Tokens, je Lauf neu erzeugt. Studio hat keine openssl.cnf, deshalb
 * eine minimale Konfiguration im Temp-Ordner.
 *
 * @return OpenSSLAsymmetricKey
 */
function az_testschluessel(): OpenSSLAsymmetricKey {
	static $schluessel = null;
	if ( null === $schluessel ) {
		$cnf = trailingslashit( get_temp_dir() ) . 'aztest-openssl.cnf';
		file_put_contents( $cnf, "[req]\ndistinguished_name=dn\n[dn]\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$schluessel = openssl_pkey_new(
			array(
				'private_key_bits' => 2048,
				'private_key_type' => OPENSSL_KEYTYPE_RSA,
				'config'           => $cnf,
			)
		);
		wp_delete_file( $cnf );
	}
	return $schluessel;
}

/**
 * JWKS mit dem öffentlichen Testschlüssel (kid aztest-kid) wie von login.microsoftonline.com.
 *
 * @return array<string, mixed>
 */
function az_jwks(): array {
	$b64     = static fn( string $s ): string => rtrim( strtr( base64_encode( $s ), '+/', '-_' ), '=' );
	$details = openssl_pkey_get_details( az_testschluessel() );
	return array(
		'keys' => array(
			array(
				'kty' => 'RSA',
				'use' => 'sig',
				'kid' => 'aztest-kid',
				'n'   => $b64( $details['rsa']['n'] ),
				'e'   => $b64( $details['rsa']['e'] ),
			),
		),
	);
}

// Vor Wiederholungen nie wirklich warten, nur merken.
add_filter(
	'hbaes_entrasync_drosselung_wartezeit',
	static function ( int $sekunden ): int {
		$GLOBALS['az_warten'][] = $sekunden;
		return 0;
	}
);

// Testeinstellungen statt der echten Option.
$GLOBALS['az_einstellungen'] = array(
	'mandant_id'              => 'aztest-mandant',
	'client_id'               => 'aztest-client',
	'client_secret'           => 'aztest-secret',
	'gruppe_id'               => '',
	'standardrolle'           => 'subscriber',
	'intervall'               => 'aus',
	'fehlende_deaktivieren'   => true,
	'bei_login_aktualisieren' => true,
	'profilfoto_uebernehmen'  => true,
	'gruppen_als_rollen'      => true,
	'foto_intervall_stunden'  => 0, // Bei jedem Lauf prüfen (test_profil.php erwartet das); test_sso.php testet das Intervall.
	'sso_aktiv'               => false,
	'mail_wiederholen'        => false, // test_wiederholung.php schaltet sie ein.
	'smtp_aktiv'              => false,
);
// Cron der Mail-Wiederholung: Stand merken, am Ende wiederherstellen (Tests planen ihn evtl. neu).
$GLOBALS['az_wiederholen_cron'] = (int) wp_next_scheduled( \Hbaes\EntraSync\Mailversand::WIEDERHOLEN_HOOK );
$GLOBALS['az_id_token']         = '';      // Antwort der Code-Einlösung (SSO), siehe az_id_token().
$GLOBALS['az_token_body']       = array(); // Zuletzt an den Token-Endpunkt geschickte Daten.
$GLOBALS['az_gruppen']          = array(); // Objekt-ID => array( 'name' => …, 'mitglieder' => Objekt-IDs von Benutzern ).

// Gruppenabgleich nur auf Testrollen anwenden, nie auf echte Entra-Rollen der Site.
add_filter(
	'hbaes_entrasync_verwaltete_rollen',
	static fn( array $rollen ): array => array_filter( $rollen, static fn( $slug ) => str_starts_with( (string) $slug, 'entra_aztest' ), ARRAY_FILTER_USE_KEY )
);
$GLOBALS['az_fotos'] = array(); // Objekt-ID => array( 'etag' => …, 'daten' => Bilddaten ); fehlt = 404 ImageNotFound.
add_filter( 'pre_option_hbaes_entrasync_einstellungen', static fn() => $GLOBALS['az_einstellungen'] );

// „Fehlende deaktivieren“ nur auf Testbenutzer anwenden, nie auf echte verknüpfte Benutzer.
add_filter(
	'hbaes_entrasync_verknuepfte_benutzer',
	static function ( array $zuordnung ): array {
		return array_filter( $zuordnung, static fn( $objekt_id ) => str_starts_with( (string) $objekt_id, 'aztest-' ) );
	}
);

// Keine E-Mails.
add_filter( 'pre_wp_mail', '__return_true', 5 );

// Graph-Mock.
add_filter(
	'pre_http_request',
	static function ( $vorher, array $argumente, string $url ) {
		$antwort = static fn( int $code, array|string $daten ) => array(
			'headers'  => array(),
			'body'     => is_string( $daten ) ? $daten : wp_json_encode( $daten ),
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);

		if ( str_starts_with( $url, 'https://login.microsoftonline.com/' ) && str_contains( $url, '/discovery/v2.0/keys' ) ) {
			$GLOBALS['az_anfragen'][] = 'jwks';
			return $antwort( 200, az_jwks() );
		}
		// Upload-Session (vorab berechtigte URL, ohne Token): Teile mit Content-Range.
		if ( str_starts_with( $url, 'https://aztest-upload.example.test/' ) ) {
			if ( ! isset( $GLOBALS['az_uploads'][ $url ] ) || 'PUT' !== ( $argumente['method'] ?? '' ) ) {
				return $antwort( 404, array( 'error' => array( 'message' => 'Upload unbekannt' ) ) );
			}
			$sitzung = &$GLOBALS['az_uploads'][ $url ];
			$bereich = (string) ( $argumente['headers']['Content-Range'] ?? '' );
			$teil    = (string) ( $argumente['body'] ?? '' );
			// phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Vergleich zweier berechneter Werte.
			if ( ! preg_match( '/^bytes (\d+)-(\d+)\/(\d+)$/', $bereich, $b ) || (int) $b[1] !== $sitzung['empfangen'] || (int) $b[2] - (int) $b[1] + 1 !== strlen( $teil ) || (int) $b[3] !== $sitzung['size'] ) {
				return $antwort( 416, array( 'error' => array( 'message' => 'Content-Range passt nicht' ) ) );
			}
			$sitzung['empfangen'] += strlen( $teil );
			++$sitzung['teile'];
			$sitzung['token'] = $sitzung['token'] || isset( $argumente['headers']['Authorization'] );
			if ( $sitzung['empfangen'] < $sitzung['size'] ) {
				return $antwort( 200, array( 'nextExpectedRanges' => array( $sitzung['empfangen'] . '-' ) ) );
			}
			$GLOBALS['az_entwuerfe'][ $sitzung['entwurf'] ]['anhaenge'][] = array(
				'name'      => $sitzung['name'],
				'groesse'   => $sitzung['size'],
				'verfahren' => 'upload',
			);
			return $antwort( 201, '' );
		}
		if ( str_starts_with( $url, 'https://login.microsoftonline.com/' ) ) {
			$GLOBALS['az_token_body'] = (array) ( $argumente['body'] ?? array() );
			if ( 'authorization_code' === ( $argumente['body']['grant_type'] ?? '' ) ) {
				$GLOBALS['az_anfragen'][] = 'code';
				return '' !== $GLOBALS['az_id_token']
					? $antwort( 200, array( 'id_token' => $GLOBALS['az_id_token'] ) )
					: $antwort( 400, array( 'error' => 'invalid_grant' ) );
			}
			$GLOBALS['az_anfragen'][] = 'token';
			return $antwort(
				200,
				array(
					'access_token' => 'AZTEST-TOKEN',
					'expires_in'   => 3600,
				)
			);
		}
		if ( ! str_starts_with( $url, 'https://graph.microsoft.com/' ) ) {
			return $vorher;
		}

		$GLOBALS['az_anfragen'][] = $url;
		if ( $GLOBALS['az_drosseln'] ) {
			list( $code, $retry_after ) = array_shift( $GLOBALS['az_drosseln'] );
			$gedrosselt                 = $antwort( $code, array( 'error' => array( 'message' => 'AZTEST-Drosselung' ) ) );
			if ( '' !== $retry_after ) {
				$gedrosselt['headers'] = array( 'retry-after' => $retry_after );
			}
			return $gedrosselt;
		}
		foreach ( $GLOBALS['az_fehler'] as $muster => $code ) {
			if ( preg_match( $muster, $url ) ) {
				return $antwort( $code, array( 'error' => array( 'message' => 'AZTEST-Fehler' ) ) );
			}
		}
		if ( 200 !== $GLOBALS['az_http_code'] ) {
			return $antwort( $GLOBALS['az_http_code'], array( 'error' => array( 'message' => 'AZTEST-Fehler' ) ) );
		}
		if ( preg_match( '#/v1\.0/users/([^/?]+)/sendMail$#', $url, $treffer ) ) {
			$GLOBALS['az_mails'][] = array(
				'postfach' => rawurldecode( $treffer[1] ),
				'methode'  => (string) ( $argumente['method'] ?? '' ),
				'daten'    => json_decode( (string) ( $argumente['body'] ?? '' ), true ),
			);
			return $antwort( 202, '' );
		}
		// Entwurf mit Upload-Session: anlegen, Anhänge, Upload-Session, senden, löschen.
		if ( preg_match( '#/v1\.0/users/([^/?]+)/messages(?:/([^/?]+))?(/attachments/createUploadSession|/attachments|/send)?$#', $url, $treffer ) ) {
			$methode = (string) ( $argumente['method'] ?? '' );
			$daten   = json_decode( (string) ( $argumente['body'] ?? '' ), true );
			$id      = rawurldecode( $treffer[2] ?? '' );
			$teil    = $treffer[3] ?? '';
			if ( '' === $id && 'POST' === $methode ) {
				$id                             = 'aztest-entwurf-' . ( count( $GLOBALS['az_entwuerfe'] ) + 1 );
				$GLOBALS['az_entwuerfe'][ $id ] = array(
					'postfach'  => rawurldecode( $treffer[1] ),
					'nachricht' => $daten,
					'anhaenge'  => array(),
					'gesendet'  => false,
					'geloescht' => false,
				);
				return $antwort( 201, array( 'id' => $id ) );
			}
			if ( ! isset( $GLOBALS['az_entwuerfe'][ $id ] ) ) {
				return $antwort( 404, array( 'error' => array( 'message' => 'Entwurf unbekannt' ) ) );
			}
			if ( 'DELETE' === $methode && '' === $teil ) {
				$GLOBALS['az_entwuerfe'][ $id ]['geloescht'] = true;
				return $antwort( 204, '' );
			}
			if ( '/attachments' === $teil ) {
				$GLOBALS['az_entwuerfe'][ $id ]['anhaenge'][] = array(
					'name'      => (string) ( $daten['name'] ?? '' ),
					'groesse'   => strlen( (string) base64_decode( (string) ( $daten['contentBytes'] ?? '' ) ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Format von Graph.
					'verfahren' => 'direkt',
				);
				return $antwort( 201, array( 'id' => 'aztest-anhang' ) );
			}
			if ( '/attachments/createUploadSession' === $teil ) {
				$ziel                           = 'https://aztest-upload.example.test/' . rawurlencode( $id ) . '/' . ( count( $GLOBALS['az_uploads'] ) + 1 );
				$GLOBALS['az_uploads'][ $ziel ] = array(
					'entwurf'   => $id,
					'name'      => (string) ( $daten['AttachmentItem']['name'] ?? '' ),
					'size'      => (int) ( $daten['AttachmentItem']['size'] ?? 0 ),
					'empfangen' => 0,
					'teile'     => 0,
					'token'     => false,
				);
				return $antwort( 201, array( 'uploadUrl' => $ziel ) );
			}
			if ( '/send' === $teil ) {
				$GLOBALS['az_entwuerfe'][ $id ]['gesendet'] = true;
				$GLOBALS['az_mails'][]                      = array(
					'postfach' => $GLOBALS['az_entwuerfe'][ $id ]['postfach'],
					'methode'  => 'entwurf',
					'daten'    => array( 'message' => $GLOBALS['az_entwuerfe'][ $id ]['nachricht'] ),
				);
				return $antwort( 202, '' );
			}
		}
		if ( preg_match( '#/v1\.0/applications\(appId=#', $url ) ) {
			return $antwort( 200, array( 'passwordCredentials' => $GLOBALS['az_secrets'] ) );
		}
		if ( preg_match( '#/v1\.0/groups\?#', $url ) ) {
			$liste = array();
			foreach ( $GLOBALS['az_gruppen'] as $id => $gruppe ) {
				$liste[] = array(
					'id'          => $id,
					'displayName' => $gruppe['name'],
				);
			}
			return $antwort( 200, array( 'value' => $liste ) );
		}
		if ( preg_match( '#/v1\.0/groups/([^/?]+)/transitiveMembers#', $url, $treffer ) && isset( $GLOBALS['az_gruppen'][ rawurldecode( $treffer[1] ) ] ) ) {
			$ids = $GLOBALS['az_gruppen'][ rawurldecode( $treffer[1] ) ]['mitglieder'];
			return $antwort( 200, array( 'value' => array_map( static fn( $id ) => array( 'id' => $id ), $ids ) ) );
		}
		if ( preg_match( '#/v1\.0/users/([^?/]+)/transitiveMemberOf#', $url, $treffer ) ) {
			$id    = rawurldecode( $treffer[1] );
			$liste = array();
			foreach ( $GLOBALS['az_gruppen'] as $gid => $gruppe ) {
				if ( in_array( $id, $gruppe['mitglieder'], true ) ) {
					$liste[] = array(
						'id'          => $gid,
						'displayName' => $gruppe['name'],
					);
				}
			}
			return $antwort( 200, array( 'value' => $liste ) );
		}
		if ( preg_match( '#/v1\.0/users/([^?/]+)/photo(/\$value)?$#', $url, $treffer ) ) {
			$foto = $GLOBALS['az_fotos'][ rawurldecode( $treffer[1] ) ] ?? null;
			if ( null === $foto ) {
				return $antwort(
					404,
					array(
						'error' => array(
							'code'    => 'ImageNotFound',
							'message' => 'Not found',
						),
					)
				);
			}
			return ! empty( $treffer[2] )
				? $antwort( 200, $foto['daten'] )
				: $antwort(
					200,
					array(
						'@odata.mediaEtag' => $foto['etag'],
						'width'            => 648,
						'height'           => 648,
					)
				);
		}
		if ( preg_match( '#/v1\.0/users/([^?/]+)#', $url, $treffer ) ) {
			foreach ( $GLOBALS['az_entra'] as $eintrag ) {
				if ( rawurlencode( $eintrag['id'] ) === $treffer[1] ) {
					return $antwort( 200, $eintrag );
				}
			}
			return $antwort( 404, array( 'error' => array( 'message' => 'Not found' ) ) );
		}
		return $antwort( 200, array( 'value' => array_values( $GLOBALS['az_entra'] ) ) );
	},
	10,
	3
);

register_shutdown_function(
	static function (): void {
		az_testdaten_entfernen( $GLOBALS['az_start_log'] );
		delete_transient( Plugin::instanz()->graph->token_schluessel() );
		delete_transient( Plugin::instanz()->graph->signaturschluessel_transient() );
		Plugin::instanz()->secretablauf->zuruecksetzen(); // Transient zu Test-Mandant und Test-Client.
		if ( ! empty( $GLOBALS['az_sperre_gesetzt'] ) ) {
			delete_option( Synchronisierung::SPERRE );
		}
		if ( (int) wp_next_scheduled( \Hbaes\EntraSync\Mailversand::WIEDERHOLEN_HOOK ) !== $GLOBALS['az_wiederholen_cron'] ) {
			wp_clear_scheduled_hook( \Hbaes\EntraSync\Mailversand::WIEDERHOLEN_HOOK );
			if ( $GLOBALS['az_wiederholen_cron'] ) {
				wp_schedule_single_event( $GLOBALS['az_wiederholen_cron'], \Hbaes\EntraSync\Mailversand::WIEDERHOLEN_HOOK );
			}
		}
	}
);

/**
 * Baut ein ID-Token wie vom Token-Endpunkt, signiert (RS256) mit dem Testschlüssel (kid aztest-kid). Standard-Claims
 * passen zu den Testeinstellungen.
 *
 * @param array<string, mixed> $claims Abweichende Claims (null-Werte entfernen den Claim).
 * @param array<string, mixed> $kopf   Abweichender Kopf (z. B. alg, kid).
 * @return string
 */
function az_id_token( array $claims, array $kopf = array() ): string {
	$b64    = static fn( string $s ): string => rtrim( strtr( base64_encode( $s ), '+/', '-_' ), '=' );
	$claims = array_filter(
		array_merge(
			array(
				'aud' => 'aztest-client',
				'iss' => 'https://login.microsoftonline.com/aztest-tid/v2.0',
				'tid' => 'aztest-tid',
				'exp' => time() + 3600,
				'nbf' => time() - 60,
				'oid' => 'aztest-anna',
			),
			$claims
		),
		static fn( $wert ) => null !== $wert
	);
	$kopf   = array_merge(
		array(
			'alg' => 'RS256',
			'typ' => 'JWT',
			'kid' => 'aztest-kid',
		),
		$kopf
	);
	$daten  = $b64( (string) wp_json_encode( $kopf ) ) . '.' . $b64( (string) wp_json_encode( $claims ) );
	openssl_sign( $daten, $signatur, az_testschluessel(), OPENSSL_ALGO_SHA256 );
	return $daten . '.' . $b64( $signatur );
}

/**
 * Gibt eine Prüfzeile aus.
 *
 * @param bool   $bedingung Ergebnis.
 * @param string $text      Beschreibung.
 * @return void
 */
function az_pruefen( bool $bedingung, string $text ): void {
	echo ( $bedingung ? 'OK ' : 'FEHLER ' ) . $text . PHP_EOL;
}

/**
 * Rohdaten eines Entra-Testbenutzers.
 *
 * @param string $kurz  Kurzname (anna → aztest_anna@example.test).
 * @param array  $extra Abweichende Felder.
 * @return array
 */
function az_entra_benutzer( string $kurz, array $extra = array() ): array {
	return array_merge(
		array(
			'id'                => 'aztest-' . $kurz,
			'displayName'       => ucfirst( $kurz ) . ' Test',
			'givenName'         => ucfirst( $kurz ),
			'surname'           => 'Test',
			'mail'              => 'aztest_' . $kurz . '@example.test',
			'userPrincipalName' => 'aztest_' . $kurz . '@example.test',
			'accountEnabled'    => true,
		),
		$extra
	);
}

/**
 * WordPress-Benutzer zu einem Testbenutzer (frisch aus der Datenbank).
 *
 * @param string $kurz Kurzname.
 * @return WP_User|false
 */
function az_wp_benutzer( string $kurz ) {
	clean_user_cache( (int) email_exists( 'aztest_' . $kurz . '@example.test' ) );
	return get_user_by( 'email', 'aztest_' . $kurz . '@example.test' );
}

/**
 * Erzeugt ein einfarbiges Testbild.
 *
 * @param int $rot Rotanteil (unterscheidet Bilder).
 * @return string JPEG-Daten (600×400, also nicht quadratisch).
 */
function az_testbild( int $rot = 200 ): string {
	$bild = imagecreatetruecolor( 600, 400 );
	imagefill( $bild, 0, 0, imagecolorallocate( $bild, $rot, 80, 40 ) );
	ob_start();
	imagejpeg( $bild );
	return (string) ob_get_clean();
}

/**
 * Führt einen Abgleich mit Auslöser „test“ aus.
 *
 * @param bool $probelauf Probelauf.
 * @return array
 */
function az_sync( bool $probelauf = false ): array {
	return Plugin::instanz()->synchronisierung->ausfuehren( 'test', $probelauf );
}
