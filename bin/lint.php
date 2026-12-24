<?php
/**
 * Lints a config folder without WordPress: php bin/lint.php <folder> [--rules=secret,home_url,role_caps,woo_class] [--host=example.com] [--format=text|json]
 *
 * Exit code 0 when clean, 1 when something is found, 2 on a usage error. For
 * CI and git hooks on a machine with PHP and a checkout of the plugin, but no
 * WordPress. `wp axle-config-sync lint` does the same on a site.
 *
 * @package AryanX\Axle\ConfigSync
 */

// phpcs:disable -- A command line script for CI. It runs without WordPress, so it stands in for the few WordPress functions the lint classes call.

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ . '/' );

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value ) {
		return $value;
	}
}
if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $key ) {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}
}
if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $data, $flags = 0 ) {
		return json_encode( $data, $flags );
	}
}
if ( ! function_exists( '__' ) ) {
	function __( $text ) {
		return $text;
	}
}
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $text ) {
		return $text;
	}
}

$src = dirname( __DIR__ ) . '/src/';
foreach ( array( 'UnsupportedValue', 'Codec', 'Pointer', 'Marker', 'Secrets', 'Rules', 'Lint' ) as $class ) {
	require_once $src . $class . '.php';
}

$dir    = '';
$rules  = array();
$hosts  = array();
$format = 'text';
foreach ( array_slice( $argv, 1 ) as $arg ) {
	if ( 0 === strpos( $arg, '--rules=' ) ) {
		$rules = array_filter( explode( ',', substr( $arg, 8 ) ) );
	} elseif ( 0 === strpos( $arg, '--host=' ) ) {
		$hosts[] = substr( $arg, 7 );
	} elseif ( 0 === strpos( $arg, '--format=' ) ) {
		$format = substr( $arg, 9 );
	} elseif ( '' === $dir && '-' !== $arg[0] ) {
		$dir = $arg;
	}
}

if ( '' === $dir || ! is_dir( $dir ) ) {
	fwrite( STDERR, "Usage: php bin/lint.php <config folder> [--rules=secret,home_url,role_caps,woo_class] [--host=example.com] [--format=text|json]\n" );
	exit( 2 );
}

$found = \AryanX\Axle\ConfigSync\Lint::check(
	\AryanX\Axle\ConfigSync\Lint::read_folder( $dir ),
	array(
		'rules' => $rules ? $rules : \AryanX\Axle\ConfigSync\Lint::rules(),
		'hosts' => $hosts,
	)
);

if ( 'json' === $format ) {
	echo json_encode( $found, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ), "\n";
} else {
	foreach ( $found as $hit ) {
		echo $hit['file'], ' ', $hit['pointer'], ' [', $hit['rule'], '] ', $hit['message'], "\n";
	}
	echo $found ? count( $found ) . " problem(s) in the config files.\n" : "The config files are clean.\n";
}

exit( $found ? 1 : 0 );
