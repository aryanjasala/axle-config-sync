<?php
/**
 * Tests for the page check around an apply.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Tests\Unit;

use AryanX\Axle\ConfigSync\Verifier;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

/**
 * Covers Verifier.
 */
final class VerifierTest extends TestCase {

	/**
	 * Answers per path, in order.
	 *
	 * @var array<string, array[]>
	 */
	private array $answers = array();

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'home_url' )->alias(
			static function ( $path = '' ) {
				return 'https://example.test' . $path;
			}
		);
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'add_query_arg' )->alias(
			static function ( $key, $value, $url ) {
				return $url . '?' . $key . '=' . $value;
			}
		);
		Functions\when( 'is_wp_error' )->alias(
			static function ( $thing ) {
				return $thing instanceof \WP_Error;
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias(
			static function ( $response ) {
				return $response['code'] ?? 0;
			}
		);
		Functions\when( 'wp_remote_retrieve_body' )->alias(
			static function ( $response ) {
				return $response['body'] ?? '';
			}
		);
		Functions\when( 'wp_remote_get' )->alias(
			function ( $url ) {
				$path = (string) strtok( substr( $url, strlen( 'https://example.test' ) ), '?' );
				return array_shift( $this->answers[ $path ] );
			}
		);

		$this->answers = array();
	}

	/**
	 * Saves settings with the given pages.
	 *
	 * @param string $lines One path per line.
	 * @param bool   $undo  Auto undo.
	 */
	private function enable( string $lines, bool $undo = true ): void {
		Verifier::save( true, $lines, $undo );
	}

	public function test_pages_on_another_host_are_dropped(): void {
		$urls = Verifier::clean_urls( array( '/', 'https://example.test/shop/', 'https://evil.test/x', '//evil.test/y', 'checkout', '/a b' ) );

		$this->assertSame( array( '/', '/shop/' ), $urls );
	}

	public function test_at_most_twenty_pages_are_kept(): void {
		$lines = array();
		for ( $i = 0; $i < 30; $i++ ) {
			$lines[] = '/p' . $i;
		}

		$this->assertCount( 20, Verifier::clean_urls( $lines ) );
	}

	public function test_nothing_is_loaded_while_the_check_is_off(): void {
		Functions\expect( 'wp_remote_get' )->never();

		$this->assertNull( ( new Verifier() )->baseline() );
	}

	public function test_a_page_that_worked_and_breaks_is_a_failure(): void {
		$this->enable( "/\n/checkout/" );
		$this->answers = array(
			'/'          => array( array( 'code' => 200 ), array( 'code' => 200 ) ),
			'/checkout/' => array( array( 'code' => 200 ), array( 'code' => 500 ) ),
		);

		$verifier = new Verifier();
		$check    = $verifier->verify( (array) $verifier->baseline(), 7 );

		$this->assertSame( 'failed', $check['status'] );
		$this->assertSame( array( '/checkout/' ), $check['failed'] );
		$this->assertStringContainsString( '/checkout/', Verifier::message( $check ) );
	}

	public function test_a_page_that_was_already_broken_is_left_out(): void {
		$this->enable( '/old/' );
		$this->answers = array( '/old/' => array( array( 'code' => 404 ), array( 'code' => 404 ) ) );

		$verifier = new Verifier();
		$check    = $verifier->verify( (array) $verifier->baseline(), 7 );

		$this->assertSame( 'ok', $check['status'] );
		$this->assertSame( 'was_broken', $check['pages'][0]['verdict'] );
	}

	public function test_a_critical_error_screen_with_status_200_is_broken(): void {
		$this->enable( '/' );
		$this->answers = array(
			'/' => array(
				array( 'code' => 200, 'body' => '<p>Hello</p>' ),
				array( 'code' => 200, 'body' => '<p>There has been a critical error on this website.</p>' ),
			),
		);

		$verifier = new Verifier();
		$check    = $verifier->verify( (array) $verifier->baseline(), 1 );

		$this->assertSame( 'failed', $check['status'] );
	}

	public function test_a_timeout_is_slow_and_never_a_failure(): void {
		$this->enable( '/' );
		$this->answers = array( '/' => array( array( 'code' => 200 ), new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) ) );

		$verifier = new Verifier();
		$check    = $verifier->verify( (array) $verifier->baseline(), 1 );

		$this->assertSame( 'slow', $check['status'] );
		$this->assertSame( array(), $check['failed'] );
	}

	public function test_the_result_filter_can_add_a_failure(): void {
		$this->enable( '/' );
		$this->answers = array( '/' => array( array( 'code' => 200 ), array( 'code' => 200 ) ) );
		Filters\expectApplied( 'axle_config_sync_check_result' )->once()->andReturnUsing(
			static function ( $check ) {
				$check['status'] = 'failed';
				$check['failed'] = array( '/smoke/' );
				return $check;
			}
		);

		$verifier = new Verifier();
		$check    = $verifier->verify( (array) $verifier->baseline(), 1 );

		$this->assertSame( 'failed', $check['status'] );
	}

	public function test_auto_undo_is_on_unless_saved_off(): void {
		$this->assertTrue( Verifier::settings()['auto_undo'] );

		$this->enable( '/', false );

		$this->assertFalse( Verifier::settings()['auto_undo'] );
	}

	public function test_the_page_request_asks_core_whether_to_check_the_certificate(): void {
		$this->enable( '/' );
		$seen = array();
		Functions\when( 'wp_remote_get' )->alias(
			static function ( $url, $args ) use ( &$seen ) {
				$seen = $args;
				return array( 'code' => 200 );
			}
		);
		Filters\expectApplied( 'https_local_ssl_verify' )->atLeast()->once()->with( false )->andReturn( true );

		( new Verifier() )->baseline();

		$this->assertTrue( $seen['sslverify'] );
		$this->assertSame( 3, $seen['redirection'] );
	}
}
