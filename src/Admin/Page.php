<?php
/**
 * Settings > Config Sync.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Admin;

use AryanX\Axle\ConfigSync\Drift;
use AryanX\Axle\ConfigSync\Engine;
use AryanX\Axle\ConfigSync\Environment;
use AryanX\Axle\ConfigSync\Import\WpCfm;
use AryanX\Axle\ConfigSync\Lock;
use AryanX\Axle\ConfigSync\Messages;
use AryanX\Axle\ConfigSync\Providers\Options;
use AryanX\Axle\ConfigSync\PullRequest;
use AryanX\Axle\ConfigSync\Recorder;
use AryanX\Axle\ConfigSync\Rules;
use AryanX\Axle\ConfigSync\Service;
use AryanX\Axle\ConfigSync\Settings;
use AryanX\Axle\ConfigSync\Verifier;

use const AryanX\Axle\ConfigSync\PLUGIN_FILE;
use const AryanX\Axle\ConfigSync\VERSION;

defined( 'ABSPATH' ) || exit;

/**
 * The screen with four tabs: Status (apply from files, write to files and the
 * WP-CFM import card), Drift, Track and History.
 * Forms that change something post to admin-post.php and come back with a
 * notice. Views live in View.
 */
final class Page implements Service {

	public const SLUG = 'axle-config-sync';
	public const TABS = array( 'status', 'drift', 'track', 'history' );

	/**
	 * Tabs that older links and bookmarks still use, and the tab each lives in now.
	 */
	public const LEGACY = array(
		'apply'  => 'status',
		'export' => 'status',
		'import' => 'status',
	);

	/**
	 * The engine.
	 *
	 * @var Engine
	 */
	private Engine $engine;

	/**
	 * The drift watch.
	 *
	 * @var Drift
	 */
	private Drift $drift;

	/**
	 * The WP-CFM importer.
	 *
	 * @var WpCfm
	 */
	private WpCfm $wpcfm;

	/**
	 * The lock.
	 *
	 * @var Lock|null
	 */
	private ?Lock $lock;

	/**
	 * The recorder of settings changes.
	 *
	 * @var Recorder|null
	 */
	private ?Recorder $recorder;

	/**
	 * Sets up the screen.
	 *
	 * @param Engine        $engine The engine.
	 * @param Drift         $drift  The drift watch.
	 * @param WpCfm         $wpcfm  The WP-CFM importer.
	 * @param Lock|null     $lock     The lock.
	 * @param Recorder|null $recorder The recorder.
	 */
	public function __construct( Engine $engine, Drift $drift, WpCfm $wpcfm, ?Lock $lock = null, ?Recorder $recorder = null ) {
		$this->engine   = $engine;
		$this->drift    = $drift;
		$this->wpcfm    = $wpcfm;
		$this->lock     = $lock;
		$this->recorder = $recorder;
	}

	/**
	 * Adds the menu and the form handlers.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PLUGIN_FILE ), array( $this, 'action_links' ) );
		foreach ( array( 'apply', 'export', 'bulk', 'track', 'track_add', 'lock_settings', 'undo', 'drift_check', 'drift_keep', 'drift_bulk', 'drift_expect', 'drift_expect_link', 'drift_notify', 'drift_download', 'import', 'dismiss_steps', 'recheck', 'record_start', 'record_stop', 'record_clear', 'record_track', 'check_settings' ) as $action ) {
			add_action( 'admin_post_axle_config_sync_' . $action, array( $this, 'handle_' . $action ) );
		}
	}

	/**
	 * Adds a link to the screen on the Plugins screen.
	 *
	 * @param mixed $links Action links.
	 * @return array
	 */
	public function action_links( $links ): array {
		$links = (array) $links;
		if ( current_user_can( Settings::capability() ) ) {
			array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Open Config Sync', 'axle-config-sync' ) . '</a>' );
		}

		return $links;
	}

	/**
	 * URL of a tab.
	 *
	 * @param string $tab  Tab.
	 * @param array  $args Extra query arguments.
	 * @return string
	 */
	public static function url( string $tab = 'status', array $args = array() ): string {
		if ( 'import' === $tab ) {
			$args['view'] = 'import';
		}
		$tab = self::LEGACY[ $tab ] ?? $tab;

		return add_query_arg(
			array_merge(
				array(
					'page' => self::SLUG,
					'tab'  => $tab,
				),
				$args
			),
			admin_url( 'options-general.php' )
		);
	}

	/**
	 * Adds Settings > Config Sync.
	 */
	public function add_page(): void {
		$hook = add_options_page( __( 'Config Sync', 'axle-config-sync' ), __( 'Config Sync', 'axle-config-sync' ), Settings::capability(), self::SLUG, array( $this, 'render' ) );
		if ( $hook ) {
			add_action( "admin_print_styles-{$hook}", array( $this, 'enqueue' ) );
			add_action( "load-{$hook}", array( $this, 'help' ) );
		}
	}

	/**
	 * The Help tabs: an overview and one tab for each job on the screen.
	 */
	public function help(): void {
		AxleUi::help_tabs(
			array(
				array(
					'id'      => 'overview',
					'title'   => __( 'Overview', 'axle-config-sync' ),
					'content' => '<p>' . esc_html__( 'Config Sync keeps your settings as JSON files in a folder you commit to git. This screen compares those files with the live site, one setting at a time, and moves values in either direction.', 'axle-config-sync' ) . '</p><p>' . esc_html__( 'Nothing is written to the site until you have seen a preview. Every apply can be undone from History.', 'axle-config-sync' ) . '</p><p>' . esc_html__( 'By default the files are in the axle-config-sync folder inside your uploads folder. Sites that already used wp-content/axle-config keep that folder. Many repositories leave uploads out of git. To keep the folder in a repository, set AXLE_CONFIG_SYNC_DIR in wp-config.php to a path the repository tracks.', 'axle-config-sync' ) . '</p><p>' . esc_html(
						sprintf(
							/* translators: %s: absolute path of the config folder. */
							__( 'This site uses: %s', 'axle-config-sync' ),
							$this->engine->directory()->path()
						)
					) . '</p>',
				),
				array(
					'id'      => 'status',
					'title'   => __( 'Status and apply', 'axle-config-sync' ),
					'content' => '<p>' . esc_html__( 'Status shows each setting as in sync, changed in files, changed on site, or both (a conflict). Tick items and choose "Apply from files" to copy file values onto this site after a preview with before and after, or "Write to files" to write the live values to the files. If this site has WP-CFM bundles, a card offers to import them: it never changes the site.', 'axle-config-sync' ) . '</p><p>' . esc_html__( 'Dangerous changes, such as a new default role, need an extra tick before they apply.', 'axle-config-sync' ) . '</p>',
				),
				array(
					'id'      => 'drift',
					'title'   => __( 'Drift', 'axle-config-sync' ),
					'content' => '<p>' . esc_html__( 'Drift is a setting someone changed on this site after the files were written. A daily check finds it and, when you turn it on, emails you or calls a webhook.', 'axle-config-sync' ) . '</p><p>' . esc_html__( 'For each item you can keep the live value (write it to the files) or put the files back (apply with a preview). Settings a site changes on purpose go on the expected list and are never reported.', 'axle-config-sync' ) . '</p>',
				),
				array(
					'id'      => 'track',
					'title'   => __( 'Track', 'axle-config-sync' ),
					'content' => '<p>' . esc_html__( 'The core settings screens are always tracked. Add plugin options by name or with a prefix_* pattern, and turn providers on or off. The rules are saved in the config directory, so git has them too.', 'axle-config-sync' ) . '</p><p>' . esc_html__( 'On production, a tracked setting that has a file is managed in git and cannot be saved from its settings screen unless someone chooses "Change it here anyway". The lock switch, that window and the drift alerts are on this tab.', 'axle-config-sync' ) . '</p>',
				),
				array(
					'id'      => 'history',
					'title'   => __( 'History and undo', 'axle-config-sync' ),
					'content' => '<p>' . esc_html__( 'Every apply is a change set. Undo puts the earlier values back and checks nothing changed since. An undo is a change set too, so you can undo it.', 'axle-config-sync' ) . '</p>',
				),
			)
		);
	}

	/**
	 * Styles and the script with the wp.hooks filters.
	 */
	public function enqueue(): void {
		AxleUi::enqueue();
		wp_enqueue_style( 'axle-config-sync-admin', plugins_url( 'assets/admin.css', PLUGIN_FILE ), array( AxleUi::HANDLE ), VERSION );
		wp_enqueue_script( 'axle-config-sync-admin', plugins_url( 'assets/admin.js', PLUGIN_FILE ), array( 'wp-hooks', 'wp-api-fetch', 'wp-i18n', 'wp-a11y' ), VERSION, true );
		wp_localize_script(
			'axle-config-sync-admin',
			'axleConfigSyncData',
			array(
				'batchSize' => Settings::batch_size(),
				'history'   => self::url( 'history' ),
				'i18n'      => array(
					/* translators: %d: number of items. */
					'confirm'  => __( 'This writes %d item(s) from the files to this site and replaces what is there now. You can undo it from History.', 'axle-config-sync' ),
					/* translators: 1: items applied, 2: items in total. */
					'progress' => __( 'Applied %1$d of %2$d items.', 'axle-config-sync' ),
					/* translators: %s: error message. */
					'failed'   => __( 'The apply stopped: %s Items applied so far are in History, where you can undo them. Fix the problem and apply the rest again.', 'axle-config-sync' ),
					'copied'   => __( 'Copied.', 'axle-config-sync' ),
					'copyFail' => __( 'Could not copy. Select the text and copy it by hand.', 'axle-config-sync' ),
					'applied'  => __( 'Apply finished. Opening History.', 'axle-config-sync' ),
				),
			)
		);
	}

	/**
	 * The current tab.
	 *
	 * @return string
	 */
	public static function tab(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab switch.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'status';
		$tab = self::LEGACY[ $tab ] ?? $tab;

		return in_array( $tab, self::TABS, true ) ? $tab : 'status';
	}

	/**
	 * The view inside the Status tab: the list, or the WP-CFM import.
	 *
	 * @return string status or import.
	 */
	public static function view(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view switch.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view switch.
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';

		return 'import' === $tab || 'import' === $view ? 'import' : 'status';
	}

	/**
	 * Renders the screen.
	 */
	public function render(): void {
		if ( ! current_user_can( Settings::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'axle-config-sync' ), 403 );
		}

		$view = new View( $this->engine, $this->drift, $this->wpcfm, $this->lock, $this->recorder );
		$view->render( self::tab(), $this->take_notice() );
	}

	/**
	 * Apply: from the Preview form.
	 */
	public function handle_apply(): void {
		$this->guard( 'axle_config_sync_apply' );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked in guard().
		$ids     = isset( $_POST['items'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['items'] ) ) : array();
		$force   = ! empty( $_POST['force'] );
		$confirm = ! empty( $_POST['confirm_dangerous'] );
		$theme   = ! empty( $_POST['inactive_theme'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$result = $this->engine->apply(
			$ids,
			array(
				'allow_dangerous' => $confirm,
				'force'           => $force,
				'inactive_theme'  => $theme,
				'via'             => 'admin',
			)
		);

		if ( is_wp_error( $result ) ) {
			$this->done( 'error', $result->get_error_message(), 'apply' );
			return;
		}
		if ( ! $result['applied'] ) {
			$this->done( 'warning', \AryanX\Axle\ConfigSync\Messages::get( 'nothing' ), 'apply' );
			return;
		}

		$message = sprintf(
			/* translators: 1: number of items, 2: change set ID. */
			_n( 'Applied %1$d item as change set #%2$d.', 'Applied %1$d items as change set #%2$d.', count( $result['applied'] ), 'axle-config-sync' ),
			count( $result['applied'] ),
			(int) $result['changeset']
		);
		if ( $result['changed'] ) {
			/* translators: %s: item IDs. */
			$message .= ' ' . sprintf( __( 'Applied with changes (a sanitize callback changed the value): %s.', 'axle-config-sync' ), implode( ', ', $result['changed'] ) );
		}

		if ( ! empty( $result['check'] ) ) {
			$message .= ' ' . Verifier::message( $result['check'] );
			if ( ! empty( $result['check']['undone'] ) ) {
				$this->done( 'warning', $message, 'history' );
				return;
			}
		}

		$this->done( 'success', $message, 'history', array( 'applied' => (int) $result['changeset'] ), array( 'undo' => (int) $result['changeset'] ) );
	}

	/**
	 * Track: the pages checked after an apply.
	 */
	public function handle_check_settings(): void {
		$this->guard( 'axle_config_sync_check_settings' );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked in guard().
		$enabled = ! empty( $_POST['check_enabled'] );
		$undo    = ! empty( $_POST['check_auto_undo'] );
		$lines   = isset( $_POST['check_urls'] ) ? sanitize_textarea_field( wp_unslash( $_POST['check_urls'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		Verifier::save( $enabled, $lines, $undo );

		$this->done( 'success', __( 'Page check settings saved.', 'axle-config-sync' ), 'track' );
	}

	/**
	 * Export: write files, or download them as a zip.
	 */
	public function handle_export(): void {
		$this->guard( 'axle_config_sync_export' );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked in guard().
		$all = isset( $_POST['scope'] ) && 'all' === sanitize_key( wp_unslash( $_POST['scope'] ) );
		$ids = isset( $_POST['items'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['items'] ) ) : array();
		$zip = ! empty( $_POST['zip'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$this->write_files( $all, $ids, $zip );
	}

	/**
	 * Status: the bulk actions on the list, "Apply from files" and "Write to files".
	 */
	public function handle_bulk(): void {
		$this->guard( 'axle_config_sync_bulk' );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked in guard().
		$do  = isset( $_POST['bulk'] ) ? sanitize_key( wp_unslash( $_POST['bulk'] ) ) : '';
		$ids = isset( $_POST['items'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['items'] ) ) : array();
		$old = ! empty( $_POST['inactive_theme'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( ! in_array( $do, array( 'apply', 'export', 'zip' ), true ) ) {
			$this->done( 'error', __( 'Choose a bulk action first.', 'axle-config-sync' ), 'status' );
			return;
		}
		if ( ! $ids ) {
			$this->done( 'error', __( 'Tick the items first.', 'axle-config-sync' ), 'status' );
			return;
		}

		if ( 'export' === $do || 'zip' === $do ) {
			$this->write_files( false, $ids, 'zip' === $do );
			return;
		}

		$args = array(
			'step'     => 'preview',
			'items'    => $ids,
			'_wpnonce' => wp_create_nonce( 'axle_config_sync_preview' ),
		);
		if ( $old ) {
			$args['inactive_theme'] = 1;
		}
		wp_safe_redirect( self::url( 'status', $args ) );
		exit;
	}

	/**
	 * Writes live values to files, or sends them as a zip.
	 *
	 * @param bool     $all Every tracked item.
	 * @param string[] $ids Item IDs.
	 * @param bool     $zip Download a zip instead.
	 */
	private function write_files( bool $all, array $ids, bool $zip ): void {
		if ( ! $all && ! $ids ) {
			$this->done( 'error', __( 'Pick the items to export, or export all tracked items.', 'axle-config-sync' ), 'status' );
			return;
		}

		if ( $zip ) {
			$file = $this->engine->export_zip( $all ? null : $ids );
			if ( is_wp_error( $file ) ) {
				$this->done( 'error', $file->get_error_message(), 'status' );
				return;
			}
			Download::send_file( $file, 'application/zip', 'axle-config-' . gmdate( 'Y-m-d' ) . '.zip' );
		}

		$result = $this->engine->export( $all ? null : $ids );
		if ( is_wp_error( $result ) ) {
			$this->done( 'error', $result->get_error_message(), 'status' );
			return;
		}

		$type    = $result['refused'] ? 'warning' : 'success';
		$message = sprintf(
			/* translators: 1: number of files, 2: directory. */
			_n( 'Wrote %1$d file to %2$s.', 'Wrote %1$d files to %2$s.', count( $result['written'] ), 'axle-config-sync' ),
			count( $result['written'] ),
			$result['directory']
		);

		$this->done(
			$type,
			$message . ' ' . __( 'Git shows what changed in them, and can put the old contents back.', 'axle-config-sync' ),
			'status',
			array(),
			array(
				'files'   => array_values( $result['written'] ),
				'refused' => $result['refused'],
			)
		);
	}

	/**
	 * Track: providers, tracked options and "not a secret" marks.
	 */
	public function handle_track(): void {
		$this->guard( 'axle_config_sync_track' );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked in guard().
		$on         = isset( $_POST['providers'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['providers'] ) ) : array();
		$lines      = isset( $_POST['options'] ) ? sanitize_textarea_field( wp_unslash( $_POST['options'] ) ) : '';
		$not_secret = isset( $_POST['not_secret'] ) ? sanitize_textarea_field( wp_unslash( $_POST['not_secret'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		// A kind of item the person may not use keeps its saved switch, whatever the form says.
		$providers = array();
		foreach ( array_keys( $this->engine->registry()->all() ) as $name ) {
			$providers[ $name ] = $this->engine->may_pattern( $name . '/*' )
				? in_array( $name, $on, true )
				: $this->engine->rules()->provider_on( $name );
		}

		// Tracked options belong to whoever may use options. Another person's lines are ignored and the saved ones stay.
		$options = array();
		$owners  = array();
		if ( ! $this->engine->may_pattern( 'options/*' ) ) {
			$saved   = $this->engine->rules()->all();
			$options = $saved['options'];
			$owners  = $saved['owners'];
			$lines   = '';
		}
		foreach ( preg_split( '/\R/', $lines ) ? preg_split( '/\R/', $lines ) : array() as $line ) {
			$parts   = array_map( 'trim', explode( '=', (string) $line, 2 ) );
			$pattern = Rules::clean_pattern( $parts[0] );
			if ( '' === $pattern ) {
				continue;
			}
			if ( $pattern !== $parts[0] ) {
				$this->done( 'error', Messages::get( 'name_cleaned', $parts[0], $pattern ), 'track' );
				return;
			}
			$options[] = $pattern;
			if ( isset( $parts[1] ) && '' !== $parts[1] ) {
				$owners[ $pattern ] = sanitize_key( $parts[1] );
			}
		}

		// Marks for items the person may not use stay as saved: theirs are ignored and the saved ones are kept.
		$marks = array();
		foreach ( array_filter( array_map( 'trim', (array) preg_split( '/\R/', $not_secret ) ) ) as $mark ) {
			if ( $this->engine->may_pattern( (string) explode( '#', $mark, 2 )[0] ) ) {
				$marks[] = $mark;
			}
		}
		foreach ( $this->engine->rules()->all()['not_secret'] as $mark ) {
			if ( ! $this->engine->may_pattern( (string) explode( '#', (string) $mark, 2 )[0] ) ) {
				$marks[] = (string) $mark;
			}
		}

		$written = $this->engine->rules()->save(
			array(
				'providers'  => $providers,
				'options'    => $options,
				'owners'     => $owners,
				'not_secret' => array_values( array_unique( $marks ) ),
			)
		);

		$this->done(
			$written ? 'success' : 'warning',
			$written
				/* translators: %s: file name. */
				? sprintf( __( 'Tracking rules saved to %s.', 'axle-config-sync' ), Rules::FILE )
				: $this->engine->rules()->saved_note(),
			'track'
		);
	}

	/**
	 * Whether the person may use options, which tracking, recording and the
	 * lock all work on. Says so and returns false when not.
	 *
	 * @return bool
	 */
	private function options_allowed(): bool {
		if ( $this->engine->may_pattern( 'options/*' ) ) {
			return true;
		}

		$this->done( 'error', Messages::get( 'item_forbidden' ), 'track' );

		return false;
	}

	/**
	 * Track: options picked in the list.
	 */
	public function handle_track_add(): void {
		$this->guard( 'axle_config_sync_track_add' );
		if ( ! $this->options_allowed() ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in guard().
		$raw = isset( $_POST['names'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['names'] ) ) : array();
		foreach ( $raw as $name ) {
			$cleaned = Rules::clean_pattern( $name );
			if ( trim( $name ) !== $cleaned ) {
				$this->done( 'error', Messages::get( 'name_cleaned', $name, $cleaned ), 'track' );
				return;
			}
		}
		$names = array_values( array_filter( array_map( array( Rules::class, 'clean_pattern' ), $raw ), array( Options::class, 'allowed' ) ) );

		if ( ! $names ) {
			$this->done( 'error', __( 'Pick at least one option.', 'axle-config-sync' ), 'track' );
			return;
		}

		$rules            = $this->engine->rules()->all();
		$rules['options'] = array_merge( $rules['options'], $names );
		$written          = $this->engine->rules()->save( $rules );

		/* translators: %s: option names. */
		$message = sprintf( __( 'Now tracking: %s.', 'axle-config-sync' ), implode( ', ', $names ) );
		$this->done( $written ? 'success' : 'warning', $written ? $message : $message . ' ' . $this->engine->rules()->saved_note(), 'track' );
	}

	/**
	 * Track: start recording which options a settings screen changes.
	 */
	public function handle_record_start(): void {
		$this->guard( 'axle_config_sync_record_start' );
		if ( ! $this->options_allowed() ) {
			return;
		}

		if ( $this->recorder ) {
			$this->recorder->start();
		}

		$this->done( 'success', __( 'Recording. Open the settings of the plugin in another tab, save them, then come back here and stop.', 'axle-config-sync' ), 'track' );
	}

	/**
	 * Track: stop the recording and show what changed.
	 */
	public function handle_record_stop(): void {
		$this->guard( 'axle_config_sync_record_stop' );
		if ( ! $this->options_allowed() ) {
			return;
		}

		$names = $this->recorder ? $this->recorder->stop() : array();

		$this->done(
			$names ? 'success' : 'warning',
			$names
				/* translators: %d: number of options. */
				? sprintf( _n( 'Recording stopped: %d option changed. Pick what to track below.', 'Recording stopped: %d options changed. Pick what to track below.', count( $names ), 'axle-config-sync' ), count( $names ) )
				: __( 'Recording stopped. No option that could be tracked changed, so there is nothing to add.', 'axle-config-sync' ),
			'track'
		);
	}

	/**
	 * Track: throw a recording away.
	 */
	public function handle_record_clear(): void {
		$this->guard( 'axle_config_sync_record_clear' );
		if ( ! $this->options_allowed() ) {
			return;
		}

		if ( $this->recorder ) {
			$this->recorder->clear();
		}

		$this->done( 'success', __( 'The recording was discarded.', 'axle-config-sync' ), 'track' );
	}

	/**
	 * Track: add the patterns picked from a recording.
	 */
	public function handle_record_track(): void {
		$this->guard( 'axle_config_sync_record_track' );
		if ( ! $this->options_allowed() ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked in guard().
		$picked = isset( $_POST['patterns'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['patterns'] ) ) : array();
		$owners = isset( $_POST['owners'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['owners'] ) ) : array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$patterns = array();
		foreach ( $picked as $pattern ) {
			$pattern              = Rules::clean_pattern( $pattern );
			$patterns[ $pattern ] = (string) ( $owners[ $pattern ] ?? '' );
		}

		$added = $this->recorder && $patterns ? $this->recorder->track( $patterns ) : array();
		if ( ! $added ) {
			$this->done( 'error', __( 'Pick at least one pattern to track.', 'axle-config-sync' ), 'track' );
			return;
		}

		/* translators: %s: patterns. */
		$message = sprintf( __( 'Now tracking: %s.', 'axle-config-sync' ), implode( ', ', $added ) );
		$note    = $this->engine->rules()->saved_note();
		$this->done( '' === $note ? 'success' : 'warning', trim( $message . ' ' . $note ), 'track' );
	}

	/**
	 * History: undo a change set.
	 */
	public function handle_undo(): void {
		$this->guard( 'axle_config_sync_undo' );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked in guard().
		$id    = isset( $_POST['changeset'] ) ? absint( wp_unslash( $_POST['changeset'] ) ) : 0;
		$force = ! empty( $_POST['force'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$result = $this->engine->undo( $id, $force, 'admin' );
		if ( is_wp_error( $result ) ) {
			$extra = 'axle_config_sync_changed_since' === $result->get_error_code() ? array( 'undo_anyway' => $id ) : array();
			$this->done( 'error', $result->get_error_message(), 'history', array(), $extra );
			return;
		}

		/* translators: 1: undone change set, 2: new change set. */
		$this->done( 'success', sprintf( __( 'Undid change set #%1$d. The undo is change set #%2$d, so you can undo it too.', 'axle-config-sync' ), (int) $result['undone'], (int) $result['changeset'] ), 'history', array( 'undone' => (int) $result['undone'] ), array( 'undo' => (int) $result['changeset'] ) );
	}

	/**
	 * Track: the lock switch and how long "Change it here anyway" lasts.
	 */
	public function handle_lock_settings(): void {
		$this->guard( 'axle_config_sync_lock_settings' );
		if ( ! $this->options_allowed() ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked in guard().
		$enabled = ! empty( $_POST['lock_enabled'] );
		$minutes = isset( $_POST['lock_minutes'] ) ? absint( wp_unslash( $_POST['lock_minutes'] ) ) : 30;
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( $this->lock ) {
			$this->lock->save_settings( $enabled, $minutes );
		}

		$this->done( 'success', __( 'Lock settings saved.', 'axle-config-sync' ), 'track' );
	}

	/**
	 * Drift: the bulk action on the ticked rows.
	 */
	public function handle_drift_bulk(): void {
		$this->guard( 'axle_config_sync_drift_bulk' );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked in guard().
		$do  = isset( $_POST['bulk'] ) ? sanitize_key( wp_unslash( $_POST['bulk'] ) ) : '';
		$ids = isset( $_POST['items'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['items'] ) ) : array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( ! in_array( $do, array( 'keep', 'putback', 'expect', 'pr' ), true ) ) {
			$this->done( 'error', __( 'Choose a bulk action first.', 'axle-config-sync' ), 'drift' );
			return;
		}
		if ( ! $ids ) {
			$this->done( 'error', __( 'Tick the items first.', 'axle-config-sync' ), 'drift' );
			return;
		}

		if ( 'putback' === $do ) {
			wp_safe_redirect(
				self::url(
					'status',
					array(
						'step'     => 'preview',
						'items'    => $ids,
						'_wpnonce' => wp_create_nonce( 'axle_config_sync_preview' ),
					)
				)
			);
			exit;
		}

		if ( 'expect' === $do ) {
			if ( ! $this->expectable( $ids ) || ! $this->may_expect( $ids ) ) {
				return;
			}
			$this->drift->expect( $ids );
			$this->drift->check( 'admin', false );
			$this->done( 'success', __( 'Added to the expected list. Changes to these items are no longer reported. Take them off the list below to report them again.', 'axle-config-sync' ), 'drift' );
			return;
		}

		if ( 'pr' === $do ) {
			$this->handle_drift_pull_request( $ids );
			return;
		}

		$this->handle_drift_keep_ids( $ids, false );
	}

	/**
	 * Drift: propose the live values to git as a pull request.
	 *
	 * @param string[] $ids Item IDs.
	 */
	private function handle_drift_pull_request( array $ids ): void {
		$result = ( new PullRequest( $this->engine, $this->drift ) )->open( $ids );
		if ( is_wp_error( $result ) ) {
			$this->done( 'error', $result->get_error_message(), 'drift' );
			return;
		}

		$message = sprintf(
			/* translators: 1: pull request number, 2: address. */
			__( 'Opened pull request #%1$d: %2$s. Nothing was written on this server. Merge it, then deploy.', 'axle-config-sync' ),
			$result['number'],
			$result['url']
		);
		$this->done( $result['refused'] ? 'warning' : 'success', $message, 'drift', array(), array( 'refused' => $result['refused'] ) );
	}

	/**
	 * Drift: run the check now.
	 */
	public function handle_drift_check(): void {
		$this->guard( 'axle_config_sync_drift_check' );

		$result = $this->drift->check( 'admin' );
		$count  = count( $result['items'] );
		if ( ! $count ) {
			$this->done( 'success', __( 'No drift. Every tracked setting on this site still matches its file, or has not changed since the files were written.', 'axle-config-sync' ), 'drift' );
			return;
		}

		$this->done(
			'warning',
			sprintf(
				/* translators: 1: number of drifted items, 2: number of new ones. */
				_n( '%1$d setting changed on this site since the files were written (%2$d new).', '%1$d settings changed on this site since the files were written (%2$d new).', $count, 'axle-config-sync' ),
				$count,
				count( $result['new'] )
			),
			'drift'
		);
	}

	/**
	 * Drift: write the live values to the files.
	 */
	public function handle_drift_keep(): void {
		$this->guard( 'axle_config_sync_drift_keep' );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked in guard().
		$all = isset( $_POST['scope'] ) && 'all' === sanitize_key( wp_unslash( $_POST['scope'] ) );
		$ids = isset( $_POST['items'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['items'] ) ) : array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$this->handle_drift_keep_ids( $ids, $all );
	}

	/**
	 * Writes the live values of drifted items to the files.
	 *
	 * @param string[] $ids Item IDs.
	 * @param bool     $all Every drifted item.
	 */
	private function handle_drift_keep_ids( array $ids, bool $all ): void {
		if ( ! $all && ! $ids ) {
			$this->done( 'error', __( 'Pick the items to keep, or keep all of them.', 'axle-config-sync' ), 'drift' );
			return;
		}
		if ( ! $this->engine->directory()->writable() ) {
			$this->done( 'error', Messages::get( 'not_writable', $this->engine->directory()->path() ), 'drift' );
			return;
		}

		$result = $this->drift->keep( $all ? array() : $ids );
		if ( is_wp_error( $result ) ) {
			$this->done( 'error', $result->get_error_message(), 'drift' );
			return;
		}

		$message = sprintf(
			/* translators: %d: number of files. */
			_n( 'Wrote %d file with the live value. Git shows the change; commit it to keep it.', 'Wrote %d files with the live values. Git shows the changes; commit them to keep them.', count( $result['written'] ), 'axle-config-sync' ),
			count( $result['written'] )
		);
		$this->done( $result['refused'] ? 'warning' : 'success', $message, 'drift', array(), array( 'refused' => $result['refused'] ) );
	}

	/**
	 * Drift: add items to, or take them off, the expected list.
	 */
	public function handle_drift_expect(): void {
		$this->guard( 'axle_config_sync_drift_expect' );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked in guard().
		$remove = isset( $_POST['mode'] ) && 'remove' === sanitize_key( wp_unslash( $_POST['mode'] ) );
		$ids    = isset( $_POST['items'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['items'] ) ) : array();
		$typed  = isset( $_POST['pattern'] ) ? Drift::clean_id( sanitize_text_field( wp_unslash( $_POST['pattern'] ) ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( '' !== $typed ) {
			$ids[] = $typed;
		}
		if ( ! $ids ) {
			$this->done( 'error', __( 'Pick an item or type an item ID.', 'axle-config-sync' ), 'drift' );
			return;
		}

		if ( ! $remove && ! $this->expectable( $ids ) ) {
			return;
		}

		if ( ! $this->may_expect( $ids, $remove ) ) {
			return;
		}

		if ( $remove ) {
			$this->drift->unexpect( $ids );
			$this->done( 'success', __( 'Taken off the expected list. Changes to these items are reported again.', 'axle-config-sync' ), 'drift' );
			return;
		}

		$this->drift->expect( $ids );
		$this->drift->check( 'admin', false );
		$this->done( 'success', __( 'Added to the expected list. Changes to these items are no longer reported. Take them off the list below to report them again.', 'axle-config-sync' ), 'drift' );
	}

	/**
	 * Whether the person may stop reporting these items. Not reporting a change
	 * hides it from everyone, so it takes the same capability as seeing it.
	 * Says so and returns false when one of them is not allowed.
	 *
	 * @param string[] $ids    Item IDs or patterns.
	 * @param bool     $remove Whether they are taken off the list, which compares them as listed.
	 * @return bool
	 */
	private function may_expect( array $ids, bool $remove = false ): bool {
		foreach ( $ids as $id ) {
			// Check the ID that is stored: a bare option name becomes options/<name>.
			$stored = $remove ? Drift::clean_id( $id ) : (string) $this->drift->expectable( $id );
			if ( ! $this->engine->may_pattern( $stored ) ) {
				$this->done( 'error', Messages::get( 'item_forbidden' ), 'drift' );
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether every ID can go on the expected list. Says so and returns false
	 * when one cannot.
	 *
	 * @param string[] $ids Item IDs or patterns.
	 * @return bool
	 */
	private function expectable( array $ids ): bool {
		foreach ( $ids as $id ) {
			if ( null === $this->drift->expectable( $id ) ) {
				$this->done( 'error', __( 'Pick an item or type an item ID.', 'axle-config-sync' ), 'drift' );
				return false;
			}
		}

		return true;
	}

	/**
	 * Drift: "Expect this change" as a row action link.
	 */
	public function handle_drift_expect_link(): void {
		check_admin_referer( 'axle_config_sync_drift_expect_link' );
		if ( ! current_user_can( Settings::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'axle-config-sync' ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Checked above.
		$id = isset( $_GET['item'] ) ? Drift::clean_id( sanitize_text_field( wp_unslash( $_GET['item'] ) ) ) : '';
		if ( '' === $id ) {
			$this->done( 'error', __( 'Pick an item or type an item ID.', 'axle-config-sync' ), 'drift' );
			return;
		}

		if ( ! $this->expectable( array( $id ) ) || ! $this->may_expect( array( $id ) ) ) {
			return;
		}

		$this->drift->expect( array( $id ) );
		$this->drift->check( 'admin', false );
		$this->done( 'success', __( 'Added to the expected list. Changes to these items are no longer reported. Take them off the list below to report them again.', 'axle-config-sync' ), 'drift' );
	}

	/**
	 * Drift: email and webhook settings.
	 */
	public function handle_drift_notify(): void {
		$this->guard( 'axle_config_sync_drift_notify' );

		if ( ! $this->engine->may_pattern( '*' ) ) {
			$this->done( 'error', __( 'Only a person who may see every kind of setting can change where drift alerts go.', 'axle-config-sync' ), 'track' );
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked in guard().
		$email    = ! empty( $_POST['email'] );
		$email_to = isset( $_POST['email_to'] ) ? sanitize_email( wp_unslash( $_POST['email_to'] ) ) : '';
		$webhook  = isset( $_POST['webhook'] ) ? esc_url_raw( wp_unslash( $_POST['webhook'] ), array( 'http', 'https' ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$this->drift->save_settings(
			array(
				'email'    => $email,
				'email_to' => $email_to,
				'webhook'  => $webhook,
			)
		);

		if ( '' !== $webhook && '' === $this->drift->settings()['webhook'] ) {
			$this->done( 'warning', __( 'The webhook address was not saved: it must be a public http or https URL. The other settings were saved.', 'axle-config-sync' ), 'track' );
			return;
		}

		$this->done( 'success', __( 'Drift alerts saved.', 'axle-config-sync' ), 'track' );
	}

	/**
	 * Drift: download the file an item would get, for when the folder is not writable.
	 */
	public function handle_drift_download(): void {
		check_admin_referer( 'axle_config_sync_drift_download' );
		if ( ! current_user_can( Settings::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'axle-config-sync' ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Checked above.
		$id       = isset( $_GET['item'] ) ? $this->engine->normalize_id( sanitize_text_field( wp_unslash( $_GET['item'] ) ) ) : '';
		$provider = $this->engine->registry()->for_item( $id );
		if ( ! $provider || ! $provider->exists( $id ) || null === $this->engine->row( $id ) ) {
			wp_die( esc_html__( 'There is no such item on this site.', 'axle-config-sync' ), 404 );
		}

		$compose = $this->engine->compose_file( $id, $provider->read( $id ) );
		if ( '' !== $compose['error'] ) {
			wp_die( esc_html( $compose['error'] ), 422 );
		}

		Download::send( (string) $compose['json'], 'application/json; charset=utf-8', basename( $provider->file( $id ) ) );
	}

	/**
	 * Import: write Config Sync files from WP-CFM bundles.
	 */
	public function handle_import(): void {
		$this->guard( 'axle_config_sync_import' );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in guard().
		$names = isset( $_POST['bundles'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['bundles'] ) ) : array();
		if ( ! $names ) {
			$this->done( 'error', __( 'Pick at least one bundle to import.', 'axle-config-sync' ), 'import' );
			return;
		}

		$result = $this->wpcfm->import( $names );
		if ( is_wp_error( $result ) ) {
			$this->done( 'error', $result->get_error_message(), 'import' );
			return;
		}

		$skipped = array();
		foreach ( $result['plan']['items'] as $row ) {
			if ( 'skip' === $row['action'] ) {
				$skipped[ $row['bundle'] . ': ' . $row['key'] ] = $row['reason'];
			}
		}

		$message = sprintf(
			/* translators: 1: number of files, 2: number of items left out. */
			_n( 'Wrote %1$d Config Sync file from WP-CFM. %2$d item was left out.', 'Wrote %1$d Config Sync files from WP-CFM. %2$d items were left out.', count( $result['written'] ), 'axle-config-sync' ),
			count( $result['written'] ),
			count( $skipped ) + count( $result['refused'] )
		);
		$message .= ' ' . __( 'Nothing was applied to this site, and the WP-CFM files were not touched. Git shows the new files.', 'axle-config-sync' );
		if ( ! empty( $result['rules_note'] ) ) {
			$message .= ' ' . $result['rules_note'];
		}

		$this->done(
			$skipped || $result['refused'] || ! empty( $result['rules_note'] ) ? 'warning' : 'success',
			$message,
			'import',
			array(),
			array(
				'files'   => array_values( $result['written'] ),
				'refused' => array_merge( $skipped, $result['refused'] ),
			)
		);
	}

	/**
	 * Forgets the cached "is the directory served" result and looks again.
	 */
	public function handle_recheck(): void {
		$this->guard( 'axle_config_sync_recheck' );
		$this->engine->directory()->reachability( true );
		wp_safe_redirect( wp_get_referer() ? (string) wp_get_referer() : self::url() );
		exit;
	}

	/**
	 * Get started: hide the card for this user.
	 */
	public function handle_dismiss_steps(): void {
		$this->guard( 'axle_config_sync_dismiss_steps' );
		update_user_meta( get_current_user_id(), 'axle_config_sync_steps_dismissed', 1 );
		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * Checks the capability and nonce of a form.
	 *
	 * @param string $action Nonce action.
	 */
	private function guard( string $action ): void {
		check_admin_referer( $action );
		if ( ! current_user_can( Settings::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'axle-config-sync' ), 403 );
		}
	}

	/**
	 * Stores a notice for the next screen and redirects there.
	 *
	 * @param string $type    success, warning or error.
	 * @param string $message Message.
	 * @param string $tab     Tab to go to.
	 * @param array  $args    Extra query arguments.
	 * @param array  $extra   Extra data for the notice.
	 */
	private function done( string $type, string $message, string $tab, array $args = array(), array $extra = array() ): void {
		set_transient(
			'axle_config_sync_notice_' . get_current_user_id(),
			array_merge(
				$extra,
				array(
					'type'    => $type,
					'message' => $message,
				)
			),
			MINUTE_IN_SECONDS
		);

		wp_safe_redirect( self::url( $tab, $args ) );
		exit;
	}

	/**
	 * The stored notice, once.
	 *
	 * @return array|null
	 */
	private function take_notice(): ?array {
		$key    = 'axle_config_sync_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) ) {
			return null;
		}
		delete_transient( $key );

		return $notice;
	}

	/**
	 * Environment name and source, for the header.
	 *
	 * @return array{name: string, source: string}
	 */
	public static function environment(): array {
		return Environment::detect();
	}
}
