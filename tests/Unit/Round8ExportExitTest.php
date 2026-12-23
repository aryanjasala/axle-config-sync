<?php
/**
 * Tests for the exit code of `export`.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Tests\Unit;

use AryanX\Axle\ConfigSync\Cli\Command;
use AryanX\Axle\ConfigSync\Drift;

require_once dirname( __DIR__ ) . '/Stubs/round8-wpcli.php';

final class Round8ExportExitTest extends SyncTestCase {

	public function test_exporting_an_item_that_is_not_there_fails(): void {
		\WP_CLI::$out = array();
		$engine       = $this->engine( new MemoryProvider() );
		$command      = new Command( $engine, ( new \ReflectionClass( Drift::class ) )->newInstanceWithoutConstructor() );

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( '1 item(s) were not exported.' );

		$command->export( array( 'memory/nothing' ), array() );
	}
}
