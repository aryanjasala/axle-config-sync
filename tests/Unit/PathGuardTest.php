<?php
/**
 * Tests for item IDs that would leave the config directory.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Tests\Unit;

/**
 * An item ID from a request becomes a file path, so it is checked.
 */
final class PathGuardTest extends SyncTestCase {

	public function test_an_id_with_a_parent_step_belongs_to_no_provider(): void {
		$memory = new MemoryProvider();

		$this->assertTrue( $memory->owns( 'memory/title' ) );
		$this->assertTrue( $memory->owns( 'memory/with/slash' ), 'A key with a slash is fine.' );
		foreach ( array( 'memory/../../x', 'memory/../', 'memory/..\\x', '../memory/x' ) as $bad ) {
			$this->assertFalse( $memory->owns( $bad ), $bad );
		}
	}

	public function test_a_file_outside_the_directory_is_not_read_or_listed(): void {
		$engine = $this->engine( new MemoryProvider() );
		$this->put( '../outside-' . basename( $this->dir ) . '.json', array( 'value' => 'secret' ) );

		$id = 'memory/../../outside-' . basename( $this->dir );

		$this->assertNull( $engine->row( $id ) );
		$this->assertNull( $engine->read_file( $id ) );
		unlink( dirname( $this->dir ) . '/outside-' . basename( $this->dir ) . '.json' );
	}

	public function test_an_export_of_such_an_id_writes_nothing(): void {
		$memory        = new MemoryProvider();
		$memory->store = array( 'title' => 'My site' );
		$engine        = $this->engine( $memory );

		$result = $engine->export( array( 'memory/../../escape' ) );

		$this->assertFileDoesNotExist( dirname( $this->dir ) . '/escape.json' );
		$this->assertIsArray( $result );
		$this->assertSame( array(), $result['written'] );
	}
}
