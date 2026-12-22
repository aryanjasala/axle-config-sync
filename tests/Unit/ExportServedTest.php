<?php
/**
 * Tests for refusing an export while the config directory is public.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Tests\Unit;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

/**
 * Covers the export refusal for a directory the web server hands out.
 */
final class ExportServedTest extends SyncTestCase {

	/**
	 * Moves the config directory inside the web root and makes the probe succeed or fail.
	 *
	 * @param bool $served Whether the probe is answered with the token.
	 * @return \AryanX\Axle\ConfigSync\Engine
	 */
	private function engine_in_web_root( bool $served ) {
		$this->remove( $this->dir );
		$this->dir = WP_CONTENT_DIR . '/acs-served-' . uniqid();
		mkdir( $this->dir, 0777, true );

		Functions\when( 'wp_generate_password' )->justReturn( 'token123' );
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'wp_remote_get' )->justReturn( array( 'body' => $served ? 'token123' : 'nope' ) );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( $served ? 200 : 403 );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( $served ? 'token123' : 'nope' );

		$memory        = new MemoryProvider();
		$memory->store = array( 'title' => 'My site' );

		return $this->engine( $memory );
	}

	public function test_an_export_is_refused_when_the_web_server_hands_out_the_directory(): void {
		$engine = $this->engine_in_web_root( true );

		$result = $engine->export();

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'axle_config_sync_served', $result->get_error_code() );
		$this->assertFileDoesNotExist( $this->dir . '/memory/title.json' );
		$this->remove( $this->dir );
	}

	public function test_an_export_goes_ahead_when_the_directory_is_protected(): void {
		$engine = $this->engine_in_web_root( false );

		$result = $engine->export();

		$this->assertIsArray( $result );
		$this->assertFileExists( $this->dir . '/memory/title.json' );
		$this->remove( $this->dir );
	}

	public function test_the_filter_turns_the_refusal_off(): void {
		$engine = $this->engine_in_web_root( true );
		Filters\expectApplied( 'axle_config_sync_refuse_when_served' )->once()->with( true )->andReturn( false );

		$this->assertIsArray( $engine->export() );
		$this->remove( $this->dir );
	}
}
