<?php
/**
 * Settings page, its AJAX actions and the links that lead to it.
 *
 * @package Revamped_WiPay_WooCommerce
 */

if (!defined('ABSPATH')) {
    exit;
}

final class RGY_WiPay_Admin {

    const PAGE = 'rgy-wipay';
    const NONCE = 'rgy_wipay_settings';
    const CAPABILITY = 'manage_woocommerce';

    private static $instance = null;

    /** @var string Hook suffix of the settings page. */
    private $hook = '';

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action('admin_menu', array($this, 'register_menu'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_assets'));
        add_action('load-woocommerce_page_wc-settings', array($this, 'redirect_from_woocommerce'));
        add_action('admin_post_rgy_wipay_save', array($this, 'save_without_script'));
        add_action('wp_ajax_rgy_wipay_save', array($this, 'ajax_save'));
        add_action('wp_ajax_rgy_wipay_test', array($this, 'ajax_test'));
        add_action('wp_ajax_rgy_wipay_rate', array($this, 'ajax_rate'));
        add_filter('plugin_action_links_' . plugin_basename(RGY_WIPAY_WC_FILE), array($this, 'action_links'));
        add_action('admin_init', array($this, 'privacy_text'));
    }

    public static function url($section = '') {
        return admin_url('admin.php?page=' . self::PAGE) . ('' !== $section ? '#' . $section : '');
    }

    public function register_menu() {
        $this->hook = (string) add_menu_page(
            __('WiPay', 'revamped-wipay-woocommerce'),
            __('WiPay', 'revamped-wipay-woocommerce'),
            self::CAPABILITY,
            self::PAGE,
            array($this, 'render'),
            'dashicons-money-alt',
            56
        );
    }

    /**
     * WooCommerce's own settings section opens this page, so there is one
     * place to change anything.
     */
    public function redirect_from_woocommerce() {
        $section = isset($_GET['section']) ? sanitize_key(wp_unslash($_GET['section'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification
        $method  = isset($_SERVER['REQUEST_METHOD']) ? strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']))) : 'GET';
        if ('rgy_wipay' === $section && 'GET' === $method && current_user_can(self::CAPABILITY)) {
            wp_safe_redirect(self::url());
            exit;
        }
    }

    public function action_links($links) {
        array_unshift($links, '<a href="' . esc_url(self::url()) . '">' . esc_html__('Settings', 'revamped-wipay-woocommerce') . '</a>');
        return $links;
    }

    /**
     * Suggested wording for the store's privacy policy.
     */
    public function privacy_text() {
        if (!function_exists('wp_add_privacy_policy_content')) {
            return;
        }
        wp_add_privacy_policy_content('WiPay', wp_kses_post(
            '<p>' . __('When you pay by card we send your name, email address, phone number, billing address and order total to WiPay so it can show you its payment page. You enter your card details on WiPay\'s page. We do not receive or store them. We keep the WiPay transaction ID with your order.', 'revamped-wipay-woocommerce') . '</p>'
        ));
    }

    public function enqueue_assets($hook) {
        if ('' === $this->hook || $hook !== $this->hook) {
            return;
        }
        wp_enqueue_style('rgy-wipay-admin', RGY_WIPAY_WC_URL . 'assets/admin/admin.css', array('dashicons'), RGY_WIPAY_WC_VERSION);
        wp_enqueue_script('rgy-wipay-admin', RGY_WIPAY_WC_URL . 'assets/admin/admin.js', array(), RGY_WIPAY_WC_VERSION, true);
        wp_localize_script('rgy-wipay-admin', 'rgyWipay', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'text'    => array(
                'saving'  => __('Saving…', 'revamped-wipay-woocommerce'),
                'save'    => __('Save changes', 'revamped-wipay-woocommerce'),
                'offline' => __('Nothing was saved. Check your internet connection and try again.', 'revamped-wipay-woocommerce'),
                'session' => __('Nothing was saved. Your sign-in has expired: reload the page and sign in again.', 'revamped-wipay-woocommerce'),
                'server'  => __('The website had an error, so the change may not be saved. Reload the page to check.', 'revamped-wipay-woocommerce'),
                'testing' => __('Checking with WiPay…', 'revamped-wipay-woocommerce'),
                'rate'    => __('Getting the rate…', 'revamped-wipay-woocommerce'),
                'copied'  => __('Copied', 'revamped-wipay-woocommerce'),
                'show'    => __('Show', 'revamped-wipay-woocommerce'),
                'hide'    => __('Hide', 'revamped-wipay-woocommerce'),
            ),
        ));
    }

    /* ---------------------------------------------------------------------
     * Saving
     * ------------------------------------------------------------------- */

    /**
     * Validate and store the submitted form. Nothing is stored when a field
     * has an error.
     *
     * @return array<string,string> Errors by field.
     */
    private function save() {
        // The nonce is checked by each caller.
        $input = isset($_POST['wipay']) && is_array($_POST['wipay']) ? wp_unslash($_POST['wipay']) : array(); // phpcs:ignore WordPress.Security
        list($clean, $errors) = RGY_WiPay_Settings::validate($input, RGY_WiPay_Settings::all());
        if ($errors) {
            return $errors;
        }
        update_option(RGY_WiPay_Settings::OPTION, $clean, true);
        if ($this->can_set_auto_updates()) {
            $this->set_auto_updates('yes' === ($input['auto_update'] ?? ''));
        }
        return array();
    }

    private function check_ajax() {
        if (!check_ajax_referer(self::NONCE, '_wpnonce', false)) {
            wp_send_json_error(array('message' => __('Nothing was saved. Reload the page and try again.', 'revamped-wipay-woocommerce')), 403);
        }
        if (!current_user_can(self::CAPABILITY)) {
            wp_send_json_error(array('message' => __('You do not have permission to change these settings.', 'revamped-wipay-woocommerce')), 403);
        }
    }

    public function ajax_save() {
        $this->check_ajax();
        $errors = $this->save();
        if ($errors) {
            wp_send_json_error(array(
                'message' => __('Nothing was saved. Check the marked fields.', 'revamped-wipay-woocommerce'),
                'errors'  => $errors,
            ), 422);
        }
        $settings = RGY_WiPay_Settings::all();
        wp_send_json_success(array(
            'message'  => __('Changes saved.', 'revamped-wipay-woocommerce'),
            'badge'    => $this->capture('mode_badge', $settings),
            'status'   => $this->capture('overview_status', $settings),
            'steps'    => $this->capture('overview_steps', $settings),
            'keys'     => array(
                'api_key_live'    => self::key_hint($settings['api_key_live']),
                'api_key_sandbox' => self::key_hint($settings['api_key_sandbox']),
            ),
        ));
    }

    /**
     * The same form without JavaScript.
     */
    public function save_without_script() {
        check_admin_referer(self::NONCE);
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to change these settings.', 'revamped-wipay-woocommerce'), '', array('response' => 403));
        }
        $errors = $this->save();
        if ($errors) {
            wp_die(esc_html(implode(' ', $errors)), '', array('response' => 422, 'back_link' => true));
        }
        wp_safe_redirect(add_query_arg('saved', '1', admin_url('admin.php?page=' . self::PAGE)));
        exit;
    }

    /**
     * @return RGY_WiPay_Gateway|null
     */
    private function gateway() {
        return class_exists('RGY_WiPay_Gateway') ? new RGY_WiPay_Gateway() : null;
    }

    public function ajax_test() {
        $this->check_ajax();
        $gateway = $this->gateway();
        if (!$gateway) {
            wp_send_json_error(array('message' => __('WooCommerce is not active.', 'revamped-wipay-woocommerce')), 409);
        }

        $throttle = 'rgy_wipay_test_' . get_current_user_id();
        if (get_transient($throttle)) {
            wp_send_json_error(array('message' => __('Wait a few seconds before checking again.', 'revamped-wipay-woocommerce')), 429);
        }
        set_transient($throttle, 1, 5);

        $result = $gateway->test_connection();
        if (is_wp_error($result)) {
            /* translators: %s: answer from WiPay */
            wp_send_json_error(array('message' => sprintf(__('WiPay did not accept these details: %s', 'revamped-wipay-woocommerce'), $result->get_error_message())), 200);
        }

        $settings = RGY_WiPay_Settings::all();
        wp_send_json_success(array('message' => sprintf(
            /* translators: 1: Test or Live, 2: country */
            __('WiPay accepted your account number (%1$s mode, %2$s). No card was charged. The API key is checked when the first payment comes back.', 'revamped-wipay-woocommerce'),
            RGY_WiPay_Settings::choices()['environment'][RGY_WiPay_Settings::environment($settings)],
            RGY_WiPay_Settings::choices()['country'][$settings['country']] ?? strtoupper($settings['country'])
        )));
    }

    public function ajax_rate() {
        $this->check_ajax();
        $gateway = $this->gateway();
        $rate    = $gateway ? $gateway->get_rate_details($this->currency(), true) : null;
        if (!$rate) {
            wp_send_json_error(array('message' => __('The exchange rate could not be fetched. Try again in a few minutes.', 'revamped-wipay-woocommerce')), 200);
        }
        wp_send_json_success(array('message' => $this->rate_text($rate)));
    }

    /* ---------------------------------------------------------------------
     * Automatic updates
     * ------------------------------------------------------------------- */

    private function can_set_auto_updates() {
        if (!function_exists('wp_is_auto_update_enabled_for_type')) {
            require_once ABSPATH . 'wp-admin/includes/update.php';
        }
        return current_user_can('update_plugins') && wp_is_auto_update_enabled_for_type('plugin');
    }

    private function auto_updates_on() {
        return in_array(plugin_basename(RGY_WIPAY_WC_FILE), (array) get_site_option('auto_update_plugins', array()), true);
    }

    private function set_auto_updates($on) {
        if ($on === $this->auto_updates_on()) {
            return;
        }
        $file    = plugin_basename(RGY_WIPAY_WC_FILE);
        $plugins = array_diff((array) get_site_option('auto_update_plugins', array()), array($file));
        if ($on) {
            $plugins[] = $file;
        }
        update_site_option('auto_update_plugins', array_values($plugins));
    }

    /* ---------------------------------------------------------------------
     * Values for display
     * ------------------------------------------------------------------- */

    private function capture($method, array $settings) {
        ob_start();
        $this->$method($settings);
        return (string) ob_get_clean();
    }

    private function currency() {
        return function_exists('get_woocommerce_currency') ? strtoupper((string) get_woocommerce_currency()) : '';
    }

    /**
     * Saved keys never reach the browser. Only the last four characters of a
     * long key are shown.
     */
    private static function key_hint($key) {
        $key = (string) $key;
        if ('' === $key) {
            return __('Not saved yet', 'revamped-wipay-woocommerce');
        }
        return strlen($key) >= 12
            ? sprintf(
                /* translators: %s: last four characters of the API key */
                __('Saved, ends in %s', 'revamped-wipay-woocommerce'),
                substr($key, -4)
            )
            : __('Saved', 'revamped-wipay-woocommerce');
    }

    private function saved_rate() {
        $currency = strtolower($this->currency());
        foreach (array(get_transient('rgy_wipay_fx_' . $currency . '_usd'), get_option('rgy_wipay_fx_fallback_' . $currency . '_usd')) as $rate) {
            if (is_array($rate) && !empty($rate['rate']) && is_numeric($rate['rate']) && (float) $rate['rate'] > 0) {
                return array('rate' => (float) $rate['rate'], 'fetched_at' => absint($rate['fetched_at'] ?? 0));
            }
        }
        return null;
    }

    private function rate_text($rate) {
        $currency = $this->currency();
        if (!$rate) {
            return __('No rate yet. It is fetched at the next WiPay checkout.', 'revamped-wipay-woocommerce');
        }
        $example = max(1, (int) round(50 / $rate['rate'], 1 - (int) strlen((string) (int) (50 / $rate['rate']))));
        return sprintf(
            /* translators: 1: store currency per US dollar, 2: example total, 3: example in USD, 4: time */
            __('1 USD = %1$s. An order of %2$s is charged as USD %3$s. Rate from %4$s.', 'revamped-wipay-woocommerce'),
            $currency . ' ' . number_format_i18n(1 / $rate['rate'], 2),
            $currency . ' ' . number_format_i18n($example),
            number_format_i18n(max(1, ceil(round($example * $rate['rate'], 4)))),
            $rate['fetched_at'] ? wp_date(get_option('date_format') . ' ' . get_option('time_format'), $rate['fetched_at']) : '-'
        );
    }

    /* ---------------------------------------------------------------------
     * Page parts
     * ------------------------------------------------------------------- */

    private function mode_badge(array $settings) {
        if ('yes' !== $settings['enabled']) {
            echo '<span class="rgyw-badge is-off">' . esc_html__('Off', 'revamped-wipay-woocommerce') . '</span>';
        } elseif ('live' === RGY_WiPay_Settings::environment($settings)) {
            echo '<span class="rgyw-badge is-ok">' . esc_html__('Live', 'revamped-wipay-woocommerce') . '</span>';
        } else {
            echo '<span class="rgyw-badge is-warn">' . esc_html__('Test mode', 'revamped-wipay-woocommerce') . '</span>';
        }
    }

    /**
     * One sentence on whether customers can pay, with the way to fix it.
     */
    private function overview_status(array $settings) {
        $currency = $this->currency();
        $blocker  = RGY_WiPay_Settings::blocker($settings, $currency);
        $live     = 'live' === RGY_WiPay_Settings::environment($settings);
        $state    = 'warn';
        $link     = '';
        $action   = '';

        if ('disabled' === $blocker) {
            $title = __('WiPay is switched off', 'revamped-wipay-woocommerce');
            $text  = __('Customers do not see it at checkout. Switch it on below when you are ready.', 'revamped-wipay-woocommerce');
        } elseif ('account' === $blocker || 'key' === $blocker) {
            $state  = 'err';
            $title  = __('WiPay is hidden at checkout', 'revamped-wipay-woocommerce');
            $text   = 'account' === $blocker
                ? __('Live mode needs your WiPay account number.', 'revamped-wipay-woocommerce')
                : __('Live mode needs your WiPay API key. It proves that a payment really came from WiPay.', 'revamped-wipay-woocommerce');
            $link   = 'account';
            $action = __('Add account details', 'revamped-wipay-woocommerce');
        } elseif ('currency' === $blocker) {
            $state  = 'err';
            $title  = __('WiPay is hidden at checkout', 'revamped-wipay-woocommerce');
            /* translators: %s: currency code */
            $text   = sprintf(__('WiPay cannot charge in %s. Charge customers in US dollars instead.', 'revamped-wipay-woocommerce'), $currency);
            $link   = 'money';
            $action = __('Change the currency', 'revamped-wipay-woocommerce');
        } elseif (!$live) {
            $title  = __('WiPay is in Test mode', 'revamped-wipay-woocommerce');
            $text   = 'everyone' === $settings['sandbox_visibility']
                ? __('Every customer sees WiPay and no money is collected. Test orders are marked as paid.', 'revamped-wipay-woocommerce')
                : __('Only signed-in store staff see WiPay at checkout. Place a test order, then switch to Live.', 'revamped-wipay-woocommerce');
            $link   = 'account';
            $action = __('Switch to Live', 'revamped-wipay-woocommerce');
        } else {
            $state = 'ok';
            $title = __('Customers can pay with WiPay', 'revamped-wipay-woocommerce');
            /* translators: %s: currency code */
            $text  = sprintf(__('Live card payments are charged in %s.', 'revamped-wipay-woocommerce'), 'usd' === $settings['charge_currency'] ? 'USD' : $currency);
        }

        $icons = array('ok' => 'yes-alt', 'warn' => 'info', 'err' => 'warning');
        echo '<div class="rgyw-status is-' . esc_attr($state) . '"><span class="dashicons dashicons-' . esc_attr($icons[$state]) . '" aria-hidden="true"></span>';
        echo '<div><h3>' . esc_html($title) . '</h3><p>' . esc_html($text) . '</p></div>';
        if ('' !== $link) {
            echo '<a class="rgyw-btn" href="#' . esc_attr($link) . '">' . esc_html($action) . '</a>';
        }
        echo '</div>';
    }

    private function overview_steps(array $settings) {
        $currency    = $this->currency();
        $live        = 'live' === RGY_WiPay_Settings::environment($settings);
        $has_details = '' !== RGY_WiPay_Settings::account_number($settings, 'live') && '' !== RGY_WiPay_Settings::api_key($settings, 'live');
        $currency_ok = 'usd' === $settings['charge_currency'] || in_array($currency, RGY_WiPay_Settings::supported_currencies(), true);
        $currency_text = $currency_ok ? __('WiPay accepts the currency you charge in.', 'revamped-wipay-woocommerce') : sprintf(
            /* translators: %s: currency code */
            __('WiPay cannot charge in %s.', 'revamped-wipay-woocommerce'),
            $currency
        );
        $steps = array(
            array($has_details, __('Live account details', 'revamped-wipay-woocommerce'), $has_details ? __('Account number and API key are saved.', 'revamped-wipay-woocommerce') : __('Add the account number and API key from your WiPay account.', 'revamped-wipay-woocommerce'), 'account'),
            array($currency_ok, __('Currency', 'revamped-wipay-woocommerce'), $currency_text, 'money'),
            array(0 === strpos(home_url('/'), 'https://'), __('Secure website (HTTPS)', 'revamped-wipay-woocommerce'), 0 === strpos(home_url('/'), 'https://') ? __('Your store address uses HTTPS.', 'revamped-wipay-woocommerce') : __('Your store address does not use HTTPS. Ask your host to turn it on before taking live payments.', 'revamped-wipay-woocommerce'), ''),
            array($live, __('Live mode', 'revamped-wipay-woocommerce'), $live ? __('Real payments are switched on.', 'revamped-wipay-woocommerce') : __('Switch to Live after a successful test order.', 'revamped-wipay-woocommerce'), 'account'),
        );
        if ('' !== (string) $settings['api_base_url'] && '' === RGY_WiPay_Settings::trusted_api_base($settings['api_base_url'])) {
            $steps[] = array(false, __('WiPay address', 'revamped-wipay-woocommerce'), __('The saved address is not on wipayfinancial.com, so the address for your country is used. Clear it under Advanced.', 'revamped-wipay-woocommerce'), 'advanced');
        }
        echo '<ul class="rgyw-steps">';
        foreach ($steps as $step) {
            echo '<li class="' . ($step[0] ? 'is-done' : 'is-todo') . '"><span class="dashicons dashicons-' . ($step[0] ? 'yes' : 'minus') . '" aria-hidden="true"></span>';
            echo '<div><strong>' . esc_html($step[1]) . '</strong><span class="screen-reader-text"> ' . ($step[0] ? esc_html__('Done.', 'revamped-wipay-woocommerce') : esc_html__('To do.', 'revamped-wipay-woocommerce')) . '</span><span>' . esc_html($step[2]) . '</span></div>';
            if (!$step[0] && '' !== $step[3]) {
                /* translators: %s: setup step */
                echo '<a href="#' . esc_attr($step[3]) . '" aria-label="' . esc_attr(sprintf(__('Open: %s', 'revamped-wipay-woocommerce'), $step[1])) . '">' . esc_html__('Open', 'revamped-wipay-woocommerce') . '</a>';
            }
            echo '</li>';
        }
        echo '</ul>';
    }

    private function toggle($key, $on, $label, $help = '') {
        echo '<div class="rgyw-field rgyw-toggle" data-field="' . esc_attr($key) . '"><div><label for="rgyw-' . esc_attr($key) . '">' . esc_html($label) . '</label>';
        if ('' !== $help) {
            echo '<p class="rgyw-help" id="rgyw-' . esc_attr($key) . '-help">' . esc_html($help) . '</p>';
        }
        echo '</div><input type="checkbox" role="switch" id="rgyw-' . esc_attr($key) . '" name="wipay[' . esc_attr($key) . ']" value="yes"' . ('' !== $help ? ' aria-describedby="rgyw-' . esc_attr($key) . '-help"' : '') . checked($on, true, false) . '></div>';
    }

    private function text($key, $value, $label, $help = '', array $attributes = array()) {
        $attributes += array('type' => 'text', 'autocomplete' => 'off');
        $textarea    = 'textarea' === $attributes['type'];
        echo '<div class="rgyw-field" data-field="' . esc_attr($key) . '"><label for="rgyw-' . esc_attr($key) . '">' . esc_html($label) . '</label>';
        echo $textarea ? '<textarea rows="3"' : '<input';
        foreach ($attributes as $name => $attribute) {
            if (!$textarea || 'type' !== $name) {
                echo ' ' . esc_attr($name) . '="' . esc_attr($attribute) . '"';
            }
        }
        echo ' id="rgyw-' . esc_attr($key) . '" name="wipay[' . esc_attr($key) . ']" aria-describedby="rgyw-' . esc_attr($key) . '-help"';
        echo $textarea ? '>' . esc_textarea($value) . '</textarea>' : ' value="' . esc_attr($value) . '">';
        echo '<p class="rgyw-help" id="rgyw-' . esc_attr($key) . '-help">' . esc_html($help) . '</p></div>';
    }

    private function secret($key, $saved, $label, $help) {
        echo '<div class="rgyw-field" data-field="' . esc_attr($key) . '"><label for="rgyw-' . esc_attr($key) . '">' . esc_html($label) . '</label>';
        echo '<div class="rgyw-join"><input type="password" autocomplete="new-password" spellcheck="false" id="rgyw-' . esc_attr($key) . '" name="wipay[' . esc_attr($key) . ']" value="" placeholder="' . esc_attr(self::key_hint($saved)) . '" aria-describedby="rgyw-' . esc_attr($key) . '-help">';
        echo '<button type="button" class="rgyw-btn rgyw-js" data-reveal="rgyw-' . esc_attr($key) . '" aria-pressed="false">' . esc_html__('Show', 'revamped-wipay-woocommerce') . '</button></div>';
        echo '<p class="rgyw-help" id="rgyw-' . esc_attr($key) . '-help">' . esc_html($help) . '</p>';
        if ('' !== (string) $saved && 'api_key_live' === $key) {
            echo '<label class="rgyw-check"><input type="checkbox" name="wipay[' . esc_attr($key) . '_clear]" value="yes"> ' . esc_html__('Remove the saved key', 'revamped-wipay-woocommerce') . '</label>';
        }
        echo '</div>';
    }

    private function select($key, $value, $label, $help = '') {
        echo '<div class="rgyw-field" data-field="' . esc_attr($key) . '"><label for="rgyw-' . esc_attr($key) . '">' . esc_html($label) . '</label><select id="rgyw-' . esc_attr($key) . '" name="wipay[' . esc_attr($key) . ']" aria-describedby="rgyw-' . esc_attr($key) . '-help">';
        foreach (RGY_WiPay_Settings::choices()[$key] as $option => $text) {
            echo '<option value="' . esc_attr($option) . '"' . selected((string) $value, (string) $option, false) . '>' . esc_html($text) . '</option>';
        }
        echo '</select><p class="rgyw-help" id="rgyw-' . esc_attr($key) . '-help">' . esc_html($help) . '</p></div>';
    }

    /**
     * Radio buttons drawn as large choices. $help holds a line per value.
     */
    private function cards($key, $value, $legend, array $help, array $tags = array()) {
        echo '<fieldset class="rgyw-field" data-field="' . esc_attr($key) . '"><legend>' . esc_html($legend) . '</legend><div class="rgyw-cards">';
        foreach (RGY_WiPay_Settings::choices()[$key] as $option => $text) {
            echo '<label class="rgyw-card-choice"><input type="radio" name="wipay[' . esc_attr($key) . ']" value="' . esc_attr($option) . '"' . checked((string) $value, (string) $option, false) . '><span><strong>' . esc_html($text) . '</strong>';
            if (!empty($tags[$option])) {
                echo ' <em class="rgyw-tag">' . esc_html($tags[$option]) . '</em>';
            }
            echo '<span>' . esc_html($help[$option] ?? '') . '</span></span></label>';
        }
        echo '</div></fieldset>';
    }

    private function open($id, $title, $text) {
        echo '<section class="rgyw-section" id="' . esc_attr($id) . '" aria-labelledby="' . esc_attr($id) . '-title"><header><h2 id="' . esc_attr($id) . '-title" tabindex="-1">' . esc_html($title) . '</h2><p>' . esc_html($text) . '</p></header>';
    }

    public function render() {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to open this page.', 'revamped-wipay-woocommerce'), '', array('response' => 403));
        }

        $settings = RGY_WiPay_Settings::all();
        require RGY_WIPAY_WC_PATH . 'includes/views/settings-page.php';
    }
}
