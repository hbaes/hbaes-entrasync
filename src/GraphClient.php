<?php
/**
 * Minimaler Client für Microsoft Graph (Client-Credentials-Flow). Liest Benutzer und Gruppen, schreibt nie nach Entra ID.
 * Einzige schreibende Aktion ist der Mailversand (sendMail).
 *
 * Benötigte Anwendungsberechtigungen (mit Administratorzustimmung):
 * User.Read.All (Benutzer, Manager, Profilfotos), bei Einschränkung auf eine Gruppe zusätzlich GroupMember.Read.All.
 * Lässt ein Mandant die Profilfotos damit nicht zu, hilft ProfilePhoto.Read.All. Für den Mailversand Mail.Send.
 *
 * @package HbaesAzureSync
 */

namespace Hbaes\AzureSync;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ruft Benutzer aus Entra ID ab. Alle HTTP-Aufrufe laufen über wp_remote_*() (in Tests per pre_http_request gemockt).
 */
final class GraphClient {

	private const GRAPH  = 'https://graph.microsoft.com/v1.0';
	private const FELDER = 'id,displayName,givenName,surname,mail,userPrincipalName,accountEnabled,'
		. 'businessPhones,mobilePhone,jobTitle,department,streetAddress,postalCode,city,state,country';

	/** Vorgesetzter wird mitgeladen. Mit $expand liefert Graph höchstens 100 Benutzer je Seite. */
	private const EXPAND = 'manager($select=id,displayName)';

	/** Schutz gegen Endlosschleifen beim Paging (100 Benutzer je Seite). */
	private const MAX_SEITEN = 1000;

	/** Größtes Profilfoto, das heruntergeladen wird (Graph liefert bis 648×648 bzw. das Original). */
	private const MAX_FOTO_BYTES = 5 * MB_IN_BYTES;

	/** Wiederholungen nach Drosselung (429) oder vorübergehendem Ausfall (503, 504). */
	public const MAX_WIEDERHOLUNGEN = 3;

	/** Längste Wartezeit je Wiederholung in Sekunden (auch wenn Retry-After mehr verlangt). */
	public const MAX_WARTEZEIT = 30;

	/**
	 * Konstruktor.
	 *
	 * @param Einstellungen $einstellungen Einstellungen.
	 */
	public function __construct( private readonly Einstellungen $einstellungen ) {
	}

	/**
	 * Alle Benutzer des Mandanten bzw. (transitiv) der eingestellten Gruppe, normalisiert.
	 *
	 * @return array<int, array<string, mixed>> Siehe normalisieren().
	 * @throws GraphFehler Bei Anmelde-, Verbindungs- oder API-Fehlern.
	 */
	public function benutzer_abrufen(): array {
		$gruppe = (string) $this->einstellungen->wert( 'gruppe_id' );
		$url    = '' !== $gruppe
			? self::GRAPH . '/groups/' . rawurlencode( $gruppe ) . '/transitiveMembers/microsoft.graph.user'
			: self::GRAPH . '/users';
		$url   .= '?$select=' . self::FELDER . '&$expand=' . self::EXPAND . '&$top=999';

		$benutzer = array();
		$seiten   = 0;
		while ( is_string( $url ) && '' !== $url && $seiten++ < self::MAX_SEITEN ) {
			$antwort = $this->anfrage( $url );
			foreach ( (array) ( $antwort['value'] ?? array() ) as $eintrag ) {
				if ( is_array( $eintrag ) ) {
					$benutzer[] = self::normalisieren( $eintrag );
				}
			}
			$url = $antwort['@odata.nextLink'] ?? null;
		}
		return $benutzer;
	}

	/**
	 * Ein einzelner Benutzer, null wenn er in Entra ID nicht (mehr) existiert.
	 *
	 * @param string $objekt_id Objekt-ID in Entra ID.
	 * @return array<string, mixed>|null
	 * @throws GraphFehler Bei anderen Fehlern als 404.
	 */
	public function benutzer_holen( string $objekt_id ): ?array {
		try {
			return self::normalisieren(
				$this->anfrage( self::GRAPH . '/users/' . rawurlencode( $objekt_id ) . '?$select=' . self::FELDER . '&$expand=' . self::EXPAND )
			);
		} catch ( GraphFehler $fehler ) {
			if ( 404 === $fehler->getCode() ) {
				return null;
			}
			throw $fehler;
		}
	}

	/**
	 * Alle Gruppen des Mandanten (Sicherheitsgruppen, Microsoft-365-Gruppen, Verteilerlisten).
	 *
	 * @return array<int, array{objekt_id: string, name: string}>
	 * @throws GraphFehler Bei Fehlern (z. B. 403 ohne GroupMember.Read.All).
	 */
	public function gruppen_abrufen(): array {
		return $this->gruppenliste( self::GRAPH . '/groups?$select=id,displayName&$top=999' );
	}

	/**
	 * Alle Gruppen, in denen ein Benutzer (auch über verschachtelte Gruppen) Mitglied ist.
	 *
	 * @param string $objekt_id Objekt-ID des Benutzers.
	 * @return array<int, array{objekt_id: string, name: string}>
	 * @throws GraphFehler Bei Fehlern.
	 */
	public function benutzer_gruppen( string $objekt_id ): array {
		return $this->gruppenliste( self::GRAPH . '/users/' . rawurlencode( $objekt_id ) . '/transitiveMemberOf/microsoft.graph.group?$select=id,displayName&$top=999' );
	}

	/**
	 * Liest eine Gruppenliste (alle Seiten) ins Format objekt_id/name.
	 *
	 * @param string $url Erste Seite.
	 * @return array<int, array{objekt_id: string, name: string}>
	 * @throws GraphFehler Bei Fehlern.
	 */
	private function gruppenliste( string $url ): array {
		$gruppen = array();
		foreach ( $this->alle_seiten( $url ) as $eintrag ) {
			$id = (string) ( $eintrag['id'] ?? '' );
			if ( '' !== $id ) {
				$gruppen[] = array(
					'objekt_id' => $id,
					'name'      => trim( (string) ( $eintrag['displayName'] ?? '' ) ),
				);
			}
		}
		return $gruppen;
	}

	/**
	 * Objekt-IDs aller Benutzer, die (auch über verschachtelte Gruppen) Mitglied einer Gruppe sind.
	 *
	 * @param string $gruppe_id Objekt-ID der Gruppe.
	 * @return string[]
	 * @throws GraphFehler Bei Fehlern.
	 */
	public function gruppenmitglieder( string $gruppe_id ): array {
		$url = self::GRAPH . '/groups/' . rawurlencode( $gruppe_id ) . '/transitiveMembers/microsoft.graph.user?$select=id&$top=999';
		return array_values( array_filter( array_map( static fn( $e ) => (string) ( $e['id'] ?? '' ), $this->alle_seiten( $url ) ) ) );
	}

	/**
	 * Sammelt die Einträge aller Seiten einer Liste (@odata.nextLink).
	 *
	 * @param string $url Erste Seite.
	 * @return array<int, array<string, mixed>>
	 * @throws GraphFehler Bei Fehlern.
	 */
	private function alle_seiten( string $url ): array {
		$eintraege = array();
		$seiten    = 0;
		while ( is_string( $url ) && '' !== $url && $seiten++ < self::MAX_SEITEN ) {
			$antwort = $this->anfrage( $url );
			foreach ( (array) ( $antwort['value'] ?? array() ) as $eintrag ) {
				if ( is_array( $eintrag ) ) {
					$eintraege[] = $eintrag;
				}
			}
			$url = $antwort['@odata.nextLink'] ?? null;
		}
		return $eintraege;
	}

	/**
	 * ETag des Profilfotos, null wenn der Benutzer keines hat (404 ImageNotFound).
	 *
	 * @param string $objekt_id Objekt-ID in Entra ID.
	 * @return string|null
	 * @throws GraphFehler Bei anderen Fehlern als 404.
	 */
	public function foto_etag( string $objekt_id ): ?string {
		try {
			$daten = $this->anfrage( self::GRAPH . '/users/' . rawurlencode( $objekt_id ) . '/photo' );
		} catch ( GraphFehler $fehler ) {
			if ( 404 === $fehler->getCode() ) {
				return null;
			}
			throw $fehler;
		}
		$etag = (string) ( $daten['@odata.mediaEtag'] ?? '' );
		// Ohne ETag aus Breite×Höhe ableiten, damit ein Foto trotzdem nur einmal geladen wird.
		return '' !== $etag ? $etag : 'groesse-' . (int) ( $daten['width'] ?? 0 ) . 'x' . (int) ( $daten['height'] ?? 0 );
	}

	/**
	 * Bilddaten des Profilfotos (Original).
	 *
	 * @param string $objekt_id Objekt-ID in Entra ID.
	 * @return string Binärdaten.
	 * @throws GraphFehler Bei Fehlern oder zu großem Foto.
	 */
	public function foto_laden( string $objekt_id ): string {
		$daten = $this->roh_anfrage( self::GRAPH . '/users/' . rawurlencode( $objekt_id ) . '/photo/$value' );
		if ( strlen( $daten ) > self::MAX_FOTO_BYTES ) {
			throw new GraphFehler( 'Profilfoto ist größer als 5 MB.', 0 );
		}
		return $daten;
	}

	/**
	 * Transient-Schlüssel des Tokens (je Mandant und App).
	 *
	 * @return string
	 */
	public function token_schluessel(): string {
		return 'hbaes_azuresync_token_' . md5( $this->einstellungen->wert( 'mandant_id' ) . '|' . $this->einstellungen->wert( 'client_id' ) );
	}

	/**
	 * Bringt einen Graph-Eintrag in das interne Format.
	 *
	 * @param array<string, mixed> $eintrag Rohdaten aus Graph.
	 * @return array<string, mixed> Schlüssel: objekt_id, anzeigename, vorname, nachname, email, upn, aktiv (bool) sowie die
	 *                              Profilfelder telefon, mobiltelefon, position, abteilung, strasse, plz, ort, bundesland,
	 *                              land, manager_objekt_id, manager_name (jeweils string, '' wenn leer).
	 */
	public static function normalisieren( array $eintrag ): array {
		$upn     = strtolower( (string) ( $eintrag['userPrincipalName'] ?? '' ) );
		$text    = static fn( string $feld ): string => trim( (string) ( $eintrag[ $feld ] ?? '' ) );
		$manager = is_array( $eintrag['manager'] ?? null ) ? $eintrag['manager'] : array();
		return array(
			'objekt_id'         => (string) ( $eintrag['id'] ?? '' ),
			'anzeigename'       => $text( 'displayName' ),
			'vorname'           => $text( 'givenName' ),
			'nachname'          => $text( 'surname' ),
			'email'             => strtolower( (string) ( $eintrag['mail'] ?? $upn ) ),
			'upn'               => $upn,
			'aktiv'             => (bool) ( $eintrag['accountEnabled'] ?? true ),
			'telefon'           => implode( ', ', array_filter( array_map( 'trim', (array) ( $eintrag['businessPhones'] ?? array() ) ) ) ),
			'mobiltelefon'      => $text( 'mobilePhone' ),
			'position'          => $text( 'jobTitle' ),
			'abteilung'         => $text( 'department' ),
			'strasse'           => $text( 'streetAddress' ),
			'plz'               => $text( 'postalCode' ),
			'ort'               => $text( 'city' ),
			'bundesland'        => $text( 'state' ),
			'land'              => $text( 'country' ),
			'manager_objekt_id' => (string) ( $manager['id'] ?? '' ),
			'manager_name'      => trim( (string) ( $manager['displayName'] ?? '' ) ),
		);
	}

	/**
	 * GET-Anfrage an Graph mit JSON-Antwort.
	 *
	 * @param string $url Vollständige URL.
	 * @return array<string, mixed>
	 * @throws GraphFehler Bei Fehlern.
	 */
	private function anfrage( string $url ): array {
		$daten = json_decode( $this->roh_anfrage( $url ), true );
		return is_array( $daten ) ? $daten : array();
	}

	/**
	 * Sendet eine E-Mail als das angegebene Postfach (POST /users/{postfach}/sendMail, Anwendungsberechtigung Mail.Send).
	 *
	 * @param string               $postfach  Absenderpostfach (UPN, E-Mail oder Objekt-ID).
	 * @param array<string, mixed> $nachricht Graph-Ressource message (subject, body, toRecipients …).
	 * @param bool                 $speichern In „Gesendete Elemente“ ablegen.
	 * @return void
	 * @throws GraphFehler Bei Fehlern.
	 */
	public function mail_senden( string $postfach, array $nachricht, bool $speichern ): void {
		$this->roh_anfrage(
			self::GRAPH . '/users/' . rawurlencode( $postfach ) . '/sendMail',
			'POST',
			array(
				'message'         => $nachricht,
				'saveToSentItems' => $speichern,
			),
			'Mail.Send (oder eine Exchange-Zugriffsrichtlinie sperrt das Postfach)'
		);
	}

	/**
	 * Anfrage an Graph, Rückgabe des unveränderten Antwortkörpers.
	 *
	 * @param string                    $url          Vollständige URL.
	 * @param string                    $methode      HTTP-Methode.
	 * @param array<string, mixed>|null $json         Körper als JSON (nur bei POST).
	 * @param string                    $berechtigung Benötigte Berechtigung für den Hinweis bei 403 ('' = Benutzer/Gruppen).
	 * @return string
	 * @throws GraphFehler Bei Fehlern.
	 */
	private function roh_anfrage( string $url, string $methode = 'GET', ?array $json = null, string $berechtigung = '' ): string {
		$argumente = array(
			'method'  => $methode,
			'timeout' => 20,
			'headers' => array(
				'Authorization'    => 'Bearer ' . $this->token(),
				'ConsistencyLevel' => 'eventual',
			),
		);
		if ( null !== $json ) {
			$argumente['headers']['Content-Type'] = 'application/json';
			$argumente['body']                    = (string) wp_json_encode( $json );
		}
		$versuch = 0;
		while ( true ) {
			$antwort = wp_remote_request( $url, $argumente );
			if ( is_wp_error( $antwort ) ) {
				throw new GraphFehler( esc_html( $antwort->get_error_message() ), 0 );
			}
			$code = (int) wp_remote_retrieve_response_code( $antwort );
			if ( $versuch >= self::MAX_WIEDERHOLUNGEN || ! self::wiederholbar( $code, $methode ) ) {
				break;
			}
			++$versuch;
			$this->warten( $antwort, $code, $versuch, $url );
		}
		$koerper = (string) wp_remote_retrieve_body( $antwort );
		if ( $code < 200 || $code >= 300 ) {
			$daten = json_decode( $koerper, true );
			// Token beim nächsten Versuch neu holen: Bei 401 ist es abgelaufen oder widerrufen. Bei 403 fehlen ihm
			// Berechtigungen, und erst ein neues Token enthält eine inzwischen erteilte Administratorzustimmung.
			if ( 401 === $code || 403 === $code ) {
				delete_transient( $this->token_schluessel() );
			}
			$meldung = is_array( $daten ) ? (string) ( $daten['error']['message'] ?? '' ) : '';
			$meldung = sprintf( 'Graph-Fehler %d: %s', $code, '' !== $meldung ? $meldung : 'unbekannt' );
			if ( $versuch > 0 ) {
				$meldung .= sprintf( ' (nach %d Wiederholungen)', $versuch );
			}
			if ( 403 === $code ) {
				if ( '' === $berechtigung ) {
					$berechtigung = 'User.Read.All' . ( '' !== $this->einstellungen->wert( 'gruppe_id' ) ? ' bzw. GroupMember.Read.All' : '' );
				}
				$meldung .= ' – Der App fehlt die Anwendungsberechtigung (nicht „delegiert“) ' . $berechtigung . ' oder die Administratorzustimmung.';
			}
			throw new GraphFehler( esc_html( $meldung ), (int) $code );
		}
		return $koerper;
	}

	/**
	 * Ob eine Antwort wiederholt werden darf: 429 (Drosselung) und 503 immer, 504 nur bei GET. Ein POST mit 504 kann
	 * schon ausgeführt worden sein (z. B. eine gesendete Mail), eine Wiederholung würde ihn verdoppeln.
	 *
	 * @param int    $code    HTTP-Status.
	 * @param string $methode HTTP-Methode.
	 * @return bool
	 */
	private static function wiederholbar( int $code, string $methode ): bool {
		return 429 === $code || 503 === $code || ( 504 === $code && 'GET' === $methode );
	}

	/**
	 * Wartet vor einer Wiederholung: so lange, wie Retry-After verlangt (Sekunden oder HTTP-Datum), sonst 2, 4, 8 …
	 * Sekunden, höchstens MAX_WARTEZEIT.
	 *
	 * @param array<string, mixed> $antwort Antwort von wp_remote_request().
	 * @param int                  $code    HTTP-Status.
	 * @param int                  $versuch Nummer der Wiederholung (ab 1).
	 * @param string               $url     Angefragte URL.
	 * @return void
	 */
	private function warten( array $antwort, int $code, int $versuch, string $url ): void {
		$kopf = wp_remote_retrieve_header( $antwort, 'retry-after' );
		$kopf = trim( (string) ( is_array( $kopf ) ? reset( $kopf ) : $kopf ) );
		if ( is_numeric( $kopf ) ) {
			$sekunden = (int) ceil( (float) $kopf );
		} elseif ( '' !== $kopf && false !== strtotime( $kopf ) ) {
			$sekunden = (int) strtotime( $kopf ) - time();
		} else {
			$sekunden = 2 ** $versuch;
		}
		$sekunden = min( self::MAX_WARTEZEIT, max( 1, $sekunden ) );

		/**
		 * Filtert die Wartezeit vor einer Wiederholung nach 429, 503 oder 504 (Tests setzen sie auf 0).
		 *
		 * @param int    $sekunden Wartezeit (1 bis MAX_WARTEZEIT).
		 * @param int    $code     HTTP-Status.
		 * @param int    $versuch  Nummer der Wiederholung (ab 1).
		 * @param string $url      Angefragte URL.
		 */
		$sekunden = (int) apply_filters( 'hbaes_azuresync_drosselung_wartezeit', $sekunden, $code, $versuch, $url );
		if ( $sekunden > 0 ) {
			sleep( $sekunden );
		}
	}

	/**
	 * Zugriffstoken (gecacht als Transient bis kurz vor Ablauf).
	 *
	 * @return string
	 * @throws GraphFehler Bei unvollständigen Zugangsdaten oder Anmeldefehlern.
	 */
	private function token(): string {
		$schluessel = $this->token_schluessel();
		$token      = get_transient( $schluessel );
		if ( is_string( $token ) && '' !== $token ) {
			return $token;
		}
		if ( ! $this->einstellungen->vollstaendig() ) {
			throw new GraphFehler( 'Zugangsdaten unvollständig (Mandant, Client-ID, Client-Secret).', 0 );
		}

		$antwort = wp_remote_post(
			$this->anmelde_url( 'token' ),
			array(
				'timeout' => 20,
				'body'    => array(
					'client_id'     => (string) $this->einstellungen->wert( 'client_id' ),
					'client_secret' => $this->einstellungen->client_secret(),
					'scope'         => 'https://graph.microsoft.com/.default',
					'grant_type'    => 'client_credentials',
				),
			)
		);
		if ( is_wp_error( $antwort ) ) {
			throw new GraphFehler( esc_html( $antwort->get_error_message() ), 0 );
		}
		$code  = (int) wp_remote_retrieve_response_code( $antwort );
		$daten = json_decode( (string) wp_remote_retrieve_body( $antwort ), true );
		if ( 200 !== $code || ! is_array( $daten ) || empty( $daten['access_token'] ) ) {
			$meldung = is_array( $daten ) ? (string) ( $daten['error_description'] ?? $daten['error'] ?? '' ) : '';
			throw new GraphFehler( esc_html( sprintf( 'Anmeldung an Entra ID fehlgeschlagen (%d): %s', $code, '' !== $meldung ? $meldung : 'unbekannt' ) ), (int) $code );
		}

		$token = (string) $daten['access_token'];
		set_transient( $schluessel, $token, max( 60, (int) ( $daten['expires_in'] ?? 3600 ) - 120 ) );
		return $token;
	}

	/**
	 * Endpunkt der Microsoft-Identitätsplattform des eingestellten Mandanten.
	 *
	 * @param string $art 'authorize' oder 'token'.
	 * @return string
	 */
	public function anmelde_url( string $art ): string {
		return 'https://login.microsoftonline.com/' . rawurlencode( (string) $this->einstellungen->wert( 'mandant_id' ) ) . '/oauth2/v2.0/' . $art;
	}

	/**
	 * SSO: löst einen Autorisierungscode (mit PKCE-Verifier) am Token-Endpunkt ein.
	 *
	 * @param string $code         Autorisierungscode aus dem Rückruf.
	 * @param string $verifier     PKCE-Code-Verifier.
	 * @param string $redirect_uri Dieselbe Redirect-URI wie bei der Anfrage.
	 * @return string ID-Token (JWT).
	 * @throws GraphFehler Wenn Microsoft kein ID-Token liefert.
	 */
	public function code_einloesen( string $code, string $verifier, string $redirect_uri ): string {
		$antwort = wp_remote_post(
			$this->anmelde_url( 'token' ),
			array(
				'timeout' => 20,
				'body'    => array(
					'client_id'     => (string) $this->einstellungen->wert( 'client_id' ),
					'client_secret' => $this->einstellungen->client_secret(),
					'grant_type'    => 'authorization_code',
					'code'          => $code,
					'code_verifier' => $verifier,
					'redirect_uri'  => $redirect_uri,
					'scope'         => 'openid profile email',
				),
			)
		);
		if ( is_wp_error( $antwort ) ) {
			throw new GraphFehler( esc_html( $antwort->get_error_message() ), 0 );
		}
		$code_http = (int) wp_remote_retrieve_response_code( $antwort );
		$daten     = json_decode( (string) wp_remote_retrieve_body( $antwort ), true );
		if ( 200 !== $code_http || ! is_array( $daten ) || empty( $daten['id_token'] ) ) {
			$meldung = is_array( $daten ) ? (string) ( $daten['error_description'] ?? $daten['error'] ?? '' ) : '';
			throw new GraphFehler( esc_html( sprintf( 'Code-Einlösung fehlgeschlagen (%d): %s', $code_http, '' !== $meldung ? $meldung : 'unbekannt' ) ), (int) $code_http );
		}
		return (string) $daten['id_token'];
	}
}
