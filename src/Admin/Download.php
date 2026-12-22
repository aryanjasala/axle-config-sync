<?php
/**
 * Sends a file as a download.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Writes a download to the output stream with the headers a download needs, so
 * a file is never printed as if it were markup.
 */
final class Download {

	/**
	 * Sends a string and stops.
	 *
	 * @param string $body     File contents.
	 * @param string $type     Content type.
	 * @param string $filename File name.
	 */
	public static function send( string $body, string $type, string $filename ): void {
		self::headers( $type, $filename, strlen( $body ) );

		$out = fopen( 'php://output', 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- The response stream, not a file on disk.
		if ( false !== $out ) {
			fwrite( $out, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_fwrite -- The response stream.
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- The response stream.
		}
		exit;
	}

	/**
	 * Sends a file this request built, deletes it, and stops.
	 *
	 * @param string $path     Absolute path.
	 * @param string $type     Content type.
	 * @param string $filename File name.
	 */
	public static function send_file( string $path, string $type, string $filename ): void {
		$body = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- A file this request just built.
		wp_delete_file( $path );

		self::send( $body, $type, $filename );
	}

	/**
	 * Download headers.
	 *
	 * @param string $type     Content type.
	 * @param string $filename File name.
	 * @param int    $length   Body length in bytes.
	 */
	private static function headers( string $type, string $filename, int $length ): void {
		nocache_headers();
		header( 'Content-Type: ' . $type );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $filename ) . '"' );
		header( 'Content-Length: ' . $length );
		header( 'X-Content-Type-Options: nosniff' );
	}
}
