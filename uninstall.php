<?php
/**
 * Removes settings and temporary data when the plugin is deleted. Payment
 * details on orders are kept for bookkeeping.
 *
 * @package Revamped_WiPay_WooCommerce
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

/**
 * Clean up the current site.
 */
function rgy_wipay_uninstall_site() {
    global $wpdb;

    delete_option('woocommerce_rgy_wipay_settings');
    delete_transient('rgy_wipay_update_payload');
    wp_clear_scheduled_hook('rgy_wipay_cleanup_pending_orders');

    // Exchange rates, rate limits, connection checks and locks.
    $prefixes = array(
        '_transient_rgy_wipay_',
        '_transient_timeout_rgy_wipay_',
        'rgy_wipay_fx_fallback_',
        'rgy_wipay_lock_',
    );
    foreach ($prefixes as $prefix) {
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like($prefix) . '%'));
    }
}

if (is_multisite()) {
    foreach (get_sites(array('fields' => 'ids', 'number' => 0)) as $rgy_wipay_site_id) {
        switch_to_blog($rgy_wipay_site_id);
        rgy_wipay_uninstall_site();
        restore_current_blog();
    }
} else {
    rgy_wipay_uninstall_site();
}

delete_site_transient('rgy_wipay_update_info_v2');
delete_site_transient('rgy_wipay_update_check_failed');
