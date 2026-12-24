<?php
/**
 * Tax rates for the end-to-end tests: the shop the files come from and a
 * different one they are applied to. Loaded with require from `wp eval`.
 *
 * @package AryanX\Axle\ConfigSync
 */

// phpcs:ignoreFile

function acs_rate( $class, $country, $state, $rate, $name, $priority = 1, $postcodes = array(), $cities = array(), $compound = 0, $order = 0 ) {
	$id = WC_Tax::_insert_tax_rate(
		array(
			'tax_rate_country'  => $country,
			'tax_rate_state'    => $state,
			'tax_rate'          => $rate,
			'tax_rate_name'     => $name,
			'tax_rate_priority' => $priority,
			'tax_rate_compound' => $compound,
			'tax_rate_shipping' => 1,
			'tax_rate_order'    => $order,
			'tax_rate_class'    => $class,
		)
	);
	WC_Tax::_update_tax_rate_postcodes( $id, $postcodes );
	WC_Tax::_update_tax_rate_cities( $id, $cities );

	return $id;
}

/** Removes every rate and every class. */
function acs_tax_wipe() {
	global $wpdb;
	foreach ( $wpdb->get_col( "SELECT tax_rate_id FROM {$wpdb->prefix}woocommerce_tax_rates" ) as $id ) {
		WC_Tax::_delete_tax_rate( $id );
	}
	foreach ( WC_Tax::get_tax_class_slugs() as $slug ) {
		WC_Tax::delete_tax_class_by( 'slug', $slug );
	}
	delete_option( 'axle_config_sync_state' );
}

function acs_tax_source() {
	WC_Tax::create_tax_class( 'Reduced rate', 'reduced-rate' );
	WC_Tax::create_tax_class( 'Books', 'books' );
	acs_rate( '', 'US', 'CA', '7.2500', 'Sales tax', 1, array(), array(), 0, 0 );
	acs_rate( '', 'US', 'CA', '9.5000', 'Sales tax', 1, array( '90210', '91000...91999' ), array( 'BEVERLY HILLS' ), 0, 1 );
	acs_rate( '', 'US', 'CA', '1.0000', 'District', 2, array( '940*' ), array(), 1, 2 );
	acs_rate( '', 'IN', '', '18.0000', 'GST', 1, array(), array(), 0, 3 );
	acs_rate( 'reduced-rate', 'IN', '', '5.0000', 'GST', 1 );
	acs_rate( 'books', 'DE', '', '7.0000', 'VAT', 1 );
}

/** Other classes, other rates, and IDs moved along. Returns the rate IDs to watch. */
function acs_tax_target() {
	for ( $i = 0; $i < 9; $i++ ) {
		WC_Tax::_delete_tax_rate( acs_rate( '', 'ZZ', '', '1.0000', 'junk' ) );
	}
	WC_Tax::create_tax_class( 'Reduced rate', 'reduced-rate' );
	$gst   = acs_rate( '', 'IN', '', '12.0000', 'GST', 1, array(), array(), 0, 0 );
	$state = acs_rate( '', 'US', 'CA', '6.0000', 'Sales tax', 1, array(), array(), 0, 1 );
	$old   = acs_rate( '', 'FR', '', '20.0000', 'TVA', 1, array(), array(), 0, 2 );
	acs_rate( 'reduced-rate', 'IN', '', '3.0000', 'GST', 1 );

	return array( 'kept' => array( $gst, $state ), 'removed' => array( $old ) );
}

function acs_tax_ids() {
	global $wpdb;

	return array_map( 'intval', $wpdb->get_col( "SELECT tax_rate_id FROM {$wpdb->prefix}woocommerce_tax_rates" ) );
}

/** The tax on 100, by class and address. */
function acs_tax_amounts() {
	WC_Cache_Helper::invalidate_cache_group( 'taxes' );
	$out = array();
	foreach ( array( '', 'reduced-rate', 'books' ) as $class ) {
		foreach ( array( 'US:CA:90001:LA', 'US:CA:90210:BEVERLY HILLS', 'US:CA:94016:DALY CITY', 'IN:MH:411001:PUNE', 'DE::10115:BERLIN', 'FR::75001:PARIS' ) as $where ) {
			list( $country, $state, $postcode, $city ) = explode( ':', $where );
			$rates = WC_Tax::find_rates( array( 'country' => $country, 'state' => $state, 'postcode' => $postcode, 'city' => $city, 'tax_class' => $class ) );

			$out[ "$class|$where" ] = number_format( array_sum( WC_Tax::calc_exclusive_tax( 100, $rates ) ), 4 );
		}
	}

	return $out;
}
