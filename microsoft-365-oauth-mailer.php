<?php
/**
 * Plugin Name:       Microsoft 365 OAuth Mailer
 * Plugin URI:        https://github.com/manpreetdev21/microsoft-365-oauth-mailer
 * Description:       Routes all WordPress wp_mail() email through Microsoft 365 using OAuth 2.0 (Modern Authentication) and the Microsoft Graph API. No basic SMTP authentication, no paid third-party mail service.
 * Version:           1.0.0
 * Requires at least: 5.9
 * Requires PHP:      8.0
 * Author:            Manpreet Singh
 * Author URI:        https://github.com/manpreetdev21/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       microsoft-365-oauth-mailer
 * Domain Path:       /languages
 *
 * @package Microsoft_365_OAuth_Mailer
 */

defined( 'ABSPATH' ) || exit;

define( 'M365OM_VERSION', '1.0.0' );
define( 'M365OM_FILE', __FILE__ );
define( 'M365OM_DIR', plugin_dir_path( __FILE__ ) );
define( 'M365OM_URL', plugin_dir_url( __FILE__ ) );
define( 'M365OM_BASENAME', plugin_basename( __FILE__ ) );

require_once M365OM_DIR . 'includes/class-m365om-crypto.php';
require_once M365OM_DIR . 'includes/class-m365om-logger.php';
require_once M365OM_DIR . 'includes/class-m365om-settings.php';
require_once M365OM_DIR . 'includes/class-m365om-oauth.php';
require_once M365OM_DIR . 'includes/class-m365om-graph.php';
require_once M365OM_DIR . 'includes/class-m365om-mailer.php';
require_once M365OM_DIR . 'includes/class-m365om-admin.php';

/**
 * Bootstrap.
 */
final class M365OM_Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var M365OM_Plugin|null
	 */
	private static ?M365OM_Plugin $instance = null;

	/**
	 * Get the shared instance.
	 *
	 * @return M365OM_Plugin
	 */
	public static function instance(): M365OM_Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Wire up hooks.
	 */
	private function __construct() {
		add_action( 'init', array( $this, 'load_textdomain' ) );

		// Mail interception is always registered; it no-ops when not connected.
		( new M365OM_Mailer() )->register();

		// OAuth callback / connect / disconnect endpoints.
		( new M365OM_OAuth() )->register();

		if ( is_admin() ) {
			( new M365OM_Admin() )->register();
		}
	}

	/**
	 * Load translations from /languages.
	 *
	 * @return void
	 */
	public function load_textdomain(): void {
		load_plugin_textdomain(
			'microsoft-365-oauth-mailer',
			false,
			dirname( M365OM_BASENAME ) . '/languages'
		);
	}
}

add_action( 'plugins_loaded', array( 'M365OM_Plugin', 'instance' ) );

/**
 * Deactivation: nothing destructive, just clear the transient state values.
 */
register_deactivation_hook(
	__FILE__,
	static function () {
		M365OM_OAuth::purge_state_transients();
	}
);
