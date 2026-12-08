<?php
/**
 * Plugin Name:       Sealmark
 * Description:       Add several watermarks and labels to your images, with safe undo.
 * Version:           1.0.0
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       sealmark
 *
 * @package Sealmark
 */

defined( 'ABSPATH' ) || exit;

define( 'SEALMARK_VERSION', '1.0.0' );
define( 'SEALMARK_FILE', __FILE__ );
define( 'SEALMARK_DIR', __DIR__ . '/' );

require_once SEALMARK_DIR . 'includes/class-sealmark-result.php';
require_once SEALMARK_DIR . 'includes/class-sealmark-files.php';
require_once SEALMARK_DIR . 'includes/class-sealmark-fonts.php';
require_once SEALMARK_DIR . 'includes/class-sealmark-jpeg-metadata.php';
require_once SEALMARK_DIR . 'includes/class-sealmark-engine-gd.php';
require_once SEALMARK_DIR . 'includes/class-sealmark-settings.php';
require_once SEALMARK_DIR . 'includes/class-sealmark-processor.php';
require_once SEALMARK_DIR . 'includes/class-sealmark-hooks.php';

Sealmark_Hooks::init();

if ( is_admin() ) {
	require_once SEALMARK_DIR . 'includes/admin/class-sealmark-admin.php';
	Sealmark_Admin::init();
	require_once SEALMARK_DIR . 'includes/admin/class-sealmark-media.php';
	require_once SEALMARK_DIR . 'includes/admin/class-sealmark-bulk.php';
	require_once SEALMARK_DIR . 'includes/admin/class-sealmark-status.php';
	require_once SEALMARK_DIR . 'includes/admin/class-sealmark-plugins-screen.php';
	Sealmark_Media::init();
	Sealmark_Bulk::init();
	Sealmark_Status::init();
	Sealmark_Plugins_Screen::init();
}
