<?php

/**
 * Removes the stored shipping rules. Orders and shipping zones are never touched.
 */
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

delete_option('hdcsr_rules');
delete_option('hdcsr_rules_version');
