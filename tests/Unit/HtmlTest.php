<?php
/**
 * Tests for the allowed markup list.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Tests\Unit;

use AryanX\Axle\ConfigSync\Admin\Html;
use Brain\Monkey\Functions;

/**
 * Covers Html.
 */
final class HtmlTest extends SyncTestCase {

	public function test_the_list_keeps_the_tags_the_helpers_return(): void {
		Functions\when( 'wp_kses_allowed_html' )->justReturn( array( 'span' => array( 'class' => true ) ) );

		$allowed = Html::allowed();

		foreach ( array( 'span', 'form', 'input', 'button', 'time' ) as $tag ) {
			$this->assertArrayHasKey( $tag, $allowed );
		}
		$this->assertArrayNotHasKey( 'script', $allowed );
		$this->assertArrayNotHasKey( 'onclick', $allowed['button'] );
		$this->assertArrayHasKey( 'datetime', $allowed['time'] );
	}
}
