<?php
/**
 * Plugin Name:       TADL Object Cache
 * Description:       Use Redis to reduce repeated database work on dynamic WordPress requests.
 * Version:           0.3.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Requires Plugins:  tadl-site-versions
 * Author:            Traverse Area District Library
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       tadl-object-cache
 * Update URI:        https://wordpress.tools.tadl.org/plugins/tadl-object-cache
 */

defined( 'ABSPATH' ) || exit;

( require __DIR__ . '/includes/tadl-plugin-updates.php' )( __FILE__ );

require_once __DIR__ . '/includes/admin.php';

TADL\ObjectCache\register_admin( __FILE__ );
register_activation_hook( __FILE__, 'TADL\ObjectCache\enable_on_activation' );
register_deactivation_hook( __FILE__, 'TADL\ObjectCache\remove_drop_in' );
