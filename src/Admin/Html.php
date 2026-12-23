<?php
/**
 * The markup the screens build from escaped parts.
 *
 * @package AryanX\Axle\ConfigSync
 */

namespace AryanX\Axle\ConfigSync\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * One allowed-list for the small pieces of markup that helpers return (badges,
 * times, one-button forms), so each echo of them goes through wp_kses() at the
 * point of output instead of being trusted.
 */
final class Html {

	/**
	 * Tags and attributes the screens print.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed(): array {
		static $allowed = null;

		if ( null === $allowed ) {
			$allowed = array_merge(
				wp_kses_allowed_html( 'post' ),
				array(
					'form'    => array(
						'action' => true,
						'method' => true,
						'class'  => true,
						'id'     => true,
					),
					'input'   => array(
						'type'       => true,
						'name'       => true,
						'value'      => true,
						'id'         => true,
						'class'      => true,
						'aria-label' => true,
					),
					'button'  => array(
						'type'  => true,
						'class' => true,
						'id'    => true,
					),
					'time'    => array(
						'class'    => true,
						'datetime' => true,
						'title'    => true,
					),
					'section' => array(
						'class'           => true,
						'aria-labelledby' => true,
					),
				)
			);
		}

		return $allowed;
	}
}
