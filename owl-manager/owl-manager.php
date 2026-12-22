<?php
/**
 * Plugin Name:       Owl Manager – tävlingsanmälan
 * Description:       Föreningar anmäler lyftare till tävlingar och serieomgångar, betalar via WooCommerce och kan rätta sin anmälan. Gör grupper, klovarschema och domarschema och exporterar allt i en fil som går rakt in i OWLCMS.
 * Version:           0.26.0
 * Requires at least: 6.4
 * Requires PHP:      8.0
 * Author:            Stockholms Tyngdlyftningsförbund
 * Text Domain:       owl-manager
 * License:           GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

define( 'OWLM_VERSION', '0.26.0' );
define( 'OWLM_FILE', __FILE__ );
define( 'OWLM_DIR', plugin_dir_path( __FILE__ ) );
define( 'OWLM_URL', plugin_dir_url( __FILE__ ) );

require_once OWLM_DIR . 'includes/class-owlm-data.php';
require_once OWLM_DIR . 'includes/class-owlm-install.php';
require_once OWLM_DIR . 'includes/class-owlm-xlsx.php';
require_once OWLM_DIR . 'includes/class-owlm-competitions.php';
require_once OWLM_DIR . 'includes/class-owlm-licenses.php';
require_once OWLM_DIR . 'includes/class-owlm-judges.php';
require_once OWLM_DIR . 'includes/class-owlm-registrations.php';
require_once OWLM_DIR . 'includes/class-owlm-schedule.php';
require_once OWLM_DIR . 'includes/class-owlm-frontend.php';
require_once OWLM_DIR . 'includes/class-owlm-account.php';
require_once OWLM_DIR . 'includes/class-owlm-woocommerce.php';
require_once OWLM_DIR . 'includes/class-owlm-export.php';
require_once OWLM_DIR . 'includes/class-owlm-admin.php';
require_once OWLM_DIR . 'includes/class-owlm-entries-admin.php';
require_once OWLM_DIR . 'includes/class-owlm-schedule-admin.php';
require_once OWLM_DIR . 'includes/class-owlm-shortcuts.php';
require_once OWLM_DIR . 'includes/class-owlm-import.php';
require_once OWLM_DIR . 'includes/class-owlm-testmode.php';
require_once OWLM_DIR . 'includes/class-owlm-results.php';
require_once OWLM_DIR . 'includes/class-owlm-records.php';
require_once OWLM_DIR . 'includes/class-owlm-clubs-admin.php';
require_once OWLM_DIR . 'includes/class-owlm-ledger.php';
require_once OWLM_DIR . 'includes/class-owlm-invoice.php';
require_once OWLM_DIR . 'includes/class-owlm-swish.php';
require_once OWLM_DIR . 'includes/class-owlm-plusgiro.php';

register_activation_hook( __FILE__, array( 'OWLM_Install', 'activate' ) );

add_action(
	'plugins_loaded',
	static function () {
		OWLM_Install::maybe_upgrade();
		OWLM_Competitions::init();
		OWLM_Licenses::init();
		OWLM_Judges::init();
		OWLM_Frontend::init();
		OWLM_Account::init();
		OWLM_WooCommerce::init();
		OWLM_Export::init();
		OWLM_Admin::init();
		OWLM_Entries_Admin::init();
		OWLM_Clubs_Admin::init();
		OWLM_Ledger::init();
		OWLM_Invoice::init();
		OWLM_Swish::init();
		OWLM_Plusgiro::init();
		OWLM_Schedule_Admin::init();
		OWLM_Shortcuts::init();
		OWLM_Testmode::init();
		OWLM_Results::init();
	}
);
