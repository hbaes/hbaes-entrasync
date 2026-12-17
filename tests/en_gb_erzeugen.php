<?php
/**
 * Erzeugt languages/hbaes-entrasync-en_GB.po aus der en_US-Übersetzung mit britischer Schreibweise (nur msgstr).
 *
 * Aufruf aus dem Site-Ordner: studio wp eval-file wp-content\plugins\hbaes-entrasync\tests\en_gb_erzeugen.php
 * Danach make-mo und make-json für die en_GB-.po (siehe README, Entwicklung).
 *
 * @package HbaesEntraSync
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- Werkzeug für die Entwicklung, nur über WP-CLI.
$dir = WP_CONTENT_DIR . '/plugins/hbaes-entrasync/languages/';
$po  = file_get_contents( $dir . 'hbaes-entrasync-en_US.po' );

$po = str_replace(
	array( '"Language-Team: English (United States)\n"', '"Language: en_US\n"' ),
	array( '"Language-Team: English (UK)\n"', '"Language: en_GB\n"' ),
	$po
);

$ersetzen = array(
	'/([Ss])ynchroniz/'   => '$1ynchronis',
	'/([Aa])uthoriz/'     => '$1uthoris',
	'/([Oo])rganiz/'      => '$1rganis',
	'/([Rr])ecogniz/'     => '$1ecognis',
	'/([Cc])ustomiz/'     => '$1ustomis',
	'/([Nn])ormaliz/'     => '$1ormalis',
	'/([Ii])nitializ/'    => '$1nitialis',
	'/([Pp])rioritiz/'    => '$1rioritis',
	'/([Cc])olor/'        => '$1olour',
	'/([Bb])ehavior/'     => '$1ehaviour',
	'/([Cc])enter\b/'     => '$1entre',
	'/([Cc])anceled/'     => '$1ancelled',
	'/\b([Ll])icense\b/'  => '$1icence',
	'/\b([Ll])icenses\b/' => '$1icences',
	'/([Ff])avorite/'     => '$1avourite',
);

$geaendert = 0;
$po        = preg_replace_callback(
	'/^(msgstr(?:\[\d\])? )"((?:[^"\\\\]|\\\\.)*)"$/m',
	static function ( $m ) use ( $ersetzen, &$geaendert ) {
		$neu = preg_replace( array_keys( $ersetzen ), array_values( $ersetzen ), $m[2] );
		if ( $neu !== $m[2] ) {
			++$geaendert;
		}
		return $m[1] . '"' . $neu . '"';
	},
	$po
);

file_put_contents( $dir . 'hbaes-entrasync-en_GB.po', $po );
echo 'en_GB: ' . $geaendert . ' Übersetzungen auf britische Schreibweise angepasst' . PHP_EOL;
