<?php
/**
 * Tests for the config directory.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Tests\Unit;

use AryanX\Axle\ConfigSync\Directory;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

/**
 * Covers Directory.
 */
final class DirectoryTest extends SyncTestCase {

	public function test_the_default_is_in_the_uploads_folder_and_gets_deny_rules(): void {
		$directory = new Directory();

		$this->assertSame( WP_CONTENT_DIR . '/uploads/axle-config-sync', $directory->path() );
		$this->assertTrue( $directory->inside_web_root() );
		$this->assertSame( 'https://example.test/wp-content/uploads/axle-config-sync/options/a.json', $directory->url( 'options/a.json' ) );
		$this->assertSame( "location ^~ /wp-content/uploads/axle-config-sync/ {\n\tdeny all;\n\treturn 404;\n}", $directory->nginx_rule() );
	}

	public function test_an_install_with_the_old_folder_and_no_new_one_keeps_the_old_one(): void {
		$legacy = WP_CONTENT_DIR . '/axle-config';
		mkdir( $legacy, 0777, true );

		$this->assertSame( $legacy, ( new Directory() )->path() );
		$this->assertSame( "location ^~ /wp-content/axle-config/ {\n\tdeny all;\n\treturn 404;\n}", ( new Directory() )->nginx_rule() );

		mkdir( WP_CONTENT_DIR . '/uploads/axle-config-sync', 0777, true );
		$this->assertSame( WP_CONTENT_DIR . '/uploads/axle-config-sync', ( new Directory() )->path(), 'Once the new folder exists it wins.' );

		$this->remove( WP_CONTENT_DIR . '/uploads' );
		$this->remove( $legacy );
	}

	public function test_uploads_outside_wp_content_get_their_own_url(): void {
		Functions\when( 'wp_upload_dir' )->justReturn(
			array(
				'basedir' => '/srv/media/uploads',
				'baseurl' => 'https://cdn.test/media',
			)
		);
		$directory = new Directory();

		$this->assertSame( '/srv/media/uploads/axle-config-sync', $directory->path() );
		$this->assertTrue( $directory->inside_web_root() );
		$this->assertSame( 'https://cdn.test/media/axle-config-sync/', $directory->url( '' ) );
		$this->assertSame( "location ^~ /media/axle-config-sync/ {\n\tdeny all;\n\treturn 404;\n}", $directory->nginx_rule() );
	}

	public function test_the_directory_filter_and_deny_files(): void {
		$inside = WP_CONTENT_DIR . '/acs-' . uniqid();
		Filters\expectApplied( 'axle_config_sync_directory' )->atLeast()->once()->with( WP_CONTENT_DIR . '/uploads/axle-config-sync' )->andReturn( $inside );
		$directory = new Directory();

		$this->assertTrue( $directory->ensure() );
		$this->assertStringContainsString( 'Require all denied', (string) file_get_contents( $inside . '/.htaccess' ) );
		$this->assertFileExists( $inside . '/index.php' );

		$this->assertTrue( $directory->write( 'options/a.json', '{}' ) );
		$this->assertSame( array( 'options/a.json' ), $directory->files() );
		$this->assertTrue( $directory->delete( 'options/a.json' ) );
		$this->remove( $inside );
	}

	public function test_outside_the_web_root_needs_no_deny_files(): void {
		Filters\expectApplied( 'axle_config_sync_directory' )->atLeast()->once()->andReturn( $this->dir );
		$directory = new Directory();

		$this->assertFalse( $directory->inside_web_root() );
		$this->assertSame( 'outside', $directory->reachability() );
		$directory->ensure();
		$this->assertFileDoesNotExist( $this->dir . '/.htaccess' );
	}

	/**
	 * The constant is defined for good, so this runs in its own process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_constant_wins_over_both_folders_and_keeps_the_site_folder_on_multisite(): void {
		define( 'AXLE_CONFIG_SYNC_DIR', '/srv/repo/config/' );
		mkdir( WP_CONTENT_DIR . '/axle-config', 0777, true );
		$this->assertSame( '/srv/repo/config', ( new Directory() )->path() );

		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'get_current_blog_id' )->justReturn( 3 );
		$this->assertSame( '/srv/repo/config/sites/3', ( new Directory() )->path() );
		$this->assertFalse( ( new Directory() )->inside_web_root() );
		$this->remove( WP_CONTENT_DIR . '/axle-config' );
	}

	public function test_multisite_uploads_are_per_site_already_so_the_default_has_no_site_folder(): void {
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'get_current_blog_id' )->justReturn( 3 );
		Functions\when( 'wp_upload_dir' )->justReturn(
			array(
				'basedir' => WP_CONTENT_DIR . '/uploads/sites/3',
				'baseurl' => 'https://example.test/wp-content/uploads/sites/3',
			)
		);
		$directory = new Directory();

		$this->assertSame( WP_CONTENT_DIR . '/uploads/sites/3/axle-config-sync', $directory->path() );
		$this->assertSame( '', $directory->site_folder() );
		$this->assertSame( 'sites/3', $directory->site_folder( true ), 'The repository always gets a folder per site.' );
	}

	public function test_multisite_sites_get_their_own_folder_with_the_old_folder_and_the_filter_names_it(): void {
		$legacy = WP_CONTENT_DIR . '/axle-config';
		mkdir( $legacy, 0777, true );
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'get_current_blog_id' )->justReturn( 3 );

		$this->assertSame( $legacy . '/sites/3', ( new Directory() )->path() );

		Filters\expectApplied( 'axle_config_sync_site_directory' )->atLeast()->once()->with( 'sites/3', 3 )->andReturn( 'shop' );
		$this->assertSame( $legacy . '/shop', ( new Directory() )->path() );
		$this->remove( $legacy );
	}

	public function test_a_site_folder_filter_that_returns_nothing_or_a_parent_step_adds_no_folder(): void {
		$legacy = WP_CONTENT_DIR . '/axle-config';
		mkdir( $legacy, 0777, true );
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'get_current_blog_id' )->justReturn( 3 );

		Filters\expectApplied( 'axle_config_sync_site_directory' )->twice()->andReturn( '', '../other' );
		$this->assertSame( $legacy, ( new Directory() )->path() );
		$this->assertSame( '', ( new Directory() )->site_folder( true ) );
		$this->remove( $legacy );
	}

	public function test_reachability_requests_the_probe_url_from_the_filter(): void {
		$inside = WP_CONTENT_DIR . '/acs-' . uniqid();
		mkdir( $inside, 0777, true );
		Filters\expectApplied( 'axle_config_sync_directory' )->atLeast()->once()->andReturn( $inside );
		Functions\when( 'wp_generate_password' )->justReturn( 'token123' );
		Functions\when( 'delete_transient' )->justReturn( true );
		Filters\expectApplied( 'axle_config_sync_probe_url' )->once()->with( 'https://example.test/wp-content/' . basename( $inside ) . '/reachability-check.json' )->andReturn( 'http://localhost/probe' );
		Functions\expect( 'wp_remote_get' )->once()->with( 'http://localhost/probe', \Mockery::type( 'array' ) )->andReturn( array( 'body' => 'token123' ) );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( 'token123' );

		$this->assertSame( 'reachable', ( new Directory() )->reachability( true ) );
		$this->assertFileDoesNotExist( $inside . '/reachability-check.json', 'The probe file is removed again.' );
		$this->remove( $inside );
	}

	public function test_an_unknown_answer_is_not_cached_when_an_export_asks(): void {
		$inside = WP_CONTENT_DIR . '/acs-' . uniqid();
		mkdir( $inside, 0777, true );
		Filters\expectApplied( 'axle_config_sync_directory' )->atLeast()->once()->andReturn( $inside );
		Functions\when( 'wp_generate_password' )->justReturn( 'token123' );
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'is_wp_error' )->justReturn( true );
		Functions\when( 'wp_remote_get' )->justReturn( new \WP_Error( 'http_request_failed', 'cURL error 7' ) );
		Functions\expect( 'set_transient' )->never();

		$this->assertSame( 'unknown', ( new Directory() )->reachability( true, false ) );
		$this->remove( $inside );
	}

	public function test_the_nginx_rule_on_multisite_with_the_old_folder_covers_the_base_folder_not_one_site(): void {
		$legacy = WP_CONTENT_DIR . '/axle-config';
		mkdir( $legacy, 0777, true );
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'get_current_blog_id' )->justReturn( 3 );

		$rule = ( new Directory() )->nginx_rule();

		$this->assertStringContainsString( 'location ^~ /wp-content/axle-config/ {', $rule );
		$this->assertStringNotContainsString( 'sites/3', $rule );
		$this->remove( $legacy );
	}

	public function test_the_nginx_rule_on_multisite_with_the_default_folder_matches_every_site(): void {
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'get_current_blog_id' )->justReturn( 3 );
		Functions\when( 'wp_upload_dir' )->justReturn(
			array(
				'basedir' => WP_CONTENT_DIR . '/uploads/sites/3',
				'baseurl' => 'https://example.test/wp-content/uploads/sites/3',
			)
		);

		$this->assertSame( "location ~ ^/wp-content/uploads/(sites/[0-9]+/)?axle-config-sync/ {\n\tdeny all;\n\treturn 404;\n}", ( new Directory() )->nginx_rule() );
	}

	public function test_the_deny_file_goes_in_the_base_folder_on_multisite_with_the_old_folder(): void {
		$legacy = WP_CONTENT_DIR . '/axle-config';
		mkdir( $legacy, 0777, true );
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'get_current_blog_id' )->justReturn( 3 );
		$directory = new Directory();

		$this->assertTrue( $directory->ensure() );
		$this->assertFileExists( $legacy . '/.htaccess' );
		$this->assertFileDoesNotExist( $legacy . '/sites/3/.htaccess' );
		$this->remove( $legacy );
	}

	public function test_paths_that_leave_the_directory_are_refused(): void {
		$outside = dirname( $this->dir ) . '/acs-outside-' . uniqid() . '.json';
		file_put_contents( $outside, '{"value":1}' );
		Filters\expectApplied( 'axle_config_sync_directory' )->zeroOrMoreTimes()->andReturn( $this->dir . '/inner' );
		mkdir( $this->dir . '/inner/options', 0777, true );
		$directory = new Directory();

		foreach ( array( 'options/../../' . basename( $outside ), '../' . basename( $outside ), 'options/..\\x', 'options/..', 'options/../', '../../x/y' ) as $bad ) {
			$this->assertFalse( Directory::is_safe( $bad ), $bad );
			$this->assertNull( $directory->read( $bad ), $bad );
			$this->assertFalse( $directory->write( $bad, '{}' ), $bad );
			$this->assertFalse( $directory->delete( $bad ), $bad );
		}
		$this->assertSame( '{"value":1}', file_get_contents( $outside ), 'The file outside is untouched.' );
		$this->assertFileDoesNotExist( dirname( $this->dir ) . '/x/y' );
		unlink( $outside );
	}

	public function test_option_names_with_a_slash_and_dots_inside_a_name_still_work(): void {
		Filters\expectApplied( 'axle_config_sync_directory' )->atLeast()->once()->andReturn( $this->dir );
		$directory = new Directory();

		foreach ( array( 'options/my/plugin_opt.json', 'options/a..b.json', 'options/.hidden.json' ) as $good ) {
			$this->assertTrue( Directory::is_safe( $good ), $good );
			$this->assertTrue( $directory->write( $good, '{}' ), $good );
			$this->assertSame( '{}', $directory->read( $good ), $good );
			$this->assertTrue( $directory->delete( $good ), $good );
		}
	}

	public function test_remove_tree_deletes_only_our_own_folders_in_the_temp_folder(): void {
		$own = sys_get_temp_dir() . '/axle-config-sync-tree-' . uniqid();
		mkdir( $own . '/options', 0777, true );
		file_put_contents( $own . '/options/a.json', '{}' );
		$other = sys_get_temp_dir() . '/other-' . uniqid();
		mkdir( $other, 0777, true );
		$nested = $this->dir . '/axle-config-sync-nested';
		mkdir( $nested, 0777, true );
		$directory = new Directory();

		$this->assertFalse( $directory->remove_tree( $other ), 'Not ours.' );
		$this->assertFalse( $directory->remove_tree( $nested ), 'Not directly in the temp folder.' );
		$this->assertFalse( $directory->remove_tree( sys_get_temp_dir() ), 'Never the temp folder itself.' );
		$this->assertDirectoryExists( $other );
		$this->assertDirectoryExists( $nested );

		$this->assertTrue( $directory->remove_tree( $own ) );
		$this->assertDirectoryDoesNotExist( $own );
		$this->assertTrue( $directory->remove_tree( $own ), 'A folder that is gone counts as removed.' );
		rmdir( $other );
	}

	public function test_the_loopback_request_asks_core_whether_to_check_the_certificate(): void {
		$inside = WP_CONTENT_DIR . '/acs-' . uniqid();
		mkdir( $inside, 0777, true );
		Filters\expectApplied( 'axle_config_sync_directory' )->atLeast()->once()->andReturn( $inside );
		Filters\expectApplied( 'https_local_ssl_verify' )->once()->with( false )->andReturn( true );
		Functions\when( 'wp_generate_password' )->justReturn( 'token123' );
		Functions\when( 'delete_transient' )->justReturn( true );
		$seen = array();
		Functions\when( 'wp_remote_get' )->alias(
			static function ( $url, $args ) use ( &$seen ) {
				$seen = $args;
				return array( 'body' => '' );
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 404 );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( '' );

		( new Directory() )->reachability( true );

		$this->assertTrue( $seen['sslverify'] );
		$this->remove( $inside );
	}

	public function test_only_401_403_404_and_410_count_as_blocked(): void {
		$inside = WP_CONTENT_DIR . '/acs-' . uniqid();
		mkdir( $inside, 0777, true );
		Filters\expectApplied( 'axle_config_sync_directory' )->atLeast()->once()->andReturn( $inside );
		Functions\when( 'wp_generate_password' )->justReturn( 'token123' );
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'wp_remote_get' )->justReturn( array( 'body' => '' ) );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( '' );

		$expected = array(
			401 => 'blocked',
			403 => 'blocked',
			404 => 'blocked',
			410 => 'blocked',
			200 => 'unknown',
			301 => 'unknown',
			302 => 'unknown',
			500 => 'unknown',
			503 => 'unknown',
		);
		foreach ( $expected as $code => $answer ) {
			Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( $code );
			$this->assertSame( $answer, ( new Directory() )->reachability( true, false ), (string) $code );
		}
		$this->remove( $inside );
	}

	public function test_nginx_is_detected_from_the_server_software_and_ignores_htaccess(): void {
		unset( $_SERVER['SERVER_SOFTWARE'] );
		Functions\when( 'wp_unslash' )->returnArg();
		$this->assertSame( 'unknown', Directory::server() );
		$this->assertFalse( Directory::ignores_htaccess() );

		$_SERVER['SERVER_SOFTWARE'] = 'nginx/1.27.2';
		$this->assertSame( 'nginx', Directory::server() );
		$this->assertTrue( Directory::ignores_htaccess() );

		$_SERVER['SERVER_SOFTWARE'] = 'Apache/2.4.62 (Debian)';
		$this->assertSame( 'apache', Directory::server() );
		$this->assertFalse( Directory::ignores_htaccess() );

		$_SERVER['SERVER_SOFTWARE'] = 'LiteSpeed';
		$this->assertSame( 'litespeed', Directory::server() );
		unset( $_SERVER['SERVER_SOFTWARE'] );
	}

	public function test_the_web_server_can_be_named_with_a_filter_for_hosts_behind_a_proxy(): void {
		unset( $_SERVER['SERVER_SOFTWARE'] );
		Functions\when( 'wp_unslash' )->returnArg();
		Filters\expectApplied( 'axle_config_sync_web_server' )->once()->with( 'unknown' )->andReturn( 'nginx' );
		$this->assertTrue( Directory::ignores_htaccess() );

		Filters\expectApplied( 'axle_config_sync_web_server' )->once()->andReturn( 'caddy' );
		$this->assertSame( 'unknown', Directory::server() );

		$_SERVER['SERVER_SOFTWARE'] = 'Apache/2.4';
		Filters\expectApplied( 'axle_config_sync_web_server' )->once()->with( 'apache' )->andReturn( 'nginx' );
		$this->assertSame( 'nginx', Directory::server(), 'The filter can correct a wrong guess.' );
		unset( $_SERVER['SERVER_SOFTWARE'] );
	}
}
