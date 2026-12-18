<?php
/**
 * Einstiegspunkt: baut die Dienste und registriert alle Hooks.
 *
 * @package HbaesEntraSync
 */

namespace Hbaes\EntraSync;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Singleton mit den gemeinsam genutzten Diensten.
 */
final class Plugin {

	/** Name des WP-Cron-Hooks für den zeitgesteuerten Abgleich. */
	public const CRON_HOOK = 'hbaes_entrasync_cron';

	/** Täglicher Cron zum Aufräumen des Protokolls (unabhängig vom Sync-Intervall). */
	public const AUFRAEUMEN_HOOK = 'hbaes_entrasync_protokoll_aufraeumen';

	/** Einmaliger Cron: Nachlauf eines Abgleichs, den Graph wegen Drosselung abgebrochen hat. */
	public const NACHLAUF_HOOK = 'hbaes_entrasync_nachlauf';

	/** Einmaliger Cron: Nachlauf eines Gruppenabgleichs, den Graph wegen Drosselung abgebrochen hat. */
	public const NACHLAUF_GRUPPEN_HOOK = 'hbaes_entrasync_nachlauf_gruppen';

	/** Cron-Hook (einmalig, Argument Benutzer-ID): Einzelabgleich nach Abbruch wegen Drosselung. */
	public const NACHLAUF_BENUTZER_HOOK = 'hbaes_entrasync_nachlauf_benutzer';

	/** Cron der Mail-Wiederholung aus 2.x (jetzt in Graph Mail for Microsoft Entra ID), nur noch zum Entfernen. */
	private const ALTER_MAIL_HOOK = 'hbaes_entrasync_mail_wiederholen';

	/** Ordner unter uploads/, in den die Deinstallation das Entsperr-Skript kopiert. */
	public const ENTSPERREN_ORDNER = 'hbaes-entrasync-entsperren';

	/** Slug der Blockkategorie für alle Blöcke des Plugins. */
	public const BLOCKKATEGORIE = 'hbaes-entrasync';

	/**
	 * Einzige Instanz.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instanz = null;

	/**
	 * Zugriff auf die Einstellungen.
	 *
	 * @var Einstellungen
	 */
	public readonly Einstellungen $einstellungen;

	/**
	 * Protokolltabelle.
	 *
	 * @var Protokoll
	 */
	public readonly Protokoll $protokoll;

	/**
	 * Client für Microsoft Graph.
	 *
	 * @var GraphClient
	 */
	public readonly GraphClient $graph;

	/**
	 * Abgleich mit Entra ID.
	 *
	 * @var Synchronisierung
	 */
	public readonly Synchronisierung $synchronisierung;

	/**
	 * Zusätzliche Profilfelder (Telefon, Position, Abteilung, Adresse, Manager).
	 *
	 * @var Profilfelder
	 */
	public readonly Profilfelder $profilfelder;

	/**
	 * Schutz der gesperrten Rollen (Profil, Massenaktionen, Code).
	 *
	 * @var Rollenschutz
	 */
	public readonly Rollenschutz $rollenschutz;

	/**
	 * Profilfoto als Avatar.
	 *
	 * @var Profilfoto
	 */
	public readonly Profilfoto $profilfoto;

	/**
	 * Gruppen als Rollen.
	 *
	 * @var Gruppen
	 */
	public readonly Gruppen $gruppen;

	/**
	 * Anmeldung mit Microsoft (SSO).
	 *
	 * @var Sso
	 */
	public readonly Sso $sso;

	/**
	 * Gutenberg-Block „Entra-Profil“.
	 *
	 * @var Profilblock
	 */
	public readonly Profilblock $profilblock;

	/**
	 * Gutenberg-Block „Entra-Profilliste“.
	 *
	 * @var Profilliste
	 */
	public readonly Profilliste $profilliste;

	/**
	 * Block „Entra-Anmeldung“.
	 *
	 * @var Anmeldeblock
	 */
	public readonly Anmeldeblock $anmeldeblock;

	/**
	 * Ablauf des Client-Secrets.
	 *
	 * @var SecretAblauf
	 */
	public readonly SecretAblauf $secretablauf;

	/**
	 * Erscheinungsbild der Anmeldeseite.
	 *
	 * @var Loginseite
	 */
	public readonly Loginseite $loginseite;

	/**
	 * Zusammenfassung per E-Mail.
	 *
	 * @var Bericht
	 */
	public readonly Bericht $bericht;

	/**
	 * Übernahme der Daten aus Version 1.x.
	 *
	 * @var Migration
	 */
	public readonly Migration $migration;

	/**
	 * Erzeugt die Dienste (keine Hooks, keine Datenbankzugriffe).
	 */
	private function __construct() {
		$this->einstellungen    = new Einstellungen();
		$this->protokoll        = new Protokoll();
		$this->graph            = new GraphClient( $this->einstellungen );
		$this->profilfelder     = new Profilfelder( $this->einstellungen );
		$this->rollenschutz     = new Rollenschutz( $this->profilfelder );
		$this->profilfoto       = new Profilfoto( $this->einstellungen, $this->graph );
		$this->gruppen          = new Gruppen( $this->einstellungen, $this->graph );
		$this->synchronisierung = new Synchronisierung( $this->einstellungen, $this->graph, $this->protokoll, $this->profilfelder, $this->profilfoto, $this->gruppen );
		$this->sso              = new Sso( $this->einstellungen, $this->graph, $this->synchronisierung );
		$this->profilblock      = new Profilblock();
		$this->profilliste      = new Profilliste();
		$this->anmeldeblock     = new Anmeldeblock();
		$this->secretablauf     = new SecretAblauf( $this->einstellungen, $this->graph );
		$this->loginseite       = new Loginseite( $this->einstellungen );
		$this->bericht          = new Bericht( $this->einstellungen, $this->protokoll, $this->secretablauf );
		$this->migration        = new Migration( $this->protokoll );
	}

	/**
	 * Liefert die einzige Instanz.
	 *
	 * @return self
	 */
	public static function instanz(): self {
		return self::$instanz ??= new self();
	}

	/**
	 * Registriert alle Hooks.
	 *
	 * @return void
	 */
	public function starten(): void {
		// Der Aktivierungs-Hook läuft bei Updates nicht, deshalb Migration (Daten aus 1.x) und Schema hier nachziehen.
		add_action( 'plugins_loaded', array( $this->migration, 'bei_bedarf' ), 5 );
		add_action( 'admin_notices', array( $this->migration, 'hinweis' ) );
		add_action( 'plugins_loaded', array( $this->protokoll, 'schema_aktualisieren' ) );

		add_action(
			self::CRON_HOOK,
			function (): void {
				$this->synchronisierung->ausfuehren( 'cron' );
			}
		);

		// Protokoll täglich aufräumen. Der Termin wird nachgeplant, falls er fehlt (z. B. nach einem Update ohne
		// Reaktivierung).
		add_action( self::AUFRAEUMEN_HOOK, array( $this->protokoll, 'aufraeumen' ) );

		// Nachlauf nach Abbruch wegen Drosselung (geplant von Synchronisierung::nachlauf_planen()).
		add_action(
			self::NACHLAUF_HOOK,
			function (): void {
				$this->synchronisierung->ausfuehren( 'nachlauf' );
			}
		);
		add_action(
			self::NACHLAUF_GRUPPEN_HOOK,
			function (): void {
				$this->synchronisierung->gruppen_ausfuehren( 'nachlauf' );
			}
		);
		add_action( self::NACHLAUF_BENUTZER_HOOK, array( $this->synchronisierung, 'benutzer_nachlauf' ) );
		// Button „Jetzt synchronisieren“ läuft im Hintergrund (geplant von Synchronisierung::hintergrund_starten()).
		add_action( Synchronisierung::HINTERGRUND_HOOK, array( $this->synchronisierung, 'hintergrund_ausfuehren' ), 10, 3 );
		add_action( 'init', array( $this, 'aufraeumen_planen' ) );

		// Intervall geändert → Cron neu planen.
		add_action( 'add_option_' . Einstellungen::OPTION, array( $this, 'cron_planen' ), 10, 0 );
		add_action( 'update_option_' . Einstellungen::OPTION, array( $this, 'cron_planen' ), 10, 0 );

		( new Ereignisse( $this->einstellungen, $this->synchronisierung ) )->registrieren();
		$this->profilfoto->registrieren();
		$this->rollenschutz->registrieren();
		$this->sso->registrieren();
		$this->profilblock->registrieren();
		$this->profilliste->registrieren();
		$this->anmeldeblock->registrieren();
		add_filter( 'block_categories_all', array( self::class, 'blockkategorie' ) );
		$this->secretablauf->registrieren();
		$this->loginseite->registrieren();
		$this->bericht->registrieren();

		// Übersetzungen aus languages/ lädt WordPress ab 6.8 selbst über „Domain Path“ im Plugin-Header (Quellsprache ist Deutsch).

		if ( is_admin() ) {
			( new Admin\Einstellungsseite( $this->einstellungen, $this->synchronisierung, $this->protokoll, $this->graph, $this->secretablauf ) )->registrieren();
			( new Admin\Mailhinweis( $this->einstellungen ) )->registrieren();
			$this->profilfelder->registrieren();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'entrasync', new Cli( $this->einstellungen, $this->synchronisierung, $this->protokoll, $this->secretablauf ) );
		}
	}

	/**
	 * Aktivierung: Tabelle anlegen, Option ohne Autoload anlegen, Cron planen.
	 *
	 * @return void
	 */
	public function aktivieren(): void {
		// Zuerst die Daten aus 1.x übernehmen, sonst entstünden leere neue Tabellen und Optionen daneben.
		$this->migration->bei_bedarf( true );
		$this->protokoll->tabelle_anlegen();
		add_option( Einstellungen::OPTION, array(), '', false );
		$this->cron_planen();
		$this->aufraeumen_planen();
		$this->bericht->planen();
	}

	/**
	 * Deaktivierung: Cron entfernen (Daten bleiben erhalten).
	 *
	 * @return void
	 */
	public function deaktivieren(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_clear_scheduled_hook( self::AUFRAEUMEN_HOOK );
		wp_clear_scheduled_hook( self::NACHLAUF_HOOK );
		wp_clear_scheduled_hook( self::NACHLAUF_GRUPPEN_HOOK );
		wp_unschedule_hook( self::NACHLAUF_BENUTZER_HOOK );
		wp_unschedule_hook( Synchronisierung::HINTERGRUND_HOOK );
		wp_clear_scheduled_hook( Bericht::HOOK );
		wp_clear_scheduled_hook( self::ALTER_MAIL_HOOK );
	}

	/**
	 * Plant das tägliche Aufräumen des Protokolls, falls es noch nicht geplant ist.
	 *
	 * @return void
	 */
	public function aufraeumen_planen(): void {
		if ( ! wp_next_scheduled( self::AUFRAEUMEN_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::AUFRAEUMEN_HOOK );
		}
	}

	/**
	 * Plant den Cron-Hook passend zum eingestellten Intervall ('aus' = kein Cron).
	 *
	 * @return void
	 */
	public function cron_planen(): void {
		$intervall = (string) $this->einstellungen->wert( 'intervall' );
		$geplant   = wp_get_scheduled_event( self::CRON_HOOK );
		if ( $geplant && $geplant->schedule === $intervall ) {
			return;
		}
		wp_clear_scheduled_hook( self::CRON_HOOK );
		if ( 'aus' !== $intervall ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, $intervall, self::CRON_HOOK );
		}
	}

	/**
	 * Deinstallation: Cron, Tabelle, Optionen, Token und Benutzer-Metadaten entfernen.
	 * Die angelegten WordPress-Benutzer bleiben bestehen. Ist „Deaktivierte Benutzer ohne Inhalte löschen“ an, werden
	 * diese vorher gelöscht (danach wären sie nicht mehr als deaktiviert erkennbar). Die übrigen deaktivierten Benutzer
	 * werden gesperrt (zufälliges Passwort, unbrauchbare E-Mail-Adresse).
	 *
	 * @return void
	 */
	public function deinstallieren(): void {
		if ( $this->einstellungen->wert( 'deaktivierte_loeschen' ) ) {
			$this->synchronisierung->deaktivierte_loeschen( false );
		}
		// Ohne Plugin gibt es keine Anmeldesperre mehr: übrige Deaktivierte dauerhaft sperren. Ihre Spur
		// (META_GESPERRT_*) bleibt stehen, damit eine Neuinstallation sie wieder verknüpft statt doppelt anlegt.
		$this->synchronisierung->deaktivierte_sperren();
		// Das Entsperr-Skript verschwindet mit dem Plugin-Ordner: für übrige Gesperrte nach uploads/ kopieren.
		$this->entsperren_sichern();
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_clear_scheduled_hook( self::AUFRAEUMEN_HOOK );
		wp_clear_scheduled_hook( self::NACHLAUF_HOOK );
		wp_clear_scheduled_hook( self::NACHLAUF_GRUPPEN_HOOK );
		wp_unschedule_hook( self::NACHLAUF_BENUTZER_HOOK );
		wp_unschedule_hook( Synchronisierung::HINTERGRUND_HOOK );
		delete_transient( Synchronisierung::HINTERGRUND_MERKER );
		wp_clear_scheduled_hook( Bericht::HOOK );
		wp_clear_scheduled_hook( self::ALTER_MAIL_HOOK );
		delete_transient( $this->graph->token_schluessel() );
		delete_transient( $this->graph->signaturschluessel_transient() );
		delete_transient( Admin\Einstellungsseite::TRANSIENT_GRUPPEN );
		$this->secretablauf->zuruecksetzen();
		delete_option( SecretAblauf::OPTION_ERINNERT );
		$this->protokoll->tabelle_loeschen();
		$this->protokoll->alte_mailtabellen_loeschen();
		delete_option( Einstellungen::OPTION );
		delete_option( Protokoll::OPTION_SCHEMA );
		delete_option( Migration::OPTION );
		delete_option( Migration::OPTION_HINWEIS );
		delete_option( Admin\Mailhinweis::OPTION );
		delete_option( Synchronisierung::SPERRE );
		$this->profilfoto->ordner_loeschen();
		$this->gruppen->alle_entfernen();
		$metas = array(
			Synchronisierung::META_OBJEKT_ID,
			Synchronisierung::META_DEAKTIVIERT,
			Synchronisierung::META_DEAKTIVIERT_SEIT,
			Synchronisierung::META_ROLLEN,
			Profilfoto::META_DATEI,
			Profilfoto::META_ETAG,
			Profilfoto::META_GEPRUEFT,
			Sso::META_SID,
		);
		foreach ( array_keys( Profilfelder::FELDER ) as $feld ) {
			$metas[] = Profilfelder::meta_schluessel( $feld );
		}
		foreach ( $metas as $schluessel ) {
			delete_metadata( 'user', 0, $schluessel, '', true );
		}
	}

	/**
	 * Kopiert werkzeuge/entsperren.php nach uploads/<ENTSPERREN_ORDNER>/, wenn es gesperrte Benutzer gibt (bei der
	 * Deinstallation, die den Plugin-Ordner löscht). Der Ordner bekommt eine index.php und eine .htaccess gegen Aufrufe
	 * aus dem Browser, das Skript selbst läuft ohnehin nur über WP-CLI.
	 *
	 * @param bool $immer Auch ohne gesperrte Benutzer kopieren.
	 * @return string Absoluter Pfad der Kopie, '' wenn nichts kopiert wurde.
	 */
	public function entsperren_sichern( bool $immer = false ): string {
		if ( ! $immer && ! Synchronisierung::gesperrte() ) {
			return '';
		}
		$basis = wp_upload_dir( null, false );
		if ( ! empty( $basis['error'] ) ) {
			return '';
		}
		$ordner = trailingslashit( $basis['basedir'] ) . self::ENTSPERREN_ORDNER;
		// Nicht HBAES_ENTRASYNC_DIR: uninstall.php lädt die Hauptdatei nicht, die Konstante fehlt dort.
		$quelle = dirname( __DIR__ ) . '/werkzeuge/entsperren.php';
		$ziel   = $ordner . '/entsperren.php';
		if ( ! is_readable( $quelle ) || ! wp_mkdir_p( $ordner ) || ! copy( $quelle, $ziel ) ) {
			return '';
		}
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- kleine Schutzdateien, kein WP_Filesystem nötig.
		file_put_contents( $ordner . '/index.php', "<?php\n// Silence is golden.\n" );
		file_put_contents( $ordner . '/.htaccess', "Require all denied\n" );
		// phpcs:enable
		return $ziel;
	}

	/**
	 * Eigene Kategorie „Sync for Microsoft Entra ID“ im Block-Inserter für alle Blöcke des Plugins.
	 *
	 * @param array<int, array<string, mixed>> $kategorien Vorhandene Kategorien.
	 * @return array<int, array<string, mixed>>
	 */
	public static function blockkategorie( array $kategorien ): array {
		if ( in_array( self::BLOCKKATEGORIE, array_column( $kategorien, 'slug' ), true ) ) {
			return $kategorien;
		}
		$kategorien[] = array(
			'slug'  => self::BLOCKKATEGORIE,
			'title' => __( 'Sync for Microsoft Entra ID', 'hbaes-entrasync' ),
			'icon'  => null,
		);
		return $kategorien;
	}
}
