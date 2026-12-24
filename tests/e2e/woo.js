// WooCommerce for the specs that need a shop.
const { wp } = require( './utils' );

/** The WooCommerce release that still supports the WordPress of this leg. */
function wooVersion() {
	const [ major, minor ] = wp( 'core', 'version' ).split( '.' ).map( Number );
	if ( major === 6 ) {
		return minor < 8 ? '9.6.3' : '10.4.3';
	}
	return '11.4.1';
}

/** Installs and activates it in the test site. Never mounted, so nothing of this plugin is touched. */
function installWooCommerce() {
	wp( 'plugin', 'install', 'woocommerce', `--version=${ wooVersion() }`, '--force', '--activate' );
	wp( 'transient', 'delete', '_wc_activation_redirect' );
}

module.exports = { installWooCommerce };
