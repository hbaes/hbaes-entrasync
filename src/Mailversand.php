<?php
/**
 * E-Mail-Versand von WordPress über Microsoft Graph.
 *
 * @package HbaesAzureSync
 */

namespace Hbaes\AzureSync;

use PHPMailer\PHPMailer\Exception as PhpMailerFehler;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Leitet wp_mail() über POST /users/{postfach}/sendMail (Anwendungsberechtigung Mail.Send). Sind die Anhänge zusammen
 * größer als 3 MB, geht die Mail als Entwurf mit Upload-Session raus (zusätzlich Mail.ReadWrite).
 *
 * Absender ist immer das eingestellte Postfach. Eine abweichende From-Adresse (z. B. Besucher eines Kontaktformulars)
 * wird zum Reply-To, sofern keins gesetzt ist. Jede Mail steht im Mail-Protokoll (Empfänger, Betreff, Anhänge,
 * Verfahren, Fehler). Scheitert Graph, liefert wp_mail() false (wp_mail_failed). Es gibt keinen Rückfall auf mail().
 * Nur nicht zugestellte Mails werden samt Inhalt verschlüsselt gespeichert (Tresor, MailProtokoll::ABLAGE_TAGE), damit
 * man sie ansehen und erneut senden kann (erneut_senden()).
 */
final class Mailversand {
	// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Eigenschaften von PHPMailer.

	/** Graph lehnt sendMail-Anfragen über 4 MB ab, Base64 vergrößert die Anhänge um ein Drittel. Darüber: Upload-Session. */
	public const MAX_ANHAENGE_BYTES = 3 * MB_IN_BYTES;

	/** Größte Summe aller Anhänge (Grenze von Exchange Online für eine Nachricht). */
	public const MAX_GESAMT_BYTES = 150 * MB_IN_BYTES;

	/** Anhänge nicht zugestellter Mails werden nur bis zu dieser Summe gespeichert (sonst ohne Anhänge, nicht erneut sendbar). */
	public const MAX_ABLAGE_BYTES = 5 * MB_IN_BYTES;

	/** Auslöser im Mail-Protokoll für das erneute Senden einer nicht zugestellten Mail. */
	public const AUSLOESER_ERNEUT = 'erneut';

	/**
	 * Auslöser für das Mail-Protokoll ('wp_mail', bei der Testmail 'test').
	 *
	 * @var string
	 */
	private string $ausloeser = 'wp_mail';

	/**
	 * Ob die laufende Mail schon im Protokoll steht (senden() schreibt selbst, wp_mail_failed nur sonst).
	 *
	 * @var bool
	 */
	private bool $protokolliert = false;

	/**
	 * Konstruktor.
	 *
	 * @param Einstellungen $einstellungen Einstellungen.
	 * @param GraphClient   $graph         Graph-Client.
	 * @param MailProtokoll $protokoll     Mail-Protokoll.
	 */
	public function __construct(
		private readonly Einstellungen $einstellungen,
		private readonly GraphClient $graph,
		private readonly MailProtokoll $protokoll
	) {
	}

	/**
	 * Registriert den Hook. Ob Graph verwendet wird, entscheidet installieren() bei jedem Aufruf von wp_mail().
	 *
	 * @return void
	 */
	public function registrieren(): void {
		add_filter( 'pre_wp_mail', array( $this, 'installieren' ), 10, 1 );
		add_action( 'wp_mail_failed', array( $this, 'fehlgeschlagen' ) );
	}

	/**
	 * Action wp_mail_failed: protokolliert Fehler, die vor dem Versand über Graph auftreten (z. B. ungültige Adresse,
	 * PHPMailer lehnt die Nachricht ab). Fehler aus senden() stehen schon im Protokoll.
	 *
	 * @param \WP_Error $fehler Fehler mit den Maildaten (to, subject …) als Daten.
	 * @return void
	 */
	public function fehlgeschlagen( $fehler ): void {
		if ( $this->protokolliert || ! $this->aktiv() || ! $fehler instanceof \WP_Error ) {
			return;
		}
		$daten = (array) $fehler->get_error_data();
		$this->protokoll->schreiben(
			array(
				'ausloeser'  => $this->ausloeser,
				'status'     => MailProtokoll::FEHLER,
				'verfahren'  => '',
				'absender'   => strtolower( (string) $this->einstellungen->wert( 'mail_absender' ) ),
				'empfaenger' => array_map( 'strval', (array) ( $daten['to'] ?? array() ) ),
				'betreff'    => (string) ( $daten['subject'] ?? '' ),
				'anhaenge'   => count( (array) ( $daten['attachments'] ?? array() ) ),
				'meldung'    => 'Vor dem Versand: ' . $fehler->get_error_message(),
			)
		);
	}

	/**
	 * Ob der Versand über Graph eingeschaltet und vollständig eingerichtet ist.
	 *
	 * @return bool
	 */
	public function aktiv(): bool {
		return $this->einstellungen->wert( 'mail_aktiv' )
			&& $this->einstellungen->vollstaendig()
			&& is_email( (string) $this->einstellungen->wert( 'mail_absender' ) );
	}

	/**
	 * Filter pre_wp_mail: setzt die globale PHPMailer-Instanz auf GraphMailer (bzw. zurück, wenn ausgeschaltet).
	 * Der Rückgabewert bleibt unverändert, wp_mail() läuft also normal weiter.
	 *
	 * @param mixed $vorher Bisheriger Wert (null = wp_mail() läuft weiter).
	 * @return mixed
	 */
	public function installieren( mixed $vorher ): mixed {
		global $phpmailer;
		$this->protokolliert = false;
		if ( ! $this->aktiv() ) {
			if ( $phpmailer instanceof GraphMailer ) {
				// wp_mail() legt dann wieder einen normalen WP_PHPMailer an.
				$phpmailer = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			}
			return $vorher;
		}
		if ( ! ( $phpmailer instanceof GraphMailer ) ) {
			require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
			require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
			require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
			require_once ABSPATH . WPINC . '/class-wp-phpmailer.php';
			$phpmailer = new GraphMailer( $this ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Gewollt: wp_mail() verwendet diese Instanz.
		}
		return $vorher;
	}

	/**
	 * Versendet die von wp_mail() aufgebaute Nachricht über Graph.
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $mailer Fertig befüllte Instanz.
	 * @return void
	 * @throws PhpMailerFehler Wenn der Versand scheitert.
	 * @throws \RuntimeException Nur intern (Anhänge über 150 MB), wird abgefangen und als PhpMailerFehler weitergegeben.
	 */
	public function senden( \PHPMailer\PHPMailer\PHPMailer $mailer ): void {
		$postfach = strtolower( (string) $this->einstellungen->wert( 'mail_absender' ) );
		$start    = microtime( true );
		$this->immer_kopie( $mailer );
		// Ab hier schreibt senden() selbst ins Protokoll (Erfolg und Fehler).
		$this->protokolliert = true;
		$eintrag             = array(
			'ausloeser'  => $this->ausloeser,
			'verfahren'  => 'sendMail',
			'absender'   => $postfach,
			'empfaenger' => self::empfaenger_text( $mailer ),
			'betreff'    => (string) $mailer->Subject,
		);
		$this->graph->wartezeit_zuruecksetzen();
		$anhaenge = null;
		try {
			$anhaenge             = $this->anhaenge_lesen( $mailer );
			$summe                = array_sum( array_map( static fn( array $a ): int => strlen( $a['daten'] ), $anhaenge ) );
			$eintrag['anhaenge']  = count( $anhaenge );
			$eintrag['groesse']   = $summe;
			$eintrag['verfahren'] = $summe > self::MAX_ANHAENGE_BYTES ? 'upload' : 'sendMail';
			if ( $summe > self::MAX_GESAMT_BYTES ) {
				throw new \RuntimeException( 'Anhänge sind größer als 150 MB (Grenze von Exchange Online).' );
			}
			if ( 'upload' === $eintrag['verfahren'] ) {
				$this->graph->mail_mit_upload_senden( $postfach, $this->nachricht( $mailer, $postfach, false ), $anhaenge );
			} else {
				$this->graph->mail_senden( $postfach, $this->nachricht( $mailer, $postfach ), (bool) $this->einstellungen->wert( 'mail_gesendete_speichern' ) );
			}
		} catch ( GraphFehler | \RuntimeException $fehler ) {
			$this->protokoll->schreiben(
				array(
					'status'   => MailProtokoll::FEHLER,
					'dauer_ms' => (int) round( ( microtime( true ) - $start ) * 1000 ),
					'meldung'  => $fehler->getMessage(),
					'inhalt'   => $this->ablage_packen( $mailer, $postfach, $anhaenge ),
				) + $eintrag
			);
			throw new PhpMailerFehler( esc_html( $fehler->getMessage() ), (int) $fehler->getCode(), $fehler ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- $fehler ist nur die Ursache.
		}
		$this->protokoll->schreiben(
			array(
				'status'   => MailProtokoll::GESENDET,
				'dauer_ms' => (int) round( ( microtime( true ) - $start ) * 1000 ),
				'meldung'  => 'upload' === $eintrag['verfahren'] ? 'Entwurf mit Upload-Session, liegt in „Gesendete Elemente“.' : '',
			) + $eintrag
		);
	}

	/**
	 * Ergänzt die Adressen aus „Immer CC“ und „Immer BCC“. PHPMailer überspringt Adressen, die schon Empfänger sind
	 * (To, Cc oder Bcc), es gibt also keine doppelten Zustellungen.
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $mailer Befüllte Instanz.
	 * @return void
	 */
	private function immer_kopie( \PHPMailer\PHPMailer\PHPMailer $mailer ): void {
		foreach ( (array) $this->einstellungen->wert( 'mail_immer_cc' ) as $adresse ) {
			$mailer->addCC( (string) $adresse );
		}
		foreach ( (array) $this->einstellungen->wert( 'mail_immer_bcc' ) as $adresse ) {
			$mailer->addBCC( (string) $adresse );
		}
	}

	/**
	 * Empfänger (To, Cc, Bcc) für das Protokoll, Bcc gekennzeichnet.
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $mailer Befüllte Instanz.
	 * @return string[]
	 */
	private static function empfaenger_text( \PHPMailer\PHPMailer\PHPMailer $mailer ): array {
		$liste = array();
		foreach ( array(
			''      => $mailer->getToAddresses(),
			'Cc: '  => $mailer->getCcAddresses(),
			'Bcc: ' => $mailer->getBccAddresses(),
		) as $praefix => $adressen ) {
			foreach ( $adressen as $a ) {
				$liste[] = $praefix . (string) $a[0];
			}
		}
		return $liste;
	}

	/**
	 * Baut die Graph-Ressource message aus der PHPMailer-Instanz.
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $mailer        Befüllte Instanz.
	 * @param string                         $postfach      Absenderpostfach.
	 * @param bool                           $mit_anhaengen Anhänge als attachments einbetten (nur bis MAX_ANHAENGE_BYTES).
	 * @return array<string, mixed>
	 * @throws \RuntimeException Bei unlesbaren Anhängen oder (mit $mit_anhaengen) Anhängen über 3 MB.
	 */
	public function nachricht( \PHPMailer\PHPMailer\PHPMailer $mailer, string $postfach, bool $mit_anhaengen = true ): array {
		$name = (string) $mailer->FromName;
		if ( '' === $name || 'WordPress' === $name ) {
			$name = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		}

		$nachricht = array(
			'subject'      => (string) $mailer->Subject,
			'body'         => array(
				'contentType' => 'text/html' === $mailer->ContentType ? 'HTML' : 'Text',
				'content'     => (string) $mailer->Body,
			),
			'from'         => self::adresse( $postfach, $name ),
			'toRecipients' => self::adressen( $mailer->getToAddresses() ),
		);
		foreach ( array(
			'ccRecipients'  => $mailer->getCcAddresses(),
			'bccRecipients' => $mailer->getBccAddresses(),
			'replyTo'       => array_values( $mailer->getReplyToAddresses() ),
		) as $feld => $liste ) {
			if ( $liste ) {
				$nachricht[ $feld ] = self::adressen( $liste );
			}
		}

		// Abweichender Absender (z. B. Besucher im Kontaktformular) wird zum Reply-To. Der Standardabsender von
		// WordPress (wordpress@domain) ist keine echte Adresse.
		$von = strtolower( (string) $mailer->From );
		if ( ! isset( $nachricht['replyTo'] ) && is_email( $von ) && $von !== $postfach && ! str_starts_with( $von, 'wordpress@' ) ) {
			$nachricht['replyTo'] = array( self::adresse( $von, (string) $mailer->FromName ) );
		}

		// Eigene Header: Graph erlaubt nur solche mit „X-“.
		$header = array();
		foreach ( $mailer->getCustomHeaders() as $kopf ) {
			if ( 0 === stripos( (string) $kopf[0], 'x-' ) ) {
				$header[] = array(
					'name'  => (string) $kopf[0],
					'value' => (string) $kopf[1],
				);
			}
		}
		if ( $header ) {
			$nachricht['internetMessageHeaders'] = $header;
		}

		$anhaenge = $mit_anhaengen ? $this->anhaenge( $mailer ) : array();
		if ( $anhaenge ) {
			$nachricht['attachments'] = $anhaenge;
		}
		return $nachricht;
	}

	/**
	 * Anhänge (auch eingebettete Bilder) als fileAttachment.
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $mailer Befüllte Instanz.
	 * @return array<int, array<string, mixed>>
	 * @throws \RuntimeException Bei zu großen oder unlesbaren Anhängen.
	 */
	private function anhaenge( \PHPMailer\PHPMailer\PHPMailer $mailer ): array {
		$anhaenge = array();
		$summe    = 0;
		foreach ( $this->anhaenge_lesen( $mailer ) as $anhang ) {
			$summe += strlen( $anhang['daten'] );
			if ( $summe > self::MAX_ANHAENGE_BYTES ) {
				throw new \RuntimeException( 'Anhänge sind größer als 3 MB (Grenze von sendMail).' );
			}
			$anhaenge[] = self::anhang_graph( $anhang );
		}
		return $anhaenge;
	}

	/**
	 * Ein Anhang als fileAttachment von Graph.
	 *
	 * @param array{name: string, typ: string, daten: string, inline: bool, cid: string} $anhang Anhang.
	 * @return array<string, mixed>
	 */
	private static function anhang_graph( array $anhang ): array {
		$eintrag = array(
			'@odata.type'  => '#microsoft.graph.fileAttachment',
			'name'         => $anhang['name'],
			'contentType'  => $anhang['typ'],
			'contentBytes' => base64_encode( $anhang['daten'] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Format von Graph.
		);
		if ( $anhang['inline'] ) {
			$eintrag['isInline']  = true;
			$eintrag['contentId'] = $anhang['cid'];
		}
		return $eintrag;
	}

	/**
	 * Packt eine nicht zugestellte Mail für die Ablage: Graph-Nachricht ohne Anhänge, Anhänge (bis MAX_ABLAGE_BYTES)
	 * und deren Namen, verschlüsselt mit Tresor.
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer        $mailer   Befüllte Instanz.
	 * @param string                                $postfach Absenderpostfach.
	 * @param array<int, array<string, mixed>>|null $anhaenge Gelesene Anhänge (null = nicht lesbar).
	 * @return string Verschlüsselter Inhalt, leer wenn nicht gespeichert werden kann.
	 */
	private function ablage_packen( \PHPMailer\PHPMailer\PHPMailer $mailer, string $postfach, ?array $anhaenge ): string {
		try {
			$nachricht = $this->nachricht( $mailer, $postfach, false );
		} catch ( \RuntimeException $e ) {
			return '';
		}
		$summe  = null === $anhaenge ? 0 : array_sum( array_map( static fn( array $a ): int => strlen( $a['daten'] ), $anhaenge ) );
		$fehlen = null === $anhaenge || $summe > self::MAX_ABLAGE_BYTES;
		$namen  = array();
		foreach ( $mailer->getAttachments() as $anhang ) {
			$namen[] = array(
				'name'   => (string) $anhang[2],
				'inline' => 'inline' === $anhang[6] && '' !== (string) $anhang[7],
			);
		}
		$daten = array(
			'version'         => 1,
			'nachricht'       => $nachricht,
			'speichern'       => (bool) $this->einstellungen->wert( 'mail_gesendete_speichern' ),
			'anhaenge_fehlen' => $fehlen && $namen,
			'anhaenge_namen'  => $namen,
			'anhaenge'        => array(),
		);
		if ( ! $fehlen ) {
			foreach ( (array) $anhaenge as $anhang ) {
				$daten['anhaenge'][] = array(
					'name'    => $anhang['name'],
					'typ'     => $anhang['typ'],
					'inline'  => $anhang['inline'],
					'cid'     => $anhang['cid'],
					'groesse' => strlen( $anhang['daten'] ),
					'daten'   => base64_encode( $anhang['daten'] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- JSON kann keine Binärdaten.
				);
			}
		}
		$json = wp_json_encode( $daten, JSON_INVALID_UTF8_SUBSTITUTE );
		return false === $json ? '' : Tresor::verschluesseln( $json );
	}

	/**
	 * Gespeicherter Inhalt einer nicht zugestellten Mail.
	 *
	 * @param int $id ID im Mail-Protokoll.
	 * @return array<string, mixed>|null null, wenn es keinen Inhalt gibt oder er nicht lesbar ist (anderer Schlüssel).
	 */
	public function ablage( int $id ): ?array {
		$zeile = $this->protokoll->ablage( $id );
		if ( null === $zeile ) {
			return null;
		}
		$json  = Tresor::entschluesseln( (string) $zeile->inhalt );
		$daten = null === $json ? null : json_decode( $json, true );
		return is_array( $daten ) && isset( $daten['nachricht'] ) ? $daten : null;
	}

	/**
	 * Sendet eine nicht zugestellte Mail erneut über Graph (vom aktuellen Absenderpostfach). Bei Erfolg wird der
	 * gespeicherte Inhalt gelöscht und der ursprüngliche Eintrag ergänzt. Neuer Protokolleintrag mit Auslöser „erneut“.
	 *
	 * @param int $id ID im Mail-Protokoll.
	 * @return true|string true oder Fehlermeldung.
	 */
	public function erneut_senden( int $id ): true|string {
		if ( ! $this->aktiv() ) {
			return __( 'Der Versand über Microsoft Graph ist nicht eingeschaltet oder das Absenderpostfach fehlt.', 'hbaes-azuresync' );
		}
		$zeile = $this->protokoll->ablage( $id );
		if ( null === $zeile ) {
			return __( 'Zu dieser Mail ist kein Inhalt mehr gespeichert.', 'hbaes-azuresync' );
		}
		$daten = $this->ablage( $id );
		if ( null === $daten ) {
			return __( 'Der gespeicherte Inhalt ist nicht lesbar (Schlüssel geändert?).', 'hbaes-azuresync' );
		}
		if ( ! empty( $daten['anhaenge_fehlen'] ) ) {
			return __( 'Die Anhänge dieser Mail wurden nicht gespeichert (zu groß oder nicht lesbar). Sie kann nicht erneut gesendet werden.', 'hbaes-azuresync' );
		}

		$postfach                                     = strtolower( (string) $this->einstellungen->wert( 'mail_absender' ) );
		$nachricht                                    = (array) $daten['nachricht'];
		$nachricht['from']['emailAddress']['address'] = $postfach;
		$anhaenge                                     = array();
		foreach ( (array) $daten['anhaenge'] as $anhang ) {
			$anhaenge[] = array(
				'name'   => (string) $anhang['name'],
				'typ'    => (string) $anhang['typ'],
				'daten'  => (string) base64_decode( (string) $anhang['daten'] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Gespeicherte Anhänge.
				'inline' => (bool) $anhang['inline'],
				'cid'    => (string) $anhang['cid'],
			);
		}
		$summe   = array_sum( array_map( static fn( array $a ): int => strlen( $a['daten'] ), $anhaenge ) );
		$eintrag = array(
			'ausloeser'  => self::AUSLOESER_ERNEUT,
			'verfahren'  => $summe > self::MAX_ANHAENGE_BYTES ? 'upload' : 'sendMail',
			'absender'   => $postfach,
			'empfaenger' => array( (string) $zeile->empfaenger ),
			'betreff'    => (string) $zeile->betreff,
			'anhaenge'   => count( $anhaenge ),
			'groesse'    => $summe,
		);
		$start   = microtime( true );
		$this->graph->wartezeit_zuruecksetzen();
		try {
			if ( 'upload' === $eintrag['verfahren'] ) {
				$this->graph->mail_mit_upload_senden( $postfach, $nachricht, $anhaenge );
			} else {
				if ( $anhaenge ) {
					$nachricht['attachments'] = array_map( array( self::class, 'anhang_graph' ), $anhaenge );
				}
				$this->graph->mail_senden( $postfach, $nachricht, (bool) ( $daten['speichern'] ?? true ) );
			}
		} catch ( GraphFehler | \RuntimeException $fehler ) {
			$this->protokoll->schreiben(
				array(
					'status'   => MailProtokoll::FEHLER,
					'dauer_ms' => (int) round( ( microtime( true ) - $start ) * 1000 ),
					'meldung'  => sprintf( 'Erneuter Versand von Eintrag %d: ', $id ) . $fehler->getMessage(),
				) + $eintrag
			);
			return $fehler->getMessage();
		}
		$neu = $this->protokoll->schreiben(
			array(
				'status'   => MailProtokoll::GESENDET,
				'dauer_ms' => (int) round( ( microtime( true ) - $start ) * 1000 ),
				'meldung'  => sprintf( 'Erneut gesendet (Eintrag %d).', $id ),
			) + $eintrag
		);
		$this->protokoll->ablage_loeschen( $id, sprintf( 'Erneut gesendet am %s UTC (Eintrag %d).', gmdate( 'Y-m-d H:i:s' ), $neu ) );
		return true;
	}

	/**
	 * Verwirft den gespeicherten Inhalt einer nicht zugestellten Mail (der Protokolleintrag bleibt).
	 *
	 * @param int $id ID im Mail-Protokoll.
	 * @return bool
	 */
	public function verwerfen( int $id ): bool {
		return $this->protokoll->ablage_loeschen( $id, sprintf( 'Inhalt verworfen am %s UTC.', gmdate( 'Y-m-d H:i:s' ) ) );
	}

	/**
	 * Liest alle Anhänge (auch eingebettete Bilder) der Instanz.
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $mailer Befüllte Instanz.
	 * @return array<int, array{name: string, typ: string, daten: string, inline: bool, cid: string}>
	 * @throws \RuntimeException Bei unlesbaren Anhängen.
	 */
	private function anhaenge_lesen( \PHPMailer\PHPMailer\PHPMailer $mailer ): array {
		$anhaenge = array();
		// Aufbau je Eintrag (PHPMailer): 0 Pfad bzw. Daten, 1 Dateiname, 2 Name, 3 Kodierung, 4 MIME-Typ,
		// 5 Daten statt Pfad, 6 Disposition, 7 Content-ID.
		foreach ( $mailer->getAttachments() as $anhang ) {
			$daten = $anhang[5] ? (string) $anhang[0] : ( is_readable( (string) $anhang[0] ) ? (string) file_get_contents( (string) $anhang[0] ) : false ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Lokale Datei.
			if ( false === $daten ) {
				throw new \RuntimeException( esc_html( 'Anhang nicht lesbar: ' . $anhang[2] ) );
			}
			$inline     = 'inline' === $anhang[6] && '' !== (string) $anhang[7];
			$anhaenge[] = array(
				'name'   => (string) $anhang[2],
				'typ'    => '' !== (string) $anhang[4] ? (string) $anhang[4] : 'application/octet-stream',
				'daten'  => $daten,
				'inline' => $inline,
				'cid'    => $inline ? (string) $anhang[7] : '',
			);
		}
		return $anhaenge;
	}

	/**
	 * Führt einen Aufruf (z. B. wp_mail()) mit einem eigenen Auslöser für das Mail-Protokoll aus.
	 *
	 * @param string   $ausloeser Auslöser (höchstens 20 Zeichen), z. B. 'bericht'.
	 * @param callable $aufruf    Aufruf.
	 * @return mixed Rückgabe des Aufrufs.
	 */
	public function mit_ausloeser( string $ausloeser, callable $aufruf ): mixed {
		$vorher          = $this->ausloeser;
		$this->ausloeser = substr( $ausloeser, 0, 20 );
		try {
			return $aufruf();
		} finally {
			$this->ausloeser = $vorher;
		}
	}

	/**
	 * Sendet eine Testmail über wp_mail().
	 *
	 * @param string $an Empfänger.
	 * @return true|string true oder Fehlermeldung.
	 */
	public function testmail( string $an ): true|string {
		if ( ! $this->aktiv() ) {
			return __( 'Der Versand über Microsoft Graph ist nicht eingeschaltet oder das Absenderpostfach fehlt.', 'hbaes-azuresync' );
		}
		if ( ! is_email( $an ) ) {
			return __( 'Ungültige Empfängeradresse.', 'hbaes-azuresync' );
		}
		$fehler = '';
		$merken = static function ( \WP_Error $e ) use ( &$fehler ): void {
			$fehler = $e->get_error_message();
		};
		add_action( 'wp_mail_failed', $merken );
		$this->ausloeser = 'test';
		$ok              = wp_mail(
			$an,
			__( 'Azure-Sync: Testmail', 'hbaes-azuresync' ),
			sprintf(
				/* translators: 1: Website-Name, 2: Absenderpostfach */
				__( 'Diese Testmail von %1$s wurde über Microsoft Graph als %2$s gesendet.', 'hbaes-azuresync' ),
				wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
				(string) $this->einstellungen->wert( 'mail_absender' )
			)
		);
		$this->ausloeser = 'wp_mail';
		remove_action( 'wp_mail_failed', $merken );
		if ( $ok ) {
			return true;
		}
		return '' !== $fehler ? $fehler : __( 'Unbekannter Fehler.', 'hbaes-azuresync' );
	}

	/**
	 * Eine Adresse im Format von Graph.
	 *
	 * @param string $adresse E-Mail.
	 * @param string $name    Anzeigename.
	 * @return array{emailAddress: array<string, string>}
	 */
	private static function adresse( string $adresse, string $name ): array {
		$email = array( 'address' => $adresse );
		if ( '' !== $name ) {
			$email['name'] = $name;
		}
		return array( 'emailAddress' => $email );
	}

	/**
	 * Adressliste von PHPMailer (array( array( Adresse, Name ) )) im Format von Graph.
	 *
	 * @param array<int, array{0: string, 1?: string}> $liste Adressen.
	 * @return array<int, array{emailAddress: array<string, string>}>
	 */
	private static function adressen( array $liste ): array {
		return array_values( array_map( static fn( $a ) => self::adresse( (string) $a[0], (string) ( $a[1] ?? '' ) ), $liste ) );
	}
}
