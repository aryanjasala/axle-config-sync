// Tax rates travel as files between two shops. One database plays both: the first
// shop is exported, wiped and replaced by a different one, then the files are
// applied to it. The outcome is the tax on an amount, not what the tables hold.
const { test, expect, wp, wpEval } = require( './utils' );
const { installFixture, removeFixture, resetSync, readFile, setFileValue } = require( './seed' );
const { installWooCommerce } = require( './woo' );

const SHOP = 'require_once WP_PLUGIN_DIR . "/axle-config-sync/tests/e2e/fixtures/woo-tax.php";';
const ITEMS = [ 'books', 'reduced-rate', 'standard' ].map( ( key ) => `woo-tax/${ key }` );

/** Runs fixture PHP as the admin and returns what it returns. */
const shop = ( call ) => JSON.parse( wpEval( `wp_set_current_user( 1 ); ${ SHOP } echo wp_json_encode( ${ call } );` ) );

const rateIds = () => shop( 'acs_tax_ids()' );

test.describe( 'WooCommerce tax rates', () => {
	test.beforeAll( () => {
		test.setTimeout( 240_000 );
		installFixture();
		resetSync();
		installWooCommerce();
		wp( 'option', 'update', 'axle_config_sync_settings', '{"rules":{"providers":{"woo-tax":true}}}', '--format=json' );
		shop( 'acs_tax_wipe()' );
	} );

	test.afterAll( () => {
		shop( 'acs_tax_wipe()' );
		wp( 'plugin', 'deactivate', 'woocommerce' );
		resetSync();
		removeFixture();
	} );

	test( 'a shop charges the same tax, keeps rate IDs, and can be undone', () => {
		test.setTimeout( 240_000 );
		shop( 'acs_tax_source()' );
		const wanted = shop( 'acs_tax_amounts()' );
		wp( 'axle-config-sync', 'export', ...ITEMS );

		const standard = readFile( 'woo-tax/standard.json' ).value;
		expect( standard.rates[ 1 ].postcodes ).toEqual( [ '90210', '91000...91999' ] );
		expect( standard.rates[ 1 ].cities ).toEqual( [ 'BEVERLY HILLS' ] );
		expect( standard.rates[ 0 ] ).not.toHaveProperty( 'id' );

		shop( 'acs_tax_wipe()' );
		const ids = shop( 'acs_tax_target()' );
		const before = shop( 'acs_tax_amounts()' );
		expect( before ).not.toEqual( wanted );

		const applied = wp( 'axle-config-sync', 'apply', ...ITEMS, '--yes', '--force', '--allow-dangerous' );
		const changeset = applied.match( /change set (\d+)/ )[ 1 ];
		expect( shop( 'acs_tax_amounts()' ) ).toEqual( wanted );
		for ( const id of ids.kept ) {
			expect( rateIds() ).toContain( id );
		}
		for ( const id of ids.removed ) {
			expect( rateIds() ).not.toContain( id );
		}

		const count = rateIds().length;
		expect( wp( 'axle-config-sync', 'apply', ...ITEMS, '--yes', '--allow-dangerous' ) ).toContain( 'Nothing to apply' );
		expect( rateIds().length ).toBe( count );

		wp( 'axle-config-sync', 'undo', changeset );
		expect( shop( 'acs_tax_amounts()' ) ).toEqual( before );
	} );

	test( 'a rate that is not a number blocks its whole class', () => {
		shop( 'acs_tax_wipe()' );
		shop( 'acs_tax_source()' );
		wp( 'axle-config-sync', 'export', 'woo-tax/standard' );
		const value = readFile( 'woo-tax/standard.json' ).value;
		value.rates[ 0 ].rate = '8';
		value.rates[ 3 ].rate = '18,5';
		setFileValue( 'woo-tax/standard', value );
		const before = shop( 'acs_tax_amounts()' );

		wp( 'axle-config-sync', 'apply', 'woo-tax/standard', '--yes', '--allow-dangerous' );

		expect( shop( 'acs_tax_amounts()' ) ).toEqual( before );
	} );
} );
