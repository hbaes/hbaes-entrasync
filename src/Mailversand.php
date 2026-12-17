<?php
/**
 * E-Mail-Versand von WordPress über Microsoft Graph.
 *
 * @package HbaesEntraSync
 */

namespace Hbaes\EntraSync;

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

	/** Cron für die automatische Wiederholung nicht zugestellter Mails (einmalig, zum nächsten fälligen Versuch). */
	public const WIEDERHOLEN_HOOK = 'hbaes_entrasync_mail_wiederholen';

	/** HTTP-Codes, bei denen Graph nur vorübergehend nicht zustellt (dazu 0 = Verbindungsfehler). */
	public const VORUEBERGEHEND = array( 0, 429, 500, 502, 503, 504 );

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
	 * @param SmtpVersand   $smtp          SMTP als Ausweichweg.
	 */
	public function __construct(
		private readonly Einstellungen $einstellungen,
		private readonly GraphClient $graph,
		private readonly MailProtokoll $protokoll,
		private readonly SmtpVersand $smtp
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
		add_action( self::WIEDERHOLEN_HOOK, array( $this, 'wiederholen' ) );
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
			$daten   = $this->ablage_daten( $mailer, $postfach, $anhaenge );
			$planen  = null !== $daten && empty( $daten['anhaenge_fehlen'] ) && self::voruebergehend( $fehler ) && $this->wiederholen_aktiv();
			$meldung = $fehler->getMessage();
			// Ohne geplante Wiederholung (dauerhafter Fehler, z. B. abgelaufenes Secret) gleich der Ausweichweg, mit
			// „SMTP sofort“ auch bei vorübergehenden Fehlern. Scheitert SMTP, bleibt es bei der geplanten Wiederholung.
			if ( ( ! $planen || $this->einstellungen->wert( 'smtp_sofort' ) ) && null !== $daten && $this->smtp->aktiv() ) {
				$smtp = $this->smtp->senden( $daten );
				if ( true === $smtp ) {
					$this->protokoll->schreiben(
						array(
							'status'    => MailProtokoll::GESENDET,
							'verfahren' => 'smtp',
							'absender'  => $this->smtp->absender(),
							'dauer_ms'  => (int) round( ( microtime( true ) - $start ) * 1000 ),
							'meldung'   => 'Graph: ' . $meldung . "\nPer SMTP zugestellt.",
						) + $eintrag
					);
					return;
				}
				$meldung .= "\n" . $smtp;
			}
			$this->protokoll->schreiben(
				array(
					'status'            => MailProtokoll::FEHLER,
					'dauer_ms'          => (int) round( ( microtime( true ) - $start ) * 1000 ),
					'meldung'           => $meldung . ( $planen ? "\n" . sprintf( 'Automatische Wiederholung geplant (bis zu %d Versuche).', $this->wiederholungen() ) : '' ),
					'inhalt'            => null === $daten ? '' : self::verschluesseln( $daten ),
					'naechster_versuch' => $planen ? time() + $this->abstand() : 0,
				) + $eintrag
			);
			if ( $planen ) {
				$this->wiederholung_planen();
			}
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
	 * Inhalt einer nicht zugestellten Mail für Ablage und SMTP: Graph-Nachricht ohne Anhänge, Anhänge (bis
	 * MAX_ABLAGE_BYTES) und deren Namen.
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer        $mailer   Befüllte Instanz.
	 * @param string                                $postfach Absenderpostfach.
	 * @param array<int, array<string, mixed>>|null $anhaenge Gelesene Anhänge (null = nicht lesbar).
	 * @return array<string, mixed>|null null, wenn die Nachricht nicht gebaut werden kann.
	 */
	private function ablage_daten( \PHPMailer\PHPMailer\PHPMailer $mailer, string $postfach, ?array $anhaenge ): ?array {
		try {
			$nachricht = $this->nachricht( $mailer, $postfach, false );
		} catch ( \RuntimeException $e ) {
			return null;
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
		return $daten;
	}

	/**
	 * Verschlüsselt den Inhalt für die Ablage.
	 *
	 * @param array<string, mixed> $daten Inhalt aus ablage_daten().
	 * @return string Leer, wenn nicht verschlüsselt werden kann.
	 */
	private static function verschluesseln( array $daten ): string {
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
	 * Sendet eine nicht zugestellte Mail erneut über Graph (vom aktuellen Absenderpostfach). Scheitert Graph oder ist
	 * der Versand über Graph aus, folgt SMTP, wenn eingerichtet. Bei Erfolg wird der gespeicherte Inhalt gelöscht und
	 * der ursprüngliche Eintrag ergänzt. Neuer Protokolleintrag mit Auslöser „erneut“.
	 *
	 * @param int $id ID im Mail-Protokoll.
	 * @return true|string true oder Fehlermeldung.
	 * @throws \RuntimeException Nur intern (Graph aus), wird abgefangen.
	 */
	public function erneut_senden( int $id ): true|string {
		$graph = $this->aktiv();
		if ( ! $graph && ! $this->smtp->aktiv() ) {
			return __( 'Weder der Versand über Microsoft Graph noch SMTP als Ausweichweg ist eingerichtet.', 'hbaes-entrasync' );
		}
		$zeile = $this->protokoll->ablage( $id );
		if ( null === $zeile ) {
			return __( 'Zu dieser Mail ist kein Inhalt mehr gespeichert.', 'hbaes-entrasync' );
		}
		$daten = $this->ablage( $id );
		if ( null === $daten ) {
			return __( 'Der gespeicherte Inhalt ist nicht lesbar (Schlüssel geändert?).', 'hbaes-entrasync' );
		}
		if ( ! empty( $daten['anhaenge_fehlen'] ) ) {
			return __( 'Die Anhänge dieser Mail wurden nicht gespeichert (zu groß oder nicht lesbar). Sie kann nicht erneut gesendet werden.', 'hbaes-entrasync' );
		}

		$postfach     = strtolower( (string) $this->einstellungen->wert( 'mail_absender' ) );
		$eintrag      = array(
			'ausloeser'  => self::AUSLOESER_ERNEUT,
			'absender'   => $postfach,
			'empfaenger' => array( (string) $zeile->empfaenger ),
			'betreff'    => (string) $zeile->betreff,
			'anhaenge'   => count( (array) $daten['anhaenge'] ),
			'groesse'    => array_sum( array_map( static fn( $a ): int => (int) ( $a['groesse'] ?? 0 ), (array) $daten['anhaenge'] ) ),
		);
		$start        = microtime( true );
		$graph_fehler = '';
		$meldung      = sprintf( 'Erneut gesendet (Eintrag %d).', $id );
		try {
			if ( ! $graph ) {
				throw new \RuntimeException( 'Versand über Graph ist aus.' );
			}
			$eintrag['verfahren'] = $this->gespeichert_senden( $daten, $postfach );
		} catch ( GraphFehler | \RuntimeException $fehler ) {
			$graph_fehler = wp_specialchars_decode( $fehler->getMessage(), ENT_QUOTES );
		}
		if ( '' !== $graph_fehler ) {
			// Ausweichweg: auch beim Senden von Hand SMTP versuchen, wenn Graph scheitert oder aus ist.
			$smtp = $this->smtp->aktiv() ? $this->smtp->senden( $daten ) : '';
			if ( true !== $smtp ) {
				$text = $graph_fehler . ( '' !== $smtp ? "\n" . $smtp : '' );
				$this->protokoll->schreiben(
					array(
						'status'    => MailProtokoll::FEHLER,
						'verfahren' => $graph ? 'sendMail' : 'smtp',
						'dauer_ms'  => (int) round( ( microtime( true ) - $start ) * 1000 ),
						'meldung'   => sprintf( 'Erneuter Versand von Eintrag %d: ', $id ) . $text,
					) + $eintrag
				);
				return $text;
			}
			$eintrag['verfahren'] = 'smtp';
			$eintrag['absender']  = $this->smtp->absender();
			$meldung              = sprintf( 'Erneut gesendet per SMTP (Eintrag %d). Graph: %s', $id, $graph_fehler );
		}
		$neu = $this->protokoll->schreiben(
			array(
				'status'   => MailProtokoll::GESENDET,
				'dauer_ms' => (int) round( ( microtime( true ) - $start ) * 1000 ),
				'meldung'  => $meldung,
			) + $eintrag
		);
		$this->protokoll->ablage_loeschen( $id, sprintf( 'Erneut gesendet am %s UTC (Eintrag %d).', gmdate( 'Y-m-d H:i:s' ), $neu ) );
		return true;
	}

	/**
	 * Sendet eine gespeicherte Mail über Graph vom angegebenen Postfach.
	 *
	 * @param array<string, mixed> $daten    Inhalt (ablage()).
	 * @param string               $postfach Absenderpostfach.
	 * @return string Verfahren (sendMail oder upload).
	 * @throws GraphFehler Wenn Graph ablehnt.
	 */
	private function gespeichert_senden( array $daten, string $postfach ): string {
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
		$summe = array_sum( array_map( static fn( array $a ): int => strlen( $a['daten'] ), $anhaenge ) );
		$this->graph->wartezeit_zuruecksetzen();
		if ( $summe > self::MAX_ANHAENGE_BYTES ) {
			$this->graph->mail_mit_upload_senden( $postfach, $nachricht, $anhaenge );
			return 'upload';
		}
		if ( $anhaenge ) {
			$nachricht['attachments'] = array_map( array( self::class, 'anhang_graph' ), $anhaenge );
		}
		$this->graph->mail_senden( $postfach, $nachricht, (bool) ( $daten['speichern'] ?? true ) );
		return 'sendMail';
	}

	/**
	 * Ob ein Fehler vorübergehend ist (Drosselung, Serverfehler, Verbindung), also eine Wiederholung lohnt.
	 *
	 * @param \Throwable $fehler Fehler.
	 * @return bool
	 */
	public static function voruebergehend( \Throwable $fehler ): bool {
		if ( ! $fehler instanceof GraphFehler ) {
			return false;
		}
		return $fehler->wiederholen_nach() > 0 || in_array( (int) $fehler->getCode(), self::VORUEBERGEHEND, true );
	}

	/**
	 * Ob die automatische Wiederholung eingeschaltet ist.
	 *
	 * @return bool
	 */
	public function wiederholen_aktiv(): bool {
		return (bool) $this->einstellungen->wert( 'mail_wiederholen' );
	}

	/**
	 * Höchstzahl der automatischen Wiederholungen (1–5).
	 *
	 * @return int
	 */
	public function wiederholungen(): int {
		return max( 1, min( Einstellungen::MAX_WIEDERHOLUNGEN, (int) $this->einstellungen->wert( 'mail_wiederholungen' ) ) );
	}

	/**
	 * Abstand zwischen zwei Versuchen in Sekunden (1–60 Minuten).
	 *
	 * @return int
	 */
	public function abstand(): int {
		return max( 1, min( 60, (int) $this->einstellungen->wert( 'mail_wiederholen_minuten' ) ) ) * MINUTE_IN_SECONDS;
	}

	/**
	 * Plant den Cron zum nächsten fälligen Versuch bzw. entfernt ihn, wenn nichts mehr ansteht.
	 *
	 * @return int Geplanter Zeitpunkt, 0 = keiner.
	 */
	public function wiederholung_planen(): int {
		$zeit    = $this->protokoll->naechste_wiederholung();
		$geplant = (int) wp_next_scheduled( self::WIEDERHOLEN_HOOK );
		if ( 0 === $zeit ) {
			if ( $geplant ) {
				wp_clear_scheduled_hook( self::WIEDERHOLEN_HOOK );
			}
			return 0;
		}
		$zeit = max( $zeit, time() + 5 );
		if ( $geplant && $geplant <= $zeit ) {
			return $geplant;
		}
		wp_clear_scheduled_hook( self::WIEDERHOLEN_HOOK );
		wp_schedule_single_event( $zeit, self::WIEDERHOLEN_HOOK );
		return $zeit;
	}

	/**
	 * Cron: fällige nicht zugestellte Mails erneut über Graph senden. Scheitert ein Versuch vorübergehend und sind noch
	 * Versuche übrig, wird der nächste geplant. Sonst (letzter Versuch oder dauerhafter Fehler) folgt einmal SMTP, wenn
	 * eingerichtet. Danach bleibt die Mail im Tab „Nicht zugestellt“. Der Eintrag im Mail-Protokoll wird fortgeschrieben.
	 *
	 * @return int Anzahl zugestellter Mails.
	 * @throws \RuntimeException Nur intern (Graph-Versand ausgeschaltet), wird abgefangen.
	 */
	public function wiederholen(): int {
		$zugestellt = 0;
		$postfach   = strtolower( (string) $this->einstellungen->wert( 'mail_absender' ) );
		foreach ( $this->protokoll->faellige() as $id ) {
			$zeile = $this->protokoll->ablage( $id );
			$daten = $this->ablage( $id );
			if ( null === $zeile || null === $daten ) {
				$this->protokoll->ablage_aendern( $id, array( 'naechster_versuch' => 0 ), 'Automatische Wiederholung abgebrochen: Inhalt nicht lesbar.' );
				continue;
			}
			$versuch = (int) $zeile->versuche + 1;
			$zeit    = gmdate( 'Y-m-d H:i:s' );
			$start   = microtime( true );
			try {
				if ( ! $this->aktiv() ) {
					throw new \RuntimeException( 'Der Versand über Graph ist ausgeschaltet.' );
				}
				$verfahren = $this->gespeichert_senden( $daten, $postfach );
				$this->protokoll->ablage_aendern(
					$id,
					array(
						'status'    => MailProtokoll::GESENDET,
						'verfahren' => $verfahren,
						'dauer_ms'  => (int) round( ( microtime( true ) - $start ) * 1000 ),
						'versuche'  => $versuch,
						'inhalt'    => null,
					),
					sprintf( 'Zugestellt bei Wiederholung %d am %s UTC.', $versuch, $zeit )
				);
				++$zugestellt;
				continue;
			} catch ( GraphFehler | \RuntimeException $fehler ) {
				$zeile_text = sprintf( 'Wiederholung %d am %s UTC: %s', $versuch, $zeit, $fehler->getMessage() );
				if ( self::voruebergehend( $fehler ) && $versuch < $this->wiederholungen() && $this->wiederholen_aktiv() ) {
					$this->protokoll->ablage_aendern(
						$id,
						array(
							'versuche'          => $versuch,
							'naechster_versuch' => time() + $this->abstand(),
						),
						$zeile_text
					);
					continue;
				}
			}
			// Keine weiteren Versuche über Graph: einmal SMTP.
			if ( $this->smtp->aktiv() ) {
				$smtp = $this->smtp->senden( $daten );
				if ( true === $smtp ) {
					$this->protokoll->ablage_aendern(
						$id,
						array(
							'status'    => MailProtokoll::GESENDET,
							'verfahren' => 'smtp',
							'versuche'  => $versuch,
							'inhalt'    => null,
						),
						$zeile_text . "\n" . sprintf( 'Per SMTP zugestellt am %s UTC.', gmdate( 'Y-m-d H:i:s' ) )
					);
					++$zugestellt;
					continue;
				}
				$zeile_text .= "\n" . $smtp;
			}
			$this->protokoll->ablage_aendern(
				$id,
				array(
					'versuche'          => $versuch,
					'naechster_versuch' => 0,
				),
				$zeile_text . "\nKeine weiteren automatischen Versuche."
			);
		}
		$this->wiederholung_planen();
		return $zugestellt;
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
			return __( 'Der Versand über Microsoft Graph ist nicht eingeschaltet oder das Absenderpostfach fehlt.', 'hbaes-entrasync' );
		}
		if ( ! is_email( $an ) ) {
			return __( 'Ungültige Empfängeradresse.', 'hbaes-entrasync' );
		}
		$fehler = '';
		$merken = static function ( \WP_Error $e ) use ( &$fehler ): void {
			$fehler = $e->get_error_message();
		};
		add_action( 'wp_mail_failed', $merken );
		$this->ausloeser = 'test';
		$ok              = wp_mail(
			$an,
			__( 'Sync for Microsoft Entra ID: Testmail', 'hbaes-entrasync' ),
			sprintf(
				/* translators: 1: Website-Name, 2: Absenderpostfach */
				__( 'Diese Testmail von %1$s wurde über Microsoft Graph als %2$s gesendet.', 'hbaes-entrasync' ),
				wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
				(string) $this->einstellungen->wert( 'mail_absender' )
			)
		);
		$this->ausloeser = 'wp_mail';
		remove_action( 'wp_mail_failed', $merken );
		if ( $ok ) {
			return true;
		}
		return '' !== $fehler ? $fehler : __( 'Unbekannter Fehler.', 'hbaes-entrasync' );
	}

	/**
	 * Testmail direkt per SMTP (ohne Graph), mit Eintrag im Mail-Protokoll (Auslöser test, Verfahren smtp).
	 *
	 * @param string $an Empfänger.
	 * @return true|string true oder Fehlermeldung.
	 */
	public function smtp_testmail( string $an ): true|string {
		if ( ! $this->smtp->aktiv() ) {
			return __( 'SMTP ist nicht eingeschaltet oder Server bzw. Absender fehlen.', 'hbaes-entrasync' );
		}
		if ( ! is_email( $an ) ) {
			return __( 'Ungültige Empfängeradresse.', 'hbaes-entrasync' );
		}
		$name     = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$betreff  = __( 'Sync for Microsoft Entra ID: SMTP-Testmail', 'hbaes-entrasync' );
		$daten    = array(
			'nachricht' => array(
				'subject'      => $betreff,
				'body'         => array(
					'contentType' => 'Text',
					'content'     => sprintf(
						/* translators: 1: Website-Name, 2: SMTP-Server, 3: Absender */
						__( 'Diese Testmail von %1$s wurde über den SMTP-Ausweichweg (%2$s) als %3$s gesendet.', 'hbaes-entrasync' ),
						$name,
						(string) $this->einstellungen->wert( 'smtp_host' ),
						$this->smtp->absender()
					),
				),
				'from'         => self::adresse( $this->smtp->absender(), $name ),
				'toRecipients' => array( self::adresse( $an, '' ) ),
			),
			'anhaenge'  => array(),
		);
		$start    = microtime( true );
		$ergebnis = $this->smtp->senden( $daten );
		$this->protokoll->schreiben(
			array(
				'ausloeser'  => 'test',
				'status'     => true === $ergebnis ? MailProtokoll::GESENDET : MailProtokoll::FEHLER,
				'verfahren'  => 'smtp',
				'absender'   => $this->smtp->absender(),
				'empfaenger' => $an,
				'betreff'    => $betreff,
				'dauer_ms'   => (int) round( ( microtime( true ) - $start ) * 1000 ),
				'meldung'    => true === $ergebnis ? __( 'SMTP-Testmail (ohne Graph).', 'hbaes-entrasync' ) : $ergebnis,
			)
		);
		return $ergebnis;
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
