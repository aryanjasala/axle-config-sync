<?php
/**
 * Tests for the gaps closed before the wordpress.org review: symlinked and
 * stream folders, rules that could not reach their file, plain secrets in
 * files, the zip of nothing and the secrets scan.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Tests\Unit;

use AryanX\Axle\ConfigSync\Directory;
use AryanX\Axle\ConfigSync\Rules;
use AryanX\Axle\ConfigSync\Settings;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

/**
 * A stream wrapper that has no files, as s3:// and vip:// look to is_dir().
 */
final class EmptyWrapper {

	/**
	 * Context, set by PHP.
	 *
	 * @var resource|null
	 */
	public $context;

	public function url_stat() {
		return false;
	}
}

/**
 * Covers Directory, Rules and Engine for the last review round.
 */
final class LastGapsTest extends SyncTestCase {

	/**
	 * Whether the probe is answered with the token.
	 *
	 * @var bool
	 */
	private bool $served = true;

	/**
	 * Links made by a test, removed in tearDown().
	 *
	 * @var string[]
	 */
	private array $links = array();

	protected function tearDown(): void {
		foreach ( $this->links as $link ) {
			if ( is_link( $link ) ) {
				unlink( $link );
			}
		}
		$this->remove( WP_CONTENT_DIR . '/uploads' );
		$this->remove( WP_CONTENT_DIR . '/acs-real-' . 'config' );
		parent::tearDown();
	}

	/**
	 * Makes the probe answer from $this->served and a config folder in wp-content.
	 */
	private function probe_in_web_root(): void {
		$this->remove( $this->dir );
		$this->dir = WP_CONTENT_DIR . '/acs-gaps-' . uniqid();
		mkdir( $this->dir, 0777, true );

		Functions\when( 'wp_generate_password' )->justReturn( 'token123' );
		Functions\when( 'wp_remote_get' )->alias(
			function () {
				return array( 'body' => $this->served ? 'token123' : 'nope' );
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias(
			function () {
				return $this->served ? 200 : 403;
			}
		);
		Functions\when( 'wp_remote_retrieve_body' )->alias(
			function () {
				return $this->served ? 'token123' : 'nope';
			}
		);
	}

	public function test_a_config_folder_that_is_a_symlink_inside_uploads_is_still_inside_the_web_root(): void {
		$target = $this->dir . '/shared-config';
		mkdir( $target, 0777, true );
		mkdir( WP_CONTENT_DIR . '/uploads', 0777, true );
		$link          = WP_CONTENT_DIR . '/uploads/axle-config-sync';
		$this->links[] = $link;
		symlink( $target, $link );
		$directory = new Directory();

		$this->assertSame( $link, $directory->path() );
		$this->assertTrue( $directory->inside_web_root() );
		$this->assertSame( 'https://example.test/wp-content/uploads/axle-config-sync/options/blogname.json', $directory->url( 'options/blogname.json' ) );
		$this->assertTrue( $directory->ensure() );
		$this->assertFileExists( $target . '/.htaccess', 'The deny file is written through the link.' );
	}

	public function test_a_config_folder_outside_the_web_root_that_links_into_it_is_inside(): void {
		mkdir( WP_CONTENT_DIR . '/acs-real-config', 0777, true );
		$link          = $this->dir . '/linked-config';
		$this->links[] = $link;
		symlink( WP_CONTENT_DIR . '/acs-real-config', $link );
		Filters\expectApplied( 'axle_config_sync_directory' )->zeroOrMoreTimes()->andReturn( $link );
		$directory = new Directory();

		$this->assertTrue( $directory->inside_web_root() );
		$this->assertSame( 'https://example.test/wp-content/acs-real-config/a.json', $directory->url( 'a.json' ) );
	}

	public function test_a_config_folder_that_leads_nowhere_near_the_web_root_stays_outside(): void {
		Filters\expectApplied( 'axle_config_sync_directory' )->zeroOrMoreTimes()->andReturn( $this->dir . '/plain' );

		$this->assertFalse( ( new Directory() )->inside_web_root() );
	}

	public function test_a_symlinked_uploads_folder_still_counts(): void {
		$target = $this->dir . '/real-uploads';
		mkdir( $target, 0777, true );
		$link          = $this->dir . '/uploads-link';
		$this->links[] = $link;
		symlink( $target, $link );
		Functions\when( 'wp_upload_dir' )->justReturn(
			array(
				'basedir' => $link,
				'baseurl' => 'https://example.test/media',
			)
		);
		$directory = new Directory();

		$this->assertTrue( $directory->inside_web_root() );
		$this->assertSame( 'https://example.test/media/axle-config-sync/', $directory->url( '' ) );
	}

	public function test_a_stream_path_for_uploads_is_not_reported_as_a_bad_value(): void {
		foreach ( array( 's3', 'vip' ) as $scheme ) {
			if ( ! in_array( $scheme, stream_get_wrappers(), true ) ) {
				stream_wrapper_register( $scheme, EmptyWrapper::class );
			}
		}

		foreach ( array( 's3://bucket/uploads', 'vip://wp-content/uploads', '//server/www/wp-content/uploads' ) as $basedir ) {
			Functions\when( 'wp_upload_dir' )->justReturn(
				array(
					'basedir' => $basedir,
					'baseurl' => 'https://example.test/uploads',
				)
			);

			$this->assertSame( '', ( new Directory() )->rejected_value(), $basedir );
		}
	}

	public function test_a_value_set_by_hand_is_still_reported(): void {
		Filters\expectApplied( 'axle_config_sync_directory' )->zeroOrMoreTimes()->andReturn( 'phar:///x/y' );

		$this->assertSame( 'phar:///x/y', ( new Directory() )->rejected_value() );
	}

	public function test_a_network_share_is_an_absolute_path(): void {
		$this->assertTrue( Directory::is_absolute( '//server/share/config' ) );
		$this->assertTrue( Directory::is_absolute( '\\\\server\\share\\config' ) );
		$this->assertFalse( Directory::is_absolute( '//server' ) );
		$this->assertFalse( Directory::is_absolute( 'phar://server/share' ) );
	}

	public function test_a_cached_blocked_answer_is_not_trusted_by_an_export(): void {
		$this->probe_in_web_root();
		$this->served = true;
		Functions\when( 'get_transient' )->justReturn( 'blocked' );
		Filters\expectApplied( 'axle_config_sync_directory' )->zeroOrMoreTimes()->andReturn( $this->dir );
		$directory = new Directory();

		$this->assertSame( 'served', $directory->exposure() );
		$this->assertTrue( $directory->refuses_files() );
		$this->remove( $this->dir );
	}

	/**
	 * Rules over the folder in wp-content, so a probe is made.
	 *
	 * @return Rules
	 */
	private function rules_in_web_root(): Rules {
		Filters\expectApplied( 'axle_config_sync_directory' )->zeroOrMoreTimes()->andReturn( $this->dir );

		return new Rules( new Directory() );
	}

	public function test_a_refused_save_still_wins_on_the_next_request_until_the_file_changes(): void {
		$this->probe_in_web_root();
		$this->put( 'config-sync.json', array( 'options' => array( 'old_opt' ) ) );
		$rules = $this->rules_in_web_root();

		$this->assertFalse( $rules->save( array( 'options' => array( 'new_opt' ) ) ) );
		$this->assertTrue( $rules->withheld() );
		$this->assertNotSame( '', $rules->saved_note() );
		$this->assertTrue( $rules->pending() );

		$next = new Rules( new Directory() );
		$this->assertSame( array( 'new_opt' ), $next->all()['options'], 'The next request keeps the saved rules.' );

		$this->put( 'config-sync.json', array( 'options' => array( 'git_opt' ) ) );
		$later = new Rules( new Directory() );
		$this->assertSame( array( 'git_opt' ), $later->all()['options'], 'A file that changed after the save wins again.' );
		$this->assertFalse( $later->pending(), 'The old mark is gone once git won.' );

		$this->put( 'config-sync.json', array( 'options' => array( 'old_opt' ) ) );
		$reverted = new Rules( new Directory() );
		$this->assertSame( array( 'old_opt' ), $reverted->all()['options'], 'A revert to the earlier text does not bring the old save back.' );
		$this->remove( $this->dir );
	}

	public function test_a_pending_save_is_written_by_the_next_export(): void {
		$this->probe_in_web_root();
		$this->put( 'config-sync.json', array( 'options' => array( 'old_opt' ) ) );
		$rules = $this->rules_in_web_root();
		$rules->save( array( 'options' => array( 'new_opt' ) ) );

		$this->served  = false;
		$memory        = new MemoryProvider();
		$memory->store = array( 'title' => 'My site' );
		$engine        = $this->engine( $memory );
		$this->assertTrue( $engine->rules()->pending() );
		$this->assertIsArray( $engine->export() );

		$this->assertSame( array( 'new_opt' ), $this->read( 'config-sync.json' )['options'] );
		$this->assertFalse( $engine->rules()->pending() );
		$this->assertArrayNotHasKey( 'rules_pending', $this->options[ Settings::OPTION ] );
		$this->remove( $this->dir );
	}

	public function test_a_save_that_reaches_the_file_leaves_nothing_pending(): void {
		Filters\expectApplied( 'axle_config_sync_directory' )->zeroOrMoreTimes()->andReturn( $this->dir );
		$rules = new Rules( new Directory() );

		$this->assertTrue( $rules->save( array( 'options' => array( 'acme_opt' ) ) ) );
		$this->assertSame( '', $rules->saved_note() );
		$this->assertFalse( $rules->pending() );
	}

	public function test_a_plain_secret_in_a_file_hashes_like_the_site_side(): void {
		$url           = 'mysql://root:' . 'dbpass' . '@host/db';
		$memory        = new MemoryProvider();
		$memory->store = array( 'title' => $url );
		$this->put(
			'memory/title.json',
			array(
				'schema' => 1,
				'value'  => $url,
			)
		);

		$row = $this->engine( $memory )->row( 'memory/title' );
		$this->assertSame( 'in_sync', $row['state'] );
		$this->assertSame( $row['hashes']['file'], $row['hashes']['site'] );

		$memory->store['title'] = 'mysql://root:' . 'other' . '@host/db';
		$row                    = $this->engine( $memory )->row( 'memory/title' );
		$this->assertNotSame( 'in_sync', $row['state'], 'A different plain secret is still a change.' );
	}

	public function test_the_secrets_scan_reads_files_of_providers_that_are_switched_off(): void {
		$memory        = new MemoryProvider();
		$memory->store = array( 'title' => 'x' );
		$this->put(
			'memory/title.json',
			array(
				'schema' => 1,
				'value'  => 'mysql://root:' . 'dbpass' . '@host/db',
			)
		);
		$engine = $this->engine( $memory );
		$engine->rules()->save( array( 'providers' => array( 'memory' => false ) ) );

		$found = $engine->scan_secrets();

		$this->assertCount( 1, $found );
		$this->assertSame( 'memory/title', $found[0]['id'] );
	}

	public function test_a_zip_with_no_item_file_is_an_error(): void {
		Functions\when( 'wp_generate_password' )->justReturn( 'zz9' );
		$memory        = new MemoryProvider();
		$memory->store = array( 'title' => 'x' );

		$result = $this->engine( $memory )->export_zip( array( 'nothing/here' ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'axle_config_sync_nothing_exported', $result->get_error_code() );
		$this->assertFileDoesNotExist( sys_get_temp_dir() . '/axle-config-sync-zz9.zip' );
		$this->assertDirectoryDoesNotExist( sys_get_temp_dir() . '/axle-config-sync-zz9' );
	}
}
