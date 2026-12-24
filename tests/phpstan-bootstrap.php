<?php
/**
 * Constants PHPStan needs to know about, and the parts of WooCommerce the
 * plugin calls. Declarations only; nothing here runs on a site.
 *
 * @package AryanX\Axle\ConfigSync
 */

// phpcs:disable

if ( ! class_exists( 'WC_Data_Store' ) ) {
	class WC_Data_Store {
		/** @return mixed */
		public static function load( string $type ) {}
	}

	class WC_Shipping_Zone {
		/** @param int|null $zone */
		public function __construct( $zone = null ) {}
		/** @return array<int, object> */
		public function get_zone_locations( string $context = 'view' ) {}
		public function get_zone_name( string $context = 'view' ): string {}
		public function get_zone_order( string $context = 'view' ): int {}
		public function set_zone_name( string $name ): void {}
		public function set_zone_order( int $order ): void {}
		/** @param array<int, array{type: string, code: string}> $locations */
		public function set_locations( array $locations = array() ): void {}
		/** @return int */
		public function save() {}
		/** @return int */
		public function add_shipping_method( string $type ) {}
		/** @return bool */
		public function delete_shipping_method( int $instance_id ) {}
	}

	class WC_Shipping_Zones {
		public static function delete_zone( int $zone_id ): void {}
	}

	class WC_Cache_Helper {
		public static function invalidate_cache_group( string $group ): void {}
		public static function get_transient_version( string $group, bool $refresh = false ): string {}
	}

	class WC_Tax {
		/** @return array<int, object> */
		public static function get_tax_rate_classes() {}
		/** @return array<int, object> */
		public static function get_rates_for_tax_class( string $class ) {}
		/** @return array{name: string, slug: string}|\WP_Error */
		public static function create_tax_class( string $name, string $slug = '' ) {}
		/** @return mixed */
		public static function delete_tax_class_by( string $field, string $item ) {}
		public static function format_tax_rate_class( string $class ): string {}
		/** @param array<string, mixed> $rate */
		public static function _insert_tax_rate( array $rate ): int {}
		/** @param array<string, mixed> $rate */
		public static function _update_tax_rate( int $id, array $rate ): void {}
		/** @param string[] $postcodes */
		public static function _update_tax_rate_postcodes( int $id, array $postcodes ): void {}
		/** @param string[] $cities */
		public static function _update_tax_rate_cities( int $id, array $cities ): void {}
		public static function _delete_tax_rate( int $id ): void {}
	}

	/** @return mixed */
	function WC() {}
}
