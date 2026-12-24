<?php
/**
 * WooCommerce's shipping tables, in memory.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Tests\Unit;

use AryanX\Axle\ConfigSync\Woo\ShippingStore;

/**
 * Behaves like WooCommerce where the provider depends on it: IDs only go up, a
 * deleted method takes its settings along, a new method is enabled, and a
 * price that is not a number is refused.
 */
final class FakeShippingStore implements ShippingStore {

	public bool $active = true;

	public array $class_rows = array();

	public array $zone_rows = array();

	public array $method_rows = array();

	public array $option_rows = array();

	public array $known = array( 'flat_rate', 'free_shipping', 'local_pickup', 'acme' );

	public string $fail_on = '';

	private int $next = 1;

	public function __construct( int $offset = 0 ) {
		$this->next = 1 + $offset;
	}

	public function active(): bool {
		return $this->active;
	}

	public function classes(): array {
		return $this->class_rows;
	}

	public function save_class( int $id, string $slug, string $name, string $description ): void {
		$this->class_rows[ $id ? $id : $this->next++ ] = compact( 'slug', 'name', 'description' );
	}

	public function delete_class( int $id ): void {
		unset( $this->class_rows[ $id ] );
	}

	public function zones(): array {
		return $this->zone_rows;
	}

	public function save_zone( int $id, string $name, int $order, array $locations ): int {
		$id                     = $id ? $id : $this->next++;
		$this->zone_rows[ $id ] = compact( 'name', 'order', 'locations' );

		return $id;
	}

	public function set_zone_order( int $id, int $order ): void {
		$this->zone_rows[ $id ]['order'] = $order;
	}

	public function delete_zone( int $id ): void {
		foreach ( $this->methods( $id ) as $row ) {
			$this->delete_method( $id, $row['instance_id'] );
		}
		unset( $this->zone_rows[ $id ] );
	}

	public function methods( int $zone_id ): array {
		$rows = array();
		foreach ( $this->method_rows as $iid => $row ) {
			if ( $row['zone'] === $zone_id ) {
				$rows[] = array(
					'instance_id' => $iid,
					'type'        => $row['type'],
					'order'       => $row['order'],
					'enabled'     => $row['enabled'],
				);
			}
		}
		usort(
			$rows,
			static function ( array $a, array $b ): int {
				return array( $a['order'], $a['instance_id'] ) <=> array( $b['order'], $b['instance_id'] );
			}
		);

		return $rows;
	}

	public function add_method( int $zone_id, string $type ): int {
		if ( $type === $this->fail_on ) {
			throw new \RuntimeException( 'Could not add.' );
		}
		$iid                       = $this->next++;
		$this->method_rows[ $iid ] = array(
			'zone'    => $zone_id,
			'type'    => $type,
			'order'   => count( $this->methods( $zone_id ) ) + 1,
			'enabled' => true,
		);

		return $iid;
	}

	public function delete_method( int $zone_id, int $instance_id ): void {
		unset( $this->method_rows[ $instance_id ], $this->option_rows[ $instance_id ] );
	}

	public function set_method_state( int $zone_id, int $instance_id, string $type, int $order, bool $enabled ): void {
		$this->method_rows[ $instance_id ]['order']   = $order;
		$this->method_rows[ $instance_id ]['enabled'] = $enabled;
	}

	public function settings( string $type, int $instance_id ): array {
		return $this->option_rows[ $instance_id ] ?? array();
	}

	public function save_settings( string $type, int $instance_id, array $settings ): void {
		if ( $settings ) {
			$this->option_rows[ $instance_id ] = $settings;
		} else {
			unset( $this->option_rows[ $instance_id ] );
		}
	}

	public function knows( string $type ): bool {
		return in_array( $type, $this->known, true );
	}

	public function clean( string $type, string $key, string $value ): string {
		if ( 'cost' === $key || 0 === strpos( $key, 'class_cost' ) || 'min_amount' === $key ) {
			$value = str_replace( array( '$', ',' ), array( '', '.' ), trim( $value ) );
			if ( '' !== $value && ! preg_match( '/^[0-9. *+\-\[\]a-z_="]+$/', $value ) ) {
				throw new \InvalidArgumentException( 'Not a price.' );
			}
		}

		return $value;
	}

	public function flush(): void {}
}
