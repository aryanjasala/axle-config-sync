<?php
/**
 * `wp axle-config-sync record`.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Cli;

use AryanX\Axle\ConfigSync\Engine;
use AryanX\Axle\ConfigSync\Recorder;

defined( 'ABSPATH' ) || exit;

/**
 * Records which options a settings screen changes.
 *
 * A recording belongs to a person, so pass the global `--user=<login>` of the
 * person who will save the settings in the browser.
 */
final class RecordCommand {

	/**
	 * The engine.
	 *
	 * @var Engine
	 */
	private Engine $engine;

	/**
	 * The recorder.
	 *
	 * @var Recorder
	 */
	private Recorder $recorder;

	/**
	 * Sets up the command.
	 *
	 * @param Engine   $engine   The engine.
	 * @param Recorder $recorder The recorder.
	 */
	public function __construct( Engine $engine, Recorder $recorder ) {
		$this->engine   = $engine;
		$this->recorder = $recorder;
	}

	/**
	 * Starts recording the options a settings screen changes.
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-config-sync record start --user=admin
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function start( $args, $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WP-CLI passes both.
		$this->user();
		$this->recorder->start();
		\WP_CLI::success( 'Recording. Save the settings in the browser as this user, then run record stop.' );
	}

	/**
	 * Stops recording and lists what changed, as patterns.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, json, csv, yaml or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-config-sync record stop --user=admin
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function stop( $args, $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WP-CLI passes both.
		$this->user();
		$this->recorder->stop();
		$this->show( (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'table' ) );
	}

	/**
	 * Lists what the recording saw, as patterns, without stopping it.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, json, csv, yaml or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function status( $args, $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WP-CLI passes both.
		$this->user();
		$this->show( (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'table' ) );
	}

	/**
	 * Adds patterns from the recording to the tracked options, and ends it.
	 *
	 * ## OPTIONS
	 *
	 * [<pattern>...]
	 * : Patterns to add. Default: every suggestion.
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-config-sync record track --user=admin
	 *     wp axle-config-sync record track 'wpseo_*' --user=admin
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function track( $args, $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WP-CLI passes both.
		$this->user();
		$state = $this->recorder->state();
		if ( 'idle' === $state['state'] ) {
			\WP_CLI::error( 'There is no recording for this user. Run record start first.' );
			return;
		}

		$active = array_map( 'strval', (array) get_option( 'active_plugins', array() ) );
		$rows   = $this->recorder->review( array_keys( $state['names'] ), $this->engine->secrets(), $active );
		$chosen = array();
		foreach ( $rows as $row ) {
			if ( ! $args || in_array( $row['pattern'], array_map( 'strval', $args ), true ) ) {
				$chosen[ $row['pattern'] ] = $row['owner'];
			}
		}

		$added = $this->recorder->track( $chosen );
		if ( ! $added ) {
			\WP_CLI::error( 'Nothing to track.' );
			return;
		}
		$note = $this->engine->rules()->saved_note();
		\WP_CLI::success( 'Now tracking: ' . implode( ', ', $added ) . ( '' !== $note ? '. ' . $note : '' ) );
	}

	/**
	 * Throws the recording away.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function clear( $args, $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WP-CLI passes both.
		$this->user();
		$this->recorder->clear();
		\WP_CLI::success( 'The recording was discarded.' );
	}

	/**
	 * Needs a current user: the global --user flag.
	 */
	private function user(): void {
		if ( get_current_user_id() < 1 ) {
			\WP_CLI::error( 'A recording belongs to a person. Add --user=<login>.' );
		}
	}

	/**
	 * Prints the suggestions.
	 *
	 * @param string $format Format.
	 */
	private function show( string $format ): void {
		$state  = $this->recorder->state();
		$active = array_map( 'strval', (array) get_option( 'active_plugins', array() ) );
		$rows   = array();
		foreach ( $this->recorder->review( array_keys( $state['names'] ), $this->engine->secrets(), $active ) as $row ) {
			$rows[] = array(
				'pattern' => $row['pattern'],
				'changed' => count( $row['recorded'] ),
				'matches' => $row['matches'],
				'secrets' => $row['secrets'],
				'owner'   => $row['owner'],
				'narrow'  => $row['narrow'] ? 'yes' : 'no',
			);
		}

		// A script reading csv, json or yaml gets the list alone on standard output, empty or not.
		if ( 'table' === $format ) {
			\WP_CLI::log( sprintf( 'State: %s.', $state['state'] ) );
		}
		if ( 'count' === $format ) {
			\WP_CLI::line( (string) count( $rows ) );
		} elseif ( $rows || 'table' !== $format ) {
			\WP_CLI\Utils\format_items( $format, $rows, array( 'pattern', 'changed', 'matches', 'secrets', 'owner', 'narrow' ) );
		}
	}
}
