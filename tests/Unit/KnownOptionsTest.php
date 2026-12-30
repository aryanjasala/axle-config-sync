<?php
/**
 * Tests that only core, tracked and filed options are shown, diffed and exported.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Tests\Unit;

use AryanX\Axle\ConfigSync\Engine;

/**
 * Covers Engine::known().
 */
final class KnownOptionsTest extends SyncTestCase {

	/**
	 * The provider, named options.
	 *
	 * @var MemoryProvider
	 */
	private MemoryProvider $memory;

	/**
	 * The engine.
	 *
	 * @var Engine
	 */
	private Engine $engine;

	protected function setUp(): void {
		parent::setUp();
		$this->memory                = new MemoryProvider();
		$this->memory->providerName  = 'options';
		$this->memory->store         = array(
			'blogname'     => 'Site',
			'acme_tracked' => 'yes',
			'acme_filed'   => 'yes',
			'acme_other'   => 'private value',
		);
		$this->engine                 = $this->engine( $this->memory );
		$this->engine->rules()->track( 'acme_tracked' );
		$this->put(
			'options/acme_filed.json',
			array(
				'id'    => 'options/acme_filed',
				'value' => 'yes',
			)
		);
		$this->engine->flush();
	}

	public function test_core_tracked_and_filed_options_are_known(): void {
		$this->assertTrue( $this->engine->known( 'options/blogname' ) );
		$this->assertTrue( $this->engine->known( 'options/acme_tracked' ) );
		$this->assertTrue( $this->engine->known( 'options/acme_filed' ) );
	}

	public function test_an_option_nobody_tracks_is_not_known(): void {
		$this->assertFalse( $this->engine->known( 'options/acme_other' ) );
	}

	public function test_other_kinds_of_item_are_always_known(): void {
		$this->assertTrue( $this->engine->known( 'menus/primary' ) );
	}

	public function test_the_item_view_answers_no_such_item_for_an_untracked_option(): void {
		$this->assertNull( $this->engine->row( 'options/acme_other' ) );
		$this->assertNotNull( $this->engine->row( 'options/acme_tracked' ) );
		$this->assertSame( array(), $this->engine->preview( array( 'acme_other' ) ) );
	}

	public function test_the_screen_does_not_export_an_untracked_option(): void {
		$result = $this->engine->export( array( 'options/acme_other', 'options/acme_tracked' ) );

		$this->assertSame( array( 'options/acme_tracked' ), array_keys( $result['written'] ) );
		$this->assertArrayHasKey( 'options/acme_other', $result['refused'] );
		$this->assertFileDoesNotExist( $this->dir . '/options/acme_other.json' );
	}

	public function test_exporting_a_named_item_can_be_allowed_for_wp_cli(): void {
		$result = $this->engine->export( array( 'options/acme_other' ), '', false );

		$this->assertSame( array( 'options/acme_other' ), array_keys( $result['written'] ) );
	}

	public function test_an_option_with_a_file_still_exports_into_another_folder(): void {
		$other  = sys_get_temp_dir() . '/axle-config-sync-known-' . uniqid();
		$result = $this->engine->export( array( 'options/acme_filed' ), $other );

		$this->assertSame( array( 'options/acme_filed' ), array_keys( $result['written'] ) );
		$this->assertFileExists( $other . '/options/acme_filed.json' );
		$this->remove( $other );
	}
}
