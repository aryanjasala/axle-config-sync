<?php
/**
 * Personal data export, erase and the privacy policy text.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync;

defined( 'ABSPATH' ) || exit;

/**
 * Change sets and the sync state store the ID of the user who exported or
 * applied. The exporter lists a user's change sets; the eraser sets the user
 * to 0 and keeps the history.
 */
final class Privacy implements Service {

	public const ID   = 'axle-config-sync';
	private const PER = 100;

	/**
	 * Change sets.
	 *
	 * @var Changesets
	 */
	private Changesets $changesets;

	/**
	 * Sync state.
	 *
	 * @var State
	 */
	private State $state;

	/**
	 * The drift watch.
	 *
	 * @var Drift
	 */
	private Drift $drift;

	/**
	 * The lock.
	 *
	 * @var Lock|null
	 */
	private ?Lock $lock;

	/**
	 * Sets up the privacy tools.
	 *
	 * @param Changesets $changesets Change sets.
	 * @param State      $state      Sync state.
	 * @param Drift      $drift      The drift watch.
	 * @param Lock|null  $lock       The lock.
	 */
	public function __construct( Changesets $changesets, State $state, Drift $drift, ?Lock $lock = null ) {
		$this->changesets = $changesets;
		$this->state      = $state;
		$this->drift      = $drift;
		$this->lock       = $lock;
	}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'add_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'add_eraser' ) );
		add_action( 'admin_init', array( $this, 'policy_text' ) );
	}

	/**
	 * Registers the exporter.
	 *
	 * @param array $exporters Exporters.
	 * @return array
	 */
	public function add_exporter( $exporters ): array {
		$exporters             = (array) $exporters;
		$exporters[ self::ID ] = array(
			'exporter_friendly_name' => __( 'Config Sync change sets and drift records', 'axle-config-sync' ),
			'callback'               => array( $this, 'export' ),
		);

		return $exporters;
	}

	/**
	 * Registers the eraser.
	 *
	 * @param array $erasers Erasers.
	 * @return array
	 */
	public function add_eraser( $erasers ): array {
		$erasers             = (array) $erasers;
		$erasers[ self::ID ] = array(
			'eraser_friendly_name' => __( 'Config Sync change sets and drift records', 'axle-config-sync' ),
			'callback'             => array( $this, 'erase' ),
		);

		return $erasers;
	}

	/**
	 * Exports one page of a user's change sets.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page, from 1.
	 * @return array{data: array, done: bool}
	 */
	public function export( $email, $page = 1 ): array {
		$user = get_user_by( 'email', (string) $email );
		$data = array();
		$done = true;

		if ( $user ) {
			$rows = $this->changesets->for_user( (int) $user->ID, max( 1, (int) $page ), self::PER );
			$done = count( $rows ) < self::PER;
			if ( 1 === max( 1, (int) $page ) ) {
				foreach ( $this->drift->records_for_user( (int) $user->ID ) as $id => $record ) {
					$data[] = array(
						'group_id'    => 'axle-config-sync-drift',
						'group_label' => __( 'Config Sync drift records', 'axle-config-sync' ),
						'item_id'     => 'axle-config-sync-drift-' . md5( $id ),
						'data'        => array(
							array(
								'name'  => __( 'Setting', 'axle-config-sync' ),
								'value' => $id,
							),
							array(
								'name'  => __( 'Changed (UTC)', 'axle-config-sync' ),
								'value' => gmdate( 'Y-m-d H:i:s', (int) $record['at'] ),
							),
							array(
								'name'  => __( 'Source', 'axle-config-sync' ),
								'value' => (string) $record['via'],
							),
						),
					);
				}
			}
			if ( $this->lock && 1 === max( 1, (int) $page ) ) {
				foreach ( $this->lock->records_for_user( (int) $user->ID ) as $name => $at ) {
					$data[] = array(
						'group_id'    => 'axle-config-sync-lock',
						'group_label' => __( 'Config Sync "Change it here anyway" records', 'axle-config-sync' ),
						'item_id'     => 'axle-config-sync-lock-' . md5( $name ),
						'data'        => array(
							array(
								'name'  => __( 'Setting', 'axle-config-sync' ),
								'value' => $name,
							),
							array(
								'name'  => __( 'Chosen (UTC)', 'axle-config-sync' ),
								'value' => gmdate( 'Y-m-d H:i:s', (int) $at ),
							),
						),
					);
				}
			}
			foreach ( $rows as $row ) {
				$data[] = array(
					'group_id'    => 'axle-config-sync-changesets',
					'group_label' => __( 'Config Sync change sets', 'axle-config-sync' ),
					'item_id'     => 'axle-config-sync-changeset-' . $row['id'],
					'data'        => array(
						array(
							'name'  => __( 'Time (UTC)', 'axle-config-sync' ),
							'value' => (string) $row['created_gmt'],
						),
						array(
							'name'  => __( 'Source', 'axle-config-sync' ),
							'value' => (string) $row['via'],
						),
						array(
							'name'  => __( 'Environment', 'axle-config-sync' ),
							'value' => (string) $row['environment'],
						),
						array(
							'name'  => __( 'Items', 'axle-config-sync' ),
							'value' => (string) $row['items_count'],
						),
						array(
							'name'  => __( 'Status', 'axle-config-sync' ),
							'value' => (string) $row['status'],
						),
					),
				);
			}
		}

		return array(
			'data' => $data,
			'done' => $done,
		);
	}

	/**
	 * Removes the user from change sets and the sync state, keeping the history.
	 *
	 * @param string $email Email address.
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public function erase( $email ): array {
		$user    = get_user_by( 'email', (string) $email );
		$changed = 0;
		if ( $user ) {
			$changed = $this->changesets->anonymize_user( (int) $user->ID ) + $this->state->forget_user( (int) $user->ID ) + $this->drift->forget_user( (int) $user->ID ) + ( $this->lock ? $this->lock->forget_user( (int) $user->ID ) : 0 );
		}

		return array(
			'items_removed'  => $changed > 0,
			'items_retained' => $changed > 0,
			'messages'       => $changed > 0 ? array( __( 'Config Sync change sets were kept without the user, as a record of what changed.', 'axle-config-sync' ) ) : array(),
			'done'           => true,
		);
	}

	/**
	 * Suggested text for Settings > Privacy.
	 */
	public function policy_text(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$text = sprintf(
			/* translators: %d: number of days. */
			__( 'When an administrator exports or applies site settings with Axle Config Sync, the site records who did it and when, so the change can be reviewed and undone. A change set also keeps the value of each setting before and after, as stored on the site, so it can be undone; a secret that was filled in from a constant or an environment variable is kept there too once it has been written to the site. These records are deleted after %d days. When a tracked setting is changed, the site also keeps the user ID and the time of the change, so the drift watch can say who changed it. These records are deleted after the same number of days once the setting no longer differs from its file. When someone chooses \"Change it here anyway\" for a setting managed in git, the site keeps the user ID and the time, until the next deploy puts the file value back. Settings files may contain the site admin email address. If you turn on the drift email or webhook, the changed settings are sent to the address or server you set, with secrets masked.', 'axle-config-sync' ),
			Settings::retention_days()
		);

		if ( PullRequest::configured() ) {
			$text .= ' ' . __( 'Because a GitHub token is set, the drift pull request sends the names of the people who changed a setting, with the changed settings files and their paths, to GitHub.', 'axle-config-sync' );
		}

		wp_add_privacy_policy_content( __( 'Axle Config Sync', 'axle-config-sync' ), '<p>' . esc_html( $text ) . '</p>' );
	}
}
