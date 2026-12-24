<?php
/**
 * What the tax provider needs from a shop.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Woo;

defined( 'ABSPATH' ) || exit;

/**
 * Tax classes by slug ('' is the standard one) and their rates. Rate IDs never
 * leave the provider.
 */
interface TaxStore {

	/**
	 * Whether WooCommerce is active.
	 *
	 * @return bool
	 */
	public function active(): bool;

	/**
	 * The classes besides the standard one.
	 *
	 * @return array<string, string> Slug => name.
	 */
	public function classes(): array;

	/**
	 * Creates a class.
	 *
	 * @param string $name Name.
	 * @param string $slug Slug.
	 */
	public function create_class( string $name, string $slug ): void;

	/**
	 * Deletes a class and its rates.
	 *
	 * @param string $slug Slug.
	 */
	public function delete_class( string $slug ): void;

	/**
	 * How many rates a class has.
	 *
	 * @param string $slug Slug.
	 * @return int
	 */
	public function count( string $slug ): int;

	/**
	 * The rates of an existing class, in their order.
	 *
	 * @param string $slug Slug.
	 * @return array<int, array> Each with id, country, state, rate, name, priority, compound, shipping, order, postcodes and cities.
	 */
	public function rates( string $slug ): array;

	/**
	 * Inserts or updates a rate with its postcodes and cities.
	 *
	 * @param int    $id   Rate ID, or 0 to insert.
	 * @param string $slug Class slug.
	 * @param array  $rate The fields of rates(), without the ID.
	 * @return int The rate ID.
	 */
	public function save( int $id, string $slug, array $rate ): int;

	/**
	 * Deletes a rate.
	 *
	 * @param int $id Rate ID.
	 */
	public function delete( int $id ): void;
}
