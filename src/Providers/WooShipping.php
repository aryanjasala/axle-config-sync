<?php
/**
 * WooCommerce shipping zones, their methods, and shipping classes.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Providers;

use AryanX\Axle\ConfigSync\Codec;
use AryanX\Axle\ConfigSync\Directory;
use AryanX\Axle\ConfigSync\Marker;
use AryanX\Axle\ConfigSync\Messages;
use AryanX\Axle\ConfigSync\References;
use AryanX\Axle\ConfigSync\Woo\ShippingStore;

defined( 'ABSPATH' ) || exit;

/**
 * One file per zone in woo-shipping/<key>.json, one per shipping class in
 * woo-shipping/class.<slug>.json, and woo-shipping/_other.json for the
 * locations no zone covers.
 *
 * Zones have no slug, so the key comes from the name and is remembered next to
 * the zone ID, which keeps a rename a change. A method is its type and its
 * place among methods of that type, and class costs are keyed by class slug,
 * so no ID of this site goes into a file.
 */
final class WooShipping extends WooBase {

	public const KEYS  = 'axle_config_sync_woo_zones';
	public const OTHER = '_other';

	private const CLASS_PREFIX = 'class.';

	/**
	 * The shop.
	 *
	 * @var ShippingStore
	 */
	private ShippingStore $store;

	/**
	 * The config directory.
	 *
	 * @var Directory
	 */
	private Directory $directory;

	/**
	 * Positions asked for by the zones written in this request, by zone ID.
	 *
	 * @var array<int, int>
	 */
	private array $positions = array();

	/**
	 * Sets up the provider.
	 *
	 * @param ShippingStore $store     The shop.
	 * @param Directory     $directory The config directory.
	 */
	public function __construct( ShippingStore $store, Directory $directory ) {
		$this->store     = $store;
		$this->directory = $directory;
	}

	/**
	 * Whether WooCommerce is active.
	 *
	 * @return bool
	 */
	protected function active(): bool {
		return $this->store->active();
	}

	/**
	 * Short name.
	 *
	 * @return string
	 */
	public function name(): string {
		return 'woo-shipping';
	}

	/**
	 * Name for people.
	 *
	 * @return string
	 */
	public function title(): string {
		return __( 'WooCommerce shipping', 'axle-config-sync' );
	}

	/**
	 * Classes, zones, and the locations not covered.
	 *
	 * @return string[]
	 */
	public function items(): array {
		if ( ! $this->store->active() ) {
			return array();
		}

		$ids = array( 'woo-shipping/' . self::OTHER );
		foreach ( $this->store->classes() as $class ) {
			$ids[] = 'woo-shipping/' . self::CLASS_PREFIX . $class['slug'];
		}
		foreach ( $this->keys() as $key ) {
			$ids[] = 'woo-shipping/' . $key;
		}
		sort( $ids );

		return $ids;
	}

	/**
	 * Whether the zone or class exists.
	 *
	 * @param string $id Item ID.
	 * @return bool
	 */
	public function exists( string $id ): bool {
		return null !== $this->read( $id );
	}

	/**
	 * A zone or class as it goes into the file.
	 *
	 * @param string $id Item ID.
	 * @return array|null
	 */
	public function read( string $id ) {
		if ( ! $this->store->active() ) {
			return null;
		}

		$key = $this->key( $id );
		if ( self::is_class( $key ) ) {
			$class = $this->class_by_slug( substr( $key, strlen( self::CLASS_PREFIX ) ) );

			return $class ? $class[1] : null;
		}

		if ( self::OTHER === $key ) {
			return array( 'methods' => $this->read_methods( 0 ) );
		}

		$zone_id = array_search( $key, $this->keys(), true );
		if ( false === $zone_id ) {
			return null;
		}
		$zone = $this->store->zones()[ $zone_id ];

		return array(
			'name'      => $zone['name'],
			'order'     => $this->position( (int) $zone_id ),
			'locations' => self::sorted_locations( $zone['locations'] ),
			'methods'   => $this->read_methods( (int) $zone_id ),
		);
	}

	/**
	 * Writes a zone or class, or deletes it. A zone is written whole: when a
	 * step fails, it goes back to what it was.
	 *
	 * @param string $id    Item ID.
	 * @param mixed  $value Value, or null to delete.
	 * @throws \Throwable When the shop refuses a step.
	 */
	public function write( string $id, $value ): void {
		$this->assert_can_write( $id );

		$before = $this->read( $id );
		try {
			$this->put( $id, $value );
		} catch ( \Throwable $e ) {
			try {
				$this->put( $id, $before );
			} catch ( \Throwable $ignored ) {
				unset( $ignored );
			}
			throw $e;
		} finally {
			$this->store->flush();
		}
	}

	/**
	 * Checks the whole file, and puts it in the form the shop will keep.
	 *
	 * @param string     $id       Item ID.
	 * @param mixed      $value    File value.
	 * @param References $refs     Reference helper.
	 * @param array      $problems Collects problems.
	 * @return mixed
	 */
	public function resolve( string $id, $value, References $refs, array &$problems ) {
		if ( ! $this->store->active() ) {
			return $value;
		}

		$key = $this->key( $id );
		if ( self::is_class( $key ) ) {
			if ( ! is_array( $value ) || empty( $value['name'] ) ) {
				self::block( $problems, Messages::get( 'woo_bad_value' ) );
				return $value;
			}

			return array(
				'slug'        => substr( $key, strlen( self::CLASS_PREFIX ) ),
				'name'        => sanitize_text_field( (string) $value['name'] ),
				'description' => trim( (string) ( $value['description'] ?? '' ) ),
			);
		}

		$zone = self::OTHER !== $key;
		if ( ! is_array( $value ) || ! is_array( $value['methods'] ?? null ) || ( $zone && ( empty( $value['name'] ) || ! is_array( $value['locations'] ?? null ) ) ) ) {
			self::block( $problems, Messages::get( 'woo_bad_value' ) );
			return $value;
		}

		$methods = $this->resolve_methods( $value['methods'], $problems );
		if ( ! $zone ) {
			return array( 'methods' => $methods );
		}

		$locations = array();
		foreach ( $value['locations'] as $location ) {
			$type = is_array( $location ) ? (string) ( $location['type'] ?? '' ) : '';
			$code = is_array( $location ) ? sanitize_text_field( (string) ( $location['code'] ?? '' ) ) : '';
			if ( ! in_array( $type, array( 'continent', 'country', 'state', 'postcode' ), true ) || '' === $code ) {
				self::block( $problems, Messages::get( 'woo_bad_value' ) );
				continue;
			}
			$locations[] = array(
				'type' => $type,
				'code' => 'postcode' === $type ? strtoupper( $code ) : $code,
			);
		}
		$this->warn_overlap( $key, $locations, $problems );

		return array(
			'name'      => sanitize_text_field( (string) $value['name'] ),
			'order'     => max( 1, (int) ( $value['order'] ?? 1 ) ),
			'locations' => self::sorted_locations( $locations ),
			'methods'   => $methods,
		);
	}

	/**
	 * A zone or method change changes prices; a class's name does not.
	 *
	 * @param string $id     Item ID.
	 * @param mixed  $before Live value.
	 * @param mixed  $after  New value.
	 * @return string
	 */
	public function danger( string $id, $before, $after ): string {
		return self::is_class( $this->key( $id ) ) ? '' : parent::danger( $id, $before, $after );
	}

	/**
	 * The name people know it by.
	 *
	 * @param string $id Item ID.
	 * @return string
	 */
	public function label( string $id ): string {
		if ( self::OTHER === $this->key( $id ) ) {
			return __( 'Locations not covered by your other zones', 'axle-config-sync' );
		}

		$value = $this->read( $id ) ?? $this->file_value( $id );

		return is_array( $value ) && ! empty( $value['name'] ) ? (string) $value['name'] : $this->key( $id );
	}

	/**
	 * Such as "Europe: flat rate 5.00 to 6.00, free shipping added".
	 *
	 * @param string $id     Item ID.
	 * @param mixed  $before Live value.
	 * @param mixed  $after  File value.
	 * @return string
	 */
	public function summary( string $id, $before, $after ): string {
		if ( ! is_array( $after ) || self::is_class( $this->key( $id ) ) ) {
			return '';
		}

		$parts = array();
		$old   = is_array( $before ) ? (array) ( $before['methods'] ?? array() ) : array();
		$new   = (array) ( $after['methods'] ?? array() );
		if ( null === $before ) {
			$parts[] = __( 'new zone', 'axle-config-sync' );
		} elseif ( isset( $after['name'], $before['name'] ) && $after['name'] !== $before['name'] ) {
			/* translators: %s: old zone name. */
			$parts[] = sprintf( __( 'renamed from %s', 'axle-config-sync' ), $before['name'] );
		}
		if ( null !== $before && isset( $after['locations'] ) && ! Codec::same( $before['locations'] ?? array(), $after['locations'] ) ) {
			$parts[] = __( 'locations changed', 'axle-config-sync' );
		}
		if ( null !== $before && isset( $after['order'], $before['order'] ) && (int) $after['order'] !== (int) $before['order'] ) {
			$parts[] = __( 'priority changed', 'axle-config-sync' );
		}

		foreach ( $new as $method_key => $method ) {
			$label = self::method_label( (string) $method_key );
			$cost  = (string) ( $method['settings']['cost'] ?? '' );
			if ( ! isset( $old[ $method_key ] ) ) {
				if ( null === $before ) {
					$parts[] = trim( $label . ' ' . $cost );
				} else {
					/* translators: %s: shipping method. */
					$parts[] = sprintf( __( '%s added', 'axle-config-sync' ), $label );
				}
				continue;
			}
			$was = (string) ( $old[ $method_key ]['settings']['cost'] ?? '' );
			if ( $was !== $cost ) {
				/* translators: 1: shipping method, 2: old cost, 3: new cost. */
				$parts[] = sprintf( __( '%1$s %2$s to %3$s', 'axle-config-sync' ), $label, '' === $was ? '0' : $was, '' === $cost ? '0' : $cost );
			} elseif ( (bool) ( $old[ $method_key ]['enabled'] ?? true ) !== (bool) ( $method['enabled'] ?? true ) ) {
				/* translators: %s: shipping method. */
				$parts[] = sprintf( empty( $method['enabled'] ) ? __( '%s turned off', 'axle-config-sync' ) : __( '%s turned on', 'axle-config-sync' ), $label );
			} elseif ( ! Codec::same( $old[ $method_key ]['settings'] ?? array(), $method['settings'] ?? array() ) ) {
				/* translators: %s: shipping method. */
				$parts[] = sprintf( __( '%s settings changed', 'axle-config-sync' ), $label );
			}
		}
		foreach ( array_keys( array_diff_key( $old, $new ) ) as $method_key ) {
			/* translators: %s: shipping method. */
			$parts[] = sprintf( __( '%s removed', 'axle-config-sync' ), self::method_label( (string) $method_key ) );
		}

		return $parts ? $this->label( $id ) . ': ' . implode( ', ', $parts ) : '';
	}

	/**
	 * Records which zone each key belongs to, so a later rename keeps the key.
	 * Runs after an export and an apply.
	 */
	public function remember(): void {
		if ( $this->store->active() ) {
			update_option( self::KEYS, $this->keys(), false );
		}
	}

	/**
	 * Whether a key is a shipping class.
	 *
	 * @param string $key Key.
	 * @return bool
	 */
	public static function is_class( string $key ): bool {
		return 0 === strpos( $key, self::CLASS_PREFIX );
	}

	/**
	 * The key of every zone: the remembered one, else the key of the file with
	 * the same name, else one made from the name.
	 *
	 * @return array<int, string> By zone ID.
	 */
	private function keys(): array {
		$zones = $this->store->zones();
		uksort(
			$zones,
			static function ( int $a, int $b ) use ( $zones ): int {
				return array( $zones[ $a ]['order'], $a ) <=> array( $zones[ $b ]['order'], $b );
			}
		);

		$saved = get_option( self::KEYS, array() );
		$saved = is_array( $saved ) ? $saved : array();
		$keys  = array();
		foreach ( $zones as $id => $zone ) {
			if ( isset( $saved[ $id ] ) && ! in_array( $saved[ $id ], $keys, true ) ) {
				$keys[ $id ] = (string) $saved[ $id ];
			}
		}

		// Files are only needed for a zone this site does not know yet.
		$files = count( $keys ) < count( $zones ) ? $this->zone_files() : array();
		$names = array_count_values( array_column( $zones, 'name' ) );
		foreach ( $zones as $id => $zone ) {
			if ( isset( $keys[ $id ] ) ) {
				continue;
			}
			$same = array();
			foreach ( $files as $key => $file ) {
				if ( ( $file['name'] ?? null ) === $zone['name'] && ! in_array( $key, $keys, true ) ) {
					$same[ $key ] = $file;
				}
			}
			if ( 1 === count( $same ) && 1 === $names[ $zone['name'] ] ) {
				$keys[ $id ] = (string) array_key_first( $same );
				continue;
			}
			foreach ( $same as $key => $file ) {
				if ( Codec::same( self::sorted_locations( (array) ( $file['locations'] ?? array() ) ), self::sorted_locations( $zone['locations'] ) ) ) {
					$keys[ $id ] = (string) $key;
					break;
				}
			}
		}

		foreach ( $zones as $id => $zone ) {
			if ( isset( $keys[ $id ] ) ) {
				continue;
			}
			$base = sanitize_title( $zone['name'] );
			if ( '' === $base || false !== strpos( $base, '%' ) ) {
				$base = 'zone-' . substr( md5( $zone['name'] ), 0, 8 );
			}
			if ( $names[ $zone['name'] ] > 1 ) {
				$base .= '-' . substr( md5( (string) wp_json_encode( self::sorted_locations( $zone['locations'] ) ) ), 0, 6 );
			}
			$key = $base;
			$n   = 1;
			while ( self::OTHER === $key || in_array( $key, $keys, true ) ) {
				$key = $base . '-' . ( ++$n );
			}
			$keys[ $id ] = $key;
		}

		return $keys;
	}

	/**
	 * The values of the zone files.
	 *
	 * @return array<string, array> By key.
	 */
	private function zone_files(): array {
		$out = array();
		foreach ( $this->directory->files() as $relative ) {
			$id  = $this->id_for_file( $relative );
			$key = null === $id ? '' : $this->key( $id );
			if ( '' === $key || self::OTHER === $key || self::is_class( $key ) ) {
				continue;
			}
			$value = $this->file_value( (string) $id );
			if ( is_array( $value ) ) {
				$out[ $key ] = $value;
			}
		}

		return $out;
	}

	/**
	 * The value in an item's file.
	 *
	 * @param string $id Item ID.
	 * @return mixed
	 */
	private function file_value( string $id ) {
		$data = $this->directory->read_json( $this->file( $id ) );

		return $data['value'] ?? null;
	}

	/**
	 * Where a zone comes in the order zones are tried, from 1. The numbers
	 * WooCommerce stores are often tied, and it then goes by ID.
	 *
	 * @param int $zone_id Zone ID.
	 * @return int
	 */
	private function position( int $zone_id ): int {
		return (int) array_search( $zone_id, $this->ordered_zones(), true ) + 1;
	}

	/**
	 * Zone IDs in the order WooCommerce tries them.
	 *
	 * @return int[]
	 */
	private function ordered_zones(): array {
		$zones = $this->store->zones();
		$ids   = array_keys( $zones );
		usort(
			$ids,
			static function ( int $a, int $b ) use ( $zones ): int {
				return array( $zones[ $a ]['order'], $a ) <=> array( $zones[ $b ]['order'], $b );
			}
		);

		return $ids;
	}

	/**
	 * Gives every zone its own order number: a written zone the position its
	 * file asks for, the others the order they were in.
	 */
	private function reorder(): void {
		$zones = $this->store->zones();
		$sort  = array();
		foreach ( $this->ordered_zones() as $index => $id ) {
			$sort[ $id ] = isset( $this->positions[ $id ] ) ? array( $this->positions[ $id ], 0, $index ) : array( $index + 1, 1, $index );
		}
		asort( $sort );

		$order = 0;
		foreach ( array_keys( $sort ) as $id ) {
			++$order;
			if ( $zones[ $id ]['order'] !== $order ) {
				$this->store->set_zone_order( $id, $order );
			}
		}
	}

	/**
	 * A zone's methods as they go into the file.
	 *
	 * @param int $zone_id Zone ID.
	 * @return array<string, array>
	 */
	private function read_methods( int $zone_id ): array {
		$slugs = array();
		foreach ( $this->store->classes() as $id => $class ) {
			$slugs[ $id ] = $class['slug'];
		}

		$out   = array();
		$seen  = array();
		$order = 0;
		foreach ( $this->store->methods( $zone_id ) as $row ) {
			$type          = $row['type'];
			$seen[ $type ] = ( $seen[ $type ] ?? 0 ) + 1;
			$settings      = array();
			foreach ( $this->store->settings( $type, $row['instance_id'] ) as $key => $value ) {
				if ( preg_match( '/^class_cost_(.+)$/', (string) $key, $match ) ) {
					if ( isset( $slugs[ $match[1] ] ) ) {
						$key = 'class_cost:' . $slugs[ $match[1] ];
					} elseif ( ctype_digit( $match[1] ) && ! in_array( $match[1], $slugs, true ) ) {
						// A cost left behind by a deleted class. WooCommerce never reads it.
						continue;
					}
				}
				$settings[ $key ] = $value;
			}

			$out[ $type . '_' . $seen[ $type ] ] = array(
				'type'     => $type,
				'enabled'  => $row['enabled'],
				'order'    => ++$order,
				'settings' => $this->filter_settings( $settings, $type, $zone_id, 'read' ),
			);
		}

		return $out;
	}

	/**
	 * Checks and cleans the methods of a file.
	 *
	 * @param array $methods  Methods.
	 * @param array $problems Collects problems.
	 * @return array<string, array>
	 */
	private function resolve_methods( array $methods, array &$problems ): array {
		$slugs = array_column( $this->store->classes(), 'slug' );
		$list  = array();
		$index = 0;
		foreach ( $methods as $method ) {
			if ( ! is_array( $method ) || empty( $method['type'] ) || ! is_array( $method['settings'] ?? null ) ) {
				self::block( $problems, Messages::get( 'woo_bad_value' ) );
				continue;
			}
			$list[] = array( (int) ( $method['order'] ?? 0 ), $index++, $method );
		}
		sort( $list );

		$out  = array();
		$seen = array();
		foreach ( $list as $position => $entry ) {
			$method = $entry[2];
			$type   = (string) $method['type'];
			if ( ! $this->store->knows( $type ) ) {
				self::block( $problems, Messages::get( 'woo_method_missing', $type ) );
			}

			$settings = array();
			foreach ( $method['settings'] as $key => $value ) {
				$key = (string) $key;
				if ( 0 === strpos( $key, 'class_cost:' ) && ! in_array( substr( $key, 11 ), $slugs, true ) ) {
					$problems[] = array(
						'type'    => 'woo',
						'message' => Messages::get( 'woo_class_missing', substr( $key, 11 ) ),
						'block'   => true,
						'pending' => 'woo-shipping/' . self::CLASS_PREFIX . substr( $key, 11 ),
					);
				}
				if ( ! $value instanceof Marker && is_scalar( $value ) ) {
					try {
						$field = 0 === strpos( $key, 'class_cost:' ) ? 'class_cost' : $key;
						$value = $this->store->clean( $type, $field, (string) $value );
					} catch ( \Exception $e ) {
						self::block( $problems, Messages::get( 'woo_bad_setting', $type, $key, $e->getMessage() ) );
					}
				}
				$settings[ $key ] = $value;
			}

			$seen[ $type ]                       = ( $seen[ $type ] ?? 0 ) + 1;
			$out[ $type . '_' . $seen[ $type ] ] = array(
				'type'     => $type,
				'enabled'  => ! empty( $method['enabled'] ),
				'order'    => $position + 1,
				'settings' => $settings,
			);
		}

		return $out;
	}

	/**
	 * Settings after the filter extensions use to swap their own IDs.
	 *
	 * @param array  $settings  Settings.
	 * @param string $type      Method type.
	 * @param int    $zone_id   Zone ID on this site, 0 for locations not covered.
	 * @param string $direction read (site to file) or write (file to site).
	 * @return array
	 */
	private function filter_settings( array $settings, string $type, int $zone_id, string $direction ): array {
		/**
		 * Filters a shipping method's settings on their way between the shop and
		 * a file. An extension that keeps IDs of its own in them swaps them here:
		 * for names when reading, and back when writing.
		 *
		 * @param array  $settings  Settings.
		 * @param string $type      Method type, such as flat_rate.
		 * @param int    $zone_id   Zone ID on this site.
		 * @param string $direction read or write.
		 */
		return (array) apply_filters( 'axle_config_sync_woo_shipping_method_settings', $settings, $type, $zone_id, $direction );
	}

	/**
	 * Writes without rollback.
	 *
	 * @param string $id    Item ID.
	 * @param mixed  $value Value, or null.
	 * @throws \RuntimeException When the shop refuses a step.
	 */
	private function put( string $id, $value ): void {
		$key = $this->key( $id );
		if ( self::is_class( $key ) ) {
			$slug  = substr( $key, strlen( self::CLASS_PREFIX ) );
			$class = $this->class_by_slug( $slug );
			if ( null === $value ) {
				if ( $class ) {
					$this->store->delete_class( $class[0] );
				}
				return;
			}
			$this->store->save_class( $class ? $class[0] : 0, $slug, (string) $value['name'], (string) ( $value['description'] ?? '' ) );
			return;
		}

		if ( self::OTHER === $key ) {
			$this->put_methods( 0, (array) ( $value['methods'] ?? array() ) );
			return;
		}

		$zone_id = (int) array_search( $key, $this->keys(), true );
		if ( null === $value ) {
			if ( $zone_id ) {
				$this->store->delete_zone( $zone_id );
				unset( $this->positions[ $zone_id ] );
			}
			return;
		}

		$order   = $zone_id ? $this->store->zones()[ $zone_id ]['order'] : (int) $value['order'];
		$zone_id = $this->store->save_zone( $zone_id, (string) $value['name'], $order, (array) $value['locations'] );

		// Remembered at once, so the next step finds the zone by its key.
		$saved             = get_option( self::KEYS, array() );
		$saved             = is_array( $saved ) ? array_diff( $saved, array( $key ) ) : array();
		$saved[ $zone_id ] = $key;
		update_option( self::KEYS, $saved, false );

		$this->positions[ $zone_id ] = (int) $value['order'];
		$this->put_methods( $zone_id, (array) $value['methods'] );
		$this->reorder();
	}

	/**
	 * Updates methods in place, by type and position, so their instance IDs
	 * stay: open carts and other plugins refer to them.
	 *
	 * @param int   $zone_id Zone ID.
	 * @param array $methods Methods from a file.
	 * @throws \RuntimeException When a class is missing.
	 */
	private function put_methods( int $zone_id, array $methods ): void {
		$live = array();
		$seen = array();
		foreach ( $this->store->methods( $zone_id ) as $row ) {
			$seen[ $row['type'] ] = ( $seen[ $row['type'] ] ?? 0 ) + 1;

			$live[ $row['type'] . '_' . $seen[ $row['type'] ] ] = $row['instance_id'];
		}

		// Extra ones go first, so the new ones are not counted behind them.
		foreach ( array_diff_key( $live, $methods ) as $instance_id ) {
			$this->store->delete_method( $zone_id, $instance_id );
		}

		$ids = array();
		foreach ( $this->store->classes() as $id => $class ) {
			$ids[ $class['slug'] ] = $id;
		}

		uasort(
			$methods,
			static function ( array $a, array $b ): int {
				return (int) $a['order'] <=> (int) $b['order'];
			}
		);
		foreach ( $methods as $method_key => $method ) {
			$type        = (string) $method['type'];
			$instance_id = $live[ $method_key ] ?? $this->store->add_method( $zone_id, $type );

			$settings = array();
			foreach ( $this->filter_settings( (array) $method['settings'], $type, $zone_id, 'write' ) as $key => $value ) {
				if ( 0 === strpos( (string) $key, 'class_cost:' ) ) {
					$slug = substr( (string) $key, 11 );
					if ( ! isset( $ids[ $slug ] ) ) {
						throw new \RuntimeException( esc_html( Messages::get( 'woo_class_missing', $slug ) ) );
					}
					$key = 'class_cost_' . $ids[ $slug ];
				}
				$settings[ $key ] = $value;
			}

			$this->store->save_settings( $type, $instance_id, $settings );
			$this->store->set_method_state( $zone_id, $instance_id, $type, (int) $method['order'], ! empty( $method['enabled'] ) );
		}
	}

	/**
	 * Warns about zones only this site has that take the same places.
	 *
	 * @param string $key       Zone key.
	 * @param array  $locations Locations in the file.
	 * @param array  $problems  Collects warnings.
	 */
	private function warn_overlap( string $key, array $locations, array &$problems ): void {
		$files = $this->zone_files();
		$zones = $this->store->zones();
		foreach ( $this->keys() as $zone_id => $other ) {
			if ( $other === $key || isset( $files[ $other ] ) ) {
				continue;
			}
			$shared = array_intersect( array_column( $locations, 'code' ), array_column( $zones[ $zone_id ]['locations'], 'code' ) );
			if ( $shared ) {
				$problems[] = array(
					'type'    => 'woo',
					'message' => Messages::get( 'woo_zone_overlap', $zones[ $zone_id ]['name'], implode( ', ', $shared ) ),
					'block'   => false,
				);
			}
		}
	}

	/**
	 * A class by slug.
	 *
	 * @param string $slug Slug.
	 * @return array{0: int, 1: array}|null ID and class.
	 */
	private function class_by_slug( string $slug ): ?array {
		foreach ( $this->store->classes() as $id => $class ) {
			if ( $class['slug'] === $slug ) {
				return array( (int) $id, $class );
			}
		}

		return null;
	}

	/**
	 * Locations in one order, since WooCommerce keeps none.
	 *
	 * @param array $locations Locations.
	 * @return array<int, array{type: string, code: string}>
	 */
	private static function sorted_locations( array $locations ): array {
		$out = array();
		foreach ( $locations as $location ) {
			$out[] = array(
				'type' => (string) ( $location['type'] ?? '' ),
				'code' => (string) ( $location['code'] ?? '' ),
			);
		}
		usort(
			$out,
			static function ( array $a, array $b ): int {
				return array( $a['type'], $a['code'] ) <=> array( $b['type'], $b['code'] );
			}
		);

		return $out;
	}

	/**
	 * "flat rate", or "flat rate 2" for the second one.
	 *
	 * @param string $method_key Such as flat_rate_2.
	 * @return string
	 */
	private static function method_label( string $method_key ): string {
		$at = (int) strrpos( $method_key, '_' );
		$n  = (int) substr( $method_key, $at + 1 );

		return str_replace( '_', ' ', substr( $method_key, 0, $at ) ) . ( $n > 1 ? ' ' . $n : '' );
	}
}
