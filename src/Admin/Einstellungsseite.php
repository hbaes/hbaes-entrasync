<?php
/**
 * Einstellungsseite unter Einstellungen → Sync for Microsoft Entra ID.
 *
 * @package HbaesEntraSync
 */

namespace Hbaes\EntraSync\Admin;

use Hbaes\EntraSync\Bericht;
use Hbaes\EntraSync\Einstellungen;
use Hbaes\EntraSync\GraphClient;
use Hbaes\EntraSync\GraphFehler;
use Hbaes\EntraSync\Gruppen;
use Hbaes\EntraSync\Loginseite;
use Hbaes\EntraSync\MailProtokoll;
use Hbaes\EntraSync\Mailversand;
use Hbaes\EntraSync\Plugin;
use Hbaes\EntraSync\Protokoll;
use Hbaes\EntraSync\SecretAblauf;
use Hbaes\EntraSync\SmtpVersand;
use Hbaes\EntraSync\Sso;
use Hbaes\EntraSync\Synchronisierung;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Formular (Settings API), Buttons „Jetzt synchronisieren“/„Probelauf“ (admin-post) und Protokoll.
 */
final class Einstellungsseite {

	private const SEITE  = 'hbaes-entrasync';
	private const GRUPPE = 'hbaes_entrasync';
	private const AKTION = 'hbaes_entrasync_ausfuehren';

	private const AKTION_TESTMAIL = 'hbaes_entrasync_testmail';

	/** Aktion „SMTP-Testmail senden“. */
	private const AKTION_SMTP_TESTMAIL = 'hbaes_entrasync_smtp_testmail';

	private const AKTION_SECRET = 'hbaes_entrasync_secret_pruefen';

	/** Transient mit den Entra-Gruppen für die Auswahl in der Rollenzuordnung. */
	public const TRANSIENT_GRUPPEN = 'hbaes_entrasync_gruppenliste';

	/**
	 * Tab „Nicht zugestellt“.
	 *
	 * @var NichtZugestellt
	 */
	private readonly NichtZugestellt $nichtzugestellt;

	/**
	 * Konstruktor.
	 *
	 * @param Einstellungen    $einstellungen    Einstellungen.
	 * @param Synchronisierung $synchronisierung Synchronisierung.
	 * @param Protokoll        $protokoll        Protokoll.
	 * @param Mailversand      $mailversand      Mailversand.
	 * @param GraphClient      $graph            Graph-Client.
	 * @param MailProtokoll    $mailprotokoll    Mail-Protokoll.
	 * @param SecretAblauf     $secretablauf     Ablauf des Secrets.
	 */
	public function __construct(
		private readonly Einstellungen $einstellungen,
		private readonly Synchronisierung $synchronisierung,
		private readonly Protokoll $protokoll,
		private readonly Mailversand $mailversand,
		private readonly GraphClient $graph,
		private readonly MailProtokoll $mailprotokoll,
		private readonly SecretAblauf $secretablauf
	) {
		$this->nichtzugestellt = new NichtZugestellt( $mailversand, $mailprotokoll );
	}

	/**
	 * Registriert die Hooks.
	 *
	 * @return void
	 */
	public function registrieren(): void {
		add_action( 'admin_menu', array( $this, 'menue' ) );
		add_action( 'admin_init', array( $this, 'einstellungen_registrieren' ) );
		add_action( 'admin_post_' . self::AKTION, array( $this, 'ausfuehren' ) );
		add_action( 'admin_post_' . self::AKTION_TESTMAIL, array( $this, 'testmail' ) );
		add_action( 'admin_post_' . self::AKTION_SMTP_TESTMAIL, array( $this, 'testmail' ) );
		add_action( 'admin_post_' . self::AKTION_SECRET, array( $this, 'secret_pruefen' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'skripte' ) );
		$this->nichtzugestellt->registrieren();
	}

	/**
	 * Farbauswahl für die Anmeldeseite (nur auf dieser Seite).
	 *
	 * @param string $seite Hook-Suffix der Seite.
	 * @return void
	 */
	public function skripte( string $seite ): void {
		if ( 'settings_page_' . self::SEITE !== $seite ) {
			return;
		}
		wp_enqueue_style( 'hbaes-entrasync-admin', plugins_url( 'assets/admin.css', HBAES_ENTRASYNC_FILE ), array(), HBAES_ENTRASYNC_VERSION );
		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_script( 'wp-color-picker' );
		wp_add_inline_script( 'wp-color-picker', 'jQuery( function ( $ ) { $( ".hbaes-entrasync-farbe" ).wpColorPicker(); } );' );
		wp_enqueue_media();
		wp_add_inline_script(
			'media-editor',
			'jQuery( function ( $ ) {
				var rahmen, feld = $( "#hbaes-entrasync-login-hintergrundbild" ), vorschau = $( "#hbaes-entrasync-hintergrundbild-vorschau" ), entfernen = $( "#hbaes-entrasync-hintergrundbild-entfernen" );
				$( "#hbaes-entrasync-hintergrundbild-waehlen" ).on( "click", function ( e ) {
					e.preventDefault();
					if ( ! rahmen ) {
						rahmen = wp.media( { title: ' . wp_json_encode( __( 'Hintergrundbild wählen', 'hbaes-entrasync' ) ) . ', button: { text: ' . wp_json_encode( __( 'Verwenden', 'hbaes-entrasync' ) ) . ' }, library: { type: "image" }, multiple: false } );
						rahmen.on( "select", function () {
							var bild = rahmen.state().get( "selection" ).first().toJSON(), gross = ( bild.sizes && bild.sizes.medium ) || bild;
							feld.val( bild.id );
							vorschau.attr( "src", gross.url ).prop( "hidden", false );
							entfernen.prop( "hidden", false );
						} );
					}
					rahmen.open();
				} );
				entfernen.on( "click", function ( e ) {
					e.preventDefault();
					feld.val( "0" );
					vorschau.attr( "src", "" ).prop( "hidden", true );
					entfernen.prop( "hidden", true );
				} );
			} );'
		);
	}

	/**
	 * Handler für den Link „Jetzt prüfen“ beim Ablauf des Client-Secrets (admin-post.php).
	 *
	 * @return void
	 */
	public function secret_pruefen(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Keine Berechtigung.', 'hbaes-entrasync' ), 403 );
		}
		check_admin_referer( self::AKTION_SECRET );
		if ( $this->einstellungen->vollstaendig() ) {
			$this->secretablauf->aktualisieren();
		}
		wp_safe_redirect( self::url( 'konfiguration' ) );
		exit;
	}

	/**
	 * Handler für den Button „Testmail senden“ (admin-post.php).
	 *
	 * @return void
	 */
	public function testmail(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Keine Berechtigung.', 'hbaes-entrasync' ), 403 );
		}
		$smtp = 'admin_post_' . self::AKTION_SMTP_TESTMAIL === current_action();
		check_admin_referer( $smtp ? self::AKTION_SMTP_TESTMAIL : self::AKTION_TESTMAIL );

		$an       = sanitize_email( wp_unslash( (string) ( $_POST['empfaenger'] ?? '' ) ) );
		$ergebnis = $smtp ? $this->mailversand->smtp_testmail( $an ) : $this->mailversand->testmail( $an );
		set_transient(
			'hbaes_entrasync_testmail_' . get_current_user_id(),
			true === $ergebnis
				? array(
					'ok'   => true,
					'text' => $smtp
						? sprintf( /* translators: %s: E-Mail-Adresse */ __( 'SMTP-Testmail an %s gesendet.', 'hbaes-entrasync' ), $an )
						: sprintf( /* translators: %s: E-Mail-Adresse */ __( 'Testmail an %s gesendet.', 'hbaes-entrasync' ), $an ),
				)
				: array(
					'ok'   => false,
					'text' => $smtp
						? sprintf( /* translators: %s: Fehlermeldung */ __( 'SMTP-Testmail fehlgeschlagen: %s', 'hbaes-entrasync' ), $ergebnis )
						: sprintf( /* translators: %s: Fehlermeldung */ __( 'Testmail fehlgeschlagen: %s', 'hbaes-entrasync' ), $ergebnis ),
				),
			MINUTE_IN_SECONDS
		);

		wp_safe_redirect( self::url( 'mail' ) );
		exit;
	}

	/**
	 * Menüeintrag.
	 *
	 * @return void
	 */
	public function menue(): void {
		add_options_page(
			__( 'Sync for Microsoft Entra ID', 'hbaes-entrasync' ),
			__( 'Sync for Microsoft Entra ID', 'hbaes-entrasync' ),
			'manage_options',
			self::SEITE,
			array( $this, 'anzeigen' )
		);
	}

	/**
	 * Option bei der Settings API anmelden.
	 *
	 * @return void
	 */
	public function einstellungen_registrieren(): void {
		register_setting(
			self::GRUPPE,
			Einstellungen::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this->einstellungen, 'bereinigen' ),
				'default'           => array(),
			)
		);
	}

	/**
	 * Handler für die Buttons (admin-post.php).
	 *
	 * @return void
	 */
	public function ausfuehren(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Keine Berechtigung.', 'hbaes-entrasync' ), 403 );
		}
		check_admin_referer( self::AKTION );

		$probelauf = ! empty( $_POST['probelauf'] );
		$ergebnis  = ! empty( $_POST['nur_gruppen'] )
			? $this->synchronisierung->gruppen_ausfuehren( 'admin', $probelauf )
			: $this->synchronisierung->ausfuehren( 'admin', $probelauf );
		set_transient( 'hbaes_entrasync_ergebnis_' . get_current_user_id(), $ergebnis, MINUTE_IN_SECONDS );

		wp_safe_redirect( self::url( 'synchronisierung' ) );
		exit;
	}

	/**
	 * Gibt die Seite mit den Tabs Konfiguration, Synchronisierung und Protokoll aus.
	 *
	 * @return void
	 */
	public function anzeigen(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$tabs = array(
			'konfiguration'    => __( 'Entra ID', 'hbaes-entrasync' ),
			'sso'              => __( 'SSO', 'hbaes-entrasync' ),
			'synchronisierung' => __( 'Synchronisierung', 'hbaes-entrasync' ),
			'mail'             => __( 'E-Mail', 'hbaes-entrasync' ),
			'protokoll'        => __( 'Protokoll', 'hbaes-entrasync' ),
			'mailprotokoll'    => __( 'Mail-Protokoll', 'hbaes-entrasync' ),
			'nichtzugestellt'  => $this->nichtzugestellt->tab_titel(),
			'ueber'            => __( 'Über', 'hbaes-entrasync' ),
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nur Anzeige.
		$tab = sanitize_key( wp_unslash( $_GET['tab'] ?? '' ) );
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = $this->einstellungen->vollstaendig() ? 'synchronisierung' : 'konfiguration';
		}
		?>
		<div class="wrap hbaes-entrasync-seite">
			<h1><?php esc_html_e( 'Sync for Microsoft Entra ID', 'hbaes-entrasync' ); ?></h1>
			<?php $this->ergebnis_anzeigen(); ?>
			<?php $this->status_anzeigen(); ?>

			<nav class="nav-tab-wrapper">
				<?php foreach ( $tabs as $schluessel => $bezeichnung ) : ?>
					<a href="<?php echo esc_url( self::url( $schluessel ) ); ?>" class="nav-tab <?php echo $schluessel === $tab ? 'nav-tab-active' : ''; ?>"
						<?php echo $schluessel === $tab ? 'aria-current="page"' : ''; ?>><?php echo esc_html( $bezeichnung ); ?></a>
				<?php endforeach; ?>
			</nav>

			<?php
			match ( $tab ) {
				'konfiguration'    => $this->tab_konfiguration(),
				'sso'              => $this->tab_sso(),
				'synchronisierung' => $this->tab_synchronisierung(),
				'mail'             => $this->tab_mail(),
				'mailprotokoll'    => $this->tab_mailprotokoll(),
				'nichtzugestellt'  => $this->nichtzugestellt->tab(),
				'ueber'            => Ueber::anzeigen(),
				default            => $this->tab_protokoll(),
			};
		?>
		</div>
		<?php
	}

	/**
	 * Zeitpunkt im Datums- und Zeitformat der Site (Einstellungen → Allgemein), Zeitzone der Site.
	 *
	 * @param int $zeit Unix-Zeit.
	 * @return string
	 */
	public static function zeitpunkt( int $zeit ): string {
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $zeit );
	}

	/**
	 * Wie zeitpunkt(), für einen in UTC gespeicherten Wert (DATETIME aus den Protokolltabellen).
	 *
	 * @param string $utc Zeitpunkt „Y-m-d H:i:s“ in UTC.
	 * @return string Leer, wenn der Wert nicht lesbar ist.
	 */
	public static function zeitpunkt_utc( string $utc ): string {
		$zeit = strtotime( $utc . ' UTC' );
		return false === $zeit ? '' : self::zeitpunkt( $zeit );
	}

	/**
	 * Kurze Form für die Statuskacheln: heute nur die Uhrzeit, sonst Datum und Uhrzeit.
	 *
	 * @param int $zeit Unix-Zeit.
	 * @return string
	 */
	public static function zeitpunkt_kurz( int $zeit ): string {
		return wp_date( 'Y-m-d', $zeit ) === wp_date( 'Y-m-d' ) ? wp_date( (string) get_option( 'time_format' ), $zeit ) : self::zeitpunkt( $zeit );
	}

	/**
	 * URL der Seite mit Tab.
	 *
	 * @param string $tab Tab-Schlüssel.
	 * @return string
	 */
	public static function url( string $tab ): string {
		return add_query_arg(
			array(
				'page' => self::SEITE,
				'tab'  => $tab,
			),
			admin_url( 'options-general.php' )
		);
	}

	/**
	 * Beginn eines Einstellungsformulars für einen Tab (bereinigen() übernimmt nur dessen Felder).
	 *
	 * @param string $tab Tab-Schlüssel aus Einstellungen::TABS.
	 * @return void
	 */
	private function formular_beginn( string $tab ): void {
		echo '<form method="post" action="options.php">';
		settings_fields( self::GRUPPE );
		printf( '<input type="hidden" name="%s[_tab]" value="%s">', esc_attr( Einstellungen::OPTION ), esc_attr( $tab ) );
	}

	/**
	 * Tab „Entra ID“ (Schlüssel konfiguration): Zugangsdaten der App-Registrierung, Ablauf des Secrets, Erinnerung.
	 *
	 * @return void
	 */
	private function tab_konfiguration(): void {
		$werte = $this->einstellungen->alle();
		$name  = Einstellungen::OPTION;
		?>
		<p>
			<?php esc_html_e( 'App-Registrierung in Entra ID mit den Anwendungsberechtigungen User.Read.All, GroupMember.Read.All (für Gruppen), Mail.Send (für den E-Mail-Versand), Application.Read.All (für den Ablauf des Secrets) und Administratorzustimmung.', 'hbaes-entrasync' ); ?>
		</p>
		<?php $this->formular_beginn( 'konfiguration' ); ?>
			<div class="hbaes-entrasync-karte">
			<h2><?php esc_html_e( 'Zugangsdaten (App-Registrierung)', 'hbaes-entrasync' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="hbaes-entrasync-mandant"><?php esc_html_e( 'Mandanten-ID (Tenant)', 'hbaes-entrasync' ); ?></label></th>
					<td><input type="text" class="regular-text" id="hbaes-entrasync-mandant" name="<?php echo esc_attr( $name ); ?>[mandant_id]" value="<?php echo esc_attr( $werte['mandant_id'] ); ?>"></td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-entrasync-client"><?php esc_html_e( 'Client-ID (Anwendungs-ID)', 'hbaes-entrasync' ); ?></label></th>
					<td><input type="text" class="regular-text" id="hbaes-entrasync-client" name="<?php echo esc_attr( $name ); ?>[client_id]" value="<?php echo esc_attr( $werte['client_id'] ); ?>"></td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-entrasync-secret"><?php esc_html_e( 'Client-Secret', 'hbaes-entrasync' ); ?></label></th>
					<td>
						<?php if ( $this->einstellungen->secret_aus_konstante() ) : ?>
							<p><?php esc_html_e( 'Wird aus HBAES_ENTRASYNC_CLIENT_SECRET in wp-config.php gelesen.', 'hbaes-entrasync' ); ?></p>
						<?php else : ?>
							<input type="password" class="regular-text" id="hbaes-entrasync-secret" name="<?php echo esc_attr( $name ); ?>[client_secret]" value="" autocomplete="new-password"
								placeholder="<?php echo '' !== $werte['client_secret'] ? esc_attr__( 'gespeichert – leer lassen, um es zu behalten', 'hbaes-entrasync' ) : ''; ?>">
							<p class="description"><?php esc_html_e( 'Sicherer: in wp-config.php als HBAES_ENTRASYNC_CLIENT_SECRET definieren.', 'hbaes-entrasync' ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-entrasync-secret-ablauf"><?php esc_html_e( 'Secret läuft ab', 'hbaes-entrasync' ); ?></label></th>
					<td>
						<?php $this->secret_ablauf_anzeigen(); ?>
						<input type="date" id="hbaes-entrasync-secret-ablauf" name="<?php echo esc_attr( $name ); ?>[secret_ablauf]" value="<?php echo esc_attr( $werte['secret_ablauf'] ); ?>">
						<p class="description"><?php esc_html_e( 'Ablaufdatum von Hand (aus Entra ID unter „Zertifikate & Geheimnisse“). Wird nur verwendet, wenn das Datum nicht aus Entra ID kommt, z. B. ohne Application.Read.All.', 'hbaes-entrasync' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-entrasync-secret-erinnerung-an"><?php esc_html_e( 'Erinnerung per E-Mail', 'hbaes-entrasync' ); ?></label></th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[secret_erinnerung]" value="1" <?php checked( $werte['secret_erinnerung'] ); ?>>
							<?php esc_html_e( 'Vor dem Ablauf des Secrets täglich erinnern', 'hbaes-entrasync' ); ?></label><br>
						<input type="text" class="large-text" id="hbaes-entrasync-secret-erinnerung-an" name="<?php echo esc_attr( $name ); ?>[secret_erinnerung_an]" value="<?php echo esc_attr( implode( ', ', (array) $werte['secret_erinnerung_an'] ) ); ?>" placeholder="<?php echo esc_attr( (string) get_option( 'admin_email' ) ); ?>">
						<p class="description">
							<?php
							printf(
								/* translators: 1: Tage (Erinnerung), 2: Tage (Administratoren) */
								esc_html__( 'Ab %1$d Tagen vor Ablauf kommt täglich eine Mail an diese Adressen (leer = Administrator-Adresse der Site, mehrere mit Komma trennen), ab %2$d Tagen zusätzlich an alle Administratoren, auch nach dem Ablauf, bis ein neues Secret eingetragen ist. Läuft der Versand über Graph, scheitert er nach dem Ablauf, weil auch er das Secret braucht.', 'hbaes-entrasync' ),
								(int) SecretAblauf::ERINNERUNG_TAGE,
								(int) SecretAblauf::ADMIN_TAGE
							);
							?>
						</p>
					</td>
				</tr>
			</table>
			</div>
			<?php submit_button(); ?>
		</form>
		<?php
	}

	/**
	 * Tab „SSO“: Anmeldung mit Microsoft, Abmeldung und Gestaltung der Anmeldeseite.
	 *
	 * @return void
	 */
	private function tab_sso(): void {
		$werte = $this->einstellungen->alle();
		$name  = Einstellungen::OPTION;
		?>
		<p>
			<?php esc_html_e( 'Anmeldung mit dem Microsoft-Konto (OpenID Connect) über dieselbe App-Registrierung wie auf dem Tab „Entra ID“. Benötigt die delegierten Berechtigungen openid, profile und email.', 'hbaes-entrasync' ); ?>
		</p>
		<?php if ( ! $this->einstellungen->vollstaendig() ) : ?>
			<div class="notice notice-warning inline"><p>
				<?php esc_html_e( 'Die Zugangsdaten sind unvollständig.', 'hbaes-entrasync' ); ?>
				<a href="<?php echo esc_url( self::url( 'konfiguration' ) ); ?>"><?php esc_html_e( 'Zu Entra ID', 'hbaes-entrasync' ); ?></a>
			</p></div>
		<?php endif; ?>
		<?php $this->formular_beginn( 'sso' ); ?>
			<div class="hbaes-entrasync-karte">
			<h2><?php esc_html_e( 'Anmeldung mit Microsoft (SSO)', 'hbaes-entrasync' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'SSO', 'hbaes-entrasync' ); ?></th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[sso_aktiv]" value="1" <?php checked( $werte['sso_aktiv'] ); ?>>
							<?php esc_html_e( 'Button „Mit Microsoft anmelden“ auf der Anmeldeseite anzeigen (Passwortanmeldung bleibt möglich)', 'hbaes-entrasync' ); ?></label>
						<p class="description"><?php esc_html_e( 'Fehlt das WordPress-Konto, wird es wie beim Abgleich angelegt bzw. verknüpft (Gruppe, White-/Blacklist und „Neue Benutzer anlegen“ gelten).', 'hbaes-entrasync' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-entrasync-redirect"><?php esc_html_e( 'Redirect-URI', 'hbaes-entrasync' ); ?></label></th>
					<td>
						<input type="text" class="large-text code" id="hbaes-entrasync-redirect" readonly value="<?php echo esc_attr( \Hbaes\EntraSync\Sso::redirect_uri() ); ?>" onclick="this.select()">
						<p class="description"><?php esc_html_e( 'In der App-Registrierung unter „Authentifizierung“ → Plattform „Web“ eintragen. Benötigte delegierte Berechtigungen: openid, profile, email.', 'hbaes-entrasync' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Abmelden', 'hbaes-entrasync' ); ?></th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[sso_abmelden]" value="1" <?php checked( $werte['sso_abmelden'] ); ?>>
							<?php esc_html_e( 'Abmeldung in beide Richtungen (Single-Logout)', 'hbaes-entrasync' ); ?></label>
						<p class="description"><?php esc_html_e( 'Wer sich mit Microsoft angemeldet hat und sich in WordPress abmeldet, wird auch bei Microsoft abgemeldet (auch in Outlook, Teams usw. im selben Browser). Meldet man sich bei Microsoft ab, endet auch die WordPress-Sitzung.', 'hbaes-entrasync' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-entrasync-abmelde-ziel"><?php esc_html_e( 'Redirect-URI nach Abmeldung', 'hbaes-entrasync' ); ?></label></th>
					<td>
						<input type="text" class="large-text code" id="hbaes-entrasync-abmelde-ziel" readonly value="<?php echo esc_attr( Sso::abmelde_ziel() ); ?>" onclick="this.select()">
						<p class="description"><?php esc_html_e( 'Zusätzlich als Redirect-URI (Plattform „Web“) eintragen, dorthin führt Microsoft nach der Abmeldung zurück.', 'hbaes-entrasync' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-entrasync-abmelde-uri"><?php esc_html_e( 'Front-Channel-Logout-URL', 'hbaes-entrasync' ); ?></label></th>
					<td>
						<input type="text" class="large-text code" id="hbaes-entrasync-abmelde-uri" readonly value="<?php echo esc_attr( Sso::abmelde_uri() ); ?>" onclick="this.select()">
						<p class="description"><?php esc_html_e( 'In der App-Registrierung unter „Authentifizierung“ als „URL für Front-Channel-Abmeldung“ eintragen (nur HTTPS).', 'hbaes-entrasync' ); ?></p>
					</td>
				</tr>
			</table>
			</div>

			<div class="hbaes-entrasync-karte">
			<h2><?php esc_html_e( 'Anmeldeseite', 'hbaes-entrasync' ); ?></h2>
			<p><?php esc_html_e( 'Mit SSO steht „Mit Microsoft anmelden“ oben, die Anmeldung mit Benutzername und Passwort ist darunter aufklappbar (offen nach einem Fehlversuch und mit ?passwort=1 in der Adresse).', 'hbaes-entrasync' ); ?></p>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Logo', 'hbaes-entrasync' ); ?></th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[login_logo]" value="1" <?php checked( $werte['login_logo'] ); ?>>
							<?php esc_html_e( 'Logo der Website statt des WordPress-Logos, verlinkt auf die Startseite', 'hbaes-entrasync' ); ?></label>
						<p class="description">
							<?php
							if ( '' !== Loginseite::logo_url() ) {
								esc_html_e( 'Verwendet wird das Website-Logo, sonst das Website-Icon.', 'hbaes-entrasync' );
							} else {
								esc_html_e( 'Die Website hat weder Logo noch Icon, es bleibt beim WordPress-Logo. Ein Website-Icon lässt sich unter Einstellungen → Allgemein festlegen.', 'hbaes-entrasync' );
							}
							?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-entrasync-login-hintergrund"><?php esc_html_e( 'Hintergrundfarbe', 'hbaes-entrasync' ); ?></label></th>
					<td>
						<input type="text" class="hbaes-entrasync-farbe" id="hbaes-entrasync-login-hintergrund" name="<?php echo esc_attr( $name ); ?>[login_hintergrund]" value="<?php echo esc_attr( $werte['login_hintergrund'] ); ?>">
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Hintergrundbild', 'hbaes-entrasync' ); ?></th>
					<td>
						<?php $bild_url = (int) $werte['login_hintergrundbild'] > 0 ? (string) wp_get_attachment_image_url( (int) $werte['login_hintergrundbild'], 'medium' ) : ''; ?>
						<input type="hidden" id="hbaes-entrasync-login-hintergrundbild" name="<?php echo esc_attr( $name ); ?>[login_hintergrundbild]" value="<?php echo esc_attr( (string) (int) $werte['login_hintergrundbild'] ); ?>">
						<p><img id="hbaes-entrasync-hintergrundbild-vorschau" src="<?php echo esc_url( $bild_url ); ?>" alt="" style="max-width:300px;height:auto;border:1px solid #dcdcde" <?php echo '' === $bild_url ? 'hidden' : ''; ?>></p>
						<button type="button" class="button" id="hbaes-entrasync-hintergrundbild-waehlen"><?php esc_html_e( 'Bild auswählen', 'hbaes-entrasync' ); ?></button>
						<button type="button" class="button-link button-link-delete" id="hbaes-entrasync-hintergrundbild-entfernen" <?php echo '' === $bild_url ? 'hidden' : ''; ?>><?php esc_html_e( 'Entfernen', 'hbaes-entrasync' ); ?></button>
						<p class="description"><?php esc_html_e( 'Alternative zur Hintergrundfarbe: Das Bild füllt die Seite, die Hintergrundfarbe liegt darunter. Links unter dem Anmeldekasten bekommen eine helle Fläche, damit sie lesbar bleiben. Empfohlen: mindestens 1920 × 1080 Pixel.', 'hbaes-entrasync' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-entrasync-login-akzent"><?php esc_html_e( 'Akzentfarbe', 'hbaes-entrasync' ); ?></label></th>
					<td>
						<input type="text" class="hbaes-entrasync-farbe" id="hbaes-entrasync-login-akzent" name="<?php echo esc_attr( $name ); ?>[login_akzent]" value="<?php echo esc_attr( $werte['login_akzent'] ); ?>">
						<p class="description"><?php esc_html_e( 'Button „Anmelden“, Links und Rahmen aktiver Felder. Leer = Farben von WordPress. Die Textfarbe wählt das Plugin passend (hell oder dunkel).', 'hbaes-entrasync' ); ?></p>
					</td>
				</tr>
			</table>
			</div>
			<?php submit_button(); ?>
		</form>
		<?php
	}

	/**
	 * Ablauf des Client-Secrets auf dem Tab „Entra ID“: verwendetes Secret mit Resttagen (farbig ab der Warnschwelle),
	 * weitere Secrets der App, Fehler und Link „Jetzt prüfen“.
	 *
	 * @return void
	 */
	private function secret_ablauf_anzeigen(): void {
		if ( ! $this->einstellungen->vollstaendig() ) {
			echo '<p>' . esc_html__( 'Erst nach vollständigen Zugangsdaten.', 'hbaes-entrasync' ) . '</p>';
			return;
		}
		$stand     = $this->secretablauf->stand();
		$ablauf    = $this->secretablauf->ablauf( false );
		$format    = (string) get_option( 'date_format' );
		$verwendet = null !== $stand ? $this->secretablauf->verwendete( $stand['secrets'] ) : array();

		if ( null !== $ablauf ) {
			if ( $ablauf['tage'] < 0 ) {
				$farbe = '#d63638';
				/* translators: %s: Datum */
				$text = sprintf( __( 'Abgelaufen am %s', 'hbaes-entrasync' ), wp_date( $format, $ablauf['ende'] ) );
			} else {
				$farbe = $ablauf['tage'] <= SecretAblauf::warntage() ? '#b32d2e' : '';
				/* translators: 1: Datum, 2: Anzahl Tage */
				$text = sprintf( _n( '%1$s (in %2$d Tag)', '%1$s (in %2$d Tagen)', $ablauf['tage'], 'hbaes-entrasync' ), wp_date( $format, $ablauf['ende'] ), $ablauf['tage'] );
			}
			$quelle = 'graph' === $ablauf['quelle']
				/* translators: %s: Beschreibung des Secrets in Entra ID */
				? sprintf( __( 'aus Entra ID, Secret „%s“', 'hbaes-entrasync' ), '' !== $ablauf['name'] ? $ablauf['name'] : '–' )
				: __( 'von Hand eingetragen', 'hbaes-entrasync' );
			printf(
				'<p><strong%1$s>%2$s</strong> – %3$s</p>',
				'' !== $farbe ? ' style="color:' . esc_attr( $farbe ) . '"' : '',
				esc_html( $text ),
				esc_html( $quelle )
			);
		} else {
			echo '<p>' . esc_html__( 'Unbekannt.', 'hbaes-entrasync' ) . '</p>';
		}

		if ( null !== $stand && '' !== $stand['fehler'] ) {
			echo '<p class="description" style="color:#b32d2e">' . esc_html( $stand['fehler'] ) . '</p>';
		} elseif ( null !== $stand && ! $verwendet ) {
			echo '<p class="description">' . esc_html__( 'Das verwendete Secret wurde in der App-Registrierung nicht gefunden (anderes Secret oder schon gelöscht).', 'hbaes-entrasync' ) . '</p>';
		}

		$weitere = null !== $stand ? array_filter( $stand['secrets'], static fn( array $s ): bool => ! in_array( $s, $verwendet, true ) ) : array();
		if ( $weitere ) {
			echo '<details><summary>' . esc_html(
				/* translators: %d: Anzahl */
				sprintf( _n( '%d weiteres Secret der App', '%d weitere Secrets der App', count( $weitere ), 'hbaes-entrasync' ), count( $weitere ) )
			) . '</summary><ul>';
			foreach ( $weitere as $secret ) {
				printf(
					'<li>%1$s: %2$s</li>',
					esc_html( '' !== $secret['name'] ? $secret['name'] : '–' ),
					esc_html(
						$secret['ende'] <= time()
							/* translators: %s: Datum */
							? sprintf( __( 'abgelaufen am %s', 'hbaes-entrasync' ), wp_date( $format, (int) $secret['ende'] ) )
							/* translators: %s: Datum */
							: sprintf( __( 'läuft ab am %s', 'hbaes-entrasync' ), wp_date( $format, (int) $secret['ende'] ) )
					)
				);
			}
			echo '</ul></details>';
		}

		if ( null !== $stand ) {
			printf(
				'<p class="description">%1$s <a href="%2$s">%3$s</a></p>',
				esc_html(
					/* translators: %s: Datum und Uhrzeit */
					sprintf( __( 'Geprüft: %s.', 'hbaes-entrasync' ), wp_date( $format . ' ' . get_option( 'time_format' ), (int) $stand['zeit'] ) )
				),
				esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::AKTION_SECRET ), self::AKTION_SECRET ) ),
				esc_html__( 'Jetzt prüfen', 'hbaes-entrasync' )
			);
		}
	}

	/**
	 * Tab „Synchronisierung“: Filter, Rollen, Intervall, Optionen und die Buttons.
	 *
	 * @return void
	 */
	private function tab_synchronisierung(): void {
		$werte   = $this->einstellungen->alle();
		$name    = Einstellungen::OPTION;
		$naechst = wp_next_scheduled( Plugin::CRON_HOOK );
		$rollen  = wp_roles()->get_names();
		unset( $rollen['administrator'] );
		$intervalle     = array(
			'aus'        => __( 'Aus (nur manuell)', 'hbaes-entrasync' ),
			'hourly'     => __( 'Stündlich', 'hbaes-entrasync' ),
			'twicedaily' => __( 'Zweimal täglich', 'hbaes-entrasync' ),
			'daily'      => __( 'Täglich', 'hbaes-entrasync' ),
		);
		$muster_hinweis = __( 'Ein Eintrag je Zeile. * oder % steht für beliebig viele Zeichen, Groß-/Kleinschreibung egal.', 'hbaes-entrasync' );
		?>
		<?php if ( ! $this->einstellungen->vollstaendig() ) : ?>
			<div class="notice notice-warning inline"><p>
				<?php esc_html_e( 'Die Zugangsdaten sind unvollständig.', 'hbaes-entrasync' ); ?>
				<a href="<?php echo esc_url( self::url( 'konfiguration' ) ); ?>"><?php esc_html_e( 'Zu Entra ID', 'hbaes-entrasync' ); ?></a>
			</p></div>
		<?php endif; ?>

		<div class="hbaes-entrasync-karte">
		<h2><?php esc_html_e( 'Jetzt ausführen', 'hbaes-entrasync' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::AKTION ); ?>">
			<?php wp_nonce_field( self::AKTION ); ?>
			<button type="submit" class="button button-primary" <?php disabled( ! $this->einstellungen->vollstaendig() ); ?>><?php esc_html_e( 'Jetzt synchronisieren', 'hbaes-entrasync' ); ?></button>
			<button type="submit" class="button" name="probelauf" value="1" <?php disabled( ! $this->einstellungen->vollstaendig() ); ?>><?php esc_html_e( 'Probelauf', 'hbaes-entrasync' ); ?></button>
		</form>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:8px">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::AKTION ); ?>">
			<input type="hidden" name="nur_gruppen" value="1">
			<?php wp_nonce_field( self::AKTION ); ?>
			<?php $gruppen_aus = ! $this->einstellungen->vollstaendig() || ( ! $werte['gruppen_als_rollen'] && ! $this->einstellungen->rollenzuordnung() ); ?>
			<button type="submit" class="button" <?php disabled( $gruppen_aus ); ?>><?php esc_html_e( 'Nur Gruppen abgleichen', 'hbaes-entrasync' ); ?></button>
			<button type="submit" class="button" name="probelauf" value="1" <?php disabled( $gruppen_aus ); ?>><?php esc_html_e( 'Probelauf (nur Gruppen)', 'hbaes-entrasync' ); ?></button>
			<span class="description"><?php esc_html_e( 'Gleicht nur Entra-Rollen, Gruppenmitgliedschaften und die Rollenzuordnung der vorhandenen Benutzer ab.', 'hbaes-entrasync' ); ?></span>
		</form>
		</div>

		<?php $this->formular_beginn( 'synchronisierung' ); ?>
			<div class="hbaes-entrasync-karte">
			<h2><?php esc_html_e( 'Benutzer', 'hbaes-entrasync' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="hbaes-entrasync-gruppe"><?php esc_html_e( 'Gruppen-ID (optional)', 'hbaes-entrasync' ); ?></label></th>
					<td>
						<input type="text" class="regular-text" id="hbaes-entrasync-gruppe" name="<?php echo esc_attr( $name ); ?>[gruppe_id]" value="<?php echo esc_attr( $werte['gruppe_id'] ); ?>">
						<p class="description"><?php esc_html_e( 'Leer = alle Benutzer des Mandanten, sonst nur (auch verschachtelte) Mitglieder dieser Gruppe.', 'hbaes-entrasync' ); ?></p>
					</td>
				</tr>
				<?php
				$this->liste_feld( 'benutzer_whitelist', __( 'Benutzer-Whitelist', 'hbaes-entrasync' ), __( 'Leer = alle. Sonst nur Benutzer, deren UPN, E-Mail oder Anzeigename passt.', 'hbaes-entrasync' ) . ' ' . $muster_hinweis, 'max.mustermann@firma.de' . "\n" . '*@firma.de' );
				$this->liste_feld( 'kontenzuordnung', __( 'Kontenzuordnung', 'hbaes-entrasync' ), __( 'Vorhandene WordPress-Konten fest einem Entra-Konto zuordnen: eine Zeile je Konto „wp-benutzername = UPN, E-Mail oder Objekt-ID“. Hat Vorrang vor der Zuordnung über die E-Mail.', 'hbaes-entrasync' ), 'max = max.mustermann@firma.de' );
				$this->liste_feld( 'benutzer_blacklist', __( 'Benutzer-Blacklist', 'hbaes-entrasync' ), __( 'Passende Benutzer werden ausgeschlossen, auch wenn sie in der Whitelist stehen. Bestehende Konten gelten dann als „fehlend“.', 'hbaes-entrasync' ) . ' ' . $muster_hinweis, '*#EXT#*' . "\n" . 'raum-*' );
				?>
				<tr>
					<th scope="row"><label for="hbaes-entrasync-rolle"><?php esc_html_e( 'Standardrolle', 'hbaes-entrasync' ); ?></label></th>
					<td>
						<select id="hbaes-entrasync-rolle" name="<?php echo esc_attr( $name ); ?>[standardrolle]">
							<?php foreach ( $rollen as $schluessel => $bezeichnung ) : ?>
								<option value="<?php echo esc_attr( $schluessel ); ?>" <?php selected( $werte['standardrolle'], $schluessel ); ?>><?php echo esc_html( translate_user_role( $bezeichnung ) ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'Für neue Benutzer und für verknüpfte Benutzer ohne Rolle aus der Rollenzuordnung. Mit Rollenzuordnung wird sie entzogen, sobald eine zugeordnete Rolle gilt.', 'hbaes-entrasync' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-entrasync-intervall"><?php esc_html_e( 'Automatischer Abgleich', 'hbaes-entrasync' ); ?></label></th>
					<td>
						<select id="hbaes-entrasync-intervall" name="<?php echo esc_attr( $name ); ?>[intervall]">
							<?php foreach ( $intervalle as $schluessel => $bezeichnung ) : ?>
								<option value="<?php echo esc_attr( $schluessel ); ?>" <?php selected( $werte['intervall'], $schluessel ); ?>><?php echo esc_html( $bezeichnung ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description">
							<?php
							echo esc_html(
								$naechst
									? sprintf( /* translators: %s: Datum und Uhrzeit */ __( 'Nächster Lauf: %s', 'hbaes-entrasync' ), self::zeitpunkt( $naechst ) )
									: __( 'Kein Lauf geplant.', 'hbaes-entrasync' )
							);
							?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Optionen', 'hbaes-entrasync' ); ?></th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[benutzer_anlegen]" value="1" <?php checked( $werte['benutzer_anlegen'] ); ?>>
							<?php esc_html_e( 'Neue Benutzer anlegen (aus: nur vorhandene bzw. zugeordnete WordPress-Konten abgleichen)', 'hbaes-entrasync' ); ?></label><br>
						<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[login_zuordnen]" value="1" <?php checked( $werte['login_zuordnen'] ); ?>>
							<?php esc_html_e( 'Vorhandene Konten auch über den Benutzernamen zuordnen (Benutzername = UPN oder Teil vor dem @)', 'hbaes-entrasync' ); ?></label><br>
						<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[fehlende_deaktivieren]" value="1" <?php checked( $werte['fehlende_deaktivieren'] ); ?>>
							<?php esc_html_e( 'Verknüpfte Benutzer deaktivieren, die in Entra ID fehlen oder ausgeschlossen sind (Administratoren ausgenommen)', 'hbaes-entrasync' ); ?></label><br>
						<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[deaktivierte_loeschen]" value="1" <?php checked( $werte['deaktivierte_loeschen'] ); ?>>
							<?php esc_html_e( 'Deaktivierte Benutzer nach Ablauf der Löschfrist löschen, wenn sie keine Beiträge und keine Kommentare haben (bei jedem Abgleich und bei der Deinstallation)', 'hbaes-entrasync' ); ?></label><br>
						<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[bei_login_aktualisieren]" value="1" <?php checked( $werte['bei_login_aktualisieren'] ); ?>>
							<?php esc_html_e( 'Benutzer bei der Anmeldung aus Entra ID aktualisieren', 'hbaes-entrasync' ); ?></label><br>
						<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[profilfoto_uebernehmen]" value="1" <?php checked( $werte['profilfoto_uebernehmen'] ); ?>>
							<?php esc_html_e( 'Profilfoto aus Entra ID als WordPress-Profilbild verwenden', 'hbaes-entrasync' ); ?></label>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-entrasync-loeschfrist"><?php esc_html_e( 'Löschfrist', 'hbaes-entrasync' ); ?></label></th>
					<td>
						<?php
						printf(
							/* translators: %s: Eingabefeld für die Tage */
							esc_html__( 'frühestens %s Tage nach der Deaktivierung', 'hbaes-entrasync' ),
							'<input type="number" class="small-text" min="' . (int) Einstellungen::LOESCHFRIST_MIN . '" max="' . (int) Einstellungen::LOESCHFRIST_MAX . '" id="hbaes-entrasync-loeschfrist" name="' . esc_attr( $name ) . '[loeschfrist_tage]" value="' . (int) $werte['loeschfrist_tage'] . '">' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Alle Teile sind escaped bzw. Ganzzahlen.
						);
						?>
						<p class="description">
							<?php
							$frist_tage = intdiv( $this->synchronisierung->aktuelle_loeschfrist(), DAY_IN_SECONDS );
							echo esc_html(
								(int) $werte['loeschfrist_tage'] === $frist_tage
									? __( 'Gilt für „Deaktivierte Benutzer löschen“. Bis dahin können Benutzer durch Reaktivierung in Entra ID zurückkommen.', 'hbaes-entrasync' )
									: sprintf(
										/* translators: %d: Anzahl Tage */
										__( 'Der Filter hbaes_entrasync_loeschfrist setzt die Frist auf %d Tage.', 'hbaes-entrasync' ),
										$frist_tage
									)
							);
							?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-entrasync-foto-intervall"><?php esc_html_e( 'Profilfotos prüfen', 'hbaes-entrasync' ); ?></label></th>
					<td>
						<?php
						printf(
							/* translators: %s: Eingabefeld für die Stunden */
							esc_html__( 'alle %s Stunden', 'hbaes-entrasync' ),
							'<input type="number" class="small-text" min="0" max="' . (int) Einstellungen::FOTO_INTERVALL_MAX . '" id="hbaes-entrasync-foto-intervall" name="' . esc_attr( $name ) . '[foto_intervall_stunden]" value="' . (int) $werte['foto_intervall_stunden'] . '">' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Alle Teile sind escaped bzw. Ganzzahlen.
						);
						?>
						<p class="description"><?php esc_html_e( '0 = bei jedem Lauf. Spart je Benutzer und Lauf eine Graph-Abfrage, ein neues Foto erscheint dafür erst nach Ablauf des Intervalls.', 'hbaes-entrasync' ); ?></p>
					</td>
				</tr>
			</table>
			</div>

			<div class="hbaes-entrasync-karte">
			<h2><?php esc_html_e( 'Rollenzuordnung', 'hbaes-entrasync' ); ?></h2>
			<?php $this->rollenzuordnung_feld(); ?>
			</div>

			<div class="hbaes-entrasync-karte">
			<h2><?php esc_html_e( 'Gruppen als Rollen', 'hbaes-entrasync' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Gruppen als Rollen', 'hbaes-entrasync' ); ?></th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[gruppen_als_rollen]" value="1" <?php checked( $werte['gruppen_als_rollen'] ); ?>>
							<?php esc_html_e( 'Entra-Gruppen als Rollen „Entra: …“ (ohne Rechte) anlegen und den Mitgliedern zusätzlich zuweisen', 'hbaes-entrasync' ); ?></label>
					</td>
				</tr>
				<?php
				$this->liste_feld( 'gruppen_whitelist', __( 'Gruppen-Whitelist', 'hbaes-entrasync' ), __( 'Leer = alle Gruppen. Sonst nur Gruppen, deren Name oder Objekt-ID passt.', 'hbaes-entrasync' ) . ' ' . $muster_hinweis, 'Redakteure' . "\n" . 'WP-*' );
				$this->liste_feld( 'gruppen_blacklist', __( 'Gruppen-Blacklist', 'hbaes-entrasync' ), __( 'Passende Gruppen werden ausgeschlossen, ihre Entra-Rollen werden entfernt.', 'hbaes-entrasync' ) . ' ' . $muster_hinweis, 'Alle Benutzer' . "\n" . '*Testchannel*' );
				?>
			</table>
			</div>
			<?php submit_button(); ?>
		</form>
		<?php
	}

	/**
	 * Tab „E-Mail“: Versand über Microsoft Graph und Testmail.
	 *
	 * @return void
	 */
	private function tab_mail(): void {
		$werte = $this->einstellungen->alle();
		$name  = Einstellungen::OPTION;
		$schl  = 'hbaes_entrasync_testmail_' . get_current_user_id();
		$notiz = get_transient( $schl );
		$aktiv = $this->mailversand->aktiv();
		$an    = wp_get_current_user()->user_email;
		if ( is_array( $notiz ) ) {
			delete_transient( $schl );
			printf( '<div class="notice %1$s inline"><p>%2$s</p></div>', $notiz['ok'] ? 'notice-success' : 'notice-error', esc_html( (string) $notiz['text'] ) );
		}
		?>
		<p>
			<?php esc_html_e( 'Alle E-Mails von WordPress (wp_mail) werden über Microsoft Graph aus einem Exchange-Online-Postfach gesendet statt über den Server. Benötigt die Anwendungsberechtigung Mail.Send mit Administratorzustimmung.', 'hbaes-entrasync' ); ?>
		</p>
		<p class="description">
			<?php esc_html_e( 'Mail.Send erlaubt der App, als jedes Postfach des Mandanten zu senden. Beschränke das in Exchange Online auf das Absenderpostfach (RBAC for Applications bzw. Application Access Policy).', 'hbaes-entrasync' ); ?>
		</p>
		<p class="description">
			<?php esc_html_e( 'Anhänge über 3 MB (bis 150 MB) gehen als Entwurf mit Upload-Session raus. Dafür braucht die App zusätzlich Mail.ReadWrite, wie Mail.Send per RBAC for Applications nur für dieses Postfach und nicht in Entra ID. Diese Mails liegen immer in „Gesendete Elemente“.', 'hbaes-entrasync' ); ?>
		</p>
		<?php $this->formular_beginn( 'mail' ); ?>
			<div class="hbaes-entrasync-karte">
			<h2><?php esc_html_e( 'Versand über Microsoft Graph', 'hbaes-entrasync' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Versand über Graph', 'hbaes-entrasync' ); ?></th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[mail_aktiv]" value="1" <?php checked( $werte['mail_aktiv'] ); ?>>
							<?php esc_html_e( 'E-Mails über Microsoft Graph senden', 'hbaes-entrasync' ); ?></label>
						<p class="description"><?php esc_html_e( 'Scheitert der Versand, gibt es keinen Rückfall auf den Server. Jede Mail steht im Mail-Protokoll.', 'hbaes-entrasync' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-entrasync-mail-absender"><?php esc_html_e( 'Absenderpostfach', 'hbaes-entrasync' ); ?></label></th>
					<td>
						<input type="email" class="regular-text" id="hbaes-entrasync-mail-absender" name="<?php echo esc_attr( $name ); ?>[mail_absender]" value="<?php echo esc_attr( $werte['mail_absender'] ); ?>" placeholder="noreply@firma.de">
						<p class="description"><?php esc_html_e( 'Postfach oder freigegebenes Postfach in Exchange Online. Absender ist immer diese Adresse, eine abweichende Absenderadresse (z. B. aus einem Kontaktformular) wird zur Antwortadresse.', 'hbaes-entrasync' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Gesendete Elemente', 'hbaes-entrasync' ); ?></th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[mail_gesendete_speichern]" value="1" <?php checked( $werte['mail_gesendete_speichern'] ); ?>>
							<?php esc_html_e( 'Gesendete E-Mails im Ordner „Gesendete Elemente“ des Postfachs ablegen', 'hbaes-entrasync' ); ?></label>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-entrasync-mail-immer-cc"><?php esc_html_e( 'Immer CC', 'hbaes-entrasync' ); ?></label></th>
					<td>
						<input type="text" class="large-text" id="hbaes-entrasync-mail-immer-cc" name="<?php echo esc_attr( $name ); ?>[mail_immer_cc]" value="<?php echo esc_attr( implode( ', ', (array) $werte['mail_immer_cc'] ) ); ?>" placeholder="archiv@firma.de">
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-entrasync-mail-immer-bcc"><?php esc_html_e( 'Immer BCC', 'hbaes-entrasync' ); ?></label></th>
					<td>
						<input type="text" class="large-text" id="hbaes-entrasync-mail-immer-bcc" name="<?php echo esc_attr( $name ); ?>[mail_immer_bcc]" value="<?php echo esc_attr( implode( ', ', (array) $werte['mail_immer_bcc'] ) ); ?>">
						<p class="description">
							<?php
							printf(
								/* translators: %d: Höchstzahl Adressen */
								esc_html__( 'Diese Adressen bekommen jede Mail über Graph zusätzlich als Kopie bzw. Blindkopie, auch die Testmail. Mehrere Adressen mit Komma trennen, höchstens %d je Feld. Ist eine Adresse schon Empfänger der Mail, wird sie nicht doppelt eingetragen.', 'hbaes-entrasync' ),
								(int) Einstellungen::MAX_IMMER_ADRESSEN
							);
							?>
						</p>
					</td>
				</tr>
			</table>
			</div>

			<div class="hbaes-entrasync-karte">
			<h2><?php esc_html_e( 'Wiederholung und Ausweichweg', 'hbaes-entrasync' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Automatisch wiederholen', 'hbaes-entrasync' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[mail_wiederholen]" value="1" <?php checked( ! empty( $werte['mail_wiederholen'] ) ); ?>>
							<?php esc_html_e( 'Bei vorübergehenden Fehlern von Graph (Drosselung, Serverfehler, Verbindung) erneut senden', 'hbaes-entrasync' ); ?>
						</label>
						<p>
							<label for="hbaes-entrasync-wiederholungen"><?php esc_html_e( 'Bis zu', 'hbaes-entrasync' ); ?></label>
							<input type="number" class="small-text" id="hbaes-entrasync-wiederholungen" name="<?php echo esc_attr( $name ); ?>[mail_wiederholungen]" min="1" max="<?php echo esc_attr( (string) Einstellungen::MAX_WIEDERHOLUNGEN ); ?>" value="<?php echo esc_attr( (string) $werte['mail_wiederholungen'] ); ?>">
							<label for="hbaes-entrasync-wiederholen-minuten"><?php esc_html_e( 'Versuche im Abstand von', 'hbaes-entrasync' ); ?></label>
							<input type="number" class="small-text" id="hbaes-entrasync-wiederholen-minuten" name="<?php echo esc_attr( $name ); ?>[mail_wiederholen_minuten]" min="1" max="60" value="<?php echo esc_attr( (string) $werte['mail_wiederholen_minuten'] ); ?>">
							<?php esc_html_e( 'Minuten', 'hbaes-entrasync' ); ?>
						</p>
						<p class="description"><?php esc_html_e( 'Dauerhafte Fehler (z. B. fehlende Berechtigung, ungültige Adresse) werden nicht wiederholt. wp_mail() meldet die Mail trotzdem als gescheitert, sie steht bis zur Zustellung im Tab „Nicht zugestellt“.', 'hbaes-entrasync' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'SMTP als Ausweichweg', 'hbaes-entrasync' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[smtp_aktiv]" value="1" <?php checked( ! empty( $werte['smtp_aktiv'] ) ); ?>>
							<?php esc_html_e( 'Mails per SMTP senden, wenn Graph sie auch nach allen Wiederholungen nicht zustellen kann', 'hbaes-entrasync' ); ?>
						</label>
						<p class="description"><?php esc_html_e( 'Bei dauerhaften Fehlern (z. B. abgelaufenes Client-Secret) sofort, sonst nach dem letzten Versuch.', 'hbaes-entrasync' ); ?></p>
						<p>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[smtp_sofort]" value="1" <?php checked( ! empty( $werte['smtp_sofort'] ) ); ?>>
								<?php esc_html_e( 'SMTP auch bei vorübergehenden Fehlern sofort verwenden', 'hbaes-entrasync' ); ?></label>
						</p>
						<p class="description"><?php esc_html_e( 'Die Mail kommt dann ohne Wartezeit an und wp_mail() meldet Erfolg (z. B. beim Passwort-Reset). Scheitert auch SMTP, folgen die automatischen Wiederholungen über Graph.', 'hbaes-entrasync' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-entrasync-smtp-host"><?php esc_html_e( 'SMTP-Server', 'hbaes-entrasync' ); ?></label></th>
					<td>
						<input type="text" class="regular-text" id="hbaes-entrasync-smtp-host" name="<?php echo esc_attr( $name ); ?>[smtp_host]" value="<?php echo esc_attr( (string) $werte['smtp_host'] ); ?>" placeholder="smtp.example.com">
						<label for="hbaes-entrasync-smtp-port"><?php esc_html_e( 'Port', 'hbaes-entrasync' ); ?></label>
						<input type="number" class="small-text" id="hbaes-entrasync-smtp-port" name="<?php echo esc_attr( $name ); ?>[smtp_port]" min="1" max="65535" value="<?php echo esc_attr( (string) $werte['smtp_port'] ); ?>">
						<label for="hbaes-entrasync-smtp-verschluesselung"><?php esc_html_e( 'Verschlüsselung', 'hbaes-entrasync' ); ?></label>
						<select id="hbaes-entrasync-smtp-verschluesselung" name="<?php echo esc_attr( $name ); ?>[smtp_verschluesselung]">
							<?php
							foreach ( array(
								'tls'   => __( 'STARTTLS (587)', 'hbaes-entrasync' ),
								'ssl'   => __( 'SSL/TLS (465)', 'hbaes-entrasync' ),
								'keine' => __( 'Keine', 'hbaes-entrasync' ),
							) as $wert => $text ) {
								printf( '<option value="%1$s" %2$s>%3$s</option>', esc_attr( $wert ), selected( $werte['smtp_verschluesselung'], $wert, false ), esc_html( $text ) );
							}
							?>
						</select>
						<p>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[smtp_alle_zertifikate]" value="1" <?php checked( $werte['smtp_alle_zertifikate'] ); ?>>
								<?php esc_html_e( 'Alle Zertifikate akzeptieren', 'hbaes-entrasync' ); ?></label>
						</p>
						<p class="description"><?php esc_html_e( 'Nur wenn das Zertifikat des Servers selbstsigniert ist oder nicht zum eingetragenen Namen passt. Die Verbindung bleibt verschlüsselt, der Server wird aber nicht mehr geprüft. Besser: den Namen aus dem Zertifikat als Server eintragen.', 'hbaes-entrasync' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-entrasync-smtp-benutzer"><?php esc_html_e( 'SMTP-Anmeldung', 'hbaes-entrasync' ); ?></label></th>
					<td>
						<input type="text" class="regular-text" id="hbaes-entrasync-smtp-benutzer" name="<?php echo esc_attr( $name ); ?>[smtp_benutzer]" value="<?php echo esc_attr( (string) $werte['smtp_benutzer'] ); ?>" autocomplete="off" placeholder="<?php esc_attr_e( 'Benutzername (leer = ohne Anmeldung)', 'hbaes-entrasync' ); ?>">
						<?php if ( SmtpVersand::passwort_aus_konstante() ) : ?>
							<p class="description"><?php echo esc_html( sprintf( /* translators: %s: Name der Konstante */ __( 'Das Passwort kommt aus %s in wp-config.php.', 'hbaes-entrasync' ), SmtpVersand::KONSTANTE ) ); ?></p>
						<?php else : ?>
							<p>
								<label for="hbaes-entrasync-smtp-passwort" class="screen-reader-text"><?php esc_html_e( 'SMTP-Passwort', 'hbaes-entrasync' ); ?></label>
								<input type="password" class="regular-text" id="hbaes-entrasync-smtp-passwort" name="<?php echo esc_attr( $name ); ?>[smtp_passwort]" value="" autocomplete="new-password" placeholder="<?php echo esc_attr( '' !== (string) $werte['smtp_passwort'] ? __( 'gespeichert, leer lassen zum Behalten', 'hbaes-entrasync' ) : __( 'Passwort', 'hbaes-entrasync' ) ); ?>">
								<?php if ( '' !== (string) $werte['smtp_passwort'] ) : ?>
									<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[smtp_passwort_loeschen]" value="1"> <?php esc_html_e( 'Passwort löschen', 'hbaes-entrasync' ); ?></label>
								<?php endif; ?>
							</p>
							<p class="description"><?php echo esc_html( sprintf( /* translators: %s: Name der Konstante */ __( 'Wird verschlüsselt gespeichert und nie angezeigt. Alternativ in wp-config.php: %s.', 'hbaes-entrasync' ), SmtpVersand::KONSTANTE ) ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-entrasync-smtp-absender"><?php esc_html_e( 'SMTP-Absender', 'hbaes-entrasync' ); ?></label></th>
					<td>
						<input type="email" class="regular-text" id="hbaes-entrasync-smtp-absender" name="<?php echo esc_attr( $name ); ?>[smtp_absender]" value="<?php echo esc_attr( (string) $werte['smtp_absender'] ); ?>" placeholder="<?php echo esc_attr( (string) $werte['mail_absender'] ); ?>">
						<p class="description"><?php esc_html_e( 'Leer = Absenderpostfach von Graph. Der SMTP-Server muss diese Adresse als Absender erlauben.', 'hbaes-entrasync' ); ?></p>
					</td>
				</tr>
			</table>
			</div>

			<div class="hbaes-entrasync-karte">
			<h2><?php esc_html_e( 'Zusammenfassung per E-Mail', 'hbaes-entrasync' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="hbaes-entrasync-bericht-intervall"><?php esc_html_e( 'Zusammenfassung', 'hbaes-entrasync' ); ?></label></th>
					<td>
						<select id="hbaes-entrasync-bericht-intervall" name="<?php echo esc_attr( $name ); ?>[bericht_intervall]">
							<?php
							$intervalle = array(
								'aus'          => __( 'Aus', 'hbaes-entrasync' ),
								'taeglich'     => __( 'Täglich', 'hbaes-entrasync' ),
								'woechentlich' => __( 'Wöchentlich (montags)', 'hbaes-entrasync' ),
							);
							foreach ( $intervalle as $wert => $text ) {
								printf( '<option value="%1$s" %2$s>%3$s</option>', esc_attr( $wert ), selected( $werte['bericht_intervall'], $wert, false ), esc_html( $text ) );
							}
							?>
						</select>
						<label for="hbaes-entrasync-bericht-stunde"><?php esc_html_e( 'um', 'hbaes-entrasync' ); ?></label>
						<select id="hbaes-entrasync-bericht-stunde" name="<?php echo esc_attr( $name ); ?>[bericht_stunde]">
							<?php
							for ( $stunde = 0; $stunde < 24; $stunde++ ) {
								printf( '<option value="%1$d" %2$s>%3$s</option>', (int) $stunde, selected( (int) $werte['bericht_stunde'], $stunde, false ), esc_html( sprintf( '%02d:00', $stunde ) ) );
							}
							?>
						</select>
						<p class="description">
							<?php esc_html_e( 'Abgleiche (Läufe, Änderungen, Fehler), angelegte, deaktivierte, reaktivierte und gelöschte Benutzer, gesendete und gescheiterte Mails sowie der Ablauf des Client-Secrets. Gesendet wird nur, wenn im Zeitraum etwas passiert ist. Uhrzeit in der Zeitzone der Website.', 'hbaes-entrasync' ); ?>
						</p>
						<p>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[bericht_nur_fehler]" value="1" <?php checked( ! empty( $werte['bericht_nur_fehler'] ) ); ?>>
								<?php esc_html_e( 'Nur bei Problemen senden (Abgleich mit Fehler, gescheiterte Mail, Client-Secret läuft bald ab)', 'hbaes-entrasync' ); ?>
							</label>
						</p>
						<?php
						$naechste = wp_next_scheduled( Bericht::HOOK );
						if ( $naechste ) {
							/* translators: %s: Datum und Uhrzeit */
							echo '<p class="description">' . esc_html( sprintf( __( 'Nächste Zusammenfassung: %s', 'hbaes-entrasync' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $naechste ) ) ) . '</p>';
						}
						?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-entrasync-bericht-an"><?php esc_html_e( 'Zusammenfassung an', 'hbaes-entrasync' ); ?></label></th>
					<td>
						<input type="text" class="large-text" id="hbaes-entrasync-bericht-an" name="<?php echo esc_attr( $name ); ?>[bericht_an]" value="<?php echo esc_attr( implode( ', ', (array) $werte['bericht_an'] ) ); ?>" placeholder="<?php echo esc_attr( (string) get_option( 'admin_email' ) ); ?>">
						<p class="description"><?php esc_html_e( 'Mehrere Adressen mit Komma trennen. Leer = Administrator-Adresse der Website.', 'hbaes-entrasync' ); ?></p>
					</td>
				</tr>
			</table>
			</div>
			<?php submit_button(); ?>
		</form>

		<div class="hbaes-entrasync-karte">
		<h2><?php esc_html_e( 'Testmail', 'hbaes-entrasync' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::AKTION_TESTMAIL ); ?>">
			<?php wp_nonce_field( self::AKTION_TESTMAIL ); ?>
			<label for="hbaes-entrasync-testmail" class="screen-reader-text"><?php esc_html_e( 'Empfänger', 'hbaes-entrasync' ); ?></label>
			<input type="email" class="regular-text" id="hbaes-entrasync-testmail" name="empfaenger" value="<?php echo esc_attr( $an ); ?>" required>
			<button type="submit" class="button" <?php disabled( ! $aktiv ); ?>><?php esc_html_e( 'Testmail senden', 'hbaes-entrasync' ); ?></button>
			<?php if ( ! $aktiv ) : ?>
				<p class="description"><?php esc_html_e( 'Erst den Versand einschalten, ein Absenderpostfach eintragen und speichern.', 'hbaes-entrasync' ); ?></p>
			<?php endif; ?>
		</form>
		<?php $smtp_aktiv = Plugin::instanz()->smtp->aktiv(); ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:12px">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::AKTION_SMTP_TESTMAIL ); ?>">
			<?php wp_nonce_field( self::AKTION_SMTP_TESTMAIL ); ?>
			<label for="hbaes-entrasync-smtp-testmail" class="screen-reader-text"><?php esc_html_e( 'Empfänger', 'hbaes-entrasync' ); ?></label>
			<input type="email" class="regular-text" id="hbaes-entrasync-smtp-testmail" name="empfaenger" value="<?php echo esc_attr( $an ); ?>" required>
			<button type="submit" class="button" <?php disabled( ! $smtp_aktiv ); ?>><?php esc_html_e( 'SMTP-Testmail senden', 'hbaes-entrasync' ); ?></button>
			<p class="description">
				<?php
				$smtp_aktiv
					? esc_html_e( 'Sendet direkt über den SMTP-Ausweichweg, ohne Graph. Zum Prüfen von Server, Anmeldung und Absender.', 'hbaes-entrasync' )
					: esc_html_e( 'Erst SMTP als Ausweichweg einschalten, Server und Absender eintragen und speichern.', 'hbaes-entrasync' );
				?>
			</p>
		</form>
		</div>
		<?php
	}

	/**
	 * Tabelle der Rollenzuordnung: je Zeile Entra-Gruppe (Objekt-ID mit Vorschlägen aus den bekannten Gruppen) und Rolle.
	 *
	 * @return void
	 */
	private function rollenzuordnung_feld(): void {
		$name    = Einstellungen::OPTION . '[rollenzuordnung]';
		$gruppen = $this->bekannte_gruppen();
		$rollen  = array();
		foreach ( wp_roles()->get_names() as $slug => $bezeichnung ) {
			if ( Einstellungen::zuordenbare_rolle( (string) $slug ) ) {
				$rollen[ (string) $slug ] = translate_user_role( $bezeichnung );
			}
		}
		$zeilen   = (array) $this->einstellungen->wert( 'rollenzuordnung' );
		$zeilen[] = array(
			'gruppe' => '',
			'rolle'  => '',
		);

		$zeile = static function ( string $index, string $gruppe, string $rolle ) use ( $name, $gruppen, $rollen ): string {
			$feld = $name . '[' . $index . ']';
			$html = '<tr><td><input type="text" class="regular-text code" list="hbaes-entrasync-gruppen" aria-label="' . esc_attr__( 'Entra-Gruppe (Objekt-ID)', 'hbaes-entrasync' ) . '"'
				. ' name="' . esc_attr( $feld . '[gruppe]' ) . '" value="' . esc_attr( $gruppe ) . '" placeholder="00000000-0000-0000-0000-000000000000">';
			if ( '' !== $gruppe ) {
				$html .= '<br><span class="description">' . esc_html( $gruppen[ $gruppe ] ?? __( '(Gruppe nicht in der Liste)', 'hbaes-entrasync' ) ) . '</span>';
			}
			$html .= '</td><td><select name="' . esc_attr( $feld . '[rolle]' ) . '" aria-label="' . esc_attr__( 'WordPress-Rolle', 'hbaes-entrasync' ) . '">';
			$html .= '<option value="">' . esc_html__( '– Rolle wählen –', 'hbaes-entrasync' ) . '</option>';
			foreach ( $rollen as $slug => $bezeichnung ) {
				$html .= '<option value="' . esc_attr( $slug ) . '"' . selected( $rolle, $slug, false ) . '>' . esc_html( $bezeichnung ) . '</option>';
			}
			$html .= '</select></td><td><button type="button" class="button-link button-link-delete hbaes-entrasync-zeile-entfernen">' . esc_html__( 'Entfernen', 'hbaes-entrasync' ) . '</button></td></tr>';
			return $html;
		};
		?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Entra-Gruppe → WordPress-Rolle', 'hbaes-entrasync' ); ?></th>
				<td>
					<table class="widefat striped" id="hbaes-entrasync-rollenzuordnung" style="max-width:820px">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Entra-Gruppe', 'hbaes-entrasync' ); ?></th>
								<th><?php esc_html_e( 'WordPress-Rolle', 'hbaes-entrasync' ); ?></th>
								<th><span class="screen-reader-text"><?php esc_html_e( 'Aktion', 'hbaes-entrasync' ); ?></span></th>
							</tr>
						</thead>
						<tbody>
							<?php
							foreach ( array_values( $zeilen ) as $i => $eintrag ) {
								echo $zeile( (string) $i, (string) ( $eintrag['gruppe'] ?? '' ), (string) ( $eintrag['rolle'] ?? '' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- In $zeile escaped.
							}
							?>
						</tbody>
					</table>
					<template id="hbaes-entrasync-zeile-vorlage"><?php echo $zeile( '__INDEX__', '', '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- In $zeile escaped. ?></template>
					<datalist id="hbaes-entrasync-gruppen">
						<?php foreach ( $gruppen as $id => $gruppenname ) : ?>
							<option value="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $gruppenname ); ?></option>
						<?php endforeach; ?>
					</datalist>
					<p><button type="button" class="button" id="hbaes-entrasync-zeile-neu"><?php esc_html_e( 'Zeile hinzufügen', 'hbaes-entrasync' ); ?></button></p>
					<p class="description">
						<?php esc_html_e( 'Mitglieder einer Gruppe (auch über verschachtelte Gruppen) bekommen die zugeordnete Rolle, beim Austritt wird sie entzogen. Wer keine zugeordnete Rolle hat, bekommt die Standardrolle. Von Hand vergebene andere Rollen, Entra-Rollen und Administratoren bleiben unverändert. Vor dem ersten Abgleich einen Probelauf machen.', 'hbaes-entrasync' ); ?>
					</p>
					<?php if ( ! $gruppen ) : ?>
						<p class="description"><?php esc_html_e( 'Die Gruppenliste aus Entra ID ist nicht verfügbar. Die Objekt-ID steht in Entra ID in der Übersicht der Gruppe.', 'hbaes-entrasync' ); ?></p>
					<?php endif; ?>
				</td>
			</tr>
		</table>
		<?php
		wp_print_inline_script_tag(
			"document.addEventListener( 'click', function ( e ) {
				var t = e.target;
				if ( 'hbaes-entrasync-zeile-neu' === t.id ) {
					var html = document.getElementById( 'hbaes-entrasync-zeile-vorlage' ).innerHTML.replace( /__INDEX__/g, 'n' + Date.now() );
					document.querySelector( '#hbaes-entrasync-rollenzuordnung tbody' ).insertAdjacentHTML( 'beforeend', html );
				} else if ( t.classList && t.classList.contains( 'hbaes-entrasync-zeile-entfernen' ) ) {
					t.closest( 'tr' ).remove();
				}
			} );"
		);
	}

	/**
	 * Bekannte Entra-Gruppen für die Rollenzuordnung: aus Graph (eine Stunde zwischengespeichert), sonst aus den
	 * vorhandenen Entra-Rollen (Objekt-ID aus dem Slug).
	 *
	 * @return array<string, string> Objekt-ID (klein) => Gruppenname, nach Namen sortiert.
	 */
	private function bekannte_gruppen(): array {
		$gruppen = get_transient( self::TRANSIENT_GRUPPEN );
		if ( ! is_array( $gruppen ) ) {
			$gruppen = array();
			if ( $this->einstellungen->vollstaendig() ) {
				try {
					foreach ( $this->graph->gruppen_abrufen() as $gruppe ) {
						$gruppen[ strtolower( $gruppe['objekt_id'] ) ] = '' !== $gruppe['name'] ? $gruppe['name'] : $gruppe['objekt_id'];
					}
				} catch ( GraphFehler ) {
					$gruppen = array();
				}
			}
			// Fehler nur kurz merken, damit die Seite nicht bei jedem Aufruf auf Graph wartet.
			set_transient( self::TRANSIENT_GRUPPEN, $gruppen, $gruppen ? HOUR_IN_SECONDS : 5 * MINUTE_IN_SECONDS );
		}
		if ( ! $gruppen ) {
			foreach ( wp_roles()->get_names() as $slug => $bezeichnung ) {
				$hex = substr( (string) $slug, strlen( Gruppen::ROLLEN_PRAEFIX ) );
				if ( str_starts_with( (string) $slug, Gruppen::ROLLEN_PRAEFIX ) && preg_match( '/^[0-9a-f]{32}$/', $hex ) ) {
					$id             = implode( '-', array( substr( $hex, 0, 8 ), substr( $hex, 8, 4 ), substr( $hex, 12, 4 ), substr( $hex, 16, 4 ), substr( $hex, 20 ) ) );
					$gruppen[ $id ] = (string) preg_replace( '/^' . preg_quote( Gruppen::NAMEN_PRAEFIX, '/' ) . '/', '', (string) $bezeichnung );
				}
			}
		}
		natcasesort( $gruppen );
		return $gruppen;
	}

	/**
	 * Zeile mit einem Textfeld für eine White-/Blacklist.
	 *
	 * @param string $schluessel   Einstellung.
	 * @param string $bezeichnung  Beschriftung.
	 * @param string $beschreibung Hilfetext.
	 * @param string $beispiel     Platzhalter.
	 * @return void
	 */
	private function liste_feld( string $schluessel, string $bezeichnung, string $beschreibung, string $beispiel ): void {
		$id = 'hbaes-entrasync-' . str_replace( '_', '-', $schluessel );
		?>
		<tr>
			<th scope="row"><label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $bezeichnung ); ?></label></th>
			<td>
				<textarea class="large-text code" rows="4" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( Einstellungen::OPTION . '[' . $schluessel . ']' ); ?>"
					placeholder="<?php echo esc_attr( $beispiel ); ?>"><?php echo esc_textarea( implode( "\n", (array) $this->einstellungen->wert( $schluessel ) ) ); ?></textarea>
				<p class="description"><?php echo esc_html( $beschreibung ); ?></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Tab „Protokoll“.
	 *
	 * @return void
	 */
	private function tab_protokoll(): void {
		$naechst = wp_next_scheduled( Plugin::AUFRAEUMEN_HOOK );
		?>
		<p>
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: Anzahl Monate, 2: Datum und Uhrzeit */
					__( 'Einträge werden nach %1$d Monaten automatisch gelöscht. Nächstes Aufräumen: %2$s', 'hbaes-entrasync' ),
					Protokoll::AUFBEWAHRUNG_MONATE,
					$naechst ? self::zeitpunkt( $naechst ) : __( 'nicht geplant', 'hbaes-entrasync' )
				)
			);
			?>
		</p>
		<?php
		$this->protokoll_anzeigen();
	}

	/**
	 * Tab „Mail-Protokoll“: die letzten 50 Mails (Empfänger, Betreff, Anhänge, Verfahren, Fehler, kein Inhalt).
	 *
	 * @return void
	 */
	private function tab_mailprotokoll(): void {
		echo '<p>' . esc_html(
			sprintf(
				/* translators: %d: Anzahl Monate */
				__( 'Jede über Microsoft Graph gesendete oder gescheiterte Mail, ohne Inhalt (nur nicht zugestellte Mails bleiben 30 Tage verschlüsselt gespeichert, Tab „Nicht zugestellt“). Einträge werden nach %d Monaten automatisch gelöscht.', 'hbaes-entrasync' ),
				Protokoll::AUFBEWAHRUNG_MONATE
			)
		) . '</p>';
		$zeilen = $this->mailprotokoll->letzte( 50 );
		if ( ! $zeilen ) {
			echo '<p>' . esc_html__( 'Noch keine Einträge.', 'hbaes-entrasync' ) . '</p>';
			return;
		}
		?>
		<table class="widefat striped">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Zeitpunkt', 'hbaes-entrasync' ); ?></th>
					<th><?php esc_html_e( 'Status', 'hbaes-entrasync' ); ?></th>
					<th><?php esc_html_e( 'Empfänger', 'hbaes-entrasync' ); ?></th>
					<th><?php esc_html_e( 'Betreff', 'hbaes-entrasync' ); ?></th>
					<th><?php esc_html_e( 'Anhänge', 'hbaes-entrasync' ); ?></th>
					<th><?php esc_html_e( 'Verfahren', 'hbaes-entrasync' ); ?></th>
					<th><?php esc_html_e( 'Dauer', 'hbaes-entrasync' ); ?></th>
					<th><?php esc_html_e( 'Meldung', 'hbaes-entrasync' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $zeilen as $zeile ) : ?>
					<tr>
						<td class="hbaes-entrasync-zeit"><?php echo esc_html( self::zeitpunkt_utc( (string) $zeile->zeitpunkt ) ); ?></td>
						<td><?php echo esc_html( $zeile->status . ( 'test' === $zeile->ausloeser ? ' ' . __( '(Testmail)', 'hbaes-entrasync' ) : '' ) . ( Mailversand::AUSLOESER_ERNEUT === $zeile->ausloeser ? ' ' . __( '(erneut gesendet)', 'hbaes-entrasync' ) : '' ) ); ?>
							<?php if ( ! empty( $zeile->gespeichert ) ) : ?>
								<br><a href="<?php echo esc_url( self::url( 'nichtzugestellt' ) ); ?>"><?php esc_html_e( 'Ansehen / erneut senden', 'hbaes-entrasync' ); ?></a>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( (string) $zeile->empfaenger ); ?></td>
						<td><?php echo esc_html( (string) $zeile->betreff ); ?></td>
						<td><?php echo (int) $zeile->anhaenge ? esc_html( (int) $zeile->anhaenge . ' (' . size_format( (int) $zeile->groesse ) . ')' ) : '0'; ?></td>
						<td><?php echo esc_html( (string) $zeile->verfahren ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (int) $zeile->dauer_ms ) . ' ms' ); ?></td>
						<td><?php echo nl2br( esc_html( (string) $zeile->meldung ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Kacheln für die Statusübersicht: Verbindung, Client-Secret, letzter Abgleich, E-Mail, nicht zugestellte Mails.
	 * Liest nur gespeicherte Stände (keine Anfrage an Graph).
	 *
	 * @return array<int, array{titel: string, wert: string, zusatz: string, stufe: string, tab: string}>
	 */
	public function status_kacheln(): array {
		$werte   = $this->einstellungen->alle();
		$kacheln = array();

		$voll      = $this->einstellungen->vollstaendig();
		$kacheln[] = array(
			'titel'  => __( 'Verbindung', 'hbaes-entrasync' ),
			'wert'   => $voll ? __( 'Eingerichtet', 'hbaes-entrasync' ) : __( 'Zugangsdaten fehlen', 'hbaes-entrasync' ),
			'zusatz' => $werte['sso_aktiv'] ? __( 'Anmeldung mit Microsoft an', 'hbaes-entrasync' ) : __( 'Anmeldung mit Microsoft aus', 'hbaes-entrasync' ),
			'stufe'  => $voll ? 'ok' : 'fehler',
			'tab'    => 'konfiguration',
		);

		$secret = $voll ? $this->secretablauf->ablauf( false ) : null;
		if ( null === $secret ) {
			$wert = __( 'Ablauf unbekannt', 'hbaes-entrasync' );
		} elseif ( $secret['tage'] < 0 ) {
			$wert = __( 'Abgelaufen', 'hbaes-entrasync' );
		} else {
			/* translators: %d: Anzahl Tage */
			$wert = sprintf( _n( 'Noch %d Tag', 'Noch %d Tage', (int) $secret['tage'], 'hbaes-entrasync' ), (int) $secret['tage'] );
		}
		$kacheln[] = array(
			'titel'  => __( 'Client-Secret', 'hbaes-entrasync' ),
			'wert'   => $wert,
			'zusatz' => null === $secret ? '' : wp_date( (string) get_option( 'date_format' ), (int) $secret['ende'] ),
			'stufe'  => null === $secret ? 'neutral' : ( $secret['tage'] < 0 ? 'fehler' : ( $secret['tage'] <= SecretAblauf::warntage() ? 'warnung' : 'ok' ) ),
			'tab'    => 'konfiguration',
		);

		$letzter = $this->protokoll->letzte( 1 )[0] ?? null;
		$naechst = wp_next_scheduled( Plugin::CRON_HOOK );
		$wert    = __( 'Noch keiner', 'hbaes-entrasync' );
		$zusatz  = __( 'Kein Intervall eingestellt', 'hbaes-entrasync' );
		if ( null !== $letzter ) {
			/* translators: %s: Zeitspanne, z. B. „5 Minuten“ */
			$wert = sprintf( __( 'vor %s', 'hbaes-entrasync' ), human_time_diff( (int) strtotime( $letzter->zeitpunkt . ' UTC' ) ) ) . ' · ' . self::status_text( (string) $letzter->status );
		}
		if ( $naechst ) {
			/* translators: %s: Datum und Uhrzeit */
			$zusatz = sprintf( __( 'Nächster: %s', 'hbaes-entrasync' ), self::zeitpunkt_kurz( $naechst ) );
		}
		$kacheln[] = array(
			'titel'  => __( 'Letzter Abgleich', 'hbaes-entrasync' ),
			'wert'   => $wert,
			'zusatz' => $zusatz,
			'stufe'  => null === $letzter ? 'neutral' : ( array(
				'erfolg' => 'ok',
				'fehler' => 'fehler',
			)[ $letzter->status ] ?? 'warnung' ),
			'tab'    => 'protokoll',
		);

		$aktiv     = $this->mailversand->aktiv();
		$smtp      = Plugin::instanz()->smtp->aktiv();
		$kacheln[] = array(
			'titel'  => __( 'E-Mail', 'hbaes-entrasync' ),
			'wert'   => $aktiv ? __( 'Über Microsoft Graph', 'hbaes-entrasync' ) : __( 'Server (WordPress)', 'hbaes-entrasync' ),
			'zusatz' => $aktiv
				? implode(
					' · ',
					array_filter(
						array(
							$werte['mail_wiederholen'] ? __( 'Wiederholung an', 'hbaes-entrasync' ) : '',
							$smtp ? __( 'SMTP-Ausweichweg', 'hbaes-entrasync' ) : '',
						)
					)
				)
				: '',
			'stufe'  => $aktiv ? 'ok' : 'neutral',
			'tab'    => 'mail',
		);

		$offen = $this->mailprotokoll->anzahl_nicht_zugestellt();
		$wert  = __( 'Keine', 'hbaes-entrasync' );
		if ( $offen > 0 ) {
			/* translators: %d: Anzahl Mails */
			$wert = sprintf( _n( '%d Mail', '%d Mails', $offen, 'hbaes-entrasync' ), $offen );
		}
		$kacheln[] = array(
			'titel'  => __( 'Nicht zugestellt', 'hbaes-entrasync' ),
			'wert'   => $wert,
			'zusatz' => $offen > 0 ? __( 'Ansehen und erneut senden', 'hbaes-entrasync' ) : '',
			'stufe'  => 0 === $offen ? 'ok' : 'warnung',
			'tab'    => 'nichtzugestellt',
		);
		return $kacheln;
	}

	/**
	 * Lesbarer Status eines Abgleichs.
	 *
	 * @param string $status erfolg, teilweise, fehler, uebersprungen.
	 * @return string
	 */
	private static function status_text( string $status ): string {
		return array(
			'erfolg'        => __( 'erfolgreich', 'hbaes-entrasync' ),
			'teilweise'     => __( 'teilweise', 'hbaes-entrasync' ),
			'fehler'        => __( 'Fehler', 'hbaes-entrasync' ),
			'uebersprungen' => __( 'übersprungen', 'hbaes-entrasync' ),
		)[ $status ] ?? $status;
	}

	/**
	 * Statusübersicht über den Tabs.
	 *
	 * @return void
	 */
	private function status_anzeigen(): void {
		$stufen = array(
			'ok'      => __( 'In Ordnung', 'hbaes-entrasync' ),
			'warnung' => __( 'Achtung', 'hbaes-entrasync' ),
			'fehler'  => __( 'Problem', 'hbaes-entrasync' ),
			'neutral' => __( 'Hinweis', 'hbaes-entrasync' ),
		);
		echo '<ul class="hbaes-entrasync-status" aria-label="' . esc_attr__( 'Status', 'hbaes-entrasync' ) . '">';
		foreach ( $this->status_kacheln() as $kachel ) {
			printf(
				'<li class="hbaes-entrasync-status-%1$s"><a href="%2$s"><span class="hbaes-entrasync-status-titel">%3$s</span><span class="screen-reader-text">%4$s: </span><strong>%5$s</strong><span class="hbaes-entrasync-status-zusatz">%6$s</span></a></li>',
				esc_attr( $kachel['stufe'] ),
				esc_url( self::url( $kachel['tab'] ) ),
				esc_html( $kachel['titel'] ),
				esc_html( $stufen[ $kachel['stufe'] ] ?? '' ),
				esc_html( $kachel['wert'] ),
				esc_html( $kachel['zusatz'] )
			);
		}
		echo '</ul>';
	}

	/**
	 * Hinweis mit dem Ergebnis des letzten Button-Laufs.
	 *
	 * @return void
	 */
	private function ergebnis_anzeigen(): void {
		$schluessel = 'hbaes_entrasync_ergebnis_' . get_current_user_id();
		$ergebnis   = get_transient( $schluessel );
		if ( ! is_array( $ergebnis ) ) {
			return;
		}
		delete_transient( $schluessel );

		$klasse = array(
			'erfolg'        => 'notice-success',
			'teilweise'     => 'notice-warning',
			'uebersprungen' => 'notice-warning',
		)[ $ergebnis['status'] ] ?? 'notice-error';

		printf(
			'<div class="notice %1$s"><p><strong>%2$s</strong> %3$s</p>',
			esc_attr( $klasse ),
			esc_html(
				! empty( $ergebnis['nur_gruppen'] )
					? ( $ergebnis['probelauf'] ? __( 'Probelauf (nur Gruppen):', 'hbaes-entrasync' ) : __( 'Gruppenabgleich:', 'hbaes-entrasync' ) )
					: ( $ergebnis['probelauf'] ? __( 'Probelauf:', 'hbaes-entrasync' ) : __( 'Synchronisierung:', 'hbaes-entrasync' ) )
			),
			esc_html(
				! empty( $ergebnis['nur_gruppen'] ) ? '' : sprintf(
					/* translators: 1: angelegt, 2: aktualisiert, 3: deaktiviert, 4: reaktiviert, 5: gelöscht, 6: unverändert */
					__( '%1$d angelegt, %2$d aktualisiert, %3$d deaktiviert, %4$d reaktiviert, %5$d gelöscht, %6$d unverändert.', 'hbaes-entrasync' ),
					$ergebnis['angelegt'],
					$ergebnis['aktualisiert'],
					$ergebnis['deaktiviert'],
					$ergebnis['reaktiviert'],
					$ergebnis['geloescht'] ?? 0,
					$ergebnis['unveraendert']
				)
			)
		);
		foreach ( array_merge( $ergebnis['hinweise'] ?? array(), $ergebnis['fehler'] ) as $zeile ) {
			echo '<p>' . esc_html( $zeile ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Tabelle der letzten Protokolleinträge.
	 *
	 * @return void
	 */
	private function protokoll_anzeigen(): void {
		$zeilen = $this->protokoll->letzte( 50 );
		if ( ! $zeilen ) {
			echo '<p>' . esc_html__( 'Noch keine Einträge.', 'hbaes-entrasync' ) . '</p>';
			return;
		}
		?>
		<table class="widefat striped">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Zeitpunkt', 'hbaes-entrasync' ); ?></th>
					<th><?php esc_html_e( 'Auslöser', 'hbaes-entrasync' ); ?></th>
					<th><?php esc_html_e( 'Status', 'hbaes-entrasync' ); ?></th>
					<th><?php esc_html_e( 'Angelegt', 'hbaes-entrasync' ); ?></th>
					<th><?php esc_html_e( 'Aktualisiert', 'hbaes-entrasync' ); ?></th>
					<th><?php esc_html_e( 'Deaktiviert', 'hbaes-entrasync' ); ?></th>
					<th><?php esc_html_e( 'Reaktiviert', 'hbaes-entrasync' ); ?></th>
					<th><?php esc_html_e( 'Gelöscht', 'hbaes-entrasync' ); ?></th>
					<th><?php esc_html_e( 'Unverändert', 'hbaes-entrasync' ); ?></th>
					<th><?php esc_html_e( 'Meldung', 'hbaes-entrasync' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $zeilen as $zeile ) : ?>
					<tr>
						<td class="hbaes-entrasync-zeit"><?php echo esc_html( self::zeitpunkt_utc( (string) $zeile->zeitpunkt ) ); ?></td>
						<td><?php echo esc_html( $zeile->ausloeser ); ?></td>
						<td><?php echo esc_html( $zeile->status . ( (int) $zeile->probelauf ? ' ' . __( '(Probelauf)', 'hbaes-entrasync' ) : '' ) ); ?></td>
						<td><?php echo (int) $zeile->angelegt; ?></td>
						<td><?php echo (int) $zeile->aktualisiert; ?></td>
						<td><?php echo (int) $zeile->deaktiviert; ?></td>
						<td><?php echo (int) $zeile->reaktiviert; ?></td>
						<td><?php echo (int) ( $zeile->geloescht ?? 0 ); ?></td>
						<td><?php echo (int) ( $zeile->unveraendert ?? 0 ); ?></td>
						<td><?php echo nl2br( esc_html( (string) $zeile->meldung ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}
}
