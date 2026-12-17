<?php
/**
 * PHPMailer, der über Microsoft Graph statt über mail()/SMTP versendet.
 *
 * @package HbaesEntraSync
 */

namespace Hbaes\EntraSync;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ersetzt die globale PHPMailer-Instanz von wp_mail(). WordPress baut die Nachricht wie gewohnt (Empfänger, Header,
 * Anhänge), nur der eigentliche Versand (postSend) geht an Mailversand::senden(). Wird erst geladen, nachdem
 * Mailversand die Klassen von WordPress (WP_PHPMailer, ab 6.8) eingebunden hat.
 */
final class GraphMailer extends \WP_PHPMailer {

	/**
	 * Konstruktor: Ausnahmen an (wie in wp_mail()), Adressprüfung über is_email().
	 *
	 * @param Mailversand $versand Versand über Graph.
	 */
	public function __construct( private readonly Mailversand $versand ) {
		parent::__construct( true );
		self::$validator = static fn( $email ) => (bool) is_email( $email );
	}

	/**
	 * Versendet über Graph statt über mail()/SMTP.
	 *
	 * @return bool
	 * @throws \PHPMailer\PHPMailer\Exception Wenn Graph den Versand ablehnt (wp_mail() löst dann wp_mail_failed aus).
	 */
	public function postSend() {
		$this->versand->senden( $this );
		return true;
	}
}
