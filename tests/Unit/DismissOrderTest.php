<?php
/**
 * Tests that a handler checks the nonce before the capability.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Tests\Unit;

use AryanX\Axle\ConfigSync\Admin\DriftNotice;
use AryanX\Axle\ConfigSync\Drift;
use Brain\Monkey\Functions;

/**
 * Covers DriftNotice::dismiss().
 */
final class DismissOrderTest extends SyncTestCase {

	public function test_the_nonce_is_checked_first(): void {
		$order = array();
		Functions\when( 'check_admin_referer' )->alias(
			static function () use ( &$order ) {
				$order[] = 'nonce';
				throw new \RuntimeException( 'stop' );
			}
		);
		Functions\when( 'current_user_can' )->alias(
			static function () use ( &$order ) {
				$order[] = 'capability';
				return true;
			}
		);

		$engine = $this->engine( new MemoryProvider() );

		try {
			( new DriftNotice( new Drift( $engine ) ) )->dismiss();
		} catch ( \RuntimeException $e ) {
			$order[] = 'stopped';
		}

		$this->assertSame( array( 'nonce', 'stopped' ), $order );
	}
}
