<?php
/**
 * Checks named pages after an apply, so a broken page undoes the change set.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync;

defined( 'ABSPATH' ) || exit;

/**
 * Before an apply writes anything, each named page is loaded once to learn
 * which ones work now. After it, the same pages are loaded again. A page that
 * worked and now returns a server error, a critical error screen or a missing
 * or blocked response is a failure; a page that was already broken is left
 * out, so a broken page cannot make every apply undo itself. A page that only
 * times out is reported as slow, never a failure. The requests go to this
 * site itself, one page at a time, inside a small time budget.
 */
final class Verifier {

	public const OPTION = 'axle_config_sync_check';
	public const LAST   = 'axle_config_sync_check_last';

	/**
	 * The saved settings.
	 *
	 * @return array{enabled: bool, urls: string[], auto_undo: bool}
	 */
	public static function settings(): array {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();

		$out = array(
			'enabled'   => ! empty( $saved['enabled'] ),
			'urls'      => self::clean_urls( (array) ( $saved['urls'] ?? array() ) ),
			'auto_undo' => ! isset( $saved['auto_undo'] ) || ! empty( $saved['auto_undo'] ),
		);

		/**
		 * Filters whether pages are checked after an apply.
		 *
		 * @param bool $enabled Default off, until pages are named on the Track tab.
		 */
		$out['enabled'] = (bool) apply_filters( 'axle_config_sync_check_enabled', $out['enabled'] ) && $out['urls'];

		/**
		 * Filters whether a failed check undoes the change set by itself.
		 *
		 * @param bool $auto_undo Default true.
		 */
		$out['auto_undo'] = (bool) apply_filters( 'axle_config_sync_check_auto_undo', $out['auto_undo'] );

		return $out;
	}

	/**
	 * Saves the settings.
	 *
	 * @param bool   $enabled   Check after an apply.
	 * @param string $lines     One page per line.
	 * @param bool   $auto_undo Undo the change set when a page breaks.
	 */
	public static function save( bool $enabled, string $lines, bool $auto_undo ): void {
		update_option(
			self::OPTION,
			array(
				'enabled'   => $enabled,
				'urls'      => self::clean_urls( preg_split( '/\R/', $lines ) ? (array) preg_split( '/\R/', $lines ) : array() ),
				'auto_undo' => $auto_undo,
			),
			false
		);
	}

	/**
	 * Pages as paths on this site. Only this site: a full URL on another host is dropped.
	 *
	 * @param array $urls Paths or URLs.
	 * @return string[]
	 */
	public static function clean_urls( array $urls ): array {
		$home = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$out  = array();
		foreach ( $urls as $url ) {
			$url = trim( (string) $url );
			if ( '' === $url ) {
				continue;
			}
			if ( preg_match( '#^https?://#i', $url ) ) {
				$parts = wp_parse_url( $url );
				if ( ! is_array( $parts ) || strtolower( (string) ( $parts['host'] ?? '' ) ) !== strtolower( $home ) ) {
					continue;
				}
				$url = ( $parts['path'] ?? '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
			}
			if ( '/' !== $url[0] || 0 === strpos( $url, '//' ) || preg_match( '/[\s<>"\']/', $url ) ) {
				continue;
			}
			$out[] = $url;
		}

		return array_slice( array_values( array_unique( $out ) ), 0, 20 );
	}

	/**
	 * The pages to check.
	 *
	 * @return string[]
	 */
	public function urls(): array {
		/**
		 * Filters the pages checked after an apply, as paths on this site.
		 *
		 * @param string[] $urls Paths such as `/` or `/checkout/`.
		 */
		return self::clean_urls( (array) apply_filters( 'axle_config_sync_check_urls', self::settings()['urls'] ) );
	}

	/**
	 * Seconds one page may take.
	 *
	 * @return int 1 to 30, default 8.
	 */
	public static function timeout(): int {
		/**
		 * Filters how many seconds one page may take before it counts as slow.
		 *
		 * @param int $seconds Default 8.
		 */
		return max( 1, min( 30, (int) apply_filters( 'axle_config_sync_check_timeout', 8 ) ) );
	}

	/**
	 * Seconds all pages may take together, before the rest are skipped.
	 *
	 * @return int 5 to 120, default 30.
	 */
	public static function budget(): int {
		/**
		 * Filters the time budget for one round of checks.
		 *
		 * @param int $seconds Default 30.
		 */
		return max( 5, min( 120, (int) apply_filters( 'axle_config_sync_check_budget', 30 ) ) );
	}

	/**
	 * Loads each page once, before the apply.
	 *
	 * @return array<string, array>|null Path => result, or null when checks are off.
	 */
	public function baseline(): ?array {
		if ( ! self::settings()['enabled'] ) {
			return null;
		}

		return $this->run();
	}

	/**
	 * Loads each page again and compares it with the baseline.
	 *
	 * @param array $baseline  From baseline().
	 * @param int   $changeset The change set that was just applied.
	 * @return array{status: string, changeset: int, pages: array[], failed: string[], slow: string[], at: int, undone: int}
	 */
	public function verify( array $baseline, int $changeset ): array {
		$now    = $this->run();
		$failed = array();
		$slow   = array();
		$pages  = array();
		foreach ( $now as $path => $after ) {
			$before  = $baseline[ $path ] ?? array( 'status' => 'skipped' );
			$verdict = 'ok';
			if ( 'skipped' === $after['status'] ) {
				$verdict = 'not_checked';
			} elseif ( 'broken' === ( $before['status'] ?? '' ) ) {
				$verdict = 'was_broken';
			} elseif ( 'broken' === $after['status'] && 'skipped' !== ( $before['status'] ?? '' ) ) {
				$verdict  = 'failed';
				$failed[] = $path;
			} elseif ( 'slow' === $after['status'] && 'slow' !== ( $before['status'] ?? '' ) ) {
				$verdict = 'slow';
				$slow[]  = $path;
			}

			$pages[] = array(
				'path'    => $path,
				'before'  => (string) ( $before['status'] ?? '' ),
				'after'   => $after['status'],
				'code'    => (int) $after['code'],
				'reason'  => (string) $after['reason'],
				'verdict' => $verdict,
			);
		}

		$check = array(
			'status'    => $failed ? 'failed' : ( $slow ? 'slow' : 'ok' ),
			'changeset' => $changeset,
			'pages'     => $pages,
			'failed'    => $failed,
			'slow'      => $slow,
			'at'        => time(),
			'undone'    => 0,
		);

		/**
		 * Filters the result of the page check. Another plugin, such as Axle
		 * Smoke Test, can add its own verdict: set `status` to `failed` and
		 * add the page to `failed`.
		 *
		 * @param array $check     Result: status (ok, slow, failed), pages, failed, slow.
		 * @param array $baseline  What each page did before the apply.
		 * @param int   $changeset Change set ID.
		 */
		$check = (array) apply_filters( 'axle_config_sync_check_result', $check, $baseline, $changeset );

		return $check;
	}

	/**
	 * Keeps the last result for the History tab.
	 *
	 * @param array $check Result.
	 */
	public static function remember( array $check ): void {
		update_option( self::LAST, $check, false );
	}

	/**
	 * The last result, or an empty array.
	 *
	 * @return array
	 */
	public static function last(): array {
		$last = get_option( self::LAST, array() );

		return is_array( $last ) ? $last : array();
	}

	/**
	 * A message for the result, for the screen and WP-CLI.
	 *
	 * @param array $check Result from verify(), with `undone` set when it was undone.
	 * @return string
	 */
	public static function message( array $check ): string {
		if ( 'failed' === ( $check['status'] ?? '' ) || ! empty( $check['undone'] ) ) {
			$pages = implode( ', ', array_map( 'strval', (array) ( $check['failed'] ?? array() ) ) );

			return ! empty( $check['undone'] )
				? Messages::get( 'check_undone', $pages, (int) $check['changeset'], (int) $check['undone'] )
				: Messages::get( 'check_failed', $pages );
		}
		if ( 'slow' === ( $check['status'] ?? '' ) ) {
			return Messages::get( 'check_slow', implode( ', ', array_map( 'strval', (array) ( $check['slow'] ?? array() ) ) ) );
		}

		return Messages::get( 'check_ok', count( (array) ( $check['pages'] ?? array() ) ) );
	}

	/**
	 * Loads every page, within the budget.
	 *
	 * @return array<string, array{status: string, code: int, reason: string}>
	 */
	private function run(): array {
		$results  = array();
		$deadline = microtime( true ) + self::budget();
		foreach ( $this->urls() as $path ) {
			if ( microtime( true ) >= $deadline ) {
				$results[ $path ] = array(
					'status' => 'skipped',
					'code'   => 0,
					'reason' => 'budget',
				);
				continue;
			}
			$results[ $path ] = $this->probe( $path );
		}

		return $results;
	}

	/**
	 * Loads one page of this site: ok, broken or slow.
	 *
	 * @param string $path Path on this site.
	 * @return array{status: string, code: int, reason: string}
	 */
	public function probe( string $path ): array {
		$url = home_url( $path );
		$url = add_query_arg( 'axle_config_sync_check', (string) time(), $url );

		/**
		 * Filters the arguments of the request to a page being checked.
		 *
		 * @param array  $args Arguments for wp_remote_get().
		 * @param string $path Path being checked.
		 */
		$args = (array) apply_filters(
			'axle_config_sync_check_request_args',
			array(
				'timeout'     => self::timeout(),
				'redirection' => 3,
				'sslverify'   => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's own filter, as its loopback checks use it.
				'cookies'     => array(),
				'headers'     => array( 'Cache-Control' => 'no-cache' ),
			),
			$path
		);

		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_remote_get_wp_remote_get -- A loopback request to this site; the safe variant refuses loopback hosts.
		$response = wp_remote_get( $url, $args );
		if ( is_wp_error( $response ) ) {
			$message = $response->get_error_message();
			if ( false !== stripos( $message, 'timed out' ) || false !== stripos( $message, 'timeout' ) ) {
				return array(
					'status' => 'slow',
					'code'   => 0,
					'reason' => 'timeout',
				);
			}

			return array(
				'status' => 'broken',
				'code'   => 0,
				'reason' => 'no_response',
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );
		if ( $code >= 500 || 0 === $code ) {
			return array(
				'status' => 'broken',
				'code'   => $code,
				'reason' => 'status',
			);
		}
		if ( $code >= 400 ) {
			return array(
				'status' => 'broken',
				'code'   => $code,
				'reason' => 'status',
			);
		}
		if ( 1 === preg_match( '/There has been a critical error|Fatal error:|Parse error:|Uncaught (?:Error|Exception|TypeError)/', substr( $body, 0, 200000 ) ) ) {
			return array(
				'status' => 'broken',
				'code'   => $code,
				'reason' => 'critical_error',
			);
		}

		return array(
			'status' => 'ok',
			'code'   => $code,
			'reason' => '',
		);
	}
}
