<?php
/**
 * Tests for the capability each kind of item needs.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Tests\Unit;

use AryanX\Axle\ConfigSync\Abilities;
use AryanX\Axle\ConfigSync\Drift;
use AryanX\Axle\ConfigSync\Engine;
use AryanX\Axle\ConfigSync\Import\WpCfm;
use AryanX\Axle\ConfigSync\Providers\Menus;
use AryanX\Axle\ConfigSync\Providers\Navigation;
use AryanX\Axle\ConfigSync\Providers\Roles;
use AryanX\Axle\ConfigSync\Providers\ThemeMods;
use AryanX\Axle\ConfigSync\Providers\Widgets;
use AryanX\Axle\ConfigSync\Providers\WooShipping;
use AryanX\Axle\ConfigSync\Rest\Controller;
use AryanX\Axle\ConfigSync\Settings;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

require_once __DIR__ . '/FakeShippingStore.php';

/**
 * A provider that needs promote_users, as roles do.
 */
final class RestrictedProvider extends MemoryProvider {

	/**
	 * What an item needs.
	 *
	 * @var string[]
	 */
	public array $needs = array( 'promote_users' );

	public function capabilities( string $id ): array {
		return $this->needs;
	}
}

/**
 * Covers Engine::may(), Engine::known() and everything that asks them.
 */
final class PermissionsTest extends SyncTestCase {

	/**
	 * The provider, which needs promote_users.
	 *
	 * @var RestrictedProvider
	 */
	private RestrictedProvider $provider;

	/**
	 * The engine.
	 *
	 * @var Engine
	 */
	private Engine $engine;

	/**
	 * Capabilities the signed-in person has.
	 *
	 * @var string[]
	 */
	private array $has = array();

	protected function setUp(): void {
		parent::setUp();
		$this->provider        = new RestrictedProvider();
		$this->provider->store = array( 'editor' => 'Editor' );
		$this->engine          = $this->engine( $this->provider );
		$this->has             = array( 'manage_options', 'promote_users' );

		Functions\when( 'current_user_can' )->alias(
			function ( $cap ) {
				return in_array( $cap, $this->has, true );
			}
		);
	}

	/**
	 * Takes capabilities away from the person.
	 *
	 * @param string $cap Capability.
	 */
	private function lose( string $cap ): void {
		$this->has = array_values( array_diff( $this->has, array( $cap ) ) );
	}

	public function test_a_person_with_the_capability_sees_the_item(): void {
		$this->assertTrue( $this->engine->may( 'memory/editor' ) );
		$this->assertSame( 'memory/editor', $this->engine->row( 'memory/editor' )['id'] );
		$this->assertCount( 1, $this->engine->rows() );
	}

	public function test_a_person_without_the_capability_does_not_see_the_item(): void {
		$this->lose( 'promote_users' );

		$this->assertFalse( $this->engine->may( 'memory/editor' ) );
		$this->assertNull( $this->engine->row( 'memory/editor' ) );
		$this->assertSame( array(), $this->engine->rows() );
		$this->assertSame( array(), $this->engine->preview( array( 'memory/editor' ) ) );
	}

	public function test_nobody_signed_in_is_let_through(): void {
		$this->has = array();
		Functions\when( 'get_current_user_id' )->justReturn( 0 );

		$this->assertTrue( $this->engine->may( 'memory/editor' ) );
		$this->assertNotNull( $this->engine->row( 'memory/editor' ) );
	}

	public function test_an_unknown_provider_only_needs_the_plugin_capability(): void {
		$this->has = array();

		$this->assertTrue( $this->engine->may( 'nothing/here' ) );
	}

	public function test_each_built_in_provider_names_its_capability(): void {
		$this->assertSame( array( 'manage_options' ), ( new \AryanX\Axle\ConfigSync\Providers\Options( new \AryanX\Axle\ConfigSync\Rules( new \AryanX\Axle\ConfigSync\Directory() ) ) )->capabilities( 'options/blogname' ) );
		$this->assertSame( array( 'edit_theme_options' ), ( new ThemeMods() )->capabilities( 'theme-mods/x' ) );
		$this->assertSame( array( 'edit_theme_options' ), ( new Widgets() )->capabilities( 'widgets/x' ) );
		$this->assertSame( array( 'edit_theme_options' ), ( new Menus() )->capabilities( 'menus/x' ) );
		$this->assertSame( array( 'edit_theme_options' ), ( new Navigation() )->capabilities( 'navigation/x' ) );
		$this->assertSame( array( 'promote_users', 'edit_users' ), ( new Roles() )->capabilities( 'roles/x' ) );
		$this->assertSame( array( 'manage_woocommerce' ), ( new WooShipping( new FakeShippingStore(), new \AryanX\Axle\ConfigSync\Directory() ) )->capabilities( 'woo-shipping/x' ) );
	}

	public function test_roles_need_both_capabilities(): void {
		$this->provider->needs = array( 'promote_users', 'edit_users' );

		$this->assertFalse( $this->engine->may( 'memory/editor' ), 'edit_users is missing.' );
		$this->has[] = 'edit_users';
		$this->assertTrue( $this->engine->may( 'memory/editor' ) );
	}

	public function test_the_file_text_is_not_composed_for_a_person_without_the_capability(): void {
		$this->assertSame( '', $this->engine->compose_file( 'memory/editor', 'Editor' )['error'] );

		$this->lose( 'promote_users' );
		$result = $this->engine->compose_file( 'memory/editor', 'Editor' );

		$this->assertSame( '', $result['json'] );
		$this->assertNotSame( '', $result['error'] );
	}

	public function test_export_refuses_an_item_the_person_may_not_see(): void {
		$this->lose( 'promote_users' );

		$result = $this->engine->export( array( 'memory/editor' ) );

		$this->assertSame( array(), $result['written'] );
		$this->assertArrayHasKey( 'memory/editor', $result['refused'] );
		$this->assertFileDoesNotExist( $this->dir . '/memory/editor.json' );
	}

	public function test_apply_says_which_items_the_person_may_not_change(): void {
		$this->engine->export();
		$this->provider->store['editor'] = 'Changed live';
		$this->put(
			'memory/editor.json',
			array(
				'id'    => 'memory/editor',
				'value' => 'From git',
			)
		);
		$this->engine->flush();
		$this->lose( 'promote_users' );

		$result = $this->engine->apply( array( 'memory/editor' ) );

		$this->assertSame( array(), $result['applied'] );
		$this->assertArrayHasKey( 'memory/editor', $result['skipped'] );
		$this->assertSame( 'Changed live', $this->provider->store['editor'] );
	}

	public function test_undo_answers_403_before_it_writes_anything(): void {
		$this->put(
			'memory/editor.json',
			array(
				'id'    => 'memory/editor',
				'value' => 'From git',
			)
		);
		$applied = $this->engine->apply( array( 'memory/editor' ) );
		$this->assertSame( 'From git', $this->provider->store['editor'] );

		$this->lose( 'promote_users' );
		$result = $this->engine->undo( (int) $applied['changeset'] );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 403, $result->get_error_data()['status'] );
		$this->assertSame( 'From git', $this->provider->store['editor'] );
		$this->assertSame( 'applied', $this->engine->changesets()->get( (int) $applied['changeset'] )['status'] );
		$this->assertSame( array( 'editor' ), $this->provider->writes, 'Only the apply wrote.' );
	}

	public function test_undo_works_for_wp_cli_and_for_a_person_with_the_capability(): void {
		$this->put(
			'memory/editor.json',
			array(
				'id'    => 'memory/editor',
				'value' => 'From git',
			)
		);
		$applied = $this->engine->apply( array( 'memory/editor' ) );
		$this->assertIsArray( $this->engine->undo( (int) $applied['changeset'] ) );

		$again = $this->engine->apply( array( 'memory/editor' ) );
		$this->has = array();
		Functions\when( 'get_current_user_id' )->justReturn( 0 );

		$this->assertIsArray( $this->engine->undo( (int) $again['changeset'] ) );
	}

	public function test_a_limited_persons_drift_check_keeps_what_it_cannot_see(): void {
		$this->engine->export();
		$this->provider->store['editor'] = 'Edited live';
		$this->engine->flush();
		Functions\when( 'get_userdata' )->justReturn( false );
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		$drift = new Drift( $this->engine );

		$first = $drift->check( 'admin', false );
		$this->assertArrayHasKey( 'memory/editor', $first['new'] );

		$this->lose( 'promote_users' );
		$limited = $drift->check( 'admin', false );
		$this->assertSame( array(), $limited['items'] );
		$this->assertArrayHasKey( 'memory/editor', $drift->state()['items'], 'The stored entry stays.' );

		$this->has[] = 'promote_users';
		$later = $drift->check( 'cron', false );
		$this->assertSame( array(), $later['new'], 'Cron does not report it as new again.' );
	}

	public function test_the_navigation_provider_checks_each_post(): void {
		$post       = new \WP_Post(
			array(
				'ID'        => 41,
				'post_type' => 'wp_navigation',
				'post_name' => 'main',
			)
		);
		$navigation = new Navigation();
		Functions\when( 'wp_slash' )->returnArg();
		Functions\when( 'wp_delete_post' )->alias(
			static function () {
				throw new \LogicException( 'Deleted.' );
			}
		);
		Functions\when( 'wp_update_post' )->alias(
			static function () {
				throw new \LogicException( 'Updated.' );
			}
		);
		Functions\when( 'wp_insert_post' )->alias(
			static function () {
				throw new \LogicException( 'Inserted.' );
			}
		);
		Functions\when( 'get_post_type_object' )->justReturn( (object) array( 'cap' => (object) array( 'create_posts' => 'edit_theme_options' ) ) );
		$this->has = array();

		foreach ( array( 'delete' => null, 'update' => array( 'title' => 'T' ) ) as $kind => $value ) {
			\WP_Query::$queue = array( array( 'posts' => array( $post ) ) );
			try {
				$navigation->write( 'navigation/main', $value );
				$this->fail( 'A person without the capability changed the post (' . $kind . ').' );
			} catch ( \RuntimeException $e ) {
				$this->assertStringContainsString( 'not allowed', $e->getMessage() );
			}
		}

		\WP_Query::$queue = array( array( 'posts' => array() ) );
		try {
			$navigation->write( 'navigation/new', array( 'title' => 'T' ) );
			$this->fail( 'A person without the capability created a post.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'not allowed', $e->getMessage() );
		}
	}

	public function test_the_navigation_provider_lets_a_person_with_the_capability_through(): void {
		$post = new \WP_Post(
			array(
				'ID'        => 41,
				'post_type' => 'wp_navigation',
				'post_name' => 'main',
			)
		);
		Functions\when( 'wp_slash' )->returnArg();
		Functions\when( 'wp_update_post' )->justReturn( 41 );
		$this->has = array( 'edit_post' );
		Functions\when( 'current_user_can' )->alias(
			function ( $cap, $id = 0 ) {
				return 'edit_post' === $cap && 41 === $id;
			}
		);
		\WP_Query::$queue = array( array( 'posts' => array( $post ) ) );

		( new Navigation() )->write( 'navigation/main', array( 'title' => 'T' ) );

		$this->addToAssertionCount( 1 );
	}

	public function test_the_menus_provider_needs_edit_theme_options(): void {
		$this->lose( 'edit_theme_options' );

		$this->expectException( \RuntimeException::class );
		( new Menus() )->write( 'menus/main', null );
	}

	public function test_the_menus_provider_lets_wp_cli_through(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		$this->has = array();
		Functions\when( 'get_term_by' )->justReturn( false );

		( new Menus() )->write( 'menus/main', null );

		$this->addToAssertionCount( 1 );
	}

	public function test_a_network_needs_the_network_capability_and_a_filter_gives_site_admins_access(): void {
		Functions\when( 'is_multisite' )->justReturn( true );
		$this->assertSame( 'manage_network_options', Settings::capability() );

		Filters\expectApplied( 'axle_config_sync_capability' )->once()->with( 'manage_network_options' )->andReturn( 'manage_options' );
		$this->assertSame( 'manage_options', Settings::capability() );

		Filters\expectApplied( 'axle_config_sync_capability' )->once()->andReturn( ' ' );
		$this->assertSame( 'manage_network_options', Settings::capability() );
	}

	public function test_a_single_site_keeps_manage_options(): void {
		$this->assertSame( 'manage_options', Settings::capability() );
	}

	public function test_the_status_route_declares_its_arguments(): void {
		$routes = array();
		Functions\when( 'register_rest_route' )->alias(
			static function ( $namespace, $route, $args ) use ( &$routes ) {
				$routes[ $route ] = $args;
			}
		);

		( new Controller( $this->engine, new Drift( $this->engine ) ) )->routes();

		$args = $routes['/status']['args'];
		$this->assertSame( 'string', $args['provider']['type'] );
		$this->assertSame( Engine::STATES, $args['state']['enum'] );
		$this->assertArrayNotHasKey( 'sanitize_callback', $args['provider'] );
		$this->assertArrayNotHasKey( 'sanitize_callback', $args['state'] );
	}

	public function test_the_abilities_cannot_be_read_as_able_to_change_anything(): void {
		$registered = array();
		$category   = array();
		Functions\when( 'wp_register_ability_category' )->alias(
			static function ( $name, $args ) use ( &$category ) {
				$category = $args;
			}
		);
		Functions\when( 'wp_register_ability' )->alias(
			static function ( $name, $args ) use ( &$registered ) {
				$registered[ $name ] = $args;
			}
		);
		$abilities = new Abilities( $this->engine, new Drift( $this->engine ), new WpCfm( $this->engine ) );
		$abilities->register_category();
		$abilities->register_abilities();

		$this->assertStringNotContainsStringIgnoringCase( 'apply', $category['description'] );
		$this->assertStringNotContainsStringIgnoringCase( 'undo', $category['description'] );

		$properties = $registered['axle-config-sync/preview-apply']['input_schema']['properties'];
		$this->assertArrayNotHasKey( 'allow_dangerous', $properties );
		$this->assertArrayNotHasKey( 'force', $properties );
		$this->assertArrayHasKey( 'inactive_theme', $properties );
	}
}
