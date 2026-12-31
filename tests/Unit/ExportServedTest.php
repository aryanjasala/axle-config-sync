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

	/**
	 * Makes the probe fail to get an answer on a server named by the test.
	 *
	 * @param string $software SERVER_SOFTWARE.
	 * @param int    $code     Status of the answer, or 0 for no answer at all.
	 * @return \AryanX\Axle\ConfigSync\Engine
	 */
	private function engine_with_unclear_probe( string $software, int $code ) {
		$engine = $this->engine_in_web_root( false );
		$_SERVER['SERVER_SOFTWARE'] = $software;
		Functions\when( 'wp_unslash' )->returnArg();
		if ( 0 === $code ) {
			Functions\when( 'wp_remote_get' )->justReturn( new \WP_Error( 'http_request_failed', 'cURL error 7' ) );
		} else {
			Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( $code );
		}

		return $engine;
	}

	protected function tearDown(): void {
		unset( $_SERVER['SERVER_SOFTWARE'] );
		parent::tearDown();
	}

	public function test_an_export_is_refused_on_nginx_when_the_check_did_not_get_through(): void {
		foreach ( array( 0, 301, 500, 503 ) as $code ) {
			$engine = $this->engine_with_unclear_probe( 'nginx/1.27', $code );

			$result = $engine->export();

			$this->assertInstanceOf( \WP_Error::class, $result, (string) $code );
			$this->assertSame( 'axle_config_sync_served', $result->get_error_code() );
			$this->assertStringContainsString( 'ignores the .htaccess', $result->get_error_message() );
			$this->assertFileDoesNotExist( $this->dir . '/memory/title.json' );
			$this->remove( $this->dir );
		}
	}

	public function test_an_unclear_check_does_not_refuse_on_apache(): void {
		$engine = $this->engine_with_unclear_probe( 'Apache/2.4.62', 0 );

		$this->assertIsArray( $engine->export() );
		$this->assertFileExists( $this->dir . '/memory/title.json' );
		$this->remove( $this->dir );
	}

	public function test_the_filter_lets_an_unconfirmed_nginx_export_through(): void {
		$engine = $this->engine_with_unclear_probe( 'nginx/1.27', 0 );
		Filters\expectApplied( 'axle_config_sync_refuse_when_served' )->once()->with( true )->andReturn( false );

		$this->assertIsArray( $engine->export() );
		$this->remove( $this->dir );
	}

	public function test_a_cached_unknown_answer_is_checked_again(): void {
		$engine = $this->engine_in_web_root( false );
		Functions\when( 'get_transient' )->justReturn( 'unknown' );

		$this->assertIsArray( $engine->export(), 'The fresh check says blocked, so the cached unknown does not stop the export.' );
		$this->remove( $this->dir );
	}

	public function test_a_cached_reachable_answer_is_checked_again(): void {
		$engine = $this->engine_in_web_root( false );
		Functions\when( 'get_transient' )->justReturn( 'reachable' );

		$this->assertIsArray( $engine->export() );
		$this->remove( $this->dir );
	}

	/**
	 * WP_CLI is defined for good, so this runs in its own process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_an_unconfirmed_check_only_warns_under_wp_cli(): void {
		require_once dirname( __DIR__ ) . '/Stubs/round8-wpcli.php';
		define( 'WP_CLI', true );
		$engine = $this->engine_with_unclear_probe( 'nginx/1.27', 0 );

		$this->assertIsArray( $engine->export() );
		$this->assertFileExists( $this->dir . '/memory/title.json' );
		$this->remove( $this->dir );
	}

	public function test_a_check_with_nothing_cached_sends_one_request(): void {
		$engine = $this->engine_with_unclear_probe( 'nginx/1.27', 0 );
		$asked  = 0;
		Functions\when( 'wp_remote_get' )->alias(
			static function () use ( &$asked ) {
				++$asked;
				return new \WP_Error( 'http_request_failed', 'cURL error 7' );
			}
		);

		$engine->export();

		$this->assertSame( 1, $asked );
		$this->remove( $this->dir );
	}

	public function test_saving_the_tracking_rules_waits_while_the_directory_is_public(): void {
		$engine = $this->engine_in_web_root( true );
		$rules  = $engine->rules();

		$this->assertFalse( $rules->save( array( 'options' => array( 'acme_*' ) ) ) );
		$this->assertTrue( $rules->withheld() );
		$this->assertFileDoesNotExist( $this->dir . '/config-sync.json' );
		$this->assertSame( array( 'acme_*' ), $rules->all()['options'], 'The rules stay in the option.' );
		$this->remove( $this->dir );
	}

	public function test_saving_the_tracking_rules_writes_the_file_when_the_directory_is_protected(): void {
		$engine = $this->engine_in_web_root( false );
		$rules  = $engine->rules();

		$this->assertTrue( $rules->save( array( 'options' => array( 'acme_*' ) ) ) );
		$this->assertFalse( $rules->withheld() );
		$this->assertFileExists( $this->dir . '/config-sync.json' );
		$this->remove( $this->dir );
	}
}
