<?php
/**
 * WiPay payment gateway: checkout, exchange rate and the request for a
 * hosted payment page. The customer's return is handled in
 * class-rgy-wipay-return.php.
 *
 * @package Revamped_WiPay_WooCommerce
 */

if (!defined('ABSPATH')) {
    exit;
}

class RGY_WiPay_Gateway extends WC_Payment_Gateway {

    const META_WIPAY_ORDER_ID = '_rgy_wipay_order_id';
    const META_ORIGINAL_TOTAL = '_rgy_wipay_original_total';
    const META_ENVIRONMENT = '_rgy_wipay_environment';
    const META_TRANSACTION_ID = '_rgy_wipay_transaction_id';
    const META_CHARGED_TOTAL = '_rgy_wipay_charged_total';
    const META_RESPONSE_MESSAGE = '_rgy_wipay_response_message';

    const META_REQUEST_TRANSACTION_ID = '_rgy_wipay_request_transaction_id';
    const META_PAID_TRANSACTION_ID = '_rgy_wipay_paid_transaction_id';
    // One row for every WiPay payment recorded on the order. Each counts once.
    const META_KNOWN_PAYMENT = '_rgy_wipay_known_payment';
    const META_IN_PROGRESS = '_rgy_wipay_in_progress';
    // A genuine WiPay payment that arrived while the order was busy and could
    // not be recorded. Staff must check it.
    const META_UNCONFIRMED = '_rgy_wipay_unconfirmed';
    const META_RETURN_TS = '_rgy_wipay_return_ts';
    const META_RETURN_TOKEN = '_rgy_wipay_return_token';

    // Every payment page opened for the order, keyed by WiPay transaction ID,
    // so a payment made on an earlier page is still recognised.
    const META_ATTEMPTS = '_rgy_wipay_attempts';
    const MAX_ATTEMPTS = 10;

    // Currency conversion metadata.
    const META_SENT_CURRENCY = '_rgy_wipay_sent_currency';
    const META_STORE_CURRENCY = '_rgy_wipay_store_currency';
    const META_STORE_TOTAL = '_rgy_wipay_store_total';
    const META_FX_PROVIDER = '_rgy_wipay_fx_provider';
    const META_FX_RATE = '_rgy_wipay_fx_rate';
    const META_FX_FETCHED_AT = '_rgy_wipay_fx_fetched_at';

    public function __construct() {
        $this->id                 = 'rgy_wipay';
        $this->method_title       = __('WiPay', 'revamped-wipay-woocommerce');
        $this->method_description = __('Customers pay by card on WiPay\'s hosted page, then return to the store.', 'revamped-wipay-woocommerce');
        // The payment box always shows, so customers see the cards and where
        // they will pay even when the description is empty.
        $this->has_fields         = true;
        // Shown in WooCommerce's list of payment providers. Classic checkout
        // uses get_icon(), which controls the size.
        $this->icon = RGY_WIPAY_LOGO_URL;

        // WiPay has no refund API. Without 'refunds' WooCommerce offers only
        // "Refund manually", which is the step merchants need after refunding
        // in the WiPay dashboard.
        $this->supports = array(
            'products',
        );

        $this->init_form_fields();
        $this->init_settings();

        $this->title       = (string) $this->get_option('title');
        $this->description = self::checkout_description(RGY_WiPay_Settings::all());

        add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));
    }

    /**
     * Text under the payment method, with a note when the charge is in USD.
     */
    public static function checkout_description(array $settings) {
        $description = (string) $settings['description'];
        if ('usd' === $settings['charge_currency'] && 'USD' !== strtoupper((string) get_woocommerce_currency())) {
            $description = trim($description . ' ' . __('WiPay will charge you in USD. The final USD amount is calculated when you place the order.', 'revamped-wipay-woocommerce'));
        }
        return $description;
    }

    /**
     * The two short lines under the description, for both checkouts.
     *
     * @return string[]
     */
    public static function checkout_notes(array $settings) {
        $cards = array(
            'visa'       => __('Visa accepted', 'revamped-wipay-woocommerce'),
            'mastercard' => __('Mastercard accepted', 'revamped-wipay-woocommerce'),
        );
        return array(
            'lock' => __('Pay on WiPay\'s secure page', 'revamped-wipay-woocommerce'),
            'card' => isset($cards[$settings['card_type']]) ? $cards[$settings['card_type']] : __('Visa and Mastercard accepted', 'revamped-wipay-woocommerce'),
        );
    }

    /**
     * The WiPay logo next to the method's name in Classic Checkout.
     *
     * @return string
     */
    public function get_icon() {
        $logo = (string) apply_filters('rgy_wipay_gateway_icon_url', RGY_WIPAY_LOGO_URL);
        if ('' === $logo) {
            return '';
        }

        $html = '<img class="rgy-wipay-logo" src="' . esc_url($logo) . '" alt="" width="32" height="35" />';

        return apply_filters('woocommerce_gateway_icon', $html, $this->id);
    }

    /**
     * Classic Checkout's payment box: the description, then where the
     * customer pays and which cards WiPay takes.
     */
    public function payment_fields() {
        $settings = RGY_WiPay_Settings::all();
        echo '<div class="rgy-wipay-pay">';
        // get_description() runs the filter that translation plugins use, and
        // WooCommerce runs KSES inside it. As in WooCommerce's own
        // payment_fields(), it is not run again, so HTML that extensions add
        // through the filter is kept.
        $description = (string) $this->get_description();
        if ('' !== $description) {
            echo wpautop(wptexturize($description)); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        }
        echo '<ul class="rgy-wipay-pay__notes">';
        foreach (self::checkout_notes($settings) as $icon => $text) {
            echo '<li>' . RGY_WiPay_Order_View::icon($icon, 'rgy-wipay-pay__icon') . esc_html($text) . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        }
        echo '</ul></div>';
    }

    /**
     * Fields read by WooCommerce and its REST API. The settings page is drawn
     * by RGY_WiPay_Admin.
     */
    public function init_form_fields() {
        $defaults = RGY_WiPay_Settings::defaults();
        $labels   = array(
            'enabled'                => array('checkbox', __('Offer WiPay at checkout', 'revamped-wipay-woocommerce')),
            'title'                  => array('text', __('Name at checkout', 'revamped-wipay-woocommerce')),
            'description'            => array('textarea', __('Text under the name', 'revamped-wipay-woocommerce')),
            'environment'            => array('select', __('Mode', 'revamped-wipay-woocommerce')),
            'sandbox_visibility'     => array('select', __('Who sees WiPay in Test mode', 'revamped-wipay-woocommerce')),
            'country'                => array('select', __('WiPay account country', 'revamped-wipay-woocommerce')),
            'api_base_url'           => array('text', __('WiPay address', 'revamped-wipay-woocommerce')),
            'account_number_live'    => array('text', __('Live account number', 'revamped-wipay-woocommerce')),
            'api_key_live'           => array('password', __('Live API key', 'revamped-wipay-woocommerce')),
            'account_number_sandbox' => array('text', __('Test account number', 'revamped-wipay-woocommerce')),
            'api_key_sandbox'        => array('password', __('Test API key', 'revamped-wipay-woocommerce')),
            'fee_structure'          => array('select', __('WiPay fee', 'revamped-wipay-woocommerce')),
            'charge_currency'        => array('select', __('Charge customers in', 'revamped-wipay-woocommerce')),
            'fx_cache_minutes'       => array('number', __('Update the exchange rate every (minutes)', 'revamped-wipay-woocommerce')),
            'avs'                    => array('checkbox', __('Address check (AVS)', 'revamped-wipay-woocommerce')),
            'origin'                 => array('text', __('Origin name', 'revamped-wipay-woocommerce')),
            'card_type'              => array('select', __('Card type', 'revamped-wipay-woocommerce')),
            'debug_log'              => array('checkbox', __('Keep a log', 'revamped-wipay-woocommerce')),
        );
        $choices = RGY_WiPay_Settings::choices();

        $this->form_fields = array();
        foreach ($labels as $key => $label) {
            $this->form_fields[$key] = array(
                'title'   => $label[1],
                'type'    => $label[0],
                'default' => $defaults[$key],
            );
            if (isset($choices[$key])) {
                $this->form_fields[$key]['options'] = $choices[$key];
            }
        }
    }

    /**
     * WooCommerce opens this address from its payment methods list.
     */
    public function get_settings_url() {
        return admin_url('admin.php?page=rgy-wipay');
    }

    public function is_test_mode() {
        return 'sandbox' === $this->get_environment();
    }

    public function is_account_connected() {
        $settings = RGY_WiPay_Settings::all();
        return 'live' !== RGY_WiPay_Settings::environment($settings)
            || ('' !== RGY_WiPay_Settings::account_number($settings, 'live') && '' !== RGY_WiPay_Settings::api_key($settings, 'live'));
    }

    public function needs_setup() {
        return !$this->is_account_connected();
    }

    /**
     * Fetch an exchange rate from a currency to USD.
     *
     * Uses a transient cache to reduce external requests.
     *
     * @return array{rate: float, fetched_at: int}|null
     */
    public function get_rate_details($from_currency, $refresh = false) {
        $from_currency = strtoupper(sanitize_text_field((string) $from_currency));
        if (!$from_currency) {
            return null;
        }
        if ('USD' === $from_currency) {
            return array('rate' => 1.0, 'fetched_at' => time());
        }

        $cache_minutes = absint($this->get_option('fx_cache_minutes', 60));
        if ($cache_minutes < 5) {
            $cache_minutes = 5;
        }

        $cache_key = 'rgy_wipay_fx_' . strtolower($from_currency) . '_usd';
        $cached = get_transient($cache_key);
        if (!$refresh && is_array($cached) && isset($cached['rate']) && is_numeric($cached['rate']) && (float) $cached['rate'] > 0) {
            return array('rate' => (float) $cached['rate'], 'fetched_at' => absint($cached['fetched_at'] ?? 0));
        }

        // Public endpoint (no key) used to fetch latest rates.
        // Example: https://open.er-api.com/v6/latest/GYD
        $url = 'https://open.er-api.com/v6/latest/' . rawurlencode($from_currency);

        $response = wp_safe_remote_get($url, array(
            'timeout' => 15,
            'headers' => array('Accept' => 'application/json'),
        ));

        if (is_wp_error($response)) {
            $this->log('FX rate request failed: ' . $response->get_error_message(), 'error');
            return $this->get_fallback_rate($from_currency);
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = (string) wp_remote_retrieve_body($response);

        if (200 !== $code || '' === $body) {
            $this->log('FX rate request failed. code=' . $code, 'error');
            return $this->get_fallback_rate($from_currency);
        }

        $data = json_decode($body, true);
        if (!is_array($data) || empty($data['rates']) || !is_array($data['rates']) || !isset($data['rates']['USD'])) {
            $this->log('FX rate response missing USD rate. from=' . $from_currency, 'error');
            return $this->get_fallback_rate($from_currency);
        }

        $rate = $data['rates']['USD'];
        if (!is_numeric($rate) || (float) $rate <= 0) {
            $this->log('FX rate is invalid. from=' . $from_currency, 'error');
            return $this->get_fallback_rate($from_currency);
        }

        $details = array('rate' => (float) $rate, 'fetched_at' => time());
        set_transient($cache_key, $details, $cache_minutes * MINUTE_IN_SECONDS);

        // Persist a fallback rate so orders can still process if the API goes down.
        $fallback_key = 'rgy_wipay_fx_fallback_' . strtolower($from_currency) . '_usd';
        update_option($fallback_key, $details, false);

        return $details;
    }

    /**
     * Returns a previously stored fallback FX rate when the live API is unavailable.
     */
    private function get_fallback_rate($from_currency) {
        $from_currency = strtoupper((string) $from_currency);
        $fallback_key = 'rgy_wipay_fx_fallback_' . strtolower($from_currency) . '_usd';
        $fallback = get_option($fallback_key);
        $max_age = absint(apply_filters('rgy_wipay_fx_fallback_max_age', 7 * DAY_IN_SECONDS));
        $fetched_at = is_array($fallback) && isset($fallback['fetched_at']) ? absint($fallback['fetched_at']) : 0;
        if ($max_age && (!$fetched_at || (time() - $fetched_at) > $max_age)) {
            $this->log('Stored FX rate for ' . $from_currency . ' is too old to use.', 'error');
            return null;
        }
        if (is_array($fallback) && !empty($fallback['rate']) && is_numeric($fallback['rate']) && (float) $fallback['rate'] > 0) {
            $this->log('Using stored FX rate for ' . $from_currency . '. rate=' . $fallback['rate'] . ' fetched_at=' . $fetched_at, 'warning');
            return array('rate' => (float) $fallback['rate'], 'fetched_at' => $fetched_at);
        }
        return null;
    }

    /**
     * Determines the currency and total that should be sent to WiPay.
     */
    private function get_charge_amount_for_order($order) {
        $store_currency = $order ? (string) $order->get_currency() : '';
        $store_total    = $order ? (float) $order->get_total() : 0.0;

        $store_total_str = number_format((float) $store_total, 2, '.', '');
        $store_currency  = strtoupper(sanitize_text_field($store_currency));

        $charge_currency = (string) $this->get_option('charge_currency', 'store');
        $charge_currency = in_array($charge_currency, array('store', 'usd'), true) ? $charge_currency : 'store';

        // No conversion when charging in the store currency or when it is USD already.
        if ('store' === $charge_currency || 'USD' === $store_currency) {
            return array(
                'sent_currency'  => $store_currency,
                'sent_total'     => $store_total_str,
                'store_currency' => $store_currency,
                'store_total'    => $store_total_str,
                'fx_provider'    => '',
                'fx_rate'        => '',
                'fx_fetched_at'  => '',
            );
        }

        $rate = $this->get_rate_details($store_currency);
        if (!$rate) {
            return null;
        }

        return array(
            'sent_currency'  => 'USD',
            'sent_total'     => number_format(self::usd_total($store_total, $rate['rate']), 2, '.', ''),
            'store_currency' => $store_currency,
            'store_total'    => $store_total_str,
            'fx_provider'    => 'open.er-api.com',
            'fx_rate'        => (string) $rate['rate'],
            'fx_fetched_at'  => (string) $rate['fetched_at'],
        );
    }

    /**
     * Whole US dollars for a store total, rounded up. Rounding to four places
     * first stops a floating point remainder from adding a dollar.
     */
    public static function usd_total($store_total, $rate) {
        return max(1.0, (float) ceil(round((float) $store_total * (float) $rate, 4)));
    }

    private function log($message, $level = 'info') {
        if ('yes' !== $this->get_option('debug_log', 'no')) {
            return;
        }
        wc_get_logger()->log($level, $message, array('source' => 'rgy-wipay'));
    }

    private function get_environment() {
        return RGY_WiPay_Settings::environment(RGY_WiPay_Settings::all());
    }

    private function get_request_endpoint() {
        $settings = RGY_WiPay_Settings::all();
        $base     = RGY_WiPay_Settings::trusted_api_base($settings['api_base_url']);
        if ('' === $base) {
            $country = array_key_exists($settings['country'], RGY_WiPay_Settings::choices()['country']) ? $settings['country'] : 'gy';
            $base    = 'https://' . $country . '.' . RGY_WiPay_Settings::API_DOMAIN;
        }
        return $base . '/plugins/payments/request';
    }

    public function is_available() {
        if (!parent::is_available()) {
            return false;
        }

        $settings = RGY_WiPay_Settings::all();

        // Do not offer a method that can only fail at Place order. The settings
        // page tells the store owner what to change.
        if ('' !== RGY_WiPay_Settings::blocker($settings, $this->get_checkout_currency())) {
            return false;
        }

        // A test payment collects no money but marks the order paid.
        if ('live' !== RGY_WiPay_Settings::environment($settings)
            && 'everyone' !== $settings['sandbox_visibility']
            && !current_user_can('manage_woocommerce')
        ) {
            return false;
        }

        return true;
    }

    private function get_checkout_currency() {
        $currency = '';
        if (is_admin() && !wp_doing_ajax()) {
            return '';
        }
        $order_id = absint(get_query_var('order-pay'));
        if ($order_id) {
            $order = wc_get_order($order_id);
            if ($order) {
                $currency = (string) $order->get_currency();
            }
        }
        if ('' === $currency && function_exists('get_woocommerce_currency')) {
            $currency = (string) get_woocommerce_currency();
        }
        return strtoupper($currency);
    }

    /**
     * Currencies WiPay accepts for card payments.
     */
    public static function supported_currencies() {
        return RGY_WiPay_Settings::supported_currencies();
    }

    public static function is_supported_currency($currency) {
        $currency = strtoupper((string) $currency);
        return '' === $currency || in_array($currency, self::supported_currencies(), true);
    }

    /**
     * Ask WiPay for a hosted payment page.
     *
     * @param array $body Request fields.
     * @return array{url: string, transaction_id: string}|WP_Error
     */
    private function request_payment_page(array $body) {
        $endpoint = $this->get_request_endpoint();

        // Customer details and the signed return link stay out of the log.
        $logged = array_intersect_key($body, array_flip(array('country_code', 'currency', 'environment', 'fee_structure', 'order_id', 'total', 'avs', 'card_type', 'version')));
        $this->log('Requesting a WiPay payment page. endpoint=' . $endpoint . ' account=****' . substr((string) $body['account_number'], -4) . ' fields=' . wp_json_encode($logged));

        $response = wp_safe_remote_post($endpoint, array(
            'timeout' => 30,
            'headers' => array('Accept' => 'application/json'),
            'body'    => $body,
        ));

        if (is_wp_error($response)) {
            $this->log('WiPay request error: ' . $response->get_error_message(), 'error');
            return new WP_Error('rgy_wipay_unreachable', __('WiPay could not be reached.', 'revamped-wipay-woocommerce'));
        }

        $code    = (int) wp_remote_retrieve_response_code($response);
        $data    = json_decode((string) wp_remote_retrieve_body($response), true);
        $data    = is_array($data) ? $data : array();
        $message = isset($data['message']) && is_string($data['message']) ? substr(sanitize_text_field($data['message']), 0, 300) : '';
        $tx      = isset($data['transaction_id']) && is_scalar($data['transaction_id']) ? sanitize_text_field((string) $data['transaction_id']) : '';
        $url     = isset($data['url']) && is_string($data['url']) ? esc_url_raw($data['url'], array('https')) : '';

        $accepted = $code >= 200 && $code < 300 && '' !== $url;
        $this->log('WiPay answered. code=' . $code . ' transaction=' . ('' !== $tx ? $tx : '-') . ' message=' . ('' !== $message ? $message : '-'), $accepted ? 'info' : 'error');

        if (!$accepted) {
            return new WP_Error('rgy_wipay_refused', '' !== $message ? $message : __('WiPay did not return a payment page.', 'revamped-wipay-woocommerce'));
        }

        return array('url' => $url, 'transaction_id' => $tx);
    }

    /**
     * Ask WiPay for a payment page for 1.00 with the saved details. No card is
     * charged. WiPay checks the account number, country, mode and currency.
     *
     * @return array{url: string, transaction_id: string}|WP_Error
     */
    public function test_connection() {
        $settings    = RGY_WiPay_Settings::all();
        $environment = RGY_WiPay_Settings::environment($settings);
        $account     = RGY_WiPay_Settings::account_number($settings, $environment);
        if ('' === $account) {
            return new WP_Error('rgy_wipay_account', __('Enter your live account number first.', 'revamped-wipay-woocommerce'));
        }

        return $this->request_payment_page($this->request_fields($settings, 'usd' === $settings['charge_currency'] ? 'USD' : get_woocommerce_currency(), '1.00', 'test_' . time(), home_url('/')));
    }

    private function request_fields(array $settings, $currency, $total, $wipay_order_id, $response_url) {
        $environment = RGY_WiPay_Settings::environment($settings);
        $body = array(
            'account_number' => RGY_WiPay_Settings::account_number($settings, $environment),
            'country_code'   => strtoupper(substr((string) $settings['country'], 0, 2)),
            'currency'       => strtoupper((string) $currency),
            'environment'    => $environment,
            'fee_structure'  => (string) $settings['fee_structure'],
            'method'         => 'credit_card',
            'order_id'       => $wipay_order_id,
            'origin'         => (string) $settings['origin'],
            'response_url'   => $response_url,
            'total'          => $total,
            'version'        => RGY_WIPAY_WC_VERSION,
        );
        if ('yes' === $settings['avs']) {
            $body['avs'] = '1';
        }
        if ('' !== (string) $settings['card_type']) {
            $body['card_type'] = (string) $settings['card_type'];
        }
        return $body;
    }

    public function process_payment($order_id) {
        $order = wc_get_order($order_id);
        if (!$order) {
            return $this->payment_error(__('Payment error. Order not found.', 'revamped-wipay-woocommerce'));
        }
        if (RGY_WiPay_Order_View::needs_check($order)) {
            return $this->payment_error(RGY_WiPay_Order_View::hold_message());
        }

        $settings = RGY_WiPay_Settings::all();
        $env      = RGY_WiPay_Settings::environment($settings);

        $blocker = RGY_WiPay_Settings::blocker($settings, $order->get_currency());
        if ('' !== $blocker) {
            $this->log('WiPay cannot take order #' . $order->get_id() . '. reason=' . $blocker . ' currency=' . $order->get_currency(), 'error');
            return $this->payment_error(__('Card payment is not available for this order. Please choose another payment method or contact the store.', 'revamped-wipay-woocommerce'));
        }

        $charge = $this->get_charge_amount_for_order($order);
        if (!$charge) {
            $this->log('No USD total for order #' . $order->get_id() . ' currency=' . $order->get_currency(), 'error');
            return $this->payment_error(__('The USD total could not be calculated. Please try again in a few minutes or choose another payment method.', 'revamped-wipay-woocommerce'));
        }

        $order_key = $order->get_order_key();
        // WiPay order_id max length is 16 chars (FGB) or 48 (FAC).
        // Use 16 universally for safety. Adjust key suffix to fit.
        $id_str         = (string) $order->get_id();
        $key_len        = min(8, max(2, 12 - strlen($id_str)));
        $wipay_order_id = 'wc_' . $id_str . '_' . substr($order_key, 0, $key_len);

        $ts    = time();
        $token = RGY_WiPay_Return::build_token($order->get_id(), $order_key, $ts);

        $response_url = add_query_arg(array(
            'wc_order' => $order->get_id(),
            'ts'       => $ts,
            'token'    => $token,
        ), WC()->api_request_url('rgy_wipay_return'));

        $body = $this->request_fields($settings, $charge['sent_currency'], $charge['sent_total'], $wipay_order_id, $response_url);

        // Allow other code to attach custom data that WiPay echoes back.
        $custom_data = apply_filters('rgy_wipay_request_data', '', $order);
        if (is_string($custom_data) && '' !== $custom_data) {
            $body['data'] = $custom_data;
        }

        // Billing details fill in WiPay's page. Field names are WiPay's own.
        $billing = array(
            'fname'   => $order->get_billing_first_name(),
            'lname'   => $order->get_billing_last_name(),
            'email'   => $order->get_billing_email(),
            'phone'   => $order->get_billing_phone(),
            'addr1'   => $order->get_billing_address_1(),
            'addr2'   => $order->get_billing_address_2(),
            'city'    => $order->get_billing_city(),
            'state'   => $order->get_billing_state(),
            'zipcode' => $order->get_billing_postcode(),
            'country' => $order->get_billing_country(),
        );
        $body += array_filter(array_map('strval', $billing), 'strlen');

        $page = $this->request_payment_page($body);
        if (is_wp_error($page)) {
            return $this->payment_error(__('Card payment is not available right now. Please try again or choose another payment method.', 'revamped-wipay-woocommerce'));
        }

        // The order may have been paid, cancelled or given another payment
        // method in another tab while WiPay answered.
        $lock = RGY_WiPay_Return::lock_order($order_id);
        if (!$lock) {
            return $this->payment_error(__('This order is being updated. Please wait a moment and try again.', 'revamped-wipay-woocommerce'));
        }
        try {
            $order = RGY_WiPay_Return::fresh_order($order_id);
            // A payment that WiPay may already have taken is checked first.
            if (!$order || !$order->needs_payment() || $this->id !== $order->get_payment_method() || RGY_WiPay_Order_View::needs_check($order)) {
                return array(
                    'result'   => 'success',
                    'redirect' => $order ? $order->get_checkout_order_received_url() : wc_get_checkout_url(),
                );
            }
            $this->store_attempt($order, $page['transaction_id'], $charge, $env, $wipay_order_id, $ts, $token);
        } finally {
            RGY_WiPay_Return::unlock($lock);
        }

        return array(
            'result'   => 'success',
            'redirect' => $page['url'],
        );
    }

    /**
     * Keep what was sent to WiPay, to compare with what comes back.
     */
    private function store_attempt($order, $transaction_id, array $charge, $env, $wipay_order_id, $ts, $token) {
        $order->update_meta_data(self::META_WIPAY_ORDER_ID, $wipay_order_id);
        $order->update_meta_data(self::META_ORIGINAL_TOTAL, $charge['sent_total']);
        $order->update_meta_data(self::META_SENT_CURRENCY, $charge['sent_currency']);
        $order->update_meta_data(self::META_STORE_CURRENCY, $charge['store_currency']);
        $order->update_meta_data(self::META_STORE_TOTAL, $charge['store_total']);
        $order->update_meta_data(self::META_FX_PROVIDER, $charge['fx_provider']);
        $order->update_meta_data(self::META_FX_RATE, $charge['fx_rate']);
        $order->update_meta_data(self::META_FX_FETCHED_AT, $charge['fx_fetched_at']);
        $order->update_meta_data(self::META_ENVIRONMENT, $env);
        $order->update_meta_data(self::META_REQUEST_TRANSACTION_ID, $transaction_id);
        $order->update_meta_data(self::META_RETURN_TS, $ts);
        $order->update_meta_data(self::META_RETURN_TOKEN, $token);

        if ('' !== $transaction_id) {
            $attempts = $order->get_meta(self::META_ATTEMPTS);
            $attempts = is_array($attempts) ? $attempts : array();
            $attempts[$transaction_id] = array(
                'total'          => $charge['sent_total'],
                'currency'       => $charge['sent_currency'],
                'store_total'    => $charge['store_total'],
                'store_currency' => $charge['store_currency'],
                'environment'    => $env,
            );
            $order->update_meta_data(self::META_ATTEMPTS, array_slice($attempts, -self::MAX_ATTEMPTS, null, true));
        }

        $order->set_status('pending', __('Awaiting WiPay payment.', 'revamped-wipay-woocommerce'));
        $order->save();
    }

    private function payment_error($message) {
        wc_add_notice($message, 'error');
        return array('result' => 'failure');
    }

    /**
     * Kept for code that calls it directly. WiPay has no refund API.
     */
    public function process_refund($order_id, $amount = null, $reason = '') {
        return new WP_Error(
            'rgy_wipay_no_auto_refund',
            __('WiPay has no automatic refunds. Refund the payment in your WiPay dashboard, then use "Refund manually" in WooCommerce.', 'revamped-wipay-woocommerce')
        );
    }
}
