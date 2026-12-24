<?php
/**
 * WooCommerce tax classes and rates.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Providers;

use AryanX\Axle\ConfigSync\Codec;
use AryanX\Axle\ConfigSync\Messages;
use AryanX\Axle\ConfigSync\References;
use AryanX\Axle\ConfigSync\UnsupportedValue;
use AryanX\Axle\ConfigSync\Woo\TaxStore;

defined( 'ABSPATH' ) || exit;

/**
 * One file per tax class in woo-tax/<slug>.json, the standard rates in
 * woo-tax/standard.json. Rates keep their order, and no rate ID is stored.
 */
final class WooTax extends WooBase {

	private const STANDARD = 'standard';

	/**
	 * The shop.
	 *
	 * @var TaxStore
	 */
	private TaxStore $store;

	/**
	 * Sets up the provider.
	 *
	 * @param TaxStore $store The shop.
	 */
	public function __construct( TaxStore $store ) {
		$this->store = $store;
	}

	/**
	 * Short name.
	 *
	 * @return string
	 */
	public function name(): string {
		return 'woo-tax';
	}

	/**
	 * Name for people.
	 *
	 * @return string
	 */
	public function title(): string {
		return __( 'WooCommerce tax rates', 'axle-config-sync' );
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
	 * How many rates one class may have and still be synced.
	 *
	 * @return int 1 to 20000, default 2000.
	 */
	public static function limit(): int {
		/**
		 * Filters how many rates a tax class may have and still be synced.
		 * Larger tables usually come from a tax service.
		 *
		 * @param int $limit Default 2000.
		 */
		return max( 1, min( 20000, (int) apply_filters( 'axle_config_sync_woo_tax_limit', 2000 ) ) );
	}

	/**
	 * The standard rates and one item per class.
	 *
	 * @return string[]
	 */
	public function items(): array {
		if ( ! $this->store->active() ) {
			return array();
		}

		$ids = array( 'woo-tax/' . self::STANDARD );
		foreach ( array_keys( $this->store->classes() ) as $slug ) {
			$ids[] = 'woo-tax/' . $slug;
		}
		sort( $ids );

		return $ids;
	}

	/**
	 * Whether the class exists.
	 *
	 * @param string $id Item ID.
	 * @return bool
	 */
	public function exists( string $id ): bool {
		return $this->store->active() && ( self::STANDARD === $this->key( $id ) || isset( $this->store->classes()[ $this->key( $id ) ] ) );
	}

	/**
	 * The class's rates as they go into the file.
	 *
	 * @param string $id Item ID.
	 * @return array|null
	 */
	public function read( string $id ) {
		if ( ! $this->exists( $id ) ) {
			return null;
		}

		$slug  = $this->slug( $id );
		$count = $this->store->count( $slug );
		if ( $count > self::limit() ) {
			return array( 'too_large' => $count );
		}

		$rates = array();
		foreach ( $this->store->rates( $slug ) as $rate ) {
			$rates[] = self::file_rate( $rate );
		}

		return '' === $slug ? array( 'rates' => $rates ) : array(
			'name'  => $this->store->classes()[ $slug ],
			'rates' => $rates,
		);
	}

	/**
	 * A table over the limit never goes into a file.
	 *
	 * @param string     $id    Item ID.
	 * @param mixed      $value Value.
	 * @param References $refs  Reference helper.
	 * @return mixed
	 * @throws UnsupportedValue When there are too many rates.
	 */
	public function references( string $id, $value, References $refs ) {
		if ( isset( $value['too_large'] ) ) {
			throw new UnsupportedValue( esc_html( Messages::get( 'woo_tax_large', (int) $value['too_large'], self::limit() ) ) );
		}

		return $value;
	}

	/**
	 * Also refuses a table that is over the limit on this site.
	 *
	 * @param string $id   Item ID.
	 * @param array  $args Apply options.
	 * @return string
	 */
	public function gate( string $id, array $args ): string {
		$reason = parent::gate( $id, $args );
		if ( '' !== $reason || ! $this->exists( $id ) ) {
			return $reason;
		}

		$count = $this->store->count( $this->slug( $id ) );

		return $count > self::limit() ? Messages::get( 'woo_tax_large', $count, self::limit() ) : '';
	}

	/**
	 * Writes the rates of a class, or removes the class. All or nothing.
	 *
	 * @param string $id    Item ID.
	 * @param mixed  $value Value, or null to delete the class.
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
		}
	}

	/**
	 * Checks every rate, and puts it the way WooCommerce stores it.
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

		$slug = $this->slug( $id );
		if ( ! is_array( $value ) || ! is_array( $value['rates'] ?? null ) || ( '' !== $slug && empty( $value['name'] ) ) ) {
			self::block( $problems, Messages::get( 'woo_bad_value' ) );
			return $value;
		}
		if ( count( $value['rates'] ) > self::limit() ) {
			self::block( $problems, Messages::get( 'woo_tax_large', count( $value['rates'] ), self::limit() ) );
			return $value;
		}

		$rates = array();
		foreach ( array_values( $value['rates'] ) as $index => $rate ) {
			$clean = self::clean_rate( $rate );
			if ( null === $clean ) {
				self::block( $problems, Messages::get( 'woo_bad_rate', $index + 1 ) );
				continue;
			}
			$rates[] = $clean;
		}

		if ( '' === $slug ) {
			return array( 'rates' => $rates );
		}

		$name    = sanitize_text_field( (string) $value['name'] );
		$classes = $this->store->classes();
		if ( isset( $classes[ $slug ] ) && $classes[ $slug ] !== $name ) {
			// WooCommerce has no way to rename a class.
			$problems[] = array(
				'type'    => 'woo',
				'message' => Messages::get( 'woo_class_name', $classes[ $slug ], $name ),
				'block'   => false,
			);
			$name       = $classes[ $slug ];
		} elseif ( ! isset( $classes[ $slug ] ) && in_array( $name, $classes, true ) ) {
			self::block( $problems, Messages::get( 'woo_class_taken', $name, $slug ) );
		}

		return array(
			'name'  => $name,
			'rates' => $rates,
		);
	}

	/**
	 * The class's name.
	 *
	 * @param string $id Item ID.
	 * @return string
	 */
	public function label( string $id ): string {
		if ( self::STANDARD === $this->key( $id ) ) {
			return __( 'Standard rates', 'axle-config-sync' );
		}

		$classes = $this->store->active() ? $this->store->classes() : array();

		return $classes[ $this->key( $id ) ] ?? $this->key( $id );
	}

	/**
	 * Such as "Standard rates: GST IN 18% to 12%, VAT DE 19% added".
	 *
	 * @param string $id     Item ID.
	 * @param mixed  $before Live value.
	 * @param mixed  $after  File value.
	 * @return string
	 */
	public function summary( string $id, $before, $after ): string {
		if ( ! is_array( $after ) || ! is_array( $after['rates'] ?? null ) ) {
			return '';
		}

		$old = is_array( $before ) && is_array( $before['rates'] ?? null ) ? $before['rates'] : array();
		$new = array_values( array_filter( array_map( array( self::class, 'clean_rate' ), $after['rates'] ) ) );

		$parts = array();
		$pairs = self::match( $old, $new );
		foreach ( $new as $index => $rate ) {
			if ( ! isset( $pairs[ $index ] ) ) {
				/* translators: %s: tax rate, such as "VAT DE 19%". */
				$parts[] = sprintf( __( '%s added', 'axle-config-sync' ), self::rate_label( $rate ) . ' ' . self::percent( $rate['rate'] ) );
				continue;
			}
			$was = $old[ $pairs[ $index ] ];
			if ( $was['rate'] !== $rate['rate'] ) {
				/* translators: 1: tax rate name and place, 2: old percentage, 3: new percentage. */
				$parts[] = sprintf( __( '%1$s %2$s to %3$s', 'axle-config-sync' ), self::rate_label( $rate ), self::percent( $was['rate'] ), self::percent( $rate['rate'] ) );
			} elseif ( ! Codec::same( $was, $rate ) ) {
				/* translators: %s: tax rate name and place. */
				$parts[] = sprintf( __( '%s changed', 'axle-config-sync' ), self::rate_label( $rate ) );
			}
		}
		foreach ( array_diff_key( $old, array_flip( $pairs ) ) as $rate ) {
			/* translators: %s: tax rate name and place. */
			$parts[] = sprintf( __( '%s removed', 'axle-config-sync' ), self::rate_label( $rate ) );
		}

		if ( ! $parts ) {
			return '';
		}
		if ( count( $parts ) > 6 ) {
			/* translators: %d: number of further changes. */
			$parts = array_merge( array_slice( $parts, 0, 6 ), array( sprintf( __( 'and %d more', 'axle-config-sync' ), count( $parts ) - 6 ) ) );
		}

		return $this->label( $id ) . ': ' . implode( ', ', $parts );
	}

	/**
	 * The slug WooCommerce files the rates under.
	 *
	 * @param string $id Item ID.
	 * @return string
	 */
	private function slug( string $id ): string {
		return self::STANDARD === $this->key( $id ) ? '' : $this->key( $id );
	}

	/**
	 * Writes without rollback. Rates that match are updated, so their IDs stay:
	 * orders refer to them.
	 *
	 * @param string $id    Item ID.
	 * @param mixed  $value Value, or null.
	 */
	private function put( string $id, $value ): void {
		$slug = $this->slug( $id );
		if ( null === $value ) {
			if ( '' !== $slug ) {
				$this->store->delete_class( $slug );
			}
			return;
		}

		// The class comes first, or its rates would be filed as standard ones.
		if ( '' !== $slug && ! isset( $this->store->classes()[ $slug ] ) ) {
			$this->store->create_class( (string) $value['name'], $slug );
		}

		$live  = $this->store->rates( $slug );
		$old   = array_map( array( self::class, 'file_rate' ), $live );
		$new   = array_values( (array) $value['rates'] );
		$pairs = self::match( $old, $new );

		foreach ( array_diff_key( $live, array_flip( $pairs ) ) as $rate ) {
			$this->store->delete( (int) $rate['id'] );
		}
		foreach ( $new as $order => $rate ) {
			$current = isset( $pairs[ $order ] ) ? $live[ $pairs[ $order ] ] : null;
			if ( $current && (int) $current['order'] === $order && Codec::same( $old[ $pairs[ $order ] ], $rate ) ) {
				continue;
			}
			$this->store->save( $current ? (int) $current['id'] : 0, $slug, array_merge( $rate, array( 'order' => $order ) ) );
		}
	}

	/**
	 * Pairs new rates with old ones by country, state, name and priority. Among
	 * those, the same postcodes and cities pair first.
	 *
	 * @param array $old Old rates.
	 * @param array $wanted New rates.
	 * @return array<int, int> New index => old index.
	 */
	private static function match( array $old, array $wanted ): array {
		$pairs = array();
		foreach ( array( true, false ) as $exact ) {
			$free = array();
			foreach ( $old as $index => $rate ) {
				if ( ! in_array( $index, $pairs, true ) ) {
					$free[ self::identity( $rate, $exact ) ][] = $index;
				}
			}
			foreach ( $wanted as $index => $rate ) {
				$key = self::identity( $rate, $exact );
				if ( ! isset( $pairs[ $index ] ) && ! empty( $free[ $key ] ) ) {
					$pairs[ $index ] = array_shift( $free[ $key ] );
				}
			}
		}

		return $pairs;
	}

	/**
	 * What makes two rates the same one.
	 *
	 * @param array $rate  Rate.
	 * @param bool  $exact Include postcodes and cities.
	 * @return string
	 */
	private static function identity( array $rate, bool $exact ): string {
		$parts = array( $rate['country'], $rate['state'], $rate['name'], $rate['priority'] );

		return (string) wp_json_encode( $exact ? array_merge( $parts, array( $rate['postcodes'], $rate['cities'] ) ) : $parts );
	}

	/**
	 * A stored rate in its file form.
	 *
	 * @param array $rate Rate from the store.
	 * @return array
	 */
	private static function file_rate( array $rate ): array {
		$postcodes = array_values( $rate['postcodes'] );
		$cities    = array_values( $rate['cities'] );
		sort( $postcodes, SORT_STRING );
		sort( $cities, SORT_STRING );

		return array(
			'country'   => $rate['country'],
			'state'     => $rate['state'],
			'postcodes' => $postcodes,
			'cities'    => $cities,
			'rate'      => $rate['rate'],
			'name'      => $rate['name'],
			'priority'  => (int) $rate['priority'],
			'compound'  => (bool) $rate['compound'],
			'shipping'  => (bool) $rate['shipping'],
		);
	}

	/**
	 * A rate from a file, or null when any part is doubtful: a guess here is a
	 * wrong amount at checkout.
	 *
	 * @param mixed $rate Rate.
	 * @return array|null
	 */
	private static function clean_rate( $rate ): ?array {
		if ( ! is_array( $rate ) || ! isset( $rate['country'], $rate['state'], $rate['rate'], $rate['name'], $rate['priority'] ) ) {
			return null;
		}

		$percent = is_scalar( $rate['rate'] ) ? trim( (string) $rate['rate'] ) : '';
		$country = strtoupper( trim( (string) $rate['country'] ) );
		$country = '*' === $country ? '' : $country;
		$name    = sanitize_text_field( (string) $rate['name'] );
		if ( ! is_numeric( $percent ) || $percent < 0 || $percent > 999 || '' === $name || ( '' !== $country && ! preg_match( '/^[A-Z]{2}$/', $country ) ) ) {
			return null;
		}

		// As WC_Tax formats them.
		$places = static function ( $values ): array {
			$out = array();
			foreach ( (array) $values as $value ) {
				$value = strtoupper( trim( str_replace( "\u{2026}", '...', (string) $value ) ) );
				if ( '' !== $value && '*' !== $value ) {
					$out[] = $value;
				}
			}
			$out = array_values( array_unique( $out ) );
			sort( $out, SORT_STRING );

			return $out;
		};

		return array(
			'country'   => $country,
			'state'     => strtoupper( sanitize_key( (string) $rate['state'] ) ),
			'postcodes' => $places( $rate['postcodes'] ?? array() ),
			'cities'    => $places( $rate['cities'] ?? array() ),
			'rate'      => number_format( (float) $percent, 4, '.', '' ),
			'name'      => $name,
			'priority'  => abs( (int) $rate['priority'] ),
			'compound'  => ! empty( $rate['compound'] ),
			'shipping'  => ! empty( $rate['shipping'] ),
		);
	}

	/**
	 * Name and place, such as "Sales tax US CA 94016".
	 *
	 * @param array $rate Rate.
	 * @return string
	 */
	private static function rate_label( array $rate ): string {
		$places = array_merge( (array) $rate['cities'], (array) $rate['postcodes'] );
		$extra  = count( $places ) > 1 ? $places[0] . ' +' . ( count( $places ) - 1 ) : (string) reset( $places );

		return implode( ' ', array_diff( array( $rate['name'], $rate['country'], $rate['state'], $extra ), array( '' ) ) );
	}

	/**
	 * "18%" from "18.0000".
	 *
	 * @param string $rate Rate.
	 * @return string
	 */
	private static function percent( string $rate ): string {
		return ( false === strpos( $rate, '.' ) ? $rate : rtrim( rtrim( $rate, '0' ), '.' ) ) . '%';
	}
}
