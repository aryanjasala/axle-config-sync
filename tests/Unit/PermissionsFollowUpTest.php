<?php
/**
 * Tests for the edges of the per-item capability checks.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Tests\Unit;

use AryanX\Axle\ConfigSync\Abilities;
use AryanX\Axle\ConfigSync\Admin\DriftNotice;
use AryanX\Axle\ConfigSync\Admin\Page;
use AryanX\Axle\ConfigSync\Changesets;
use AryanX\Axle\ConfigSync\Directory;
use AryanX\Axle\ConfigSync\Drift;
use AryanX\Axle\ConfigSync\Engine;
use AryanX\Axle\ConfigSync\Health\SiteHealth;
use AryanX\Axle\ConfigSync\Import\WpCfm;
use AryanX\Axle\ConfigSync\Providers\Menus;
use AryanX\Axle\ConfigSync\Providers\Navigation;
use AryanX\Axle\ConfigSync\Providers\Provider;
use AryanX\Axle\ConfigSync\Providers\WooShipping;
use AryanX\Axle\ConfigSync\References;
use AryanX\Axle\ConfigSync\Registry;
use AryanX\Axle\ConfigSync\Rules;
use AryanX\Axle\ConfigSync\Settings;
use AryanX\Axle\ConfigSync\State;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

require_once __DIR__ . '/FakeShippingStore.php';

/**
 * A provider that implements the interface itself, with no Base class.
 */
final class BareProvider implements Provider {

	public array $store = array( 'one' => 'First' );

	public function name(): string {
		return 'bare';
	}

	public function title(): string {
		return 'Bare';
	}

	public function items(): array {
		return array( 'bare/one' );
	}

	public function owns( string $id ): bool {
		return 0 === strpos( $id, 'bare/' );
	}

	public function file( string $id ): string {
		return $id . '.json';
	}

	public function id_for_file( string $relative ): ?string {
		return 0 === strpos( $relative, 'bare/' ) ? substr( $relative, 0, -5 ) : null;
	}

	public function exists( string $id ): bool {
		return isset( $this->store[ substr( $id, 5 ) ] );
	}

	public function read( string $id ) {
		return $this->store[ substr( $id, 5 ) ] ?? null;
	}

	public function write( string $id, $value ): void {
		$this->store[ substr( $id, 5 ) ] = $value;
	}

	public function label( string $id ): string {
		return $id;
	}

	public function danger( string $id, $before, $after ): string {
		return '';
	}

	public function owner( string $id ): string {
		return '';
	}

	public function gate( string $id, array $args ): string {
		return '';
	}

	public function references( string $id, $value, References $refs ) {
		return $value;
	}

	public function resolve( string $id, $value, References $refs, array &$problems ) {
		return $value;
	}

	public function summary( string $id, $before, $after ): string {
		return '';
	}
}

/**
 * Covers the review follow-ups: undo with a provider off, shop without
 * WooCommerce, drift counts, History, cron, the item filter and the
 * expected list.
 */
final class PermissionsFollowUpTest extends SyncTestCase {

	/**
	 * Capabilities the signed-in person has.
	 *
	 * @var string[]
	 */
	private array $has = array( 'manage_options', 'promote_users' );

	/**
	 * The provider.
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
	 * The providers the registry is built from.
	 *
	 * @var array
	 */
	private array $providers = array();

	/**
	 * A new engine over the providers in $this->providers.
	 *
	 * @return Engine
	 */
	private function build_engine(): Engine {
		$directory = new Directory();
		$rules     = new Rules( $directory );

		return new Engine( $directory, $rules, new State(), new Changesets(), new Registry( $rules ) );
	}

	protected function setUp(): void {
		parent::setUp();
		$this->provider        = new RestrictedProvider();
		$this->provider->store = array( 'editor' => 'Editor' );
		$this->providers       = array( 'memory' => $this->provider );
		Filters\expectApplied( 'axle_config_sync_providers' )->zeroOrMoreTimes()->andReturnUsing(
			function () {
				return $this->providers;
			}
		);
		Filters\expectApplied( 'axle_config_sync_directory' )->zeroOrMoreTimes()->andReturn( $this->dir );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_nonce_url' )->returnArg();
		$this->engine = $this->build_engine();
		$this->has             = array( 'manage_options', 'promote_users' );

		Functions\when( 'current_user_can' )->alias(
			function ( $cap ) {
				return in_array( $cap, $this->has, true );
			}
		);
		Functions\when( 'admin_url' )->alias(
			static function ( $path = '' ) {
				return 'https://example.test/wp-admin/' . $path;
			}
		);
		Functions\when( 'add_query_arg' )->alias(
			static function ( $args, $url = '' ) {
				return $url . '?' . http_build_query( (array) $args );
			}
		);
	}

	private function lose( string $cap ): void {
		$this->has = array_values( array_diff( $this->has, array( $cap ) ) );
	}

	/**
	 * Applies a file value and returns the change set ID.
	 *
	 * @return int
	 */
	private function applied(): int {
		$this->put(
			'memory/editor.json',
			array(
				'id'    => 'memory/editor',
				'value' => 'From git',
			)
		);
		$result = $this->engine->apply( array( 'memory/editor' ) );

		return (int) $result['changeset'];
	}

	private function switch_provider_off(): void {
		$this->options[ Settings::OPTION ] = array( 'rules' => array( 'providers' => array( 'memory' => false ) ) );
		$this->engine = $this->build_engine();
	}

	public function test_switching_the_provider_off_does_not_lift_the_403(): void {
		$id = $this->applied();
		$this->switch_provider_off();
		$this->lose( 'promote_users' );

		$result = $this->engine->undo( $id );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 403, $result->get_error_data()['status'] );
		$this->assertSame( 'applied', $this->engine->changesets()->get( $id )['status'] );
		$this->assertSame( 'From git', $this->provider->store['editor'] );
	}

	public function test_undo_with_the_provider_off_is_refused_whole_for_a_person_who_may(): void {
		$id = $this->applied();
		$this->switch_provider_off();

		$result = $this->engine->undo( $id );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertStringContainsString( 'memory/editor', $result->get_error_message() );
		$this->assertSame( 'applied', $this->engine->changesets()->get( $id )['status'] );
		$this->assertSame( 'From git', $this->provider->store['editor'] );

		$this->options[ Settings::OPTION ] = array();
		$this->engine = $this->build_engine();
		$this->assertIsArray( $this->engine->undo( $id ) );
		$this->assertSame( 'Editor', $this->provider->store['editor'] );
	}

	public function test_one_forbidden_item_refuses_the_whole_change_set_and_writes_nothing(): void {
		$this->provider->store['plain'] = 'Plain';
		foreach ( array( 'editor', 'plain' ) as $key ) {
			$this->put(
				'memory/' . $key . '.json',
				array(
					'id'    => 'memory/' . $key,
					'value' => 'From git',
				)
			);
		}
		$applied = $this->engine->apply( array( 'memory/editor', 'memory/plain' ) );
		$writes  = $this->provider->writes;

		// Only the editor item needs promote_users.
		$provider = $this->provider;
		Filters\expectApplied( 'axle_config_sync_item_capabilities' )->zeroOrMoreTimes()->andReturnUsing(
			static function ( $caps, $id ) use ( $provider ) {
				return 'memory/plain' === $id ? array( 'manage_options' ) : $provider->needs;
			}
		);
		$this->lose( 'promote_users' );

		$this->assertTrue( $this->engine->may( 'memory/plain' ) );
		$result = $this->engine->undo( (int) $applied['changeset'] );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 403, $result->get_error_data()['status'] );
		$this->assertSame( $writes, $this->provider->writes, 'Nothing was written.' );
		$this->assertSame( 'From git', $this->provider->store['plain'] );
	}

	public function test_a_provider_without_the_base_class_needs_the_plugin_capability(): void {
		$this->providers = array( 'bare' => new BareProvider() );
		$engine          = $this->build_engine();

		$this->assertTrue( $engine->may( 'bare/one' ) );

		$this->lose( 'manage_options' );
		$this->assertFalse( $engine->may( 'bare/one' ) );

		Filters\expectApplied( 'axle_config_sync_capability' )->once()->andReturn( 'edit_pages' );
		$this->has[] = 'edit_pages';
		$this->assertTrue( $engine->may( 'bare/one' ) );
	}

	public function test_the_item_capabilities_filter_gives_access_and_ignores_an_empty_answer(): void {
		$this->lose( 'promote_users' );
		$this->assertFalse( $this->engine->may( 'memory/editor' ) );

		Filters\expectApplied( 'axle_config_sync_item_capabilities' )->once()->with( array( 'promote_users' ), 'memory/editor' )->andReturn( array( 'manage_options' ) );
		$this->assertTrue( $this->engine->may( 'memory/editor' ) );

		Filters\expectApplied( 'axle_config_sync_item_capabilities' )->once()->andReturn( array( '', ' ' ) );
		$this->assertFalse( $this->engine->may( 'memory/editor' ), 'An empty list falls back to the provider list.' );

		Filters\expectApplied( 'axle_config_sync_item_capabilities' )->once()->andReturn( 'nonsense' );
		$this->assertFalse( $this->engine->may( 'memory/editor' ), 'A string is a list of one capability the person lacks.' );
	}

	public function test_a_shop_without_woocommerce_shows_the_item_as_blocked(): void {
		$store         = new FakeShippingStore();
		$store->active = false;
		$shipping      = new WooShipping( $store, new Directory() );
		$this->providers = array( 'woo-shipping' => $shipping );
		$this->options[ Settings::OPTION ] = array( 'rules' => array( 'providers' => array( 'woo-shipping' => true ) ) );
		$this->put(
			'woo-shipping/other.json',
			array(
				'id'    => 'woo-shipping/other',
				'value' => array( 'methods' => array() ),
			)
		);
		$engine    = $this->build_engine();
		$this->has = array( 'manage_options' );

		$this->assertSame( array( 'manage_options' ), $shipping->capabilities( 'woo-shipping/other' ) );
		$row = $engine->row( 'woo-shipping/other' );

		$this->assertNotNull( $row );
		$this->assertSame( 'blocked', $row['state'] );
		$this->assertStringContainsString( 'WooCommerce is not active', implode( ' ', $row['problems'] ) );

		$store->active = true;
		$this->assertSame( array( 'manage_woocommerce' ), $shipping->capabilities( 'woo-shipping/other' ) );
	}

	/**
	 * A drifted item in the stored state, which the person cannot see.
	 *
	 * @return Drift
	 */
	private function drift_with_stored_item(): Drift {
		$this->options[ Drift::OPTION ] = array(
			'items'      => array(
				'memory/editor' => array(
					'hash'  => 'abc',
					'first' => 1700000000,
				),
			),
			'checked_at' => 1700000100,
		);

		return new Drift( $this->engine );
	}

	public function test_drift_count_fingerprint_notice_and_health_leave_out_what_the_person_cannot_see(): void {
		$drift = $this->drift_with_stored_item();
		$this->assertSame( 1, $drift->count() );
		$this->assertNotSame( '', $drift->fingerprint() );

		$this->lose( 'promote_users' );

		$this->assertSame( 0, $drift->count() );
		$this->assertSame( '', $drift->fingerprint() );
		$this->assertSame( array(), $drift->visible() );
		$this->assertArrayHasKey( 'memory/editor', $drift->state()['items'], 'The stored entry stays for the next check.' );

		$health = new SiteHealth( $this->engine, $drift );
		$result = $health->test_drift();
		$this->assertSame( 'good', $result['status'] );
		$this->assertStringNotContainsString( 'memory/editor', $result['description'] );

		Functions\when( 'get_user_meta' )->justReturn( '' );
		$_GET['page'] = Page::SLUG;
		ob_start();
		( new DriftNotice( $drift ) )->render();
		$printed = ob_get_clean();
		unset( $_GET['page'] );
		$this->assertSame( '', $printed );
	}

	public function test_the_notice_names_the_items_for_a_person_who_may_see_them(): void {
		$drift = $this->drift_with_stored_item();
		Functions\when( 'get_user_meta' )->justReturn( '' );
		$_GET['page'] = Page::SLUG;
		ob_start();
		( new DriftNotice( $drift ) )->render();
		$printed = ob_get_clean();
		unset( $_GET['page'] );

		$this->assertStringContainsString( 'memory/editor', $printed );
	}

	/**
	 * A change set row for the History tab and the ability.
	 *
	 * @return array
	 */
	private function row(): array {
		return array(
			'id'           => 4,
			'status'       => 'applied',
			'items_count'  => 2,
			'item_ids'     => array( 'memory/editor', 'other/thing' ),
		);
	}

	public function test_a_change_set_row_hides_the_items_the_person_cannot_see(): void {
		$all = $this->engine->limit_changeset( $this->row() );
		$this->assertSame( 0, $all['hidden_items'] );
		$this->assertSame( array( 'memory/editor', 'other/thing' ), $all['item_ids'] );

		$this->lose( 'promote_users' );
		$limited = $this->engine->limit_changeset( $this->row() );

		$this->assertSame( array( 'other/thing' ), $limited['item_ids'] );
		$this->assertSame( 1, $limited['hidden_items'] );
	}

	public function test_the_list_changesets_ability_hides_the_items_the_person_cannot_see(): void {
		$this->applied();
		$abilities = new Abilities( $this->engine, new Drift( $this->engine ), new WpCfm( $this->engine ) );

		$this->assertSame( array( 'memory/editor' ), $abilities->list_changesets( array() )[0]['item_ids'] );

		$this->lose( 'promote_users' );
		$out = $abilities->list_changesets( array() );

		$this->assertSame( array(), $out[0]['item_ids'] );
		$this->assertSame( 1, $out[0]['hidden_items'] );
	}

	public function test_cron_inside_a_visitors_request_still_sees_and_reports_drift(): void {
		$this->engine->export();
		$this->provider->store['editor'] = 'Edited live';
		$this->engine->flush();
		Functions\when( 'get_userdata' )->justReturn( false );
		$this->has = array();
		Functions\when( 'wp_doing_cron' )->justReturn( true );

		$result = ( new Drift( $this->engine ) )->check( 'cron', false );

		$this->assertArrayHasKey( 'memory/editor', $result['new'] );
	}

	public function test_the_write_checks_of_menus_and_navigation_skip_cron_with_a_visitor_signed_in(): void {
		$this->has = array();
		Functions\when( 'wp_doing_cron' )->justReturn( true );
		Functions\when( 'get_term_by' )->justReturn( false );

		( new Menus() )->write( 'menus/main', null );

		\WP_Query::$queue = array( array( 'posts' => array() ) );
		( new Navigation() )->write( 'navigation/main', null );

		$this->addToAssertionCount( 1 );
	}

	public function test_navigation_write_lets_wp_cli_through(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		$this->has = array();
		$post      = new \WP_Post(
			array(
				'ID'        => 41,
				'post_type' => 'wp_navigation',
				'post_name' => 'main',
			)
		);
		Functions\expect( 'wp_delete_post' )->once()->with( 41, true );
		\WP_Query::$queue = array( array( 'posts' => array( $post ) ) );

		( new Navigation() )->write( 'navigation/main', null );

		$this->addToAssertionCount( 1 );
	}

	public function test_a_pattern_needs_the_capability_of_the_providers_it_names(): void {
		$this->assertTrue( $this->engine->may_pattern( 'memory/*' ) );
		$this->assertTrue( $this->engine->may_pattern( 'other/*' ) );

		$this->lose( 'promote_users' );

		$this->assertFalse( $this->engine->may_pattern( 'memory/*' ) );
		$this->assertFalse( $this->engine->may_pattern( 'mem*' ) );
		$this->assertFalse( $this->engine->may_pattern( '*' ) );
		$this->assertFalse( $this->engine->may_pattern( 'memory/editor' ) );
		$this->assertFalse( $this->engine->may_pattern( 'memory/ed*' ), 'Text before the star still names the provider.' );
		$this->assertFalse( $this->engine->may_pattern( 'memory/*tor' ) );
		$this->assertFalse( $this->engine->may_pattern( 'memory*r' ) );
		$this->assertFalse( $this->engine->may_pattern( '*ditor' ) );
		$this->assertTrue( $this->engine->may_pattern( 'other/*' ), 'No provider is named.' );
		$this->assertTrue( $this->engine->may_pattern( 'oth*r' ) );

		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		$this->assertTrue( $this->engine->may_pattern( 'memory/*' ) );
	}

	public function test_a_pattern_that_reaches_the_menu_locations_needs_the_menus_capability(): void {
		Functions\when( 'wp_get_nav_menus' )->justReturn( array() );
		$this->providers = array(
			'memory' => $this->provider,
			'menus'  => new Menus(),
		);
		$this->engine    = $this->build_engine();
		$this->has       = array( 'manage_options', 'edit_theme_options' );

		$this->assertTrue( $this->engine->may_pattern( 'menu-loc*' ) );

		$this->has = array( 'manage_options' );
		$this->assertFalse( $this->engine->may_pattern( 'menu-loc*' ) );
		$this->assertFalse( $this->engine->may_pattern( 'menus/ma*' ) );
	}

	/**
	 * Runs a form handler, returning the notice it stored.
	 *
	 * @param callable $handler Handler.
	 * @return array|null
	 */
	private function run_handler( callable $handler ): ?array {
		$notice = null;
		Functions\when( 'check_admin_referer' )->justReturn( true );
		Functions\when( 'set_transient' )->alias(
			static function ( $key, $value ) use ( &$notice ) {
				$notice = $value;
				return true;
			}
		);
		Functions\when( 'wp_safe_redirect' )->alias(
			static function () {
				throw new \RuntimeException( 'redirected' );
			}
		);
		try {
			$handler();
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
		}

		return $notice;
	}

	private function page(): Page {
		return new Page( $this->engine, new Drift( $this->engine ), new WpCfm( $this->engine ) );
	}

	public function test_the_expect_handlers_refuse_items_the_person_cannot_see(): void {
		$page = $this->page();
		$this->lose( 'promote_users' );

		foreach ( array( 'memory/editor', 'memory/*' ) as $id ) {
			$_POST = array( 'items' => array( $id ) );
			$notice = $this->run_handler( array( $page, 'handle_drift_expect' ) );
			$this->assertSame( 'error', $notice['type'] );
			$this->assertSame( array(), $this->options[ Drift::OPTION . '' ] ?? array() );
			$this->assertSame( array(), ( new Drift( $this->engine ) )->settings()['expected'] );
		}

		$_POST  = array(
			'bulk'  => 'expect',
			'items' => array( 'memory/editor' ),
		);
		$notice = $this->run_handler( array( $page, 'handle_drift_bulk' ) );
		$this->assertSame( 'error', $notice['type'] );
		$this->assertSame( array(), ( new Drift( $this->engine ) )->settings()['expected'] );

		$_POST = array();
		$_GET  = array( 'item' => 'memory/editor' );
		$notice = $this->run_handler( array( $page, 'handle_drift_expect_link' ) );
		$this->assertSame( 'error', $notice['type'] );
		$this->assertSame( array(), ( new Drift( $this->engine ) )->settings()['expected'] );
		$_GET = array();
	}

	public function test_removing_from_the_expected_list_needs_the_same_capability(): void {
		$page = $this->page();
		( new Drift( $this->engine ) )->expect( array( 'memory/editor' ) );
		$this->lose( 'promote_users' );

		$_POST  = array(
			'mode'  => 'remove',
			'items' => array( 'memory/editor' ),
		);
		$notice = $this->run_handler( array( $page, 'handle_drift_expect' ) );
		$_POST  = array();

		$this->assertSame( 'error', $notice['type'] );
		$this->assertSame( array( 'memory/editor' ), ( new Drift( $this->engine ) )->settings()['expected'] );
	}

	public function test_the_expect_handler_lets_a_person_with_the_capability_through(): void {
		$page  = $this->page();
		$_POST = array( 'items' => array( 'memory/editor' ) );

		$notice = $this->run_handler( array( $page, 'handle_drift_expect' ) );

		$this->assertSame( 'success', $notice['type'] );
		$this->assertSame( array( 'memory/editor' ), ( new Drift( $this->engine ) )->settings()['expected'] );
		$_POST = array();
	}

	/**
	 * Runs the download handler and returns the status wp_die got.
	 *
	 * @param string $item Item ID.
	 * @return int
	 */
	private function download_status( string $item ): int {
		Functions\when( 'check_admin_referer' )->justReturn( true );
		Functions\when( 'wp_die' )->alias(
			static function ( $message, $status = 0 ) {
				throw new \RuntimeException( (string) $status );
			}
		);
		$_GET = array( 'item' => $item );
		try {
			$this->page()->handle_drift_download();
		} catch ( \RuntimeException $e ) {
			return (int) $e->getMessage();
		} finally {
			$_GET = array();
		}

		return 0;
	}

	public function test_the_download_answers_404_for_an_untracked_option_and_a_forbidden_item(): void {
		$this->assertSame( 404, $this->download_status( 'options/some_plugin_secret' ) );

		$this->lose( 'promote_users' );
		$this->assertSame( 404, $this->download_status( 'memory/editor' ) );
	}

	public function test_the_track_form_keeps_what_the_person_may_not_change(): void {
		$page  = $this->page();
		$rules = $this->engine->rules();
		Functions\when( 'sanitize_textarea_field' )->returnArg();
		Functions\when( 'sanitize_key' )->returnArg();
		$rules->save(
			array(
				'providers'  => array( 'memory' => true ),
				'options'    => array(),
				'owners'     => array(),
				'not_secret' => array( 'memory/editor#/key' ),
			)
		);
		$this->lose( 'promote_users' );

		$_POST  = array(
			'options'    => '',
			'not_secret' => "options/some_plugin_note\nmemory/editor#/other",
		);
		$notice = $this->run_handler( array( $page, 'handle_track' ) );
		$_POST  = array();

		$this->assertNotNull( $notice );
		$this->assertTrue( $rules->provider_on( 'memory' ), 'The switch the person may not change stays on.' );
		$this->assertEqualsCanonicalizing( array( 'options/some_plugin_note', 'memory/editor#/key' ), $rules->all()['not_secret'] );
	}

	public function test_drift_alert_destinations_need_every_kind_of_item(): void {
		$page = $this->page();
		$this->lose( 'promote_users' );

		$_POST  = array(
			'email'    => '1',
			'email_to' => 'me@example.test',
		);
		$notice = $this->run_handler( array( $page, 'handle_drift_notify' ) );
		$this->assertSame( 'error', $notice['type'] );
		$this->assertSame( '', ( new Drift( $this->engine ) )->settings()['email_to'] );

		$this->has = array( 'manage_options', 'promote_users' );
		$notice    = $this->run_handler( array( $page, 'handle_drift_notify' ) );
		$this->assertNotSame( 'error', $notice['type'] );
		$_POST = array();
	}

	/**
	 * Switches on an options provider that needs promote_users, as a site can with a filter.
	 */
	private function with_restricted_options(): void {
		$options               = new RestrictedProvider();
		$options->providerName = 'options';
		$options->store        = array();
		$this->providers       = array(
			'memory'  => $this->provider,
			'options' => $options,
		);
		$this->engine          = $this->build_engine();
	}

	public function test_the_track_form_keeps_the_tracked_options_of_a_person_who_may_not_use_options(): void {
		$this->with_restricted_options();
		Functions\when( 'sanitize_textarea_field' )->returnArg();
		Functions\when( 'sanitize_key' )->returnArg();
		$this->engine->rules()->save( array( 'options' => array( 'saved_opt' ) ) );
		$this->lose( 'promote_users' );

		$_POST  = array( 'options' => 'new_opt' );
		$notice = $this->run_handler( array( $this->page(), 'handle_track' ) );
		$_POST  = array();

		$this->assertNotNull( $notice );
		$this->assertSame( array( 'saved_opt' ), $this->engine->rules()->all()['options'] );
	}

	public function test_a_name_that_cleaning_changes_is_refused_with_the_cleaned_form(): void {
		Functions\when( 'sanitize_textarea_field' )->returnArg();
		Functions\when( 'sanitize_key' )->returnArg();

		$_POST  = array( 'options' => 'odd/name' );
		$notice = $this->run_handler( array( $this->page(), 'handle_track' ) );
		$_POST  = array();

		$this->assertSame( 'error', $notice['type'] );
		$this->assertStringContainsString( 'oddname', $notice['message'] );
		$this->assertSame( array(), $this->engine->rules()->all()['options'] );
	}

	public function test_picking_recording_and_the_lock_need_the_options_capability(): void {
		$this->with_restricted_options();
		Functions\when( 'sanitize_key' )->returnArg();
		$this->lose( 'promote_users' );
		$page = $this->page();

		foreach ( array( 'handle_track_add', 'handle_record_start', 'handle_record_stop', 'handle_record_clear', 'handle_record_track', 'handle_lock_settings' ) as $handler ) {
			$_POST  = array( 'names' => array( 'some_plugin_opt' ) );
			$notice = $this->run_handler( array( $page, $handler ) );
			$this->assertSame( 'error', $notice['type'], $handler );
		}
		$_POST = array();
		$this->assertSame( array(), $this->engine->rules()->all()['options'] );
	}

	public function test_the_expect_handler_checks_the_stored_id_of_a_bare_name_and_a_prefix(): void {
		$this->with_restricted_options();
		$page = $this->page();
		$this->lose( 'promote_users' );

		foreach ( array( 'blogname', 'blog*' ) as $id ) {
			$_POST  = array( 'items' => array( $id ) );
			$notice = $this->run_handler( array( $page, 'handle_drift_expect' ) );
			$this->assertSame( 'error', $notice['type'], $id );
			$this->assertSame( array(), ( new Drift( $this->engine ) )->settings()['expected'], $id );
		}
		$_POST = array();
	}

	public function test_the_picker_refuses_a_name_that_cleaning_would_change(): void {
		Functions\when( 'sanitize_text_field' )->returnArg();

		$_POST  = array( 'names' => array( 'acme_ok', 'acme:opt' ) );
		$notice = $this->run_handler( array( $this->page(), 'handle_track_add' ) );
		$_POST  = array();

		$this->assertSame( 'error', $notice['type'] );
		$this->assertStringContainsString( 'acmeopt', $notice['message'] );
		$this->assertSame( array(), $this->engine->rules()->all()['options'] );
	}

	public function test_the_picker_says_so_when_the_rules_are_on_this_site_only(): void {
		Functions\when( 'sanitize_text_field' )->returnArg();
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			$this->markTestSkipped( 'Root can write to a read-only folder.' );
		}
		chmod( $this->dir, 0555 );

		$_POST  = array( 'names' => array( 'acme_opt' ) );
		$notice = $this->run_handler( array( $this->page(), 'handle_track_add' ) );
		$_POST  = array();
		chmod( $this->dir, 0755 );

		$this->assertSame( 'warning', $notice['type'] );
		$this->assertNotSame( '', $this->engine->rules()->saved_note() );
		$this->assertStringContainsString( $this->engine->rules()->saved_note(), $notice['message'] );
	}

	public function test_the_expected_list_takes_item_ids_and_patterns_only(): void {
		$drift = new Drift( $this->engine );

		$this->assertSame( 'memory/editor', $drift->expectable( 'memory/editor' ) );
		$this->assertSame( 'memory/*', $drift->expectable( 'memory/*' ) );
		foreach ( array( '../../wp-config', '/etc/passwd', 'memory//x', 'roles/../../x', '', 'memory/..' ) as $bad ) {
			$this->assertNull( $drift->expectable( $bad ), $bad );
		}

		$drift->expect( array( '../../wp-config', 'memory/editor' ) );
		$this->assertSame( array( 'memory/editor' ), $drift->settings()['expected'] );
	}

	public function test_the_expect_link_refuses_a_path_instead_of_storing_it(): void {
		Functions\when( 'check_admin_referer' )->justReturn( true );
		$_GET   = array( 'item' => '../../wp-config' );
		$notice = $this->run_handler( array( $this->page(), 'handle_drift_expect_link' ) );
		$_GET   = array();

		$this->assertSame( 'error', $notice['type'] );
		$this->assertSame( array(), ( new Drift( $this->engine ) )->settings()['expected'] );
	}

	public function test_a_pattern_needs_every_item_it_covers_to_allow_the_person(): void {
		Filters\expectApplied( 'axle_config_sync_item_capabilities' )->zeroOrMoreTimes()->andReturnUsing(
			static function ( $caps, $id ) {
				return 'memory/editor' === $id ? array_merge( (array) $caps, array( 'extra_cap' ) ) : $caps;
			}
		);

		$this->assertFalse( $this->engine->may_pattern( 'memory/*' ) );
		$this->assertFalse( $this->engine->may_pattern( 'mem*' ) );
		$this->assertFalse( $this->engine->may( 'memory/editor' ) );

		$this->has[] = 'extra_cap';
		$engine      = $this->build_engine();
		$this->assertTrue( $engine->may_pattern( 'memory/*' ) );
	}
}
