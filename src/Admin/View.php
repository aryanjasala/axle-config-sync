<?php
/**
 * The markup of Settings > Config Sync.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Admin;

use AryanX\Axle\ConfigSync\Codec;
use AryanX\Axle\ConfigSync\Engine;
use AryanX\Axle\ConfigSync\Directory;
use AryanX\Axle\ConfigSync\Drift;
use AryanX\Axle\ConfigSync\Environment;
use AryanX\Axle\ConfigSync\Import\WpCfm;
use AryanX\Axle\ConfigSync\Lock;
use AryanX\Axle\ConfigSync\Pointer;
use AryanX\Axle\ConfigSync\Providers\Options;
use AryanX\Axle\ConfigSync\PullRequest;
use AryanX\Axle\ConfigSync\Recorder;
use AryanX\Axle\ConfigSync\Rules;
use AryanX\Axle\ConfigSync\Settings;
use AryanX\Axle\ConfigSync\Verifier;

defined( 'ABSPATH' ) || exit;

/**
 * Prints each tab. Everything is escaped where it is printed.
 */
final class View {

	private const PER_PAGE = 50;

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
	 * Sets up the view.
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
	 * Prints the screen.
	 *
	 * @param string     $tab    Current tab.
	 * @param array|null $notice Notice from the last action.
	 */
	public function render( string $tab, ?array $notice ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only flags for the JS actions.
		$applied = isset( $_GET['applied'] ) ? absint( $_GET['applied'] ) : 0;
		$undone  = isset( $_GET['undone'] ) ? absint( $_GET['undone'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$env  = Environment::detect();
		$tone = array(
			'production' => 'warning',
			'staging'    => 'info',
		);

		printf( '<div class="wrap axle-ui acs-page" data-applied="%d" data-undone="%d">', (int) $applied, (int) $undone );
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Config Sync', 'axle-config-sync' ) . '</h1>';
		echo ' <span class="axle-status axle-badge axle-badge--' . esc_attr( $tone[ $env['name'] ] ?? 'neutral' ) . ' acs-env">' . esc_html( ucfirst( $env['name'] ) ) . '</span>';
		echo '<hr class="wp-header-end">';

		$this->notice( $notice );
		$this->tabs( $tab );
		$this->intro( $tab );
		$this->header( $env );

		echo '<div class="acs-tab acs-tab-' . esc_attr( $tab ) . '">';
		switch ( $tab ) {
			case 'drift':
				$this->drift_tab();
				break;
			case 'track':
				$this->track_tab();
				break;
			case 'history':
				$this->history_tab( is_array( $notice ) ? (int) ( $notice['undo_anyway'] ?? 0 ) : 0 );
				break;
			default:
				$this->status_tab();
		}
		echo '</div>';
		AxleUi::footer();
		echo '</div>';
	}

	/**
	 * The one sentence that says what the current screen is for.
	 *
	 * @param string $tab Current tab.
	 */
	private function intro( string $tab ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only view switches.
		$item    = isset( $_GET['item'] ) ? sanitize_text_field( wp_unslash( $_GET['item'] ) ) : '';
		$preview = isset( $_GET['step'] ) && 'preview' === sanitize_key( wp_unslash( $_GET['step'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$intros = array(
			'status'  => __( 'Compare the settings on this site with the files in the config directory, one item at a time. Tick items to apply them from the files or write them to the files.', 'axle-config-sync' ),
			'drift'   => __( 'Settings someone changed on this site after the files were written. Keep the live value in the files, or put the files back before the next deploy overwrites it.', 'axle-config-sync' ),
			/* translators: %s: file name. */
			'track'   => sprintf( __( 'Choose what Config Sync tracks, which tracked settings are locked on production, and who hears about drift. The rules are saved to %s in the config directory, so they are in git and reviewed like the rest.', 'axle-config-sync' ), Rules::FILE ),
			'history' => __( 'Every apply is a change set. Undo puts the earlier values back, and asks you to confirm if something changed since.', 'axle-config-sync' ),
		);

		$text = $intros[ $tab ] ?? '';
		if ( 'status' === $tab && 'import' === Page::view() ) {
			$text = __( 'Bring WP-CFM bundles over as Config Sync files. The site is not changed, and the WP-CFM files stay as they are.', 'axle-config-sync' );
			if ( isset( $_GET['step'] ) && 'preview' === sanitize_key( wp_unslash( $_GET['step'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view switch.
				$text = __( 'Check how each WP-CFM item maps. Nothing is written until you confirm, and the site is never changed.', 'axle-config-sync' );
			}
		} elseif ( 'status' === $tab && '' !== $item ) {
			$text = __( 'See this item in the files and on this site. Apply the file value after you have read the difference.', 'axle-config-sync' );
		} elseif ( 'status' === $tab && $preview ) {
			$text = __( 'Check what will change. Nothing is written until you apply, and you can undo an apply from History.', 'axle-config-sync' );
		}

		echo '<p class="axle-intro">' . esc_html( $text ) . '</p>';
	}

	/**
	 * The notice from the last action.
	 *
	 * @param array|null $notice Notice.
	 */
	private function notice( ?array $notice ): void {
		if ( ! $notice ) {
			return;
		}

		$type = in_array( $notice['type'] ?? '', array( 'success', 'warning', 'error' ), true ) ? $notice['type'] : 'info';
		echo '<div class="notice notice-' . esc_attr( $type ) . ' acs-notice" role="status"><p>' . esc_html( (string) ( $notice['message'] ?? '' ) );
		if ( ! empty( $notice['undo'] ) ) {
			/* translators: %d: change set ID. */
			echo ' <a href="' . esc_url( Page::url( 'history', array( 'undo' => (int) $notice['undo'] ) ) . '#acs-undo-' . (int) $notice['undo'] ) . '">' . esc_html( sprintf( __( 'Undo change set #%d', 'axle-config-sync' ), (int) $notice['undo'] ) ) . '</a>';
		}
		echo '</p>';

		if ( ! empty( $notice['files'] ) ) {
			echo '<details><summary>' . esc_html__( 'Files written', 'axle-config-sync' ) . '</summary><ul class="acs-files">';
			foreach ( (array) $notice['files'] as $file ) {
				echo '<li><code>' . esc_html( (string) $file ) . '</code></li>';
			}
			echo '</ul></details>';
		}
		if ( ! empty( $notice['refused'] ) ) {
			echo '<ul class="acs-refused">';
			foreach ( (array) $notice['refused'] as $id => $reason ) {
				echo '<li><code>' . esc_html( (string) $id ) . '</code> ' . esc_html( (string) $reason ) . '</li>';
			}
			echo '</ul>';
		}
		echo '</div>';
	}

	/**
	 * Environment, directory, last export and apply.
	 *
	 * @param array $env Environment name and source.
	 */
	private function header( array $env ): void {
		$directory = $this->engine->directory();
		$state     = $this->engine->state()->all();

		echo '<section class="axle-card acs-header" aria-label="' . esc_attr__( 'This site', 'axle-config-sync' ) . '">';
		echo '<dl class="axle-facts">';
		/* translators: 1: environment name, 2: where the environment came from. */
		echo '<dt>' . esc_html__( 'Environment', 'axle-config-sync' ) . '</dt><dd>' . esc_html( sprintf( __( '%1$s, from %2$s', 'axle-config-sync' ), ucfirst( $env['name'] ), $env['source'] ) ) . '</dd>';
		echo '<dt>' . esc_html__( 'Config directory', 'axle-config-sync' ) . '</dt><dd><code>' . esc_html( $directory->path() ) . '</code> ';
		echo $directory->writable() ? '<span class="axle-badge axle-badge--good">' . esc_html__( 'Writable', 'axle-config-sync' ) . '</span>' : '<span class="axle-badge axle-badge--error">' . esc_html__( 'Not writable', 'axle-config-sync' ) . '</span>';
		echo '</dd>';
		echo wp_kses( '<dt>' . esc_html__( 'Last export', 'axle-config-sync' ) . '</dt><dd>' . self::when_who( $state['last_export'] ) . '</dd>', Html::allowed() );
		echo wp_kses( '<dt>' . esc_html__( 'Last apply', 'axle-config-sync' ) . '</dt><dd>' . self::when_who( $state['last_apply'] ) . '</dd>', Html::allowed() );
		if ( $this->lock ) {
			echo '<dt>' . esc_html__( 'Managed in git', 'axle-config-sync' ) . '</dt><dd>' . esc_html( $this->lock_line() ) . ' <a href="' . esc_url( Page::url( 'track' ) . '#acs-lock-title' ) . '">' . esc_html__( 'Lock settings', 'axle-config-sync' ) . '</a></dd>';
		}
		echo wp_kses( '<dt>' . esc_html__( 'Last drift check', 'axle-config-sync' ) . '</dt><dd>' . AxleUi::relative_time( $this->drift->state()['checked_at'], __( 'Not yet', 'axle-config-sync' ) ) . '</dd>', Html::allowed() );
		echo '</dl></section>';

		$this->web_root_notice();
		$this->ignored_folder_notice();
		$this->rejected_folder_notice();

		if ( $this->engine->frozen() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( \AryanX\Axle\ConfigSync\Messages::get( 'frozen' ) ) . '</p></div>';
		}
	}

	/**
	 * One line about the lock for the header.
	 *
	 * @return string
	 */
	private function lock_line(): string {
		if ( ! $this->lock || ! $this->lock->production() ) {
			return __( 'Not locked: only production locks settings.', 'axle-config-sync' );
		}
		if ( ! $this->lock->enabled() ) {
			return __( 'Lock is off.', 'axle-config-sync' );
		}

		return sprintf(
			/* translators: %d: number of settings. */
			_n( '%d setting is locked on this site.', '%d settings are locked on this site.', count( $this->lock->managed_names() ), 'axle-config-sync' ),
			count( $this->lock->managed_names() )
		);
	}

	/**
	 * Warns when the directory may be served over HTTP, with the rule to add
	 * for the web server this site runs on.
	 */
	private function web_root_notice(): void {
		$directory = $this->engine->directory();
		if ( ! $directory->inside_web_root() || ! $directory->exists() ) {
			return;
		}

		$reach = $directory->reachability();
		$nginx = Directory::ignores_htaccess();
		$again = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="acs-recheck"><input type="hidden" name="action" value="axle_config_sync_recheck">' . wp_nonce_field( 'axle_config_sync_recheck', '_wpnonce', true, false ) . '<button type="submit" class="button button-small">' . esc_html__( 'Check again', 'axle-config-sync' ) . '</button></form>';

		if ( 'blocked' === $reach ) {
			echo '<div class="acs-webroot acs-webroot-ok"><span class="axle-badge axle-badge--good">' . esc_html__( 'Protected', 'axle-config-sync' ) . '</span> ' . esc_html__( 'The directory is inside the web root, and the web server refuses requests for it.', 'axle-config-sync' ) . '</div>';
			return;
		}

		if ( 'reachable' === $reach ) {
			$class = 'notice-error';
			$text  = $nginx
				? __( 'Anyone can download these files: the web server hands out the config directory, and nginx ignores the .htaccess file Config Sync wrote. Add this rule to the server block of the site config, reload nginx, then check again. Or move the directory outside the web root with AXLE_CONFIG_SYNC_DIR in wp-config.php.', 'axle-config-sync' )
				: __( 'Anyone can download these files: the web server hands out the config directory. Allow .htaccess overrides for it (AllowOverride All), or add a rule like this one for your server, or move the directory outside the web root with AXLE_CONFIG_SYNC_DIR in wp-config.php.', 'axle-config-sync' );
		} elseif ( $nginx ) {
			$class = 'notice-warning';
			$text  = __( 'This site runs on nginx, which ignores the .htaccess file Config Sync wrote, and the check request did not get through, so the directory may be public. Add this rule to the server block of the site config, reload nginx, then check again.', 'axle-config-sync' );
		} else {
			$class = 'notice-info';
			$text  = __( 'The directory is inside the web root, and the check request did not get through. Apache follows the .htaccess deny; on nginx, add this rule to the site config:', 'axle-config-sync' );
		}

		echo wp_kses( '<div class="notice ' . esc_attr( $class ) . ' inline acs-webroot acs-webroot-' . esc_attr( $reach ) . '"><p>' . esc_html( $text ) . '</p><pre>' . esc_html( $directory->nginx_rule() ) . '</pre>' . $again . '</div>', Html::allowed() );
	}

	/**
	 * Says so when the older wp-content/axle-config folder exists next to the
	 * folder in use, because its files are not read.
	 */
	private function ignored_folder_notice(): void {
		$directory = $this->engine->directory();
		$ignored   = $directory->ignored_folder();
		if ( '' === $ignored ) {
			return;
		}

		printf(
			'<div class="notice notice-warning inline acs-ignored-folder"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: 1: folder in use, 2: older folder that is ignored. */
					__( 'Config Sync reads %1$s. The older folder %2$s also exists and is ignored. To use the older one, set AXLE_CONFIG_SYNC_DIR in wp-config.php to its path.', 'axle-config-sync' ),
					$directory->path(),
					$ignored
				)
			)
		);
	}

	/**
	 * Says so when the folder set in wp-config.php or by a filter is not an
	 * absolute path and the default folder is used instead.
	 */
	private function rejected_folder_notice(): void {
		$directory = $this->engine->directory();
		$rejected  = $directory->rejected_value();
		if ( '' === $rejected ) {
			return;
		}

		printf(
			'<div class="notice notice-error inline acs-rejected-folder"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: 1: the folder value that was set, 2: folder in use. */
					__( 'The config folder %1$s is not an absolute path, so Config Sync ignores it and uses %2$s. Set AXLE_CONFIG_SYNC_DIR or the axle_config_sync_directory filter to a full path that starts with a slash or a drive letter.', 'axle-config-sync' ),
					$rejected,
					$directory->path()
				)
			)
		);
	}

	/**
	 * The tab links.
	 *
	 * @param string $current Current tab.
	 */
	private function tabs( string $current ): void {
		$labels = array(
			'status'  => __( 'Status', 'axle-config-sync' ),
			'drift'   => __( 'Drift', 'axle-config-sync' ),
			'track'   => __( 'Track', 'axle-config-sync' ),
			'history' => __( 'History', 'axle-config-sync' ),
		);

		echo '<nav class="nav-tab-wrapper acs-tabs" aria-label="' . esc_attr__( 'Config Sync sections', 'axle-config-sync' ) . '">';
		foreach ( $labels as $tab => $label ) {
			printf(
				'<a href="%1$s" class="nav-tab%2$s"%3$s>%4$s</a>',
				esc_url( Page::url( $tab ) ),
				$tab === $current ? ' nav-tab-active' : '',
				$tab === $current ? ' aria-current="page"' : '',
				esc_html( $label ) . ( 'drift' === $tab && $this->drift->count() > 0 ? ' <span class="axle-badge axle-badge--warning">' . (int) $this->drift->count() . '</span>' : '' )
			);
		}
		echo '</nav>';
	}

	/**
	 * Status: counts, filters, the list, or one item's diff.
	 */
	private function status_tab(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filters; the preview step checks its nonce below.
		$item    = isset( $_GET['item'] ) ? sanitize_text_field( wp_unslash( $_GET['item'] ) ) : '';
		$step    = isset( $_GET['step'] ) ? sanitize_key( wp_unslash( $_GET['step'] ) ) : '';
		$filters = array(
			'provider' => isset( $_GET['provider'] ) ? sanitize_key( wp_unslash( $_GET['provider'] ) ) : '',
			'state'    => isset( $_GET['state'] ) ? sanitize_key( wp_unslash( $_GET['state'] ) ) : '',
			'search'   => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '',
		);
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( 'import' === Page::view() ) {
			$this->import_tab();
			return;
		}
		if ( '' !== $item ) {
			$this->item_view( $this->engine->normalize_id( $item ) );
			return;
		}
		if ( 'preview' === $step ) {
			check_admin_referer( 'axle_config_sync_preview' );
			$this->preview_step();
			return;
		}

		$this->get_started();
		$this->import_card();
		$this->block_theme_ops_line();

		$all  = $this->engine->rows();
		$rows = Engine::filter_rows( $all, $filters );

		$links  = array();
		$counts = Engine::counts( $all );
		$last   = array_key_last( $counts );
		foreach ( $counts as $state => $count ) {
			$links[] = sprintf(
				'<li><a href="%1$s" class="acs-count acs-state-%2$s%5$s"%6$s>%4$s <span class="count">(%3$d)</span></a>%7$s</li>',
				esc_url( Page::url( 'status', array( 'state' => $state ) ) ),
				esc_attr( $state ),
				(int) $count,
				esc_html( Engine::state_label( $state ) ),
				$filters['state'] === $state ? ' current' : '',
				$filters['state'] === $state ? ' aria-current="true"' : '',
				$state === $last ? '' : ' |'
			);
		}
		echo wp_kses( '<ul class="subsubsub acs-counts">' . implode( '', $links ) . '</ul>', Html::allowed() );

		echo '<form method="get" id="acs-filter-form" action="' . esc_url( admin_url( 'options-general.php' ) ) . '"><input type="hidden" name="page" value="' . esc_attr( Page::SLUG ) . '"><input type="hidden" name="tab" value="status">';
		if ( '' !== $filters['state'] ) {
			echo '<input type="hidden" name="state" value="' . esc_attr( $filters['state'] ) . '">';
		}
		echo '</form>';
		echo '<form method="post" id="acs-bulk-form" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="axle_config_sync_bulk">';
		wp_nonce_field( 'axle_config_sync_bulk' );
		echo '</form>';

		$this->tablenav( $filters );

		if ( ! $rows ) {
			echo '<div class="axle-empty acs-empty"><p>' . esc_html__( 'No items match these filters. Clear them to see every tracked item.', 'axle-config-sync' ) . '</p><a class="button" href="' . esc_url( Page::url( 'status' ) ) . '">' . esc_html__( 'Clear filters', 'axle-config-sync' ) . '</a></div>';
			return;
		}

		echo '<div class="axle-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Tracked items', 'axle-config-sync' ) . '"><table class="widefat striped acs-items acs-pick"><thead><tr>';
		echo '<td class="check-column"><input type="checkbox" id="acs-select-all"><label class="screen-reader-text" for="acs-select-all">' . esc_html__( 'Select all items', 'axle-config-sync' ) . '</label></td>';
		echo '<th scope="col">' . esc_html__( 'Item', 'axle-config-sync' ) . '</th><th scope="col">' . esc_html__( 'Provider', 'axle-config-sync' ) . '</th><th scope="col">' . esc_html__( 'State', 'axle-config-sync' ) . '</th><th scope="col">' . esc_html__( 'Notes', 'axle-config-sync' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$field = 'acs-item-' . md5( $row['id'] );
			echo '<tr data-item="' . esc_attr( $row['id'] ) . '" data-state="' . esc_attr( $row['state'] ) . '" data-provider="' . esc_attr( $row['provider'] ) . '">';
			printf( '<th scope="row" class="check-column"><input type="checkbox" name="items[]" form="acs-bulk-form" value="%1$s" id="%2$s" aria-label="%3$s"></th>', esc_attr( $row['id'] ), esc_attr( $field ), esc_attr( $row['label'] ) );
			printf(
				'<td><a class="row-title" href="%1$s">%2$s</a><br><code>%3$s</code></td>',
				esc_url( Page::url( 'status', array( 'item' => $row['id'] ) ) ),
				esc_html( $row['label'] ),
				esc_html( $row['id'] )
			);
			echo '<td>' . esc_html( $this->provider_title( $row['provider'] ) ) . '</td>';
			echo wp_kses( '<td>' . self::state_badge( $row['state'] ) . '</td>', Html::allowed() );
			echo '<td>';
			$this->notes( $row );
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	/**
	 * The bar above the list: bulk actions, then the provider and search filters, like Posts.
	 *
	 * @param array $filters Current filters.
	 */
	private function tablenav( array $filters ): void {
		echo '<div class="tablenav top acs-tablenav">';
		echo '<div class="alignleft actions bulkactions"><label for="acs-bulk" class="screen-reader-text">' . esc_html__( 'Bulk actions', 'axle-config-sync' ) . '</label>';
		echo '<select name="bulk" id="acs-bulk" form="acs-bulk-form"><option value="">' . esc_html__( 'Bulk actions', 'axle-config-sync' ) . '</option>';
		echo '<option value="apply">' . esc_html__( 'Apply from files', 'axle-config-sync' ) . '</option>';
		echo '<option value="export">' . esc_html__( 'Write to files', 'axle-config-sync' ) . '</option>';
		echo '<option value="zip">' . esc_html__( 'Download files as a zip', 'axle-config-sync' ) . '</option></select> ';
		echo '<button type="submit" form="acs-bulk-form" class="button action" id="acs-bulk-go">' . esc_html__( 'Apply', 'axle-config-sync' ) . '</button> ';
		echo '<label class="acs-inactive"><input type="checkbox" name="inactive_theme" value="1" form="acs-bulk-form"> ' . esc_html__( 'Apply to an inactive theme too', 'axle-config-sync' ) . '</label></div>';

		echo '<div class="alignleft actions"><label class="screen-reader-text" for="acs-f-provider">' . esc_html__( 'Filter by provider', 'axle-config-sync' ) . '</label><select id="acs-f-provider" name="provider" form="acs-filter-form"><option value="">' . esc_html__( 'All providers', 'axle-config-sync' ) . '</option>';
		foreach ( $this->engine->registry()->enabled() as $name => $provider ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $name ), selected( $filters['provider'], $name, false ), esc_html( $provider->title() ) );
		}
		echo '</select> <label class="screen-reader-text" for="acs-f-s">' . esc_html__( 'Search items', 'axle-config-sync' ) . '</label><input type="search" id="acs-f-s" name="s" form="acs-filter-form" value="' . esc_attr( $filters['search'] ) . '" placeholder="' . esc_attr__( 'Search items', 'axle-config-sync' ) . '"> ';
		echo '<button type="submit" form="acs-filter-form" class="button">' . esc_html__( 'Filter', 'axle-config-sync' ) . '</button></div>';
		echo '</div>';
	}

	/**
	 * A card on Status that offers the WP-CFM import, only while WP-CFM data exists.
	 */
	private function import_card(): void {
		if ( ! $this->wpcfm->detected() ) {
			return;
		}

		echo '<section class="axle-card acs-import-card" aria-labelledby="acs-import-card-title"><h2 class="axle-card__title" id="acs-import-card-title">' . esc_html__( 'Import from WP-CFM', 'axle-config-sync' ) . '</h2>';
		echo '<p>' . esc_html__( 'This site has WP-CFM bundles. Bring them over as Config Sync files: you see how each item maps first, and the site is not changed.', 'axle-config-sync' ) . '</p>';
		echo '<p><a class="button" href="' . esc_url( Page::url( 'import' ) ) . '">' . esc_html__( 'Review the bundles', 'axle-config-sync' ) . '</a></p></section>';
	}

	/**
	 * One item: state, notes, the text diff and a key/value table.
	 *
	 * @param string $id Item ID.
	 */
	private function item_view( string $id ): void {
		$row = $this->engine->row( $id );
		echo '<p><a href="' . esc_url( Page::url( 'status' ) ) . '">' . esc_html__( 'Back to all items', 'axle-config-sync' ) . '</a></p>';
		if ( ! $row ) {
			echo '<div class="axle-empty acs-empty"><p>' . esc_html__( 'There is no item with this ID. It may have been removed from the tracking rules.', 'axle-config-sync' ) . '</p></div>';
			return;
		}

		echo '<section class="axle-card">';
		echo '<h2 class="axle-card__title">' . esc_html( $row['label'] ) . ' <code>' . esc_html( $row['id'] ) . '</code></h2>';
		echo wp_kses( '<dl class="axle-facts"><dt>' . esc_html__( 'State', 'axle-config-sync' ) . '</dt><dd>' . self::state_badge( $row['state'] ) . '</dd>', Html::allowed() );
		echo '<dt>' . esc_html__( 'File', 'axle-config-sync' ) . '</dt><dd><code class="acs-file">' . esc_html( $row['file'] ) . '</code></dd></dl>';
		$this->notes( $row );
		echo '</section>';

		echo '<section class="axle-card">';
		$this->diff( $row, __( 'In files', 'axle-config-sync' ), __( 'On this site', 'axle-config-sync' ), $row['file_value'], $row['site_value'] );
		echo '</section>';

		if ( in_array( $row['state'], Engine::APPLY_STATES, true ) ) {
			printf(
				'<p><a class="button button-primary" href="%1$s">%2$s</a></p>',
				esc_url(
					wp_nonce_url(
						Page::url(
							'status',
							array(
								'step'  => 'preview',
								'items' => array( $row['id'] ),
							) 
						),
						'axle_config_sync_preview' 
					) 
				),
				esc_html__( 'Preview applying the file value', 'axle-config-sync' )
			);
		}
	}

	/**
	 * The preview: before and after, warnings, and the Apply form.
	 */
	private function preview_step(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Checked by the caller.
		$ids   = isset( $_GET['items'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_GET['items'] ) ) : array();
		$theme = ! empty( $_GET['inactive_theme'] );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		echo '<p><a href="' . esc_url( Page::url( 'status' ) ) . '">' . esc_html__( 'Back to the list', 'axle-config-sync' ) . '</a></p>';
		if ( ! $ids ) {
			echo '<div class="axle-empty acs-empty"><p>' . esc_html__( 'No items are picked. Go back to the list and tick the items to apply.', 'axle-config-sync' ) . '</p></div>';
			return;
		}

		$rows      = $this->engine->preview( $ids, array( 'inactive_theme' => $theme ) );
		$apply     = array_filter(
			$rows,
			static function ( array $row ): bool {
				return 'apply' === $row['action'];
			}
		);
		$dangerous = array_filter(
			$apply,
			static function ( array $row ): bool {
				return '' !== $row['danger'];
			}
		);
		$conflicts = array_filter(
			$apply,
			static function ( array $row ): bool {
				return 'conflict' === $row['base_state'];
			}
		);

		echo '<h2>' . esc_html__( 'Preview', 'axle-config-sync' ) . '</h2>';
		printf(
			'<form method="post" action="%1$s" class="acs-apply-form" data-count="%2$d" data-batch="%3$d">',
			esc_url( admin_url( 'admin-post.php' ) ),
			count( $apply ),
			(int) Settings::batch_size()
		);
		echo '<input type="hidden" name="action" value="axle_config_sync_apply">';
		wp_nonce_field( 'axle_config_sync_apply' );
		if ( $theme ) {
			echo '<input type="hidden" name="inactive_theme" value="1">';
		}

		foreach ( $rows as $row ) {
			$this->preview_item( $row );
			if ( 'apply' === $row['action'] ) {
				echo '<input type="hidden" name="items[]" value="' . esc_attr( $row['id'] ) . '">';
			}
		}

		if ( ! $apply ) {
			echo '<div class="axle-empty acs-empty"><p>' . esc_html( \AryanX\Axle\ConfigSync\Messages::get( 'nothing' ) ) . '</p></div></form>';
			return;
		}

		$count = count( $apply );
		echo '<section class="axle-card' . ( $dangerous ? ' axle-card--danger' : '' ) . ' acs-confirm">';
		echo '<h2 class="axle-card__title">' . esc_html__( 'Apply to this site', 'axle-config-sync' ) . '</h2>';
		echo '<p>' . esc_html__( 'Applying writes the file values to this site and replaces what is there now. You can undo it from History.', 'axle-config-sync' ) . '</p>';
		if ( $conflicts ) {
			echo '<p><label><input type="checkbox" name="force" value="1" required> ' . esc_html__( 'Apply the items that changed both in the files and on this site, overwriting the site values', 'axle-config-sync' ) . '</label></p>';
		}
		if ( $dangerous ) {
			echo '<p class="acs-danger-confirm"><label><input type="checkbox" name="confirm_dangerous" value="1" required> ' . esc_html__( 'I have read the dangerous changes above and want to apply them', 'axle-config-sync' ) . '</label></p>';
		}
		$frozen = $this->engine->frozen();
		/* translators: %d: number of items. */
		$label = sprintf( _n( 'Apply %d item', 'Apply %d items', $count, 'axle-config-sync' ), $count );
		echo '<p class="acs-apply-start"><button type="button" class="button button-primary" id="acs-apply" data-acs-reveal="acs-apply-confirm"' . ( $frozen ? ' disabled' : '' ) . '>' . esc_html( $label ) . '</button></p>';
		echo '<div class="axle-confirm' . ( $dangerous ? ' axle-confirm--danger' : '' ) . '" id="acs-apply-confirm" role="group" aria-labelledby="acs-apply-confirm-text" hidden>';
		echo '<p id="acs-apply-confirm-text" class="acs-confirm-text">' . esc_html(
			sprintf(
				/* translators: %d: number of items. */
				_n( 'This writes %d item from the files to this site and replaces what is there now. You can undo it from History.', 'This writes %d items from the files to this site and replaces what is there now. You can undo it from History.', $count, 'axle-config-sync' ),
				$count
			)
		) . '</p>';
		echo '<div class="axle-actions"><button type="submit" class="button button-primary" id="acs-apply-now">' . esc_html__( 'Apply now', 'axle-config-sync' ) . '</button> <button type="button" class="button" data-acs-cancel="acs-apply">' . esc_html__( 'Cancel', 'axle-config-sync' ) . '</button><span class="spinner"></span></div>';
		echo '</div>';
		echo '<p class="acs-progress" role="status" aria-live="polite"></p>';
		echo '</section></form>';
	}

	/**
	 * One item in the preview.
	 *
	 * @param array $row Preview row.
	 */
	private function preview_item( array $row ): void {
		$labels = array(
			'apply'   => __( 'Will be applied', 'axle-config-sync' ),
			'skip'    => __( 'Nothing to do', 'axle-config-sync' ),
			'blocked' => __( 'Blocked, will be skipped', 'axle-config-sync' ),
		);
		$tones  = array(
			'apply'   => 'info',
			'blocked' => 'error',
		);

		printf(
			'<section class="axle-card acs-preview-item acs-action-%1$s" data-item="%2$s" data-warnings="%3$s" aria-labelledby="%4$s">',
			esc_attr( $row['action'] ),
			esc_attr( $row['id'] ),
			esc_attr( (string) wp_json_encode( $row['warnings'] ) ),
			esc_attr( 'acs-h-' . md5( $row['id'] ) )
		);
		printf( '<h3 class="axle-card__title" id="%1$s">%2$s <code>%3$s</code></h3>', esc_attr( 'acs-h-' . md5( $row['id'] ) ), esc_html( $row['label'] ), esc_html( $row['id'] ) );
		echo wp_kses( '<p>' . self::state_badge( $row['base_state'] ) . ' <span class="axle-badge axle-badge--' . esc_attr( $tones[ $row['action'] ] ?? 'neutral' ) . ' acs-action">' . esc_html( $labels[ $row['action'] ] ?? '' ) . '</span>', Html::allowed() );
		if ( '' !== $row['summary'] ) {
			echo ' <span class="acs-summary">' . esc_html( $row['summary'] ) . '</span>';
		}
		echo '</p>';
		$this->notes( $row );

		if ( 'skip' !== $row['action'] ) {
			$this->diff( $row, __( 'On this site now', 'axle-config-sync' ), __( 'After apply', 'axle-config-sync' ), $row['site_value'], $row['file_value'] );
		}
		echo '</section>';
	}

	/**
	 * Track: providers, tracked options, "not a secret" marks, and the option picker.
	 */
	private function track_tab(): void {
		$rules = $this->engine->rules()->all();

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="acs-track-form">';
		echo '<input type="hidden" name="action" value="axle_config_sync_track">';
		wp_nonce_field( 'axle_config_sync_track' );
		echo '<section class="axle-card"><h2 class="axle-card__title">' . esc_html__( 'Tracking rules', 'axle-config-sync' ) . '</h2>';
		foreach ( $this->engine->rules()->warnings() as $warning ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $warning ) . '</p></div>';
		}
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'Providers', 'axle-config-sync' ) . '</th><td><fieldset class="acs-providers"><legend class="screen-reader-text">' . esc_html__( 'Providers', 'axle-config-sync' ) . '</legend>';
		foreach ( $this->engine->registry()->all() as $name => $provider ) {
			printf(
				'<label><input type="checkbox" name="providers[]" value="%1$s"%2$s%4$s> %3$s</label><br>',
				esc_attr( $name ),
				checked( $this->engine->rules()->provider_on( $name ), true, false ),
				esc_html( $provider->title() ),
				$this->engine->may_pattern( $name . '/*' ) ? '' : ' disabled'
			);
		}
		echo '</fieldset></td></tr>';

		$lines = array();
		foreach ( $rules['options'] as $pattern ) {
			$lines[] = $pattern . ( isset( $rules['owners'][ $pattern ] ) ? '=' . $rules['owners'][ $pattern ] : '' );
		}

		echo '<tr><th scope="row"><label for="acs-options">' . esc_html__( 'Tracked plugin options', 'axle-config-sync' ) . '</label></th><td>';
		$may_options = $this->engine->may_pattern( 'options/*' );
		echo '<textarea id="acs-options" name="options" rows="6" class="large-text code" aria-describedby="acs-options-help"' . ( $may_options ? '' : ' disabled' ) . '>' . esc_textarea( $may_options ? implode( "\n", $lines ) : '' ) . '</textarea>';
		echo '<p class="description" id="acs-options-help">' . esc_html__( 'One per line: an option name or a prefix_* pattern, optionally =plugin-folder for the version check. The core settings screens are always tracked.', 'axle-config-sync' ) . '</p></td></tr>';

		echo '<tr><th scope="row"><label for="acs-not-secret">' . esc_html__( 'Not secrets', 'axle-config-sync' ) . '</label></th><td>';
		echo '<textarea id="acs-not-secret" name="not_secret" rows="3" class="large-text code" aria-describedby="acs-not-secret-help">' . esc_textarea(
			implode(
				"\n",
				array_filter(
					$rules['not_secret'],
					function ( $mark ): bool {
						return $this->engine->may_pattern( (string) explode( '#', (string) $mark, 2 )[0] );
					}
				)
			)
		) . '</textarea>';
		echo '<p class="description" id="acs-not-secret-help">' . esc_html__( 'One per line: an item ID, or item#/pointer, that looks like a secret but is not, so it is written to files as is.', 'axle-config-sync' ) . '</p></td></tr>';
		echo '</tbody></table>';

		submit_button( __( 'Save tracking rules', 'axle-config-sync' ) );
		echo '</section></form>';

		$may_options = $this->engine->may_pattern( 'options/*' );
		if ( $may_options ) {
			$this->record_card();
		}
		$this->check_settings_card();
		if ( $may_options ) {
			$this->lock_card();
		}
		$this->drift_alerts( $this->drift->state() );
		if ( $may_options ) {
			$this->option_picker();
		}
	}

	/**
	 * A small admin-post form with one button.
	 *
	 * @param string $action Action name without the prefix.
	 * @param string $label  Button label.
	 * @param string $classes Button class.
	 * @return string Escaped HTML.
	 */
	private function button_form( string $action, string $label, string $classes = 'button' ): string {
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="acs-inline-form"><input type="hidden" name="action" value="axle_config_sync_' . esc_attr( $action ) . '">'
			. wp_nonce_field( 'axle_config_sync_' . $action, '_wpnonce', true, false )
			. '<button type="submit" class="' . esc_attr( $classes ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * Record: press Record, save a plugin's settings, press Stop, and pick
	 * what changed.
	 */
	private function record_card(): void {
		if ( ! $this->recorder ) {
			return;
		}

		$state = $this->recorder->state();

		echo '<section class="axle-card acs-record" aria-labelledby="acs-record-title"><h2 class="axle-card__title" id="acs-record-title">' . esc_html__( 'Record a settings change', 'axle-config-sync' ) . '</h2>';
		echo '<p>' . esc_html__( 'Not sure which options a plugin keeps its settings in? Press Record, save that plugin\'s settings in another tab, then stop. The options that changed come back grouped, with a preview, ready to track.', 'axle-config-sync' ) . '</p>';

		if ( 'idle' === $state['state'] ) {
			echo wp_kses( $this->button_form( 'record_start', __( 'Start recording', 'axle-config-sync' ), 'button button-primary' ), Html::allowed() );
			echo '</section>';
			return;
		}

		if ( 'recording' === $state['state'] ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html(
				sprintf(
					/* translators: 1: number of options, 2: minutes. */
					_n( 'Recording: %1$d option changed so far. It stops by itself after %2$d minutes.', 'Recording: %1$d options changed so far. It stops by itself after %2$d minutes.', count( $state['names'] ), 'axle-config-sync' ),
					count( $state['names'] ),
					Recorder::minutes()
				)
			) . '</p></div>';
			echo wp_kses( '<div class="axle-toolbar">' . $this->button_form( 'record_stop', __( 'Stop recording', 'axle-config-sync' ), 'button button-primary' ) . $this->button_form( 'record_clear', __( 'Cancel', 'axle-config-sync' ) ) . '</div></section>', Html::allowed() );
			return;
		}

		if ( ! $state['names'] ) {
			echo '<p>' . esc_html__( 'The recording saw no option that could be tracked. Core settings, caches, counters and options that are already tracked are left out.', 'axle-config-sync' ) . '</p>';
			echo wp_kses( $this->button_form( 'record_start', __( 'Record again', 'axle-config-sync' ) ) . '</section>', Html::allowed() );
			return;
		}

		$active = array_map( 'strval', (array) get_option( 'active_plugins', array() ) );
		$rows   = $this->recorder->review( array_keys( $state['names'] ), $this->engine->secrets(), $active );

		if ( $state['full'] ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The recording hit its limit, so some options are missing. Record a smaller change.', 'axle-config-sync' ) . '</p></div>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="axle_config_sync_record_track">';
		wp_nonce_field( 'axle_config_sync_record_track' );
		echo '<div class="axle-scroll" tabindex="0"><table class="widefat striped acs-record-table"><caption class="screen-reader-text">' . esc_html__( 'Options that changed while recording', 'axle-config-sync' ) . '</caption><thead><tr>';
		echo '<td class="check-column"></td><th scope="col">' . esc_html__( 'Track', 'axle-config-sync' ) . '</th><th scope="col">' . esc_html__( 'Changed', 'axle-config-sync' ) . '</th><th scope="col">' . esc_html__( 'Matches now', 'axle-config-sync' ) . '</th><th scope="col">' . esc_html__( 'Plugin folder', 'axle-config-sync' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $index => $row ) {
			$id = 'acs-rec-' . $index;
			echo '<tr><th scope="row" class="check-column"><input type="checkbox" name="patterns[]" id="' . esc_attr( $id ) . '" value="' . esc_attr( $row['pattern'] ) . '"' . checked( $row['narrow'], true, false ) . disabled( ! $row['narrow'], true, false ) . '><label class="screen-reader-text" for="' . esc_attr( $id ) . '">' . esc_html( $row['pattern'] ) . '</label></th>';
			echo '<td><code>' . esc_html( $row['pattern'] ) . '</code>';
			if ( $row['secrets'] > 0 ) {
				echo ' <span class="axle-badge axle-badge--warning">' . esc_html( sprintf( /* translators: %d: number of values. */ _n( '%d secret masked', '%d secrets masked', $row['secrets'], 'axle-config-sync' ), $row['secrets'] ) ) . '</span>';
			}
			if ( count( $row['recorded'] ) > 1 || $row['recorded'][0] !== $row['pattern'] ) {
				echo '<br><span class="description">' . esc_html( implode( ', ', array_slice( $row['recorded'], 0, 6 ) ) . ( count( $row['recorded'] ) > 6 ? ', ...' : '' ) ) . '</span>';
			}
			echo '</td><td>' . esc_html( (string) count( $row['recorded'] ) ) . '</td><td>' . esc_html( (string) $row['matches'] ) . '</td>';
			echo '<td><label class="screen-reader-text" for="' . esc_attr( $id ) . '-owner">' . esc_html__( 'Plugin folder', 'axle-config-sync' ) . '</label><input type="text" class="regular-text code" id="' . esc_attr( $id ) . '-owner" name="owners[' . esc_attr( $row['pattern'] ) . ']" value="' . esc_attr( $row['owner'] ) . '"></td></tr>';
		}
		echo '</tbody></table></div>';
		echo '<p class="description">' . esc_html__( 'Values are never shown. Secrets are written to the files as markers, not as text. The plugin folder is used for the version check on apply.', 'axle-config-sync' ) . '</p>';
		submit_button( __( 'Track selected', 'axle-config-sync' ), 'primary', 'submit', false );
		echo wp_kses( ' </form>' . $this->button_form( 'record_clear', __( 'Discard', 'axle-config-sync' ) ) . '</section>', Html::allowed() );
	}

	/**
	 * The lock: what it does here, the switch and how long "Change it here anyway" lasts.
	 */
	private function lock_card(): void {
		if ( ! $this->lock ) {
			return;
		}

		$settings = $this->lock->settings();
		$managed  = $this->lock->managed_names();
		$env      = AxleUi::environment_type();
		$now      = time();

		echo '<section class="axle-card acs-lock" aria-labelledby="acs-lock-title"><h2 class="axle-card__title" id="acs-lock-title">' . esc_html__( 'Managed in git', 'axle-config-sync' ) . '</h2>';
		echo '<p>' . esc_html__( 'On production, a setting that has a file in the config directory says "Managed in git" on its own settings screen, and saving it there is refused. Someone with the capability that owns the setting can choose "Change it here anyway": it lasts a short while, is logged, and the setting stays out of drift reports until the next deploy puts the file value back. WP-CLI, deploys and Config Sync\'s own apply are never locked.', 'axle-config-sync' ) . '</p>';

		if ( defined( 'AXLE_CONFIG_SYNC_LOCK' ) && false === AXLE_CONFIG_SYNC_LOCK ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'The lock is switched off by AXLE_CONFIG_SYNC_LOCK in wp-config.php.', 'axle-config-sync' ) . '</p></div>';
		}

		echo '<dl class="axle-facts"><dt>' . esc_html__( 'Environment', 'axle-config-sync' ) . '</dt><dd>' . esc_html( ucfirst( $env ) ) . ' ';
		echo $this->lock->production() ? '<span class="axle-badge axle-badge--warning">' . esc_html__( 'Lock applies here', 'axle-config-sync' ) . '</span>' : '<span class="axle-badge axle-badge--neutral">' . esc_html__( 'Settings stay editable here', 'axle-config-sync' ) . '</span>';
		echo '</dd><dt>' . esc_html__( 'Managed settings', 'axle-config-sync' ) . '</dt><dd>' . esc_html( (string) count( $managed ) ) . '</dd>';
		foreach ( $this->lock->overrides() as $name => $entry ) {
			if ( $entry['until'] > $now ) {
				echo wp_kses( '<dt>' . esc_html__( 'Open override', 'axle-config-sync' ) . '</dt><dd><code>' . esc_html( $name ) . '</code> ' . AxleUi::relative_time( $entry['until'] ) . '</dd>', Html::allowed() );
			}
		}
		echo '</dl>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="axle_config_sync_lock_settings">';
		wp_nonce_field( 'axle_config_sync_lock_settings' );
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'Lock', 'axle-config-sync' ) . '</th><td><label><input type="checkbox" name="lock_enabled" value="1"' . checked( $settings['enabled'], true, false ) . '> ' . esc_html__( 'Refuse saves of managed settings on production', 'axle-config-sync' ) . '</label></td></tr>';
		echo '<tr><th scope="row"><label for="acs-lock-minutes">' . esc_html__( 'Change it here anyway lasts', 'axle-config-sync' ) . '</label></th><td><input type="number" id="acs-lock-minutes" name="lock_minutes" min="5" max="1440" step="1" class="small-text" value="' . esc_attr( (string) $settings['minutes'] ) . '" aria-describedby="acs-lock-minutes-help"> ' . esc_html__( 'minutes', 'axle-config-sync' ) . '<p class="description" id="acs-lock-minutes-help">' . esc_html__( 'Between 5 and 1440. Only the person who chose it can save during that time.', 'axle-config-sync' ) . '</p></td></tr>';
		echo '</tbody></table>';
		submit_button( __( 'Save lock settings', 'axle-config-sync' ), 'secondary' );
		echo '</form></section>';
	}

	/**
	 * The paged list of options to pick from.
	 */
	private function option_picker(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only search and paging.
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$hidden = ! empty( $_GET['hidden'] );
		$paged  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$list = OptionList::page( $search, $hidden, $paged, self::PER_PAGE );

		echo '<section class="axle-card"><h2 class="axle-card__title">' . esc_html__( 'Find options to track', 'axle-config-sync' ) . '</h2>';
		echo '<form method="get" action="' . esc_url( admin_url( 'options-general.php' ) ) . '" class="axle-toolbar acs-picker-search">';
		echo '<input type="hidden" name="page" value="' . esc_attr( Page::SLUG ) . '"><input type="hidden" name="tab" value="track">';
		echo '<label for="acs-picker-s">' . esc_html__( 'Option name contains', 'axle-config-sync' ) . '</label> ';
		echo '<input type="search" id="acs-picker-s" name="s" value="' . esc_attr( $search ) . '"> ';
		echo '<label><input type="checkbox" name="hidden" value="1"' . checked( $hidden, true, false ) . '> ' . esc_html__( 'Show caches, counters and timestamps', 'axle-config-sync' ) . '</label> ';
		submit_button( __( 'Search', 'axle-config-sync' ), 'secondary', '', false );
		echo '</form>';

		if ( ! $list['rows'] ) {
			echo '<div class="axle-empty acs-empty"><p>' . esc_html__( 'No options match this search. Try a shorter name, or show caches, counters and timestamps.', 'axle-config-sync' ) . '</p></div></section>';
			return;
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="acs-picker">';
		echo '<input type="hidden" name="action" value="axle_config_sync_track_add">';
		wp_nonce_field( 'axle_config_sync_track_add' );
		echo '<div class="axle-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Options', 'axle-config-sync' ) . '"><table class="widefat striped acs-options-list"><thead><tr><td class="check-column"></td>';
		echo '<th scope="col">' . esc_html__( 'Option', 'axle-config-sync' ) . '</th><th scope="col">' . esc_html__( 'Owner (guessed)', 'axle-config-sync' ) . '</th><th scope="col">' . esc_html__( 'Size', 'axle-config-sync' ) . '</th><th scope="col">' . esc_html__( 'Autoload', 'axle-config-sync' ) . '</th><th scope="col">' . esc_html__( 'Tracked', 'axle-config-sync' ) . '</th></tr></thead><tbody>';
		foreach ( $list['rows'] as $option ) {
			$tracked = $this->engine->rules()->is_tracked( $option['name'] ) || in_array( $option['name'], Options::core_names(), true );
			$field   = 'acs-opt-' . md5( $option['name'] );
			echo '<tr>';
			if ( $tracked ) {
				echo '<th scope="row" class="check-column"></th>';
			} else {
				printf( '<th scope="row" class="check-column"><input type="checkbox" name="names[]" value="%1$s" id="%2$s"></th>', esc_attr( $option['name'] ), esc_attr( $field ) );
			}
			printf( '<td><label for="%1$s"><code>%2$s</code></label></td>', esc_attr( $field ), esc_html( $option['name'] ) );
			echo '<td>' . esc_html( $option['owner'] ) . '</td><td>' . esc_html( size_format( $option['size'] ) ? (string) size_format( $option['size'] ) : '0 B' );
			if ( $option['size'] > 100 * KB_IN_BYTES ) {
				echo ' <span class="axle-badge axle-badge--warning">' . esc_html__( 'Large', 'axle-config-sync' ) . '</span>';
			}
			echo '</td><td>' . esc_html( $option['autoload'] ) . '</td>';
			echo '<td>' . ( $tracked ? '<span class="axle-badge axle-badge--good">' . esc_html__( 'Tracked', 'axle-config-sync' ) . '</span>' : '<span class="axle-badge axle-badge--neutral">' . esc_html__( 'Not tracked', 'axle-config-sync' ) . '</span>' ) . '</td></tr>';
		}
		echo '</tbody></table></div>';

		$pages = (int) ceil( $list['total'] / self::PER_PAGE );
		if ( $pages > 1 ) {
			echo '<nav class="acs-pages" aria-label="' . esc_attr__( 'Option pages', 'axle-config-sync' ) . '">';
			echo wp_kses_post(
				(string) paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%', Page::url( 'track', array_filter( array( 's' => $search, 'hidden' => $hidden ? 1 : 0 ) ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short list.
						'format'  => '',
						'current' => $paged,
						'total'   => $pages,
					)
				)
			);
			echo '</nav>';
		}

		submit_button( __( 'Track selected options', 'axle-config-sync' ), 'secondary' );
		echo '</form></section>';
	}

	/**
	 * History: the result of the last page check after an apply.
	 */
	private function last_check_card(): void {
		$check = Verifier::last();
		if ( ! $check || empty( $check['pages'] ) ) {
			return;
		}

		$tones  = array(
			'ok'     => 'good',
			'slow'   => 'warning',
			'failed' => 'error',
			'undone' => 'error',
		);
		$labels = array(
			'ok'          => __( 'Loads', 'axle-config-sync' ),
			'slow'        => __( 'Slow', 'axle-config-sync' ),
			'failed'      => __( 'Broke', 'axle-config-sync' ),
			'was_broken'  => __( 'Was already broken', 'axle-config-sync' ),
			'not_checked' => __( 'Not checked', 'axle-config-sync' ),
		);
		$status = (string) ( $check['status'] ?? 'ok' );

		echo '<section class="axle-card acs-check" aria-labelledby="acs-check-title"><h2 class="axle-card__title" id="acs-check-title">' . esc_html__( 'Page check after the last apply', 'axle-config-sync' ) . '</h2>';
		echo '<p><span class="axle-badge axle-badge--' . esc_attr( $tones[ $status ] ?? 'neutral' ) . '">' . esc_html( ucfirst( $status ) ) . '</span> ' . esc_html( Verifier::message( $check ) ) . '</p>';
		echo '<table class="widefat striped"><caption class="screen-reader-text">' . esc_html__( 'Pages checked', 'axle-config-sync' ) . '</caption><thead><tr><th scope="col">' . esc_html__( 'Page', 'axle-config-sync' ) . '</th><th scope="col">' . esc_html__( 'Result', 'axle-config-sync' ) . '</th><th scope="col">' . esc_html__( 'Response', 'axle-config-sync' ) . '</th></tr></thead><tbody>';
		foreach ( (array) $check['pages'] as $page ) {
			$page = \AryanX\Axle\ConfigSync\Messages::as_array( $page );
			echo '<tr><td><code>' . esc_html( (string) ( $page['path'] ?? '' ) ) . '</code></td><td>' . esc_html( $labels[ $page['verdict'] ?? '' ] ?? '' ) . '</td><td>' . esc_html( ! empty( $page['code'] ) ? (string) $page['code'] : (string) ( $page['reason'] ?? '' ) ) . '</td></tr>';
		}
		echo '</tbody></table></section>';
	}

	/**
	 * Track: the pages loaded after an apply, and whether a broken page undoes the change set.
	 */
	private function check_settings_card(): void {
		$settings = Verifier::settings();
		$saved    = get_option( Verifier::OPTION, array() );
		$enabled  = is_array( $saved ) && ! empty( $saved['enabled'] );

		echo '<section class="axle-card acs-check-settings" aria-labelledby="acs-check-settings-title"><h2 class="axle-card__title" id="acs-check-settings-title">' . esc_html__( 'Check pages after an apply', 'axle-config-sync' ) . '</h2>';
		echo '<p>' . esc_html__( 'Name the pages that must keep working, such as the home page and the checkout. Before an apply writes anything they are loaded once; afterwards they are loaded again. A page that worked and is broken now (a server error, a critical error screen, a missing page) undoes the change set. A page that was already broken is left out, and a slow page is only reported. The requests go to the pages you name on this site and follow up to 3 redirects.', 'axle-config-sync' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="axle_config_sync_check_settings">';
		wp_nonce_field( 'axle_config_sync_check_settings' );
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'Check', 'axle-config-sync' ) . '</th><td><label><input type="checkbox" name="check_enabled" value="1"' . checked( $enabled, true, false ) . '> ' . esc_html__( 'Load the pages around every apply', 'axle-config-sync' ) . '</label><br><label><input type="checkbox" name="check_auto_undo" value="1"' . checked( $settings['auto_undo'], true, false ) . '> ' . esc_html__( 'Undo the change set when a page breaks', 'axle-config-sync' ) . '</label></td></tr>';
		echo '<tr><th scope="row"><label for="acs-check-urls">' . esc_html__( 'Pages', 'axle-config-sync' ) . '</label></th><td><textarea id="acs-check-urls" name="check_urls" rows="4" class="large-text code" aria-describedby="acs-check-urls-help">' . esc_textarea( implode( "\n", $settings['urls'] ) ) . '</textarea><p class="description" id="acs-check-urls-help">' . esc_html__( 'One path per line, such as / or /checkout/. Up to 20, on this site only.', 'axle-config-sync' ) . '</p></td></tr>';
		echo '</tbody></table>';
		submit_button( __( 'Save page checks', 'axle-config-sync' ), 'secondary' );
		echo '</form></section>';
	}

	/**
	 * History: change sets with Undo.
	 *
	 * @param int $undo_anyway Change set to offer "Undo anyway" for.
	 */
	private function history_tab( int $undo_anyway ): void {
		$this->last_check_card();

		$rows = $this->engine->changesets()->recent( 50 );
		if ( ! $rows ) {
			echo '<div class="axle-empty acs-empty"><p>' . esc_html__( 'Nothing applied yet. Each apply shows up here with an Undo button.', 'axle-config-sync' ) . '</p><a class="button" href="' . esc_url( Page::url( 'status' ) ) . '">' . esc_html__( 'Open Status', 'axle-config-sync' ) . '</a></div>';
			return;
		}

		$statuses = array(
			'applied'     => __( 'Applied', 'axle-config-sync' ),
			'undone'      => __( 'Undone', 'axle-config-sync' ),
			'rolled_back' => __( 'Rolled back after an error', 'axle-config-sync' ),
		);
		$tones    = array(
			'applied'     => 'good',
			'rolled_back' => 'error',
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only: which row to open the undo step on.
		$open = isset( $_GET['undo'] ) ? absint( $_GET['undo'] ) : 0;

		echo '<div class="axle-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Change sets', 'axle-config-sync' ) . '"><table class="widefat striped acs-history"><thead><tr>';
		foreach ( array( __( 'Change set', 'axle-config-sync' ), __( 'When', 'axle-config-sync' ), __( 'Who', 'axle-config-sync' ), __( 'Source', 'axle-config-sync' ), __( 'Items', 'axle-config-sync' ), __( 'Status', 'axle-config-sync' ), __( 'Actions', 'axle-config-sync' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$row  = $this->engine->limit_changeset( $row );
			$user = $row['user_id'] ? get_userdata( $row['user_id'] ) : false;
			echo '<tr data-changeset="' . esc_attr( (string) $row['id'] ) . '">';
			echo '<td>#' . esc_html( (string) $row['id'] ) . ( $row['undo_of'] ? ' <span class="acs-undo-of">' . esc_html( sprintf( /* translators: %d: change set ID. */ __( 'undo of #%d', 'axle-config-sync' ), $row['undo_of'] ) ) . '</span>' : '' ) . '</td>';
			echo wp_kses( '<td>' . AxleUi::relative_time( (int) strtotime( $row['created_gmt'] . ' UTC' ) ) . '</td>', Html::allowed() );
			echo '<td>' . esc_html( $user ? $user->display_name : '' ) . '</td>';
			echo '<td>' . esc_html( $row['via'] ) . ' <span class="acs-envname">' . esc_html( $row['environment'] ) . '</span></td>';
			echo '<td>' . esc_html( (string) $row['items_count'] ) . ' <span class="acs-item-ids">' . esc_html( implode( ', ', array_slice( $row['item_ids'], 0, 5 ) ) . ( count( $row['item_ids'] ) > 5 ? ', ...' : '' ) ) . '</span>';
			if ( $row['hidden_items'] > 0 ) {
				echo ' <span class="acs-item-hidden">' . esc_html( sprintf( /* translators: %d: number of items. */ _n( 'and %d item you cannot see', 'and %d items you cannot see', $row['hidden_items'], 'axle-config-sync' ), $row['hidden_items'] ) ) . '</span>';
			}
			echo '</td>';
			echo '<td><span class="axle-badge axle-badge--' . esc_attr( $tones[ $row['status'] ] ?? 'neutral' ) . '">' . esc_html( $statuses[ $row['status'] ] ?? $row['status'] ) . '</span></td><td>';
			// Undo is all or nothing, so a person who cannot change every item gets no button.
			if ( 'applied' === $row['status'] && 0 === $row['hidden_items'] ) {
				$this->undo_button( (int) $row['id'], $undo_anyway === (int) $row['id'], $open === (int) $row['id'] || $undo_anyway === (int) $row['id'], (int) $row['items_count'] );
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	/**
	 * The Undo (or Undo anyway) button, with its in-place confirm step.
	 *
	 * @param int  $id    Change set ID.
	 * @param bool $force Offer Undo anyway.
	 * @param bool $open  Show the confirm step already.
	 * @param int  $items Items in the change set.
	 */
	private function undo_button( int $id, bool $force, bool $open, int $items ): void {
		$box   = 'acs-undo-' . $id;
		$start = $box . '-start';
		/* translators: %d: change set ID. */
		$label = $force ? sprintf( __( 'Undo #%d anyway', 'axle-config-sync' ), $id ) : sprintf( __( 'Undo #%d', 'axle-config-sync' ), $id );

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="acs-undo-form">';
		echo '<input type="hidden" name="action" value="axle_config_sync_undo"><input type="hidden" name="changeset" value="' . esc_attr( (string) $id ) . '">';
		wp_nonce_field( 'axle_config_sync_undo', '_wpnonce', true, true );
		if ( $force ) {
			echo '<input type="hidden" name="force" value="1">';
		}
		echo '<button type="button" id="' . esc_attr( $start ) . '" class="button' . ( $force ? ' axle-button--danger' : '' ) . '" data-acs-reveal="' . esc_attr( $box ) . '" aria-expanded="' . ( $open ? 'true' : 'false' ) . '">' . esc_html( $label ) . '</button>';
		echo '<div class="axle-confirm' . ( $force ? ' axle-confirm--danger' : '' ) . '" id="' . esc_attr( $box ) . '" role="group" aria-labelledby="' . esc_attr( $box ) . '-text"' . ( $open ? '' : ' hidden' ) . '>';
		echo '<p id="' . esc_attr( $box ) . '-text">' . esc_html(
			$force
				? sprintf(
					/* translators: %d: number of items. */
					_n( 'Something changed after this apply. This puts back the earlier value of %d item and overwrites the newer change. The undo is a change set too, so you can undo it.', 'Something changed after this apply. This puts back the earlier values of %d items and overwrites the newer changes. The undo is a change set too, so you can undo it.', $items, 'axle-config-sync' ),
					$items
				)
				: sprintf(
					/* translators: %d: number of items. */
					_n( 'This puts back the earlier value of %d item. If something changed after the apply, it stops and tells you. The undo is a change set too, so you can undo it.', 'This puts back the earlier values of %d items. If something changed after the apply, it stops and tells you. The undo is a change set too, so you can undo it.', $items, 'axle-config-sync' ),
					$items
				)
		) . '</p>';
		/* translators: %d: change set ID. */
		echo '<div class="axle-actions"><button type="submit" class="button button-primary">' . esc_html( sprintf( __( 'Undo change set #%d', 'axle-config-sync' ), $id ) ) . '</button> <button type="button" class="button" data-acs-cancel="' . esc_attr( $start ) . '">' . esc_html__( 'Cancel', 'axle-config-sync' ) . '</button></div>';
		echo '</div></form>';
	}

	/**
	 * Danger badge, problems and warnings of a row.
	 *
	 * @param array $row Row.
	 */
	private function notes( array $row ): void {
		if ( '' !== $row['danger'] ) {
			/* translators: %s: why the change is dangerous. */
			echo '<p class="acs-danger"><span class="axle-badge axle-badge--error acs-badge-danger">' . esc_html__( 'Dangerous', 'axle-config-sync' ) . '</span> ' . esc_html( $row['danger'] ) . '</p>';
		}
		if ( $row['problems'] ) {
			echo '<ul class="acs-problems">';
			foreach ( $row['problems'] as $problem ) {
				echo '<li>' . esc_html( $problem ) . '</li>';
			}
			echo '</ul>';
		}
		echo '<ul class="acs-warnings">';
		foreach ( $row['warnings'] as $warning ) {
			echo '<li>' . esc_html( $warning ) . '</li>';
		}
		echo '</ul>';
	}

	/**
	 * Text diff of pretty JSON, plus a key/value table for arrays.
	 *
	 * @param array  $row         Row.
	 * @param string $left_title  Left column title.
	 * @param string $right_title Right column title.
	 * @param mixed  $left        Left value.
	 * @param mixed  $right       Right value.
	 */
	private function diff( array $row, string $left_title, string $right_title, $left, $right ): void {
		$left_text  = null === $left ? '' : Codec::pretty( $left );
		$right_text = null === $right ? '' : Codec::pretty( $right );

		printf(
			'<div class="acs-diff" data-item="%1$s" data-before="%2$s" data-after="%3$s">',
			esc_attr( $row['id'] ),
			esc_attr( $left_text ),
			esc_attr( $right_text )
		);

		$diff = wp_text_diff(
			$left_text,
			$right_text,
			array(
				'title_left'  => $left_title,
				'title_right' => $right_title,
			)
		);
		if ( $diff ) {
			echo wp_kses_post( $diff );
		} else {
			echo '<p class="acs-same">' . esc_html__( 'No difference in the values.', 'axle-config-sync' ) . '</p>';
		}

		$flat_left  = is_array( $left ) || $left instanceof \stdClass ? Pointer::flatten( Engine::safe_encode( $left ) ) : array();
		$flat_right = is_array( $right ) || $right instanceof \stdClass ? Pointer::flatten( Engine::safe_encode( $right ) ) : array();
		$keys       = array_unique( array_merge( array_keys( $flat_left ), array_keys( $flat_right ) ) );
		$changed    = array();
		foreach ( $keys as $key ) {
			$a = array_key_exists( $key, $flat_left ) ? (string) wp_json_encode( $flat_left[ $key ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) : '';
			$b = array_key_exists( $key, $flat_right ) ? (string) wp_json_encode( $flat_right[ $key ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) : '';
			if ( $a !== $b ) {
				$changed[ $key ] = array( $a, $b );
			}
		}

		if ( $changed ) {
			echo '<div class="axle-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Changed keys', 'axle-config-sync' ) . '"><table class="widefat acs-kv"><caption>' . esc_html__( 'Changed keys', 'axle-config-sync' ) . '</caption><thead><tr><th scope="col">' . esc_html__( 'Key', 'axle-config-sync' ) . '</th><th scope="col">' . esc_html( $left_title ) . '</th><th scope="col">' . esc_html( $right_title ) . '</th></tr></thead><tbody>';
			foreach ( array_slice( $changed, 0, 200, true ) as $key => $pair ) {
				echo '<tr><th scope="row"><code>' . esc_html( (string) $key ) . '</code></th><td><code>' . esc_html( $pair[0] ) . '</code></td><td><code>' . esc_html( $pair[1] ) . '</code></td></tr>';
			}
			echo '</tbody></table></div>';
		}
		echo '</div>';
	}

	/**
	 * The "Get started" card: three steps, each done when its data exists.
	 */
	private function get_started(): void {
		if ( get_user_meta( get_current_user_id(), 'axle_config_sync_steps_dismissed', true ) ) {
			return;
		}

		$settings = get_option( \AryanX\Axle\ConfigSync\Settings::OPTION, array() );
		$tracked  = ( is_array( $settings ) && isset( $settings['rules'] ) ) || null !== $this->engine->directory()->read( Rules::FILE );
		$exported = ! empty( $this->engine->state()->all()['last_export']['at'] );
		$checked  = $this->drift->state()['checked_at'] > 0;

		if ( $tracked && $exported && $checked ) {
			return;
		}

		$steps = array(
			array(
				'done'  => $tracked,
				'title' => __( 'Choose what to track', 'axle-config-sync' ),
				'text'  => __( 'The core settings are tracked already. Add the options of your plugins by name or prefix.', 'axle-config-sync' ),
				'url'   => Page::url( 'track' ),
				'label' => __( 'Open Track', 'axle-config-sync' ),
			),
			array(
				'done'  => $exported,
				'title' => __( 'Write the settings to files', 'axle-config-sync' ),
				'text'  => __( 'Tick the items on Status and choose "Write to files": one JSON file per setting, in a folder you commit to git.', 'axle-config-sync' ),
				'url'   => Page::url( 'status' ),
				'label' => __( 'Open Status', 'axle-config-sync' ),
			),
			array(
				'done'  => $checked,
				'title' => __( 'Watch for drift', 'axle-config-sync' ),
				'text'  => __( 'Find out the same day when someone changes a tracked setting on the live site.', 'axle-config-sync' ),
				'url'   => Page::url( 'drift' ),
				'label' => __( 'Open Drift', 'axle-config-sync' ),
			),
		);

		echo '<section class="axle-card acs-get-started" aria-labelledby="acs-get-started-title"><h2 class="axle-card__title" id="acs-get-started-title">' . esc_html__( 'Get started', 'axle-config-sync' ) . '</h2><ol class="axle-steps">';
		foreach ( $steps as $step ) {
			echo '<li class="axle-step"><div class="axle-step__body"><strong class="axle-step__title">' . esc_html( $step['title'] ) . '</strong><p>' . esc_html( $step['text'] ) . '</p></div>';
			echo $step['done'] ? '<span class="axle-badge axle-badge--good">' . esc_html__( 'Done', 'axle-config-sync' ) . '</span>' : '<a class="button" href="' . esc_url( $step['url'] ) . '">' . esc_html( $step['label'] ) . '</a>';
			echo '</li>';
		}
		echo '</ol>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="axle-actions"><input type="hidden" name="action" value="axle_config_sync_dismiss_steps">';
		wp_nonce_field( 'axle_config_sync_dismiss_steps' );
		echo '<button type="submit" class="button-link">' . esc_html__( 'Hide this card', 'axle-config-sync' ) . '</button></form>';
		echo '</section>';
	}

	/**
	 * Drift: what changed on the site, who did it, and what to do about it.
	 */
	private function drift_tab(): void {
		$directory = $this->engine->directory();
		$state     = $this->drift->state();
		$items     = $this->drift->items();
		$writable  = $directory->writable();
		$settings  = $this->drift->settings();

		echo '<div class="axle-toolbar acs-drift-check">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="axle_config_sync_drift_check">';
		wp_nonce_field( 'axle_config_sync_drift_check' );
		echo '<button type="submit" class="button button-primary">' . esc_html__( 'Check for drift now', 'axle-config-sync' ) . '</button></form>';
		echo wp_kses( '<span class="axle-toolbar__end">' . esc_html__( 'Last check:', 'axle-config-sync' ) . ' ' . AxleUi::relative_time( $state['checked_at'], __( 'not yet', 'axle-config-sync' ) ) . '</span>', Html::allowed() );
		echo '</div>';

		echo '<p class="acs-alerts-line">' . esc_html(
			sprintf(
				/* translators: 1: on or off, 2: on or off. */
				__( 'Alerts: email %1$s, webhook %2$s.', 'axle-config-sync' ),
				$settings['email'] ? __( 'on', 'axle-config-sync' ) : __( 'off', 'axle-config-sync' ),
				'' !== $settings['webhook'] ? __( 'on', 'axle-config-sync' ) : __( 'off', 'axle-config-sync' )
			)
		) . ' <a href="' . esc_url( Page::url( 'track' ) . '#acs-alerts-title' ) . '">' . esc_html__( 'Change alerts in Track', 'axle-config-sync' ) . '</a></p>';

		if ( ! $items ) {
			echo '<div class="axle-empty acs-empty"><p>';
			echo esc_html( $state['checked_at'] > 0 ? __( 'No drift. Every tracked setting still matches its file, or was not changed since the files were written. A check runs once a day, and settings that changed will show up here with who changed them.', 'axle-config-sync' ) : __( 'No drift found yet. A check runs once a day in the background. Settings that someone changes on this site after the files were written will show up here, with who changed them and the choice to keep or put back. Write the settings to files first, so there is something to compare with.', 'axle-config-sync' ) );
			echo '</p><a class="button" href="' . esc_url( Page::url( 'status' ) ) . '">' . esc_html__( 'Open Status', 'axle-config-sync' ) . '</a></div>';
		} else {
			$this->drift_list( $items, $writable );
		}

		$this->drift_expected();
	}

	/**
	 * The drifted items: one bulk select, a checkbox per row and row actions.
	 *
	 * @param array<string, array> $items    Drifted items.
	 * @param bool                 $writable Whether the config directory can be written.
	 */
	private function drift_list( array $items, bool $writable ): void {
		$count = count( $items );

		echo '<section class="axle-card acs-drift-list" aria-labelledby="acs-drift-title"><h2 class="axle-card__title" id="acs-drift-title">' . esc_html(
			sprintf(
				/* translators: %d: number of items. */
				_n( '%d setting changed on this site', '%d settings changed on this site', $count, 'axle-config-sync' ),
				$count
			)
		) . '</h2>';
		echo '<p>' . esc_html__( 'These were changed on this site after their files were written. The next apply from the files would overwrite them.', 'axle-config-sync' ) . '</p>';

		if ( ! $writable ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( \AryanX\Axle\ConfigSync\Messages::get( 'not_writable', $this->engine->directory()->path() ) ) . ' ' . esc_html__( 'Download or copy the file for each item instead, and commit it by hand.', 'axle-config-sync' ) . '</p></div>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="acs-drift-form">';
		echo '<input type="hidden" name="action" value="axle_config_sync_drift_bulk">';
		wp_nonce_field( 'axle_config_sync_drift_bulk' );

		echo '<div class="tablenav top acs-tablenav"><div class="alignleft actions bulkactions"><label for="acs-drift-bulk" class="screen-reader-text">' . esc_html__( 'Bulk actions', 'axle-config-sync' ) . '</label>';
		echo '<select name="bulk" id="acs-drift-bulk"><option value="">' . esc_html__( 'Bulk actions', 'axle-config-sync' ) . '</option>';
		if ( $writable ) {
			echo '<option value="keep">' . esc_html__( 'Keep site values (write to files)', 'axle-config-sync' ) . '</option>';
		}
		if ( PullRequest::configured() ) {
			echo '<option value="pr">' . esc_html__( 'Open a pull request with the site values', 'axle-config-sync' ) . '</option>';
		}
		echo '<option value="putback">' . esc_html__( 'Put back from files (preview first)', 'axle-config-sync' ) . '</option>';
		echo '<option value="expect">' . esc_html__( 'Expect these changes', 'axle-config-sync' ) . '</option></select> ';
		echo '<button type="submit" class="button action">' . esc_html__( 'Apply', 'axle-config-sync' ) . '</button></div></div>';

		echo '<div class="axle-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Drifted items', 'axle-config-sync' ) . '"><table class="widefat striped acs-items acs-drift"><thead><tr>';
		echo '<td class="check-column"><input type="checkbox" id="acs-drift-select-all"><label class="screen-reader-text" for="acs-drift-select-all">' . esc_html__( 'Select all drifted items', 'axle-config-sync' ) . '</label></td>';
		echo '<th scope="col">' . esc_html__( 'Item', 'axle-config-sync' ) . '</th><th scope="col">' . esc_html__( 'Changed', 'axle-config-sync' ) . '</th><th scope="col">' . esc_html__( 'Files and site', 'axle-config-sync' ) . '</th></tr></thead><tbody>';

		foreach ( $items as $id => $item ) {
			$key = md5( $id );
			echo '<tr data-item="' . esc_attr( $id ) . '">';
			printf( '<th scope="row" class="check-column"><input type="checkbox" name="items[]" value="%1$s" id="%2$s" aria-label="%3$s"></th>', esc_attr( $id ), esc_attr( 'acs-drift-' . $key ), esc_attr( $item['label'] ) );
			echo wp_kses( sprintf( '<td><a class="row-title" href="%1$s">%2$s</a><br><code>%3$s</code> %4$s', esc_url( Page::url( 'status', array( 'item' => $id ) ) ), esc_html( $item['label'] ), esc_html( $id ), self::state_badge( $item['state'] ) ), Html::allowed() );

			echo '<ul class="acs-row-actions">';
			if ( $writable ) {
				echo '<li><button type="submit" form="acs-keep-form" name="items[]" value="' . esc_attr( $id ) . '" class="button-link">' . esc_html__( 'Keep site value', 'axle-config-sync' ) . '</button></li>';
			} else {
				printf(
					'<li><a href="%1$s">%2$s</a></li>',
					esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=axle_config_sync_drift_download&item=' . rawurlencode( $id ) ), 'axle_config_sync_drift_download' ) ),
					esc_html__( 'Download file', 'axle-config-sync' )
				);
			}
			printf(
				'<li><a href="%1$s">%2$s</a></li>',
				esc_url( wp_nonce_url( Page::url( 'status', array( 'step' => 'preview', 'items' => array( $id ) ) ), 'axle_config_sync_preview' ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short list.
				esc_html__( 'Put back', 'axle-config-sync' )
			);
			printf(
				'<li><a href="%1$s">%2$s</a></li>',
				esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=axle_config_sync_drift_expect_link&item=' . rawurlencode( $id ) ), 'axle_config_sync_drift_expect_link' ) ),
				esc_html__( 'Expect this change', 'axle-config-sync' )
			);
			echo '</ul>';
			if ( ! $writable ) {
				$this->copy_file( $id, $key );
			}
			echo '</td>';

			echo '<td>';
			$who = Drift::who_label( $item['who'] );
			if ( '' !== $who ) {
				/* translators: %s: person or source that changed the setting. */
				echo '<span class="acs-who">' . esc_html( sprintf( __( 'by %s', 'axle-config-sync' ), $who ) ) . '</span><br>';
			} else {
				echo '<span class="axle-muted">' . esc_html__( 'Who: not recorded', 'axle-config-sync' ) . '</span><br>';
			}
			echo wp_kses( AxleUi::relative_time( (int) $item['since'], __( 'Unknown', 'axle-config-sync' ) ) . '</td>', Html::allowed() );

			echo '<td><div class="axle-diff axle-diff--labelled"><del data-label="' . esc_attr__( 'Files', 'axle-config-sync' ) . '">' . esc_html( '' === $item['before'] ? '-' : $item['before'] ) . '</del><ins data-label="' . esc_attr__( 'This site', 'axle-config-sync' ) . '">' . esc_html( '' === $item['after'] ? '-' : $item['after'] ) . '</ins></div></td>';
			echo '</tr>';
		}
		echo '</tbody></table></div></form>';

		echo '<form method="post" id="acs-keep-form" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="axle_config_sync_drift_bulk"><input type="hidden" name="bulk" value="keep">';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'axle_config_sync_drift_bulk' ) ) . '">';
		echo '</form>';
		echo '</section>';
	}

	/**
	 * A "Copy file" block for an item, for when the directory is not writable.
	 *
	 * @param string $id  Item ID.
	 * @param string $key Short key for element IDs.
	 */
	private function copy_file( string $id, string $key ): void {
		$provider = $this->engine->registry()->for_item( $id );
		if ( ! $provider || ! $provider->exists( $id ) ) {
			return;
		}
		$compose = $this->engine->compose_file( $id, $provider->read( $id ) );
		if ( '' !== $compose['error'] ) {
			echo '<span class="axle-muted">' . esc_html( $compose['error'] ) . '</span> ';
			return;
		}

		echo '<details class="acs-copy"><summary>' . esc_html__( 'Show the file', 'axle-config-sync' ) . '</summary>';
		echo '<label class="screen-reader-text" for="acs-file-' . esc_attr( $key ) . '">' . esc_html__( 'File contents', 'axle-config-sync' ) . '</label>';
		echo '<textarea readonly rows="8" class="large-text code" id="acs-file-' . esc_attr( $key ) . '">' . esc_textarea( $compose['json'] ) . '</textarea>';
		echo '<p><button type="button" class="button button-small axle-copy" data-acs-copy="acs-file-' . esc_attr( $key ) . '">' . esc_html__( 'Copy file', 'axle-config-sync' ) . '</button> <code>' . esc_html( $provider->file( $id ) ) . '</code></p></details>';
	}

	/**
	 * The expected list: items a site may change on purpose.
	 */
	private function drift_expected(): void {
		$saved    = $this->drift->settings()['expected'];
		$filtered = array_diff( $this->drift->expected(), $saved );

		// Entries for kinds of item the person may not see are counted, not listed.
		$all      = count( $saved ) + count( $filtered );
		$saved    = array_values( array_filter( $saved, array( $this->engine, 'may_pattern' ) ) );
		$filtered = array_values( array_filter( $filtered, array( $this->engine, 'may_pattern' ) ) );
		$hidden   = $all - count( $saved ) - count( $filtered );

		echo '<section class="axle-card acs-expected" aria-labelledby="acs-expected-title"><h2 class="axle-card__title" id="acs-expected-title">' . esc_html__( 'Expected changes', 'axle-config-sync' ) . '</h2>';
		echo '<p>' . esc_html__( 'Items a site changes on purpose, such as a counter or a notice on production. They are never reported as drift. An item ID or a pattern like options/woocommerce_* works.', 'axle-config-sync' ) . '</p>';

		if ( ! $saved && ! $filtered && 0 === $hidden ) {
			echo '<div class="axle-empty acs-empty"><p>' . esc_html__( 'Nothing is expected to change. Add an item below, or use "Expect this change" on a drifted item.', 'axle-config-sync' ) . '</p></div>';
		} else {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="axle_config_sync_drift_expect"><input type="hidden" name="mode" value="remove">';
			wp_nonce_field( 'axle_config_sync_drift_expect' );
			echo '<ul class="acs-expected-list">';
			foreach ( $saved as $pattern ) {
				echo '<li><code>' . esc_html( $pattern ) . '</code> <button type="submit" name="items[]" value="' . esc_attr( $pattern ) . '" class="button-link">' . esc_html__( 'Take off the list', 'axle-config-sync' ) . '</button></li>';
			}
			foreach ( $filtered as $pattern ) {
				echo '<li><code>' . esc_html( $pattern ) . '</code> <span class="axle-badge axle-badge--neutral">' . esc_html__( 'Set in code', 'axle-config-sync' ) . '</span></li>';
			}
			echo '</ul></form>';
		}
		if ( $hidden > 0 ) {
			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: %d: number of entries. */
					_n( '%d more entry is for settings you may not see.', '%d more entries are for settings you may not see.', $hidden, 'axle-config-sync' ),
					$hidden
				)
			) . '</p>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="axle-toolbar"><input type="hidden" name="action" value="axle_config_sync_drift_expect"><input type="hidden" name="mode" value="add">';
		wp_nonce_field( 'axle_config_sync_drift_expect' );
		echo '<label for="acs-expect-pattern">' . esc_html__( 'Item ID or pattern', 'axle-config-sync' ) . '</label> <input type="text" id="acs-expect-pattern" name="pattern" class="regular-text code" placeholder="options/blogdescription"> ';
		echo '<button type="submit" class="button">' . esc_html__( 'Add to the expected list', 'axle-config-sync' ) . '</button></form>';
		echo '</section>';
	}

	/**
	 * Email and webhook settings.
	 *
	 * @param array $state Drift state.
	 */
	private function drift_alerts( array $state ): void {
		$settings = $this->drift->settings();

		echo '<section class="axle-card acs-alerts" aria-labelledby="acs-alerts-title"><h2 class="axle-card__title" id="acs-alerts-title">' . esc_html__( 'Alerts', 'axle-config-sync' ) . '</h2>';
		echo '<p>' . esc_html__( 'Admins always see a notice and a Site Health result. Email and a webhook are off until you turn them on. Each new drift is sent once, with the value in the files and on the site (secrets are masked), and who changed it.', 'axle-config-sync' ) . '</p>';

		foreach ( $state['errors'] as $channel => $message ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html(
				sprintf(
					/* translators: 1: email or webhook, 2: what went wrong. */
					__( 'The last %1$s alert failed: %2$s', 'axle-config-sync' ),
					'webhook' === $channel ? __( 'webhook', 'axle-config-sync' ) : __( 'email', 'axle-config-sync' ),
					$message
				)
			) . '</p></div>';
		}

		// An alert carries the values of every drifted item, so only a person who may see every kind of item picks where it goes.
		if ( ! $this->engine->may_pattern( '*' ) ) {
			echo '<p>' . esc_html__( 'Email and webhook alerts can only be changed by a person who may see every kind of setting.', 'axle-config-sync' ) . '</p></section>';
			return;
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="axle_config_sync_drift_notify">';
		wp_nonce_field( 'axle_config_sync_drift_notify' );
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'Email', 'axle-config-sync' ) . '</th><td><label><input type="checkbox" name="email" value="1"' . checked( $settings['email'], true, false ) . '> ' . esc_html__( 'Email me when new drift is found', 'axle-config-sync' ) . '</label></td></tr>';
		echo '<tr><th scope="row"><label for="acs-email-to">' . esc_html__( 'Send to', 'axle-config-sync' ) . '</label></th><td><input type="email" id="acs-email-to" name="email_to" class="regular-text" value="' . esc_attr( $settings['email_to'] ) . '" aria-describedby="acs-email-to-help"><p class="description" id="acs-email-to-help">' . esc_html__( 'Leave empty to use the site admin email.', 'axle-config-sync' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="acs-webhook">' . esc_html__( 'Webhook', 'axle-config-sync' ) . '</label></th><td><input type="url" id="acs-webhook" name="webhook" class="regular-text code" value="' . esc_attr( $settings['webhook'] ) . '" aria-describedby="acs-webhook-help"><p class="description" id="acs-webhook-help">' . esc_html__( 'A public http or https address. It gets a JSON POST for each new drift.', 'axle-config-sync' ) . '</p></td></tr>';
		echo '</tbody></table>';
		submit_button( __( 'Save alerts', 'axle-config-sync' ), 'secondary' );
		echo '</form></section>';
	}

	/**
	 * Import: WP-CFM bundles.
	 */
	private function import_tab(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The preview step checks its nonce below.
		$step = isset( $_GET['step'] ) ? sanitize_key( wp_unslash( $_GET['step'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( 'preview' === $step ) {
			check_admin_referer( 'axle_config_sync_import_preview' );
			$this->import_preview();
			return;
		}

		$bundles = $this->wpcfm->bundles();
		if ( ! $bundles ) {
			echo '<div class="axle-empty acs-empty"><p>' . esc_html(
				sprintf(
					/* translators: %s: folder path. */
					__( 'No WP-CFM bundles found in %s, and none in its settings in the database. If your bundle files are somewhere else, point Config Sync at that folder with the axle_config_sync_wpcfm_directory filter.', 'axle-config-sync' ),
					$this->wpcfm->directory()
				)
			) . '</p><a class="button" href="' . esc_url( Page::url( 'status' ) ) . '">' . esc_html__( 'Open Status', 'axle-config-sync' ) . '</a></div>';
			$this->wpcfm_commands();
			return;
		}

		$sources = array(
			'files'    => __( 'Files', 'axle-config-sync' ),
			'database' => __( 'Database', 'axle-config-sync' ),
			'both'     => __( 'Files and database', 'axle-config-sync' ),
		);

		echo '<form method="get" action="' . esc_url( admin_url( 'options-general.php' ) ) . '" class="acs-import-pick">';
		echo '<input type="hidden" name="page" value="' . esc_attr( Page::SLUG ) . '"><input type="hidden" name="tab" value="import"><input type="hidden" name="step" value="preview">';
		wp_nonce_field( 'axle_config_sync_import_preview', '_wpnonce', false );

		echo '<div class="axle-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'WP-CFM bundles', 'axle-config-sync' ) . '"><table class="widefat striped acs-items acs-bundles"><thead><tr><td class="check-column"></td>';
		echo '<th scope="col">' . esc_html__( 'Bundle', 'axle-config-sync' ) . '</th><th scope="col">' . esc_html__( 'Found in', 'axle-config-sync' ) . '</th><th scope="col">' . esc_html__( 'Items', 'axle-config-sync' ) . '</th><th scope="col">' . esc_html__( 'Notes', 'axle-config-sync' ) . '</th></tr></thead><tbody>';
		foreach ( $bundles as $name => $bundle ) {
			$field = 'acs-bundle-' . md5( $name );
			echo '<tr>';
			if ( '' !== $bundle['error'] ) {
				echo '<th scope="row" class="check-column"></th>';
			} else {
				printf( '<th scope="row" class="check-column"><input type="checkbox" name="bundles[]" value="%1$s" id="%2$s" checked></th>', esc_attr( $name ), esc_attr( $field ) );
			}
			printf( '<td><label for="%1$s"><strong>%2$s</strong> <code>%3$s</code></label></td>', esc_attr( $field ), esc_html( $bundle['label'] ), esc_html( $name ) );
			echo '<td>' . esc_html( $sources[ $bundle['source'] ] ?? $bundle['source'] ) . '</td><td>' . esc_html( (string) count( $bundle['keys'] ) ) . '</td><td>';
			if ( '' !== $bundle['error'] ) {
				echo '<span class="axle-badge axle-badge--error">' . esc_html__( 'Cannot read', 'axle-config-sync' ) . '</span> ' . esc_html( $bundle['error'] );
			} else {
				echo esc_html( $bundle['note'] );
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
		submit_button( __( 'Preview the import', 'axle-config-sync' ), 'primary', '', true, array( 'id' => 'acs-import-preview' ) );
		echo '</form>';

		$this->wpcfm_commands();
	}

	/**
	 * The preview of an import: each WP-CFM item and where it goes.
	 */
	private function import_preview(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Checked by the caller.
		$names = isset( $_GET['bundles'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_GET['bundles'] ) ) : array();

		echo '<p><a href="' . esc_url( Page::url( 'import' ) ) . '">' . esc_html__( 'Back to the bundles', 'axle-config-sync' ) . '</a></p>';
		if ( ! $names ) {
			echo '<div class="axle-empty acs-empty"><p>' . esc_html__( 'No bundles are picked. Go back and tick the bundles to import.', 'axle-config-sync' ) . '</p></div>';
			return;
		}

		$plan   = $this->wpcfm->plan( $names );
		$counts = array_fill_keys( array( 'new', 'replace', 'same', 'skip' ), 0 );
		foreach ( $plan['items'] as $row ) {
			++$counts[ $row['action'] ];
		}

		echo '<h2>' . esc_html__( 'Preview', 'axle-config-sync' ) . '</h2>';
		echo '<div class="axle-stats">';
		$stats = array(
			'new'     => array( __( 'new files', 'axle-config-sync' ), 'info' ),
			'replace' => array( __( 'files replaced', 'axle-config-sync' ), 'warning' ),
			'same'    => array( __( 'already the same', 'axle-config-sync' ), 'good' ),
			'skip'    => array( __( 'left out', 'axle-config-sync' ), 'neutral' ),
		);
		foreach ( $stats as $key => $stat ) {
			echo '<div class="axle-stat axle-stat--' . esc_attr( $stat[1] ) . '"><span class="axle-stat__value">' . (int) $counts[ $key ] . '</span><span class="axle-stat__label">' . esc_html( $stat[0] ) . '</span></div>';
		}
		echo '</div>';

		foreach ( $plan['errors'] as $bundle => $error ) {
			echo '<div class="notice notice-error inline"><p><code>' . esc_html( $bundle ) . '</code> ' . esc_html( $error ) . '</p></div>';
		}

		$labels = array(
			'new'     => array( __( 'New file', 'axle-config-sync' ), 'info' ),
			'replace' => array( __( 'Replaces the file', 'axle-config-sync' ), 'warning' ),
			'same'    => array( __( 'Already the same', 'axle-config-sync' ), 'good' ),
			'skip'    => array( __( 'Left out', 'axle-config-sync' ), 'neutral' ),
		);

		echo '<div class="axle-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'How each WP-CFM item maps', 'axle-config-sync' ) . '"><table class="widefat striped acs-items acs-import-plan"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'WP-CFM item', 'axle-config-sync' ) . '</th><th scope="col">' . esc_html__( 'Config Sync item', 'axle-config-sync' ) . '</th><th scope="col">' . esc_html__( 'Result', 'axle-config-sync' ) . '</th><th scope="col">' . esc_html__( 'Value', 'axle-config-sync' ) . '</th></tr></thead><tbody>';
		foreach ( $plan['items'] as $row ) {
			$label = $labels[ $row['action'] ];
			echo '<tr data-action="' . esc_attr( $row['action'] ) . '">';
			echo '<td><code>' . esc_html( $row['key'] ) . '</code><br><span class="axle-muted">' . esc_html( $row['bundle'] ) . '</span></td>';
			echo '<td>' . ( '' !== $row['id'] ? '<code>' . esc_html( $row['id'] ) . '</code>' : '<span class="axle-muted">' . esc_html__( 'None', 'axle-config-sync' ) . '</span>' ) . '</td>';
			echo '<td><span class="axle-badge axle-badge--' . esc_attr( $label[1] ) . '">' . esc_html( $label[0] ) . '</span>' . ( '' !== $row['reason'] ? '<br>' . esc_html( $row['reason'] ) : '' ) . '</td>';
			echo '<td><code>' . esc_html( $row['value'] ) . '</code></td></tr>';
		}
		echo '</tbody></table></div>';

		$write = $counts['new'] + $counts['replace'];
		if ( ! $write ) {
			echo '<div class="axle-empty acs-empty"><p>' . esc_html__( 'Nothing to write: every item is already in its file, or cannot be mapped.', 'axle-config-sync' ) . '</p></div>';
			return;
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="acs-import-form"><input type="hidden" name="action" value="axle_config_sync_import">';
		wp_nonce_field( 'axle_config_sync_import' );
		foreach ( $plan['bundles'] as $bundle ) {
			echo '<input type="hidden" name="bundles[]" value="' . esc_attr( $bundle ) . '">';
		}
		echo '<section class="axle-card"><h2 class="axle-card__title">' . esc_html__( 'Write the files', 'axle-config-sync' ) . '</h2>';
		if ( ! $this->engine->directory()->writable() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( \AryanX\Axle\ConfigSync\Messages::get( 'not_writable', $this->engine->directory()->path() ) ) . '</p></div></section></form>';
			return;
		}
		echo '<p>' . esc_html__( 'This writes Config Sync files only. The site is not changed and the WP-CFM files are left alone. Plugin options in the bundles are added to the tracking rules.', 'axle-config-sync' ) . '</p>';
		echo '<p class="acs-import-start"><button type="button" class="button button-primary" id="acs-import-start" data-acs-reveal="acs-import-confirm">' . esc_html(
			sprintf(
				/* translators: %d: number of files. */
				_n( 'Write %d file', 'Write %d files', $write, 'axle-config-sync' ),
				$write
			)
		) . '</button></p>';
		echo '<div class="axle-confirm' . ( $counts['replace'] ? ' axle-confirm--danger' : '' ) . '" id="acs-import-confirm" role="group" aria-labelledby="acs-import-confirm-text" hidden>';
		echo '<p id="acs-import-confirm-text">' . esc_html(
			$counts['replace']
				? sprintf(
					/* translators: 1: number of files written, 2: number of files replaced. */
					__( 'This writes %1$d files into the config directory and replaces %2$d that are there now. Git shows the changes and can revert them. Nothing changes on the site.', 'axle-config-sync' ),
					$write,
					$counts['replace']
				)
				: sprintf(
					/* translators: %d: number of files written. */
					_n( 'This writes %d new file into the config directory. Nothing changes on the site.', 'This writes %d new files into the config directory. Nothing changes on the site.', $write, 'axle-config-sync' ),
					$write
				)
		) . '</p>';
		echo '<div class="axle-actions"><button type="submit" class="button button-primary">' . esc_html__( 'Write the files', 'axle-config-sync' ) . '</button> <button type="button" class="button" data-acs-cancel="acs-import-start">' . esc_html__( 'Cancel', 'axle-config-sync' ) . '</button></div></div>';
		echo '</section></form>';
	}

	/**
	 * WP-CLI commands side by side: WP-CFM and Config Sync.
	 */
	private function wpcfm_commands(): void {
		$pairs = array(
			array( 'wp config bundles', 'wp axle-config-sync status' ),
			array( 'wp config diff all', 'wp axle-config-sync diff <item>' ),
			array( 'wp config push all', 'wp axle-config-sync export --all' ),
			array( 'wp config pull all', 'wp axle-config-sync apply --all --yes' ),
			array( '(nothing)', 'wp axle-config-sync import wp-cfm --dry-run' ),
		);

		echo '<details class="acs-commands"><summary>' . esc_html__( 'WP-CLI commands side by side', 'axle-config-sync' ) . '</summary>';
		echo '<div class="axle-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'WP-CFM and Config Sync commands', 'axle-config-sync' ) . '"><table class="widefat striped"><thead><tr><th scope="col">WP-CFM</th><th scope="col">Config Sync</th></tr></thead><tbody>';
		foreach ( $pairs as $pair ) {
			echo '<tr><td><code>' . esc_html( $pair[0] ) . '</code></td><td><code>' . esc_html( $pair[1] ) . '</code></td></tr>';
		}
		echo '</tbody></table></div></details>';
	}

	/**
	 * The line that points at Block Theme Ops for templates and styles.
	 */
	private function block_theme_ops_line(): void {
		$active = class_exists( '\AryanX\Axle\BlockThemeOps\Plugin' ) || in_array( 'block-theme-ops/block-theme-ops.php', (array) get_option( 'active_plugins', array() ), true );

		if ( ! $active ) {
			echo '<p class="acs-bto">' . esc_html__( 'Templates, template parts and global styles are not synced here: they belong in the theme.', 'axle-config-sync' ) . '</p>';
			return;
		}

		printf(
			'<p class="acs-bto">%1$s <a href="%2$s">%3$s</a></p>',
			esc_html__( 'Templates, template parts and global styles are not synced here: they belong in the theme.', 'axle-config-sync' ),
			esc_url( admin_url( 'themes.php?page=block-theme-ops' ) ),
			esc_html__( 'Export them with Block Theme Ops.', 'axle-config-sync' )
		);
	}

	/**
	 * The title of a registered provider, or the name itself when none is registered.
	 *
	 * @param string $name Provider name.
	 * @return string
	 */
	private function provider_title( string $name ): string {
		$all = $this->engine->registry()->all();

		return isset( $all[ $name ] ) ? $all[ $name ]->title() : $name;
	}

	/**
	 * The badge for an item state, colored by how much it needs attention.
	 *
	 * @param string $state State.
	 * @return string HTML.
	 */
	public static function state_badge( string $state ): string {
		$tones = array(
			'in_sync'          => 'good',
			'changed_in_files' => 'info',
			'only_in_files'    => 'info',
			'changed_on_site'  => 'warning',
			'only_on_site'     => 'warning',
			'conflict'         => 'error',
			'blocked'          => 'error',
		);

		return '<span class="axle-badge axle-badge--' . esc_attr( $tones[ $state ] ?? 'neutral' ) . ' acs-state-' . esc_attr( $state ) . '">' . esc_html( Engine::state_label( $state ) ) . '</span>';
	}

	/**
	 * "2 hours ago by Maria", or "Never". HTML, already escaped.
	 *
	 * @param array $entry at, by.
	 * @return string
	 */
	private static function when_who( array $entry ): string {
		$when = AxleUi::relative_time( (int) ( $entry['at'] ?? 0 ) );
		$user = ! empty( $entry['by'] ) ? get_userdata( (int) $entry['by'] ) : false;

		/* translators: 1: time ago, 2: user name. */
		return $user && ! empty( $entry['at'] ) ? sprintf( esc_html__( '%1$s by %2$s', 'axle-config-sync' ), $when, esc_html( $user->display_name ) ) : $when;
	}
}
