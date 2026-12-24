<?php
/**
 * WooCommerce's tax tables, in memory.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Tests\Unit;

use AryanX\Axle\ConfigSync\Woo\TaxStore;

/**
 * Behaves like WooCommerce where the provider depends on it: rate IDs only go
 * up, and a rate saved for a class that does not exist lands in the standard
 * rates.
 */
final class FakeTaxStore implements TaxStore {

	public bool $active = true;

	public array $class_names = array();

	public array $rows = array();

	public int $fail_after = -1;

	private int $next = 1;

	public function __construct( int $offset = 0 ) {
		$this->next = 1 + $offset;
	}

	public function active(): bool {
		return $this->active;
	}

	public function classes(): array {
		return $this->class_names;
	}

	public function create_class( string $name, string $slug ): void {
		if ( in_array( $name, $this->class_names, true ) ) {
			throw new \RuntimeException( 'Tax class already exists' );
		}
		$this->class_names[ $slug ] = $name;
	}

	public function delete_class( string $slug ): void {
		unset( $this->class_names[ $slug ] );
		$this->rows = array_filter( $this->rows, static fn( $row ) => $row['class'] !== $slug );
	}

	public function count( string $slug ): int {
		return count( $this->rates( $slug ) );
	}

	public function rates( string $slug ): array {
		$rows = array();
		foreach ( $this->rows as $id => $row ) {
			if ( $row['class'] === $slug ) {
				$rows[] = array( 'id' => $id ) + $row;
			}
		}
		usort( $rows, static fn( $a, $b ) => array( $a['order'], $a['id'] ) <=> array( $b['order'], $b['id'] ) );

		return $rows;
	}

	public function save( int $id, string $slug, array $rate ): int {
		if ( 0 === $this->fail_after-- ) {
			throw new \RuntimeException( 'Could not save.' );
		}
		$id                = $id ? $id : $this->next++;
		$this->rows[ $id ] = array( 'class' => isset( $this->class_names[ $slug ] ) ? $slug : '' ) + $rate;

		return $id;
	}

	public function delete( int $id ): void {
		unset( $this->rows[ $id ] );
	}
}
