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
 * Leitet wp_mail() über POST /users/{postfach}/sendMail (Anwendungsberechtigung Mail.Send).
 *
 * Absender ist immer das eingestellte Postfach. Eine abweichende From-Adresse (z. B. Besucher eines Kontaktformulars)
 * wird zum Reply-To, sofern keins gesetzt ist. Scheitert Graph, liefert wp_mail() false (wp_mail_failed), der Fehler
 * steht im Protokoll (Auslöser 'mail', Empfänger und Betreff, kein Inhalt). Es gibt keinen Rückfall auf mail().
 */
final class Mailversand {
	// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Eigenschaften von PHPMailer.

	/** Graph lehnt sendMail-Anfragen über 4 MB ab, Base64 vergrößert die Anhänge um ein Drittel. */
	public const MAX_ANHAENGE_BYTES = 3 * MB_IN_BYTES;

	/**
	 * Konstruktor.
	 *
	 * @param Einstellungen $einstellungen Einstellungen.
	 * @param GraphClient   $graph         Graph-Client.
	 * @param Protokoll     $protokoll     Protokoll.
	 */
	public function __construct(
		private readonly Einstellungen $einstellungen,
		private readonly GraphClient $graph,
		private readonly Protokoll $protokoll
	) {
	}

	/**
	 * Registriert den Hook. Ob Graph verwendet wird, entscheidet installieren() bei jedem Aufruf von wp_mail().
	 *
	 * @return void
	 */
	public function registrieren(): void {
		add_filter( 'pre_wp_mail', array( $this, 'installieren' ), 10, 1 );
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
	 */
	public function senden( \PHPMailer\PHPMailer\PHPMailer $mailer ): void {
		$postfach = strtolower( (string) $this->einstellungen->wert( 'mail_absender' ) );
		try {
			$this->graph->mail_senden( $postfach, $this->nachricht( $mailer, $postfach ), (bool) $this->einstellungen->wert( 'mail_gesendete_speichern' ) );
		} catch ( GraphFehler | \RuntimeException $fehler ) {
			$empfaenger = implode( ', ', array_map( static fn( $a ) => $a[0], array_merge( $mailer->getToAddresses(), $mailer->getCcAddresses(), $mailer->getBccAddresses() ) ) );
			$this->protokoll->schreiben(
				'mail',
				array(
					'status' => 'fehler',
					'fehler' => array( sprintf( 'E-Mail an %s („%s“): %s', $empfaenger, $mailer->Subject, $fehler->getMessage() ) ),
				)
			);
			throw new PhpMailerFehler( esc_html( $fehler->getMessage() ), (int) $fehler->getCode(), $fehler ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- $fehler ist nur die Ursache.
		}
	}

	/**
	 * Baut die Graph-Ressource message aus der PHPMailer-Instanz.
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $mailer   Befüllte Instanz.
	 * @param string                         $postfach Absenderpostfach.
	 * @return array<string, mixed>
	 * @throws \RuntimeException Bei zu großen oder unlesbaren Anhängen.
	 */
	public function nachricht( \PHPMailer\PHPMailer\PHPMailer $mailer, string $postfach ): array {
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

		$anhaenge = $this->anhaenge( $mailer );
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
		// Aufbau je Eintrag (PHPMailer): 0 Pfad bzw. Daten, 1 Dateiname, 2 Name, 3 Kodierung, 4 MIME-Typ,
		// 5 Daten statt Pfad, 6 Disposition, 7 Content-ID.
		foreach ( $mailer->getAttachments() as $anhang ) {
			$daten = $anhang[5] ? (string) $anhang[0] : ( is_readable( (string) $anhang[0] ) ? (string) file_get_contents( (string) $anhang[0] ) : false ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Lokale Datei.
			if ( false === $daten ) {
				throw new \RuntimeException( esc_html( 'Anhang nicht lesbar: ' . $anhang[2] ) );
			}
			$summe += strlen( $daten );
			if ( $summe > self::MAX_ANHAENGE_BYTES ) {
				throw new \RuntimeException( 'Anhänge sind größer als 3 MB (Grenze von Graph).' );
			}
			$eintrag = array(
				'@odata.type'  => '#microsoft.graph.fileAttachment',
				'name'         => (string) $anhang[2],
				'contentType'  => '' !== (string) $anhang[4] ? (string) $anhang[4] : 'application/octet-stream',
				'contentBytes' => base64_encode( $daten ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Format von Graph.
			);
			if ( 'inline' === $anhang[6] && '' !== (string) $anhang[7] ) {
				$eintrag['isInline']  = true;
				$eintrag['contentId'] = (string) $anhang[7];
			}
			$anhaenge[] = $eintrag;
		}
		return $anhaenge;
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
		$ok = wp_mail(
			$an,
			__( 'Azure-Sync: Testmail', 'hbaes-azuresync' ),
			sprintf(
				/* translators: 1: Website-Name, 2: Absenderpostfach */
				__( 'Diese Testmail von %1$s wurde über Microsoft Graph als %2$s gesendet.', 'hbaes-azuresync' ),
				wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
				(string) $this->einstellungen->wert( 'mail_absender' )
			)
		);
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
