<?php
/**
 * Tax classes and rates.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Tests\Unit;

use AryanX\Axle\ConfigSync\Providers\WooTax;
use AryanX\Axle\ConfigSync\References;
use AryanX\Axle\ConfigSync\Rules;
use AryanX\Axle\ConfigSync\Secrets;
use AryanX\Axle\ConfigSync\UnsupportedValue;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

require_once __DIR__ . '/FakeTaxStore.php';

final class WooTaxTest extends SyncTestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'current_user_can' )->justReturn( true );
	}

	private static function rate( array $over = array() ): array {
		return array_merge(
			array(
				'country'   => 'US',
				'state'     => 'CA',
				'rate'      => '7.2500',
				'name'      => 'Sales tax',
				'priority'  => 1,
				'compound'  => false,
				'shipping'  => true,
				'order'     => 0,
				'postcodes' => array(),
				'cities'    => array(),
			),
			$over
		);
	}

	private function shop( int $offset = 0 ): FakeTaxStore {
		$store = new FakeTaxStore( $offset );
		$store->create_class( 'Reduced rate', 'reduced-rate' );
		$store->save( 0, '', self::rate( array( 'postcodes' => array( '90210', '90000...90099' ), 'cities' => array( 'BEVERLY HILLS' ), 'order' => 0 ) ) );
		$store->save( 0, '', self::rate( array( 'postcodes' => array( '94016' ), 'rate' => '8.5000', 'order' => 1 ) ) );
		$store->save( 0, '', self::rate( array( 'country' => 'IN', 'state' => '', 'name' => 'GST', 'rate' => '18.0000', 'order' => 2 ) ) );
		$store->save( 0, 'reduced-rate', self::rate( array( 'rate' => '1.0000' ) ) );

		return $store;
	}

	private function copy( WooTax $from, WooTax $to ): void {
		$problems = array();
		foreach ( $from->items() as $id ) {
			$to->write( $id, $to->resolve( $id, $from->read( $id ), new References(), $problems ) );
		}
		$this->assertSame( array(), $problems );
	}

	public function test_one_item_per_class_and_no_ids_in_a_file(): void {
		$tax = new WooTax( $this->shop( 30 ) );

		$this->assertSame( array( 'woo-tax/reduced-rate', 'woo-tax/standard' ), $tax->items() );
		$value = $tax->read( 'woo-tax/standard' );
		$this->assertArrayNotHasKey( 'name', $value );
		$this->assertSame( array( 'BEVERLY HILLS' ), $value['rates'][0]['cities'] );
		$this->assertArrayNotHasKey( 'id', $value['rates'][0] );
		$this->assertSame( 'Reduced rate', $tax->read( 'woo-tax/reduced-rate' )['name'] );
	}

	public function test_copying_keeps_the_ids_of_matching_rates_and_changes_nothing_twice(): void {
		$source = new WooTax( $this->shop() );
		$store  = new FakeTaxStore( 100 );
		$a      = $store->save( 0, '', self::rate( array( 'postcodes' => array( '94016' ), 'rate' => '1.0000' ) ) );
		$gst    = $store->save( 0, '', self::rate( array( 'country' => 'IN', 'state' => '', 'name' => 'GST', 'rate' => '5.0000' ) ) );
		$extra  = $store->save( 0, '', self::rate( array( 'country' => 'FR', 'state' => '' ) ) );
		$tax    = new WooTax( $store );

		$this->copy( $source, $tax );

		$this->assertSame( '8.5000', $store->rows[ $a ]['rate'], 'Matched by its postcode.' );
		$this->assertSame( '18.0000', $store->rows[ $gst ]['rate'] );
		$this->assertArrayNotHasKey( $extra, $store->rows );
		foreach ( $source->items() as $id ) {
			$this->assertEquals( $source->read( $id ), $tax->read( $id ), $id );
		}
		$rows = $store->rows;
		$this->copy( $source, $tax );
		$this->assertSame( $rows, $store->rows );
	}

	public function test_undo_restores_rates_and_removes_a_new_class(): void {
		$source = new WooTax( $this->shop() );
		$store  = new FakeTaxStore( 100 );
		$store->save( 0, '', self::rate( array( 'rate' => '1.0000' ) ) );
		$tax    = new WooTax( $store );
		$before = $tax->read( 'woo-tax/standard' );

		$this->copy( $source, $tax );
		$tax->write( 'woo-tax/standard', $before );
		$tax->write( 'woo-tax/reduced-rate', null );

		$this->assertEquals( $before, $tax->read( 'woo-tax/standard' ) );
		$this->assertSame( array(), $store->class_names );
		$this->assertCount( 1, $store->rows );
	}

	public function test_a_failed_write_leaves_the_rates_as_they_were(): void {
		$store             = $this->shop();
		$tax               = new WooTax( $store );
		$before            = $tax->read( 'woo-tax/standard' );
		$after             = $before;
		$after['rates'][0]['rate'] = '2.0000';
		$after['rates'][]  = array_merge( $after['rates'][0], array( 'country' => 'DE' ) );
		$store->fail_after = 1;

		try {
			$tax->write( 'woo-tax/standard', $after );
			$this->fail( 'Expected a failure.' );
		} catch ( \RuntimeException $e ) {
			$this->assertEquals( $before, $tax->read( 'woo-tax/standard' ) );
		}
	}

	public function test_values_are_put_the_way_woocommerce_stores_them(): void {
		$tax      = new WooTax( $this->shop() );
		$problems = array();

		$value = $tax->resolve(
			'woo-tax/standard',
			array( 'rates' => array( array( 'country' => 'us', 'state' => 'ca', 'rate' => '7.25', 'name' => 'Sales tax', 'priority' => '1', 'compound' => 0, 'shipping' => 1, 'postcodes' => array( ' ab1 ', '*' ), 'cities' => array( 'Pune', 'pune' ) ) ) ),
			new References(),
			$problems
		);

		$this->assertSame( array(), $problems );
		$this->assertSame( array( 'US', 'CA', '7.2500', array( 'AB1' ), array( 'PUNE' ) ), array( $value['rates'][0]['country'], $value['rates'][0]['state'], $value['rates'][0]['rate'], $value['rates'][0]['postcodes'], $value['rates'][0]['cities'] ) );
	}

	/**
	 * @return array<string, array{0: mixed}>
	 */
	public static function bad_files(): array {
		$rate = array( 'country' => 'DE', 'state' => '', 'rate' => '19', 'name' => 'VAT', 'priority' => 1, 'compound' => false, 'shipping' => true, 'postcodes' => array(), 'cities' => array() );

		return array(
			'nothing'          => array( null ),
			'no rates'         => array( array( 'name' => 'x' ) ),
			'comma in a rate'  => array( array( 'rates' => array( array_merge( $rate, array( 'rate' => '19,5' ) ) ) ) ),
			'empty rate'       => array( array( 'rates' => array( array_merge( $rate, array( 'rate' => '' ) ) ) ) ),
			'rate too big'     => array( array( 'rates' => array( array_merge( $rate, array( 'rate' => '1900' ) ) ) ) ),
			'long country'     => array( array( 'rates' => array( array_merge( $rate, array( 'country' => 'DEU' ) ) ) ) ),
			'no country field' => array( array( 'rates' => array( array_diff_key( $rate, array( 'country' => 1 ) ) ) ) ),
		);
	}

	/**
	 * @dataProvider bad_files
	 *
	 * @param mixed $value File value.
	 */
	public function test_a_file_with_a_doubtful_rate_is_blocked_whole( $value ): void {
		$problems = array();

		( new WooTax( $this->shop() ) )->resolve( 'woo-tax/standard', $value, new References(), $problems );

		$this->assertNotEmpty( array_filter( $problems, static fn( $p ) => ! empty( $p['block'] ) ) );
	}

	public function test_a_class_is_not_renamed(): void {
		$tax      = new WooTax( $this->shop() );
		$problems = array();

		$value = $tax->resolve( 'woo-tax/reduced-rate', array( 'name' => 'Lower', 'rates' => array() ), new References(), $problems );

		$this->assertSame( 'Reduced rate', $value['name'] );
		$this->assertFalse( $problems[0]['block'] );
	}

	public function test_a_class_name_used_by_another_slug_blocks(): void {
		$problems = array();

		( new WooTax( $this->shop() ) )->resolve( 'woo-tax/lower', array( 'name' => 'Reduced rate', 'rates' => array() ), new References(), $problems );

		$this->assertTrue( $problems[0]['block'] );
	}

	public function test_a_table_over_the_limit_is_neither_read_nor_written(): void {
		Filters\expectApplied( 'axle_config_sync_woo_tax_limit' )->zeroOrMoreTimes()->andReturn( 2 );
		$store = $this->shop();
		$tax   = new WooTax( $store );

		$value = $tax->read( 'woo-tax/standard' );
		$this->assertSame( array( 'too_large' => 3 ), $value );
		$this->assertNotSame( '', $tax->gate( 'woo-tax/standard', array() ) );
		$this->expectException( UnsupportedValue::class );
		$tax->references( 'woo-tax/standard', $value, new References() );
	}

	public function test_woocommerce_off_is_not_a_deletion(): void {
		$store         = $this->shop();
		$store->active = false;
		$tax           = new WooTax( $store );

		$this->assertSame( array(), $tax->items() );
		$this->assertStringContainsString( 'WooCommerce is not active', $tax->gate( 'woo-tax/standard', array() ) );
	}

	public function test_the_summary_names_what_changes(): void {
		$tax    = new WooTax( $this->shop() );
		$before = $tax->read( 'woo-tax/standard' );
		$after  = $before;
		$after['rates'][2]['rate'] = '12.0000';
		unset( $after['rates'][1] );
		$after['rates'][] = self::rate( array( 'country' => 'DE', 'state' => '', 'name' => 'VAT', 'rate' => '19.0000' ) );

		$this->assertSame( 'Standard rates: GST IN 18% to 12%, VAT DE 19% added, Sales tax US CA 94016 removed', $tax->summary( 'woo-tax/standard', $before, $after ) );
		$this->assertNotSame( '', $tax->danger( 'woo-tax/standard', $before, $after ) );
	}

	public function test_tax_files_hold_no_secrets_whatever_the_class_is_called(): void {
		$this->assertFalse( Secrets::detect( 'woo-tax/private-sales', '/rates/0/name', 'Private sales' ) );
	}

	public function test_off_until_picked(): void {
		$this->assertFalse( Rules::clean( array() )['providers']['woo-tax'] );
	}
}
