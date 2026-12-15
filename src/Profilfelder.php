<?php
/**
 * Zusätzliche Profilfelder aus Entra ID (Telefon, Position, Abteilung, Adresse, Manager).
 *
 * @package HbaesAzureSync
 */

namespace Hbaes\AzureSync;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Speichert die Felder als Benutzer-Metas (hbaes_azuresync_<feld>) und zeigt sie schreibgeschützt im Benutzerprofil.
 */
final class Profilfelder {

	/** Präfix der Meta-Schlüssel. */
	public const PRAEFIX = 'hbaes_azuresync_';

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

	/** Spalte „Entra ID“ in der Benutzerliste. */
	public const SPALTE = 'hbaes_azuresync';

	/**
	 * Rollen der gerade gespeicherten Profile vor dem Speichern (Benutzer-ID => Rollen).
	 *
	 * @var array<int, string[]>
	 */
	private array $rollen_vorher = array();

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
	 * Registriert die Anzeige im Benutzerprofil (nur Backend).
	 *
	 * @return void
	 */
	public function registrieren(): void {
		add_action( 'show_user_profile', array( $this, 'anzeigen' ) );
		add_action( 'edit_user_profile', array( $this, 'anzeigen' ) );
		add_filter( 'manage_users_columns', array( $this, 'spalte_anmelden' ) );
		add_filter( 'manage_users_custom_column', array( $this, 'spalte_inhalt' ), 10, 3 );
		// Verwaltete Rollen beim Speichern des Profils schützen: vorher merken, nach Members (profile_update, 10)
		// und dem Kern wiederherstellen.
		add_action( 'personal_options_update', array( $this, 'rollen_merken' ), 1 );
		add_action( 'edit_user_profile_update', array( $this, 'rollen_merken' ), 1 );
		add_action( 'profile_update', array( $this, 'rollen_schuetzen' ), 20 );
	}

	/**
	 * Rollen, die im Profil nicht von Hand geändert werden können, weil der Abgleich sie setzt: die von der
	 * Rollenzuordnung verwalteten Rollen (zugeordnete und Standardrolle) und, wenn „Gruppen als Rollen“ an ist, alle
	 * Azure-Rollen. Nur bei verknüpften, aktiven Benutzern ohne Administratorrechte (die überspringt der Abgleich).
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
	 * Merkt sich die Rollen vor dem Speichern eines Profils (personal_options_update, edit_user_profile_update).
	 *
	 * @param int $benutzer_id Benutzer-ID.
	 * @return void
	 */
	public function rollen_merken( $benutzer_id ): void {
		$benutzer = get_userdata( (int) $benutzer_id );
		if ( $benutzer ) {
			$this->rollen_vorher[ $benutzer->ID ] = array_values( array_map( 'strval', $benutzer->roles ) );
		}
	}

	/**
	 * Stellt nach dem Speichern eines Profils die gesperrten Rollen wieder her (profile_update, nach Members): fehlt
	 * eine, die vorher da war, kommt sie zurück, ist eine neu dazugekommen, wird sie wieder entzogen.
	 *
	 * @param int $benutzer_id Benutzer-ID.
	 * @return void
	 */
	public function rollen_schuetzen( $benutzer_id ): void {
		$benutzer_id = (int) $benutzer_id;
		if ( ! isset( $this->rollen_vorher[ $benutzer_id ] ) ) {
			return;
		}
		$vorher = $this->rollen_vorher[ $benutzer_id ];
		unset( $this->rollen_vorher[ $benutzer_id ] );
		clean_user_cache( $benutzer_id );
		$benutzer = get_userdata( $benutzer_id );
		if ( ! $benutzer ) {
			return;
		}
		$jetzt = array_map( 'strval', $benutzer->roles );
		foreach ( $this->gesperrte_rollen( $benutzer ) as $rolle ) {
			$war = in_array( $rolle, $vorher, true );
			$ist = in_array( $rolle, $jetzt, true );
			if ( $war && ! $ist ) {
				$benutzer->add_role( $rolle );
			} elseif ( ! $war && $ist ) {
				$benutzer->remove_role( $rolle );
			}
		}
	}

	/**
	 * Rollen eines Benutzers, die Azure-Sync verwaltet: per Rollenzuordnung (zugeordnete Rollen und Standardrolle) und
	 * die Azure-Rollen der Gruppen. Leer bei nicht verknüpften Benutzern.
	 *
	 * @param \WP_User $benutzer Benutzer.
	 * @return array{zuordnung: string[], azure: string[]}
	 */
	public function verwaltete_rollen( \WP_User $benutzer ): array {
		$leer = array(
			'zuordnung' => array(),
			'azure'     => array(),
		);
		if ( '' === (string) get_user_meta( $benutzer->ID, Synchronisierung::META_OBJEKT_ID, true ) ) {
			return $leer;
		}
		$rollen = array_map( 'strval', $benutzer->roles );
		if ( ! self::abgeglichen( $benutzer ) ) {
			// Administratoren und Deaktivierte überspringt die Rollenzuordnung.
			$leer['azure'] = array_values( array_filter( $rollen, static fn( string $r ): bool => str_starts_with( $r, Gruppen::ROLLEN_PRAEFIX ) ) );
			return $leer;
		}
		return array(
			'zuordnung' => $this->einstellungen ? array_values( array_intersect( $rollen, $this->einstellungen->verwaltete_rollen() ) ) : array(),
			'azure'     => array_values( array_filter( $rollen, static fn( string $r ): bool => str_starts_with( $r, Gruppen::ROLLEN_PRAEFIX ) ) ),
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
		$spalten[ self::SPALTE ] = __( 'Entra ID', 'hbaes-azuresync' );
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
		$text      = Synchronisierung::ist_deaktiviert( $benutzer->ID ) ? __( 'deaktiviert', 'hbaes-azuresync' ) : __( 'verknüpft', 'hbaes-azuresync' );
		$verwaltet = $this->verwaltete_rollen( $benutzer );
		if ( $verwaltet['zuordnung'] ) {
			$text .= '<br><span class="description">' . esc_html(
				sprintf(
					/* translators: %s: Rollen */
					__( 'Rollen per Zuordnung: %s', 'hbaes-azuresync' ),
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
			__( 'Verwaltete Rollen', 'hbaes-azuresync' ) => $this->rollen_html( $benutzer ),
			__( 'Position', 'hbaes-azuresync' )          => esc_html( $w( 'position' ) ),
			__( 'Abteilung', 'hbaes-azuresync' )         => esc_html( $w( 'abteilung' ) ),
			__( 'Telefon', 'hbaes-azuresync' )           => esc_html( $w( 'telefon' ) ),
			__( 'Mobiltelefon', 'hbaes-azuresync' )      => esc_html( $w( 'mobiltelefon' ) ),
			__( 'Adresse', 'hbaes-azuresync' )           => esc_html( $adresse ),
			__( 'Manager', 'hbaes-azuresync' )           => $this->manager_html( $w( 'manager_objekt_id' ), $w( 'manager_name' ) ),
		);
		?>
		<h2><?php esc_html_e( 'Microsoft Entra ID', 'hbaes-azuresync' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Diese Angaben werden aus Microsoft Entra ID übernommen und beim nächsten Abgleich überschrieben.', 'hbaes-azuresync' ); ?></p>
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
	 * zusätzlich beim Speichern (rollen_schuetzen()), das Skript ist nur die Anzeige.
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
			'document.addEventListener("DOMContentLoaded",function(){var r=%1$s,t=%2$s;document.querySelectorAll(\'input[name="members_user_roles[]"]\').forEach(function(c){if(r.indexOf(c.value)<0){return;}c.disabled=true;var s=document.createElement("span");s.className="description hbaes-azuresync-gesperrt";s.textContent=" "+t;c.parentNode.appendChild(s);});});',
			(string) wp_json_encode( $rollen ),
			(string) wp_json_encode( __( '(aus Entra ID)', 'hbaes-azuresync' ) )
		);
		wp_print_inline_script_tag( $skript );
	}

	/**
	 * Hinweis auf die Rollen, die Azure-Sync beim Abgleich setzt (Rollenzuordnung, Azure-Rollen).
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
					__( 'Per Rollenzuordnung: %1$s. Verwaltet werden %2$s. Diese Rollen setzt der Abgleich nach den Gruppen in Entra ID, in der Rollenauswahl sind sie deshalb gesperrt.', 'hbaes-azuresync' ),
					$verwaltet['zuordnung'] ? implode( ', ', self::rollennamen( $verwaltet['zuordnung'] ) ) : __( 'keine', 'hbaes-azuresync' ),
					implode( ', ', self::rollennamen( $alle ) )
				)
			);
		}
		if ( $verwaltet['azure'] ) {
			$teile[] = esc_html(
				sprintf(
					/* translators: %d: Anzahl Azure-Rollen */
					_n( '%d Azure-Rolle aus den Gruppen, wird ebenfalls beim Abgleich gesetzt.', '%d Azure-Rollen aus den Gruppen, werden ebenfalls beim Abgleich gesetzt.', count( $verwaltet['azure'] ), 'hbaes-azuresync' ),
					count( $verwaltet['azure'] )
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
