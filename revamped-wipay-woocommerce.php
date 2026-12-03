<?php
/**
 * Plugin Name: Revamped WiPay Gateway for WooCommerce
 * Plugin URI: https://revamped.gy/wipay-woocommerce-plugin/
 * Description: Take credit and debit card payments in WooCommerce with WiPay. Customers pay on WiPay's hosted page and the order is checked and updated when they return.
 * Version: 1.4.1
 * Author: Revamped GY
 * Author URI: https://revamped.gy
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: revamped-wipay-woocommerce
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * Update URI: https://github.com/Revamped-GY/wipay-woocommerce
 *
 * WC requires at least: 6.0
 * WC tested up to: 11.3
 *
 * @package Revamped_WiPay_WooCommerce
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('RGY_WIPAY_WC_VERSION')) {
    define('RGY_WIPAY_WC_VERSION', '1.4.1');
}
if (!defined('RGY_WIPAY_WC_FILE')) {
    define('RGY_WIPAY_WC_FILE', __FILE__);
}
if (!defined('RGY_WIPAY_WC_PATH')) {
    define('RGY_WIPAY_WC_PATH', plugin_dir_path(__FILE__));
}
if (!defined('RGY_WIPAY_WC_URL')) {
    define('RGY_WIPAY_WC_URL', plugin_dir_url(__FILE__));
}

if (!defined('RGY_WIPAY_LOGO_URL')) {
    // Logo for both Classic and Blocks checkout, served from the store itself.
    define('RGY_WIPAY_LOGO_URL', RGY_WIPAY_WC_URL . 'assets/images/wipay-logo.webp');
}

if (!defined('RGY_WIPAY_GITHUB_REPO')) {
    // Releases published on this repository are offered as updates.
    define('RGY_WIPAY_GITHUB_REPO', 'Revamped-GY/wipay-woocommerce');
}

if (!defined('RGY_WIPAY_UPDATE_JSON_URL')) {
    // Used when GitHub cannot be reached. Versions before 1.3.0 read only this file.
    define('RGY_WIPAY_UPDATE_JSON_URL', 'https://revamped.gy/updates/revamped-wipay-woocommerce.json');
}

require_once RGY_WIPAY_WC_PATH . 'includes/class-rgy-wipay-settings.php';
require_once RGY_WIPAY_WC_PATH . 'includes/class-rgy-wipay-admin.php';
require_once RGY_WIPAY_WC_PATH . 'includes/class-rgy-wipay-updater.php';

final class RGY_WiPay_WooCommerce_Plugin {

    private static $instance = null;

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        // Run early so we can register Blocks hooks before WooCommerce Blocks fires woocommerce_blocks_loaded.
        add_action('plugins_loaded', array($this, 'init'), 1);
        add_action('init', array($this, 'load_textdomain'));
        add_action('admin_notices', array($this, 'maybe_show_woocommerce_notice'));
    }


    public function load_textdomain() {
        load_plugin_textdomain('revamped-wipay-woocommerce', false, dirname(plugin_basename(RGY_WIPAY_WC_FILE)) . '/languages');
    }

    public function init() {
        rgy_wipay_schedule_cleanup();

        // Updates and the settings page work even when WooCommerce is inactive.
        RGY_WiPay_Updater::instance();
        if (is_admin()) {
            RGY_WiPay_Admin::instance();
        }

        if (!$this->is_woocommerce_active()) {
            return;
        }

        require_once RGY_WIPAY_WC_PATH . 'includes/class-rgy-wipay-gateway.php';
        require_once RGY_WIPAY_WC_PATH . 'includes/class-rgy-wipay-return.php';
        require_once RGY_WIPAY_WC_PATH . 'includes/class-rgy-wipay-blocks.php';
        require_once RGY_WIPAY_WC_PATH . 'includes/class-rgy-wipay-order-view.php';

        RGY_WiPay_Blocks::instance();
        RGY_WiPay_Order_View::instance();

        add_filter('woocommerce_payment_gateways', array($this, 'register_gateway'));
        add_action('woocommerce_api_rgy_wipay_return', array('RGY_WiPay_Return', 'handle'));
        add_filter('woocommerce_rest_prepare_payment_gateway', array($this, 'hide_api_keys'), 10, 2);
        add_filter('woocommerce_gateway_rgy_wipay_settings_values', array($this, 'keep_api_keys'));
        add_filter('woocommerce_get_order_item_totals', array($this, 'show_transaction_id'), 10, 2);
    }

    /**
     * Show the customer the WiPay transaction ID on the order page, in their
     * account and in order emails, so they can quote it to WiPay or the store.
     */
    public function show_transaction_id($rows, $order) {
        if (!is_array($rows) || !$order instanceof WC_Order || 'rgy_wipay' !== $order->get_payment_method() || '' === (string) $order->get_transaction_id()) {
            return $rows;
        }
        $row      = array('rgy_wipay_transaction' => array(
            'label' => __('WiPay transaction ID:', 'revamped-wipay-woocommerce'),
            'value' => esc_html($order->get_transaction_id()),
        ));
        $position = array_search('payment_method', array_keys($rows), true);
        $position = false === $position ? count($rows) : $position + 1;
        return array_slice($rows, 0, $position, true) + $row + array_slice($rows, $position, null, true);
    }

    /**
     * WooCommerce's REST API would return the saved API keys in plain text.
     */
    public function hide_api_keys($response, $gateway) {
        if ($response instanceof WP_REST_Response && $gateway instanceof WC_Payment_Gateway && 'rgy_wipay' === $gateway->id) {
            $data = $response->get_data();
            foreach (array('api_key_live', 'api_key_sandbox') as $key) {
                if (isset($data['settings'][$key]['value'])) {
                    $data['settings'][$key]['value'] = '';
                }
            }
            $response->set_data($data);
        }
        return $response;
    }

    /**
     * A REST client that reads the settings and writes them all back sends
     * empty keys. The saved ones stay.
     */
    public function keep_api_keys($values) {
        $saved = RGY_WiPay_Settings::all();
        foreach (array('api_key_live', 'api_key_sandbox') as $key) {
            if (is_array($values) && isset($values[$key]) && '' === $values[$key]) {
                $values[$key] = $saved[$key];
            }
        }
        return $values;
    }

    public function register_gateway($gateways) {
        $gateways[] = 'RGY_WiPay_Gateway';
        return $gateways;
    }

    public function is_woocommerce_active() {
        return class_exists('WooCommerce') && function_exists('WC');
    }

    public function maybe_show_woocommerce_notice() {
        if ($this->is_woocommerce_active()) {
            return;
        }

        if (!current_user_can('activate_plugins')) {
            return;
        }

        echo '<div class="notice notice-error"><p>';
        echo esc_html__('Revamped WiPay Gateway for WooCommerce requires WooCommerce to be installed and active.', 'revamped-wipay-woocommerce');
        echo '</p></div>';
    }
}

RGY_WiPay_WooCommerce_Plugin::instance();

// --- Stale pending order cleanup (daily cron) ---

register_activation_hook(RGY_WIPAY_WC_FILE, 'rgy_wipay_activate');
function rgy_wipay_activate() {
    rgy_wipay_schedule_cleanup();
}

/**
 * Activation hooks do not run when a plugin is updated, so sites that came
 * from an older version are scheduled here as well.
 */
function rgy_wipay_schedule_cleanup() {
    if (function_exists('wp_next_scheduled') && !wp_next_scheduled('rgy_wipay_cleanup_pending_orders')) {
        wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'rgy_wipay_cleanup_pending_orders');
    }
}

register_deactivation_hook(RGY_WIPAY_WC_FILE, 'rgy_wipay_deactivate');
function rgy_wipay_deactivate() {
    wp_clear_scheduled_hook('rgy_wipay_cleanup_pending_orders');
}

add_action('rgy_wipay_cleanup_pending_orders', 'rgy_wipay_do_cleanup_pending_orders');
function rgy_wipay_do_cleanup_pending_orders() {
    if (!class_exists('RGY_WiPay_Return')) {
        return;
    }

    $max_age = absint(apply_filters('rgy_wipay_pending_order_max_age', 4 * HOUR_IN_SECONDS));
    if ($max_age < HOUR_IN_SECONDS) {
        $max_age = HOUR_IN_SECONDS;
    }

    // A timestamp keeps the comparison to the second. A date string is
    // compared by day only.
    $orders = wc_get_orders(array(
        'status'         => 'pending',
        'payment_method' => 'rgy_wipay',
        'date_created'   => '<' . (time() - $max_age),
        'limit'          => -1,
        'return'         => 'ids',
    ));

    $cancelled = 0;
    foreach ($orders as $order_id) {
        $lock = RGY_WiPay_Return::lock_order($order_id);
        if (!$lock) {
            continue;
        }
        $order = RGY_WiPay_Return::fresh_order($order_id);
        $stale = $order
            && $order->has_status('pending')
            && 'admin' !== $order->get_created_via()
            && '' === (string) $order->get_meta('_rgy_wipay_paid_transaction_id')
            // WiPay may have taken a payment that is not recorded yet.
            && !RGY_WiPay_Order_View::needs_check($order)
            // The customer may have opened a new payment page for an older order.
            && (time() - absint($order->get_meta('_rgy_wipay_return_ts'))) >= $max_age;
        if ($stale) {
            $order->update_status('cancelled', __('Auto-cancelled: WiPay payment was not completed within the allowed window.', 'revamped-wipay-woocommerce'));
        }
        RGY_WiPay_Return::unlock($lock);
        if (!$stale) {
            continue;
        }
        // The rest wait for the next day, so one run stays short.
        if (++$cancelled >= 50) {
            break;
        }
    }
}
