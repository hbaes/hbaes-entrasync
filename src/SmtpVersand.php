<?php
/**
 * SMTP als Ausweichweg, wenn Microsoft Graph eine Mail nicht zustellen kann.
 *
 * @package HbaesAzureSync
 */

namespace Hbaes\AzureSync;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Verschickt eine gespeicherte Mail (Format von Mailversand::ablage()) über einen frei einstellbaren SMTP-Server. Das
 * Passwort kommt aus der Konstante HBAES_AZURESYNC_SMTP_PASSWORT oder verschlüsselt (Tresor) aus der Option. Die
 * Instanz ist ein eigener PHPMailer, unabhängig von der globalen Instanz von wp_mail() und ohne phpmailer_init.
 */
final class SmtpVersand {

	/** Konstante für das SMTP-Passwort (Vorrang vor der Option). */
	public const KONSTANTE = 'HBAES_AZURESYNC_SMTP_PASSWORT';

	/** Gültige Werte für smtp_verschluesselung. */
	public const VERSCHLUESSELUNGEN = array( 'tls', 'ssl', 'keine' );

	/**
	 * Konstruktor.
	 *
	 * @param Einstellungen $einstellungen Einstellungen.
	 */
	public function __construct( private readonly Einstellungen $einstellungen ) {}

	/**
	 * Ob der Ausweichweg eingeschaltet und vollständig eingerichtet ist (Server und Absender).
	 *
	 * @return bool
	 */
	public function aktiv(): bool {
		return (bool) $this->einstellungen->wert( 'smtp_aktiv' )
			&& '' !== (string) $this->einstellungen->wert( 'smtp_host' )
			&& is_email( $this->absender() );
	}

	/**
	 * Absenderadresse: eigene SMTP-Absenderadresse, sonst das Graph-Postfach.
	 *
	 * @return string
	 */
	public function absender(): string {
		$absender = (string) $this->einstellungen->wert( 'smtp_absender' );
		return '' !== $absender ? $absender : strtolower( (string) $this->einstellungen->wert( 'mail_absender' ) );
	}

	/**
	 * Ob das Passwort aus wp-config.php kommt.
	 *
	 * @return bool
	 */
	public static function passwort_aus_konstante(): bool {
		return defined( self::KONSTANTE ) && '' !== (string) constant( self::KONSTANTE );
	}

	/**
	 * Passwort im Klartext (Konstante, sonst entschlüsselt aus der Option).
	 *
	 * @return string Leer, wenn keins gesetzt oder nicht lesbar ist.
	 */
	public function passwort(): string {
		if ( self::passwort_aus_konstante() ) {
			return (string) constant( self::KONSTANTE );
		}
		$gespeichert = (string) $this->einstellungen->wert( 'smtp_passwort' );
		return '' === $gespeichert ? '' : (string) Tresor::entschluesseln( $gespeichert );
	}

	/**
	 * Zusatz zu einem Verbindungsfehler: Bei TLS scheitert die Verbindung meist am Zertifikat (Servername passt nicht,
	 * selbstsigniert), PHPMailer meldet dann nur „keine Verbindung“.
	 *
	 * @param string $meldung Fehlermeldung von PHPMailer.
	 * @return string Leer oder Hinweis mit führendem Leerzeichen.
	 */
	private function hinweis( string $meldung ): string {
		if ( 'keine' === $this->einstellungen->wert( 'smtp_verschluesselung' ) || $this->einstellungen->wert( 'smtp_alle_zertifikate' )
			|| ( ! str_contains( $meldung, 'connect' ) && ! str_contains( $meldung, 'Verbindung' ) ) ) {
			return '';
		}
		return ' – ' . __( 'Prüfe Server und Port. Passt das Zertifikat des Servers nicht zum eingetragenen Namen, den Namen aus dem Zertifikat eintragen oder „Alle Zertifikate akzeptieren“ einschalten.', 'hbaes-azuresync' );
	}

	/**
	 * Sendet eine gespeicherte Mail per SMTP.
	 *
	 * @param array<string, mixed> $daten Inhalt (Mailversand::ablage()).
	 * @return true|string true oder Fehlermeldung.
	 */
	public function senden( array $daten ): true|string {
		if ( ! $this->aktiv() ) {
			return 'SMTP ist nicht eingerichtet.';
		}
		if ( ! empty( $daten['anhaenge_fehlen'] ) ) {
			return 'Die Anhänge wurden nicht gespeichert, per SMTP nicht sendbar.';
		}
		require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
		require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
		require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';

		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Eigenschaften von PHPMailer.
		$mailer = new \PHPMailer\PHPMailer\PHPMailer( true );
		try {
			$n               = (array) $daten['nachricht'];
			$mailer->CharSet = 'UTF-8';
			$mailer->XMailer = ' ';
			$mailer->Timeout = 20;
			$mailer->isSMTP();
			$mailer->Host     = (string) $this->einstellungen->wert( 'smtp_host' );
			$mailer->Port     = (int) $this->einstellungen->wert( 'smtp_port' );
			$verschluesselung = (string) $this->einstellungen->wert( 'smtp_verschluesselung' );
			if ( 'keine' === $verschluesselung ) {
				$mailer->SMTPSecure  = '';
				$mailer->SMTPAutoTLS = false;
			} else {
				$mailer->SMTPSecure = 'ssl' === $verschluesselung ? \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS : \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
			}
			if ( $this->einstellungen->wert( 'smtp_alle_zertifikate' ) ) {
				// Ausdrücklich eingestellt: selbstsignierte und nicht zum Servernamen passende Zertifikate annehmen.
				$mailer->SMTPOptions = array(
					'ssl' => array(
						'verify_peer'       => false,
						'verify_peer_name'  => false,
						'allow_self_signed' => true,
					),
				);
			}
			$benutzer = (string) $this->einstellungen->wert( 'smtp_benutzer' );
			if ( '' !== $benutzer ) {
				$mailer->SMTPAuth = true;
				$mailer->Username = $benutzer;
				$mailer->Password = $this->passwort();
			}

			$mailer->setFrom( $this->absender(), (string) ( $n['from']['emailAddress']['name'] ?? '' ), false );
			foreach ( array(
				'toRecipients'  => 'addAddress',
				'ccRecipients'  => 'addCC',
				'bccRecipients' => 'addBCC',
				'replyTo'       => 'addReplyTo',
			) as $feld => $methode ) {
				foreach ( (array) ( $n[ $feld ] ?? array() ) as $empfaenger ) {
					$mailer->$methode( (string) ( $empfaenger['emailAddress']['address'] ?? '' ), (string) ( $empfaenger['emailAddress']['name'] ?? '' ) );
				}
			}
			$mailer->Subject = (string) ( $n['subject'] ?? '' );
			$mailer->isHTML( 'HTML' === ( $n['body']['contentType'] ?? '' ) );
			$mailer->Body = (string) ( $n['body']['content'] ?? '' );
			foreach ( (array) ( $n['internetMessageHeaders'] ?? array() ) as $kopf ) {
				$mailer->addCustomHeader( (string) $kopf['name'], (string) $kopf['value'] );
			}
			foreach ( (array) ( $daten['anhaenge'] ?? array() ) as $anhang ) {
				$roh = (string) base64_decode( (string) $anhang['daten'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Gespeicherte Anhänge.
				if ( ! empty( $anhang['inline'] ) ) {
					$mailer->addStringEmbeddedImage( $roh, (string) $anhang['cid'], (string) $anhang['name'], 'base64', (string) $anhang['typ'] );
				} else {
					$mailer->addStringAttachment( $roh, (string) $anhang['name'], 'base64', (string) $anhang['typ'] );
				}
			}

			/**
			 * Filtert den SMTP-Versand, bevor die Verbindung aufgebaut wird (für Tests und eigene Transporte).
			 *
			 * @param true|string|null              $ergebnis null = normal senden, true = erledigt, string = Fehler.
			 * @param \PHPMailer\PHPMailer\PHPMailer $mailer   Befüllte Instanz.
			 */
			$vorher = apply_filters( 'hbaes_azuresync_smtp_versand', null, $mailer );
			if ( null !== $vorher ) {
				return true === $vorher ? true : (string) $vorher;
			}
			$mailer->send();
		} catch ( \PHPMailer\PHPMailer\Exception $fehler ) {
			return 'SMTP: ' . $fehler->getMessage() . $this->hinweis( $fehler->getMessage() );
		} finally {
			$mailer->smtpClose();
		}
		// phpcs:enable
		return true;
	}
}
