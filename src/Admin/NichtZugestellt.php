<?php
/**
 * Tab „Nicht zugestellt“: gespeicherte, nicht zugestellte Mails ansehen (Popup), erneut senden oder verwerfen.
 *
 * @package HbaesEntraSync
 */

namespace Hbaes\EntraSync\Admin;

use Hbaes\EntraSync\MailProtokoll;
use Hbaes\EntraSync\Mailversand;
use Hbaes\EntraSync\Plugin;
use Hbaes\EntraSync\Tresor;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Liste, Ansicht und Aktionen für nicht zugestellte Mails. Die Ansicht ist eine eigene Seite (admin-post.php) im
 * Popup, der Mailinhalt steht dort in einem abgeschotteten iframe (sandbox ohne Skripte, keine externen Bilder).
 */
final class NichtZugestellt {

	/** Aktion: Ansicht einer Mail (GET, im iframe des Popups). */
	public const AKTION_ANSEHEN = 'hbaes_entrasync_mail_ansehen';

	/** Aktion: erneut senden (POST). */
	public const AKTION_ERNEUT = 'hbaes_entrasync_mail_erneut';

	/** Aktion: Inhalt verwerfen (POST). */
	public const AKTION_VERWERFEN = 'hbaes_entrasync_mail_verwerfen';

	/** Präfix des Transients mit dem Ergebnis der letzten Aktion (dazu die Benutzer-ID). */
	private const TRANSIENT = 'hbaes_entrasync_ablage_';

	/**
	 * Konstruktor.
	 *
	 * @param Mailversand   $mailversand   Mailversand.
	 * @param MailProtokoll $mailprotokoll Mail-Protokoll.
	 */
	public function __construct(
		private readonly Mailversand $mailversand,
		private readonly MailProtokoll $mailprotokoll
	) {}

	/**
	 * Hooks registrieren.
	 *
	 * @return void
	 */
	public function registrieren(): void {
		add_action( 'admin_post_' . self::AKTION_ANSEHEN, array( $this, 'ansehen' ) );
		add_action( 'admin_post_' . self::AKTION_ERNEUT, array( $this, 'erneut' ) );
		add_action( 'admin_post_' . self::AKTION_VERWERFEN, array( $this, 'verwerfen' ) );
	}

	/**
	 * Rechte prüfen, sonst abbrechen.
	 *
	 * @return void
	 */
	private static function rechte(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Keine Berechtigung.', 'hbaes-entrasync' ), 403 );
		}
	}

	/**
	 * ID aus der Anfrage.
	 *
	 * @return int
	 */
	private static function id(): int {
		// phpcs:ignore WordPress.Security.NonceVerification -- Nonce prüft der Aufrufer.
		return absint( wp_unslash( $_REQUEST['id'] ?? 0 ) );
	}

	/**
	 * Handler: Ansicht einer Mail als eigene Seite (für das iframe im Popup).
	 *
	 * @return void
	 */
	public function ansehen(): void {
		self::rechte();
		check_admin_referer( self::AKTION_ANSEHEN );
		$id    = self::id();
		$zeile = $this->mailprotokoll->ablage( $id );
		$daten = null === $zeile ? null : $this->mailversand->ablage( $id );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Frame-Options: SAMEORIGIN' );
		header( "Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src data:; font-src data:; frame-ancestors 'self'" );
		echo self::html( $daten, $zeile ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() escaped selbst.
		exit;
	}

	/**
	 * Handler: erneut senden.
	 *
	 * @return void
	 */
	public function erneut(): void {
		self::rechte();
		check_admin_referer( self::AKTION_ERNEUT );
		$ergebnis = $this->mailversand->erneut_senden( self::id() );
		if ( true === $ergebnis ) {
			self::merken( true, __( 'Die Mail wurde erneut gesendet.', 'hbaes-entrasync' ) );
		} else {
			/* translators: %s: Fehlermeldung */
			self::merken( false, sprintf( __( 'Erneutes Senden fehlgeschlagen: %s', 'hbaes-entrasync' ), $ergebnis ) );
		}
		wp_safe_redirect( Einstellungsseite::url( 'nichtzugestellt' ) );
		exit;
	}

	/**
	 * Handler: Inhalt verwerfen.
	 *
	 * @return void
	 */
	public function verwerfen(): void {
		self::rechte();
		check_admin_referer( self::AKTION_VERWERFEN );
		$ok = $this->mailversand->verwerfen( self::id() );
		self::merken( $ok, $ok ? __( 'Die Mail wurde verworfen.', 'hbaes-entrasync' ) : __( 'Zu dieser Mail ist kein Inhalt mehr gespeichert.', 'hbaes-entrasync' ) );
		wp_safe_redirect( Einstellungsseite::url( 'nichtzugestellt' ) );
		exit;
	}

	/**
	 * Ergebnis für den Hinweis nach der Weiterleitung merken.
	 *
	 * @param bool   $ok   Erfolg.
	 * @param string $text Text.
	 * @return void
	 */
	private static function merken( bool $ok, string $text ): void {
		set_transient(
			self::TRANSIENT . get_current_user_id(),
			array(
				'ok'   => $ok,
				'text' => $text,
			),
			MINUTE_IN_SECONDS
		);
	}

	/**
	 * Bezeichnung des Tabs mit Anzahl.
	 *
	 * @return string
	 */
	public function tab_titel(): string {
		$anzahl = $this->mailprotokoll->anzahl_nicht_zugestellt();
		return __( 'Nicht zugestellt', 'hbaes-entrasync' ) . ( $anzahl > 0 ? ' (' . number_format_i18n( $anzahl ) . ')' : '' );
	}

	/**
	 * Inhalt des Tabs: Liste, Popup und Formulare.
	 *
	 * @return void
	 */
	public function tab(): void {
		$ergebnis = get_transient( self::TRANSIENT . get_current_user_id() );
		if ( is_array( $ergebnis ) ) {
			delete_transient( self::TRANSIENT . get_current_user_id() );
			printf( '<div class="notice %1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $ergebnis['ok'] ? 'notice-success' : 'notice-error' ), esc_html( (string) $ergebnis['text'] ) );
		}

		echo '<p>' . esc_html(
			sprintf(
				/* translators: %d: Anzahl Tage */
				__( 'Mails, die Microsoft Graph nicht zustellen konnte. Ihr Inhalt (mit Anhängen bis 5 MB) bleibt %d Tage verschlüsselt gespeichert, danach steht nur noch der Eintrag im Mail-Protokoll. Erneut gesendet wird vom aktuellen Absenderpostfach.', 'hbaes-entrasync' ),
				MailProtokoll::ABLAGE_TAGE
			)
		) . '</p>';
		if ( ! Tresor::verfuegbar() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'OpenSSL (AES-256-GCM) oder zlib fehlt: Inhalte nicht zugestellter Mails können nicht gespeichert werden.', 'hbaes-entrasync' ) . '</p></div>';
		} elseif ( ! Tresor::eigener_schluessel() ) {
			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: %s: Name der Konstante */
					__( 'Der Schlüssel wird aus den Salts in wp-config.php abgeleitet. Werden sie geändert, sind gespeicherte Inhalte nicht mehr lesbar. Ein eigener Schlüssel geht über die Konstante %s.', 'hbaes-entrasync' ),
					Tresor::KONSTANTE
				)
			) . '</p>';
		}

		$zeilen = $this->mailprotokoll->nicht_zugestellt( 200 );
		if ( ! $zeilen ) {
			echo '<p>' . esc_html__( 'Keine nicht zugestellten Mails.', 'hbaes-entrasync' ) . '</p>';
			return;
		}
		$aktiv = $this->mailversand->aktiv() || Plugin::instanz()->smtp->aktiv();
		?>
		<table class="widefat striped hbaes-entrasync-nichtzugestellt">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Zeitpunkt', 'hbaes-entrasync' ); ?></th>
					<th><?php esc_html_e( 'Empfänger', 'hbaes-entrasync' ); ?></th>
					<th><?php esc_html_e( 'Betreff', 'hbaes-entrasync' ); ?></th>
					<th><?php esc_html_e( 'Anhänge', 'hbaes-entrasync' ); ?></th>
					<th><?php esc_html_e( 'Fehler', 'hbaes-entrasync' ); ?></th>
					<th><?php esc_html_e( 'Aktionen', 'hbaes-entrasync' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $zeilen as $zeile ) : ?>
					<?php $id = (int) $zeile->id; ?>
					<tr>
						<td class="hbaes-entrasync-zeit"><?php echo esc_html( Einstellungsseite::zeitpunkt_utc( (string) $zeile->zeitpunkt ) ); ?></td>
						<td><?php echo esc_html( (string) $zeile->empfaenger ); ?></td>
						<td><?php echo esc_html( (string) $zeile->betreff ); ?></td>
						<td><?php echo (int) $zeile->anhaenge ? esc_html( (int) $zeile->anhaenge . ' (' . size_format( (int) $zeile->groesse ) . ')' ) : '0'; ?></td>
						<td>
							<?php echo esc_html( mb_strimwidth( (string) strtok( (string) $zeile->meldung, "\n" ), 0, 200, '…' ) ); ?>
							<?php if ( ! empty( $zeile->naechster_versuch ) ) : ?>
								<br><span class="description">
								<?php
								echo esc_html(
									sprintf(
										/* translators: 1: Datum und Uhrzeit, 2: Nummer des Versuchs */
										__( 'Automatische Wiederholung %2$d am %1$s', 'hbaes-entrasync' ),
										Einstellungsseite::zeitpunkt_utc( (string) $zeile->naechster_versuch ),
										(int) $zeile->versuche + 1
									)
								);
								?>
								</span>
							<?php elseif ( (int) $zeile->versuche > 0 ) : ?>
								<br><span class="description">
								<?php
								/* translators: %d: Anzahl der Wiederholungen */
								echo esc_html( sprintf( _n( '%d automatische Wiederholung gescheitert', '%d automatische Wiederholungen gescheitert', (int) $zeile->versuche, 'hbaes-entrasync' ), (int) $zeile->versuche ) );
								?>
								</span>
							<?php endif; ?>
						</td>
						<td>
							<button type="button" class="button hbaes-entrasync-ansehen" data-id="<?php echo esc_attr( (string) $id ); ?>"
								data-url="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::AKTION_ANSEHEN . '&id=' . $id ), self::AKTION_ANSEHEN ) ); ?>"><?php esc_html_e( 'Ansehen', 'hbaes-entrasync' ); ?></button>
							<?php self::formular( self::AKTION_ERNEUT, $id, __( 'Erneut senden', 'hbaes-entrasync' ), 'button button-primary', ! $aktiv ); ?>
							<?php self::formular( self::AKTION_VERWERFEN, $id, __( 'Verwerfen', 'hbaes-entrasync' ), 'button button-link-delete' ); ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

		<dialog class="hbaes-entrasync-mailansicht" aria-labelledby="hbaes-entrasync-mailansicht-titel">
			<div class="hbaes-entrasync-mailansicht-kopf">
				<h2 id="hbaes-entrasync-mailansicht-titel"><?php esc_html_e( 'Nicht zugestellte Mail', 'hbaes-entrasync' ); ?></h2>
				<button type="button" class="button-link hbaes-entrasync-mailansicht-zu" aria-label="<?php esc_attr_e( 'Schließen', 'hbaes-entrasync' ); ?>"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button>
			</div>
			<iframe title="<?php esc_attr_e( 'Inhalt der Mail', 'hbaes-entrasync' ); ?>" src="about:blank"></iframe>
			<div class="hbaes-entrasync-mailansicht-fuss">
				<?php self::formular( self::AKTION_ERNEUT, 0, __( 'Erneut senden', 'hbaes-entrasync' ), 'button button-primary', ! $aktiv ); ?>
				<?php self::formular( self::AKTION_VERWERFEN, 0, __( 'Verwerfen', 'hbaes-entrasync' ), 'button button-link-delete' ); ?>
				<button type="button" class="button hbaes-entrasync-mailansicht-zu"><?php esc_html_e( 'Schließen', 'hbaes-entrasync' ); ?></button>
			</div>
		</dialog>
		<style>
			.hbaes-entrasync-nichtzugestellt form { display: inline; }
			.hbaes-entrasync-nichtzugestellt td:last-child { white-space: nowrap; }
			.hbaes-entrasync-mailansicht { width: min( 1000px, 95vw ); height: 88vh; padding: 0; border: 0; border-radius: 6px; box-shadow: 0 10px 40px rgba( 0, 0, 0, .35 ); }
			.hbaes-entrasync-mailansicht[open] { display: flex; flex-direction: column; }
			.hbaes-entrasync-mailansicht::backdrop { background: rgba( 0, 0, 0, .45 ); }
			.hbaes-entrasync-mailansicht-kopf, .hbaes-entrasync-mailansicht-fuss { display: flex; align-items: center; gap: 8px; padding: 10px 16px; background: #f6f7f7; }
			.hbaes-entrasync-mailansicht-kopf { justify-content: space-between; border-bottom: 1px solid #dcdcde; }
			.hbaes-entrasync-mailansicht-kopf h2 { margin: 0; font-size: 15px; }
			.hbaes-entrasync-mailansicht-fuss { border-top: 1px solid #dcdcde; }
			.hbaes-entrasync-mailansicht-fuss form { display: inline; }
			.hbaes-entrasync-mailansicht-fuss > .hbaes-entrasync-mailansicht-zu { margin-left: auto; }
			.hbaes-entrasync-mailansicht iframe { flex: 1; width: 100%; border: 0; background: #fff; }
		</style>
		<script>
			( function () {
				var dialog = document.querySelector( '.hbaes-entrasync-mailansicht' );
				if ( ! dialog || ! dialog.showModal ) {
					return;
				}
				var rahmen = dialog.querySelector( 'iframe' );
				document.querySelectorAll( '.hbaes-entrasync-ansehen' ).forEach( function ( knopf ) {
					knopf.addEventListener( 'click', function () {
						rahmen.src = knopf.dataset.url;
						dialog.querySelectorAll( 'input[name="id"]' ).forEach( function ( feld ) {
							feld.value = knopf.dataset.id;
						} );
						dialog.showModal();
					} );
				} );
				dialog.querySelectorAll( '.hbaes-entrasync-mailansicht-zu' ).forEach( function ( knopf ) {
					knopf.addEventListener( 'click', function () {
						dialog.close();
					} );
				} );
				dialog.addEventListener( 'close', function () {
					rahmen.src = 'about:blank';
				} );
				document.querySelectorAll( 'form[data-bestaetigen]' ).forEach( function ( formular ) {
					formular.addEventListener( 'submit', function ( e ) {
						if ( ! window.confirm( formular.dataset.bestaetigen ) ) {
							e.preventDefault();
						}
					} );
				} );
			} )();
		</script>
		<?php
	}

	/**
	 * Formular mit einem Button für eine Aktion (POST, Nonce).
	 *
	 * @param string $aktion   Aktion.
	 * @param int    $id       ID (0 = setzt das Skript im Popup).
	 * @param string $text     Beschriftung.
	 * @param string $klasse   CSS-Klassen des Buttons.
	 * @param bool   $gesperrt Button deaktivieren.
	 * @return void
	 */
	private static function formular( string $aktion, int $id, string $text, string $klasse, bool $gesperrt = false ): void {
		$frage = self::AKTION_VERWERFEN === $aktion ? __( 'Diese Mail endgültig verwerfen? Der Inhalt wird gelöscht, der Eintrag im Mail-Protokoll bleibt.', 'hbaes-entrasync' ) : '';
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"<?php echo '' !== $frage ? ' data-bestaetigen="' . esc_attr( $frage ) . '"' : ''; ?>>
			<input type="hidden" name="action" value="<?php echo esc_attr( $aktion ); ?>">
			<input type="hidden" name="id" value="<?php echo esc_attr( (string) $id ); ?>">
			<?php wp_nonce_field( $aktion, '_wpnonce', false ); ?>
			<button type="submit" class="<?php echo esc_attr( $klasse ); ?>" <?php disabled( $gesperrt ); ?>><?php echo esc_html( $text ); ?></button>
		</form>
		<?php
	}

	/**
	 * Adressen einer Graph-Nachricht als Text („Name <adresse>; …“).
	 *
	 * @param mixed $liste recipient-Liste von Graph.
	 * @return string
	 */
	private static function adressen( mixed $liste ): string {
		$teile = array();
		foreach ( (array) $liste as $empfaenger ) {
			$adresse = (string) ( $empfaenger['emailAddress']['address'] ?? '' );
			$name    = (string) ( $empfaenger['emailAddress']['name'] ?? '' );
			$teile[] = '' !== $name && $name !== $adresse ? $name . ' <' . $adresse . '>' : $adresse;
		}
		return implode( '; ', $teile );
	}

	/**
	 * Ansicht einer Mail im Stil eines Lesebereichs (Outlook): Betreff, Absender, Empfänger, Fehlerleiste, Anhänge und
	 * Inhalt. HTML-Inhalte stehen in einem iframe mit sandbox (keine Skripte, keine Formulare, keine externen Bilder).
	 *
	 * @param array<string, mixed>|null $daten Gespeicherter Inhalt (Mailversand::ablage()), null = nicht lesbar.
	 * @param object|null               $zeile Eintrag im Mail-Protokoll.
	 * @return string Vollständiges HTML-Dokument.
	 */
	public static function html( ?array $daten, ?object $zeile ): string {
		$stil = 'body{margin:0;font:14px/1.5 "Segoe UI",-apple-system,BlinkMacSystemFont,Roboto,"Helvetica Neue",Arial,sans-serif;color:#242424;background:#fff;display:flex;flex-direction:column;height:100vh}'
			. '.kopf{padding:16px 20px 12px;border-bottom:1px solid #e1e1e1}'
			. '.betreff{font-size:20px;font-weight:600;margin:0 0 12px;word-break:break-word}'
			. '.leiste{background:#fde7e9;color:#a4262c;border-left:4px solid #a4262c;padding:8px 12px;margin:0 0 12px;font-size:13px}'
			. '.hinweis{background:#fff4ce;color:#5c4400;padding:6px 12px;margin:0 0 12px;font-size:13px}'
			. '.absender{display:flex;gap:12px;align-items:flex-start}'
			. '.bild{flex:none;width:40px;height:40px;border-radius:50%;background:#0f6cbd;color:#fff;display:flex;align-items:center;justify-content:center;font-weight:600}'
			. '.daten{flex:1;min-width:0}.von{font-weight:600}.zeile{color:#616161;font-size:13px;word-break:break-word}.zeile b{font-weight:600;color:#424242}'
			. '.datum{flex:none;color:#616161;font-size:12px;white-space:nowrap}'
			. '.anhaenge{display:flex;flex-wrap:wrap;gap:8px;margin-top:12px}.anhang{border:1px solid #d1d1d1;border-radius:4px;padding:6px 10px;font-size:13px;max-width:260px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.anhang small{color:#616161;margin-left:6px}.anhang.fehlt{border-style:dashed;color:#a4262c}'
			. '.inhalt{flex:1;min-height:0;display:flex}.inhalt iframe{flex:1;border:0;width:100%}'
			. 'pre{margin:0;padding:16px 20px;white-space:pre-wrap;word-break:break-word;font:inherit;overflow:auto;flex:1}'
			. '.fehler{padding:24px 20px;color:#a4262c}';

		$kopf = '<!DOCTYPE html><html lang="' . esc_attr( get_bloginfo( 'language' ) ) . '"><head><meta charset="utf-8"><title>' . esc_html__( 'Nicht zugestellte Mail', 'hbaes-entrasync' ) . '</title><style>' . $stil . '</style></head><body>';
		if ( null === $zeile ) {
			return $kopf . '<p class="fehler">' . esc_html__( 'Zu dieser Mail ist kein Inhalt mehr gespeichert.', 'hbaes-entrasync' ) . '</p></body></html>';
		}
		if ( null === $daten ) {
			return $kopf . '<p class="fehler">' . esc_html__( 'Der gespeicherte Inhalt ist nicht lesbar (Schlüssel geändert?).', 'hbaes-entrasync' ) . '</p></body></html>';
		}

		$n        = (array) $daten['nachricht'];
		$von_name = (string) ( $n['from']['emailAddress']['name'] ?? '' );
		$von_adr  = (string) ( $n['from']['emailAddress']['address'] ?? '' );
		$kuerzel  = mb_strtoupper( mb_substr( '' !== $von_name ? $von_name : $von_adr, 0, 1 ) );
		$html     = $kopf . '<div class="kopf">';
		$html    .= '<h1 class="betreff">' . esc_html( '' !== (string) ( $n['subject'] ?? '' ) ? (string) $n['subject'] : __( '(kein Betreff)', 'hbaes-entrasync' ) ) . '</h1>';
		/* translators: %s: Fehlermeldung */
		$html .= '<p class="leiste">' . esc_html( sprintf( __( 'Nicht zugestellt: %s', 'hbaes-entrasync' ), (string) strtok( (string) $zeile->meldung, "\n" ) ) ) . '</p>';
		$html .= '<div class="absender"><div class="bild" aria-hidden="true">' . esc_html( $kuerzel ) . '</div><div class="daten">';
		$html .= '<div class="von">' . esc_html( '' !== $von_name ? $von_name . ' <' . $von_adr . '>' : $von_adr ) . '</div>';
		foreach ( array(
			'toRecipients'  => __( 'An', 'hbaes-entrasync' ),
			'ccRecipients'  => __( 'Cc', 'hbaes-entrasync' ),
			'bccRecipients' => __( 'Bcc', 'hbaes-entrasync' ),
			'replyTo'       => __( 'Antwort an', 'hbaes-entrasync' ),
		) as $feld => $bezeichnung ) {
			if ( ! empty( $n[ $feld ] ) ) {
				$html .= '<div class="zeile"><b>' . esc_html( $bezeichnung ) . ':</b> ' . esc_html( self::adressen( $n[ $feld ] ) ) . '</div>';
			}
		}
		$html .= '</div><div class="datum">' . esc_html( get_date_from_gmt( (string) $zeile->zeitpunkt, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ) . '</div></div>';

		// Anhänge (eingebettete Bilder stehen im Inhalt, nicht als Kachel).
		$inline  = array();
		$kacheln = '';
		foreach ( (array) $daten['anhaenge'] as $anhang ) {
			if ( ! empty( $anhang['inline'] ) && '' !== (string) $anhang['cid'] ) {
				if ( str_starts_with( (string) $anhang['typ'], 'image/' ) ) {
					$inline[ 'cid:' . $anhang['cid'] ] = 'data:' . $anhang['typ'] . ';base64,' . $anhang['daten'];
				}
				continue;
			}
			$kacheln .= '<span class="anhang" title="' . esc_attr( (string) $anhang['name'] ) . '">' . esc_html( (string) $anhang['name'] ) . '<small>' . esc_html( size_format( (int) ( $anhang['groesse'] ?? 0 ) ) ) . '</small></span>';
		}
		if ( ! empty( $daten['anhaenge_fehlen'] ) ) {
			foreach ( (array) $daten['anhaenge_namen'] as $anhang ) {
				if ( empty( $anhang['inline'] ) ) {
					$kacheln .= '<span class="anhang fehlt" title="' . esc_attr__( 'Nicht gespeichert', 'hbaes-entrasync' ) . '">' . esc_html( (string) $anhang['name'] ) . '</span>';
				}
			}
		}
		if ( '' !== $kacheln ) {
			$html .= '<div class="anhaenge">' . $kacheln . '</div>';
		}
		if ( ! empty( $daten['anhaenge_fehlen'] ) ) {
			$html .= '<p class="hinweis" style="margin:12px 0 0">' . esc_html__( 'Die Anhänge wurden nicht gespeichert (zu groß oder nicht lesbar). Die Mail kann nicht erneut gesendet werden.', 'hbaes-entrasync' ) . '</p>';
		}

		$text = (string) ( $n['body']['content'] ?? '' );
		if ( 'HTML' === ( $n['body']['contentType'] ?? '' ) ) {
			$text = strtr( $text, $inline );
			if ( preg_match( '/<img[^>]+src\s*=\s*["\']?https?:/i', $text ) ) {
				$html .= '<p class="hinweis" style="margin:12px 0 0">' . esc_html__( 'Externe Bilder werden nicht geladen.', 'hbaes-entrasync' ) . '</p>';
			}
			$html .= '</div><div class="inhalt"><iframe sandbox="" referrerpolicy="no-referrer" title="' . esc_attr__( 'Inhalt der Mail', 'hbaes-entrasync' ) . '" srcdoc="' . esc_attr( '<meta charset="utf-8"><style>body{margin:16px 20px;font-family:"Segoe UI",-apple-system,BlinkMacSystemFont,Roboto,Arial,sans-serif;font-size:14px;line-height:1.5;color:#242424}</style>' . $text ) . '"></iframe></div>';
		} else {
			$html .= '</div><pre>' . esc_html( $text ) . '</pre>';
		}
		return $html . '</body></html>';
	}
}
