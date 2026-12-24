<?php
/**
 * A small WooCommerce shop for the end-to-end tests: the one the files come
 * from, a different one they are applied to, and what a cart costs in each.
 * Loaded with require from `wp eval`.
 *
 * @package AryanX\Axle\ConfigSync
 */

// phpcs:ignoreFile

function acs_loc( $type, $code ) {
	return array( 'type' => $type, 'code' => $code );
}

function acs_zone( $name, $order, $locations ) {
	$zone = new WC_Shipping_Zone();
	$zone->set_zone_name( $name );
	$zone->set_zone_order( $order );
	$zone->set_locations( $locations );
	$zone->save();

	return $zone;
}

function acs_method( $zone, $type, $settings, $enabled = true ) {
	global $wpdb;
	$id = $zone->add_shipping_method( $type );
	if ( $settings ) {
		update_option( "woocommerce_{$type}_{$id}_settings", $settings );
	}
	if ( ! $enabled ) {
		$wpdb->update( $wpdb->prefix . 'woocommerce_shipping_zone_methods', array( 'is_enabled' => 0 ), array( 'instance_id' => $id ) );
	}

	return $id;
}

function acs_class( $name ) {
	$term = wp_insert_term( $name, 'product_shipping_class' );
	WC()->shipping()->shipping_classes = array();

	return $term['term_id'];
}

/** Removes every zone, method and class, and what this site remembers about them. */
function acs_woo_wipe() {
	foreach ( WC_Data_Store::load( 'shipping-zone' )->get_zones() as $zone ) {
		WC_Shipping_Zones::delete_zone( (int) $zone->zone_id );
	}
	$rest = new WC_Shipping_Zone( 0 );
	foreach ( WC_Data_Store::load( 'shipping-zone' )->get_methods( 0, false ) as $method ) {
		$rest->delete_shipping_method( (int) $method->instance_id );
	}
	foreach ( get_terms( array( 'taxonomy' => 'product_shipping_class', 'hide_empty' => false ) ) as $term ) {
		wp_delete_term( $term->term_id, 'product_shipping_class' );
	}
	WC()->shipping()->shipping_classes = array();
	delete_option( 'axle_config_sync_woo_zones' );
	delete_option( 'axle_config_sync_state' );
}

function acs_woo_source() {
	$heavy = acs_class( 'Heavy' );
	$bulky = acs_class( 'Bulky' );

	$us = acs_zone( 'California', 0, array( acs_loc( 'state', 'US:CA' ), acs_loc( 'postcode', '90000...96999' ) ) );
	acs_method( $us, 'flat_rate', array( 'title' => 'Ground', 'tax_status' => 'taxable', 'cost' => '7.50 * [qty]', "class_cost_$heavy" => '12', "class_cost_$bulky" => '4', 'no_class_cost' => '1', 'type' => 'class' ) );
	acs_method( $us, 'flat_rate', array( 'title' => 'Express', 'tax_status' => 'taxable', 'cost' => '25', 'type' => 'order' ) );
	$eu = acs_zone( 'Europe', 0, array( acs_loc( 'continent', 'EU' ) ) );
	acs_method( $eu, 'flat_rate', array( 'title' => 'Post', 'tax_status' => 'taxable', 'cost' => '5.00', "class_cost_$heavy" => '2', 'type' => 'class' ) );
	acs_method( $eu, 'free_shipping', array( 'title' => 'Free', 'requires' => 'min_amount', 'min_amount' => '50', 'ignore_discounts' => 'no' ) );
	$in = acs_zone( 'India', 0, array( acs_loc( 'country', 'IN' ) ) );
	acs_method( $in, 'local_pickup', array( 'title' => 'Pickup', 'tax_status' => 'none', 'cost' => '0' ) );
	acs_method( $in, 'flat_rate', array( 'title' => 'Courier', 'cost' => '3' ), false );
	acs_method( new WC_Shipping_Zone( 0 ), 'flat_rate', array( 'title' => 'World', 'tax_status' => 'taxable', 'cost' => '30' ) );
}

/** A different setup, with every ID moved along. Returns the IDs to watch. */
function acs_woo_target() {
	for ( $i = 0; $i < 5; $i++ ) {
		$junk = acs_class( "junk$i" );
		wp_delete_term( $junk, 'product_shipping_class' );
		$zone = acs_zone( "junk$i", 9, array() );
		acs_method( $zone, 'flat_rate', array() );
		WC_Shipping_Zones::delete_zone( $zone->get_id() );
	}
	$bulky = acs_class( 'Bulky' );
	acs_method( acs_zone( 'Old island', 0, array( acs_loc( 'country', 'MT' ) ) ), 'flat_rate', array( 'title' => 'Boat', 'cost' => '99' ) );
	$eu   = acs_zone( 'Europe', 1, array( acs_loc( 'country', 'FR' ) ) );
	$free = acs_method( $eu, 'free_shipping', array( 'title' => 'Free', 'requires' => '', 'min_amount' => '0' ) );
	$post = acs_method( $eu, 'flat_rate', array( 'title' => 'Post', 'cost' => '9', "class_cost_$bulky" => '5' ) );
	$shop = acs_method( $eu, 'local_pickup', array( 'title' => 'Shop', 'cost' => '1' ) );
	$in   = acs_zone( 'India', 2, array( acs_loc( 'country', 'IN' ) ) );
	$post_in = acs_method( $in, 'flat_rate', array( 'title' => 'Courier', 'cost' => '8' ) );

	return array( 'kept' => array( $free, $post, $post_in ), 'removed' => array( $shop ) );
}

/** The shipping rates a cart with one product of each class gets, by destination. */
function acs_woo_costs() {
	$products = array();
	foreach ( array( '', 'heavy', 'bulky' ) as $slug ) {
		$term = $slug ? get_term_by( 'slug', $slug, 'product_shipping_class' ) : null;
		if ( $slug && ! $term ) {
			continue;
		}
		$product = new WC_Product_Simple();
		$product->set_name( 'P ' . $slug );
		$product->set_regular_price( '20' );
		if ( $term ) {
			$product->set_shipping_class_id( $term->term_id );
		}
		$product->save();
		$products[] = $product;
	}
	WC()->shipping()->shipping_classes = array();
	WC_Cache_Helper::invalidate_cache_group( 'shipping_zones' );
	if ( ! WC()->cart ) {
		wc_load_cart();
	}

	$out = array();
	foreach ( array( 'FR::75001', 'DE::10115', 'IN:MH:411001', 'US:CA:94016', 'US:NY:10001', 'JP::1000001' ) as $where ) {
		list( $country, $state, $postcode ) = explode( ':', $where );
		$contents = array();
		foreach ( $products as $i => $product ) {
			$contents[ "k$i" ] = array( 'data' => $product, 'quantity' => 2, 'line_total' => 40, 'line_subtotal' => 40, 'product_id' => $product->get_id() );
		}
		$total   = 40 * count( $products );
		$package = array(
			'contents'        => $contents,
			'contents_cost'   => $total,
			'cart_subtotal'   => $total,
			'applied_coupons' => array(),
			'destination'     => array( 'country' => $country, 'state' => $state, 'postcode' => $postcode, 'city' => '', 'address' => '' ),
		);
		$rates   = array();
		foreach ( WC_Shipping_Zones::get_zone_matching_package( $package )->get_shipping_methods( true ) as $method ) {
			if ( 'free_shipping' === $method->id ) {
				$rates[] = 'free:' . $method->get_option( 'requires' ) . ':' . $method->get_option( 'min_amount' );
				continue;
			}
			foreach ( $method->get_rates_for_package( $package ) as $rate ) {
				$rates[] = $rate->get_label() . '=' . number_format( (float) $rate->get_cost(), 2 );
			}
		}
		$out[ $where ] = $rates;
	}

	return $out;
}
