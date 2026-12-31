<?php
/**
 * Tests for the zip download and what it leaves in the temp folder.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Tests\Unit;

use Brain\Monkey\Functions;

/**
 * Covers Engine::export_zip().
 */
final class ZipExportTest extends SyncTestCase {

	/**
	 * The temp folder of this test.
	 *
	 * @var string
	 */
	private string $temp = '';

	protected function setUp(): void {
		parent::setUp();
		if ( ! class_exists( 'ZipArchive' ) ) {
			$this->markTestSkipped( 'ZipArchive is not installed.' );
		}

		$this->temp = sys_get_temp_dir() . '/acs-zip-temp-' . uniqid();
		mkdir( $this->temp, 0777, true );
		Functions\when( 'get_temp_dir' )->justReturn( $this->temp . '/' );
		Functions\when( 'wp_generate_password' )->justReturn( 'abc123' );
	}

	protected function tearDown(): void {
		$this->remove( $this->temp );
		parent::tearDown();
	}

	private function engine_with_item() {
		$memory        = new MemoryProvider();
		$memory->store = array( 'title' => 'My site' );

		return $this->engine( $memory );
	}

	public function test_the_zip_holds_the_files_and_nothing_else_is_left_behind(): void {
		$result = $this->engine_with_item()->export_zip();

		$this->assertSame( $this->temp . '/axle-config-sync-abc123.zip', $result );
		$zip = new \ZipArchive();
		$this->assertTrue( $zip->open( $result ) );
		$this->assertNotFalse( $zip->locateName( 'axle-config/memory/title.json' ) );
		$zip->close();
		$this->assertSame( array( 'axle-config-sync-abc123.zip' ), array_values( array_diff( (array) scandir( $this->temp ), array( '.', '..' ) ) ) );
	}

	public function test_a_zip_that_cannot_be_made_leaves_no_settings_behind(): void {
		// A folder where the zip should go makes ZipArchive::open() fail.
		mkdir( $this->temp . '/axle-config-sync-abc123.zip' );

		$result = $this->engine_with_item()->export_zip();

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'axle_config_sync_zip', $result->get_error_code() );
		$this->assertDirectoryDoesNotExist( $this->temp . '/axle-config-sync-abc123' );
	}

	public function test_a_failed_export_leaves_no_folder_behind(): void {
		Functions\when( 'wp_mkdir_p' )->justReturn( false );

		$result = $this->engine_with_item()->export_zip();

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertDirectoryDoesNotExist( $this->temp . '/axle-config-sync-abc123' );
	}

	public function test_the_zip_keeps_the_shared_value_where_this_environment_overrides_it(): void {
		$this->put(
			'memory/title.json',
			array(
				'schema' => 1,
				'id'     => 'memory/title',
				'value'  => 'Shared title',
			)
		);
		$this->put(
			'env/production.json',
			array(
				'schema' => 1,
				'values' => array( 'memory/title' => array( '' => 'My site' ) ),
			)
		);

		$result = $this->engine_with_item()->export_zip();

		$this->assertIsString( $result );
		$zip = new \ZipArchive();
		$this->assertTrue( $zip->open( $result ) );
		$data = json_decode( (string) $zip->getFromName( 'axle-config/memory/title.json' ), true );
		$zip->close();
		$this->assertSame( 'Shared title', $data['value'] );
	}
}
