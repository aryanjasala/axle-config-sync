<?php
/**
 * User-facing messages, in one filterable map.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync;

defined( 'ABSPATH' ) || exit;

/**
 * Every message the plugin shows about an item or a refusal comes from here,
 * so a site can reword them with one filter.
 */
final class Messages {

	/**
	 * The map, built once per request after translations load.
	 *
	 * @var array<string, string>|null
	 */
	private static ?array $map = null;

	/**
	 * A message, with sprintf() arguments filled in.
	 *
	 * @param string $key     Message key.
	 * @param mixed  ...$args Arguments.
	 * @return string
	 */
	public static function get( string $key, ...$args ): string {
		$map     = self::all();
		$message = $map[ $key ] ?? $key;

		return $args ? vsprintf( $message, array_map( 'strval', $args ) ) : $message;
	}

	/**
	 * All messages.
	 *
	 * @return array<string, string>
	 */
	public static function all(): array {
		if ( null !== self::$map ) {
			return self::$map;
		}

		$defaults = array(
			/* translators: 1: post type label, 2: path. */
			'missing_post'       => __( '%1$s "%2$s" does not exist on this site.', 'axle-config-sync' ),
			/* translators: 1: taxonomy, 2: term slug. */
			'missing_term'       => __( 'Term "%2$s" in %1$s does not exist on this site.', 'axle-config-sync' ),
			/* translators: %s: file path in uploads. */
			'missing_attachment' => __( 'Media file "%s" does not exist on this site.', 'axle-config-sync' ),
			/* translators: %s: menu slug. */
			'missing_menu'       => __( 'Menu "%1$s" does not exist on this site. Apply menus/%1$s first.', 'axle-config-sync' ),
			/* translators: %s: reference type. */
			'unknown_ref'        => __( 'Unknown reference type "%s".', 'axle-config-sync' ),
			/* translators: 1: secret name, 2: constant name. */
			'secret_kept'        => __( 'Secret %1$s is not set on this site, so the live value is kept. Define %2$s in wp-config.php or the environment to set it.', 'axle-config-sync' ),
			/* translators: 1: secret name, 2: constant name. */
			'secret_missing'     => __( 'Secret %1$s is not set on this site and there is no live value to keep. Define %2$s in wp-config.php or the environment.', 'axle-config-sync' ),
			/* translators: %s: theme folder name. */
			'inactive_theme'     => __( 'Theme "%s" is not the active theme. Tick "Apply to an inactive theme too", or pass --inactive-theme in WP-CLI, to apply it anyway.', 'axle-config-sync' ),
			/* translators: 1: plugin, 2: version in the files, 3: version here. */
			'plugin_version'     => __( 'Exported with %1$s %2$s, this site runs %3$s. Its settings may have changed shape.', 'axle-config-sync' ),
			/* translators: %s: plugin. */
			'plugin_missing'     => __( 'Exported with %s active, which is not active on this site.', 'axle-config-sync' ),
			'email_value'        => __( 'Holds an email address. Consider an environment file (env/<environment>.json) for it, so each environment keeps its own.', 'axle-config-sync' ),
			'frozen'             => __( 'Axle Read-Only Mode has frozen this site, so nothing can be applied or undone until it is unfrozen.', 'axle-config-sync' ),
			/* translators: %s: item IDs. */
			'conflict'           => __( 'These items changed both in the files and on this site since the last sync: %s. Apply them anyway with force.', 'axle-config-sync' ),
			/* translators: %s: item IDs. */
			'dangerous'          => __( 'These items are dangerous changes: %s. Confirm you read them (or pass --allow-dangerous / allow_dangerous) to apply them.', 'axle-config-sync' ),
			/* translators: 1: item IDs, 2: change set ID. */
			'rollback_stuck'     => __( 'These items could not be put back and may hold the new value: %1$s. The values from before are kept in change set #%2$d.', 'axle-config-sync' ),
			'nothing_exported'   => __( 'No file was written, so there is nothing to download.', 'axle-config-sync' ),
			/* translators: %s: item IDs. */
			'changed_since_cli'  => __( 'These items changed after this apply, so undoing would overwrite newer changes: %s. Use --force to undo them.', 'axle-config-sync' ),
			'nothing'            => __( 'Nothing to apply: the chosen items are in sync or blocked.', 'axle-config-sync' ),
			/* translators: %s: item IDs. */
			'changed_since'      => __( 'These items changed after this apply, so undoing would overwrite newer changes: %s. Use "Undo anyway" to undo them.', 'axle-config-sync' ),
			/* translators: %s: directory path. */
			'not_writable'       => __( 'The config directory %s cannot be written. Make it writable, set AXLE_CONFIG_SYNC_DIR to a writable folder, or download the files as a zip.', 'axle-config-sync' ),
			'pr_not_configured'  => __( 'Pull requests are off. Define AXLE_CONFIG_SYNC_GITHUB_TOKEN and AXLE_CONFIG_SYNC_GITHUB_REPO (owner/name) in wp-config.php.', 'axle-config-sync' ),
			'pr_nothing'         => __( 'There is nothing to propose: none of these items can be written to a file.', 'axle-config-sync' ),
			'pr_same'            => __( 'There is nothing to propose: the repository already has these values.', 'axle-config-sync' ),
			'pr_branch'          => __( 'The branch name is not valid, so no pull request was opened.', 'axle-config-sync' ),
			/* translators: %s: error text. */
			'pr_http'            => __( 'GitHub could not be reached: %s', 'axle-config-sync' ),
			/* translators: 1: HTTP status, 2: GitHub message. */
			'pr_api'             => __( 'GitHub refused the request (%1$s): %2$s', 'axle-config-sync' ),
			/* translators: %s: nginx rule. */
			'directory_served'   => __( 'Not exported: the web server hands out the config directory, so anyone could download the files. Add this rule to the server block of the site config, reload nginx, then try again. Or move the directory outside the web root with AXLE_CONFIG_SYNC_DIR in wp-config.php. %s', 'axle-config-sync' ),
			/* translators: %s: nginx rule. */
			'served_unsure'      => __( 'Not exported: this site runs on nginx, which ignores the .htaccess file Config Sync wrote, and the check that would show whether the config directory is public did not get through. Add this rule to the server block of the site config, reload nginx, then try again. Or move the directory outside the web root with AXLE_CONFIG_SYNC_DIR in wp-config.php. If the rule is already in place, return false from the axle_config_sync_refuse_when_served filter. %s', 'axle-config-sync' ),
			'served_unsure_cli'  => __( 'The config directory is inside the web root, and the check that would show whether the web server hands it out did not get through. Make sure the directory is denied, or move it outside the web root with AXLE_CONFIG_SYNC_DIR.', 'axle-config-sync' ),
			/* translators: %s: JSON pointers. */
			'secret_in_file'     => __( 'Not written: a secret is still in plain text at %s. Mark it "not a secret" on the Track tab, or keep it out of the value.', 'axle-config-sync' ),
			/* translators: 1: number of pages. */
			'check_ok'           => __( 'Checked %d page(s) after the apply: all load.', 'axle-config-sync' ),
			/* translators: %s: pages. */
			'check_slow'         => __( 'These pages were slow to answer after the apply, which can be the cache warming up: %s. Nothing was undone.', 'axle-config-sync' ),
			/* translators: %s: pages. */
			'check_failed'       => __( 'These pages worked before the apply and do not now: %s. Undo the change set from History.', 'axle-config-sync' ),
			/* translators: 1: pages, 2: change set that was applied, 3: change set that undid it. */
			'check_undone'       => __( 'These pages worked before the apply and did not after it: %1$s. Change set #%2$d was undone by change set #%3$d.', 'axle-config-sync' ),
			/* translators: %s: pattern. */
			'pattern_broad'      => __( 'The pattern "%s" is too broad and is ignored. Use a longer prefix, or set AXLE_CONFIG_SYNC_ALLOW_WILDCARD to true in wp-config.php to allow it.', 'axle-config-sync' ),
			/* translators: 1: pattern, 2: limit. */
			'pattern_capped'     => __( 'The pattern "%1$s" matches more than %2$d options, so only the first %2$d are tracked. Narrow it, or raise the limit with the axle_config_sync_pattern_limit filter.', 'axle-config-sync' ),
			'never_sync'         => __( 'This item is never synced.', 'axle-config-sync' ),
			'item_forbidden'     => __( 'You are not allowed to change this item.', 'axle-config-sync' ),
			'item_unseen'        => __( 'You do not have the capability to see this item.', 'axle-config-sync' ),
			'undo_forbidden'     => __( 'This change set includes items you are not allowed to change, so you cannot undo it.', 'axle-config-sync' ),
			/* translators: %s: item IDs. */
			'undo_provider_off'  => __( 'This change set includes items whose kind of setting is switched off on the Track tab: %s. Turn it on first, then undo.', 'axle-config-sync' ),
			'not_tracked'        => __( 'This option is not tracked, so it is not exported. Track it first.', 'axle-config-sync' ),
			'bad_file'           => __( 'The file is not valid JSON for this plugin.', 'axle-config-sync' ),
			'woo_inactive'       => __( 'WooCommerce is not active on this site. The file is kept.', 'axle-config-sync' ),
			/* translators: %s: capability. */
			'woo_capability'     => __( 'Changing shipping and tax needs the %s capability.', 'axle-config-sync' ),
			'woo_bad_value'      => __( 'The file is missing part of this setting, or has it in the wrong shape, so none of it is applied.', 'axle-config-sync' ),
			/* translators: %s: shipping method type. */
			'woo_method_missing' => __( 'Needs the shipping method %s. Activate the plugin that adds it.', 'axle-config-sync' ),
			/* translators: %s: shipping class slug. */
			'woo_class_missing'  => __( 'Needs the shipping class %s, so apply the file of that class with this one.', 'axle-config-sync' ),
			/* translators: 1: shipping method type, 2: setting, 3: why. */
			'woo_bad_setting'    => __( 'The shipping method %1$s refuses the setting %2$s: %3$s', 'axle-config-sync' ),
			/* translators: 1: zone name, 2: location codes. */
			'woo_zone_overlap'   => __( 'The zone %1$s is only on this site and also covers %2$s. Check which one customers get.', 'axle-config-sync' ),
			/* translators: 1: number of rates, 2: limit. */
			'woo_tax_large'      => __( 'Too large to sync: %1$d tax rates, and the limit is %2$d. Tables this size usually come from a tax service.', 'axle-config-sync' ),
			/* translators: %d: position of the rate in the file. */
			'woo_bad_rate'       => __( 'Rate number %d in the file is not a complete, valid tax rate, so none of this class is applied.', 'axle-config-sync' ),
			/* translators: 1: name on this site, 2: name in the file. */
			'woo_class_name'     => __( 'The tax class keeps its name %1$s. WooCommerce cannot rename it to %2$s.', 'axle-config-sync' ),
			/* translators: 1: class name, 2: slug in the file. */
			'woo_class_taken'    => __( 'Another tax class here is already called %1$s, so %2$s cannot be created.', 'axle-config-sync' ),
			'dangerous_prices'   => __( 'This changes what customers pay at checkout.', 'axle-config-sync' ),
			/* translators: %s: option name. */
			'locked'             => __( '%s is managed in git on production, so this change was not saved. Change the file and deploy it, or choose "Change it here anyway".', 'axle-config-sync' ),
			/* translators: %s: option name. */
			'lock_not_managed'   => __( '%s is not managed in git on this site, so there is nothing to change here.', 'axle-config-sync' ),
			'lock_forbidden'     => __( 'You need the capability that owns this setting to change it here.', 'axle-config-sync' ),
			'lock_frozen'        => __( 'Axle Read-Only Mode has frozen this site, so a managed setting cannot be released now.', 'axle-config-sync' ),
			/* translators: 1: option name, 2: time the window ends. */
			'lock_released'      => __( 'You can change %1$s here until %2$s. The change is logged, and the setting is left out of drift reports until the next deploy puts the file value back.', 'axle-config-sync' ),
			/* translators: 1: what was typed, 2: the name after cleaning. */
			'name_cleaned'       => __( '"%1$s" has characters an option name cannot have. Use "%2$s" if that is the name you mean. Nothing was saved.', 'axle-config-sync' ),
			'rules_withheld'     => __( 'Saved on this site only: the config directory may be public, so config-sync.json was not written. See the Status tab.', 'axle-config-sync' ),
			'rules_unwritable'   => __( 'Saved on this site only: the config directory cannot be written.', 'axle-config-sync' ),
			/* translators: %s: capabilities. */
			'dangerous_role'     => __( 'Role gains %s.', 'axle-config-sync' ),
			'dangerous_change'   => __( 'This setting is on the dangerous list. A wrong value can lock people out or break the site.', 'axle-config-sync' ),
			'dangerous_public'   => __( 'Hides the production site from search engines.', 'axle-config-sync' ),
			'dangerous_remove'   => __( 'Removes it from this site.', 'axle-config-sync' ),
		);

		/**
		 * Filters the user-facing messages, keyed by name.
		 *
		 * Messages use sprintf() placeholders; keep the same ones.
		 *
		 * @param array<string, string> $messages Messages.
		 */
		$map = self::as_array( apply_filters( 'axle_config_sync_messages', $defaults ) );

		self::$map = array();
		foreach ( $defaults as $key => $default ) {
			self::$map[ $key ] = isset( $map[ $key ] ) && is_string( $map[ $key ] ) && '' !== trim( $map[ $key ] ) ? $map[ $key ] : $default;
		}

		return self::$map;
	}

	/**
	 * A filter result as an array of unknown values.
	 *
	 * @param mixed $value Filter result.
	 * @return array<mixed>
	 */
	public static function as_array( $value ): array {
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Forgets the cached map, for tests.
	 */
	public static function reset(): void {
		self::$map = null;
	}
}
