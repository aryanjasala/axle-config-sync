<?php
/**
 * Tests for applying a menu whose text holds backslashes.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Tests\Unit;

use AryanX\Axle\ConfigSync\Providers\Menus;
use Brain\Monkey\Functions;

final class Round8MenuSlashTest extends SyncTestCase {

	public function test_backslashes_survive_an_apply(): void {
		$saved = array();
		// Like WordPress, which unslashes what the nav menu functions are given.
		$keep  = static function ( $value ) use ( &$saved ) {
			foreach ( (array) $value as $key => $item ) {
				if ( is_string( $item ) ) {
					$saved[ $key ] = stripslashes( $item );
				}
			}
		};
		$slash = static function ( $value ) use ( &$slash ) {
			return is_array( $value ) ? array_map( $slash, $value ) : ( is_string( $value ) ? addslashes( $value ) : $value );
		};
		Functions\when( 'wp_slash' )->alias( $slash );
		Functions\when( 'get_term_by' )->justReturn( false );
		Functions\when( 'wp_create_nav_menu' )->alias(
			static function ( $name ) use ( &$saved ) {
				$saved['created'] = stripslashes( $name );
				return 5;
			}
		);
		Functions\when( 'wp_update_nav_menu_object' )->alias(
			static function ( $id, $args ) use ( $keep ) {
				$keep( $args );
				return $id;
			}
		);
		Functions\when( 'wp_update_nav_menu_item' )->alias(
			static function ( $menu, $id, $args ) use ( $keep ) {
				$keep( $args );
				return 9;
			}
		);
		Functions\when( 'wp_update_term' )->justReturn( array() );
		Functions\when( 'wp_get_nav_menu_items' )->justReturn( array() );
		Functions\when( 'wp_defer_term_counting' )->justReturn( true );
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'update_option' )->justReturn( true );

		( new Menus() )->write(
			'menu/main',
			array(
				'name'        => 'A\\B',
				'description' => 'C\\D',
				'items'       => array(
					array(
						'title'       => 'E\\F',
						'description' => 'G\\H',
					),
				),
			)
		);

		$this->assertSame( 'A\\B', $saved['created'] );
		$this->assertSame( 'A\\B', $saved['menu-name'] );
		$this->assertSame( 'C\\D', $saved['description'] );
		$this->assertSame( 'E\\F', $saved['menu-item-title'] );
		$this->assertSame( 'G\\H', $saved['menu-item-description'] );
	}
}
