<?php
/**
 * Übernahme der Daten aus Version 1.x („Azure-Sync“, Präfix hbaes_azuresync_).
 *
 * @package HbaesEntraSync
 */

namespace Hbaes\EntraSync;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Benennt die Daten von Version 1.x einmalig auf die neuen Bezeichner um: Optionen, Crons, Tabellen, Benutzer-Metas,
 * Rollen (azure_ → entra_) samt Zuweisungen, Block-Markup in Inhalten und den Fotoordner.
 *
 * Alte und neue Präfixe sind gleich lang (azuresync/entrasync, azure_/entra_, „Azure:“/„Entra:“). Deshalb bleiben
 * serialisierte Werte gültig, wenn sie per REPLACE() direkt in der Datenbank geändert werden.
 */
final class Migration {

	/** Merker: Version, mit der die Migration gelaufen ist. */
	public const OPTION = 'hbaes_entrasync_migriert';

	public const ALT_PRAEFIX = 'hbaes_azuresync_';

	public const NEU_PRAEFIX = 'hbaes_entrasync_';

	public const ALT_SLUG = 'hbaes-azuresync';

	public const NEU_SLUG = 'hbaes-entrasync';

	/** Präfix der Gruppen-Rollen in Version 1.x (neu: Gruppen::ROLLEN_PRAEFIX). */
	public const ALT_ROLLE = 'azure_';

	public const ALT_ROLLENNAME = 'Azure: ';

	public const NEU_ROLLENNAME = 'Entra: ';

	/** Tabellen ohne Präfix. Das Mail-Protokoll aus 1.x übernimmt Graph Mail for Microsoft Entra ID direkt. */
	private const TABELLEN = array( 'protokoll' );

	/** Basename der Version 1.x (anderer Ordner, wird von einer hochgeladenen 2.x nicht ersetzt). */
	public const ALT_PLUGIN = 'hbaes-azuresync/hbaes-azuresync.php';

	/** Merker für den einmaligen Hinweis, dass die Version 1.x deaktiviert wurde. */
	public const OPTION_HINWEIS = 'hbaes_entrasync_alt_deaktiviert';

	/**
	 * Konstruktor.
	 *
	 * @param Protokoll $protokoll Legt die neuen Tabellen an.
	 */
	public function __construct( private readonly Protokoll $protokoll ) {
	}

	/**
	 * Führt die Migration aus, wenn sie auf dieser Site noch nicht gelaufen ist (plugins_loaded, Aktivierung).
	 *
	 * Eine noch aktive Version 1.x wird vorher still deaktiviert (ohne ihren Deaktivierungs-Hook, der die Crons
	 * löschen würde, die die Migration übernimmt). Liefen beide, legte die 1.x ihre Tabellen, Optionen und Rollen
	 * neu an. Bei plugins_loaded ist die 1.x in diesem Aufruf schon geladen und ihre Hooks laufen noch, deshalb
	 * folgt die Migration dann erst im nächsten Aufruf. Bei der Aktivierung sind ihre plugins_loaded-Hooks schon
	 * gelaufen, dort wird sofort migriert.
	 *
	 * @param bool $sofort Auch nach dem Deaktivieren der 1.x gleich migrieren (Aktivierung).
	 * @return void
	 */
	public function bei_bedarf( bool $sofort = false ): void {
		if ( $this->alte_version_deaktivieren() && ! $sofort ) {
			return;
		}
		if ( get_option( self::OPTION ) ) {
			return;
		}
		$this->ausfuehren();
	}

	/**
	 * Ob die Version 1.x auf dieser Site oder netzwerkweit aktiv ist.
	 *
	 * @return bool
	 */
	public function alte_version_aktiv(): bool {
		if ( in_array( self::ALT_PLUGIN, (array) get_option( 'active_plugins', array() ), true ) ) {
			return true;
		}
		return is_multisite() && array_key_exists( self::ALT_PLUGIN, (array) get_site_option( 'active_sitewide_plugins', array() ) );
	}

	/**
	 * Deaktiviert eine aktive Version 1.x still und merkt sich den Hinweis dazu.
	 *
	 * @return bool Ob sie aktiv war.
	 */
	private function alte_version_deaktivieren(): bool {
		if ( ! $this->alte_version_aktiv() ) {
			return false;
		}
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		deactivate_plugins( self::ALT_PLUGIN, true );
		update_option( self::OPTION_HINWEIS, 1, false );
		return true;
	}

	/**
	 * Einmaliger Hinweis im Backend, dass die Version 1.x deaktiviert wurde (admin_notices).
	 *
	 * @return void
	 */
	public function hinweis(): void {
		if ( ! get_option( self::OPTION_HINWEIS ) || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		delete_option( self::OPTION_HINWEIS );
		printf(
			'<div class="notice notice-info is-dismissible"><p>%s</p></div>',
			esc_html__( 'Sync for Microsoft Entra ID: Die alte Version 1.x („Azure-Sync“, Ordner hbaes-azuresync) wurde deaktiviert, ihre Daten und Einstellungen wurden übernommen. Der alte Eintrag kann unter Plugins gelöscht werden.', 'hbaes-entrasync' )
		);
	}

	/**
	 * Übernimmt alle Daten mit alten Bezeichnern. Mehrfach aufrufbar, ohne alte Daten passiert nichts.
	 *
	 * Den Merker setzt sie nur, wenn alle Tabellen übernommen wurden, sonst versucht sie es beim nächsten Laden erneut.
	 *
	 * @return array<string, int|bool> Zähler je Schritt und `fertig`.
	 */
	public function ausfuehren(): array {
		$ergebnis = array(
			'optionen'  => $this->optionen(),
			'crons'     => $this->crons(),
			'rollen'    => $this->rollen(),
			'metas'     => $this->metas(),
			'adressen'  => $this->sperradressen(),
			'beitraege' => $this->beitraege(),
			'fotos'     => $this->fotoordner() ? 1 : 0,
			'plugins'   => $this->aktive_plugins() ? 1 : 0,
		);
		wp_cache_flush();

		$tabellen             = $this->tabellen();
		$ergebnis['tabellen'] = $tabellen['tabellen'];
		$ergebnis['zeilen']   = $tabellen['zeilen'];
		$ergebnis['fertig']   = $tabellen['fertig'];
		if ( $tabellen['fertig'] ) {
			update_option( self::OPTION, HBAES_ENTRASYNC_VERSION, false );
		}
		return $ergebnis;
	}

	/**
	 * Optionen umbenennen. Transients (Caches, Token) und die alte Schema-Version werden gelöscht.
	 *
	 * @return int Umbenannte Optionen.
	 */
	private function optionen(): int {
		global $wpdb;
		$alt = $wpdb->esc_like( self::ALT_PRAEFIX ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- einmalige Migration.
		$namen  = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT option_name FROM %i WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s',
				$wpdb->options,
				$alt,
				$wpdb->esc_like( '_transient_' . self::ALT_PRAEFIX ) . '%',
				$wpdb->esc_like( '_transient_timeout_' . self::ALT_PRAEFIX ) . '%'
			)
		);
		$anzahl = 0;
		foreach ( $namen as $name ) {
			if ( ! str_starts_with( $name, self::ALT_PRAEFIX ) || self::ALT_PRAEFIX . 'schema_version' === $name ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->delete( $wpdb->options, array( 'option_name' => $name ) );
				continue;
			}
			$neu = self::NEU_PRAEFIX . substr( $name, strlen( self::ALT_PRAEFIX ) );
			// Der alte Wert gilt: Eine schon vorhandene neue Option (z. B. leer angelegt) wird ersetzt.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->delete( $wpdb->options, array( 'option_name' => $neu ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$anzahl += (int) $wpdb->update( $wpdb->options, array( 'option_name' => $neu ), array( 'option_name' => $name ) );
		}
		if ( $namen ) {
			wp_cache_flush();
		}
		return $anzahl;
	}

	/**
	 * Geplante Cron-Ereignisse auf die neuen Hook-Namen umhängen (Zeitpunkt und Argumente bleiben).
	 *
	 * @return int Umgehängte Ereignisse.
	 */
	private function crons(): int {
		$crons = _get_cron_array();
		$neu   = array();
		$zahl  = 0;
		foreach ( $crons as $zeit => $hooks ) {
			foreach ( (array) $hooks as $hook => $ereignisse ) {
				if ( str_starts_with( (string) $hook, self::ALT_PRAEFIX ) ) {
					$hook  = self::NEU_PRAEFIX . substr( (string) $hook, strlen( self::ALT_PRAEFIX ) );
					$zahl += count( (array) $ereignisse );
				}
				$neu[ $zeit ][ $hook ] = array_merge( $neu[ $zeit ][ $hook ] ?? array(), (array) $ereignisse );
			}
		}
		if ( $zahl ) {
			_set_cron_array( $neu );
		}
		return $zahl;
	}

	/**
	 * Gruppen-Rollen azure_… / „Azure: …“ in entra_… / „Entra: …“ umbenennen (Rechte bleiben).
	 *
	 * @return int Umbenannte Rollen.
	 */
	private function rollen(): int {
		global $wpdb;
		$option = $wpdb->get_blog_prefix() . 'user_roles';
		$rollen = get_option( $option );
		if ( ! is_array( $rollen ) ) {
			return 0;
		}
		$neu  = array();
		$zahl = 0;
		foreach ( $rollen as $slug => $rolle ) {
			if ( str_starts_with( (string) $slug, self::ALT_ROLLE ) ) {
				$slug = Gruppen::ROLLEN_PRAEFIX . substr( (string) $slug, strlen( self::ALT_ROLLE ) );
				if ( isset( $rolle['name'] ) && str_starts_with( (string) $rolle['name'], self::ALT_ROLLENNAME ) ) {
					$rolle['name'] = self::NEU_ROLLENNAME . substr( (string) $rolle['name'], strlen( self::ALT_ROLLENNAME ) );
				}
				++$zahl;
			}
			$neu[ $slug ] = $rolle;
		}
		if ( $zahl ) {
			update_option( $option, $neu );
			// Rollenobjekt neu laden, damit spätere Aufrufe die neuen Slugs kennen.
			wp_roles()->for_site();
		}
		return $zahl;
	}

	/**
	 * Benutzer-Metas: Schlüssel umbenennen, Rollen in Capabilities und gemerkten Rollen, Fotopfad und die sid in den
	 * Sitzungen anpassen.
	 *
	 * @return int Geänderte Zeilen.
	 */
	private function metas(): int {
		global $wpdb;
		$zahl = 0;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- einmalige Migration.
		$zahl        += (int) $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET meta_key = REPLACE(meta_key, %s, %s) WHERE meta_key LIKE %s',
				$wpdb->usermeta,
				self::ALT_PRAEFIX,
				self::NEU_PRAEFIX,
				$wpdb->esc_like( self::ALT_PRAEFIX ) . '%'
			)
		);
		$rollen_metas = array(
			$wpdb->get_blog_prefix() . 'capabilities',
			Synchronisierung::META_ROLLEN,
			Synchronisierung::META_GESPERRT_ROLLEN,
		);
		foreach ( $rollen_metas as $schluessel ) {
			$zahl += (int) $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET meta_value = REPLACE(meta_value, %s, %s) WHERE meta_key = %s AND meta_value LIKE %s',
					$wpdb->usermeta,
					'"' . self::ALT_ROLLE,
					'"' . Gruppen::ROLLEN_PRAEFIX,
					$schluessel,
					'%' . $wpdb->esc_like( '"' . self::ALT_ROLLE ) . '%'
				)
			);
		}
		$ersetzungen = array(
			Profilfoto::META_DATEI => array( self::ALT_SLUG . '/', self::NEU_SLUG . '/' ),
			'session_tokens'       => array( self::ALT_PRAEFIX . 'sid', self::NEU_PRAEFIX . 'sid' ),
		);
		foreach ( $ersetzungen as $schluessel => $paar ) {
			$zahl += (int) $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET meta_value = REPLACE(meta_value, %s, %s) WHERE meta_key = %s AND meta_value LIKE %s',
					$wpdb->usermeta,
					$paar[0],
					$paar[1],
					$schluessel,
					'%' . $wpdb->esc_like( $paar[0] ) . '%'
				)
			);
		}
		// phpcs:enable
		return $zahl;
	}

	/**
	 * Sperradressen gesperrter Benutzer (deaktiviert-<ID>@azuresync.invalid → @entrasync.invalid), damit Plugin und
	 * werkzeuge/entsperren.php sie weiter erkennen.
	 *
	 * @return int Geänderte Benutzer.
	 */
	private function sperradressen(): int {
		global $wpdb;
		$zahl = (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- einmalige Migration.
			$wpdb->prepare(
				'UPDATE %i SET user_email = REPLACE(user_email, %s, %s) WHERE user_email LIKE %s',
				$wpdb->users,
				'@azuresync.invalid',
				'@entrasync.invalid',
				$wpdb->esc_like( 'deaktiviert-' ) . '%' . $wpdb->esc_like( '@azuresync.invalid' )
			)
		);
		return $zahl;
	}

	/**
	 * Block-Markup in Beiträgen, Seiten, Vorlagen und Revisionen (wp:hbaes-azuresync/…, Klassen) umbenennen.
	 *
	 * @return int Geänderte Beiträge.
	 */
	private function beitraege(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- einmalige Migration.
		return (int) $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET post_content = REPLACE(post_content, %s, %s) WHERE post_content LIKE %s',
				$wpdb->posts,
				self::ALT_SLUG,
				self::NEU_SLUG,
				'%' . $wpdb->esc_like( self::ALT_SLUG ) . '%'
			)
		);
	}

	/**
	 * Fotoordner uploads/hbaes-azuresync → uploads/hbaes-entrasync.
	 *
	 * @return bool Umbenannt.
	 */
	private function fotoordner(): bool {
		$basis = trailingslashit( wp_get_upload_dir()['basedir'] );
		$alt   = $basis . self::ALT_SLUG;
		$neu   = $basis . self::NEU_SLUG;
		if ( ! is_dir( $alt ) || file_exists( $neu ) ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Ordner auf demselben Datenträger, kein WP_Filesystem nötig.
		return rename( $alt, $neu );
	}

	/**
	 * Den alten Eintrag hbaes-azuresync/hbaes-azuresync.php aus den aktiven Plugins entfernen (Datei gibt es nicht mehr).
	 *
	 * @return bool Entfernt.
	 */
	private function aktive_plugins(): bool {
		$aktiv = (array) get_option( 'active_plugins', array() );
		$alt   = self::ALT_SLUG . '/' . self::ALT_SLUG . '.php';
		if ( ! in_array( $alt, $aktiv, true ) ) {
			return false;
		}
		update_option( 'active_plugins', array_values( array_diff( $aktiv, array( $alt ) ) ) );
		return true;
	}

	/**
	 * Tabellen übernehmen. RENAME TABLE kennt die SQLite-Integration nicht (ALTER TABLE … RENAME bleibt dort ohne
	 * Wirkung), deshalb: neue Tabellen per dbDelta() anlegen, Zeilen mit INSERT … SELECT kopieren, alte löschen.
	 *
	 * @return array{tabellen: int, zeilen: int, fertig: bool}
	 */
	private function tabellen(): array {
		global $wpdb;
		$ergebnis = array(
			'tabellen' => 0,
			'zeilen'   => 0,
			'fertig'   => true,
		);
		$this->protokoll->tabelle_anlegen();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- einmalige Migration.
		foreach ( self::TABELLEN as $name ) {
			$alt = $wpdb->prefix . self::ALT_PRAEFIX . $name;
			$neu = $wpdb->prefix . self::NEU_PRAEFIX . $name;
			if ( $alt !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $alt ) ) ) ) {
				continue;
			}
			if ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $neu ) ) > 0 ) {
				// Die neue Tabelle hat schon Einträge: nichts überschreiben, die alte bleibt zur Prüfung stehen.
				$ergebnis['fertig'] = false;
				continue;
			}
			$spalten = array_values(
				array_intersect(
					$wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $alt ) ),
					$wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $neu ) )
				)
			);
			if ( ! $spalten ) {
				$ergebnis['fertig'] = false;
				continue;
			}
			$liste  = implode( ', ', array_fill( 0, count( $spalten ), '%i' ) );
			$zeilen = $wpdb->query(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $liste besteht nur aus %i-Platzhaltern.
				$wpdb->prepare( "INSERT INTO %i ({$liste}) SELECT {$liste} FROM %i", array_merge( array( $neu ), $spalten, $spalten, array( $alt ) ) )
			);
			if ( false === $zeilen ) {
				$ergebnis['fertig'] = false;
				continue;
			}
			$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $alt ) );
			++$ergebnis['tabellen'];
			$ergebnis['zeilen'] += (int) $zeilen;
		}
		// phpcs:enable
		return $ergebnis;
	}
}
