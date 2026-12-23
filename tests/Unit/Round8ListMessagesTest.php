<?php
/**
 * Tests for --format=csv|json|yaml|count: nothing but the list on standard output.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Tests\Unit;

use AryanX\Axle\ConfigSync\Cli\LintCommand;
use AryanX\Axle\ConfigSync\Cli\RecordCommand;
use AryanX\Axle\ConfigSync\Directory;
use AryanX\Axle\ConfigSync\Recorder;
use AryanX\Axle\ConfigSync\Rules;
use Brain\Monkey\Functions;

require_once dirname( __DIR__ ) . '/Stubs/round8-wpcli.php';

final class Round8ListMessagesTest extends SyncTestCase {

	protected function setUp(): void {
		parent::setUp();
		\WP_CLI::$out = array();
		Functions\when( 'get_option' )->justReturn( array() );
	}

	public function test_record_status_as_json_prints_the_list_alone(): void {
		$command = new RecordCommand( $this->engine( new MemoryProvider() ), new Recorder( new Rules( new Directory() ) ) );

		$command->status( array(), array( 'format' => 'json' ) );

		$this->assertSame( array( array( 'json', array() ) ), \WP_CLI::$out );
	}

	public function test_a_clean_lint_as_json_is_an_empty_list(): void {
		( new LintCommand( new Directory() ) )->__invoke(
			array(),
			array(
				'dir'    => $this->dir,
				'format' => 'json',
			)
		);

		$this->assertSame( array( array( 'json', array() ) ), \WP_CLI::$out );
	}
}
