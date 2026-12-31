<?php
/**
 * Tests for the drift pull request.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Tests\Unit;

use AryanX\Axle\ConfigSync\Drift;
use AryanX\Axle\ConfigSync\Engine;
use AryanX\Axle\ConfigSync\PullRequest;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;

/**
 * Covers PullRequest.
 */
final class PullRequestTest extends SyncTestCase {

	/**
	 * The provider.
	 *
	 * @var MemoryProvider
	 */
	private MemoryProvider $memory;

	/**
	 * The engine.
	 *
	 * @var Engine
	 */
	private Engine $engine;

	/**
	 * Calls made to GitHub: method, url, decoded body, token header.
	 *
	 * @var array[]
	 */
	private array $calls = array();

	/**
	 * What the file on the base branch holds, or null when it is missing.
	 *
	 * @var string|null
	 */
	private ?string $remote = null;

	protected function setUp(): void {
		parent::setUp();

		putenv( 'AXLE_CONFIG_SYNC_GITHUB_TOKEN=ghp_testtoken' );
		putenv( 'AXLE_CONFIG_SYNC_GITHUB_REPO=acme/site-config' );
		putenv( 'AXLE_CONFIG_SYNC_GITHUB_PATH=config' );

		$this->memory        = new MemoryProvider();
		$this->memory->store = array( 'title' => 'My site' );
		$this->engine        = $this->engine( $this->memory );
		$this->engine->export();
		$this->memory->store['title'] = 'Edited live';
		$this->engine->flush();

		Functions\when( 'get_userdata' )->justReturn( false );
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_generate_password' )->justReturn( 'ab12' );
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'is_wp_error' )->alias(
			static function ( $thing ) {
				return $thing instanceof \WP_Error;
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias(
			static function ( $response ) {
				return $response['code'];
			}
		);
		Functions\when( 'wp_remote_retrieve_body' )->alias(
			static function ( $response ) {
				return $response['body'];
			}
		);
		$this->calls  = array();
		$this->remote = null;
		Functions\when( 'wp_remote_request' )->alias( array( $this, 'github' ) );
	}

	protected function tearDown(): void {
		putenv( 'AXLE_CONFIG_SYNC_GITHUB_TOKEN' );
		putenv( 'AXLE_CONFIG_SYNC_GITHUB_REPO' );
		putenv( 'AXLE_CONFIG_SYNC_GITHUB_PATH' );
		parent::tearDown();
	}

	/**
	 * A fake GitHub.
	 *
	 * @param string $url  URL.
	 * @param array  $args Request arguments.
	 * @return array
	 */
	public function github( string $url, array $args ): array {
		$this->calls[] = array(
			'method' => $args['method'],
			'url'    => $url,
			'body'   => isset( $args['body'] ) ? json_decode( $args['body'], true ) : null,
			'auth'   => $args['headers']['Authorization'],
		);
		$route         = substr( $url, strlen( 'https://api.github.com/repos/acme/site-config/' ) );

		if ( 'git/ref/heads/main' === $route ) {
			return $this->reply( 200, array( 'object' => array( 'sha' => 'base123' ) ) );
		}
		if ( 0 === strpos( $route, 'contents/config/memory/title.json?ref=main' ) ) {
			return null === $this->remote ? $this->reply( 404, array( 'message' => 'Not Found' ) ) : $this->reply(
				200,
				array(
					'sha'     => 'file456',
					'content' => base64_encode( $this->remote ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Test double of GitHub.
				)
			);
		}
		if ( 'git/refs' === $route ) {
			return $this->reply( 201, array() );
		}
		if ( 0 === strpos( $route, 'contents/config/memory/title.json' ) ) {
			return $this->reply( 201, array() );
		}
		if ( 'pulls' === $route ) {
			return $this->reply(
				201,
				array(
					'html_url' => 'https://github.com/acme/site-config/pull/9',
					'number'   => 9,
				)
			);
		}

		return $this->reply( 500, array( 'message' => 'unexpected ' . $route ) );
	}

	/**
	 * A response.
	 *
	 * @param int   $code Status.
	 * @param array $body Body.
	 * @return array
	 */
	private function reply( int $code, array $body ): array {
		return array(
			'code' => $code,
			'body' => json_encode( $body ),
		);
	}

	private function pull_request(): PullRequest {
		return new PullRequest( $this->engine, new Drift( $this->engine ) );
	}

	public function test_nothing_is_offered_without_a_token(): void {
		putenv( 'AXLE_CONFIG_SYNC_GITHUB_TOKEN' );

		$this->assertFalse( PullRequest::configured() );
		$this->assertWPError( $this->pull_request()->open() );
		$this->assertSame( array(), $this->calls );
	}

	public function test_a_repository_that_is_not_owner_slash_name_is_not_configured(): void {
		putenv( 'AXLE_CONFIG_SYNC_GITHUB_REPO=../evil' );

		$this->assertFalse( PullRequest::configured() );
	}

	public function test_it_makes_a_branch_commits_the_file_and_opens_the_pull_request(): void {
		$seen = array();
		Actions\expectDone( 'axle_config_sync_pull_request_opened' )->once()->whenHappen(
			static function ( $result ) use ( &$seen ) {
				$seen = $result;
			}
		);

		$result = $this->pull_request()->open();

		$this->assertSame( 'https://github.com/acme/site-config/pull/9', $result['url'] );
		$this->assertSame( array( 'config/memory/title.json' ), $result['files'] );
		$this->assertSame( 9, $seen['number'] );

		$methods = array_map(
			static function ( array $call ): string {
				return $call['method'] . ' ' . substr( $call['url'], strlen( 'https://api.github.com/repos/acme/site-config/' ) );
			},
			$this->calls
		);
		$this->assertSame( 'GET git/ref/heads/main', $methods[0] );
		$this->assertContains( 'POST git/refs', $methods );
		$this->assertContains( 'PUT contents/config/memory/title.json', $methods );
		$this->assertSame( 'POST pulls', end( $methods ) );

		$put = $this->calls[ array_search( 'PUT contents/config/memory/title.json', $methods, true ) ];
		$this->assertStringContainsString( 'Edited live', base64_decode( $put['body']['content'] ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Reading the test double.
		$this->assertSame( 'axle-config-sync/drift-' . gmdate( 'Ymd' ), substr( $put['body']['branch'], 0, 31 ) );
		$this->assertArrayNotHasKey( 'sha', $put['body'], 'A file that is new has no sha.' );
	}

	public function test_an_item_that_did_not_drift_is_refused_and_nothing_is_sent(): void {
		$this->memory->store['other'] = 'Not drifted';

		$result = $this->pull_request()->open( array( 'memory/other' ) );

		$this->assertWPError( $result );
		$this->assertSame( array(), $this->calls );
	}

	public function test_an_existing_file_is_updated_with_its_sha(): void {
		$this->remote = '{"old":true}';

		$this->pull_request()->open();

		$puts = array_values(
			array_filter(
				$this->calls,
				static function ( array $call ): bool {
					return 'PUT' === $call['method'];
				}
			)
		);
		$this->assertSame( 'file456', $puts[0]['body']['sha'] );
	}

	public function test_a_file_the_repository_already_has_makes_no_pull_request(): void {
		$compose      = $this->engine->compose_file( 'memory/title', 'Edited live' );
		$this->remote = $compose['json'];

		$result = $this->pull_request()->open();

		$this->assertWPError( $result );
		foreach ( $this->calls as $call ) {
			$this->assertSame( 'GET', $call['method'] );
		}
	}

	public function test_a_github_error_is_reported_and_never_shows_the_token(): void {
		Functions\when( 'wp_remote_request' )->alias(
			function ( string $url, array $args ): array {
				$this->calls[] = $args;
				return $this->reply( 401, array( 'message' => 'Bad credentials' ) );
			}
		);

		$result = $this->pull_request()->open();

		$this->assertWPError( $result );
		$this->assertStringContainsString( 'Bad credentials', $result->get_error_message() );
		$this->assertStringNotContainsString( 'ghp_testtoken', $result->get_error_message() );
	}

	/**
	 * Asserts a WP_Error.
	 *
	 * @param mixed $thing Value.
	 */
	private function assertWPError( $thing ): void {
		$this->assertInstanceOf( \WP_Error::class, $thing );
	}

	public function test_on_multisite_each_site_writes_to_its_own_folder_of_the_repository(): void {
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'get_current_blog_id' )->justReturn( 3 );

		$this->pull_request()->open();

		$urls = array_column( $this->calls, 'url' );
		$this->assertContains( 'https://api.github.com/repos/acme/site-config/contents/config/sites/3/memory/title.json?ref=main', $urls );
	}

	public function test_a_filter_that_empties_the_site_folder_is_respected_for_the_repository_too(): void {
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'get_current_blog_id' )->justReturn( 3 );
		\Brain\Monkey\Filters\expectApplied( 'axle_config_sync_site_directory' )->atLeast()->once()->andReturn( '' );

		$this->pull_request()->open();

		$urls = array_column( $this->calls, 'url' );
		$this->assertContains( 'https://api.github.com/repos/acme/site-config/contents/config/memory/title.json?ref=main', $urls );
	}
}
