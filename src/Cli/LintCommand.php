<?php
/**
 * `wp axle-config-sync lint`.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Cli;

use AryanX\Axle\ConfigSync\Directory;
use AryanX\Axle\ConfigSync\Lint;

defined( 'ABSPATH' ) || exit;

/**
 * Checks the config folder before it is committed.
 */
final class LintCommand {

	/**
	 * The config directory.
	 *
	 * @var Directory
	 */
	private Directory $directory;

	/**
	 * Sets up the command.
	 *
	 * @param Directory $directory The config directory.
	 */
	public function __construct( Directory $directory ) {
		$this->directory = $directory;
	}

	/**
	 * Checks the config files before a commit.
	 *
	 * Fails (exit 1) when a file holds a value that looks like a secret, a
	 * hard-coded address of one machine or this site, or a role other than an
	 * administrator with a capability that hands over the site. The GitHub repository
	 * (aryanjasala/axle-config-sync) has a standalone bin/lint.php for CI without
	 * WordPress; it is not in the plugin package.
	 *
	 * ## OPTIONS
	 *
	 * [--dir=<dir>]
	 * : Check this folder, such as a git checkout, instead of the config directory.
	 *
	 * [--rules=<rules>]
	 * : Comma separated: secret, home_url, role_caps, woo_class. Default all.
	 *
	 * [--format=<format>]
	 * : table, json, csv, yaml or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * [--hook]
	 * : Print a git pre-commit hook that runs this lint, instead of linting. Save it as .git/hooks/pre-commit and make it executable.
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-config-sync lint
	 *     wp axle-config-sync lint --dir=./config --rules=secret
	 *     wp axle-config-sync lint --hook > .git/hooks/pre-commit && chmod +x .git/hooks/pre-commit
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function __invoke( $args, $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- WP-CLI passes both.
		$dir = (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'dir', '' );

		if ( \WP_CLI\Utils\get_flag_value( $assoc_args, 'hook', false ) ) {
			\WP_CLI::line( self::hook( '' !== $dir ? $dir : $this->directory->path() ) );
			return;
		}

		$rules = array_filter( array_map( 'trim', explode( ',', (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'rules', '' ) ) ) );
		$found = $this->run( $dir, $rules );

		$format = (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'table' );
		if ( 'count' === $format ) {
			\WP_CLI::line( (string) count( $found ) );
		} elseif ( $found || 'table' !== $format ) {
			\WP_CLI\Utils\format_items( $format, $found, array( 'file', 'rule', 'pointer', 'message' ) );
		}

		if ( ! $found ) {
			if ( 'table' === $format ) {
				\WP_CLI::success( 'The config files are clean.' );
			}
			return;
		}

		\WP_CLI::error( sprintf( '%d problem(s) in the config files.', count( $found ) ), false );
		\WP_CLI::halt( 1 );
	}

	/**
	 * Lints a folder.
	 *
	 * @param string   $dir   Folder, or empty for the config directory.
	 * @param string[] $rules Rules, or empty for all.
	 * @return array[]
	 */
	public function run( string $dir = '', array $rules = array() ): array {
		if ( '' !== $dir ) {
			$files = Lint::read_folder( $dir );
		} else {
			$files = array();
			foreach ( $this->directory->files() as $relative ) {
				$text = $this->directory->read( $relative );
				if ( null !== $text ) {
					$files[ $relative ] = $text;
				}
			}
		}

		$hosts = array();
		foreach ( array( home_url(), site_url() ) as $url ) {
			$host = wp_parse_url( $url, PHP_URL_HOST );
			if ( is_string( $host ) && '' !== $host ) {
				$hosts[] = $host;
			}
		}

		return Lint::check(
			$files,
			array(
				'rules' => $rules ? $rules : Lint::rules(),
				'hosts' => $hosts,
			)
		);
	}

	/**
	 * A git pre-commit hook that lints the config folder.
	 *
	 * @param string $dir Folder the hook checks.
	 * @return string
	 */
	public static function hook( string $dir ): string {
		return "#!/bin/sh\n# Axle Config Sync: stop a commit that would put a secret or a machine-only value in git.\nwp --path=" . escapeshellarg( untrailingslashit( ABSPATH ) ) . ' axle-config-sync lint --dir=' . escapeshellarg( $dir ) . " || exit 1\n";
	}
}
