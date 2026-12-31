<?php
/**
 * Proposes drifted settings to git as a GitHub pull request.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync;

defined( 'ABSPATH' ) || exit;

/**
 * "Keep site value" writes the live value to a file on the server. On a site
 * where the files belong to git, that is the wrong place. This opens a branch
 * with the changed files and a pull request instead, through the GitHub API.
 *
 * The token is only ever read from a constant or an environment variable, never
 * from the database, so it cannot be exported, backed up with the settings or
 * read by another plugin through get_option(). Without a token nothing here runs
 * and nothing is offered on screen.
 */
final class PullRequest {

	/**
	 * Drift data.
	 *
	 * @var Drift
	 */
	private Drift $drift;

	/**
	 * The engine.
	 *
	 * @var Engine
	 */
	private Engine $engine;

	/**
	 * Sets up the service.
	 *
	 * @param Engine $engine The engine.
	 * @param Drift  $drift  The drift watch.
	 */
	public function __construct( Engine $engine, Drift $drift ) {
		$this->engine = $engine;
		$this->drift  = $drift;
	}

	/**
	 * A setting from a constant, then from the environment.
	 *
	 * @param string $name    Constant and variable name.
	 * @param string $fallback Value when neither is set.
	 * @return string
	 */
	private static function setting( string $name, string $fallback = '' ): string {
		if ( defined( $name ) && is_string( constant( $name ) ) && '' !== constant( $name ) ) {
			return trim( (string) constant( $name ) );
		}
		$env = getenv( $name );

		return is_string( $env ) && '' !== $env ? trim( $env ) : $fallback;
	}

	/**
	 * Where pull requests go. The token is never part of what a filter sees.
	 *
	 * @return array{repo: string, base: string, path: string}|null Null when no token or no repository is set.
	 */
	public static function target(): ?array {
		if ( '' === self::setting( 'AXLE_CONFIG_SYNC_GITHUB_TOKEN' ) ) {
			return null;
		}

		$repo = self::setting( 'AXLE_CONFIG_SYNC_GITHUB_REPO' );
		$base = self::setting( 'AXLE_CONFIG_SYNC_GITHUB_BASE', 'main' );
		$path = trim( self::setting( 'AXLE_CONFIG_SYNC_GITHUB_PATH', 'axle-config' ), '/' );

		if ( 1 !== preg_match( '#^[A-Za-z0-9-]+/[A-Za-z0-9_.-]+$#', $repo ) || 0 === strpos( substr( $repo, (int) strpos( $repo, '/' ) + 1 ), '.' ) || 1 !== preg_match( '#^[A-Za-z0-9_./-]+$#', $base ) || 1 !== preg_match( '#^[A-Za-z0-9_./-]*$#', $path ) || false !== strpos( $path, '..' ) ) {
			return null;
		}

		return array(
			'repo' => $repo,
			'base' => $base,
			'path' => $path,
		);
	}

	/**
	 * Whether a token and a repository are set.
	 *
	 * @return bool
	 */
	public static function configured(): bool {
		return null !== self::target();
	}

	/**
	 * Opens a pull request with the live values of drifted items.
	 *
	 * @param string[] $ids Item IDs, or empty for every drifted item.
	 * @return array{url: string, number: int, branch: string, files: string[], refused: array<string, string>}|\WP_Error
	 */
	public function open( array $ids = array() ) {
		$target = self::target();
		if ( null === $target ) {
			return new \WP_Error( 'axle_config_sync_pr_not_configured', Messages::get( 'pr_not_configured' ) );
		}

		$drifted = $this->drift->items();
		$ids     = $ids ? array_map( array( $this->engine, 'normalize_id' ), $ids ) : array_keys( $drifted );

		// Each site writes to its own folder of the repository, the one the config directory would have there.
		$root = $this->engine->directory()->site_folder( true );
		$root = trim( $target['path'] . ( '' !== $root ? '/' . $root : '' ), '/' );
		$root = '' !== $root ? $root . '/' : '';

		$files   = array();
		$refused = array();
		foreach ( $ids as $id ) {
			if ( ! isset( $drifted[ $id ] ) ) {
				$refused[ $id ] = __( 'Not changed on this site.', 'axle-config-sync' );
				continue;
			}
			$provider = $this->engine->registry()->for_item( $id );
			if ( ! $provider || ! $provider->exists( $id ) ) {
				$refused[ $id ] = __( 'Not on this site.', 'axle-config-sync' );
				continue;
			}
			$compose = $this->engine->compose_file( $id, $provider->read( $id ) );
			if ( '' !== $compose['error'] ) {
				$refused[ $id ] = $compose['error'];
				continue;
			}
			$files[ $id ] = array(
				'path'     => $root . $provider->file( $id ),
				'contents' => $compose['json'],
			);
		}
		if ( ! $files ) {
			return new \WP_Error( 'axle_config_sync_pr_nothing', Messages::get( 'pr_nothing' ) );
		}

		$base = $this->request( 'GET', 'git/ref/heads/' . $this->encode_path( $target['base'] ), $target );
		if ( is_wp_error( $base ) ) {
			return $base;
		}
		$base_sha = (string) ( $base['object']['sha'] ?? '' );

		$changes = array();
		foreach ( $files as $id => $file ) {
			$current = $this->request( 'GET', 'contents/' . $this->encode_path( $file['path'] ) . '?ref=' . rawurlencode( $target['base'] ), $target, null, array( 404 ) );
			if ( is_wp_error( $current ) ) {
				return $current;
			}
			$old = isset( $current['content'] ) ? base64_decode( str_replace( "\n", '', (string) $current['content'] ), true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- GitHub returns file contents as base64.
			if ( false !== $old && $old === $file['contents'] ) {
				unset( $files[ $id ] );
				continue;
			}
			$changes[ $id ] = array(
				'path'     => $file['path'],
				'contents' => $file['contents'],
				'sha'      => (string) ( $current['sha'] ?? '' ),
			);
		}
		if ( ! $changes ) {
			return new \WP_Error( 'axle_config_sync_pr_nothing', Messages::get( 'pr_same' ) );
		}

		/**
		 * Filters the name of the branch a drift pull request is made on.
		 *
		 * @param string   $branch Branch name.
		 * @param string[] $ids    Item IDs in the pull request.
		 */
		$branch = (string) apply_filters( 'axle_config_sync_pull_request_branch', 'axle-config-sync/drift-' . gmdate( 'Ymd-His' ) . '-' . strtolower( wp_generate_password( 4, false ) ), array_keys( $changes ) );
		if ( 1 !== preg_match( '#^[A-Za-z0-9_./-]+$#', $branch ) ) {
			return new \WP_Error( 'axle_config_sync_pr_branch', Messages::get( 'pr_branch' ) );
		}

		$made = $this->request(
			'POST',
			'git/refs',
			$target,
			array(
				'ref' => 'refs/heads/' . $branch,
				'sha' => $base_sha,
			)
		);
		if ( is_wp_error( $made ) ) {
			return $made;
		}

		foreach ( $changes as $id => $change ) {
			$body = array(
				/* translators: %s: item ID. */
				'message' => sprintf( 'Keep the live value of %s', $id ),
				'content' => base64_encode( $change['contents'] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- The contents API takes the file as base64.
				'branch'  => $branch,
			);
			if ( '' !== $change['sha'] ) {
				$body['sha'] = $change['sha'];
			}
			$put = $this->request( 'PUT', 'contents/' . $this->encode_path( $change['path'] ), $target, $body );
			if ( is_wp_error( $put ) ) {
				return $put;
			}
		}

		$labels = array_intersect_key( $drifted, $changes );
		$lines  = array();
		foreach ( $changes as $id => $change ) {
			$who     = isset( $labels[ $id ]['who'] ) ? Drift::who_label( $labels[ $id ]['who'] ) : '';
			$lines[] = '- `' . $id . '` (`' . $change['path'] . '`)' . ( '' !== $who ? ', changed by ' . $who : '' );
		}

		/**
		 * Filters the title of a drift pull request.
		 *
		 * @param string   $title Title.
		 * @param string[] $ids   Item IDs in the pull request.
		 */
		$title = (string) apply_filters( 'axle_config_sync_pull_request_title', sprintf( 'Keep %d setting(s) changed on %s', count( $changes ), (string) wp_parse_url( home_url(), PHP_URL_HOST ) ), array_keys( $changes ) );

		/**
		 * Filters the description of a drift pull request. Values are not listed: the diff shows them.
		 *
		 * @param string   $body Markdown.
		 * @param string[] $ids  Item IDs in the pull request.
		 */
		$description = (string) apply_filters( 'axle_config_sync_pull_request_body', "These settings were changed on the site after their files were written. Merge to keep the live values, close to drop them.\n\n" . implode( "\n", $lines ), array_keys( $changes ) );

		$pull = $this->request(
			'POST',
			'pulls',
			$target,
			array(
				'title' => $title,
				'head'  => $branch,
				'base'  => $target['base'],
				'body'  => $description,
			)
		);
		if ( is_wp_error( $pull ) ) {
			return $pull;
		}

		$result = array(
			'url'     => esc_url_raw( (string) ( $pull['html_url'] ?? '' ) ),
			'number'  => (int) ( $pull['number'] ?? 0 ),
			'branch'  => $branch,
			'files'   => array_column( $changes, 'path' ),
			'refused' => $refused,
		);

		/**
		 * Fires after a drift pull request was opened.
		 *
		 * @param array    $result Url, number, branch, files and refused items.
		 * @param string[] $ids    Item IDs in the pull request.
		 */
		do_action( 'axle_config_sync_pull_request_opened', $result, array_keys( $changes ) );

		return $result;
	}

	/**
	 * Percent-encodes each segment of a path.
	 *
	 * @param string $path Path with slashes.
	 * @return string
	 */
	private function encode_path( string $path ): string {
		return implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );
	}

	/**
	 * One GitHub API call.
	 *
	 * @param string     $method  GET, POST or PUT.
	 * @param string     $route   Path below the repository.
	 * @param array      $target  Repository, base and path.
	 * @param array|null $body    JSON body.
	 * @param int[]      $allowed Status codes that are not an error (answered as an empty array).
	 * @return array|\WP_Error
	 */
	private function request( string $method, string $route, array $target, ?array $body = null, array $allowed = array() ) {
		/**
		 * Filters the base address of the GitHub API, for GitHub Enterprise.
		 *
		 * @param string $url Default https://api.github.com.
		 */
		$api = untrailingslashit( (string) apply_filters( 'axle_config_sync_github_api_url', 'https://api.github.com' ) );
		$url = $api . '/repos/' . $target['repo'] . '/' . $route;

		/**
		 * Filters how many seconds one GitHub call may take.
		 *
		 * @param int $seconds Default 20, kept between 5 and 60.
		 */
		$timeout = max( 5, min( 60, (int) apply_filters( 'axle_config_sync_github_timeout', 20 ) ) );

		$args = array(
			'method'  => $method,
			'timeout' => $timeout,
			'headers' => array(
				'Accept'               => 'application/vnd.github+json',
				'Authorization'        => 'Bearer ' . self::setting( 'AXLE_CONFIG_SYNC_GITHUB_TOKEN' ),
				'User-Agent'           => 'Axle-Config-Sync',
				'X-GitHub-Api-Version' => '2022-11-28',
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'axle_config_sync_pr_http', Messages::get( 'pr_http', $response->get_error_message() ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$data = is_array( $data ) ? $data : array();
		if ( in_array( $code, $allowed, true ) ) {
			return array();
		}
		if ( $code < 200 || $code >= 300 ) {
			$why = isset( $data['message'] ) && is_string( $data['message'] ) ? $data['message'] : (string) $code;

			return new \WP_Error( 'axle_config_sync_pr_api', Messages::get( 'pr_api', $code, $why ) );
		}

		return $data;
	}
}
