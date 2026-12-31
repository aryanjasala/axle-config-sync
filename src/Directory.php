<?php
/**
 * The config directory: where it is, reading and writing its files, and
 * whether the web server hands them out.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync;

defined( 'ABSPATH' ) || exit;

/**
 * One JSON file per item lives here, meant to be committed to git.
 *
 * The default is axle-config-sync/ in the uploads folder, with an .htaccess
 * deny and an empty index.php. nginx ignores .htaccess, so the screen and
 * Site Health request a probe file over HTTP and show the nginx rule when it
 * is served. AXLE_CONFIG_SYNC_DIR or the axle_config_sync_directory filter
 * move it, ideally outside the web root. Uploads are already per site on
 * multisite; with the constant, or the folder older versions used, each site
 * has its own sites/<blog_id>/ inside it.
 */
final class Directory {

	public const PROBE     = 'reachability-check.json';
	public const TRANSIENT = 'axle_config_sync_reachable';
	public const FOLDER    = 'axle-config-sync';

	/**
	 * The folder older versions used inside wp-content.
	 */
	private const LEGACY_FOLDER = 'axle-config';

	/**
	 * The folder, set for one call (wp axle-config-sync export --dir).
	 *
	 * @var string
	 */
	private string $override = '';

	/**
	 * File system access.
	 *
	 * @var \WP_Filesystem_Direct|null
	 */
	private ?\WP_Filesystem_Direct $fs = null;

	/**
	 * The directory, without a trailing slash.
	 *
	 * @return string
	 */
	public function path(): string {
		if ( '' !== $this->override ) {
			return $this->override;
		}

		$path = $this->default_path();

		/**
		 * Filters the config directory, the folder with one JSON file per item.
		 *
		 * @param string $path Absolute path. Default axle-config-sync in the uploads folder, or AXLE_CONFIG_SYNC_DIR.
		 */
		$filtered = (string) apply_filters( 'axle_config_sync_directory', $path );

		return '' !== $filtered && self::is_absolute( $filtered ) ? untrailingslashit( wp_normalize_path( $filtered ) ) : $path;
	}

	/**
	 * Whether the folder was set for one call (export --dir, a zip).
	 *
	 * @return bool
	 */
	public function overridden(): bool {
		return '' !== $this->override;
	}

	/**
	 * The folder before the filter: the base folder, with the site's subfolder
	 * where each site needs one.
	 *
	 * @return string
	 */
	private function default_path(): string {
		$base = $this->base();
		$path = $base['path'];
		if ( $base['per_site'] ) {
			$folder = $this->site_folder();
			if ( '' !== $folder ) {
				$path .= '/' . $folder;
			}
		}

		return $path;
	}

	/**
	 * Whether a path starts at the root of a disk: a leading slash, a drive
	 * letter or a network share (//server/share). A relative path would depend on the working directory of each
	 * request, so it is never used.
	 *
	 * @param string $path Path.
	 * @return bool
	 */
	public static function is_absolute( string $path ): bool {
		$path = wp_normalize_path( $path );

		return 1 === preg_match( '#^(?:/(?!/)|[A-Za-z]:/|//[^/]+/[^/]+)#', $path ) && false === strpos( $path, '://' );
	}

	/**
	 * The folder value that was set but ignored because it is not an absolute
	 * path: AXLE_CONFIG_SYNC_DIR or the axle_config_sync_directory filter.
	 *
	 * @return string Empty when nothing was ignored.
	 */
	public function rejected_value(): string {
		if ( defined( 'AXLE_CONFIG_SYNC_DIR' ) && is_string( AXLE_CONFIG_SYNC_DIR ) && '' !== AXLE_CONFIG_SYNC_DIR && ! self::is_absolute( AXLE_CONFIG_SYNC_DIR ) ) {
			return AXLE_CONFIG_SYNC_DIR;
		}

		/** This filter is documented in path(). */
		$default  = $this->default_path();
		$filtered = (string) apply_filters( 'axle_config_sync_directory', $default );

		// The plugin's own folder is not a value somebody set, even when it is a stream path such as s3://.
		if ( untrailingslashit( wp_normalize_path( $filtered ) ) === untrailingslashit( wp_normalize_path( $default ) ) ) {
			return '';
		}

		return '' !== $filtered && ! self::is_absolute( $filtered ) ? $filtered : '';
	}

	/**
	 * Folds "." and ".." segments, without touching the disk.
	 *
	 * @param string $path Absolute path.
	 * @return string
	 */
	private function fold( string $path ): string {
		$parts = array();
		foreach ( explode( '/', wp_normalize_path( $path ) ) as $part ) {
			if ( '..' === $part ) {
				array_pop( $parts );
			} elseif ( '.' !== $part ) {
				$parts[] = $part;
			}
		}

		return implode( '/', $parts );
	}

	/**
	 * Follows the symlinks of the nearest parent that exists, so the web root
	 * test also sees where a linked folder really lands.
	 *
	 * @param string $path Absolute path, folded.
	 * @return string
	 */
	private function resolve( string $path ): string {
		$tail = '';
		$head = $path;
		while ( '' !== $head && ! $this->fs()->exists( $head ) ) {
			$tail = '/' . basename( $head ) . $tail;
			$next = dirname( $head );
			if ( $next === $head ) {
				break;
			}
			$head = $next;
		}
		// An unreadable parent (open_basedir) means the path stays as it is.
		$real = '' !== $head && $this->fs()->exists( $head ) ? @realpath( $head ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Filesystem_Direct silences the same warnings.

		return false === $real ? $path : untrailingslashit( wp_normalize_path( $real ) ) . $tail;
	}

	/**
	 * The subfolder of the current site on multisite: sites/<blog_id> by
	 * default. Empty on a single site, and for the default folder in uploads,
	 * which is already per site.
	 *
	 * The repository always gets the subfolder, so pull requests from two
	 * sites do not write to the same files.
	 *
	 * @param bool $repository Whether the folder is for the git repository, not this server.
	 * @return string Without slashes at the ends, or empty.
	 */
	public function site_folder( bool $repository = false ): string {
		if ( ! is_multisite() || ( ! $repository && ! $this->base()['per_site'] ) ) {
			return '';
		}

		/**
		 * Filters the subfolder of a site on multisite.
		 *
		 * @param string $folder  Default sites/<blog_id>.
		 * @param int    $blog_id Site ID.
		 */
		$folder = trim( (string) apply_filters( 'axle_config_sync_site_directory', 'sites/' . get_current_blog_id(), get_current_blog_id() ), '/' );

		return '' !== $folder && false === strpos( $folder, '..' ) ? $folder : '';
	}

	/**
	 * Where the folder is before any filter, and whether each site on
	 * multisite needs a subfolder of it.
	 *
	 * @return array{path: string, per_site: bool, ignored: string} The ignored key is the older wp-content folder when both it and the new one exist.
	 */
	private function base(): array {
		if ( defined( 'AXLE_CONFIG_SYNC_DIR' ) && is_string( AXLE_CONFIG_SYNC_DIR ) && '' !== AXLE_CONFIG_SYNC_DIR && self::is_absolute( AXLE_CONFIG_SYNC_DIR ) ) {
			return array(
				'path'     => untrailingslashit( wp_normalize_path( AXLE_CONFIG_SYNC_DIR ) ),
				'per_site' => true,
				'ignored'  => '',
			);
		}

		$uploads = wp_upload_dir( null, false );
		$basedir = ! empty( $uploads['basedir'] ) ? (string) $uploads['basedir'] : WP_CONTENT_DIR . '/uploads';
		$current = untrailingslashit( wp_normalize_path( $basedir ) ) . '/' . self::FOLDER;

		// Earlier versions kept the files next to the uploads folder, in wp-content/axle-config. An install that still has that folder and no new one keeps using it, so an update never leaves anybody's files behind.
		$legacy  = untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) ) . '/' . self::LEGACY_FOLDER;
		$has_old = $this->fs()->is_dir( $legacy );
		if ( ! $this->fs()->is_dir( $current ) && $has_old ) {
			return array(
				'path'     => $legacy,
				'per_site' => true,
				'ignored'  => '',
			);
		}

		return array(
			'path'     => $current,
			'per_site' => false,
			'ignored'  => $has_old ? $legacy : '',
		);
	}

	/**
	 * The older wp-content/axle-config folder, when the default folder in
	 * uploads is in use and the old one still exists. Its files are not read.
	 *
	 * @return string Absolute path, or empty.
	 */
	public function ignored_folder(): string {
		$base = $this->base();

		return '' !== $base['ignored'] && $this->path() === $base['path'] ? $base['ignored'] : '';
	}

	/**
	 * Whether the directory is the default folder in uploads: no constant, no
	 * older folder, no filter, no --dir.
	 *
	 * @return bool
	 */
	private function is_default_uploads(): bool {
		$base = $this->base();

		return ! $base['per_site'] && $this->path() === $base['path'];
	}

	/**
	 * Turns the path of the current site into the path of the network on a
	 * subdirectory network. The usual nginx config removes the site prefix
	 * (/shop) before it looks at a location, and the files of every site are
	 * under the network's /wp-content.
	 *
	 * @param string $path Path from the URL, with a leading slash.
	 * @return string
	 */
	private function network_path( string $path ): string {
		if ( ! is_multisite() || is_subdomain_install() ) {
			return $path;
		}

		$site    = get_site();
		$network = get_network();
		if ( ! is_object( $site ) || ! is_object( $network ) ) {
			return $path;
		}

		$from = untrailingslashit( (string) $site->path );
		$to   = untrailingslashit( (string) $network->path );
		if ( '' === $from || $from === $to || 0 !== strpos( $path, $from . '/wp-' ) ) {
			return $path;
		}

		return $to . substr( $path, strlen( $from ) );
	}

	/**
	 * Uses another folder until reset (export --dir).
	 *
	 * @param string $path Absolute path, or empty to go back.
	 */
	public function use_path( string $path ): void {
		$this->override = '' === $path ? '' : untrailingslashit( wp_normalize_path( $path ) );
	}

	/**
	 * Absolute path of a file in the directory.
	 *
	 * @param string $relative Relative path.
	 * @return string
	 */
	public function file( string $relative ): string {
		return $this->path() . '/' . ltrim( $relative, '/' );
	}

	/**
	 * Whether the directory exists.
	 *
	 * @return bool
	 */
	public function exists(): bool {
		return $this->fs()->is_dir( $this->path() );
	}

	/**
	 * Whether the directory (or its nearest existing parent) can be written.
	 *
	 * @return bool
	 */
	public function writable(): bool {
		$path = $this->path();
		while ( ! $this->fs()->is_dir( $path ) ) {
			$parent = dirname( $path );
			if ( $parent === $path ) {
				return false;
			}
			$path = $parent;
		}

		return $this->fs()->is_writable( $path );
	}

	/**
	 * Whether the directory is inside a folder the web server serves.
	 *
	 * @return bool
	 */
	public function inside_web_root(): bool {
		return '' !== $this->url( '' );
	}

	/**
	 * The URL of a file, when the directory is inside the uploads folder,
	 * wp-content or ABSPATH.
	 *
	 * @param string $relative Relative path.
	 * @return string Empty when the directory is outside all three.
	 */
	public function url( string $relative ): string {
		$literal = $this->fold( trailingslashit( $this->path() ) . ltrim( $relative, '/' ) );
		$literal = '' === $relative ? trailingslashit( $literal ) : $literal;

		// The folder as written counts first: a symlink inside the web root is still served. Then where it really lands: a link that leads into the web root is served as well.
		$url = $this->url_for( $literal, false );
		if ( '' !== $url ) {
			return $url;
		}

		$real = $this->resolve( $this->fold( trailingslashit( $this->path() ) . ltrim( $relative, '/' ) ) );

		return $this->url_for( '' === $relative ? trailingslashit( $real ) : $real, true );
	}

	/**
	 * The URL of a path, when it is inside the uploads folder, wp-content or ABSPATH.
	 *
	 * @param string $path Folded path.
	 * @param bool   $real Whether the web folders are compared with their symlinks followed too.
	 * @return string
	 */
	private function url_for( string $path, bool $real ): string {
		$prepare = function ( string $folder ) use ( $real ): string {
			return trailingslashit( $real ? $this->resolve( $this->fold( $folder ) ) : $this->fold( $folder ) );
		};
		$content = $prepare( WP_CONTENT_DIR );
		$root    = $prepare( ABSPATH );

		// The uploads folder has its own URL and can lie outside wp-content.
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['basedir'] ) && ! empty( $uploads['baseurl'] ) ) {
			$basedir = $prepare( (string) $uploads['basedir'] );
			if ( 0 === strpos( $path, $basedir ) ) {
				return trailingslashit( (string) $uploads['baseurl'] ) . substr( $path, strlen( $basedir ) );
			}
		}

		if ( 0 === strpos( $path, $content ) ) {
			return content_url( substr( $path, strlen( $content ) ) );
		}
		if ( 0 === strpos( $path, $root ) ) {
			return site_url( substr( $path, strlen( $root ) ) );
		}

		return '';
	}

	/**
	 * The path of the directory relative to the web root, for the nginx rule.
	 *
	 * @return string Such as /wp-content/uploads/axle-config-sync/.
	 */
	public function web_path(): string {
		$url = $this->url( '' );
		if ( '' === $url ) {
			return '';
		}

		return trailingslashit( (string) wp_parse_url( $url, PHP_URL_PATH ) );
	}

	/**
	 * The web server that answers this request.
	 *
	 * @return string nginx, apache, litespeed, iis or unknown.
	 */
	public static function server(): string {
		$software = isset( $_SERVER['SERVER_SOFTWARE'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) ) : '';
		$server   = 'unknown';
		foreach ( array( 'nginx', 'litespeed', 'apache', 'iis' ) as $name ) {
			if ( false !== strpos( $software, $name ) ) {
				$server = $name;
				break;
			}
		}

		/**
		 * Filters the detected web server, for hosts that hide it behind a proxy.
		 *
		 * @param string $server nginx, apache, litespeed, iis or unknown.
		 */
		$server = (string) apply_filters( 'axle_config_sync_web_server', $server );

		return in_array( $server, array( 'nginx', 'apache', 'litespeed', 'iis' ), true ) ? $server : 'unknown';
	}

	/**
	 * Whether the server ignores .htaccess files, so the deny file Config Sync
	 * writes protects nothing.
	 *
	 * @return bool
	 */
	public static function ignores_htaccess(): bool {
		return 'nginx' === self::server();
	}

	/**
	 * The nginx rule that keeps the directory private. It covers every site on
	 * multisite: the base folder, or for the default folder in uploads a
	 * pattern that matches the folder of each site.
	 *
	 * @return string
	 */
	public function nginx_rule(): string {
		$path = $this->web_path();
		if ( '' === $path ) {
			$path = '/wp-content/uploads/' . self::FOLDER . '/';
		} elseif ( is_multisite() ) {
			$path = $this->network_path( $path );
			if ( $this->is_default_uploads() ) {
				$base = (string) preg_replace( '#(?:(?:sites/)?[0-9]+/)?' . preg_quote( self::FOLDER, '#' ) . '/$#', '', $path );

				return sprintf( "location ~ ^%s((?:sites/)?[0-9]+/)?%s/ {\n\tdeny all;\n\treturn 404;\n}", str_replace( '.', '\\.', $base ), self::FOLDER );
			}

			$folder = $this->site_folder( true );
			if ( '' !== $folder ) {
				$path = (string) preg_replace( '#' . preg_quote( $folder, '#' ) . '/$#', '', $path );
			}
		}

		return sprintf( "location ^~ %s {\n\tdeny all;\n\treturn 404;\n}", $path );
	}

	/**
	 * Creates the directory, with the deny rules when it is inside the web root.
	 *
	 * @return bool Whether it exists and can be written.
	 */
	public function ensure(): bool {
		$path = $this->path();
		if ( ! $this->fs()->is_dir( $path ) && ! wp_mkdir_p( $path ) ) {
			return false;
		}

		if ( $this->inside_web_root() ) {
			$root = $this->root_inside_web();
			if ( ! $this->fs()->exists( $root . '/.htaccess' ) ) {
				$this->fs()->put_contents( $root . '/.htaccess', "# Axle Config Sync: these files are site settings, never serve them.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n", 0644 );
			}
			foreach ( array_unique( array( $root, $path ) ) as $folder ) {
				if ( ! $this->fs()->exists( $folder . '/index.php' ) ) {
					$this->fs()->put_contents( $folder . '/index.php', "<?php\n// Silence is golden.\n", 0644 );
				}
			}
		}

		return $this->fs()->is_writable( $path );
	}

	/**
	 * Whether a relative path stays inside the directory: no parent folder
	 * step, no drive letter, no other path trick. validate_file() lets one
	 * trailing "../" through, so a ".." segment is refused here as well.
	 *
	 * @param string $relative Relative path.
	 * @return bool
	 */
	public static function is_safe( string $relative ): bool {
		if ( 0 !== validate_file( $relative ) ) {
			return false;
		}

		return ! in_array( '..', explode( '/', wp_normalize_path( $relative ) ), true );
	}

	/**
	 * Reads a file. Null when it is missing.
	 *
	 * @param string $relative Relative path.
	 * @return string|null
	 */
	public function read( string $relative ): ?string {
		if ( ! self::is_safe( $relative ) ) {
			return null;
		}

		$file = $this->file( $relative );
		if ( ! $this->fs()->is_file( $file ) ) {
			return null;
		}

		$contents = $this->fs()->get_contents( $file );

		return false === $contents ? null : (string) $contents;
	}

	/**
	 * Reads and decodes a JSON file. Null when it is missing or not JSON.
	 *
	 * @param string $relative Relative path.
	 * @return array|null
	 */
	public function read_json( string $relative ): ?array {
		$text = $this->read( $relative );

		return null === $text ? null : Codec::from_json( $text );
	}

	/**
	 * Writes a file, creating folders on the way. Leaves it alone when the
	 * contents are the same, so git sees no change.
	 *
	 * @param string $relative Relative path.
	 * @param string $contents Contents.
	 * @return bool
	 */
	public function write( string $relative, string $contents ): bool {
		if ( ! self::is_safe( $relative ) ) {
			return false;
		}

		$file = $this->file( $relative );
		if ( ! $this->fs()->is_dir( dirname( $file ) ) && ! wp_mkdir_p( dirname( $file ) ) ) {
			return false;
		}
		if ( $this->fs()->is_file( $file ) && $this->fs()->get_contents( $file ) === $contents ) {
			return true;
		}

		return (bool) $this->fs()->put_contents( $file, $contents, 0644 );
	}

	/**
	 * Deletes a file.
	 *
	 * @param string $relative Relative path.
	 * @return bool
	 */
	public function delete( string $relative ): bool {
		if ( ! self::is_safe( $relative ) ) {
			return false;
		}

		$file = $this->file( $relative );

		return ! $this->fs()->is_file( $file ) || $this->fs()->delete( $file );
	}

	/**
	 * Every JSON file, as relative paths, sorted.
	 *
	 * @return string[]
	 */
	public function files(): array {
		$path = $this->path();
		if ( ! $this->fs()->is_dir( $path ) ) {
			return array();
		}

		$out = array();
		$this->walk( $path, '', $out );
		sort( $out );

		return $out;
	}

	/**
	 * Whether the web server hands out files from the directory: reachable,
	 * blocked (it answered 401, 403, 404 or 410), outside (not in the web
	 * root) or unknown (the request failed or got any other answer).
	 *
	 * @param bool $fresh        Ignore the cached result.
	 * @param bool $keep_unknown Cache an "unknown" answer too. An export passes false: a request from WP-CLI or cron that cannot reach the site must not hide the answer from the screen.
	 * @return string
	 */
	public function reachability( bool $fresh = false, bool $keep_unknown = true ): string {
		if ( ! $this->inside_web_root() ) {
			return 'outside';
		}

		// The answer belongs to one folder: a new folder, or one from an older version, is checked afresh.
		$name   = $this->transient_name();
		$cached = get_transient( $name );
		if ( ! $fresh && is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}

		$result = 'unknown';
		$token  = wp_generate_password( 24, false );
		// No ensure() here: the check must see the folder as it is, without a fresh .htaccess.
		if ( $this->exists() && $this->write( self::PROBE, $token ) ) {
			/**
			 * Filters the URL used to check whether the config directory is served
			 * over HTTP. Useful when the site cannot reach itself on its public URL.
			 *
			 * @param string $url Probe file URL.
			 */
			$url = $this->url( self::PROBE );
			// wp_upload_dir() and WP-CLI do not follow the scheme the site is served with.
			if ( 0 === strpos( $url, 'http:' ) && ( is_ssl() || 0 === strpos( home_url(), 'https:' ) || 0 === strpos( site_url(), 'https:' ) ) ) {
				$url = set_url_scheme( $url, 'https' );
			}
			$url = (string) apply_filters( 'axle_config_sync_probe_url', $url );
			// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_remote_get_wp_remote_get -- A loopback request to this site, cached for an hour; the safe variant refuses loopback hosts.
			$response = wp_remote_get(
				$url,
				array(
					'timeout'     => 3,
					'redirection' => 0,
					'sslverify'   => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's own filter, as its loopback checks use it.
				)
			);
			if ( ! is_wp_error( $response ) ) {
				$code = (int) wp_remote_retrieve_response_code( $response );
				if ( 200 === $code && false !== strpos( (string) wp_remote_retrieve_body( $response ), $token ) ) {
					$result = 'reachable';
				} elseif ( in_array( $code, array( 401, 403, 404, 410 ), true ) ) {
					// Only an answer that says "no such file" or "not allowed" proves the folder is protected. A redirect, a server error or a maintenance page proves nothing.
					$result = 'blocked';
				}
			}
			$this->delete( self::PROBE );
		}

		if ( $keep_unknown || 'unknown' !== $result ) {
			set_transient( $name, $result, HOUR_IN_SECONDS );
		}

		return $result;
	}

	/**
	 * The name of the cached answer for the folder in use.
	 *
	 * @return string
	 */
	private function transient_name(): string {
		return self::TRANSIENT . '_' . substr( md5( $this->path() ), 0, 12 );
	}

	/**
	 * What an export has to know before it writes settings into the directory.
	 *
	 * @return string served (the web server hands the files out), unconfirmed (nginx, and the check did not get through), unknown (any other server, same) or ok.
	 */
	public function exposure(): string {
		// Every export and rules write asks again: a server rule can change in an hour, and a cached "blocked" must not let files out.
		$result = $this->reachability( true, false );

		if ( 'reachable' === $result ) {
			return 'served';
		}
		if ( 'unknown' === $result ) {
			return self::ignores_htaccess() ? 'unconfirmed' : 'unknown';
		}

		return 'ok';
	}

	/**
	 * Whether a write of settings into the directory has to wait: the web
	 * server hands the files out, or cannot be shown not to on nginx. A
	 * WP-CLI run is not held up by an unconfirmed answer.
	 *
	 * @return bool
	 */
	public function refuses_files(): bool {
		/** This filter is documented in Engine::served(). */
		if ( ! (bool) apply_filters( 'axle_config_sync_refuse_when_served', true ) ) {
			return false;
		}

		$exposure = $this->exposure();

		return 'served' === $exposure || ( 'unconfirmed' === $exposure && ! ( defined( 'WP_CLI' ) && WP_CLI ) );
	}

	/**
	 * Deletes a folder this plugin made in the temp folder, with everything in
	 * it. Any other path is left alone.
	 *
	 * @param string $path Absolute path of an axle-config-sync-<random> folder.
	 * @return bool Whether the folder is gone.
	 */
	public function remove_tree( string $path ): bool {
		$path = untrailingslashit( wp_normalize_path( $path ) );
		$temp = untrailingslashit( wp_normalize_path( get_temp_dir() ) );
		if ( 0 !== strpos( basename( $path ), 'axle-config-sync-' ) || dirname( $path ) !== $temp ) {
			return false;
		}

		return ! $this->fs()->exists( $path ) || $this->fs()->delete( $path, true );
	}

	/**
	 * The top folder inside the web root that holds the config, where the
	 * .htaccess goes (the base folder on multisite, not each site's).
	 *
	 * @return string
	 */
	private function root_inside_web(): string {
		$path   = $this->path();
		$folder = $this->is_default_uploads() ? '' : $this->site_folder( true );
		if ( '' !== $folder && substr( $path, -strlen( $folder ) - 1 ) === '/' . $folder ) {
			return substr( $path, 0, -strlen( $folder ) - 1 );
		}

		return $path;
	}

	/**
	 * Collects JSON files under a folder.
	 *
	 * @param string   $base     Absolute base.
	 * @param string   $relative Folder relative to the base.
	 * @param string[] $out      Collected paths.
	 */
	private function walk( string $base, string $relative, array &$out ): void {
		$list = $this->fs()->dirlist( '' === $relative ? $base : $base . '/' . $relative, false, false );
		if ( ! is_array( $list ) ) {
			return;
		}

		foreach ( $list as $name => $entry ) {
			$child = '' === $relative ? (string) $name : $relative . '/' . $name;
			if ( 'd' === $entry['type'] ) {
				if ( 'sites' !== $child && '.git' !== $name ) {
					$this->walk( $base, $child, $out );
				}
			} elseif ( '.json' === substr( (string) $name, -5 ) ) {
				$out[] = $child;
			}
		}
	}

	/**
	 * Direct file system access, without asking for FTP credentials.
	 *
	 * @return \WP_Filesystem_Direct
	 */
	private function fs(): \WP_Filesystem_Direct {
		if ( null === $this->fs ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
			$this->fs = new \WP_Filesystem_Direct( null );
		}

		return $this->fs;
	}
}
