<?php
/**
 * Tests for recording which options a settings screen changed.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Tests\Unit;

use AryanX\Axle\ConfigSync\Directory;
use AryanX\Axle\ConfigSync\Recorder;
use AryanX\Axle\ConfigSync\Rules;
use AryanX\Axle\ConfigSync\Secrets;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

/**
 * Covers Recorder.
 */
final class RecorderTest extends SyncTestCase {

	/**
	 * Transients, by name.
	 *
	 * @var array<string, mixed>
	 */
	private array $transients = array();

	protected function setUp(): void {
		parent::setUp();

		$this->transients = array();
		Functions\when( 'get_transient' )->alias(
			function ( $key ) {
				return $this->transients[ $key ] ?? false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			function ( $key, $value ) {
				$this->transients[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			function ( $key ) {
				unset( $this->transients[ $key ] );
				return true;
			}
		);
	}

	/**
	 * A recorder over the temp directory.
	 *
	 * @return Recorder
	 */
	private function recorder(): Recorder {
		Filters\expectApplied( 'axle_config_sync_directory' )->zeroOrMoreTimes()->andReturn( $this->dir );

		return new Recorder( new Rules( new Directory() ) );
	}

	public function test_it_records_only_between_start_and_stop(): void {
		$recorder = $this->recorder();

		$recorder->on_updated( 'wpseo_titles' );
		$this->assertSame( 'idle', $recorder->state()['state'] );

		$recorder->start();
		$recorder->on_updated( 'wpseo_titles' );
		$recorder->on_added( 'wpseo_social' );
		$recorder->on_updated( 'wpseo_titles' );
		$this->assertSame( array( 'wpseo_titles' => 2, 'wpseo_social' => 1 ), $recorder->state()['names'] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Test data.

		$this->assertSame( array( 'wpseo_social', 'wpseo_titles' ), $recorder->stop() );
		$recorder->on_updated( 'wpseo_other' );
		$this->assertArrayNotHasKey( 'wpseo_other', $recorder->state()['names'] );
		$this->assertSame( 'stopped', $recorder->state()['state'] );
	}

	public function test_noise_is_left_out(): void {
		$recorder = $this->recorder();
		$recorder->start();

		foreach ( array( '_transient_x', 'blogname', 'siteurl', 'cron', 'acme_last_run', 'acme_cache_1', 'theme_mods_x', 'widget_text', 'axle_config_sync_state', 'acme_counter' ) as $name ) {
			$recorder->on_updated( $name );
		}
		$recorder->on_updated( 'acme_mode' );

		$this->assertSame( array( 'acme_mode' ), array_keys( $recorder->state()['names'] ) );
	}

	public function test_options_already_tracked_are_not_suggested_again(): void {
		$this->put( 'config-sync.json', array( 'options' => array( 'acme_*' ) ) );
		$recorder = $this->recorder();
		$recorder->start();

		$recorder->on_updated( 'acme_mode' );
		$recorder->on_updated( 'other_mode' );

		$this->assertSame( array( 'other_mode' ), array_keys( $recorder->state()['names'] ) );
	}

	public function test_a_recording_belongs_to_one_person_and_the_filter_can_ignore_more(): void {
		$recorder = $this->recorder();
		$recorder->start( 7 );

		$this->assertSame( 'recording', $recorder->state( 7 )['state'] );
		$this->assertSame( 'idle', $recorder->state( 8 )['state'] );

		Filters\expectApplied( 'axle_config_sync_record_ignore' )->once()->with( false, 'x_opt' )->andReturn( true );
		$recorder->clear( 7 );
		$recorder->start();
		$recorder->on_updated( 'x_opt' );
		$this->assertSame( array(), $recorder->state()['names'] );
	}

	public function test_it_stops_by_itself_after_the_window(): void {
		$recorder                                  = $this->recorder();
		$this->transients[ Recorder::KEY . '1' ] = array(
			'state'   => 'recording',
			'started' => time() - 3 * HOUR_IN_SECONDS,
			'stopped' => 0,
			'names'   => array( 'acme_mode' => 1 ),
			'full'    => false,
		);

		$this->assertSame( 'stopped', $recorder->state()['state'] );
		$recorder->on_updated( 'acme_other' );
		$this->assertSame( array( 'acme_mode' ), array_keys( $recorder->state()['names'] ) );
	}

	public function test_it_keeps_at_most_the_limit(): void {
		Filters\expectApplied( 'axle_config_sync_record_limit' )->andReturn( 10 );
		$recorder = $this->recorder();
		$recorder->start();
		for ( $i = 0; $i < 15; $i++ ) {
			$recorder->on_updated( 'acme' . $i . 'x' );
		}

		$state = $recorder->state();
		$this->assertCount( 10, $state['names'] );
		$this->assertTrue( $state['full'] );
	}

	public function test_names_are_grouped_by_prefix(): void {
		$groups = Recorder::group( array( 'wpseo_titles', 'wpseo_social', 'wpseo', 'acme_mode', 'ab_x', 'ab_y', 'solo' ) );

		$this->assertSame( array( 'wpseo_social', 'wpseo_titles' ), $groups['wpseo_*'] );
		$this->assertSame( array( 'acme_mode' ), $groups['acme_mode'] );
		$this->assertSame( array( 'solo' ), $groups['solo'] );
		$this->assertArrayHasKey( 'wpseo', $groups );
		$this->assertArrayNotHasKey( 'ab_*', $groups, 'A 2 character prefix is too broad.' );
		$this->assertArrayHasKey( 'ab_x', $groups );
	}

	public function test_the_owner_is_guessed_from_the_active_plugin_folders(): void {
		$active = array( 'woocommerce/woocommerce.php', 'wordpress-seo/wp-seo.php', 'acme-forms/acme.php' );

		$this->assertSame( 'woocommerce', Recorder::guess_owner( 'woocommerce_*', $active ) );
		$this->assertSame( 'acme-forms', Recorder::guess_owner( 'acme_mode', $active ) );
		$this->assertSame( '', Recorder::guess_owner( 'wpseo_*', $active ) );
		$this->assertSame( '', Recorder::guess_owner( 'ab_*', $active ) );
	}

	public function test_track_adds_patterns_with_owners_and_ends_the_recording(): void {
		$recorder = $this->recorder();
		$recorder->start();
		$recorder->on_updated( 'acme_mode' );
		$recorder->on_updated( 'acme_size' );

		$added = $recorder->track(
			array(
				'acme_*' => 'acme-forms',
				'*'      => '',
				'siteurl' => '',
			)
		);

		$this->assertSame( array( 'acme_*' ), $added, 'A bare wildcard and a never-synced name are refused.' );
		$file = $this->read( 'config-sync.json' );
		$this->assertSame( array( 'acme_*' ), $file['options'] );
		$this->assertSame( array( 'acme_*' => 'acme-forms' ), (array) $file['owners'] );
		$this->assertSame( 'idle', $recorder->state()['state'] );
	}

	public function test_the_review_counts_masked_secrets_and_never_returns_values(): void {
		$this->options['acme_settings'] = array( 'api_key' => 'sk_live_12345678', 'mode' => 'on' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Test data.
		$recorder                       = $this->recorder();
		$secrets                        = new Secrets( new Rules( new Directory() ) );

		$rows = $recorder->review( array( 'acme_settings' ), $secrets, array() );

		$this->assertSame( 1, $rows[0]['secrets'] );
		$this->assertTrue( $rows[0]['narrow'] );
		$this->assertStringNotContainsString( 'sk_live', (string) json_encode( $rows ) );
	}
}
