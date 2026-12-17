<?php
/**
 * Plugin Name:       Sylar Image Converter – WebP & AVIF
 * Description:       Converts JPEG, PNG, GIF, BMP, WebP and AVIF images to WebP or AVIF on your own server, right away or in the background on a schedule. Safely updates their links and can restore the originals. No external services.
 * Version:           1.8.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            Sylar
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       sylar-image-converter
 * Domain Path:       /languages
 *
 * @package Sylar_Image_Converter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SYIC_VERSION', '1.8.0' );
define( 'SYIC_FILE', __FILE__ );
define( 'SYIC_DIR', plugin_dir_path( __FILE__ ) );
define( 'SYIC_URL', plugin_dir_url( __FILE__ ) );

require_once SYIC_DIR . 'includes/class-syic-settings.php';
require_once SYIC_DIR . 'includes/class-syic-encoder.php';
require_once SYIC_DIR . 'includes/class-syic-references.php';
require_once SYIC_DIR . 'includes/class-syic-store.php';
require_once SYIC_DIR . 'includes/class-syic-converter.php';
require_once SYIC_DIR . 'includes/class-syic-queue.php';
require_once SYIC_DIR . 'includes/class-syic-jobs.php';
require_once SYIC_DIR . 'includes/class-syic-cron.php';
require_once SYIC_DIR . 'includes/class-syic-runner.php';
require_once SYIC_DIR . 'includes/class-syic-cleaner.php';
require_once SYIC_DIR . 'includes/class-syic-archive.php';
require_once SYIC_DIR . 'includes/class-syic-hooks.php';

if ( is_admin() ) {
	require_once SYIC_DIR . 'includes/class-syic-admin.php';
	require_once SYIC_DIR . 'includes/class-syic-page.php';
	require_once SYIC_DIR . 'includes/class-syic-page-schedule.php';
	require_once SYIC_DIR . 'includes/class-syic-page-excluded.php';
}

/**
 * Loads translations. Ukrainian is bundled; every other language falls back to English.
 *
 * WordPress uses the profile language of the current user in the admin area.
 */
function syic_load_textdomain() {
	load_plugin_textdomain( 'sylar-image-converter', false, dirname( plugin_basename( SYIC_FILE ) ) . '/languages' );
}
add_action( 'init', 'syic_load_textdomain', 0 );

register_activation_hook( __FILE__, array( 'SYIC_Store', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'SYIC_Store', 'deactivate' ) );

SYIC_Hooks::init();
SYIC_Cron::init();
SYIC_Runner::init();
SYIC_Cleaner::init();

if ( is_admin() ) {
	SYIC_Admin::init();
}
