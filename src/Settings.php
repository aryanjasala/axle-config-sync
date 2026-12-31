<?php
/**
 * Settings: the small option, and the retention limits.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync;

defined( 'ABSPATH' ) || exit;

/**
 * `axle_config_sync_settings` holds a copy of the tracking rules (for when
 * the config directory cannot be written) and nothing else that changes
 * often. Retention and batch sizes come from filters.
 */
final class Settings {

	public const OPTION = 'axle_config_sync_settings';

	/**
	 * The capability that may use the screen, the REST routes and the abilities.
	 *
	 * On a single site that is manage_options. On a network it is
	 * manage_network_options, so site admins do not get what core keeps for
	 * super admins: the raw options table, user registration and role definitions.
	 *
	 * @return string
	 */
	public static function capability(): string {
		$default = is_multisite() ? 'manage_network_options' : 'manage_options';

		/**
		 * Filters the capability that may see, export, apply and undo config.
		 * On a network, return manage_options to give site admins access.
		 *
		 * @param string $capability Default manage_options, or manage_network_options on a network.
		 */
		$cap = (string) apply_filters( 'axle_config_sync_capability', $default );

		return '' !== trim( $cap ) ? $cap : $default;
	}

	/**
	 * Whether a person is acting and the per-item capability checks apply.
	 * WP-CLI is never held to them, with or without --user: whoever runs it
	 * already has the whole server. Cron can run inside a visitor's own request
	 * (ALTERNATE_WP_CRON), so a signed-in user there is not the one acting.
	 *
	 * @return bool
	 */
	public static function acting_person(): bool {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return false;
		}
		if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
			return false;
		}

		return get_current_user_id() > 0;
	}

	/**
	 * Days a change set is kept.
	 *
	 * @return int 1 to 3650.
	 */
	public static function retention_days(): int {
		/**
		 * Filters how many days change sets are kept for undo.
		 *
		 * @param int $days Default 30.
		 */
		return max( 1, min( 3650, (int) apply_filters( 'axle_config_sync_retention_days', 30 ) ) );
	}

	/**
	 * How many change sets are kept at most.
	 *
	 * @return int 1 to 10000.
	 */
	public static function retention_count(): int {
		/**
		 * Filters how many change sets are kept at most.
		 *
		 * @param int $count Default 50.
		 */
		return max( 1, min( 10000, (int) apply_filters( 'axle_config_sync_retention_count', 50 ) ) );
	}

	/**
	 * Items applied in one request; more go through chunked REST calls.
	 *
	 * @return int 1 to 1000.
	 */
	public static function batch_size(): int {
		/**
		 * Filters how many items one request applies. The screen sends more in chunks.
		 *
		 * @param int $size Default 200.
		 */
		return max( 1, min( 1000, (int) apply_filters( 'axle_config_sync_apply_batch_size', 200 ) ) );
	}
}
