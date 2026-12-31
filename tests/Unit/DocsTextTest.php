<?php
/**
 * Guards texts that must stay true after the folder, access and redirect changes.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Covers blueprint.json, docs/REFERENCE.md and the page check help text.
 */
final class DocsTextTest extends TestCase {

	private function read( string $relative ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $relative );
	}

	public function test_the_demo_seed_does_not_use_the_old_folder(): void {
		$blueprint = $this->read( 'blueprint.json' );

		$this->assertStringNotContainsString( 'axle-config/options', $blueprint );
		$this->assertStringContainsString( 'directory()->path()', $blueprint );
	}

	public function test_the_reference_names_no_rest_export(): void {
		$reference = $this->read( 'docs/REFERENCE.md' );

		$this->assertStringNotContainsString( 'screen or the REST route', $reference );
		$this->assertStringNotContainsString( 'WP-CLI is not refused', $reference );
		$this->assertStringContainsString( 'export stays on the screen and WP-CLI', $reference );
	}

	public function test_the_reference_has_the_access_table(): void {
		$reference = $this->read( 'docs/REFERENCE.md' );

		$this->assertStringContainsString( '## Who can do what', $reference );
		$this->assertStringContainsString( '`promote_users` and `edit_users`', $reference );
	}

	public function test_the_page_check_help_mentions_redirects(): void {
		$view = $this->read( 'src/Admin/View.php' );

		$this->assertStringContainsString( 'follow up to 3 redirects', $view );
		$this->assertStringNotContainsString( 'go to this site itself', $view );
	}
}
