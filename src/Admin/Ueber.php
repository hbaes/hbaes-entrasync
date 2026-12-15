<?php
/**
 * Abschnitt „Über Azure-Sync“ auf dem Tab Konfiguration.
 *
 * @package HbaesAzureSync
 */

namespace Hbaes\AzureSync\Admin;

// Direkten Aufruf der Datei verhindern.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Beschreibt Plugin, Autor und Funktionen. Angaben wie Version, Autor und Lizenz kommen aus dem Kopf der Plugin-Datei.
 */
final class Ueber {

	/** Repository auf GitHub. */
	public const GITHUB = 'https://github.com/hbaes/hbaes_azuresync';

	/**
	 * Angaben aus dem Kopf der Plugin-Datei.
	 *
	 * @return array<string, string>
	 */
	public static function kopf(): array {
		return get_file_data(
			HBAES_AZURESYNC_FILE,
			array(
				'name'      => 'Plugin Name',
				'version'   => 'Version',
				'autor'     => 'Author',
				'autor_url' => 'Author URI',
				'lizenz'    => 'License',
				'wp'        => 'Requires at least',
				'php'       => 'Requires PHP',
			)
		);
	}

	/**
	 * Funktionen des Plugins: Überschrift → Beschreibung.
	 *
	 * @return array<string, string>
	 */
	public static function funktionen(): array {
		return array(
			__( 'Benutzerabgleich', 'hbaes-azuresync' )  => __( 'Legt Benutzer aus Entra ID an, aktualisiert Name, E-Mail, Profilfelder und Foto, deaktiviert und reaktiviert Konten, optional nur für eine Gruppe und mit White-/Blacklists. Per WP-Cron, Button, WP-CLI oder bei der Anmeldung.', 'hbaes-azuresync' ),
			__( 'Rollen', 'hbaes-azuresync' )            => __( 'Entra-Gruppen als Rollen ohne Rechte, feste Zuordnung Gruppe → WordPress-Rolle, geschützt gegen Änderungen von Hand.', 'hbaes-azuresync' ),
			__( 'Anmeldung mit Microsoft', 'hbaes-azuresync' ) => __( 'Single Sign-on mit OpenID Connect (PKCE, Signaturprüfung), Abmeldung in beide Richtungen, gestaltbare Anmeldeseite und Block „Entra-Anmeldung“.', 'hbaes-azuresync' ),
			__( 'E-Mail über Graph', 'hbaes-azuresync' ) => __( 'Alle Mails von WordPress über ein Exchange-Postfach, große Anhänge, Immer CC/BCC, Mail-Protokoll, nicht zugestellte Mails ansehen und erneut senden, automatische Wiederholung und SMTP als Ausweichweg.', 'hbaes-azuresync' ),
			__( 'Blöcke', 'hbaes-azuresync' )            => __( 'Entra-Profil, Entra-Profilliste mit Suche und Seiten, Entra-Anmeldung.', 'hbaes-azuresync' ),
			__( 'Überwachung', 'hbaes-azuresync' )       => __( 'Protokolle mit Einzelheiten, Ablauf des Client-Secrets mit Warnung und Erinnerungsmail, Zusammenfassung per E-Mail.', 'hbaes-azuresync' ),
		);
	}

	/**
	 * Gibt den Abschnitt aus.
	 *
	 * @return void
	 */
	public static function anzeigen(): void {
		$kopf = self::kopf();
		?>
		<div class="hbaes-azuresync-karte hbaes-azuresync-ueber" id="hbaes-azuresync-ueber">
			<h2><?php esc_html_e( 'Über Azure-Sync', 'hbaes-azuresync' ); ?></h2>
			<p>
				<?php esc_html_e( 'Azure-Sync verbindet WordPress mit Microsoft Entra ID (früher Azure AD) über Microsoft Graph. Entra ID bleibt die Quelle: Das Plugin liest Benutzer und Gruppen, schreibt aber nie nach Entra ID. Für mehrere Rollen je Benutzer setzt es das Plugin Members voraus.', 'hbaes-azuresync' ); ?>
			</p>
			<table class="widefat striped hbaes-azuresync-ueber-daten" role="presentation">
				<tbody>
					<tr>
						<th scope="row"><?php esc_html_e( 'Version', 'hbaes-azuresync' ); ?></th>
						<td><?php echo esc_html( $kopf['version'] ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Autor', 'hbaes-azuresync' ); ?></th>
						<td>
							<?php echo esc_html( $kopf['autor'] ); ?>
							<?php if ( '' !== $kopf['autor_url'] ) : ?>
								· <a href="<?php echo esc_url( $kopf['autor_url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( (string) wp_parse_url( $kopf['autor_url'], PHP_URL_HOST ) ); ?></a>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Quellcode', 'hbaes-azuresync' ); ?></th>
						<td><a href="<?php echo esc_url( self::GITHUB ); ?>" target="_blank" rel="noopener">github.com/hbaes/hbaes_azuresync</a></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Voraussetzungen', 'hbaes-azuresync' ); ?></th>
						<td>
							<?php
							/* translators: 1: WordPress-Version, 2: PHP-Version */
							echo esc_html( sprintf( __( 'WordPress ab %1$s, PHP ab %2$s, Plugin Members', 'hbaes-azuresync' ), $kopf['wp'], $kopf['php'] ) );
							?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Lizenz', 'hbaes-azuresync' ); ?></th>
						<td><?php echo esc_html( $kopf['lizenz'] ); ?></td>
					</tr>
				</tbody>
			</table>
			<h3><?php esc_html_e( 'Funktionen', 'hbaes-azuresync' ); ?></h3>
			<dl class="hbaes-azuresync-ueber-funktionen">
				<?php foreach ( self::funktionen() as $titel => $text ) : ?>
					<div>
						<dt><?php echo esc_html( $titel ); ?></dt>
						<dd><?php echo esc_html( $text ); ?></dd>
					</div>
				<?php endforeach; ?>
			</dl>
		</div>
		<?php
	}
}
