<?php
/**
 * Build the WordPress.org release zip.
 *
 * Development tool — excluded from the zip it builds. Needs PHP with the zip
 * extension:
 *
 *     php tools/build-zip.php [output-directory]
 *
 * Writes growthlab-bundle-builder-for-woocommerce-{version}.zip with a single
 * top-level `growthlab-bundle-builder-for-woocommerce/` folder, leaving out
 * every development file. The output directory defaults to `dist/` inside the
 * plugin (ignored by git and itself excluded from the zip).
 *
 * @package GrowthLab_Bundle_Builder_For_WooCommerce
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DevelopmentFunctions, WordPress.Security.EscapeOutput -- CLI tool run outside WordPress.

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

if ( ! class_exists( 'ZipArchive' ) ) {
	fwrite( STDERR, "The PHP zip extension is required.\n" );
	exit( 1 );
}

$glbbwc_slug = 'growthlab-bundle-builder-for-woocommerce';
$glbbwc_root = dirname( __DIR__ );
$glbbwc_main = file_get_contents( $glbbwc_root . '/' . $glbbwc_slug . '.php' );

if ( ! preg_match( '/^\s*\*\s*Version:\s*(\S+)/m', $glbbwc_main, $glbbwc_match ) ) {
	fwrite( STDERR, "Could not read the plugin version.\n" );
	exit( 1 );
}

$glbbwc_version = $glbbwc_match[1];
$glbbwc_out_dir = isset( $argv[1] ) ? rtrim( $argv[1], '/\\' ) : $glbbwc_root . '/dist';

// Paths relative to the plugin root; a trailing slash means "directory".
$glbbwc_exclude = array(
	'.git/',
	'.github/',
	'.svn/',
	'.idea/',
	'.vscode/',
	'node_modules/',
	'vendor/',
	'dist/',
	'tools/',
	'tests/',
	'.gitignore',
	'.gitattributes',
	'.distignore',
	'.editorconfig',
	'.phpcs.xml.dist',
	'phpcs.xml',
	'phpcs.xml.dist',
	'composer.json',
	'composer.lock',
	'package.json',
	'package-lock.json',
	'DEV-NOTES.md',
	'TESTING-NOTES.md',
	'README.md',
);

/**
 * Whether a relative path is excluded from the release.
 *
 * @param string   $relative Path relative to the plugin root, forward slashes.
 * @param string[] $exclude  Exclusion list.
 * @return bool
 */
function glbbwc_build_is_excluded( $relative, array $exclude ) {
	foreach ( $exclude as $rule ) {
		if ( '/' === substr( $rule, -1 ) ? 0 === strpos( $relative . '/', $rule ) : $relative === $rule ) {
			return true;
		}
	}

	$base = basename( $relative );

	return '.DS_Store' === $base || 'Thumbs.db' === $base || '.zip' === substr( $base, -4 );
}

if ( ! is_dir( $glbbwc_out_dir ) && ! mkdir( $glbbwc_out_dir, 0755, true ) ) {
	fwrite( STDERR, "Could not create {$glbbwc_out_dir}.\n" );
	exit( 1 );
}

$glbbwc_zip_path = $glbbwc_out_dir . '/' . $glbbwc_slug . '-' . $glbbwc_version . '.zip';

if ( file_exists( $glbbwc_zip_path ) ) {
	unlink( $glbbwc_zip_path );
}

$glbbwc_zip = new ZipArchive();

if ( true !== $glbbwc_zip->open( $glbbwc_zip_path, ZipArchive::CREATE ) ) {
	fwrite( STDERR, "Could not create {$glbbwc_zip_path}.\n" );
	exit( 1 );
}

$glbbwc_files    = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $glbbwc_root, FilesystemIterator::SKIP_DOTS ) );
$glbbwc_included = array();

foreach ( $glbbwc_files as $glbbwc_file ) {
	if ( ! $glbbwc_file->isFile() ) {
		continue;
	}

	$glbbwc_relative = str_replace( '\\', '/', substr( $glbbwc_file->getPathname(), strlen( $glbbwc_root ) + 1 ) );

	if ( glbbwc_build_is_excluded( $glbbwc_relative, $glbbwc_exclude ) ) {
		continue;
	}

	// Forward slashes inside the archive, whatever the build machine uses.
	$glbbwc_zip->addFile( $glbbwc_file->getPathname(), $glbbwc_slug . '/' . $glbbwc_relative );
	$glbbwc_included[] = $glbbwc_relative;
}

$glbbwc_zip->close();

sort( $glbbwc_included );

echo "Built {$glbbwc_zip_path}\n";
echo count( $glbbwc_included ) . " files:\n  " . implode( "\n  ", $glbbwc_included ) . "\n";
