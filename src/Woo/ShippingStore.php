<?php
/**
 * What the shipping provider needs from a shop.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Woo;

defined( 'ABSPATH' ) || exit;

/**
 * Zones, methods and shipping classes, addressed by the IDs of this site. The
 * IDs never leave the provider.
 */
interface ShippingStore {

	/**
	 * Whether WooCommerce is active.
	 *
	 * @return bool
	 */
	public function active(): bool;

	/**
	 * Shipping classes.
	 *
	 * @return array<int, array{slug: string, name: string, description: string}> By term ID.
	 */
	public function classes(): array;

	/**
	 * Creates or updates a class.
	 *
	 * @param int    $id          Term ID, or 0 to create it.
	 * @param string $slug        Slug.
	 * @param string $name        Name.
	 * @param string $description Description.
	 */
	public function save_class( int $id, string $slug, string $name, string $description ): void;

	/**
	 * Deletes a class.
	 *
	 * @param int $id Term ID.
	 */
	public function delete_class( int $id ): void;

	/**
	 * Zones, without the one for locations not covered.
	 *
	 * @return array<int, array{name: string, order: int, locations: array<int, array{type: string, code: string}>}> By zone ID.
	 */
	public function zones(): array;

	/**
	 * Creates or updates a zone.
	 *
	 * @param int    $id        Zone ID, or 0 to create it.
	 * @param string $name      Name.
	 * @param int    $order     Order.
	 * @param array  $locations Locations.
	 * @return int The zone ID.
	 */
	public function save_zone( int $id, string $name, int $order, array $locations ): int;

	/**
	 * Changes only the order of a zone.
	 *
	 * @param int $id    Zone ID.
	 * @param int $order Order.
	 */
	public function set_zone_order( int $id, int $order ): void;

	/**
	 * Deletes a zone and its methods.
	 *
	 * @param int $id Zone ID.
	 */
	public function delete_zone( int $id ): void;

	/**
	 * A zone's methods in their order, including those of inactive plugins.
	 *
	 * @param int $zone_id Zone ID, 0 for locations not covered.
	 * @return array<int, array{instance_id: int, type: string, order: int, enabled: bool}>
	 */
	public function methods( int $zone_id ): array;

	/**
	 * Adds a method.
	 *
	 * @param int    $zone_id Zone ID.
	 * @param string $type    Method type.
	 * @return int Instance ID.
	 */
	public function add_method( int $zone_id, string $type ): int;

	/**
	 * Removes a method and its settings.
	 *
	 * @param int $zone_id     Zone ID.
	 * @param int $instance_id Instance ID.
	 */
	public function delete_method( int $zone_id, int $instance_id ): void;

	/**
	 * Sets a method's order and whether it is on.
	 *
	 * @param int    $zone_id     Zone ID.
	 * @param int    $instance_id Instance ID.
	 * @param string $type        Method type.
	 * @param int    $order       Order.
	 * @param bool   $enabled     Whether it is on.
	 */
	public function set_method_state( int $zone_id, int $instance_id, string $type, int $order, bool $enabled ): void;

	/**
	 * A method's saved settings.
	 *
	 * @param string $type        Method type.
	 * @param int    $instance_id Instance ID.
	 * @return array
	 */
	public function settings( string $type, int $instance_id ): array;

	/**
	 * Saves a method's settings.
	 *
	 * @param string $type        Method type.
	 * @param int    $instance_id Instance ID.
	 * @param array  $settings    Settings, or empty to go back to the defaults.
	 */
	public function save_settings( string $type, int $instance_id, array $settings ): void;

	/**
	 * Whether a method type exists on this site.
	 *
	 * @param string $type Method type.
	 * @return bool
	 */
	public function knows( string $type ): bool;

	/**
	 * A setting cleaned the way the method's settings form cleans it.
	 *
	 * @param string $type  Method type.
	 * @param string $key   Setting key.
	 * @param string $value Value.
	 * @return string
	 * @throws \Exception When the method refuses the value.
	 */
	public function clean( string $type, string $key, string $value ): string;

	/**
	 * Clears WooCommerce's shipping caches.
	 */
	public function flush(): void;
}
