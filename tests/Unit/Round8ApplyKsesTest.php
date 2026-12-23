<?php
/**
 * Tests for apply with nobody signed in: what the files hold must not be filtered.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Tests\Unit;

use Brain\Monkey\Functions;

final class Round8ApplyKsesTest extends SyncTestCase {

	/**
	 * Whether the content filters are on, as they are for a visitor or WP-CLI without --user.
	 *
	 * @var bool
	 */
	private $filtering = true;

	/**
	 * Whether they were on while the provider saved.
	 *
	 * @var bool|null
	 */
	private $filtered_on_save;

	private function apply_as( int $user_id ): void {
		Functions\when( 'get_current_user_id' )->justReturn( $user_id );
		Functions\when( 'kses_remove_filters' )->alias(
			function () {
				$this->filtering = false;
			}
		);
		Functions\when( 'kses_init_filters' )->alias(
			function () {
				$this->filtering = true;
			}
		);
		add_filter( 'content_save_pre', 'wp_filter_post_kses' );

		$provider          = new MemoryProvider();
		$provider->store   = array( 'title' => 'old' );
		$provider->onWrite = function () {
			$this->filtered_on_save = $this->filtering;
		};
		$this->put( 'memory/title.json', array( 'value' => 'new' ) );
		$engine = $this->engine( $provider );
		$engine->export( array( 'memory/title' ) );
		$provider->store['title'] = 'changed';

		$engine->apply( array( 'memory/title' ), array( 'force' => true ) );
	}

	public function test_with_nobody_signed_in_the_write_is_not_filtered(): void {
		$this->apply_as( 0 );

		$this->assertFalse( $this->filtered_on_save );
		$this->assertTrue( $this->filtering, 'The filters are back afterwards.' );
	}

	public function test_a_signed_in_user_keeps_the_filters(): void {
		$this->apply_as( 5 );

		$this->assertTrue( $this->filtered_on_save );
	}
}
