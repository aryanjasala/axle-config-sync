<?php
/**
 * Shipping through WooCommerce's own classes.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Woo;

defined( 'ABSPATH' ) || exit;

/**
 * The same calls the WooCommerce shipping screen makes.
 */
final class WooCommerceShipping implements ShippingStore {

	private const TAXONOMY = 'product_shipping_class';

	/**
	 * Whether WooCommerce is active.
	 *
	 * @return bool
	 */
	public function active(): bool {
		return class_exists( '\WC_Shipping_Zone' ) && class_exists( '\WC_Data_Store' ) && function_exists( 'WC' );
	}

	/**
	 * Shipping classes.
	 *
	 * @return array<int, array{slug: string, name: string, description: string}>
	 */
	public function classes(): array {
		$terms = get_terms(
			array(
				'taxonomy'   => self::TAXONOMY,
				'hide_empty' => false,
			)
		);

		$out = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$out[ (int) $term->term_id ] = array(
				'slug'        => (string) $term->slug,
				'name'        => wp_specialchars_decode( (string) $term->name, ENT_QUOTES ),
				'description' => (string) $term->description,
			);
		}

		return $out;
	}

	/**
	 * Creates or updates a class.
	 *
	 * @param int    $id          Term ID, or 0.
	 * @param string $slug        Slug.
	 * @param string $name        Name.
	 * @param string $description Description.
	 * @throws \RuntimeException When WordPress refuses the term.
	 */
	public function save_class( int $id, string $slug, string $name, string $description ): void {
		$args = array(
			'slug'        => $slug,
			'description' => wp_slash( $description ),
		);

		$result = $id
			? wp_update_term( $id, self::TAXONOMY, array_merge( $args, array( 'name' => wp_slash( $name ) ) ) )
			: wp_insert_term( wp_slash( $name ), self::TAXONOMY, $args );

		if ( is_wp_error( $result ) ) {
			throw new \RuntimeException( esc_html( $result->get_error_message() ) );
		}
		$this->flush();
	}

	/**
	 * Deletes a class.
	 *
	 * @param int $id Term ID.
	 */
	public function delete_class( int $id ): void {
		wp_delete_term( $id, self::TAXONOMY );
		$this->flush();
	}

	/**
	 * Zones.
	 *
	 * @return array<int, array{name: string, order: int, locations: array<int, array{type: string, code: string}>}>
	 */
	public function zones(): array {
		$out = array();
		foreach ( (array) \WC_Data_Store::load( 'shipping-zone' )->get_zones() as $row ) {
			$zone      = new \WC_Shipping_Zone( (int) $row->zone_id );
			$locations = array();
			foreach ( $zone->get_zone_locations( 'edit' ) as $location ) {
				$locations[] = array(
					'type' => (string) $location->type,
					'code' => (string) $location->code,
				);
			}
			$out[ (int) $row->zone_id ] = array(
				'name'      => (string) $zone->get_zone_name( 'edit' ),
				'order'     => (int) $zone->get_zone_order( 'edit' ),
				'locations' => $locations,
			);
		}

		return $out;
	}

	/**
	 * Creates or updates a zone.
	 *
	 * @param int    $id        Zone ID, or 0.
	 * @param string $name      Name.
	 * @param int    $order     Order.
	 * @param array  $locations Locations.
	 * @return int
	 * @throws \RuntimeException When the zone is not saved.
	 */
	public function save_zone( int $id, string $name, int $order, array $locations ): int {
		$zone = new \WC_Shipping_Zone( $id ? $id : null );
		$zone->set_zone_name( $name );
		$zone->set_zone_order( $order );
		$zone->set_locations( $locations );
		$saved = (int) $zone->save();
		if ( ! $saved ) {
			throw new \RuntimeException( esc_html__( 'WooCommerce did not save the shipping zone.', 'axle-config-sync' ) );
		}

		return $saved;
	}

	/**
	 * Changes only the order.
	 *
	 * @param int $id    Zone ID.
	 * @param int $order Order.
	 */
	public function set_zone_order( int $id, int $order ): void {
		$zone = new \WC_Shipping_Zone( $id );
		$zone->set_zone_order( $order );
		$zone->save();
	}

	/**
	 * Deletes a zone.
	 *
	 * @param int $id Zone ID.
	 */
	public function delete_zone( int $id ): void {
		\WC_Shipping_Zones::delete_zone( $id );
	}

	/**
	 * A zone's methods. Read from the table, so that a method whose plugin is
	 * off is still seen.
	 *
	 * @param int $zone_id Zone ID.
	 * @return array<int, array{instance_id: int, type: string, order: int, enabled: bool}>
	 */
	public function methods( int $zone_id ): array {
		$rows = array();
		foreach ( (array) \WC_Data_Store::load( 'shipping-zone' )->get_methods( $zone_id, false ) as $row ) {
			$rows[] = array(
				'instance_id' => (int) $row->instance_id,
				'type'        => (string) $row->method_id,
				'order'       => (int) $row->method_order,
				'enabled'     => (bool) $row->is_enabled,
			);
		}
		usort(
			$rows,
			static function ( array $a, array $b ): int {
				return array( $a['order'], $a['instance_id'] ) <=> array( $b['order'], $b['instance_id'] );
			}
		);

		return $rows;
	}

	/**
	 * Adds a method.
	 *
	 * @param int    $zone_id Zone ID.
	 * @param string $type    Method type.
	 * @return int
	 * @throws \RuntimeException When WooCommerce does not add it.
	 */
	public function add_method( int $zone_id, string $type ): int {
		$zone = new \WC_Shipping_Zone( $zone_id );
		$id   = (int) $zone->add_shipping_method( $type );
		if ( ! $id ) {
			/* translators: %s: shipping method type. */
			throw new \RuntimeException( esc_html( sprintf( __( 'WooCommerce did not add the shipping method %s.', 'axle-config-sync' ), $type ) ) );
		}

		return $id;
	}

	/**
	 * Removes a method.
	 *
	 * @param int $zone_id     Zone ID.
	 * @param int $instance_id Instance ID.
	 */
	public function delete_method( int $zone_id, int $instance_id ): void {
		( new \WC_Shipping_Zone( $zone_id ) )->delete_shipping_method( $instance_id );
	}

	/**
	 * Order and on or off. WooCommerce has no method for these; its screen
	 * writes the row and fires the same action.
	 *
	 * @param int    $zone_id     Zone ID.
	 * @param int    $instance_id Instance ID.
	 * @param string $type        Method type.
	 * @param int    $order       Order.
	 * @param bool   $enabled     Whether it is on.
	 */
	public function set_method_state( int $zone_id, int $instance_id, string $type, int $order, bool $enabled ): void {
		global $wpdb;

		$table = $wpdb->prefix . 'woocommerce_shipping_zone_methods';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- As WC_AJAX::shipping_zone_methods_save_changes does.
		$wpdb->update( $table, array( 'method_order' => $order ), array( 'instance_id' => $instance_id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- As WC_AJAX::shipping_zone_methods_save_changes does.
		if ( $wpdb->update( $table, array( 'is_enabled' => (int) $enabled ), array( 'instance_id' => $instance_id ) ) ) {
			do_action( 'woocommerce_shipping_zone_method_status_toggled', $instance_id, $type, $zone_id, (int) $enabled ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own action.
		}
	}

	/**
	 * Saved settings.
	 *
	 * @param string $type        Method type.
	 * @param int    $instance_id Instance ID.
	 * @return array
	 */
	public function settings( string $type, int $instance_id ): array {
		$settings = get_option( self::option( $type, $instance_id ), array() );

		return is_array( $settings ) ? $settings : array();
	}

	/**
	 * Saves settings, through the filter the method's own save uses.
	 *
	 * @param string $type        Method type.
	 * @param int    $instance_id Instance ID.
	 * @param array  $settings    Settings.
	 */
	public function save_settings( string $type, int $instance_id, array $settings ): void {
		if ( ! $settings ) {
			delete_option( self::option( $type, $instance_id ) );
			return;
		}

		$method = $this->method( $type, $instance_id );
		if ( $method ) {
			$settings = apply_filters( 'woocommerce_shipping_' . $type . '_instance_settings_values', $settings, $method ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter.
		}
		update_option( self::option( $type, $instance_id ), $settings, true );
	}

	/**
	 * Whether a type exists.
	 *
	 * @param string $type Method type.
	 * @return bool
	 */
	public function knows( string $type ): bool {
		return null !== $this->method( $type, 0 );
	}

	/**
	 * A setting cleaned by the method's field.
	 *
	 * @param string $type  Method type.
	 * @param string $key   Setting key; class costs and the no class cost use the cost field.
	 * @param string $value Value.
	 * @return string
	 * @throws \Exception When the method refuses the value.
	 */
	public function clean( string $type, string $key, string $value ): string {
		$method = $this->method( $type, 0 );
		if ( ! $method || '' === $value ) {
			return $value;
		}

		$fields = (array) $method->get_instance_form_fields();
		$name   = 0 === strpos( $key, 'class_cost' ) || 'no_class_cost' === $key ? 'cost' : $key;
		$field  = $fields[ $name ] ?? null;
		// A title is not a setting, and an unchecked box is posted as nothing, so both stay as they are.
		if ( ! is_array( $field ) || in_array( $method->get_field_type( $field ), array( 'title', 'checkbox', 'multiselect' ), true ) ) {
			return $value;
		}

		$cleaned = $method->get_field_value( $name, $field, array( $method->get_field_key( $name ) => wp_slash( $value ) ) );

		return is_scalar( $cleaned ) ? (string) $cleaned : $value;
	}

	/**
	 * Clears the caches.
	 */
	public function flush(): void {
		if ( class_exists( '\WC_Cache_Helper' ) ) {
			\WC_Cache_Helper::invalidate_cache_group( 'shipping_zones' );
			\WC_Cache_Helper::get_transient_version( 'shipping', true );
		}
		if ( function_exists( 'WC' ) && WC()->shipping() ) {
			WC()->shipping()->shipping_classes = array();
		}
	}

	/**
	 * A method object of a type.
	 *
	 * @param string $type        Method type.
	 * @param int    $instance_id Instance ID.
	 * @return object|null
	 */
	private function method( string $type, int $instance_id ): ?object {
		$classes = WC()->shipping()->get_shipping_method_class_names();
		$class   = $classes[ $type ] ?? null;
		if ( is_object( $class ) ) {
			$class = get_class( $class );
		}

		return is_string( $class ) && class_exists( $class ) ? new $class( $instance_id ) : null;
	}

	/**
	 * The option a method keeps its settings in.
	 *
	 * @param string $type        Method type.
	 * @param int    $instance_id Instance ID.
	 * @return string
	 */
	private static function option( string $type, int $instance_id ): string {
		return 'woocommerce_' . $type . '_' . $instance_id . '_settings';
	}
}
