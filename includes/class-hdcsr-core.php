<?php

namespace htrxuan\hdcsr;

if (!defined('ABSPATH')) {
    exit;
}

final class HDCSR_Core
{

    private static $instance = null;

    public static function get_instance()
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct()
    {
        $this->includes();
        $this->init_hooks();
    }

    private function __clone()
    {
    }

    private function includes()
    {
        require_once HDCSR_PLUGIN_DIR . 'includes/class-hdcsr-rules.php';
        require_once HDCSR_PLUGIN_DIR . 'includes/class-hdcsr-engine.php';
        require_once HDCSR_PLUGIN_DIR . 'includes/class-hdcsr-admin.php';
    }

    private function init_hooks()
    {
        add_action('admin_notices', array($this, 'render_missing_woocommerce_notice'));

        if (!class_exists('WooCommerce')) {
            return;
        }

        // HDCSR_Admin owns the hdwebmobile_hub_tabs registration used by the shared hub
        // page, so it must load unconditionally (not only when is_admin()).
        HDCSR_Admin::get_instance();
        HDCSR_Engine::get_instance();
    }

    public function render_missing_woocommerce_notice()
    {
        $screen = get_current_screen();
        if (!$screen || 'plugins' !== $screen->id) {
            return;
        }

        if (!get_transient('hdcsr_wc_missing_notice')) {
            return;
        }
        delete_transient('hdcsr_wc_missing_notice');
        ?>
        <div class="notice notice-error is-dismissible">
            <p>
                <?php esc_html_e('HDWebmobile Conditional Shipping Rules requires WooCommerce to be installed and active. The plugin has been deactivated.', 'hdwebmobile-conditional-shipping-rules'); ?>
            </p>
        </div>
        <?php
    }
}
