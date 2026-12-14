<?php
/**
 * Einstellungsseite unter Einstellungen → Azure-Sync.
 *
 * @package HbaesAzureSync
 */

namespace Hbaes\AzureSync\Admin;

use Hbaes\AzureSync\Einstellungen;
use Hbaes\AzureSync\Plugin;
use Hbaes\AzureSync\Protokoll;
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

	/**
	 * Konstruktor.
	 *
	 * @param Einstellungen    $einstellungen    Einstellungen.
	 * @param Synchronisierung $synchronisierung Synchronisierung.
	 * @param Protokoll        $protokoll        Protokoll.
	 */
	public function __construct(
		private readonly Einstellungen $einstellungen,
		private readonly Synchronisierung $synchronisierung,
		private readonly Protokoll $protokoll
	) {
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
		$ergebnis  = $this->synchronisierung->ausfuehren( 'admin', $probelauf );
		set_transient( 'hbaes_azuresync_ergebnis_' . get_current_user_id(), $ergebnis, MINUTE_IN_SECONDS );

		wp_safe_redirect( admin_url( 'options-general.php?page=' . self::SEITE ) );
		exit;
	}

	/**
	 * Gibt die Seite aus.
	 *
	 * @return void
	 */
	public function anzeigen(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$werte   = $this->einstellungen->alle();
		$name    = Einstellungen::OPTION;
		$naechst = wp_next_scheduled( Plugin::CRON_HOOK );
		$rollen  = wp_roles()->get_names();
		unset( $rollen['administrator'] );
		$intervalle = array(
			'aus'        => __( 'Aus (nur manuell)', 'hbaes-azuresync' ),
			'hourly'     => __( 'Stündlich', 'hbaes-azuresync' ),
			'twicedaily' => __( 'Zweimal täglich', 'hbaes-azuresync' ),
			'daily'      => __( 'Täglich', 'hbaes-azuresync' ),
		);
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Azure-Sync (Microsoft Entra ID)', 'hbaes-azuresync' ); ?></h1>
			<?php $this->ergebnis_anzeigen(); ?>

			<p>
				<?php esc_html_e( 'App-Registrierung in Entra ID mit den Anwendungsberechtigungen User.Read.All (bei Gruppe zusätzlich GroupMember.Read.All) und Administratorzustimmung.', 'hbaes-azuresync' ); ?>
			</p>

			<form method="post" action="options.php">
				<?php settings_fields( self::GRUPPE ); ?>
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
						<th scope="row"><label for="hbaes-azuresync-gruppe"><?php esc_html_e( 'Gruppen-ID (optional)', 'hbaes-azuresync' ); ?></label></th>
						<td>
							<input type="text" class="regular-text" id="hbaes-azuresync-gruppe" name="<?php echo esc_attr( $name ); ?>[gruppe_id]" value="<?php echo esc_attr( $werte['gruppe_id'] ); ?>">
							<p class="description"><?php esc_html_e( 'Leer = alle Benutzer des Mandanten, sonst nur (auch verschachtelte) Mitglieder dieser Gruppe.', 'hbaes-azuresync' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="hbaes-azuresync-rolle"><?php esc_html_e( 'Rolle für neue Benutzer', 'hbaes-azuresync' ); ?></label></th>
						<td>
							<select id="hbaes-azuresync-rolle" name="<?php echo esc_attr( $name ); ?>[standardrolle]">
								<?php foreach ( $rollen as $schluessel => $bezeichnung ) : ?>
									<option value="<?php echo esc_attr( $schluessel ); ?>" <?php selected( $werte['standardrolle'], $schluessel ); ?>><?php echo esc_html( translate_user_role( $bezeichnung ) ); ?></option>
								<?php endforeach; ?>
							</select>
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
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[fehlende_deaktivieren]" value="1" <?php checked( $werte['fehlende_deaktivieren'] ); ?>>
								<?php esc_html_e( 'Verknüpfte Benutzer deaktivieren, die in Entra ID fehlen (Administratoren ausgenommen)', 'hbaes-azuresync' ); ?></label><br>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[bei_login_aktualisieren]" value="1" <?php checked( $werte['bei_login_aktualisieren'] ); ?>>
								<?php esc_html_e( 'Benutzer bei der Anmeldung aus Entra ID aktualisieren', 'hbaes-azuresync' ); ?></label><br>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[profilfoto_uebernehmen]" value="1" <?php checked( $werte['profilfoto_uebernehmen'] ); ?>>
								<?php esc_html_e( 'Profilfoto aus Entra ID als WordPress-Profilbild verwenden', 'hbaes-azuresync' ); ?></label><br>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[gruppen_als_rollen]" value="1" <?php checked( $werte['gruppen_als_rollen'] ); ?>>
								<?php esc_html_e( 'Alle Entra-Gruppen als Rollen „Azure: …“ (ohne Rechte) anlegen und den Mitgliedern zusätzlich zuweisen', 'hbaes-azuresync' ); ?></label>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>

			<h2><?php esc_html_e( 'Synchronisierung', 'hbaes-azuresync' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::AKTION ); ?>">
				<?php wp_nonce_field( self::AKTION ); ?>
				<button type="submit" class="button button-primary" <?php disabled( ! $this->einstellungen->vollstaendig() ); ?>><?php esc_html_e( 'Jetzt synchronisieren', 'hbaes-azuresync' ); ?></button>
				<button type="submit" class="button" name="probelauf" value="1" <?php disabled( ! $this->einstellungen->vollstaendig() ); ?>><?php esc_html_e( 'Probelauf', 'hbaes-azuresync' ); ?></button>
			</form>

			<h2><?php esc_html_e( 'Protokoll', 'hbaes-azuresync' ); ?></h2>
			<?php $this->protokoll_anzeigen(); ?>
		</div>
		<?php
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
			esc_html( $ergebnis['probelauf'] ? __( 'Probelauf:', 'hbaes-azuresync' ) : __( 'Synchronisierung:', 'hbaes-azuresync' ) ),
			esc_html(
				sprintf(
					/* translators: 1: angelegt, 2: aktualisiert, 3: deaktiviert, 4: reaktiviert, 5: unverändert */
					__( '%1$d angelegt, %2$d aktualisiert, %3$d deaktiviert, %4$d reaktiviert, %5$d unverändert.', 'hbaes-azuresync' ),
					$ergebnis['angelegt'],
					$ergebnis['aktualisiert'],
					$ergebnis['deaktiviert'],
					$ergebnis['reaktiviert'],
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
		$zeilen = $this->protokoll->letzte( 20 );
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
					<th><?php esc_html_e( 'Meldung', 'hbaes-azuresync' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $zeilen as $zeile ) : ?>
					<tr>
						<td><?php echo esc_html( get_date_from_gmt( $zeile->zeitpunkt, 'd.m.Y H:i:s' ) ); ?></td>
						<td><?php echo esc_html( $zeile->ausloeser ); ?></td>
						<td><?php echo esc_html( $zeile->status . ( (int) $zeile->probelauf ? ' (Probelauf)' : '' ) ); ?></td>
						<td><?php echo (int) $zeile->angelegt; ?></td>
						<td><?php echo (int) $zeile->aktualisiert; ?></td>
						<td><?php echo (int) $zeile->deaktiviert; ?></td>
						<td><?php echo (int) $zeile->reaktiviert; ?></td>
						<td><?php echo nl2br( esc_html( (string) $zeile->meldung ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}
}
