<?php
/**
 * Shipping zones, methods and classes.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Tests\Unit;

use AryanX\Axle\ConfigSync\Changesets;
use AryanX\Axle\ConfigSync\Directory;
use AryanX\Axle\ConfigSync\Engine;
use AryanX\Axle\ConfigSync\Lint;
use AryanX\Axle\ConfigSync\Providers\Options;
use AryanX\Axle\ConfigSync\Providers\WooShipping;
use AryanX\Axle\ConfigSync\References;
use AryanX\Axle\ConfigSync\Registry;
use AryanX\Axle\ConfigSync\Rules;
use AryanX\Axle\ConfigSync\Secrets;
use AryanX\Axle\ConfigSync\State;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

require_once __DIR__ . '/FakeShippingStore.php';

final class WooShippingTest extends SyncTestCase {

	private array $saved = array();

	protected function setUp(): void {
		parent::setUp();
		$this->saved = array();
		Functions\when( 'get_option' )->alias(
			function ( $name, $default = false ) {
				return array_key_exists( $name, $this->saved ) ? $this->saved[ $name ] : $default;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) {
				$this->saved[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'sanitize_title' )->alias(
			static function ( $title ) {
				return trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $title ) ), '-' );
			}
		);
		Functions\when( 'current_user_can' )->justReturn( true );
		Filters\expectApplied( 'axle_config_sync_directory' )->zeroOrMoreTimes()->andReturn( $this->dir );
	}

	private function provider( FakeShippingStore $store ): WooShipping {
		return new WooShipping( $store, new Directory() );
	}

	/**
	 * A shop with a heavy class and two zones.
	 */
	private function shop( int $offset = 0 ): FakeShippingStore {
		$store = new FakeShippingStore( $offset );
		$store->save_class( 0, 'heavy', 'Heavy', 'Big things' );
		$class = array_key_first( $store->class_rows );
		$eu    = $store->save_zone( 0, 'Europe', 0, array( array( 'type' => 'continent', 'code' => 'EU' ) ) );
		$flat  = $store->add_method( $eu, 'flat_rate' );
		$store->save_settings( 'flat_rate', $flat, array( 'title' => 'Post', 'cost' => '5.00', 'class_cost_' . $class => '2', 'class_cost_999' => '9' ) );
		$store->add_method( $eu, 'free_shipping' );
		$store->save_zone( 0, 'India', 0, array( array( 'type' => 'country', 'code' => 'IN' ) ) );

		return $store;
	}

	/**
	 * Applies every item of one shop to another, the way the engine does.
	 */
	private function copy( WooShipping $from, WooShipping $to ): array {
		$problems = array();
		$refs     = new References();
		$ids      = $from->items();
		usort(
			$ids,
			static function ( string $a, string $b ): int {
				return array( 0 !== strpos( $a, 'woo-shipping/class.' ), $a ) <=> array( 0 !== strpos( $b, 'woo-shipping/class.' ), $b );
			}
		);
		foreach ( $ids as $id ) {
			$value = $to->resolve( $id, $from->read( $id ), $refs, $problems );
			$to->write( $id, $value );
		}

		return $problems;
	}

	public function test_items_are_keyed_by_meaning_not_by_number(): void {
		$items = $this->provider( $this->shop( 40 ) )->items();

		$this->assertSame( array( 'woo-shipping/_other', 'woo-shipping/class.heavy', 'woo-shipping/europe', 'woo-shipping/india' ), $items );
	}

	public function test_a_zone_file_holds_no_ids_and_class_costs_use_slugs(): void {
		$value = $this->provider( $this->shop( 40 ) )->read( 'woo-shipping/europe' );

		$this->assertSame( 'Europe', $value['name'] );
		$this->assertSame( 1, $value['order'] );
		$this->assertSame( array( 'flat_rate_1', 'free_shipping_1' ), array_keys( $value['methods'] ) );
		$this->assertSame(
			array( 'title' => 'Post', 'cost' => '5.00', 'class_cost:heavy' => '2' ),
			$value['methods']['flat_rate_1']['settings']
		);
		$this->assertStringNotContainsString( 'instance', (string) json_encode( $value ) );
	}

	public function test_two_zones_with_one_name_get_keys_from_their_places(): void {
		$a = new FakeShippingStore();
		$a->save_zone( 0, 'Europe', 1, array( array( 'type' => 'country', 'code' => 'FR' ) ) );
		$a->save_zone( 0, 'Europe', 2, array( array( 'type' => 'country', 'code' => 'DE' ) ) );
		$first = $this->provider( $a )->items();

		$this->saved = array();
		$b             = new FakeShippingStore( 7 );
		$b->save_zone( 0, 'Europe', 2, array( array( 'type' => 'country', 'code' => 'DE' ) ) );
		$b->save_zone( 0, 'Europe', 1, array( array( 'type' => 'country', 'code' => 'FR' ) ) );

		$this->assertCount( 3, array_unique( $first ) );
		$this->assertSame( $first, $this->provider( $b )->items() );
	}

	public function test_a_renamed_zone_keeps_its_key(): void {
		$store    = $this->shop();
		$provider = $this->provider( $store );
		$provider->remember();
		$ids                                = array_flip( array_column( $store->zone_rows, 'name' ) );
		$id                                 = array_keys( $store->zone_rows )[ $ids['Europe'] ];
		$store->zone_rows[ $id ]['name']    = 'European Union';

		$this->assertContains( 'woo-shipping/europe', $this->provider( $store )->items() );
		$this->assertNotContains( 'woo-shipping/european-union', $this->provider( $store )->items() );
	}

	public function test_a_zone_is_adopted_by_the_file_with_its_name(): void {
		$this->put( 'woo-shipping/europe.json', array( 'id' => 'woo-shipping/europe', 'value' => array( 'name' => 'EU', 'locations' => array() ) ) );
		$store = new FakeShippingStore();
		$store->save_zone( 0, 'EU', 0, array() );

		$this->assertContains( 'woo-shipping/europe', $this->provider( $store )->items() );
	}

	public function test_copying_onto_a_different_setup_matches_and_changes_nothing_twice(): void {
		$source = $this->provider( $this->shop() );

		$this->saved = array();
		$target        = new FakeShippingStore( 100 );
		$eu            = $target->save_zone( 0, 'Europe', 3, array( array( 'type' => 'country', 'code' => 'FR' ) ) );
		$free          = $target->add_method( $eu, 'free_shipping' );
		$flat          = $target->add_method( $eu, 'flat_rate' );
		$target->save_settings( 'flat_rate', $flat, array( 'title' => 'Post', 'cost' => '9' ) );
		$pickup   = $target->add_method( $eu, 'local_pickup' );
		$provider = $this->provider( $target );

		$this->assertSame( array(), $this->copy( $source, $provider ) );

		$this->assertArrayHasKey( $free, $target->method_rows, 'Kept in place.' );
		$this->assertArrayHasKey( $flat, $target->method_rows, 'Kept in place.' );
		$this->assertArrayNotHasKey( $pickup, $target->method_rows, 'Extra removed.' );
		$heavy = array_key_first( $target->class_rows );
		$this->assertSame( '2', $target->option_rows[ $flat ][ 'class_cost_' . $heavy ] );
		foreach ( $source->items() as $id ) {
			$this->assertEquals( $source->read( $id ), $provider->read( $id ), $id );
		}

		$rows = $target->method_rows;
		$this->copy( $source, $provider );
		$this->assertSame( $rows, $target->method_rows );
		$this->assertCount( 2, $target->zone_rows );
	}

	public function test_zone_priority_survives_tied_order_numbers(): void {
		$source = $this->provider( $this->shop() );

		$this->saved = array();
		$target        = new FakeShippingStore( 100 );
		$target->save_zone( 0, 'India', 0, array() );
		$this->copy( $source, $this->provider( $target ) );

		$order = array_column( $target->zone_rows, 'order', 'name' );
		$this->assertLessThan( $order['India'], $order['Europe'] );
	}

	public function test_undo_puts_back_the_old_zone_and_removes_a_new_one(): void {
		$source        = $this->provider( $this->shop() );
		$this->saved = array();
		$target        = new FakeShippingStore( 100 );
		$eu            = $target->save_zone( 0, 'Europe', 1, array() );
		$flat          = $target->add_method( $eu, 'flat_rate' );
		$target->save_settings( 'flat_rate', $flat, array( 'cost' => '9' ) );
		$provider = $this->provider( $target );
		$before   = $provider->read( 'woo-shipping/europe' );

		$this->copy( $source, $provider );
		$provider->write( 'woo-shipping/europe', $before );
		$provider->write( 'woo-shipping/india', null );

		$this->assertEquals( $before, $provider->read( 'woo-shipping/europe' ) );
		$this->assertSame( array( 'cost' => '9' ), $target->option_rows[ $flat ] );
		$this->assertCount( 1, $target->zone_rows );
	}

	public function test_a_failed_write_leaves_the_zone_as_it_was(): void {
		$store    = $this->shop();
		$provider = $this->provider( $store );
		$before   = $provider->read( 'woo-shipping/europe' );
		$after    = $before;
		unset( $after['methods']['free_shipping_1'] );
		$after['methods']['flat_rate_1']['settings']['cost'] = '50';
		$after['methods']['acme_1']                          = array( 'type' => 'acme', 'enabled' => true, 'order' => 3, 'settings' => array() );
		$store->fail_on                                      = 'acme';

		try {
			$provider->write( 'woo-shipping/europe', $after );
			$this->fail( 'Expected a failure.' );
		} catch ( \RuntimeException $e ) {
			$this->assertEquals( $before, $provider->read( 'woo-shipping/europe' ) );
		}
	}

	public function test_prices_are_cleaned_the_way_woocommerce_cleans_them(): void {
		$provider = $this->provider( $this->shop() );
		$value    = $provider->read( 'woo-shipping/europe' );
		$value['methods']['flat_rate_1']['settings']['cost'] = '$5,00';
		$problems = array();

		$resolved = $provider->resolve( 'woo-shipping/europe', $value, new References(), $problems );

		$this->assertSame( '5.00', $resolved['methods']['flat_rate_1']['settings']['cost'] );
	}

	/**
	 * @return array<string, array{0: callable}>
	 */
	public static function bad_files(): array {
		return array(
			'no value'       => array( static fn( $v ) => null ),
			'no methods'     => array( static fn( $v ) => array( 'name' => 'Europe' ) ),
			'bad price'      => array(
				static function ( $v ) {
					$v['methods']['flat_rate_1']['settings']['cost'] = 'five!';
					return $v;
				},
			),
			'unknown method' => array(
				static function ( $v ) {
					$v['methods']['table_rate_1'] = array( 'type' => 'table_rate', 'enabled' => true, 'order' => 3, 'settings' => array() );
					return $v;
				},
			),
			'missing class'  => array(
				static function ( $v ) {
					$v['methods']['flat_rate_1']['settings']['class_cost:frozen'] = '1';
					return $v;
				},
			),
		);
	}

	/**
	 * @dataProvider bad_files
	 */
	public function test_a_zone_that_cannot_be_applied_in_full_is_blocked( callable $break ): void {
		$provider = $this->provider( $this->shop() );
		$problems = array();

		$provider->resolve( 'woo-shipping/europe', $break( $provider->read( 'woo-shipping/europe' ) ), new References(), $problems );

		$this->assertNotEmpty( array_filter( $problems, static fn( $p ) => ! empty( $p['block'] ) ) );
	}

	public function test_woocommerce_off_is_not_a_deletion(): void {
		$store         = $this->shop();
		$store->active = false;
		$provider      = $this->provider( $store );

		$this->assertSame( array(), $provider->items() );
		$this->assertFalse( $provider->exists( 'woo-shipping/europe' ) );
		$this->assertStringContainsString( 'WooCommerce is not active', $provider->gate( 'woo-shipping/europe', array() ) );
		$this->expectException( \RuntimeException::class );
		$provider->write( 'woo-shipping/europe', null );
	}

	public function test_applying_needs_the_shop_capability(): void {
		Functions\when( 'current_user_can' )->alias( static fn( $cap ) => 'manage_woocommerce' !== $cap );

		$this->assertNotSame( '', $this->provider( $this->shop() )->gate( 'woo-shipping/europe', array() ) );
	}

	public function test_zone_changes_are_dangerous_and_class_text_is_not(): void {
		$provider = $this->provider( $this->shop() );
		$before   = $provider->read( 'woo-shipping/europe' );
		$after    = $before;
		$after['methods']['flat_rate_1']['settings']['cost'] = '6.00';

		$this->assertNotSame( '', $provider->danger( 'woo-shipping/europe', $before, $after ) );
		$this->assertSame( '', $provider->danger( 'woo-shipping/europe', $before, $before ) );
		$this->assertSame( '', $provider->danger( 'woo-shipping/class.heavy', null, array( 'name' => 'x' ) ) );
	}

	public function test_the_summary_reads_like_a_person_wrote_it(): void {
		$provider = $this->provider( $this->shop() );
		$before   = $provider->read( 'woo-shipping/europe' );
		unset( $before['methods']['free_shipping_1'] );
		$after = $provider->read( 'woo-shipping/europe' );
		$after['methods']['flat_rate_1']['settings']['cost'] = '6.00';

		$this->assertSame( 'Europe: flat rate 5.00 to 6.00, free shipping added', $provider->summary( 'woo-shipping/europe', $before, $after ) );
	}

	public function test_carrier_keys_are_secrets_and_zone_names_are_not(): void {
		$this->assertFalse( Secrets::detect( 'woo-shipping/key-west', '/methods/flat_rate_1/settings/title', 'Standard-post' ) );
		$this->assertFalse( Secrets::detect( 'woo-shipping/mountain-pass', '/name', 'Mountain pass' ) );
		$this->assertFalse( Secrets::detect( 'woo-shipping/europe', '/methods/acme_api_1/type', 'acme_api' ) );
		$this->assertTrue( Secrets::detect( 'woo-shipping/europe', '/methods/acme_1/settings/api_key', 'abcd1234efgh' ) );
		$this->assertTrue( Secrets::detect( 'woo-shipping/europe', '/methods/acme_1/settings/meter_number', '1234567' ) );
		$this->assertTrue( Secrets::detect( 'woo-shipping/europe', '/methods/acme_1/settings/user_id', 'jo' ) );
	}

	public function test_ordinary_settings_are_not_taken_for_credentials(): void {
		foreach ( array( 'shipping_type', 'pickup_point', 'account_type', 'meter_unit' ) as $key ) {
			$this->assertFalse( Secrets::detect( 'woo-shipping/europe', '/methods/acme_1/settings/' . $key, 'parcel' ), $key );
		}
		$this->assertTrue( Secrets::detect( 'woo-shipping/europe', '/methods/acme_1/settings/account_number', '12345' ) );
	}

	public function test_a_zone_cannot_take_the_key_of_the_locations_not_covered(): void {
		Functions\when( 'sanitize_title' )->justReturn( '_other' );
		$store = new FakeShippingStore();
		$store->save_zone( 0, '_other', 0, array() );

		$this->assertSame( array( 'woo-shipping/_other', 'woo-shipping/_other-2' ), $this->provider( $store )->items() );
	}

	public function test_method_settings_options_are_not_listed_as_options(): void {
		$this->assertFalse( Options::allowed( 'woocommerce_flat_rate_7_settings' ) );
		$this->assertTrue( Options::allowed( 'woocommerce_new_order_settings' ) );
	}

	public function test_woo_providers_are_off_until_picked(): void {
		$this->assertFalse( Rules::clean( array() )['providers']['woo-shipping'] );
		$this->assertTrue( Rules::clean( array( 'providers' => array( 'woo-shipping' => true ) ) )['providers']['woo-shipping'] );
		$this->assertTrue( Rules::clean( array() )['providers']['menus'] );
	}

	public function test_lint_warns_about_a_class_with_no_file(): void {
		$zone  = json_encode( array( 'value' => array( 'methods' => array( 'flat_rate_1' => array( 'settings' => array( 'class_cost:heavy' => '2', 'class_cost:frozen' => '3' ) ) ) ) ) );
		$found = Lint::check( array( 'woo-shipping/europe.json' => $zone, 'woo-shipping/class.heavy.json' => '{"value":{}}' ), array( 'rules' => array( 'woo_class' ) ) );

		$this->assertCount( 1, $found );
		$this->assertStringContainsString( 'frozen', $found[0]['message'] );
	}

	public function test_a_zone_deleted_here_and_changed_in_the_file_is_a_conflict(): void {
		$store    = $this->shop();
		$provider = $this->provider( $store );
		Filters\expectApplied( 'axle_config_sync_providers' )->zeroOrMoreTimes()->andReturn( array( 'woo-shipping' => $provider ) );
		$this->saved['axle_config_sync_settings'] = array( 'rules' => array( 'providers' => array( 'woo-shipping' => true ) ) );
		$directory = new Directory();
		$rules     = new Rules( $directory );
		$state     = new State();
		$engine    = new Engine( $directory, $rules, $state, new Changesets(), new Registry( $rules ) );
		$this->put( 'woo-shipping/india.json', array( 'id' => 'woo-shipping/india', 'value' => $provider->read( 'woo-shipping/india' ) ) );
		$state->synced( array( 'woo-shipping/india' => $engine->row( 'woo-shipping/india' )['hashes'] ), 'export', 1 );

		$store->zone_rows = array_filter( $store->zone_rows, static fn( $zone ) => 'India' !== $zone['name'] );
		$engine->flush();
		$this->assertSame( 'only_in_files', $engine->row( 'woo-shipping/india' )['base_state'] );

		$value                   = $this->read( 'woo-shipping/india.json' );
		$value['value']['order'] = 9;
		$this->put( 'woo-shipping/india.json', $value );
		$engine->flush();
		$this->assertSame( 'conflict', $engine->row( 'woo-shipping/india' )['base_state'] );
	}

	public function test_classes_are_applied_before_the_zones_that_use_them(): void {
		$provider = $this->provider( $this->shop() );
		Filters\expectApplied( 'axle_config_sync_providers' )->zeroOrMoreTimes()->andReturn( array( 'woo-shipping' => $provider ) );
		$this->saved['axle_config_sync_settings'] = array( 'rules' => array( 'providers' => array( 'woo-shipping' => true ) ) );
		$registry = new Registry( new Rules( new Directory() ) );

		$this->assertSame( array( 'woo-shipping/class.heavy', 'woo-shipping/asia' ), $registry->sort( array( 'woo-shipping/asia', 'woo-shipping/class.heavy' ) ) );
	}
}
