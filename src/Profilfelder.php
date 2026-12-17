<?php
/**
 * Zusätzliche Profilfelder aus Entra ID (Telefon, Position, Abteilung, Adresse, Manager).
 *
 * @package HbaesEntraSync
 */

namespace Hbaes\EntraSync;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Speichert die Felder als Benutzer-Metas (hbaes_entrasync_<feld>) und zeigt sie schreibgeschützt im Benutzerprofil.
 */
final class Profilfelder {

	/** Präfix der Meta-Schlüssel. */
	public const PRAEFIX = 'hbaes_entrasync_';

	/** Feld im normalisierten Eintrag (GraphClient::normalisieren()) => Bezeichnung. */
	public const FELDER = array(
		'position'          => 'Position',
		'abteilung'         => 'Abteilung',
		'telefon'           => 'Telefon',
		'mobiltelefon'      => 'Mobiltelefon',
		'strasse'           => 'Straße',
		'plz'               => 'PLZ',
		'ort'               => 'Ort',
		'bundesland'        => 'Bundesland',
		'land'              => 'Land',
		'manager_objekt_id' => 'Manager (Objekt-ID)',
		'manager_name'      => 'Manager',
	);

	/** Felder mit mehreren, kommagetrennten Werten (z. B. „Vorstand, Jugend“). */
	public const MEHRFACH = array( 'abteilung' );

	/** Spalte „Entra ID“ in der Benutzerliste. */
	public const SPALTE = 'hbaes_entrasync';

	/**
	 * Konstruktor.
	 *
	 * @param Einstellungen|null $einstellungen Einstellungen (für den Hinweis auf verwaltete Rollen).
	 */
	public function __construct( private readonly ?Einstellungen $einstellungen = null ) {
	}

	/**
	 * Meta-Schlüssel eines Felds.
	 *
	 * @param string $feld Schlüssel aus FELDER.
	 * @return string
	 */
	public static function meta_schluessel( string $feld ): string {
		return self::PRAEFIX . $feld;
	}

	/**
	 * Ein gespeicherter Wert ('' wenn leer).
	 *
	 * @param int    $benutzer_id Benutzer-ID.
	 * @param string $feld        Schlüssel aus FELDER.
	 * @return string
	 */
	public static function wert( int $benutzer_id, string $feld ): string {
		return (string) get_user_meta( $benutzer_id, self::meta_schluessel( $feld ), true );
	}

	/**
	 * Werte eines Felds als Liste: bei Feldern aus MEHRFACH an Kommas getrennt, getrimmt und ohne Duplikate, sonst der
	 * einzelne Wert (leer = keine Werte).
	 *
	 * @param int    $benutzer_id Benutzer-ID.
	 * @param string $feld        Schlüssel aus FELDER.
	 * @return string[]
	 */
	public static function werte_liste( int $benutzer_id, string $feld ): array {
		return self::teilen( self::wert( $benutzer_id, $feld ), $feld );
	}

	/**
	 * Teilt einen gespeicherten Wert wie werte_liste().
	 *
	 * @param string $wert Gespeicherter Wert.
	 * @param string $feld Schlüssel aus FELDER.
	 * @return string[]
	 */
	public static function teilen( string $wert, string $feld ): array {
		$teile = in_array( $feld, self::MEHRFACH, true ) ? explode( ',', $wert ) : array( $wert );
		return array_values( array_unique( array_filter( array_map( 'trim', $teile ), static fn( string $t ): bool => '' !== $t ) ) );
	}

	/**
	 * Registriert die Anzeige im Benutzerprofil (nur Backend).
	 *
	 * @return void
	 */
	public function registrieren(): void {
		add_action( 'show_user_profile', array( $this, 'anzeigen' ) );
		add_action( 'edit_user_profile', array( $this, 'anzeigen' ) );
		add_filter( 'manage_users_columns', array( $this, 'spalte_anmelden' ) );
		add_filter( 'manage_users_custom_column', array( $this, 'spalte_inhalt' ), 10, 3 );
	}

	/**
	 * Rollen, die nur der Abgleich ändern darf (Schutz in Rollenschutz, im Profil gesperrt): die von der
	 * Rollenzuordnung verwalteten Rollen (zugeordnete und Standardrolle) und, wenn „Gruppen als Rollen“ an ist, alle
	 * Entra-Rollen. Nur bei verknüpften, aktiven Benutzern ohne Administratorrechte (die überspringt der Abgleich).
	 *
	 * @param \WP_User $benutzer Benutzer.
	 * @return string[] Rollen-Slugs.
	 */
	public function gesperrte_rollen( \WP_User $benutzer ): array {
		if ( ! $this->einstellungen || ! self::abgeglichen( $benutzer ) ) {
			return array();
		}
		$rollen = $this->einstellungen->verwaltete_rollen();
		if ( $this->einstellungen->wert( 'gruppen_als_rollen' ) ) {
			foreach ( array_keys( wp_roles()->get_names() ) as $rolle ) {
				if ( str_starts_with( (string) $rolle, Gruppen::ROLLEN_PRAEFIX ) ) {
					$rollen[] = (string) $rolle;
				}
			}
		}
		return array_values( array_unique( $rollen ) );
	}

	/**
	 * Ob der Abgleich die Rollen dieses Benutzers anfasst: verknüpft, nicht deaktiviert, kein Administrator.
	 *
	 * @param \WP_User $benutzer Benutzer.
	 * @return bool
	 */
	private static function abgeglichen( \WP_User $benutzer ): bool {
		return '' !== (string) get_user_meta( $benutzer->ID, Synchronisierung::META_OBJEKT_ID, true )
			&& ! Synchronisierung::ist_deaktiviert( $benutzer->ID )
			&& ! in_array( 'administrator', $benutzer->roles, true )
			&& ! is_super_admin( $benutzer->ID );
	}

	/**
	 * Rollen eines Benutzers, die Sync for Microsoft Entra ID verwaltet: per Rollenzuordnung (zugeordnete Rollen und Standardrolle) und
	 * die Entra-Rollen der Gruppen. Leer bei nicht verknüpften Benutzern.
	 *
	 * @param \WP_User $benutzer Benutzer.
	 * @return array{zuordnung: string[], entra: string[]}
	 */
	public function verwaltete_rollen( \WP_User $benutzer ): array {
		$leer = array(
			'zuordnung' => array(),
			'entra'     => array(),
		);
		if ( '' === (string) get_user_meta( $benutzer->ID, Synchronisierung::META_OBJEKT_ID, true ) ) {
			return $leer;
		}
		$rollen = array_map( 'strval', $benutzer->roles );
		if ( ! self::abgeglichen( $benutzer ) ) {
			// Administratoren und Deaktivierte überspringt die Rollenzuordnung.
			$leer['entra'] = array_values( array_filter( $rollen, static fn( string $r ): bool => str_starts_with( $r, Gruppen::ROLLEN_PRAEFIX ) ) );
			return $leer;
		}
		return array(
			'zuordnung' => $this->einstellungen ? array_values( array_intersect( $rollen, $this->einstellungen->verwaltete_rollen() ) ) : array(),
			'entra'     => array_values( array_filter( $rollen, static fn( string $r ): bool => str_starts_with( $r, Gruppen::ROLLEN_PRAEFIX ) ) ),
		);
	}

	/**
	 * Rollennamen zu Slugs.
	 *
	 * @param string[] $slugs Rollen.
	 * @return string[]
	 */
	private static function rollennamen( array $slugs ): array {
		$namen = wp_roles()->get_names();
		return array_map( static fn( string $slug ): string => translate_user_role( $namen[ $slug ] ?? $slug ), $slugs );
	}

	/**
	 * Filter manage_users_columns: Spalte „Entra ID“.
	 *
	 * @param array<string, string> $spalten Spalten.
	 * @return array<string, string>
	 */
	public function spalte_anmelden( $spalten ) {
		$spalten[ self::SPALTE ] = __( 'Entra ID', 'hbaes-entrasync' );
		return $spalten;
	}

	/**
	 * Filter manage_users_custom_column: verknüpft/deaktiviert und die per Rollenzuordnung verwalteten Rollen.
	 *
	 * @param string $ausgabe     Bisherige Ausgabe.
	 * @param string $spalte      Spalte.
	 * @param int    $benutzer_id Benutzer-ID.
	 * @return string
	 */
	public function spalte_inhalt( $ausgabe, $spalte, $benutzer_id ) {
		if ( self::SPALTE !== $spalte ) {
			return $ausgabe;
		}
		$benutzer = get_userdata( (int) $benutzer_id );
		if ( ! $benutzer || '' === (string) get_user_meta( $benutzer->ID, Synchronisierung::META_OBJEKT_ID, true ) ) {
			return '–';
		}
		$text      = Synchronisierung::ist_deaktiviert( $benutzer->ID ) ? __( 'deaktiviert', 'hbaes-entrasync' ) : __( 'verknüpft', 'hbaes-entrasync' );
		$verwaltet = $this->verwaltete_rollen( $benutzer );
		if ( $verwaltet['zuordnung'] ) {
			$text .= '<br><span class="description">' . esc_html(
				sprintf(
					/* translators: %s: Rollen */
					__( 'Rollen per Zuordnung: %s', 'hbaes-entrasync' ),
					implode( ', ', self::rollennamen( $verwaltet['zuordnung'] ) )
				)
			) . '</span>';
		}
		return $text;
	}

	/**
	 * Übernimmt die Felder. Leere Werte in Entra ID löschen das Meta.
	 *
	 * @param int                  $benutzer_id Benutzer-ID.
	 * @param array<string, mixed> $eintrag     Normalisierter Eintrag.
	 * @param bool                 $probelauf   Nichts ändern.
	 * @return bool Ob sich etwas geändert hat (bzw. ändern würde).
	 */
	public function aktualisieren( int $benutzer_id, array $eintrag, bool $probelauf ): bool {
		$geaendert = false;
		foreach ( array_keys( self::FELDER ) as $feld ) {
			$soll = sanitize_text_field( (string) ( $eintrag[ $feld ] ?? '' ) );
			if ( self::wert( $benutzer_id, $feld ) === $soll ) {
				continue;
			}
			$geaendert = true;
			if ( $probelauf ) {
				continue;
			}
			if ( '' === $soll ) {
				delete_user_meta( $benutzer_id, self::meta_schluessel( $feld ) );
			} else {
				update_user_meta( $benutzer_id, self::meta_schluessel( $feld ), $soll );
			}
		}
		return $geaendert;
	}

	/**
	 * Entfernt alle Felder eines Benutzers.
	 *
	 * @param int $benutzer_id Benutzer-ID.
	 * @return void
	 */
	public function loeschen( int $benutzer_id ): void {
		foreach ( array_keys( self::FELDER ) as $feld ) {
			delete_user_meta( $benutzer_id, self::meta_schluessel( $feld ) );
		}
	}

	/**
	 * Der WordPress-Benutzer zu einer Entra-Objekt-ID (z. B. des Managers).
	 *
	 * @param string $objekt_id Objekt-ID.
	 * @return \WP_User|null
	 */
	public static function benutzer_zu_objekt_id( string $objekt_id ): ?\WP_User {
		if ( '' === $objekt_id ) {
			return null;
		}
		$treffer = get_users(
			array(
				'meta_key'   => Synchronisierung::META_OBJEKT_ID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $objekt_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'number'     => 1,
			)
		);
		return $treffer[0] ?? null;
	}

	/**
	 * Abschnitt „Microsoft Entra ID“ im Benutzerprofil (schreibgeschützt).
	 *
	 * @param \WP_User $benutzer Angezeigter Benutzer.
	 * @return void
	 */
	public function anzeigen( \WP_User $benutzer ): void {
		if ( '' === (string) get_user_meta( $benutzer->ID, Synchronisierung::META_OBJEKT_ID, true ) ) {
			return;
		}
		$w       = static fn( string $feld ): string => self::wert( $benutzer->ID, $feld );
		$ort     = trim( $w( 'plz' ) . ' ' . $w( 'ort' ) );
		$adresse = implode( ', ', array_filter( array( $w( 'strasse' ), $ort, $w( 'bundesland' ), $w( 'land' ) ) ) );
		$zeilen  = array(
			__( 'Verwaltete Rollen', 'hbaes-entrasync' ) => $this->rollen_html( $benutzer ),
			__( 'Position', 'hbaes-entrasync' )          => esc_html( $w( 'position' ) ),
			__( 'Abteilung', 'hbaes-entrasync' )         => esc_html( $w( 'abteilung' ) ),
			__( 'Telefon', 'hbaes-entrasync' )           => esc_html( $w( 'telefon' ) ),
			__( 'Mobiltelefon', 'hbaes-entrasync' )      => esc_html( $w( 'mobiltelefon' ) ),
			__( 'Adresse', 'hbaes-entrasync' )           => esc_html( $adresse ),
			__( 'Manager', 'hbaes-entrasync' )           => $this->manager_html( $w( 'manager_objekt_id' ), $w( 'manager_name' ) ),
		);
		?>
		<h2><?php esc_html_e( 'Microsoft Entra ID', 'hbaes-entrasync' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Diese Angaben werden aus Microsoft Entra ID übernommen und beim nächsten Abgleich überschrieben.', 'hbaes-entrasync' ); ?></p>
		<table class="form-table" role="presentation">
			<?php foreach ( $zeilen as $bezeichnung => $html ) : ?>
				<tr>
					<th scope="row"><?php echo esc_html( $bezeichnung ); ?></th>
					<td><?php echo '' !== $html ? $html : '–'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- oben escaped. ?></td>
				</tr>
			<?php endforeach; ?>
		</table>
		<?php
		$this->rollenauswahl_sperren( $benutzer );
	}

	/**
	 * Sperrt die gesperrten Rollen in der Rollenauswahl von Members (Checkboxen members_user_roles[]). Geschützt sind sie
	 * beim Schreiben (Rollenschutz), das Skript ist nur die Anzeige.
	 *
	 * @param \WP_User $benutzer Benutzer.
	 * @return void
	 */
	private function rollenauswahl_sperren( \WP_User $benutzer ): void {
		$rollen = $this->gesperrte_rollen( $benutzer );
		if ( ! $rollen ) {
			return;
		}
		$skript = sprintf(
			'document.addEventListener("DOMContentLoaded",function(){var r=%1$s,t=%2$s;document.querySelectorAll(\'input[name="members_user_roles[]"]\').forEach(function(c){if(r.indexOf(c.value)<0){return;}c.disabled=true;var s=document.createElement("span");s.className="description hbaes-entrasync-gesperrt";s.textContent=" "+t;c.parentNode.appendChild(s);});});',
			(string) wp_json_encode( $rollen ),
			(string) wp_json_encode( __( '(aus Entra ID)', 'hbaes-entrasync' ) )
		);
		wp_print_inline_script_tag( $skript );
	}

	/**
	 * Hinweis auf die Rollen, die Sync for Microsoft Entra ID beim Abgleich setzt (Rollenzuordnung, Entra-Rollen).
	 *
	 * @param \WP_User $benutzer Benutzer.
	 * @return string Escaptes HTML ('' wenn nichts verwaltet wird).
	 */
	private function rollen_html( \WP_User $benutzer ): string {
		$verwaltet = $this->verwaltete_rollen( $benutzer );
		$teile     = array();
		$alle      = $this->einstellungen ? $this->einstellungen->verwaltete_rollen() : array();
		if ( $alle && self::abgeglichen( $benutzer ) ) {
			$teile[] = esc_html(
				sprintf(
					/* translators: 1: Rollen des Benutzers, 2: alle verwalteten Rollen */
					__( 'Per Rollenzuordnung: %1$s. Verwaltet werden %2$s. Diese Rollen setzt der Abgleich nach den Gruppen in Entra ID, in der Rollenauswahl sind sie deshalb gesperrt.', 'hbaes-entrasync' ),
					$verwaltet['zuordnung'] ? implode( ', ', self::rollennamen( $verwaltet['zuordnung'] ) ) : __( 'keine', 'hbaes-entrasync' ),
					implode( ', ', self::rollennamen( $alle ) )
				)
			);
		}
		if ( $verwaltet['entra'] ) {
			$teile[] = esc_html(
				sprintf(
					/* translators: %d: Anzahl Entra-Rollen */
					_n( '%d Entra-Rolle aus den Gruppen, wird ebenfalls beim Abgleich gesetzt.', '%d Entra-Rollen aus den Gruppen, werden ebenfalls beim Abgleich gesetzt.', count( $verwaltet['entra'] ), 'hbaes-entrasync' ),
					count( $verwaltet['entra'] )
				)
			);
		}
		return implode( '<br>', $teile );
	}

	/**
	 * Manager als Text, mit Link auf sein Profil, wenn er ein WordPress-Konto hat und der Betrachter es bearbeiten darf.
	 *
	 * @param string $objekt_id Objekt-ID des Managers.
	 * @param string $name      Anzeigename aus Entra ID.
	 * @return string Escaptes HTML.
	 */
	private function manager_html( string $objekt_id, string $name ): string {
		if ( '' === $name ) {
			return '';
		}
		$manager = self::benutzer_zu_objekt_id( $objekt_id );
		if ( $manager && current_user_can( 'edit_user', $manager->ID ) ) {
			return sprintf( '<a href="%s">%s</a>', esc_url( get_edit_user_link( $manager->ID ) ), esc_html( $name ) );
		}
		return esc_html( $name );
	}
}
