<?php
/**
 * A lint for the config folder, run before it is committed.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the JSON text of every file in a config folder and reports what
 * should not be committed: a value that looks like a secret, a URL that only
 * works on one machine, and a role that holds a capability that hands over
 * the site. It works on plain text, so it runs from WP-CLI on a site and from
 * `bin/lint.php` in CI without loading WordPress. That script is in the GitHub
 * repository only; the package from WordPress.org leaves bin/ out.
 */
final class Lint {

	public const SECRET   = 'secret';
	public const HOME_URL = 'home_url';
	public const ROLE     = 'role_caps';
	public const CLASSES  = 'woo_class';

	/**
	 * Every rule.
	 *
	 * @return string[]
	 */
	public static function rules(): array {
		return array( self::SECRET, self::HOME_URL, self::ROLE, self::CLASSES );
	}

	/**
	 * Capabilities no role but a trusted one should hold in the files.
	 *
	 * @return string[]
	 */
	public static function admin_capabilities(): array {
		$defaults = array( 'manage_options', 'promote_users', 'edit_users', 'create_users', 'delete_users', 'activate_plugins', 'install_plugins', 'edit_plugins', 'install_themes', 'edit_themes', 'update_core', 'edit_files', 'manage_network' );

		/**
		 * Filters the capabilities the lint flags on a role other than a trusted one.
		 *
		 * @param string[] $caps Capabilities.
		 */
		$caps = (array) apply_filters( 'axle_config_sync_lint_capabilities', $defaults );

		return array_values( array_filter( array_map( 'strval', $caps ) ) );
	}

	/**
	 * Roles allowed to hold the capabilities above.
	 *
	 * @return string[]
	 */
	public static function trusted_roles(): array {
		/**
		 * Filters the roles the lint lets hold administrator capabilities.
		 *
		 * @param string[] $roles Role slugs, default administrator.
		 */
		return array_values( array_map( 'strval', (array) apply_filters( 'axle_config_sync_lint_trusted_roles', array( 'administrator' ) ) ) );
	}

	/**
	 * Checks the files of a folder.
	 *
	 * @param array<string, string> $files Relative path => file text.
	 * @param array                 $args  rules: string[] to run (default all); hosts: string[] extra hosts that are this site's own.
	 * @return array<int, array{file: string, rule: string, pointer: string, message: string}>
	 */
	public static function check( array $files, array $args = array() ): array {
		$rules = isset( $args['rules'] ) ? array_values( array_intersect( self::rules(), array_map( 'strval', (array) $args['rules'] ) ) ) : self::rules();
		$hosts = array_map( 'strtolower', array_map( 'strval', (array) ( $args['hosts'] ?? array() ) ) );
		$marks = self::not_secret_marks( $files );

		ksort( $files );
		$found = array();
		foreach ( $files as $relative => $text ) {
			$relative = (string) $relative;
			if ( 'config-sync.json' === $relative || 'manifest.json' === $relative ) {
				continue;
			}

			$data = json_decode( (string) $text, true );
			if ( ! is_array( $data ) ) {
				$found[] = self::finding( $relative, 'file', '', 'The file is not valid JSON.' );
				continue;
			}

			foreach ( self::values_of( $relative, $data ) as $value ) {
				if ( in_array( self::SECRET, $rules, true ) ) {
					$found = array_merge( $found, self::secrets_in( $relative, $value, $marks ) );
				}
				if ( in_array( self::HOME_URL, $rules, true ) ) {
					$found = array_merge( $found, self::urls_in( $relative, $value, $hosts ) );
				}
			}

			if ( in_array( self::ROLE, $rules, true ) ) {
				$found = array_merge( $found, self::role_in( $relative, $data ) );
			}
			if ( in_array( self::CLASSES, $rules, true ) && 0 === strpos( $relative, 'woo-shipping/' ) ) {
				$found = array_merge( $found, self::classes_in( $relative, $data, $files ) );
			}
		}

		return $found;
	}

	/**
	 * The values in a file, each with the item ID it belongs to and where it sits.
	 *
	 * @param string $relative File path.
	 * @param array  $data     Decoded file.
	 * @return array<int, array{id: string, base: string, value: mixed}>
	 */
	private static function values_of( string $relative, array $data ): array {
		$out = array();
		if ( 0 === strpos( $relative, 'env/' ) ) {
			foreach ( (array) ( $data['values'] ?? array() ) as $id => $pointers ) {
				foreach ( (array) $pointers as $pointer => $value ) {
					$out[] = array(
						'id'    => (string) $id,
						'base'  => (string) $id . ( '' !== (string) $pointer ? '#' . $pointer : '' ),
						'value' => Codec::decode( $value ),
					);
				}
			}

			return $out;
		}

		if ( array_key_exists( 'value', $data ) ) {
			$id    = (string) preg_replace( '/\.json$/', '', $relative );
			$out[] = array(
				'id'    => $id,
				'base'  => '',
				'value' => Codec::decode( $data['value'] ),
			);
		}

		return $out;
	}

	/**
	 * Secrets still in plain text.
	 *
	 * @param string $relative File.
	 * @param array  $value    Entry from values_of().
	 * @param array  $marks    "Not a secret" marks.
	 * @return array[]
	 */
	private static function secrets_in( string $relative, array $value, array $marks ): array {
		$found = array();
		Pointer::map_leaves(
			$value['value'],
			static function ( $leaf, string $pointer ) use ( $relative, $value, $marks, &$found ) {
				if ( $leaf instanceof Marker || self::is_marked( $marks, $value['id'], $pointer ) || ! Secrets::detect( $value['id'], $pointer, $leaf ) ) {
					return $leaf;
				}
				$found[] = self::finding( $relative, self::SECRET, $value['base'] . ( '' === $pointer ? '/' : $pointer ), 'Looks like a secret. Replace it with {"$secret":"NAME"} and set AXLE_SECRET_NAME on the site, or mark it "not a secret".' );

				return $leaf;
			}
		);

		return $found;
	}

	/**
	 * URLs that only work on one machine, or that are this site's own address.
	 *
	 * @param string   $relative File.
	 * @param array    $value    Entry from values_of().
	 * @param string[] $hosts    Hosts that are this site's own.
	 * @return array[]
	 */
	private static function urls_in( string $relative, array $value, array $hosts ): array {
		$found = array();
		Pointer::map_leaves(
			$value['value'],
			static function ( $leaf, string $pointer ) use ( $relative, $value, $hosts, &$found ) {
				if ( ! is_string( $leaf ) || false === strpos( $leaf, '://' ) ) {
					return $leaf;
				}
				if ( preg_match_all( '#https?://([^/\s"\'<>:?\#]+)#i', $leaf, $matches ) ) {
					foreach ( array_unique( $matches[1] ) as $host ) {
						if ( self::is_local_host( strtolower( $host ) ) || in_array( strtolower( $host ), $hosts, true ) ) {
							$found[] = self::finding( $relative, self::HOME_URL, $value['base'] . ( '' === $pointer ? '/' : $pointer ), sprintf( 'Hard-coded address %s. Use {{home_url}} so each site expands its own.', $host ) );
						}
					}
				}

				return $leaf;
			}
		);

		return $found;
	}

	/**
	 * Whether a host is a development address: localhost, .local, .test, an IP and the like.
	 *
	 * @param string $host Lower case host.
	 * @return bool
	 */
	public static function is_local_host( string $host ): bool {
		if ( 'localhost' === $host || 1 === preg_match( '/\.(local|localhost|test|internal|lan|docker|ddev\.site|lndo\.site|wpenv)$/', $host ) ) {
			return true;
		}

		return 1 === preg_match( '/^(\d{1,3}\.){3}\d{1,3}$/', $host );
	}

	/**
	 * A role other than a trusted one holding a capability that hands over the site.
	 *
	 * @param string $relative File.
	 * @param array  $data     Decoded file.
	 * @return array[]
	 */
	private static function role_in( string $relative, array $data ): array {
		$found = array();
		if ( 1 === preg_match( '#^roles/([^/]+)\.json$#', $relative, $match ) && ! in_array( $match[1], self::trusted_roles(), true ) ) {
			$caps = (array) ( $data['value']['capabilities'] ?? array() );
			foreach ( self::admin_capabilities() as $cap ) {
				if ( ! empty( $caps[ $cap ] ) ) {
					$found[] = self::finding( $relative, self::ROLE, '/capabilities/' . $cap, sprintf( 'Role %1$s holds %2$s, which hands over the site.', $match[1], $cap ) );
				}
			}
		}

		if ( 'options/default_role.json' === $relative && in_array( $data['value'] ?? null, array( 'administrator', 'super_admin' ), true ) ) {
			$found[] = self::finding( $relative, self::ROLE, '/', 'New users would sign up as an administrator.' );
		}

		return $found;
	}

	/**
	 * Class costs for a shipping class that has no file, so a shop without the
	 * class cannot take the zone.
	 *
	 * @param string                $relative File.
	 * @param array                 $data     Decoded file.
	 * @param array<string, string> $files    Every file.
	 * @return array[]
	 */
	private static function classes_in( string $relative, array $data, array $files ): array {
		$found = array();
		foreach ( (array) ( $data['value']['methods'] ?? array() ) as $method => $entry ) {
			foreach ( array_keys( (array) ( $entry['settings'] ?? array() ) ) as $key ) {
				$slug = 0 === strpos( (string) $key, 'class_cost:' ) ? substr( (string) $key, 11 ) : '';
				if ( '' !== $slug && ! isset( $files[ 'woo-shipping/class.' . $slug . '.json' ] ) ) {
					$found[] = self::finding( $relative, self::CLASSES, '/methods/' . $method . '/settings/' . $key, sprintf( 'Shipping class %s has no file. Export it too.', $slug ) );
				}
			}
		}

		return $found;
	}

	/**
	 * The "not a secret" marks in config-sync.json, plus core's word lists.
	 *
	 * @param array<string, string> $files Files.
	 * @return string[]
	 */
	private static function not_secret_marks( array $files ): array {
		$rules = json_decode( (string) ( $files[ Rules::FILE ] ?? '' ), true );
		$marks = is_array( $rules ) ? array_map( 'strval', (array) ( $rules['not_secret'] ?? array() ) ) : array();

		return array_merge( $marks, array( 'options/moderation_keys', 'options/disallowed_keys', 'options/blacklist_keys' ) );
	}

	/**
	 * Whether a value was marked "not a secret".
	 *
	 * @param string[] $marks   Marks.
	 * @param string   $id      Item ID.
	 * @param string   $pointer Pointer.
	 * @return bool
	 */
	private static function is_marked( array $marks, string $id, string $pointer ): bool {
		foreach ( $marks as $mark ) {
			$parts = explode( '#', $mark, 2 );
			if ( $parts[0] === $id && ( ! isset( $parts[1] ) || $parts[1] === $pointer || ( '/' === $parts[1] && '' === $pointer ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * One finding.
	 *
	 * @param string $file    File.
	 * @param string $rule    Rule.
	 * @param string $pointer Where in the file.
	 * @param string $message What is wrong.
	 * @return array{file: string, rule: string, pointer: string, message: string}
	 */
	private static function finding( string $file, string $rule, string $pointer, string $message ): array {
		return array(
			'file'    => $file,
			'rule'    => $rule,
			'pointer' => $pointer,
			'message' => $message,
		);
	}

	/**
	 * The text of every JSON file in a folder on disk, without WordPress.
	 *
	 * @param string $dir Folder.
	 * @return array<string, string> Relative path => text.
	 */
	public static function read_folder( string $dir ): array {
		$dir   = rtrim( $dir, '/\\' );
		$files = array();
		if ( ! is_dir( $dir ) ) {
			return $files;
		}

		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iterator as $file ) {
			$path     = (string) $file->getPathname();
			$relative = ltrim( str_replace( '\\', '/', substr( $path, strlen( $dir ) ) ), '/' );
			if ( '.json' !== substr( $relative, -5 ) || 0 === strpos( $relative, 'sites/' ) || false !== strpos( $relative, '.git/' ) ) {
				continue;
			}
			$text = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- A local file the person pointed the lint at.
			if ( false !== $text ) {
				$files[ $relative ] = $text;
			}
		}

		return $files;
	}
}
