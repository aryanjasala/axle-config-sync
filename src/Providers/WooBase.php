<?php
/**
 * What the WooCommerce providers share.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Providers;

use AryanX\Axle\ConfigSync\Codec;
use AryanX\Axle\ConfigSync\Messages;
use AryanX\Axle\ConfigSync\References;
use AryanX\Axle\ConfigSync\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Items read and write values that hold no IDs, so references and IDs never
 * meet. A file is checked as a whole in resolve(): anything it cannot apply
 * blocks the item, so a shop never gets half a rate table.
 */
abstract class WooBase extends Base {

	/**
	 * Whether WooCommerce is active.
	 *
	 * @return bool
	 */
	abstract protected function active(): bool;

	/**
	 * The capability that changing shipping and tax needs, on top of the plugin's own.
	 *
	 * @return string
	 */
	public static function capability(): string {
		/**
		 * Filters the capability needed to apply or undo WooCommerce shipping and tax.
		 *
		 * @param string $capability Default manage_woocommerce.
		 */
		$cap = (string) apply_filters( 'axle_config_sync_woo_capability', 'manage_woocommerce' );

		return '' !== trim( $cap ) ? $cap : 'manage_woocommerce';
	}

	/**
	 * Shipping and tax need the shop capability to read as well as to change.
	 *
	 * @param string $id Item ID.
	 * @return string[]
	 */
	public function capabilities( string $id ): array {
		// Without WooCommerce nobody has its capability, and the files are kept and shown as blocked.
		return $this->active() ? array( self::capability() ) : array( 'manage_options' );
	}

	/**
	 * Nothing to turn into a reference.
	 *
	 * @param string     $id    Item ID.
	 * @param mixed      $value Value.
	 * @param References $refs  Reference helper.
	 * @return mixed
	 */
	public function references( string $id, $value, References $refs ) {
		return $value;
	}

	/**
	 * Whether WooCommerce and the person allow it.
	 *
	 * @param string $id   Item ID.
	 * @param array  $args Apply options.
	 * @return string
	 */
	public function gate( string $id, array $args ): string {
		if ( ! $this->active() ) {
			return Messages::get( 'woo_inactive' );
		}

		// WP-CLI without --user has nobody signed in, and already has the whole server.
		return Settings::acting_person() && ! current_user_can( self::capability() ) ? Messages::get( 'woo_capability', self::capability() ) : '';
	}

	/**
	 * WooCommerce owns it.
	 *
	 * @param string $id Item ID.
	 * @return string
	 */
	public function owner( string $id ): string {
		return 'woocommerce';
	}

	/**
	 * Every change to these changes what a customer pays.
	 *
	 * @param string $id     Item ID.
	 * @param mixed  $before Live value.
	 * @param mixed  $after  New value.
	 * @return string
	 */
	public function danger( string $id, $before, $after ): string {
		return Codec::same( $before, $after ) ? '' : Messages::get( 'dangerous_prices' );
	}

	/**
	 * Stops a write that could not go through.
	 *
	 * @param string $id Item ID.
	 * @throws \RuntimeException When the gate says no.
	 */
	protected function assert_can_write( string $id ): void {
		$reason = $this->gate( $id, array() );
		if ( '' !== $reason ) {
			throw new \RuntimeException( esc_html( $reason ) );
		}
	}

	/**
	 * A problem that blocks the item.
	 *
	 * @param array  $problems Problems.
	 * @param string $message  What is wrong.
	 */
	protected static function block( array &$problems, string $message ): void {
		$problems[] = array(
			'type'    => 'woo',
			'message' => $message,
			'block'   => true,
		);
	}
}
