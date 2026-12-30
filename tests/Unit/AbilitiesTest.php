<?php
/**
 * Tests for the abilities.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Tests\Unit;

use AryanX\Axle\ConfigSync\Abilities;
use AryanX\Axle\ConfigSync\Drift;
use AryanX\Axle\ConfigSync\Import\WpCfm;
use Brain\Monkey\Functions;

/**
 * Covers Abilities.
 */
final class AbilitiesTest extends SyncTestCase {

	/**
	 * Registered abilities by name.
	 *
	 * @var array<string, array>
	 */
	private array $registered = array();

	/**
	 * The provider.
	 *
	 * @var MemoryProvider
	 */
	private MemoryProvider $memory;

	/**
	 * The abilities.
	 *
	 * @var Abilities
	 */
	private Abilities $abilities;

	protected function setUp(): void {
		parent::setUp();
		$this->memory        = new MemoryProvider();
		$this->memory->store = array( 'acme_api_key' => 'sk_live_abcdefgh' );
		$engine              = $this->engine( $this->memory );
		$this->abilities     = new Abilities( $engine, new Drift( $engine ), new WpCfm( $engine ) );

		Functions\when( 'wp_register_ability_category' )->justReturn( true );
		Functions\when( 'wp_register_ability' )->alias(
			function ( $name, $args ) {
				$this->registered[ $name ] = $args;
			}
		);
		$this->abilities->register();
		$this->abilities->register_category();
		$this->abilities->register_abilities();
	}

	public function test_six_read_only_abilities(): void {
		$this->assertSame( 10, has_action( 'wp_abilities_api_init', array( $this->abilities, 'register_abilities' ) ) );
		$this->assertSame(
			array( 'get-status', 'get-item-diff', 'list-changesets', 'preview-apply', 'get-drift', 'preview-wp-cfm-import' ),
			array_map(
				static function ( string $name ): string {
					return substr( $name, strlen( 'axle-config-sync/' ) );
				},
				array_keys( $this->registered )
			)
		);

		foreach ( $this->registered as $args ) {
			$this->assertTrue( $args['meta']['public'] );
			$this->assertTrue( $args['meta']['mcp']['public'] );
			$this->assertTrue( $args['meta']['show_in_rest'] );
		}

		foreach ( $this->registered as $args ) {
			$this->assertTrue( $args['meta']['annotations']['readonly'] );
		}
	}

	public function test_permission_uses_the_screen_capability(): void {
		$asked = array();
		Functions\when( 'current_user_can' )->alias(
			static function ( $cap ) use ( &$asked ) {
				$asked[] = $cap;
				return false;
			}
		);

		$this->assertFalse( $this->registered['axle-config-sync/get-status']['permission_callback']() );
		$this->assertSame( array( 'manage_options' ), $asked );
	}

	public function test_outputs_never_carry_a_secret_value(): void {
		$this->engine( $this->memory )->export( array( 'memory/acme_api_key' ) );
		$diff = $this->registered['axle-config-sync/get-item-diff']['execute_callback']( array( 'item' => 'memory/acme_api_key' ) );
		$this->assertSame( array( '$secret' => 'ACME_API_KEY' ), $diff['site_value'] );
		$this->assertSame( array( '$secret' => 'ACME_API_KEY' ), $diff['file_value'] );

		$status = $this->registered['axle-config-sync/get-status']['execute_callback']( array() );
		$this->assertStringNotContainsString( 'sk_live', (string) wp_json_encode( $status ) );
		$this->assertSame( 1, $status['counts']['in_sync'] );
	}

	public function test_preview_apply_changes_nothing(): void {
		$this->memory->store['title'] = 'Old';
		$this->put(
			'memory/title.json',
			array(
				'id'    => 'memory/title',
				'value' => 'New',
			)
		);

		$preview = $this->registered['axle-config-sync/preview-apply']['execute_callback']( array( 'items' => array( 'memory/title' ) ) );
		$this->assertSame( 'apply', $preview[0]['action'] );
		$this->assertSame( 'Old', $this->memory->store['title'] );

		$missing = $this->registered['axle-config-sync/get-item-diff']['execute_callback']( array( 'item' => 'memory/none' ) );
		$this->assertInstanceOf( \WP_Error::class, $missing );
	}
}
