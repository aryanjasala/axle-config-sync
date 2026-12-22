<?php
/**
 * Records which options a settings screen changed, so they can be tracked.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync;

use AryanX\Axle\ConfigSync\Providers\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Press Record, save the settings of a plugin, press Stop: the options that
 * were added or updated in between come back grouped by prefix, ready to be
 * tracked with the right owner. The window lives in a transient per person,
 * so it survives the redirect after a save. Only option names and counts are
 * kept, never values, and it ends by itself after a while.
 */
final class Recorder implements Service {

	public const KEY = 'axle_config_sync_rec_';

	/**
	 * Tracking rules.
	 *
	 * @var Rules
	 */
	private Rules $rules;

	/**
	 * The recording of the current person, loaded once per request.
	 *
	 * @var array|null
	 */
	private ?array $current = null;

	/**
	 * Sets up the recorder.
	 *
	 * @param Rules $rules Tracking rules.
	 */
	public function __construct( Rules $rules ) {
		$this->rules = $rules;
	}

	/**
	 * Listens for option writes.
	 */
	public function register(): void {
		add_action( 'updated_option', array( $this, 'on_updated' ), 10, 1 );
		add_action( 'added_option', array( $this, 'on_added' ), 10, 1 );
	}

	/**
	 * How long a recording lasts, in minutes.
	 *
	 * @return int 1 to 240, default 30.
	 */
	public static function minutes(): int {
		/**
		 * Filters how many minutes a recording lasts before it stops by itself.
		 *
		 * @param int $minutes Default 30.
		 */
		return max( 1, min( 240, (int) apply_filters( 'axle_config_sync_record_minutes', 30 ) ) );
	}

	/**
	 * How many different options one recording keeps.
	 *
	 * @return int 10 to 2000, default 300.
	 */
	public static function limit(): int {
		/**
		 * Filters how many different options one recording keeps.
		 *
		 * @param int $limit Default 300.
		 */
		return max( 10, min( 2000, (int) apply_filters( 'axle_config_sync_record_limit', 300 ) ) );
	}

	/**
	 * The recording of a person: state is idle, recording or stopped.
	 *
	 * @param int $user User ID, or 0 for the current person.
	 * @return array{state: string, started: int, stopped: int, names: array<string, int>, full: bool}
	 */
	public function state( int $user = 0 ): array {
		$user  = $user > 0 ? $user : get_current_user_id();
		$saved = $user > 0 ? get_transient( self::KEY . $user ) : false;
		$out   = array(
			'state'   => 'idle',
			'started' => 0,
			'stopped' => 0,
			'names'   => array(),
			'full'    => false,
		);
		if ( ! is_array( $saved ) ) {
			return $out;
		}

		$out['state']   = 'stopped' === ( $saved['state'] ?? '' ) ? 'stopped' : 'recording';
		$out['started'] = (int) ( $saved['started'] ?? 0 );
		$out['stopped'] = (int) ( $saved['stopped'] ?? 0 );
		$out['full']    = ! empty( $saved['full'] );
		foreach ( (array) ( $saved['names'] ?? array() ) as $name => $count ) {
			$out['names'][ (string) $name ] = max( 1, (int) $count );
		}

		if ( 'recording' === $out['state'] && $out['started'] + self::minutes() * MINUTE_IN_SECONDS < time() ) {
			$out['state']   = 'stopped';
			$out['stopped'] = $out['started'] + self::minutes() * MINUTE_IN_SECONDS;
		}

		return $out;
	}

	/**
	 * Starts a recording, replacing any earlier one.
	 *
	 * @param int $user User ID, or 0 for the current person.
	 */
	public function start( int $user = 0 ): void {
		$user = $user > 0 ? $user : get_current_user_id();
		$this->save( $user, 'recording', time(), 0, array(), false );
		$this->current = null;

		/**
		 * Fires when someone starts recording which options a settings screen changes.
		 *
		 * @param int $user_id The person.
		 */
		do_action( 'axle_config_sync_record_started', $user );
	}

	/**
	 * Stops the recording and keeps what it saw for review.
	 *
	 * @param int $user User ID, or 0 for the current person.
	 * @return string[] Option names, sorted.
	 */
	public function stop( int $user = 0 ): array {
		$user  = $user > 0 ? $user : get_current_user_id();
		$state = $this->state( $user );
		if ( 'idle' === $state['state'] ) {
			return array();
		}

		$names = $state['names'];
		ksort( $names );
		$this->save( $user, 'stopped', $state['started'], 'stopped' === $state['state'] && $state['stopped'] ? $state['stopped'] : time(), $names, $state['full'] );
		$this->current = null;

		/**
		 * Fires when a recording stops.
		 *
		 * @param string[] $names   Option names that changed.
		 * @param int      $user_id The person.
		 */
		do_action( 'axle_config_sync_record_stopped', array_keys( $names ), $user );

		return array_keys( $names );
	}

	/**
	 * Throws a recording away.
	 *
	 * @param int $user User ID, or 0 for the current person.
	 */
	public function clear( int $user = 0 ): void {
		$user = $user > 0 ? $user : get_current_user_id();
		delete_transient( self::KEY . $user );
		$this->current = null;
	}

	/**
	 * Option added.
	 *
	 * @param mixed $name Option name.
	 */
	public function on_added( $name ): void {
		$this->capture( is_string( $name ) ? $name : '' );
	}

	/**
	 * Option updated.
	 *
	 * @param mixed $name Option name.
	 */
	public function on_updated( $name ): void {
		$this->capture( is_string( $name ) ? $name : '' );
	}

	/**
	 * Notes an option write while a recording is on.
	 *
	 * @param string $name Option name.
	 */
	private function capture( string $name ): void {
		if ( '' === $name || '_' === $name[0] ) {
			return;
		}

		$user = get_current_user_id();
		if ( $user < 1 ) {
			return;
		}

		if ( null === $this->current ) {
			$this->current = $this->state( $user );
		}
		if ( 'recording' !== $this->current['state'] || $this->ignored( $name ) ) {
			return;
		}

		if ( ! isset( $this->current['names'][ $name ] ) && count( $this->current['names'] ) >= self::limit() ) {
			$this->current['full'] = true;
		} else {
			$this->current['names'][ $name ] = ( $this->current['names'][ $name ] ?? 0 ) + 1;
		}

		$this->save( $user, 'recording', $this->current['started'], 0, $this->current['names'], $this->current['full'] );
	}

	/**
	 * Whether a write is noise: not syncable, already tracked, caches and counters.
	 *
	 * @param string $name Option name.
	 * @return bool
	 */
	public function ignored( string $name ): bool {
		$ignore = ! Options::allowed( $name )
			|| in_array( $name, Options::core_names(), true )
			|| Rules::matches_any( $name, Options::ignored() )
			|| $this->rules->is_tracked( $name );

		/**
		 * Filters whether an option write is left out of a recording.
		 *
		 * @param bool   $ignore Default true for noise: caches, counters, options that cannot be synced, core settings and options already tracked.
		 * @param string $name   Option name.
		 */
		return (bool) apply_filters( 'axle_config_sync_record_ignore', $ignore, $name );
	}

	/**
	 * Stores the recording.
	 *
	 * @param int    $user    User ID.
	 * @param string $state   recording or stopped.
	 * @param int    $started Start time.
	 * @param int    $stopped Stop time.
	 * @param array  $names   Name => times.
	 * @param bool   $full    Whether the limit was hit.
	 */
	private function save( int $user, string $state, int $started, int $stopped, array $names, bool $full ): void {
		set_transient(
			self::KEY . $user,
			array(
				'state'   => $state,
				'started' => $started,
				'stopped' => $stopped,
				'names'   => $names,
				'full'    => $full,
			),
			self::minutes() * MINUTE_IN_SECONDS + HOUR_IN_SECONDS
		);
	}

	/**
	 * Groups option names into patterns: `prefix_*` when two or more share a
	 * prefix of at least 3 characters, the name itself otherwise.
	 *
	 * @param string[] $names Option names.
	 * @return array<string, string[]> Pattern => the recorded names it covers.
	 */
	public static function group( array $names ): array {
		$by_prefix = array();
		$single    = array();
		foreach ( array_unique( array_map( 'strval', $names ) ) as $name ) {
			$pos = strpos( $name, '_' );
			if ( false !== $pos && $pos >= 3 ) {
				$by_prefix[ substr( $name, 0, $pos + 1 ) ][] = $name;
			} else {
				$single[] = $name;
			}
		}

		$out = array();
		foreach ( $by_prefix as $prefix => $members ) {
			if ( count( $members ) >= 2 ) {
				sort( $members );
				$out[ $prefix . '*' ] = $members;
			} else {
				$single[] = $members[0];
			}
		}
		foreach ( $single as $name ) {
			$out[ $name ] = array( $name );
		}

		/**
		 * Filters the patterns suggested from a recording.
		 *
		 * @param array<string, string[]> $patterns Pattern => recorded option names it covers.
		 * @param string[]                $names    Every recorded option name.
		 */
		$out = (array) apply_filters( 'axle_config_sync_record_patterns', $out, $names );
		ksort( $out );

		return $out;
	}

	/**
	 * Guesses which active plugin owns a pattern, from the folder names.
	 *
	 * @param string   $pattern Pattern or name.
	 * @param string[] $active  Active plugin files such as `wordpress-seo/wp-seo.php`.
	 * @return string Plugin folder, or empty.
	 */
	public static function guess_owner( string $pattern, array $active ): string {
		$word = strtolower( trim( (string) strstr( $pattern . '_', '_', true ), '*' ) );
		if ( strlen( $word ) < 3 ) {
			return '';
		}

		foreach ( $active as $file ) {
			$folder = strtolower( (string) strstr( (string) $file, '/', true ) );
			$flat   = str_replace( '-', '', $folder );
			if ( '' !== $folder && ( $folder === $word || 0 === strpos( $folder, $word . '-' ) || $flat === $word || 0 === strpos( $flat, $word ) ) ) {
				return $folder;
			}
		}

		return '';
	}

	/**
	 * The review: each suggested pattern with what it covers now and which
	 * values will be masked.
	 *
	 * @param string[] $names  Recorded option names.
	 * @param Secrets  $secrets Secret detection.
	 * @param string[] $active  Active plugin files.
	 * @return array[] Rows of pattern, recorded, matches, secrets, owner, narrow.
	 */
	public function review( array $names, Secrets $secrets, array $active ): array {
		$rows = array();
		foreach ( self::group( $names ) as $pattern => $recorded ) {
			$matches = false !== strpos( (string) $pattern, '*' ) ? count( Options::names_like( (string) $pattern ) ) : count( $recorded );
			$masked  = 0;
			foreach ( $recorded as $name ) {
				$masked += count( $secrets->find( 'options/' . $name, get_option( $name ) ) );
			}

			$rows[] = array(
				'pattern'  => (string) $pattern,
				'recorded' => $recorded,
				'matches'  => $matches,
				'secrets'  => $masked,
				'owner'    => self::guess_owner( (string) $pattern, $active ),
				'narrow'   => Rules::is_narrow( (string) $pattern ),
			);
		}

		return $rows;
	}

	/**
	 * Adds patterns to the tracked rules and ends the recording.
	 *
	 * @param array<string, string> $patterns Pattern => owner plugin folder, or empty.
	 * @param int                   $user     User ID, or 0 for the current person.
	 * @return string[] Patterns that were added.
	 */
	public function track( array $patterns, int $user = 0 ): array {
		$rules = $this->rules->all();
		$added = array();
		foreach ( $patterns as $pattern => $owner ) {
			$pattern = Rules::clean_pattern( (string) $pattern );
			if ( '' === $pattern || ! Rules::is_narrow( $pattern ) || ( false === strpos( $pattern, '*' ) && ! Options::allowed( $pattern ) ) ) {
				continue;
			}
			$rules['options'][] = $pattern;
			$owner              = sanitize_key( (string) $owner );
			if ( '' !== $owner ) {
				$rules['owners'][ $pattern ] = $owner;
			}
			$added[] = $pattern;
		}

		if ( $added ) {
			$this->rules->save( $rules );

			/**
			 * Fires when patterns from a recording were added to the tracked options.
			 *
			 * @param string[] $patterns Patterns added.
			 * @param int      $user_id  The person.
			 */
			do_action( 'axle_config_sync_record_tracked', $added, $user > 0 ? $user : get_current_user_id() );
		}
		$this->clear( $user );

		return $added;
	}
}
