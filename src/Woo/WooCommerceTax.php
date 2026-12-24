<?php
/**
 * Tax through WC_Tax.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Woo;

defined( 'ABSPATH' ) || exit;

/**
 * The same WC_Tax calls the WooCommerce tax screen and rate importer make.
 */
final class WooCommerceTax implements TaxStore {

	/**
	 * Whether WooCommerce is active.
	 *
	 * @return bool
	 */
	public function active(): bool {
		return class_exists( '\WC_Tax' );
	}

	/**
	 * The classes besides the standard one.
	 *
	 * @return array<string, string>
	 */
	public function classes(): array {
		$out = array();
		foreach ( (array) \WC_Tax::get_tax_rate_classes() as $class ) {
			$out[ (string) $class->slug ] = (string) $class->name;
		}

		return $out;
	}

	/**
	 * Creates a class.
	 *
	 * @param string $name Name.
	 * @param string $slug Slug.
	 * @throws \RuntimeException When WooCommerce refuses it.
	 */
	public function create_class( string $name, string $slug ): void {
		$result = \WC_Tax::create_tax_class( $name, $slug );
		if ( is_wp_error( $result ) ) {
			throw new \RuntimeException( esc_html( $result->get_error_message() ) );
		}
	}

	/**
	 * Deletes a class and its rates.
	 *
	 * @param string $slug Slug.
	 */
	public function delete_class( string $slug ): void {
		\WC_Tax::delete_tax_class_by( 'slug', $slug );
	}

	/**
	 * How many rates a class has, without loading them.
	 *
	 * @param string $slug Slug.
	 * @return int
	 */
	public function count( string $slug ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A count before loading what may be a very large table; WC_Tax has none.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE tax_rate_class = %s', $wpdb->prefix . 'woocommerce_tax_rates', $slug ) );
	}

	/**
	 * The rates of a class.
	 *
	 * @param string $slug Slug.
	 * @return array<int, array>
	 */
	public function rates( string $slug ): array {
		$rows = array();
		foreach ( (array) \WC_Tax::get_rates_for_tax_class( $slug ) as $rate ) {
			$rows[] = array(
				'id'        => (int) $rate->tax_rate_id,
				'country'   => (string) $rate->tax_rate_country,
				'state'     => (string) $rate->tax_rate_state,
				'rate'      => (string) $rate->tax_rate,
				'name'      => (string) $rate->tax_rate_name,
				'priority'  => (int) $rate->tax_rate_priority,
				'compound'  => (bool) $rate->tax_rate_compound,
				'shipping'  => (bool) $rate->tax_rate_shipping,
				'order'     => (int) $rate->tax_rate_order,
				'postcodes' => array_map( 'strval', (array) ( $rate->postcode ?? array() ) ),
				'cities'    => array_map( 'strval', (array) ( $rate->city ?? array() ) ),
			);
		}
		usort(
			$rows,
			static function ( array $a, array $b ): int {
				return array( $a['order'], $a['id'] ) <=> array( $b['order'], $b['id'] );
			}
		);

		return $rows;
	}

	/**
	 * Inserts or updates a rate.
	 *
	 * @param int    $id   Rate ID, or 0.
	 * @param string $slug Class slug.
	 * @param array  $rate Fields.
	 * @return int
	 * @throws \RuntimeException When the class is unknown or nothing is saved.
	 */
	public function save( int $id, string $slug, array $rate ): int {
		// WC_Tax files a rate of a class it does not know under the standard rates.
		if ( '' !== $slug && \WC_Tax::format_tax_rate_class( $slug ) !== $slug ) {
			/* translators: %s: tax class slug. */
			throw new \RuntimeException( esc_html( sprintf( __( 'WooCommerce does not know the tax class %s.', 'axle-config-sync' ), $slug ) ) );
		}

		$row = array(
			'tax_rate_country'  => $rate['country'],
			'tax_rate_state'    => $rate['state'],
			'tax_rate'          => $rate['rate'],
			'tax_rate_name'     => $rate['name'],
			'tax_rate_priority' => $rate['priority'],
			'tax_rate_compound' => (int) $rate['compound'],
			'tax_rate_shipping' => (int) $rate['shipping'],
			'tax_rate_order'    => $rate['order'],
			'tax_rate_class'    => $slug,
		);
		if ( $id ) {
			\WC_Tax::_update_tax_rate( $id, $row );
		} else {
			$id = (int) \WC_Tax::_insert_tax_rate( $row );
		}
		if ( ! $id ) {
			throw new \RuntimeException( esc_html__( 'WooCommerce did not save a tax rate.', 'axle-config-sync' ) );
		}
		\WC_Tax::_update_tax_rate_postcodes( $id, $rate['postcodes'] );
		\WC_Tax::_update_tax_rate_cities( $id, $rate['cities'] );

		return $id;
	}

	/**
	 * Deletes a rate.
	 *
	 * @param int $id Rate ID.
	 */
	public function delete( int $id ): void {
		\WC_Tax::_delete_tax_rate( $id );
	}
}
