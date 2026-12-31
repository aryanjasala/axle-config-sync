<?php
/**
 * Tests for who the lock talks to: REST, the override route, notices and the Customizer.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Tests\Unit;

use AryanX\Axle\ConfigSync\Lock;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

defined( 'AryanX\Axle\ConfigSync\PLUGIN_FILE' ) || define( 'AryanX\Axle\ConfigSync\PLUGIN_FILE', '/tmp/axle-config-sync.php' );
defined( 'AryanX\Axle\ConfigSync\VERSION' ) || define( 'AryanX\Axle\ConfigSync\VERSION', '0.0.0' );

/**
 * A settings request, with the parts the lock reads.
 */
final class SettingsRequest extends \WP_REST_Request {

	/**
	 * Body parameters.
	 *
	 * @var array
	 */
	private array $body;

	public function __construct( array $body ) {
		parent::__construct( $body );
		$this->body = $body;
	}

	public function get_route() {
		return '/wp/v2/settings';
	}

	public function get_method() {
		return 'POST';
	}

	public function get_json_params() {
		return $this->body;
	}

	public function get_body_params() {
		return $this->body;
	}
}

/**
 * Covers the parts of Lock that decide who sees what.
 */
final class LockAccessTest extends SyncTestCase {

	/**
	 * Capabilities the signed-in person has.
	 *
	 * @var string[]
	 */
	private array $has = array( 'manage_options' );

	/**
	 * Actions seen.
	 *
	 * @var array<string, array[]>
	 */
	private array $seen = array();

	/**
	 * Flash transients set.
	 *
	 * @var array<string, mixed>
	 */
	private array $transients = array();

	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['pagenow'] = 'index.php';
		unset( $_GET['settings-updated'] );

		Functions\when( 'wp_installing' )->justReturn( false );
		Functions\when( 'wp_parse_args' )->alias(
			static function ( $args, $defaults = array() ) {
				return array_merge( $defaults, $args );
			}
		);
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		Functions\when( 'wp_add_inline_script' )->justReturn( true );
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_userdata' )->justReturn( false );
		Functions\when( 'wp_date' )->justReturn( '14:30' );
		Functions\when( 'maybe_serialize' )->alias(
			static function ( $data ) {
				return is_array( $data ) || is_object( $data ) ? serialize( $data ) : $data; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Test stand-in for core's maybe_serialize().
			}
		);
		Functions\when( 'current_user_can' )->alias(
			function ( $cap ) {
				return in_array( $cap, $this->has, true );
			}
		);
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

		$this->seen       = array();
		$this->transients = array();
		foreach ( array( 'axle_config_sync_lock_refused', 'axle_config_sync_lock_override_granted' ) as $action ) {
			Actions\expectDone( $action )->zeroOrMoreTimes()->whenHappen(
				function ( ...$args ) use ( $action ) {
					$this->seen[ $action ][] = $args;
				}
			);
		}
	}

	protected function tearDown(): void {
		unset( $_GET['settings-updated'], $GLOBALS['axle_test_registered_settings'] );
		$flag = new \ReflectionProperty( Lock::class, 'rest_settings' );
		$flag->setAccessible( true );
		$flag->setValue( null, false );
		parent::tearDown();
	}

	/**
	 * A lock over a config directory with a file for blogname.
	 *
	 * @return Lock
	 */
	private function lock(): Lock {
		$this->put(
			'options/blogname.json',
			array(
				'schema' => 1,
				'value'  => 'From git',
			)
		);
		$provider               = new MemoryProvider();
		$provider->providerName = 'options';

		return new Lock( $this->engine( $provider ) );
	}

	/**
	 * Sets what get_registered_settings() returns and what blogname is now.
	 */
	private function rest_settings(): void {
		$GLOBALS['axle_test_registered_settings'] = array(
			'blogname' => array( 'show_in_rest' => array( 'name' => 'title' ) ),
		);
		$this->options['blogname'] = 'Live name';
	}

	public function test_a_person_without_manage_options_gets_core_to_answer_the_settings_route(): void {
		$this->rest_settings();
		$this->has = array();
		$lock      = $this->lock();

		$wrong = $lock->guard_rest( null, null, new SettingsRequest( array( 'title' => 'a guess' ) ) );
		$right = $lock->guard_rest( null, null, new SettingsRequest( array( 'title' => 'Live name' ) ) );

		$this->assertNull( $wrong, 'The result is untouched, so core answers 403.' );
		$this->assertNull( $right );
		$this->assertArrayNotHasKey( 'axle_config_sync_lock_refused', $this->seen );
	}

	public function test_the_wall_script_loads_only_on_the_settings_screens_for_people_who_manage_options(): void {
		$loaded = array();
		Functions\when( 'plugins_url' )->returnArg();
		Functions\when( 'wp_enqueue_style' )->justReturn( true );
		Functions\when( 'wp_localize_script' )->justReturn( true );
		Functions\when( 'admin_url' )->returnArg();
		Functions\when( 'wp_create_nonce' )->justReturn( 'n' );
		Functions\when( 'wp_enqueue_script' )->alias(
			static function ( $handle ) use ( &$loaded ) {
				if ( false !== strpos( $handle, '-wall' ) ) {
					$loaded[] = $handle;
				}
			}
		);
		$lock = $this->lock();

		$lock->enqueue_admin( 'index.php' );
		$lock->enqueue_admin( 'profile.php' );
		$lock->enqueue_admin( 'edit.php' );
		$this->assertSame( array(), $loaded, 'Not on the dashboard, the profile or the post list.' );

		$this->has = array();
		$lock->enqueue_admin( 'options-general.php' );
		$lock->enqueue_wall();
		$this->assertSame( array(), $loaded, 'Not for a person who cannot change settings.' );

		$this->has = array( 'manage_options' );
		$lock->enqueue_admin( 'options-general.php' );
		$this->assertNotEmpty( $loaded );
	}

	public function test_the_wall_loads_on_a_plugin_screen_only_when_a_script_there_uses_the_rest_api(): void {
		$loaded = array();
		Functions\when( 'plugins_url' )->returnArg();
		Functions\when( 'wp_enqueue_style' )->justReturn( true );
		Functions\when( 'wp_localize_script' )->justReturn( true );
		Functions\when( 'admin_url' )->returnArg();
		Functions\when( 'wp_create_nonce' )->justReturn( 'n' );
		Functions\when( 'wp_enqueue_script' )->alias(
			static function ( $handle ) use ( &$loaded ) {
				if ( false !== strpos( $handle, '-wall' ) ) {
					$loaded[] = $handle;
				}
			}
		);
		$scripts             = new \stdClass();
		$scripts->queue      = array( 'jquery' );
		$scripts->registered = array(
			'jquery'      => (object) array( 'deps' => array() ),
			'acme-page'   => (object) array( 'deps' => array( 'acme-lib' ) ),
			'acme-lib'    => (object) array( 'deps' => array( 'wp-api-fetch' ) ),
			'wp-api-fetch' => (object) array( 'deps' => array() ),
		);
		Functions\when( 'wp_scripts' )->justReturn( $scripts );
		$lock = $this->lock();

		$lock->enqueue_wall_for_fetch( 'index.php' );
		$this->assertSame( array(), $loaded, 'A screen with no REST script loads nothing.' );

		$scripts->queue                         = array( 'wp-commands', 'wp-core-commands' );
		$scripts->registered['wp-commands']      = (object) array( 'deps' => array( 'wp-core-commands' ) );
		$scripts->registered['wp-core-commands'] = (object) array( 'deps' => array( 'wp-core-data' ) );
		$scripts->registered['wp-core-data']     = (object) array( 'deps' => array( 'wp-api-fetch' ) );
		$lock->enqueue_wall_for_fetch( 'index.php' );
		$this->assertSame( array(), $loaded, 'The core command palette is no reason to load the wall.' );

		$scripts->queue = array( 'acme-page' );
		$lock->enqueue_wall_for_fetch( 'toplevel_page_acme' );
		$this->assertCount( 1, $loaded, 'A script that depends on wp-api-fetch brings the wall.' );

		$loaded = array();
		$lock->enqueue_wall_for_fetch( 'options-general.php' );
		$this->assertSame( array(), $loaded, 'The settings screens have their own call.' );
	}

	public function test_the_fetch_check_runs_late_on_every_admin_screen(): void {
		Functions\when( 'add_filter' )->justReturn( true );
		Functions\when( 'add_action' )->alias(
			function ( $hook, $callback, $priority = 10 ) {
				$this->seen['added'][] = array( $hook, $callback[1] ?? '', $priority );
				return true;
			}
		);
		$this->lock()->register();

		$this->assertContains( array( 'admin_enqueue_scripts', 'enqueue_wall_for_fetch', 999 ), $this->seen['added'] );
	}

	public function test_the_lock_status_names_only_the_options_the_person_may_see(): void {
		Filters\expectApplied( 'axle_config_sync_item_capabilities' )->zeroOrMoreTimes()->andReturnUsing(
			static function ( $caps, $id ) {
				return 'options/blogname' === $id ? array_merge( (array) $caps, array( 'extra_cap' ) ) : $caps;
			}
		);
		$lock                                       = $this->lock();
		$this->options[ Lock::OVERRIDES ]           = array(
			'blogname' => array(
				'until' => time() + 600,
				'user'  => 1,
				'at'    => time(),
			),
		);
		$this->options[ Lock::RELEASED ]            = array(
			'options/blogname' => array(
				'user' => 1,
				'at'   => time(),
			),
		);

		$status = $lock->status();
		$this->assertSame( array(), $status['managed'] );
		$this->assertSame( array(), $status['released'] );
		$this->assertSame( array(), $status['overrides'] );
		$this->assertSame( 3, $status['hidden'] );

		$this->has[] = 'extra_cap';
		$status       = $lock->status();
		$this->assertSame( array( 'blogname' ), $status['managed'] );
		$this->assertSame( array( 'options/blogname' ), $status['released'] );
		$this->assertCount( 1, $status['overrides'] );
		$this->assertSame( 0, $status['hidden'] );
	}

	public function test_a_person_with_manage_options_still_gets_the_managed_answer(): void {
		$this->rest_settings();
		$lock = $this->lock();

		$result = $lock->guard_rest( null, null, new SettingsRequest( array( 'title' => 'Changed' ) ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'axle_config_sync_managed', $result->get_error_code() );
		$this->assertSame( 'blogname', $this->seen['axle_config_sync_lock_refused'][0][0] );
	}

	public function test_the_override_route_checks_the_options_own_capability(): void {
		$routes = array();
		Functions\when( 'register_rest_route' )->alias(
			static function ( $namespace, $route, $args ) use ( &$routes ) {
				$routes[ $route ] = $args;
			}
		);
		$this->lock()->routes();
		$callback = $routes[ Lock::ROUTE ]['permission_callback'];

		$this->has = array();
		$this->assertFalse( $callback( new \WP_REST_Request( array( 'option' => 'blogname' ) ) ) );

		$this->has = array( 'manage_options' );
		$this->assertTrue( $callback( new \WP_REST_Request( array( 'option' => 'blogname' ) ) ) );
	}

	public function test_granting_through_rest_stores_no_notice(): void {
		$lock = $this->lock();

		$this->assertIsInt( $lock->grant( 'blogname' ) );
		$this->assertSame( array(), $this->transients );
	}

	/**
	 * Prints the notices.
	 *
	 * @param Lock $lock The lock.
	 * @return string
	 */
	private function notices( Lock $lock ): string {
		ob_start();
		$lock->notices();

		return (string) ob_get_clean();
	}

	public function test_the_notice_waits_for_a_settings_screen_and_can_be_dismissed(): void {
		$lock       = $this->lock();
		$this->has  = array();
		$flash_key  = Lock::FLASH . '1';
		$this->transients[ $flash_key ] = array( 'refused' => array( 'blogname' => 0 ) );

		$this->assertSame( '', $this->notices( $lock ), 'Nothing on the Dashboard.' );
		$this->assertArrayHasKey( $flash_key, $this->transients, 'It waits for the next settings screen.' );

		$GLOBALS['pagenow'] = 'options-general.php';
		$html               = $this->notices( $lock );

		$this->assertStringContainsString( 'notice-error is-dismissible', $html );
		$this->assertStringContainsString( 'blogname', $html );
		$this->assertArrayNotHasKey( $flash_key, $this->transients );
	}

	public function test_a_screen_the_settings_save_came_back_to_shows_the_notice(): void {
		$lock                           = $this->lock();
		$this->has                      = array();
		$GLOBALS['pagenow']             = 'options-general.php';
		$GLOBALS['pagenow']             = 'admin.php';
		$_GET['settings-updated']       = 'true';
		$this->transients[ Lock::FLASH . '1' ] = array( 'refused' => array( 'blogname' => 0 ) );

		$this->assertStringContainsString( 'axle-lock-notice', $this->notices( $lock ) );
	}

	public function test_the_released_notice_comes_from_the_form_handler_not_from_grant(): void {
		$lock                           = $this->lock();
		$GLOBALS['pagenow']             = 'options-general.php';
		$this->transients[ Lock::FLASH . '1' ] = array( 'granted' => array( 'blogname' => time() + 600 ) );

		$this->assertStringContainsString( 'notice-warning is-dismissible', $this->notices( $lock ) );
	}

	/**
	 * Runs enqueue_customizer() and returns what it handed to the script.
	 *
	 * @param array $settings Customizer settings, as objects.
	 * @return array
	 */
	private function customizer( array $settings ): array {
		$GLOBALS['wp_customize'] = new class( $settings ) {
			/** @var array */
			private $settings;

			public function __construct( array $settings ) {
				$this->settings = $settings;
			}

			public function settings() {
				return $this->settings;
			}
		};
		$sent                    = array();
		Functions\when( 'plugins_url' )->justReturn( 'https://example.test/lock' );
		Functions\when( 'wp_enqueue_style' )->justReturn( null );
		Functions\when( 'wp_enqueue_script' )->justReturn( null );
		Functions\when( 'wp_create_nonce' )->justReturn( 'nonce' );
		Functions\when( 'admin_url' )->justReturn( 'https://example.test/wp-admin/admin-post.php' );
		Functions\when( 'wp_localize_script' )->alias(
			static function ( $handle, $name, $data ) use ( &$sent ) {
				$sent = $data;
			}
		);

		$lock = $this->lock();
		$this->put(
			'options/blogdescription.json',
			array(
				'schema' => 1,
				'value'  => 'From git',
			)
		);
		$lock->enqueue_customizer();
		unset( $GLOBALS['wp_customize'] );

		return $sent;
	}

	/**
	 * A Customizer setting.
	 *
	 * @param string $base     Option name.
	 * @param bool   $editable Whether the person may edit it.
	 * @param string $type     Setting type.
	 * @return object
	 */
	private static function setting( string $base, bool $editable, string $type = 'option' ): object {
		return new class( $base, $editable, $type ) {
			/** @var string */
			public $type;
			/** @var string */
			private $base;
			/** @var bool */
			private $editable;

			public function __construct( string $base, bool $editable, string $type ) {
				$this->base     = $base;
				$this->editable = $editable;
				$this->type     = $type;
			}

			public function check_capabilities() {
				return $this->editable;
			}

			public function id_data() {
				return array( 'base' => $this->base );
			}
		};
	}

	public function test_the_customizer_gets_only_the_names_the_person_can_edit(): void {
		$sent = $this->customizer(
			array(
				self::setting( 'blogname', true ),
				self::setting( 'blogdescription', false ),
				self::setting( 'something_else', true, 'theme_mod' ),
			)
		);

		$this->assertSame( array( 'blogname' ), $sent['managed'] );
		$this->assertSame( array( 'blogname' ), array_keys( $sent['can'] ) );
	}

	public function test_the_customizer_gets_nothing_when_the_person_can_edit_no_option(): void {
		$this->assertSame( array(), $this->customizer( array( self::setting( 'blogname', false ) ) ) );
	}
}
