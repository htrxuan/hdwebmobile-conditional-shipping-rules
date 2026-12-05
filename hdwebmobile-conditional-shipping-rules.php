<?php

/**
 * Plugin Name: HDWebmobile Conditional Shipping Rules
 * Plugin URI: https://hdwebmobile.com/plugins/hdwebmobile-conditional-shipping-rules/
 * Description: Hide shipping methods or change their cost based on cart total, weight, categories, customer role, country and more.
 * Version: 1.0.0
 * Author: htrxuan - Han Tran
 * Author URI: https://hdwebmobile.com/
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: hdwebmobile-conditional-shipping-rules
 * Domain Path: /languages
 * Requires Plugins: woocommerce
 * Requires PHP: 7.4
 * Requires at least: 6.4
 */

namespace htrxuan\hdcsr;

if (!defined('ABSPATH')) {
    exit;
}

define('HDCSR_VERSION', '1.0.0');
define('HDCSR_PLUGIN_FILE', __FILE__);
define('HDCSR_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('HDCSR_PLUGIN_URL', plugin_dir_url(__FILE__));

require_once HDCSR_PLUGIN_DIR . 'includes/class-hdcsr-activator.php';

register_activation_hook(__FILE__, array(HDCSR_Activator::class, 'activate'));

add_action('before_woocommerce_init', function () {
    if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', HDCSR_PLUGIN_FILE, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', HDCSR_PLUGIN_FILE, true);
    }
});

add_action('plugins_loaded', function () {
    require_once HDCSR_PLUGIN_DIR . 'includes/class-hdcsr-core.php';
    HDCSR_Core::get_instance();
});

add_filter('plugin_action_links_' . plugin_basename(__FILE__), function ($links) {
    $donate_link = '<a href="https://paypal.me/htrxuan/20" target="_blank" rel="noopener noreferrer">' . esc_html__('Donate', 'hdwebmobile-conditional-shipping-rules') . '</a>';
    array_unshift($links, $donate_link);
    return $links;
});
