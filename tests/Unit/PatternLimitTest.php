<?php
/**
 * A `prefix_*` pattern pages through every match and flags a cut-off list.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Tests\Unit;

use AryanX\Axle\ConfigSync\Providers\Options;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

/**
 * Pattern paging.
 */
final class PatternLimitTest extends SyncTestCase {

	/**
	 * Stands in for $wpdb with a sorted list of option names.
	 *
	 * @param int $count How many `acme_NNNNN` options exist.
	 */
	private function options_table( int $count ): void {
		$names = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$names[] = sprintf( 'acme_%05d', $i );
		}

		$GLOBALS['wpdb'] = new class( $names ) {
			/** @var string */
			public $options = 'wp_options';
			/** @var string[] */
			private $names;
			/** @var string */
			private $after = '';

			public function __construct( array $names ) {
				$this->names = $names;
			}

			public function esc_like( string $text ): string {
				return $text;
			}

			public function prepare( string $query, ...$args ): string {
				$this->after = (string) $args[1];
				return $query;
			}

			public function get_col( string $query ): array {
				$rest = array_values(
					array_filter(
						$this->names,
						function ( string $name ): bool {
							return $name > $this->after;
						}
					)
				);
				return array_slice( $rest, 0, 500 );
			}
		};

		Functions\when( 'wp_cache_get' )->justReturn( false );
		Functions\when( 'wp_cache_set' )->justReturn( true );
	}

	public function test_a_pattern_tracks_more_than_500_options(): void {
		$this->options_table( 1200 );

		$found = Options::match_pattern( 'acme_*' );

		$this->assertCount( 1200, $found['names'] );
		$this->assertFalse( $found['capped'] );
	}

	public function test_a_pattern_over_the_limit_is_cut_off_and_flagged(): void {
		$this->options_table( 1200 );
		Filters\expectApplied( 'axle_config_sync_pattern_limit' )->andReturn( 600 );

		$found = Options::match_pattern( 'acme_*' );

		$this->assertCount( 600, $found['names'] );
		$this->assertTrue( $found['capped'] );
		$this->assertSame( array( 'acme_*' ), Options::capped_patterns( array( 'acme_*', 'plain_name' ) ) );
	}

	public function test_the_limit_filter_is_clamped(): void {
		Filters\expectApplied( 'axle_config_sync_pattern_limit' )->andReturn( 10 );
		$this->assertSame( 500, Options::pattern_limit() );
	}
}
