<?php
/**
 * Tests for the Block Theme Ops line on the Status tab.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Tests\Unit;

use AryanX\Axle\ConfigSync\Admin\View;
use AryanX\Axle\ConfigSync\Drift;
use AryanX\Axle\ConfigSync\Import\WpCfm;
use Brain\Monkey\Functions;

/**
 * Covers View::block_theme_ops_line().
 */
final class BlockThemeOpsLineTest extends SyncTestCase {

	private function line(): string {
		$engine = $this->engine( new MemoryProvider() );
		$view   = new View( $engine, new Drift( $engine ), new WpCfm( $engine ) );
		$method = new \ReflectionMethod( $view, 'block_theme_ops_line' );
		$method->setAccessible( true );

		ob_start();
		$method->invoke( $view );

		return (string) ob_get_clean();
	}

	public function test_without_the_plugin_there_is_no_link(): void {
		Functions\when( 'get_option' )->justReturn( array() );

		$html = $this->line();

		$this->assertStringContainsString( 'they belong in the theme', $html );
		$this->assertStringNotContainsString( '<a ', $html );
		$this->assertStringNotContainsString( 'wordpress.org', $html );
	}

	public function test_with_the_plugin_active_the_link_goes_to_its_screen(): void {
		Functions\when( 'get_option' )->justReturn( array( 'block-theme-ops/block-theme-ops.php' ) );
		Functions\when( 'admin_url' )->alias(
			static function ( string $path ): string {
				return 'https://example.test/wp-admin/' . $path;
			}
		);

		$html = $this->line();

		$this->assertStringContainsString( 'themes.php?page=block-theme-ops', $html );
		$this->assertStringContainsString( '<a ', $html );
	}
}
