<?php
/**
 * Tests for the config folder lint.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Tests\Unit;

use AryanX\Axle\ConfigSync\Cli\LintCommand;
use AryanX\Axle\ConfigSync\Lint;
use Brain\Monkey\Filters;

/**
 * Covers Lint.
 */
final class LintTest extends SyncTestCase {

	/**
	 * An item file as text.
	 *
	 * @param string $id    Item ID.
	 * @param mixed  $value Value.
	 * @return string
	 */
	private function item( string $id, $value ): string {
		return (string) json_encode(
			array(
				'schema' => 1,
				'id'     => $id,
				'value'  => $value,
			)
		);
	}

	public function test_a_clean_folder_has_no_findings(): void {
		$files = array(
			'options/blogname.json'         => $this->item( 'options/blogname', 'My site' ),
			'options/acme.json'             => $this->item( 'options/acme', array( 'api_key' => array( '$secret' => 'ACME_API_KEY' ) ) ),
			'options/siteurl_note.json'     => $this->item( 'options/siteurl_note', '{{home_url}}/about' ),
			'roles/editor.json'             => $this->item( 'roles/editor', array( 'capabilities' => array( 'edit_posts' => true, 'unfiltered_html' => true ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Test data.
			'roles/administrator.json'      => $this->item( 'roles/administrator', array( 'capabilities' => array( 'manage_options' => true ) ) ),
			'manifest.json'                 => '{"environment":"production"}',
		);

		$this->assertSame( array(), Lint::check( $files ) );
	}

	public function test_it_finds_a_secret_even_a_short_one_under_a_strong_key(): void {
		$files = array( 'options/mailer.json' => $this->item( 'options/mailer', array( 'smtp_pass' => 'abc', 'host' => 'smtp.example.com' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Test data.

		$found = Lint::check( $files );

		$this->assertCount( 1, $found );
		$this->assertSame( Lint::SECRET, $found[0]['rule'] );
		$this->assertSame( '/smtp_pass', $found[0]['pointer'] );
	}

	public function test_a_not_a_secret_mark_in_the_rules_file_is_respected(): void {
		$files = array(
			'options/mailer.json' => $this->item( 'options/mailer', array( 'smtp_pass' => 'abc' ) ),
			'config-sync.json'    => (string) json_encode( array( 'not_secret' => array( 'options/mailer#/smtp_pass' ) ) ),
		);

		$this->assertSame( array(), Lint::check( $files ) );
	}

	public function test_it_finds_addresses_that_only_work_on_one_machine(): void {
		$files = array(
			'options/a.json' => $this->item( 'options/a', 'http://shop.test/checkout' ),
			'options/b.json' => $this->item( 'options/b', 'https://localhost:8080/x' ),
			'options/c.json' => $this->item( 'options/c', 'https://example.com/ok' ),
			'options/d.json' => $this->item( 'options/d', 'https://mysite.example/own' ),
		);

		$found = Lint::check( $files, array( 'hosts' => array( 'mysite.example' ), 'rules' => array( Lint::HOME_URL ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Test data.

		$this->assertSame( array( 'options/a.json', 'options/b.json', 'options/d.json' ), array_column( $found, 'file' ) );
	}

	public function test_it_finds_a_role_that_hands_over_the_site(): void {
		$files = array(
			'roles/shop_manager.json' => $this->item( 'roles/shop_manager', array( 'capabilities' => array( 'edit_posts' => true, 'install_plugins' => true, 'edit_users' => false ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Test data.
			'options/default_role.json' => $this->item( 'options/default_role', 'administrator' ),
		);

		$found = Lint::check( $files );

		$this->assertSame( array( 'options/default_role.json', 'roles/shop_manager.json' ), array_column( $found, 'file' ) );
		$this->assertSame( '/capabilities/install_plugins', $found[1]['pointer'] );
	}

	public function test_the_rules_can_be_chosen_and_the_lists_filtered(): void {
		$files = array( 'roles/editor.json' => $this->item( 'roles/editor', array( 'capabilities' => array( 'manage_options' => true ) ) ) );
		$this->assertSame( array(), Lint::check( $files, array( 'rules' => array( Lint::SECRET ) ) ) );

		Filters\expectApplied( 'axle_config_sync_lint_trusted_roles' )->once()->andReturn( array( 'administrator', 'editor' ) );
		$this->assertSame( array(), Lint::check( $files ) );
	}

	public function test_a_file_that_is_not_json_is_reported(): void {
		$found = Lint::check( array( 'options/x.json' => '{nope' ) );

		$this->assertSame( 'file', $found[0]['rule'] );
	}

	public function test_it_reads_a_folder_on_disk_without_wordpress(): void {
		$this->put( 'options/x.json', array( 'schema' => 1, 'value' => 'v' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Test data.
		file_put_contents( $this->dir . '/README.md', 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.

		$this->assertSame( array( 'options/x.json' ), array_keys( Lint::read_folder( $this->dir ) ) );
	}

	public function test_the_hook_runs_the_lint_on_the_folder(): void {
		\Brain\Monkey\Functions\when( 'untrailingslashit' )->alias(
			static function ( $path ) {
				return rtrim( (string) $path, '/' );
			}
		);

		$hook = LintCommand::hook( '/srv/repo/config' );

		$this->assertStringStartsWith( "#!/bin/sh\n", $hook );
		$this->assertStringContainsString( "axle-config-sync lint --dir='/srv/repo/config' || exit 1", $hook );
	}
}
