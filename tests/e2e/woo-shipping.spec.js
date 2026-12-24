// Shipping zones travel as files between two shops. One database plays both: the
// first shop is exported, wiped and replaced by a different one, then the files
// are applied to it. The outcome is what a cart costs, not what the tables hold.
const { test, expect, wp, wpEval } = require( './utils' );
const { installFixture, removeFixture, resetSync, readFile, allFileText } = require( './seed' );

const SCREEN = '/wp-admin/options-general.php?page=axle-config-sync';
const SHOP = 'require_once WP_PLUGIN_DIR . "/axle-config-sync/tests/e2e/fixtures/woo-shop.php";';
const ITEMS = [ '_other', 'california', 'class.heavy', 'europe', 'india' ].map( ( key ) => `woo-shipping/${ key }` );

/** Runs fixture PHP as the admin and returns what it returns. */
const shop = ( call ) => JSON.parse( wpEval( `wp_set_current_user( 1 ); ${ SHOP } echo wp_json_encode( ${ call } );` ) );

/** The WooCommerce release that still supports the WordPress of this leg. */
function wooVersion() {
	const [ major, minor ] = wp( 'core', 'version' ).split( '.' ).map( Number );
	if ( major === 6 ) {
		return minor < 8 ? '9.6.3' : '10.4.3';
	}
	return '11.4.1';
}

test.describe( 'WooCommerce shipping', () => {
	test.beforeAll( () => {
		test.setTimeout( 240_000 );
		installFixture();
		resetSync();
		wp( 'plugin', 'install', 'woocommerce', `--version=${ wooVersion() }`, '--force', '--activate' );
		wp( 'transient', 'delete', '_wc_activation_redirect' );
		wp( 'option', 'update', 'axle_config_sync_settings', '{"rules":{"providers":{"woo-shipping":true}}}', '--format=json' );
		shop( 'acs_woo_wipe()' );
	} );

	test.afterAll( () => {
		shop( 'acs_woo_wipe()' );
		wp( 'plugin', 'deactivate', 'woocommerce' );
		resetSync();
		removeFixture();
	} );

	test( 'a shop gets the same cart costs, keeps method IDs, and can be undone', async ( { page } ) => {
		test.setTimeout( 240_000 );
		shop( 'acs_woo_source()' );
		const wanted = shop( 'acs_woo_costs()' );
		wp( 'axle-config-sync', 'export', ...ITEMS, 'woo-shipping/class.bulky' );

		const europe = readFile( 'woo-shipping/europe.json' ).value;
		expect( europe.methods.flat_rate_1.settings[ 'class_cost:heavy' ] ).toBe( '2' );
		expect( allFileText() ).not.toMatch( /instance_id|class_cost_\d/ );

		shop( 'acs_woo_wipe()' );
		const ids = shop( 'acs_woo_target()' );
		const before = shop( 'acs_woo_costs()' );
		expect( before ).not.toEqual( wanted );

		await page.goto( SCREEN );
		await expect( page.locator( '.acs-items tr[data-item="woo-shipping/old-island"]' ) ).toContainText( 'Only on site' );
		for ( const id of [ 'woo-shipping/class.heavy', 'woo-shipping/europe' ] ) {
			await page.locator( `input[name="items[]"][value="${ id }"]` ).check();
		}
		await page.getByLabel( 'Bulk actions' ).selectOption( 'apply' );
		await page.locator( '#acs-bulk-go' ).click();
		const item = page.locator( '.acs-preview-item[data-item="woo-shipping/europe"]' );
		await expect( item ).toContainText( 'Will be applied' );
		await expect( item ).toContainText( 'flat rate 9 to 5.00' );
		await expect( item.locator( '.acs-badge-danger' ) ).toBeVisible();

		// Prices are dangerous, so a plain apply stops.
		let refused = false;
		try {
			wp( 'axle-config-sync', 'apply', ...ITEMS, '--yes', '--force' );
		} catch ( error ) {
			refused = true;
		}
		expect( refused ).toBe( true );
		expect( shop( 'acs_woo_costs()' ) ).toEqual( before );

		const applied = wp( 'axle-config-sync', 'apply', ...ITEMS, '--yes', '--force', '--allow-dangerous' );
		const changeset = applied.match( /change set (\d+)/ )[ 1 ];
		expect( shop( 'acs_woo_costs()' ) ).toEqual( wanted );
		const methods = wp( 'db', 'query', 'SELECT instance_id FROM wp_woocommerce_shipping_zone_methods', '--skip-column-names' ).split( '\n' ).map( Number );
		for ( const id of ids.kept ) {
			expect( methods ).toContain( id );
		}
		for ( const id of ids.removed ) {
			expect( methods ).not.toContain( id );
		}

		expect( wp( 'axle-config-sync', 'apply', ...ITEMS, '--yes', '--allow-dangerous' ) ).toContain( 'Nothing to apply' );

		wp( 'axle-config-sync', 'undo', changeset );
		expect( shop( 'acs_woo_costs()' ) ).toEqual( before );
	} );
} );
