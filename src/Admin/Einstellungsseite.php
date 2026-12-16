<?php
/**
 * Einstellungsseite unter Einstellungen → Azure-Sync.
 *
 * @package HbaesAzureSync
 */

namespace Hbaes\AzureSync\Admin;

use Hbaes\AzureSync\Bericht;
use Hbaes\AzureSync\Einstellungen;
use Hbaes\AzureSync\GraphClient;
use Hbaes\AzureSync\GraphFehler;
use Hbaes\AzureSync\Gruppen;
use Hbaes\AzureSync\Loginseite;
use Hbaes\AzureSync\MailProtokoll;
use Hbaes\AzureSync\Mailversand;
use Hbaes\AzureSync\Plugin;
use Hbaes\AzureSync\Protokoll;
use Hbaes\AzureSync\SecretAblauf;
use Hbaes\AzureSync\SmtpVersand;
use Hbaes\AzureSync\Sso;
use Hbaes\AzureSync\Synchronisierung;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Formular (Settings API), Buttons „Jetzt synchronisieren“/„Probelauf“ (admin-post) und Protokoll.
 */
final class Einstellungsseite {

	private const SEITE  = 'hbaes-azuresync';
	private const GRUPPE = 'hbaes_azuresync';
	private const AKTION = 'hbaes_azuresync_ausfuehren';

	private const AKTION_TESTMAIL = 'hbaes_azuresync_testmail';

	/** Aktion „SMTP-Testmail senden“. */
	private const AKTION_SMTP_TESTMAIL = 'hbaes_azuresync_smtp_testmail';

	private const AKTION_SECRET = 'hbaes_azuresync_secret_pruefen';

	/** Transient mit den Entra-Gruppen für die Auswahl in der Rollenzuordnung. */
	public const TRANSIENT_GRUPPEN = 'hbaes_azuresync_gruppenliste';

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
		wp_enqueue_style( 'hbaes-azuresync-admin', plugins_url( 'assets/admin.css', HBAES_AZURESYNC_FILE ), array(), HBAES_AZURESYNC_VERSION );
		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_script( 'wp-color-picker' );
		wp_add_inline_script( 'wp-color-picker', 'jQuery( function ( $ ) { $( ".hbaes-azuresync-farbe" ).wpColorPicker(); } );' );
		wp_enqueue_media();
		wp_add_inline_script(
			'media-editor',
			'jQuery( function ( $ ) {
				var rahmen, feld = $( "#hbaes-azuresync-login-hintergrundbild" ), vorschau = $( "#hbaes-azuresync-hintergrundbild-vorschau" ), entfernen = $( "#hbaes-azuresync-hintergrundbild-entfernen" );
				$( "#hbaes-azuresync-hintergrundbild-waehlen" ).on( "click", function ( e ) {
					e.preventDefault();
					if ( ! rahmen ) {
						rahmen = wp.media( { title: ' . wp_json_encode( __( 'Hintergrundbild wählen', 'hbaes-azuresync' ) ) . ', button: { text: ' . wp_json_encode( __( 'Verwenden', 'hbaes-azuresync' ) ) . ' }, library: { type: "image" }, multiple: false } );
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
			wp_die( esc_html__( 'Keine Berechtigung.', 'hbaes-azuresync' ), 403 );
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
			wp_die( esc_html__( 'Keine Berechtigung.', 'hbaes-azuresync' ), 403 );
		}
		$smtp = 'admin_post_' . self::AKTION_SMTP_TESTMAIL === current_action();
		check_admin_referer( $smtp ? self::AKTION_SMTP_TESTMAIL : self::AKTION_TESTMAIL );

		$an       = sanitize_email( wp_unslash( (string) ( $_POST['empfaenger'] ?? '' ) ) );
		$ergebnis = $smtp ? $this->mailversand->smtp_testmail( $an ) : $this->mailversand->testmail( $an );
		set_transient(
			'hbaes_azuresync_testmail_' . get_current_user_id(),
			true === $ergebnis
				? array(
					'ok'   => true,
					'text' => $smtp
						? sprintf( /* translators: %s: E-Mail-Adresse */ __( 'SMTP-Testmail an %s gesendet.', 'hbaes-azuresync' ), $an )
						: sprintf( /* translators: %s: E-Mail-Adresse */ __( 'Testmail an %s gesendet.', 'hbaes-azuresync' ), $an ),
				)
				: array(
					'ok'   => false,
					'text' => $smtp
						? sprintf( /* translators: %s: Fehlermeldung */ __( 'SMTP-Testmail fehlgeschlagen: %s', 'hbaes-azuresync' ), $ergebnis )
						: sprintf( /* translators: %s: Fehlermeldung */ __( 'Testmail fehlgeschlagen: %s', 'hbaes-azuresync' ), $ergebnis ),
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
			__( 'Azure-Sync', 'hbaes-azuresync' ),
			__( 'Azure-Sync', 'hbaes-azuresync' ),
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
			wp_die( esc_html__( 'Keine Berechtigung.', 'hbaes-azuresync' ), 403 );
		}
		check_admin_referer( self::AKTION );

		$probelauf = ! empty( $_POST['probelauf'] );
		$ergebnis  = ! empty( $_POST['nur_gruppen'] )
			? $this->synchronisierung->gruppen_ausfuehren( 'admin', $probelauf )
			: $this->synchronisierung->ausfuehren( 'admin', $probelauf );
		set_transient( 'hbaes_azuresync_ergebnis_' . get_current_user_id(), $ergebnis, MINUTE_IN_SECONDS );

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
			'konfiguration'    => __( 'Entra ID', 'hbaes-azuresync' ),
			'sso'              => __( 'SSO', 'hbaes-azuresync' ),
			'synchronisierung' => __( 'Synchronisierung', 'hbaes-azuresync' ),
			'mail'             => __( 'E-Mail', 'hbaes-azuresync' ),
			'protokoll'        => __( 'Protokoll', 'hbaes-azuresync' ),
			'mailprotokoll'    => __( 'Mail-Protokoll', 'hbaes-azuresync' ),
			'nichtzugestellt'  => $this->nichtzugestellt->tab_titel(),
			'ueber'            => __( 'Über', 'hbaes-azuresync' ),
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nur Anzeige.
		$tab = sanitize_key( wp_unslash( $_GET['tab'] ?? '' ) );
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = $this->einstellungen->vollstaendig() ? 'synchronisierung' : 'konfiguration';
		}
		?>
		<div class="wrap hbaes-azuresync-seite">
			<h1><?php esc_html_e( 'Azure-Sync (Microsoft Entra ID)', 'hbaes-azuresync' ); ?></h1>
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
			<?php esc_html_e( 'App-Registrierung in Entra ID mit den Anwendungsberechtigungen User.Read.All, GroupMember.Read.All (für Gruppen), Mail.Send (für den E-Mail-Versand), Application.Read.All (für den Ablauf des Secrets) und Administratorzustimmung.', 'hbaes-azuresync' ); ?>
		</p>
		<?php $this->formular_beginn( 'konfiguration' ); ?>
			<div class="hbaes-azuresync-karte">
			<h2><?php esc_html_e( 'Zugangsdaten (App-Registrierung)', 'hbaes-azuresync' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="hbaes-azuresync-mandant"><?php esc_html_e( 'Mandanten-ID (Tenant)', 'hbaes-azuresync' ); ?></label></th>
					<td><input type="text" class="regular-text" id="hbaes-azuresync-mandant" name="<?php echo esc_attr( $name ); ?>[mandant_id]" value="<?php echo esc_attr( $werte['mandant_id'] ); ?>"></td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-azuresync-client"><?php esc_html_e( 'Client-ID (Anwendungs-ID)', 'hbaes-azuresync' ); ?></label></th>
					<td><input type="text" class="regular-text" id="hbaes-azuresync-client" name="<?php echo esc_attr( $name ); ?>[client_id]" value="<?php echo esc_attr( $werte['client_id'] ); ?>"></td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-azuresync-secret"><?php esc_html_e( 'Client-Secret', 'hbaes-azuresync' ); ?></label></th>
					<td>
						<?php if ( $this->einstellungen->secret_aus_konstante() ) : ?>
							<p><?php esc_html_e( 'Wird aus HBAES_AZURESYNC_CLIENT_SECRET in wp-config.php gelesen.', 'hbaes-azuresync' ); ?></p>
						<?php else : ?>
							<input type="password" class="regular-text" id="hbaes-azuresync-secret" name="<?php echo esc_attr( $name ); ?>[client_secret]" value="" autocomplete="new-password"
								placeholder="<?php echo '' !== $werte['client_secret'] ? esc_attr__( 'gespeichert – leer lassen, um es zu behalten', 'hbaes-azuresync' ) : ''; ?>">
							<p class="description"><?php esc_html_e( 'Sicherer: in wp-config.php als HBAES_AZURESYNC_CLIENT_SECRET definieren.', 'hbaes-azuresync' ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-azuresync-secret-ablauf"><?php esc_html_e( 'Secret läuft ab', 'hbaes-azuresync' ); ?></label></th>
					<td>
						<?php $this->secret_ablauf_anzeigen(); ?>
						<input type="date" id="hbaes-azuresync-secret-ablauf" name="<?php echo esc_attr( $name ); ?>[secret_ablauf]" value="<?php echo esc_attr( $werte['secret_ablauf'] ); ?>">
						<p class="description"><?php esc_html_e( 'Ablaufdatum von Hand (aus Entra ID unter „Zertifikate & Geheimnisse“). Wird nur verwendet, wenn das Datum nicht aus Entra ID kommt, z. B. ohne Application.Read.All.', 'hbaes-azuresync' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-azuresync-secret-erinnerung-an"><?php esc_html_e( 'Erinnerung per E-Mail', 'hbaes-azuresync' ); ?></label></th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[secret_erinnerung]" value="1" <?php checked( $werte['secret_erinnerung'] ); ?>>
							<?php esc_html_e( 'Vor dem Ablauf des Secrets täglich erinnern', 'hbaes-azuresync' ); ?></label><br>
						<input type="text" class="large-text" id="hbaes-azuresync-secret-erinnerung-an" name="<?php echo esc_attr( $name ); ?>[secret_erinnerung_an]" value="<?php echo esc_attr( implode( ', ', (array) $werte['secret_erinnerung_an'] ) ); ?>" placeholder="<?php echo esc_attr( (string) get_option( 'admin_email' ) ); ?>">
						<p class="description">
							<?php
							printf(
								/* translators: 1: Tage (Erinnerung), 2: Tage (Administratoren) */
								esc_html__( 'Ab %1$d Tagen vor Ablauf kommt täglich eine Mail an diese Adressen (leer = Administrator-Adresse der Site, mehrere mit Komma trennen), ab %2$d Tagen zusätzlich an alle Administratoren, auch nach dem Ablauf, bis ein neues Secret eingetragen ist. Läuft der Versand über Graph, scheitert er nach dem Ablauf, weil auch er das Secret braucht.', 'hbaes-azuresync' ),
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
			<?php esc_html_e( 'Anmeldung mit dem Microsoft-Konto (OpenID Connect) über dieselbe App-Registrierung wie auf dem Tab „Entra ID“. Benötigt die delegierten Berechtigungen openid, profile und email.', 'hbaes-azuresync' ); ?>
		</p>
		<?php if ( ! $this->einstellungen->vollstaendig() ) : ?>
			<div class="notice notice-warning inline"><p>
				<?php esc_html_e( 'Die Zugangsdaten sind unvollständig.', 'hbaes-azuresync' ); ?>
				<a href="<?php echo esc_url( self::url( 'konfiguration' ) ); ?>"><?php esc_html_e( 'Zu Entra ID', 'hbaes-azuresync' ); ?></a>
			</p></div>
		<?php endif; ?>
		<?php $this->formular_beginn( 'sso' ); ?>
			<div class="hbaes-azuresync-karte">
			<h2><?php esc_html_e( 'Anmeldung mit Microsoft (SSO)', 'hbaes-azuresync' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'SSO', 'hbaes-azuresync' ); ?></th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[sso_aktiv]" value="1" <?php checked( $werte['sso_aktiv'] ); ?>>
							<?php esc_html_e( 'Button „Mit Microsoft anmelden“ auf der Anmeldeseite anzeigen (Passwortanmeldung bleibt möglich)', 'hbaes-azuresync' ); ?></label>
						<p class="description"><?php esc_html_e( 'Fehlt das WordPress-Konto, wird es wie beim Abgleich angelegt bzw. verknüpft (Gruppe, White-/Blacklist und „Neue Benutzer anlegen“ gelten).', 'hbaes-azuresync' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-azuresync-redirect"><?php esc_html_e( 'Redirect-URI', 'hbaes-azuresync' ); ?></label></th>
					<td>
						<input type="text" class="large-text code" id="hbaes-azuresync-redirect" readonly value="<?php echo esc_attr( \Hbaes\AzureSync\Sso::redirect_uri() ); ?>" onclick="this.select()">
						<p class="description"><?php esc_html_e( 'In der App-Registrierung unter „Authentifizierung“ → Plattform „Web“ eintragen. Benötigte delegierte Berechtigungen: openid, profile, email.', 'hbaes-azuresync' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Abmelden', 'hbaes-azuresync' ); ?></th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[sso_abmelden]" value="1" <?php checked( $werte['sso_abmelden'] ); ?>>
							<?php esc_html_e( 'Abmeldung in beide Richtungen (Single-Logout)', 'hbaes-azuresync' ); ?></label>
						<p class="description"><?php esc_html_e( 'Wer sich mit Microsoft angemeldet hat und sich in WordPress abmeldet, wird auch bei Microsoft abgemeldet (auch in Outlook, Teams usw. im selben Browser). Meldet man sich bei Microsoft ab, endet auch die WordPress-Sitzung.', 'hbaes-azuresync' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-azuresync-abmelde-ziel"><?php esc_html_e( 'Redirect-URI nach Abmeldung', 'hbaes-azuresync' ); ?></label></th>
					<td>
						<input type="text" class="large-text code" id="hbaes-azuresync-abmelde-ziel" readonly value="<?php echo esc_attr( Sso::abmelde_ziel() ); ?>" onclick="this.select()">
						<p class="description"><?php esc_html_e( 'Zusätzlich als Redirect-URI (Plattform „Web“) eintragen, dorthin führt Microsoft nach der Abmeldung zurück.', 'hbaes-azuresync' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-azuresync-abmelde-uri"><?php esc_html_e( 'Front-Channel-Logout-URL', 'hbaes-azuresync' ); ?></label></th>
					<td>
						<input type="text" class="large-text code" id="hbaes-azuresync-abmelde-uri" readonly value="<?php echo esc_attr( Sso::abmelde_uri() ); ?>" onclick="this.select()">
						<p class="description"><?php esc_html_e( 'In der App-Registrierung unter „Authentifizierung“ als „URL für Front-Channel-Abmeldung“ eintragen (nur HTTPS).', 'hbaes-azuresync' ); ?></p>
					</td>
				</tr>
			</table>
			</div>

			<div class="hbaes-azuresync-karte">
			<h2><?php esc_html_e( 'Anmeldeseite', 'hbaes-azuresync' ); ?></h2>
			<p><?php esc_html_e( 'Mit SSO steht „Mit Microsoft anmelden“ oben, die Anmeldung mit Benutzername und Passwort ist darunter aufklappbar (offen nach einem Fehlversuch und mit ?passwort=1 in der Adresse).', 'hbaes-azuresync' ); ?></p>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Logo', 'hbaes-azuresync' ); ?></th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[login_logo]" value="1" <?php checked( $werte['login_logo'] ); ?>>
							<?php esc_html_e( 'Logo der Website statt des WordPress-Logos, verlinkt auf die Startseite', 'hbaes-azuresync' ); ?></label>
						<p class="description">
							<?php
							if ( '' !== Loginseite::logo_url() ) {
								esc_html_e( 'Verwendet wird das Website-Logo, sonst das Website-Icon.', 'hbaes-azuresync' );
							} else {
								esc_html_e( 'Die Website hat weder Logo noch Icon, es bleibt beim WordPress-Logo. Ein Website-Icon lässt sich unter Einstellungen → Allgemein festlegen.', 'hbaes-azuresync' );
							}
							?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-azuresync-login-hintergrund"><?php esc_html_e( 'Hintergrundfarbe', 'hbaes-azuresync' ); ?></label></th>
					<td>
						<input type="text" class="hbaes-azuresync-farbe" id="hbaes-azuresync-login-hintergrund" name="<?php echo esc_attr( $name ); ?>[login_hintergrund]" value="<?php echo esc_attr( $werte['login_hintergrund'] ); ?>">
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Hintergrundbild', 'hbaes-azuresync' ); ?></th>
					<td>
						<?php $bild_url = (int) $werte['login_hintergrundbild'] > 0 ? (string) wp_get_attachment_image_url( (int) $werte['login_hintergrundbild'], 'medium' ) : ''; ?>
						<input type="hidden" id="hbaes-azuresync-login-hintergrundbild" name="<?php echo esc_attr( $name ); ?>[login_hintergrundbild]" value="<?php echo esc_attr( (string) (int) $werte['login_hintergrundbild'] ); ?>">
						<p><img id="hbaes-azuresync-hintergrundbild-vorschau" src="<?php echo esc_url( $bild_url ); ?>" alt="" style="max-width:300px;height:auto;border:1px solid #dcdcde" <?php echo '' === $bild_url ? 'hidden' : ''; ?>></p>
						<button type="button" class="button" id="hbaes-azuresync-hintergrundbild-waehlen"><?php esc_html_e( 'Bild auswählen', 'hbaes-azuresync' ); ?></button>
						<button type="button" class="button-link button-link-delete" id="hbaes-azuresync-hintergrundbild-entfernen" <?php echo '' === $bild_url ? 'hidden' : ''; ?>><?php esc_html_e( 'Entfernen', 'hbaes-azuresync' ); ?></button>
						<p class="description"><?php esc_html_e( 'Alternative zur Hintergrundfarbe: Das Bild füllt die Seite, die Hintergrundfarbe liegt darunter. Links unter dem Anmeldekasten bekommen eine helle Fläche, damit sie lesbar bleiben. Empfohlen: mindestens 1920 × 1080 Pixel.', 'hbaes-azuresync' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-azuresync-login-akzent"><?php esc_html_e( 'Akzentfarbe', 'hbaes-azuresync' ); ?></label></th>
					<td>
						<input type="text" class="hbaes-azuresync-farbe" id="hbaes-azuresync-login-akzent" name="<?php echo esc_attr( $name ); ?>[login_akzent]" value="<?php echo esc_attr( $werte['login_akzent'] ); ?>">
						<p class="description"><?php esc_html_e( 'Button „Anmelden“, Links und Rahmen aktiver Felder. Leer = Farben von WordPress. Die Textfarbe wählt das Plugin passend (hell oder dunkel).', 'hbaes-azuresync' ); ?></p>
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
			echo '<p>' . esc_html__( 'Erst nach vollständigen Zugangsdaten.', 'hbaes-azuresync' ) . '</p>';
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
				$text = sprintf( __( 'Abgelaufen am %s', 'hbaes-azuresync' ), wp_date( $format, $ablauf['ende'] ) );
			} else {
				$farbe = $ablauf['tage'] <= SecretAblauf::warntage() ? '#b32d2e' : '';
				/* translators: 1: Datum, 2: Anzahl Tage */
				$text = sprintf( _n( '%1$s (in %2$d Tag)', '%1$s (in %2$d Tagen)', $ablauf['tage'], 'hbaes-azuresync' ), wp_date( $format, $ablauf['ende'] ), $ablauf['tage'] );
			}
			$quelle = 'graph' === $ablauf['quelle']
				/* translators: %s: Beschreibung des Secrets in Entra ID */
				? sprintf( __( 'aus Entra ID, Secret „%s“', 'hbaes-azuresync' ), '' !== $ablauf['name'] ? $ablauf['name'] : '–' )
				: __( 'von Hand eingetragen', 'hbaes-azuresync' );
			printf(
				'<p><strong%1$s>%2$s</strong> – %3$s</p>',
				'' !== $farbe ? ' style="color:' . esc_attr( $farbe ) . '"' : '',
				esc_html( $text ),
				esc_html( $quelle )
			);
		} else {
			echo '<p>' . esc_html__( 'Unbekannt.', 'hbaes-azuresync' ) . '</p>';
		}

		if ( null !== $stand && '' !== $stand['fehler'] ) {
			echo '<p class="description" style="color:#b32d2e">' . esc_html( $stand['fehler'] ) . '</p>';
		} elseif ( null !== $stand && ! $verwendet ) {
			echo '<p class="description">' . esc_html__( 'Das verwendete Secret wurde in der App-Registrierung nicht gefunden (anderes Secret oder schon gelöscht).', 'hbaes-azuresync' ) . '</p>';
		}

		$weitere = null !== $stand ? array_filter( $stand['secrets'], static fn( array $s ): bool => ! in_array( $s, $verwendet, true ) ) : array();
		if ( $weitere ) {
			echo '<details><summary>' . esc_html(
				/* translators: %d: Anzahl */
				sprintf( _n( '%d weiteres Secret der App', '%d weitere Secrets der App', count( $weitere ), 'hbaes-azuresync' ), count( $weitere ) )
			) . '</summary><ul>';
			foreach ( $weitere as $secret ) {
				printf(
					'<li>%1$s: %2$s</li>',
					esc_html( '' !== $secret['name'] ? $secret['name'] : '–' ),
					esc_html(
						$secret['ende'] <= time()
							/* translators: %s: Datum */
							? sprintf( __( 'abgelaufen am %s', 'hbaes-azuresync' ), wp_date( $format, (int) $secret['ende'] ) )
							/* translators: %s: Datum */
							: sprintf( __( 'läuft ab am %s', 'hbaes-azuresync' ), wp_date( $format, (int) $secret['ende'] ) )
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
					sprintf( __( 'Geprüft: %s.', 'hbaes-azuresync' ), wp_date( $format . ' ' . get_option( 'time_format' ), (int) $stand['zeit'] ) )
				),
				esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::AKTION_SECRET ), self::AKTION_SECRET ) ),
				esc_html__( 'Jetzt prüfen', 'hbaes-azuresync' )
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
			'aus'        => __( 'Aus (nur manuell)', 'hbaes-azuresync' ),
			'hourly'     => __( 'Stündlich', 'hbaes-azuresync' ),
			'twicedaily' => __( 'Zweimal täglich', 'hbaes-azuresync' ),
			'daily'      => __( 'Täglich', 'hbaes-azuresync' ),
		);
		$muster_hinweis = __( 'Ein Eintrag je Zeile. * oder % steht für beliebig viele Zeichen, Groß-/Kleinschreibung egal.', 'hbaes-azuresync' );
		?>
		<?php if ( ! $this->einstellungen->vollstaendig() ) : ?>
			<div class="notice notice-warning inline"><p>
				<?php esc_html_e( 'Die Zugangsdaten sind unvollständig.', 'hbaes-azuresync' ); ?>
				<a href="<?php echo esc_url( self::url( 'konfiguration' ) ); ?>"><?php esc_html_e( 'Zu Entra ID', 'hbaes-azuresync' ); ?></a>
			</p></div>
		<?php endif; ?>

		<div class="hbaes-azuresync-karte">
		<h2><?php esc_html_e( 'Jetzt ausführen', 'hbaes-azuresync' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::AKTION ); ?>">
			<?php wp_nonce_field( self::AKTION ); ?>
			<button type="submit" class="button button-primary" <?php disabled( ! $this->einstellungen->vollstaendig() ); ?>><?php esc_html_e( 'Jetzt synchronisieren', 'hbaes-azuresync' ); ?></button>
			<button type="submit" class="button" name="probelauf" value="1" <?php disabled( ! $this->einstellungen->vollstaendig() ); ?>><?php esc_html_e( 'Probelauf', 'hbaes-azuresync' ); ?></button>
		</form>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:8px">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::AKTION ); ?>">
			<input type="hidden" name="nur_gruppen" value="1">
			<?php wp_nonce_field( self::AKTION ); ?>
			<?php $gruppen_aus = ! $this->einstellungen->vollstaendig() || ( ! $werte['gruppen_als_rollen'] && ! $this->einstellungen->rollenzuordnung() ); ?>
			<button type="submit" class="button" <?php disabled( $gruppen_aus ); ?>><?php esc_html_e( 'Nur Gruppen abgleichen', 'hbaes-azuresync' ); ?></button>
			<button type="submit" class="button" name="probelauf" value="1" <?php disabled( $gruppen_aus ); ?>><?php esc_html_e( 'Probelauf (nur Gruppen)', 'hbaes-azuresync' ); ?></button>
			<span class="description"><?php esc_html_e( 'Gleicht nur Azure-Rollen, Gruppenmitgliedschaften und die Rollenzuordnung der vorhandenen Benutzer ab.', 'hbaes-azuresync' ); ?></span>
		</form>
		</div>

		<?php $this->formular_beginn( 'synchronisierung' ); ?>
			<div class="hbaes-azuresync-karte">
			<h2><?php esc_html_e( 'Benutzer', 'hbaes-azuresync' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="hbaes-azuresync-gruppe"><?php esc_html_e( 'Gruppen-ID (optional)', 'hbaes-azuresync' ); ?></label></th>
					<td>
						<input type="text" class="regular-text" id="hbaes-azuresync-gruppe" name="<?php echo esc_attr( $name ); ?>[gruppe_id]" value="<?php echo esc_attr( $werte['gruppe_id'] ); ?>">
						<p class="description"><?php esc_html_e( 'Leer = alle Benutzer des Mandanten, sonst nur (auch verschachtelte) Mitglieder dieser Gruppe.', 'hbaes-azuresync' ); ?></p>
					</td>
				</tr>
				<?php
				$this->liste_feld( 'benutzer_whitelist', __( 'Benutzer-Whitelist', 'hbaes-azuresync' ), __( 'Leer = alle. Sonst nur Benutzer, deren UPN, E-Mail oder Anzeigename passt.', 'hbaes-azuresync' ) . ' ' . $muster_hinweis, 'max.mustermann@firma.de' . "\n" . '*@firma.de' );
				$this->liste_feld( 'kontenzuordnung', __( 'Kontenzuordnung', 'hbaes-azuresync' ), __( 'Vorhandene WordPress-Konten fest einem Entra-Konto zuordnen: eine Zeile je Konto „wp-benutzername = UPN, E-Mail oder Objekt-ID“. Hat Vorrang vor der Zuordnung über die E-Mail.', 'hbaes-azuresync' ), 'hbaes = harald@firma.de' );
				$this->liste_feld( 'benutzer_blacklist', __( 'Benutzer-Blacklist', 'hbaes-azuresync' ), __( 'Passende Benutzer werden ausgeschlossen, auch wenn sie in der Whitelist stehen. Bestehende Konten gelten dann als „fehlend“.', 'hbaes-azuresync' ) . ' ' . $muster_hinweis, '*#EXT#*' . "\n" . 'raum-*' );
				?>
				<tr>
					<th scope="row"><label for="hbaes-azuresync-rolle"><?php esc_html_e( 'Standardrolle', 'hbaes-azuresync' ); ?></label></th>
					<td>
						<select id="hbaes-azuresync-rolle" name="<?php echo esc_attr( $name ); ?>[standardrolle]">
							<?php foreach ( $rollen as $schluessel => $bezeichnung ) : ?>
								<option value="<?php echo esc_attr( $schluessel ); ?>" <?php selected( $werte['standardrolle'], $schluessel ); ?>><?php echo esc_html( translate_user_role( $bezeichnung ) ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'Für neue Benutzer und für verknüpfte Benutzer ohne Rolle aus der Rollenzuordnung. Mit Rollenzuordnung wird sie entzogen, sobald eine zugeordnete Rolle gilt.', 'hbaes-azuresync' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-azuresync-intervall"><?php esc_html_e( 'Automatischer Abgleich', 'hbaes-azuresync' ); ?></label></th>
					<td>
						<select id="hbaes-azuresync-intervall" name="<?php echo esc_attr( $name ); ?>[intervall]">
							<?php foreach ( $intervalle as $schluessel => $bezeichnung ) : ?>
								<option value="<?php echo esc_attr( $schluessel ); ?>" <?php selected( $werte['intervall'], $schluessel ); ?>><?php echo esc_html( $bezeichnung ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description">
							<?php
							echo esc_html(
								$naechst
									? sprintf( /* translators: %s: Datum und Uhrzeit */ __( 'Nächster Lauf: %s', 'hbaes-azuresync' ), wp_date( 'd.m.Y H:i', $naechst ) )
									: __( 'Kein Lauf geplant.', 'hbaes-azuresync' )
							);
							?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Optionen', 'hbaes-azuresync' ); ?></th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[benutzer_anlegen]" value="1" <?php checked( $werte['benutzer_anlegen'] ); ?>>
							<?php esc_html_e( 'Neue Benutzer anlegen (aus: nur vorhandene bzw. zugeordnete WordPress-Konten abgleichen)', 'hbaes-azuresync' ); ?></label><br>
						<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[login_zuordnen]" value="1" <?php checked( $werte['login_zuordnen'] ); ?>>
							<?php esc_html_e( 'Vorhandene Konten auch über den Benutzernamen zuordnen (Benutzername = UPN oder Teil vor dem @)', 'hbaes-azuresync' ); ?></label><br>
						<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[fehlende_deaktivieren]" value="1" <?php checked( $werte['fehlende_deaktivieren'] ); ?>>
							<?php esc_html_e( 'Verknüpfte Benutzer deaktivieren, die in Entra ID fehlen oder ausgeschlossen sind (Administratoren ausgenommen)', 'hbaes-azuresync' ); ?></label><br>
						<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[deaktivierte_loeschen]" value="1" <?php checked( $werte['deaktivierte_loeschen'] ); ?>>
							<?php esc_html_e( 'Deaktivierte Benutzer nach Ablauf der Löschfrist löschen, wenn sie keine Beiträge und keine Kommentare haben (bei jedem Abgleich und bei der Deinstallation)', 'hbaes-azuresync' ); ?></label><br>
						<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[bei_login_aktualisieren]" value="1" <?php checked( $werte['bei_login_aktualisieren'] ); ?>>
							<?php esc_html_e( 'Benutzer bei der Anmeldung aus Entra ID aktualisieren', 'hbaes-azuresync' ); ?></label><br>
						<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[profilfoto_uebernehmen]" value="1" <?php checked( $werte['profilfoto_uebernehmen'] ); ?>>
							<?php esc_html_e( 'Profilfoto aus Entra ID als WordPress-Profilbild verwenden', 'hbaes-azuresync' ); ?></label>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-azuresync-loeschfrist"><?php esc_html_e( 'Löschfrist', 'hbaes-azuresync' ); ?></label></th>
					<td>
						<?php
						printf(
							/* translators: %s: Eingabefeld für die Tage */
							esc_html__( 'frühestens %s Tage nach der Deaktivierung', 'hbaes-azuresync' ),
							'<input type="number" class="small-text" min="' . (int) Einstellungen::LOESCHFRIST_MIN . '" max="' . (int) Einstellungen::LOESCHFRIST_MAX . '" id="hbaes-azuresync-loeschfrist" name="' . esc_attr( $name ) . '[loeschfrist_tage]" value="' . (int) $werte['loeschfrist_tage'] . '">' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Alle Teile sind escaped bzw. Ganzzahlen.
						);
						?>
						<p class="description">
							<?php
							$frist_tage = intdiv( $this->synchronisierung->aktuelle_loeschfrist(), DAY_IN_SECONDS );
							echo esc_html(
								(int) $werte['loeschfrist_tage'] === $frist_tage
									? __( 'Gilt für „Deaktivierte Benutzer löschen“. Bis dahin können Benutzer durch Reaktivierung in Entra ID zurückkommen.', 'hbaes-azuresync' )
									: sprintf(
										/* translators: %d: Anzahl Tage */
										__( 'Der Filter hbaes_azuresync_loeschfrist setzt die Frist auf %d Tage.', 'hbaes-azuresync' ),
										$frist_tage
									)
							);
							?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-azuresync-foto-intervall"><?php esc_html_e( 'Profilfotos prüfen', 'hbaes-azuresync' ); ?></label></th>
					<td>
						<?php
						printf(
							/* translators: %s: Eingabefeld für die Stunden */
							esc_html__( 'alle %s Stunden', 'hbaes-azuresync' ),
							'<input type="number" class="small-text" min="0" max="' . (int) Einstellungen::FOTO_INTERVALL_MAX . '" id="hbaes-azuresync-foto-intervall" name="' . esc_attr( $name ) . '[foto_intervall_stunden]" value="' . (int) $werte['foto_intervall_stunden'] . '">' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Alle Teile sind escaped bzw. Ganzzahlen.
						);
						?>
						<p class="description"><?php esc_html_e( '0 = bei jedem Lauf. Spart je Benutzer und Lauf eine Graph-Abfrage, ein neues Foto erscheint dafür erst nach Ablauf des Intervalls.', 'hbaes-azuresync' ); ?></p>
					</td>
				</tr>
			</table>
			</div>

			<div class="hbaes-azuresync-karte">
			<h2><?php esc_html_e( 'Rollenzuordnung', 'hbaes-azuresync' ); ?></h2>
			<?php $this->rollenzuordnung_feld(); ?>
			</div>

			<div class="hbaes-azuresync-karte">
			<h2><?php esc_html_e( 'Gruppen als Rollen', 'hbaes-azuresync' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Gruppen als Rollen', 'hbaes-azuresync' ); ?></th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[gruppen_als_rollen]" value="1" <?php checked( $werte['gruppen_als_rollen'] ); ?>>
							<?php esc_html_e( 'Entra-Gruppen als Rollen „Azure: …“ (ohne Rechte) anlegen und den Mitgliedern zusätzlich zuweisen', 'hbaes-azuresync' ); ?></label>
					</td>
				</tr>
				<?php
				$this->liste_feld( 'gruppen_whitelist', __( 'Gruppen-Whitelist', 'hbaes-azuresync' ), __( 'Leer = alle Gruppen. Sonst nur Gruppen, deren Name oder Objekt-ID passt.', 'hbaes-azuresync' ) . ' ' . $muster_hinweis, 'Redakteure' . "\n" . 'WP-*' );
				$this->liste_feld( 'gruppen_blacklist', __( 'Gruppen-Blacklist', 'hbaes-azuresync' ), __( 'Passende Gruppen werden ausgeschlossen, ihre Azure-Rollen werden entfernt.', 'hbaes-azuresync' ) . ' ' . $muster_hinweis, 'Alle Benutzer' . "\n" . '*Testchannel*' );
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
		$schl  = 'hbaes_azuresync_testmail_' . get_current_user_id();
		$notiz = get_transient( $schl );
		$aktiv = $this->mailversand->aktiv();
		$an    = wp_get_current_user()->user_email;
		if ( is_array( $notiz ) ) {
			delete_transient( $schl );
			printf( '<div class="notice %1$s inline"><p>%2$s</p></div>', $notiz['ok'] ? 'notice-success' : 'notice-error', esc_html( (string) $notiz['text'] ) );
		}
		?>
		<p>
			<?php esc_html_e( 'Alle E-Mails von WordPress (wp_mail) werden über Microsoft Graph aus einem Exchange-Online-Postfach gesendet statt über den Server. Benötigt die Anwendungsberechtigung Mail.Send mit Administratorzustimmung.', 'hbaes-azuresync' ); ?>
		</p>
		<p class="description">
			<?php esc_html_e( 'Mail.Send erlaubt der App, als jedes Postfach des Mandanten zu senden. Beschränke das in Exchange Online auf das Absenderpostfach (RBAC for Applications bzw. Application Access Policy).', 'hbaes-azuresync' ); ?>
		</p>
		<p class="description">
			<?php esc_html_e( 'Anhänge über 3 MB (bis 150 MB) gehen als Entwurf mit Upload-Session raus. Dafür braucht die App zusätzlich Mail.ReadWrite, wie Mail.Send per RBAC for Applications nur für dieses Postfach und nicht in Entra ID. Diese Mails liegen immer in „Gesendete Elemente“.', 'hbaes-azuresync' ); ?>
		</p>
		<?php $this->formular_beginn( 'mail' ); ?>
			<div class="hbaes-azuresync-karte">
			<h2><?php esc_html_e( 'Versand über Microsoft Graph', 'hbaes-azuresync' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Versand über Graph', 'hbaes-azuresync' ); ?></th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[mail_aktiv]" value="1" <?php checked( $werte['mail_aktiv'] ); ?>>
							<?php esc_html_e( 'E-Mails über Microsoft Graph senden', 'hbaes-azuresync' ); ?></label>
						<p class="description"><?php esc_html_e( 'Scheitert der Versand, gibt es keinen Rückfall auf den Server. Jede Mail steht im Mail-Protokoll.', 'hbaes-azuresync' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-azuresync-mail-absender"><?php esc_html_e( 'Absenderpostfach', 'hbaes-azuresync' ); ?></label></th>
					<td>
						<input type="email" class="regular-text" id="hbaes-azuresync-mail-absender" name="<?php echo esc_attr( $name ); ?>[mail_absender]" value="<?php echo esc_attr( $werte['mail_absender'] ); ?>" placeholder="noreply@firma.de">
						<p class="description"><?php esc_html_e( 'Postfach oder freigegebenes Postfach in Exchange Online. Absender ist immer diese Adresse, eine abweichende Absenderadresse (z. B. aus einem Kontaktformular) wird zur Antwortadresse.', 'hbaes-azuresync' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Gesendete Elemente', 'hbaes-azuresync' ); ?></th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[mail_gesendete_speichern]" value="1" <?php checked( $werte['mail_gesendete_speichern'] ); ?>>
							<?php esc_html_e( 'Gesendete E-Mails im Ordner „Gesendete Elemente“ des Postfachs ablegen', 'hbaes-azuresync' ); ?></label>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-azuresync-mail-immer-cc"><?php esc_html_e( 'Immer CC', 'hbaes-azuresync' ); ?></label></th>
					<td>
						<input type="text" class="large-text" id="hbaes-azuresync-mail-immer-cc" name="<?php echo esc_attr( $name ); ?>[mail_immer_cc]" value="<?php echo esc_attr( implode( ', ', (array) $werte['mail_immer_cc'] ) ); ?>" placeholder="archiv@firma.de">
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-azuresync-mail-immer-bcc"><?php esc_html_e( 'Immer BCC', 'hbaes-azuresync' ); ?></label></th>
					<td>
						<input type="text" class="large-text" id="hbaes-azuresync-mail-immer-bcc" name="<?php echo esc_attr( $name ); ?>[mail_immer_bcc]" value="<?php echo esc_attr( implode( ', ', (array) $werte['mail_immer_bcc'] ) ); ?>">
						<p class="description">
							<?php
							printf(
								/* translators: %d: Höchstzahl Adressen */
								esc_html__( 'Diese Adressen bekommen jede Mail über Graph zusätzlich als Kopie bzw. Blindkopie, auch die Testmail. Mehrere Adressen mit Komma trennen, höchstens %d je Feld. Ist eine Adresse schon Empfänger der Mail, wird sie nicht doppelt eingetragen.', 'hbaes-azuresync' ),
								(int) Einstellungen::MAX_IMMER_ADRESSEN
							);
							?>
						</p>
					</td>
				</tr>
			</table>
			</div>

			<div class="hbaes-azuresync-karte">
			<h2><?php esc_html_e( 'Wiederholung und Ausweichweg', 'hbaes-azuresync' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Automatisch wiederholen', 'hbaes-azuresync' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[mail_wiederholen]" value="1" <?php checked( ! empty( $werte['mail_wiederholen'] ) ); ?>>
							<?php esc_html_e( 'Bei vorübergehenden Fehlern von Graph (Drosselung, Serverfehler, Verbindung) erneut senden', 'hbaes-azuresync' ); ?>
						</label>
						<p>
							<label for="hbaes-azuresync-wiederholungen"><?php esc_html_e( 'Bis zu', 'hbaes-azuresync' ); ?></label>
							<input type="number" class="small-text" id="hbaes-azuresync-wiederholungen" name="<?php echo esc_attr( $name ); ?>[mail_wiederholungen]" min="1" max="<?php echo esc_attr( (string) Einstellungen::MAX_WIEDERHOLUNGEN ); ?>" value="<?php echo esc_attr( (string) $werte['mail_wiederholungen'] ); ?>">
							<label for="hbaes-azuresync-wiederholen-minuten"><?php esc_html_e( 'Versuche im Abstand von', 'hbaes-azuresync' ); ?></label>
							<input type="number" class="small-text" id="hbaes-azuresync-wiederholen-minuten" name="<?php echo esc_attr( $name ); ?>[mail_wiederholen_minuten]" min="1" max="60" value="<?php echo esc_attr( (string) $werte['mail_wiederholen_minuten'] ); ?>">
							<?php esc_html_e( 'Minuten', 'hbaes-azuresync' ); ?>
						</p>
						<p class="description"><?php esc_html_e( 'Dauerhafte Fehler (z. B. fehlende Berechtigung, ungültige Adresse) werden nicht wiederholt. wp_mail() meldet die Mail trotzdem als gescheitert, sie steht bis zur Zustellung im Tab „Nicht zugestellt“.', 'hbaes-azuresync' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'SMTP als Ausweichweg', 'hbaes-azuresync' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[smtp_aktiv]" value="1" <?php checked( ! empty( $werte['smtp_aktiv'] ) ); ?>>
							<?php esc_html_e( 'Mails per SMTP senden, wenn Graph sie auch nach allen Wiederholungen nicht zustellen kann', 'hbaes-azuresync' ); ?>
						</label>
						<p class="description"><?php esc_html_e( 'Bei dauerhaften Fehlern (z. B. abgelaufenes Client-Secret) sofort, sonst nach dem letzten Versuch.', 'hbaes-azuresync' ); ?></p>
						<p>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[smtp_sofort]" value="1" <?php checked( ! empty( $werte['smtp_sofort'] ) ); ?>>
								<?php esc_html_e( 'SMTP auch bei vorübergehenden Fehlern sofort verwenden', 'hbaes-azuresync' ); ?></label>
						</p>
						<p class="description"><?php esc_html_e( 'Die Mail kommt dann ohne Wartezeit an und wp_mail() meldet Erfolg (z. B. beim Passwort-Reset). Scheitert auch SMTP, folgen die automatischen Wiederholungen über Graph.', 'hbaes-azuresync' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-azuresync-smtp-host"><?php esc_html_e( 'SMTP-Server', 'hbaes-azuresync' ); ?></label></th>
					<td>
						<input type="text" class="regular-text" id="hbaes-azuresync-smtp-host" name="<?php echo esc_attr( $name ); ?>[smtp_host]" value="<?php echo esc_attr( (string) $werte['smtp_host'] ); ?>" placeholder="smtp.example.com">
						<label for="hbaes-azuresync-smtp-port"><?php esc_html_e( 'Port', 'hbaes-azuresync' ); ?></label>
						<input type="number" class="small-text" id="hbaes-azuresync-smtp-port" name="<?php echo esc_attr( $name ); ?>[smtp_port]" min="1" max="65535" value="<?php echo esc_attr( (string) $werte['smtp_port'] ); ?>">
						<label for="hbaes-azuresync-smtp-verschluesselung"><?php esc_html_e( 'Verschlüsselung', 'hbaes-azuresync' ); ?></label>
						<select id="hbaes-azuresync-smtp-verschluesselung" name="<?php echo esc_attr( $name ); ?>[smtp_verschluesselung]">
							<?php
							foreach ( array(
								'tls'   => __( 'STARTTLS (587)', 'hbaes-azuresync' ),
								'ssl'   => __( 'SSL/TLS (465)', 'hbaes-azuresync' ),
								'keine' => __( 'Keine', 'hbaes-azuresync' ),
							) as $wert => $text ) {
								printf( '<option value="%1$s" %2$s>%3$s</option>', esc_attr( $wert ), selected( $werte['smtp_verschluesselung'], $wert, false ), esc_html( $text ) );
							}
							?>
						</select>
						<p>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[smtp_alle_zertifikate]" value="1" <?php checked( $werte['smtp_alle_zertifikate'] ); ?>>
								<?php esc_html_e( 'Alle Zertifikate akzeptieren', 'hbaes-azuresync' ); ?></label>
						</p>
						<p class="description"><?php esc_html_e( 'Nur wenn das Zertifikat des Servers selbstsigniert ist oder nicht zum eingetragenen Namen passt. Die Verbindung bleibt verschlüsselt, der Server wird aber nicht mehr geprüft. Besser: den Namen aus dem Zertifikat als Server eintragen.', 'hbaes-azuresync' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-azuresync-smtp-benutzer"><?php esc_html_e( 'SMTP-Anmeldung', 'hbaes-azuresync' ); ?></label></th>
					<td>
						<input type="text" class="regular-text" id="hbaes-azuresync-smtp-benutzer" name="<?php echo esc_attr( $name ); ?>[smtp_benutzer]" value="<?php echo esc_attr( (string) $werte['smtp_benutzer'] ); ?>" autocomplete="off" placeholder="<?php esc_attr_e( 'Benutzername (leer = ohne Anmeldung)', 'hbaes-azuresync' ); ?>">
						<?php if ( SmtpVersand::passwort_aus_konstante() ) : ?>
							<p class="description"><?php echo esc_html( sprintf( /* translators: %s: Name der Konstante */ __( 'Das Passwort kommt aus %s in wp-config.php.', 'hbaes-azuresync' ), SmtpVersand::KONSTANTE ) ); ?></p>
						<?php else : ?>
							<p>
								<label for="hbaes-azuresync-smtp-passwort" class="screen-reader-text"><?php esc_html_e( 'SMTP-Passwort', 'hbaes-azuresync' ); ?></label>
								<input type="password" class="regular-text" id="hbaes-azuresync-smtp-passwort" name="<?php echo esc_attr( $name ); ?>[smtp_passwort]" value="" autocomplete="new-password" placeholder="<?php echo esc_attr( '' !== (string) $werte['smtp_passwort'] ? __( 'gespeichert, leer lassen zum Behalten', 'hbaes-azuresync' ) : __( 'Passwort', 'hbaes-azuresync' ) ); ?>">
								<?php if ( '' !== (string) $werte['smtp_passwort'] ) : ?>
									<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[smtp_passwort_loeschen]" value="1"> <?php esc_html_e( 'Passwort löschen', 'hbaes-azuresync' ); ?></label>
								<?php endif; ?>
							</p>
							<p class="description"><?php echo esc_html( sprintf( /* translators: %s: Name der Konstante */ __( 'Wird verschlüsselt gespeichert und nie angezeigt. Alternativ in wp-config.php: %s.', 'hbaes-azuresync' ), SmtpVersand::KONSTANTE ) ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-azuresync-smtp-absender"><?php esc_html_e( 'SMTP-Absender', 'hbaes-azuresync' ); ?></label></th>
					<td>
						<input type="email" class="regular-text" id="hbaes-azuresync-smtp-absender" name="<?php echo esc_attr( $name ); ?>[smtp_absender]" value="<?php echo esc_attr( (string) $werte['smtp_absender'] ); ?>" placeholder="<?php echo esc_attr( (string) $werte['mail_absender'] ); ?>">
						<p class="description"><?php esc_html_e( 'Leer = Absenderpostfach von Graph. Der SMTP-Server muss diese Adresse als Absender erlauben.', 'hbaes-azuresync' ); ?></p>
					</td>
				</tr>
			</table>
			</div>

			<div class="hbaes-azuresync-karte">
			<h2><?php esc_html_e( 'Zusammenfassung per E-Mail', 'hbaes-azuresync' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="hbaes-azuresync-bericht-intervall"><?php esc_html_e( 'Zusammenfassung', 'hbaes-azuresync' ); ?></label></th>
					<td>
						<select id="hbaes-azuresync-bericht-intervall" name="<?php echo esc_attr( $name ); ?>[bericht_intervall]">
							<?php
							$intervalle = array(
								'aus'          => __( 'Aus', 'hbaes-azuresync' ),
								'taeglich'     => __( 'Täglich', 'hbaes-azuresync' ),
								'woechentlich' => __( 'Wöchentlich (montags)', 'hbaes-azuresync' ),
							);
							foreach ( $intervalle as $wert => $text ) {
								printf( '<option value="%1$s" %2$s>%3$s</option>', esc_attr( $wert ), selected( $werte['bericht_intervall'], $wert, false ), esc_html( $text ) );
							}
							?>
						</select>
						<label for="hbaes-azuresync-bericht-stunde"><?php esc_html_e( 'um', 'hbaes-azuresync' ); ?></label>
						<select id="hbaes-azuresync-bericht-stunde" name="<?php echo esc_attr( $name ); ?>[bericht_stunde]">
							<?php
							for ( $stunde = 0; $stunde < 24; $stunde++ ) {
								printf( '<option value="%1$d" %2$s>%3$s</option>', (int) $stunde, selected( (int) $werte['bericht_stunde'], $stunde, false ), esc_html( sprintf( '%02d:00', $stunde ) ) );
							}
							?>
						</select>
						<p class="description">
							<?php esc_html_e( 'Abgleiche (Läufe, Änderungen, Fehler), angelegte, deaktivierte, reaktivierte und gelöschte Benutzer, gesendete und gescheiterte Mails sowie der Ablauf des Client-Secrets. Gesendet wird nur, wenn im Zeitraum etwas passiert ist. Uhrzeit in der Zeitzone der Website.', 'hbaes-azuresync' ); ?>
						</p>
						<p>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[bericht_nur_fehler]" value="1" <?php checked( ! empty( $werte['bericht_nur_fehler'] ) ); ?>>
								<?php esc_html_e( 'Nur bei Problemen senden (Abgleich mit Fehler, gescheiterte Mail, Client-Secret läuft bald ab)', 'hbaes-azuresync' ); ?>
							</label>
						</p>
						<?php
						$naechste = wp_next_scheduled( Bericht::HOOK );
						if ( $naechste ) {
							/* translators: %s: Datum und Uhrzeit */
							echo '<p class="description">' . esc_html( sprintf( __( 'Nächste Zusammenfassung: %s', 'hbaes-azuresync' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $naechste ) ) ) . '</p>';
						}
						?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hbaes-azuresync-bericht-an"><?php esc_html_e( 'Zusammenfassung an', 'hbaes-azuresync' ); ?></label></th>
					<td>
						<input type="text" class="large-text" id="hbaes-azuresync-bericht-an" name="<?php echo esc_attr( $name ); ?>[bericht_an]" value="<?php echo esc_attr( implode( ', ', (array) $werte['bericht_an'] ) ); ?>" placeholder="<?php echo esc_attr( (string) get_option( 'admin_email' ) ); ?>">
						<p class="description"><?php esc_html_e( 'Mehrere Adressen mit Komma trennen. Leer = Administrator-Adresse der Website.', 'hbaes-azuresync' ); ?></p>
					</td>
				</tr>
			</table>
			</div>
			<?php submit_button(); ?>
		</form>

		<div class="hbaes-azuresync-karte">
		<h2><?php esc_html_e( 'Testmail', 'hbaes-azuresync' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::AKTION_TESTMAIL ); ?>">
			<?php wp_nonce_field( self::AKTION_TESTMAIL ); ?>
			<label for="hbaes-azuresync-testmail" class="screen-reader-text"><?php esc_html_e( 'Empfänger', 'hbaes-azuresync' ); ?></label>
			<input type="email" class="regular-text" id="hbaes-azuresync-testmail" name="empfaenger" value="<?php echo esc_attr( $an ); ?>" required>
			<button type="submit" class="button" <?php disabled( ! $aktiv ); ?>><?php esc_html_e( 'Testmail senden', 'hbaes-azuresync' ); ?></button>
			<?php if ( ! $aktiv ) : ?>
				<p class="description"><?php esc_html_e( 'Erst den Versand einschalten, ein Absenderpostfach eintragen und speichern.', 'hbaes-azuresync' ); ?></p>
			<?php endif; ?>
		</form>
		<?php $smtp_aktiv = Plugin::instanz()->smtp->aktiv(); ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:12px">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::AKTION_SMTP_TESTMAIL ); ?>">
			<?php wp_nonce_field( self::AKTION_SMTP_TESTMAIL ); ?>
			<label for="hbaes-azuresync-smtp-testmail" class="screen-reader-text"><?php esc_html_e( 'Empfänger', 'hbaes-azuresync' ); ?></label>
			<input type="email" class="regular-text" id="hbaes-azuresync-smtp-testmail" name="empfaenger" value="<?php echo esc_attr( $an ); ?>" required>
			<button type="submit" class="button" <?php disabled( ! $smtp_aktiv ); ?>><?php esc_html_e( 'SMTP-Testmail senden', 'hbaes-azuresync' ); ?></button>
			<p class="description">
				<?php
				$smtp_aktiv
					? esc_html_e( 'Sendet direkt über den SMTP-Ausweichweg, ohne Graph. Zum Prüfen von Server, Anmeldung und Absender.', 'hbaes-azuresync' )
					: esc_html_e( 'Erst SMTP als Ausweichweg einschalten, Server und Absender eintragen und speichern.', 'hbaes-azuresync' );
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
			$html = '<tr><td><input type="text" class="regular-text code" list="hbaes-azuresync-gruppen" aria-label="' . esc_attr__( 'Entra-Gruppe (Objekt-ID)', 'hbaes-azuresync' ) . '"'
				. ' name="' . esc_attr( $feld . '[gruppe]' ) . '" value="' . esc_attr( $gruppe ) . '" placeholder="00000000-0000-0000-0000-000000000000">';
			if ( '' !== $gruppe ) {
				$html .= '<br><span class="description">' . esc_html( $gruppen[ $gruppe ] ?? __( '(Gruppe nicht in der Liste)', 'hbaes-azuresync' ) ) . '</span>';
			}
			$html .= '</td><td><select name="' . esc_attr( $feld . '[rolle]' ) . '" aria-label="' . esc_attr__( 'WordPress-Rolle', 'hbaes-azuresync' ) . '">';
			$html .= '<option value="">' . esc_html__( '– Rolle wählen –', 'hbaes-azuresync' ) . '</option>';
			foreach ( $rollen as $slug => $bezeichnung ) {
				$html .= '<option value="' . esc_attr( $slug ) . '"' . selected( $rolle, $slug, false ) . '>' . esc_html( $bezeichnung ) . '</option>';
			}
			$html .= '</select></td><td><button type="button" class="button-link button-link-delete hbaes-azuresync-zeile-entfernen">' . esc_html__( 'Entfernen', 'hbaes-azuresync' ) . '</button></td></tr>';
			return $html;
		};
		?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Entra-Gruppe → WordPress-Rolle', 'hbaes-azuresync' ); ?></th>
				<td>
					<table class="widefat striped" id="hbaes-azuresync-rollenzuordnung" style="max-width:820px">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Entra-Gruppe', 'hbaes-azuresync' ); ?></th>
								<th><?php esc_html_e( 'WordPress-Rolle', 'hbaes-azuresync' ); ?></th>
								<th><span class="screen-reader-text"><?php esc_html_e( 'Aktion', 'hbaes-azuresync' ); ?></span></th>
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
					<template id="hbaes-azuresync-zeile-vorlage"><?php echo $zeile( '__INDEX__', '', '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- In $zeile escaped. ?></template>
					<datalist id="hbaes-azuresync-gruppen">
						<?php foreach ( $gruppen as $id => $gruppenname ) : ?>
							<option value="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $gruppenname ); ?></option>
						<?php endforeach; ?>
					</datalist>
					<p><button type="button" class="button" id="hbaes-azuresync-zeile-neu"><?php esc_html_e( 'Zeile hinzufügen', 'hbaes-azuresync' ); ?></button></p>
					<p class="description">
						<?php esc_html_e( 'Mitglieder einer Gruppe (auch über verschachtelte Gruppen) bekommen die zugeordnete Rolle, beim Austritt wird sie entzogen. Wer keine zugeordnete Rolle hat, bekommt die Standardrolle. Von Hand vergebene andere Rollen, Azure-Rollen und Administratoren bleiben unverändert. Vor dem ersten Abgleich einen Probelauf machen.', 'hbaes-azuresync' ); ?>
					</p>
					<?php if ( ! $gruppen ) : ?>
						<p class="description"><?php esc_html_e( 'Die Gruppenliste aus Entra ID ist nicht verfügbar. Die Objekt-ID steht in Entra ID in der Übersicht der Gruppe.', 'hbaes-azuresync' ); ?></p>
					<?php endif; ?>
				</td>
			</tr>
		</table>
		<?php
		wp_print_inline_script_tag(
			"document.addEventListener( 'click', function ( e ) {
				var t = e.target;
				if ( 'hbaes-azuresync-zeile-neu' === t.id ) {
					var html = document.getElementById( 'hbaes-azuresync-zeile-vorlage' ).innerHTML.replace( /__INDEX__/g, 'n' + Date.now() );
					document.querySelector( '#hbaes-azuresync-rollenzuordnung tbody' ).insertAdjacentHTML( 'beforeend', html );
				} else if ( t.classList && t.classList.contains( 'hbaes-azuresync-zeile-entfernen' ) ) {
					t.closest( 'tr' ).remove();
				}
			} );"
		);
	}

	/**
	 * Bekannte Entra-Gruppen für die Rollenzuordnung: aus Graph (eine Stunde zwischengespeichert), sonst aus den
	 * vorhandenen Azure-Rollen (Objekt-ID aus dem Slug).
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
		$id = 'hbaes-azuresync-' . str_replace( '_', '-', $schluessel );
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
					__( 'Einträge werden nach %1$d Monaten automatisch gelöscht. Nächstes Aufräumen: %2$s', 'hbaes-azuresync' ),
					Protokoll::AUFBEWAHRUNG_MONATE,
					$naechst ? wp_date( 'd.m.Y H:i', $naechst ) : __( 'nicht geplant', 'hbaes-azuresync' )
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
				__( 'Jede über Microsoft Graph gesendete oder gescheiterte Mail, ohne Inhalt (nur nicht zugestellte Mails bleiben 30 Tage verschlüsselt gespeichert, Tab „Nicht zugestellt“). Einträge werden nach %d Monaten automatisch gelöscht.', 'hbaes-azuresync' ),
				Protokoll::AUFBEWAHRUNG_MONATE
			)
		) . '</p>';
		$zeilen = $this->mailprotokoll->letzte( 50 );
		if ( ! $zeilen ) {
			echo '<p>' . esc_html__( 'Noch keine Einträge.', 'hbaes-azuresync' ) . '</p>';
			return;
		}
		?>
		<table class="widefat striped">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Zeitpunkt', 'hbaes-azuresync' ); ?></th>
					<th><?php esc_html_e( 'Status', 'hbaes-azuresync' ); ?></th>
					<th><?php esc_html_e( 'Empfänger', 'hbaes-azuresync' ); ?></th>
					<th><?php esc_html_e( 'Betreff', 'hbaes-azuresync' ); ?></th>
					<th><?php esc_html_e( 'Anhänge', 'hbaes-azuresync' ); ?></th>
					<th><?php esc_html_e( 'Verfahren', 'hbaes-azuresync' ); ?></th>
					<th><?php esc_html_e( 'Dauer', 'hbaes-azuresync' ); ?></th>
					<th><?php esc_html_e( 'Meldung', 'hbaes-azuresync' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $zeilen as $zeile ) : ?>
					<tr>
						<td><?php echo esc_html( get_date_from_gmt( $zeile->zeitpunkt, 'd.m.Y H:i:s' ) ); ?></td>
						<td><?php echo esc_html( $zeile->status . ( 'test' === $zeile->ausloeser ? ' ' . __( '(Testmail)', 'hbaes-azuresync' ) : '' ) . ( Mailversand::AUSLOESER_ERNEUT === $zeile->ausloeser ? ' ' . __( '(erneut gesendet)', 'hbaes-azuresync' ) : '' ) ); ?>
							<?php if ( ! empty( $zeile->gespeichert ) ) : ?>
								<br><a href="<?php echo esc_url( self::url( 'nichtzugestellt' ) ); ?>"><?php esc_html_e( 'Ansehen / erneut senden', 'hbaes-azuresync' ); ?></a>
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
			'titel'  => __( 'Verbindung', 'hbaes-azuresync' ),
			'wert'   => $voll ? __( 'Eingerichtet', 'hbaes-azuresync' ) : __( 'Zugangsdaten fehlen', 'hbaes-azuresync' ),
			'zusatz' => $werte['sso_aktiv'] ? __( 'Anmeldung mit Microsoft an', 'hbaes-azuresync' ) : __( 'Anmeldung mit Microsoft aus', 'hbaes-azuresync' ),
			'stufe'  => $voll ? 'ok' : 'fehler',
			'tab'    => 'konfiguration',
		);

		$secret = $voll ? $this->secretablauf->ablauf( false ) : null;
		if ( null === $secret ) {
			$wert = __( 'Ablauf unbekannt', 'hbaes-azuresync' );
		} elseif ( $secret['tage'] < 0 ) {
			$wert = __( 'Abgelaufen', 'hbaes-azuresync' );
		} else {
			/* translators: %d: Anzahl Tage */
			$wert = sprintf( _n( 'Noch %d Tag', 'Noch %d Tage', (int) $secret['tage'], 'hbaes-azuresync' ), (int) $secret['tage'] );
		}
		$kacheln[] = array(
			'titel'  => __( 'Client-Secret', 'hbaes-azuresync' ),
			'wert'   => $wert,
			'zusatz' => null === $secret ? '' : wp_date( (string) get_option( 'date_format' ), (int) $secret['ende'] ),
			'stufe'  => null === $secret ? 'neutral' : ( $secret['tage'] < 0 ? 'fehler' : ( $secret['tage'] <= SecretAblauf::warntage() ? 'warnung' : 'ok' ) ),
			'tab'    => 'konfiguration',
		);

		$letzter = $this->protokoll->letzte( 1 )[0] ?? null;
		$naechst = wp_next_scheduled( Plugin::CRON_HOOK );
		$wert    = __( 'Noch keiner', 'hbaes-azuresync' );
		$zusatz  = __( 'Kein Intervall eingestellt', 'hbaes-azuresync' );
		if ( null !== $letzter ) {
			/* translators: %s: Zeitspanne, z. B. „5 Minuten“ */
			$wert = sprintf( __( 'vor %s', 'hbaes-azuresync' ), human_time_diff( (int) strtotime( $letzter->zeitpunkt . ' UTC' ) ) ) . ' · ' . self::status_text( (string) $letzter->status );
		}
		if ( $naechst ) {
			/* translators: %s: Datum und Uhrzeit */
			$zusatz = sprintf( __( 'Nächster: %s', 'hbaes-azuresync' ), wp_date( 'd.m. H:i', $naechst ) );
		}
		$kacheln[] = array(
			'titel'  => __( 'Letzter Abgleich', 'hbaes-azuresync' ),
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
			'titel'  => __( 'E-Mail', 'hbaes-azuresync' ),
			'wert'   => $aktiv ? __( 'Über Microsoft Graph', 'hbaes-azuresync' ) : __( 'Server (WordPress)', 'hbaes-azuresync' ),
			'zusatz' => $aktiv
				? implode(
					' · ',
					array_filter(
						array(
							$werte['mail_wiederholen'] ? __( 'Wiederholung an', 'hbaes-azuresync' ) : '',
							$smtp ? __( 'SMTP-Ausweichweg', 'hbaes-azuresync' ) : '',
						)
					)
				)
				: '',
			'stufe'  => $aktiv ? 'ok' : 'neutral',
			'tab'    => 'mail',
		);

		$offen = $this->mailprotokoll->anzahl_nicht_zugestellt();
		$wert  = __( 'Keine', 'hbaes-azuresync' );
		if ( $offen > 0 ) {
			/* translators: %d: Anzahl Mails */
			$wert = sprintf( _n( '%d Mail', '%d Mails', $offen, 'hbaes-azuresync' ), $offen );
		}
		$kacheln[] = array(
			'titel'  => __( 'Nicht zugestellt', 'hbaes-azuresync' ),
			'wert'   => $wert,
			'zusatz' => $offen > 0 ? __( 'Ansehen und erneut senden', 'hbaes-azuresync' ) : '',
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
			'erfolg'        => __( 'erfolgreich', 'hbaes-azuresync' ),
			'teilweise'     => __( 'teilweise', 'hbaes-azuresync' ),
			'fehler'        => __( 'Fehler', 'hbaes-azuresync' ),
			'uebersprungen' => __( 'übersprungen', 'hbaes-azuresync' ),
		)[ $status ] ?? $status;
	}

	/**
	 * Statusübersicht über den Tabs.
	 *
	 * @return void
	 */
	private function status_anzeigen(): void {
		$stufen = array(
			'ok'      => __( 'In Ordnung', 'hbaes-azuresync' ),
			'warnung' => __( 'Achtung', 'hbaes-azuresync' ),
			'fehler'  => __( 'Problem', 'hbaes-azuresync' ),
			'neutral' => __( 'Hinweis', 'hbaes-azuresync' ),
		);
		echo '<ul class="hbaes-azuresync-status" aria-label="' . esc_attr__( 'Status', 'hbaes-azuresync' ) . '">';
		foreach ( $this->status_kacheln() as $kachel ) {
			printf(
				'<li class="hbaes-azuresync-status-%1$s"><a href="%2$s"><span class="hbaes-azuresync-status-titel">%3$s</span><span class="screen-reader-text">%4$s: </span><strong>%5$s</strong><span class="hbaes-azuresync-status-zusatz">%6$s</span></a></li>',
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
		$schluessel = 'hbaes_azuresync_ergebnis_' . get_current_user_id();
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
					? ( $ergebnis['probelauf'] ? __( 'Probelauf (nur Gruppen):', 'hbaes-azuresync' ) : __( 'Gruppenabgleich:', 'hbaes-azuresync' ) )
					: ( $ergebnis['probelauf'] ? __( 'Probelauf:', 'hbaes-azuresync' ) : __( 'Synchronisierung:', 'hbaes-azuresync' ) )
			),
			esc_html(
				! empty( $ergebnis['nur_gruppen'] ) ? '' : sprintf(
					/* translators: 1: angelegt, 2: aktualisiert, 3: deaktiviert, 4: reaktiviert, 5: gelöscht, 6: unverändert */
					__( '%1$d angelegt, %2$d aktualisiert, %3$d deaktiviert, %4$d reaktiviert, %5$d gelöscht, %6$d unverändert.', 'hbaes-azuresync' ),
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
			echo '<p>' . esc_html__( 'Noch keine Einträge.', 'hbaes-azuresync' ) . '</p>';
			return;
		}
		?>
		<table class="widefat striped">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Zeitpunkt', 'hbaes-azuresync' ); ?></th>
					<th><?php esc_html_e( 'Auslöser', 'hbaes-azuresync' ); ?></th>
					<th><?php esc_html_e( 'Status', 'hbaes-azuresync' ); ?></th>
					<th><?php esc_html_e( 'Angelegt', 'hbaes-azuresync' ); ?></th>
					<th><?php esc_html_e( 'Aktualisiert', 'hbaes-azuresync' ); ?></th>
					<th><?php esc_html_e( 'Deaktiviert', 'hbaes-azuresync' ); ?></th>
					<th><?php esc_html_e( 'Reaktiviert', 'hbaes-azuresync' ); ?></th>
					<th><?php esc_html_e( 'Gelöscht', 'hbaes-azuresync' ); ?></th>
					<th><?php esc_html_e( 'Unverändert', 'hbaes-azuresync' ); ?></th>
					<th><?php esc_html_e( 'Meldung', 'hbaes-azuresync' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $zeilen as $zeile ) : ?>
					<tr>
						<td><?php echo esc_html( get_date_from_gmt( $zeile->zeitpunkt, 'd.m.Y H:i:s' ) ); ?></td>
						<td><?php echo esc_html( $zeile->ausloeser ); ?></td>
						<td><?php echo esc_html( $zeile->status . ( (int) $zeile->probelauf ? ' ' . __( '(Probelauf)', 'hbaes-azuresync' ) : '' ) ); ?></td>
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
