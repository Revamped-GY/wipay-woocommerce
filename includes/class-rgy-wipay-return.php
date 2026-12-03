<?php
/**
 * The customer's return from WiPay.
 *
 * WiPay confirms a payment only through the customer's browser: there is no
 * server-to-server message. An order is marked paid when the signed link, the
 * WiPay hash, the transaction, the amount and the currency all agree.
 *
 * @package Revamped_WiPay_WooCommerce
 */

if (!defined('ABSPATH')) {
    exit;
}

final class RGY_WiPay_Return {

    /**
     * Handler for /wc-api/rgy_wipay_return.
     */
    public static function handle() {
        nocache_headers();
        if (!function_exists('wc_get_order')) {
            wp_safe_redirect(home_url('/'));
            exit;
        }
        wp_safe_redirect(self::process());
        exit;
    }

    private static function param($name) {
        if (!isset($_GET[$name]) || !is_scalar($_GET[$name])) {
            return '';
        }
        return substr(sanitize_text_field(wp_unslash($_GET[$name])), 0, 300);
    }

    /**
     * Check the return, update the order and give the next page.
     *
     * @return string URL to send the customer to.
     */
    private static function process() {
        $order_id = absint(self::param('wc_order'));
        $ts       = absint(self::param('ts'));
        $order    = $order_id ? wc_get_order($order_id) : false;

        // The same answer for a missing order, another payment method and a
        // wrong token, and nothing is written, so the address cannot be used
        // to find orders or fill their notes.
        if (!$order instanceof WC_Order
            || 'rgy_wipay' !== $order->get_payment_method()
            || !self::token_is_ours($order, $ts, self::param('token'))
        ) {
            self::log('WiPay return rejected: the link is not valid. order=' . $order_id, 'warning');
            return self::stop(__('Payment verification failed. Please try again or contact the store.', 'revamped-wipay-woocommerce'));
        }

        if (!self::rate_limit_ok($order_id)) {
            self::log('WiPay return rate limited. order=' . $order_id, 'warning');
            return self::stop(__('Too many payment verification attempts. Please try again later.', 'revamped-wipay-woocommerce'));
        }

        $status         = strtolower(self::param('status'));
        $transaction_id = substr(self::param('transaction_id'), 0, 100);
        $expired        = self::token_is_expired($ts);

        self::log('WiPay return received. order=' . $order_id . ' status=' . $status . ' transaction=' . $transaction_id . ($expired ? ' (link expired)' : ''));

        if (self::is_settled($order)) {
            self::note_extra_payment($order, $status, $transaction_id);
            return $order->get_checkout_order_received_url();
        }

        if ('success' !== $status) {
            return self::record_failure($order, $expired);
        }

        $attempt = self::find_attempt($order, $transaction_id);
        $problem = self::check_success($order, $attempt, $transaction_id);
        if ('' !== $problem) {
            $order->add_order_note($problem);
            self::log('WiPay return refused. order=' . $order_id . ' reason=' . $problem, 'warning');
            return self::stop(__('Payment verification failed. Please contact the store before paying again.', 'revamped-wipay-woocommerce'));
        }

        return self::complete($order_id, $transaction_id, $attempt, $expired);
    }

    private static function stop($message) {
        wc_add_notice($message, 'error');
        return wc_get_checkout_url();
    }

    /**
     * Paid, refunded or already matched to a WiPay transaction. A later visit
     * to the return link must not change such an order.
     */
    private static function is_settled($order) {
        return $order->is_paid()
            || $order->has_status('refunded')
            || '' !== (string) $order->get_meta(RGY_WiPay_Gateway::META_PAID_TRANSACTION_ID);
    }

    private static function note_extra_payment($order, $status, $transaction_id) {
        $paid = (string) $order->get_meta(RGY_WiPay_Gateway::META_PAID_TRANSACTION_ID);
        if ('success' !== $status || '' === $transaction_id || '' === $paid || hash_equals($paid, $transaction_id)) {
            return;
        }
        // Only a payment WiPay really made is worth the store owner's time.
        $attempt = self::find_attempt($order, $transaction_id);
        if (!$attempt || !self::hash_is_valid($transaction_id, $attempt)) {
            return;
        }
        $order->add_order_note(sprintf(
            /* translators: 1: transaction id, 2: transaction id already recorded */
            __('WiPay reported a second payment for this order. Transaction ID: %1$s. The order was already paid with %2$s. Check the WiPay dashboard and refund the extra payment.', 'revamped-wipay-woocommerce'),
            $transaction_id,
            $paid
        ));
    }

    private static function record_failure($order, $expired) {
        if (!$expired && $order->has_status(array('pending', 'failed'))) {
            $message = self::param('message');
            $note = '' !== $message
                ? sprintf(
                    /* translators: %s: message returned by WiPay */
                    __('WiPay payment failed: %s', 'revamped-wipay-woocommerce'),
                    $message
                )
                : __('WiPay payment failed.', 'revamped-wipay-woocommerce');
            $order->update_meta_data(RGY_WiPay_Gateway::META_RESPONSE_MESSAGE, $message);
            $order->update_status('failed', $note);
        }
        // The message comes from the address bar, so it stays in the order note
        // and is not shown on the store's pages.
        return self::stop(__('Your card payment was not completed. Please try again or choose another payment method.', 'revamped-wipay-woocommerce'));
    }

    /**
     * What was sent to WiPay for this transaction.
     *
     * @return array|null
     */
    private static function find_attempt($order, $transaction_id) {
        $attempts = $order->get_meta(RGY_WiPay_Gateway::META_ATTEMPTS);
        if (is_array($attempts) && '' !== $transaction_id && isset($attempts[$transaction_id]) && is_array($attempts[$transaction_id])) {
            return $attempts[$transaction_id];
        }

        // Orders sent to WiPay before 1.4.0, and answers without a transaction ID.
        $requested = (string) $order->get_meta(RGY_WiPay_Gateway::META_REQUEST_TRANSACTION_ID);
        if ('' !== $requested && $requested !== $transaction_id) {
            return null;
        }
        $total = (string) $order->get_meta(RGY_WiPay_Gateway::META_ORIGINAL_TOTAL);
        if ('' === $total) {
            return null;
        }
        return array(
            'total'          => $total,
            'currency'       => (string) $order->get_meta(RGY_WiPay_Gateway::META_SENT_CURRENCY),
            'store_total'    => (string) $order->get_meta(RGY_WiPay_Gateway::META_STORE_TOTAL),
            'store_currency' => (string) $order->get_meta(RGY_WiPay_Gateway::META_STORE_CURRENCY),
            'environment'    => (string) $order->get_meta(RGY_WiPay_Gateway::META_ENVIRONMENT),
        );
    }

    /**
     * Why a success cannot be trusted, or an empty string.
     */
    private static function check_success($order, $attempt, $transaction_id) {
        if ('' === $transaction_id) {
            return __('WiPay returned success without a transaction ID. The order was not marked paid.', 'revamped-wipay-woocommerce');
        }
        if (!$attempt) {
            /* translators: %s: transaction id */
            return sprintf(__('WiPay returned transaction %s, which was not opened for this order. The order was not marked paid.', 'revamped-wipay-woocommerce'), $transaction_id);
        }

        $expected_id = (string) $order->get_meta(RGY_WiPay_Gateway::META_WIPAY_ORDER_ID);
        $returned_id = self::param('order_id');
        if ('' !== $returned_id && '' !== $expected_id && !hash_equals($expected_id, $returned_id)) {
            /* translators: 1: returned order id, 2: expected order id */
            return sprintf(__('WiPay returned order ID %1$s but %2$s was sent. The order was not marked paid.', 'revamped-wipay-woocommerce'), $returned_id, $expected_id);
        }

        $currency = strtoupper(self::param('currency'));
        if ('' !== $currency && '' !== $attempt['currency'] && $currency !== strtoupper($attempt['currency'])) {
            /* translators: 1: returned currency, 2: expected currency */
            return sprintf(__('WiPay returned currency %1$s but %2$s was sent. The order was not marked paid.', 'revamped-wipay-woocommerce'), $currency, $attempt['currency']);
        }

        $total = self::param('total');
        if (is_numeric($total) && ((float) $total + 0.009) < (float) $attempt['total']) {
            /* translators: 1: returned total, 2: expected total */
            return sprintf(__('WiPay returned a total of %1$s, which is less than the %2$s sent. The order was not marked paid.', 'revamped-wipay-woocommerce'), $total, $attempt['total']);
        }

        // Test details are public, so a test payment is worth nothing once the
        // store is live.
        $settings = RGY_WiPay_Settings::all();
        if ('live' !== $attempt['environment'] && 'live' === RGY_WiPay_Settings::environment($settings)) {
            return __('WiPay returned a test payment, but the store is in Live mode. The order was not marked paid.', 'revamped-wipay-woocommerce');
        }
        if ('' === RGY_WiPay_Settings::api_key($settings, self::attempt_environment($attempt))) {
            return __('WiPay returned success but no live API key is saved, so the payment could not be checked. The order was not marked paid.', 'revamped-wipay-woocommerce');
        }
        if (!self::hash_is_valid($transaction_id, $attempt)) {
            return __('The WiPay hash did not match. Check that the API key in the WiPay settings is the one shown in your WiPay account. The order was not marked paid.', 'revamped-wipay-woocommerce');
        }
        return '';
    }

    private static function attempt_environment($attempt) {
        return 'live' === $attempt['environment'] ? 'live' : 'sandbox';
    }

    /**
     * The hash is the only proof that WiPay produced the response. WiPay's API
     * defines it as MD5 of the transaction ID, the total and the API key.
     */
    private static function hash_is_valid($transaction_id, $attempt) {
        $key  = RGY_WiPay_Settings::api_key(RGY_WiPay_Settings::all(), self::attempt_environment($attempt));
        $hash = strtolower(self::param('hash'));
        return '' !== $key && '' !== $hash && hash_equals(md5($transaction_id . $attempt['total'] . $key), $hash);
    }

    /**
     * Mark the order paid, or put it on hold when a genuine payment needs a
     * person to look at it.
     */
    private static function complete($order_id, $transaction_id, $attempt, $expired) {
        // One WiPay transaction pays one order. The lock stops two returns
        // carrying the same transaction from completing two orders at once.
        $lock = self::acquire_lock('tx|' . $transaction_id);
        if (!$lock) {
            wc_add_notice(__('Your payment is being confirmed. Please wait a moment, then check your order.', 'revamped-wipay-woocommerce'), 'notice');
            return wc_get_order($order_id)->get_checkout_order_received_url();
        }

        try {
            $order = wc_get_order($order_id);
            if (!$order) {
                return wc_get_checkout_url();
            }
            if (self::is_settled($order)) {
                return $order->get_checkout_order_received_url();
            }

            $others = self::orders_paid_with_transaction($transaction_id, $order_id);
            if ($others) {
                $order->update_status('on-hold', sprintf(
                    /* translators: 1: transaction id, 2: order numbers */
                    __('WiPay transaction %1$s was already used to pay order(s) %2$s. This order was not marked paid. Check the WiPay dashboard.', 'revamped-wipay-woocommerce'),
                    $transaction_id,
                    '#' . implode(', #', $others)
                ));
                self::log('WiPay transaction reuse blocked. order=' . $order_id . ' transaction=' . $transaction_id, 'warning');
                return self::stop(__('Payment verification failed. Please contact the store.', 'revamped-wipay-woocommerce'));
            }

            $order->update_meta_data(RGY_WiPay_Gateway::META_PAID_TRANSACTION_ID, $transaction_id);
            $order->update_meta_data(RGY_WiPay_Gateway::META_TRANSACTION_ID, $transaction_id);
            $order->update_meta_data(RGY_WiPay_Gateway::META_CHARGED_TOTAL, self::param('total'));
            $order->update_meta_data(RGY_WiPay_Gateway::META_RESPONSE_MESSAGE, self::param('message'));

            $review = self::reason_to_review($order, $attempt, $expired);
            if ('' !== $review) {
                $order->set_transaction_id($transaction_id);
                $order->save();
                $order->update_status('on-hold', sprintf(
                    /* translators: 1: transaction id, 2: reason */
                    __('WiPay took a payment for this order. Transaction ID: %1$s. %2$s Check the WiPay dashboard, then complete or refund the order.', 'revamped-wipay-woocommerce'),
                    $transaction_id,
                    $review
                ));
                return $order->get_checkout_order_received_url();
            }

            $order->save();
            $order->payment_complete($transaction_id);

            /* translators: 1: transaction id, 2: message */
            $note = sprintf(__('WiPay payment completed. Transaction ID: %1$s. Message: %2$s', 'revamped-wipay-woocommerce'), $transaction_id, '' !== self::param('message') ? self::param('message') : '-');
            if ('sandbox' === self::attempt_environment($attempt)) {
                $note .= ' ' . __('This was a test payment. No money was collected.', 'revamped-wipay-woocommerce');
            }
            $order->add_order_note($note);
            return $order->get_checkout_order_received_url();
        } finally {
            self::release_lock($lock);
        }
    }

    private static function reason_to_review($order, $attempt, $expired) {
        if ($expired) {
            return __('The customer came back after the payment link had expired.', 'revamped-wipay-woocommerce');
        }
        $same_currency = '' === $attempt['store_currency'] || strtoupper($attempt['store_currency']) === strtoupper($order->get_currency());
        if (!$same_currency || (is_numeric($attempt['store_total']) && ((float) $attempt['store_total'] + 0.009) < (float) $order->get_total())) {
            return sprintf(
                /* translators: 1: total when the payment page was opened, 2: total now */
                __('The order total was %1$s when the payment page was opened and is %2$s now.', 'revamped-wipay-woocommerce'),
                $attempt['store_currency'] . ' ' . $attempt['store_total'],
                $order->get_currency() . ' ' . number_format((float) $order->get_total(), 2, '.', '')
            );
        }
        return '';
    }

    public static function build_token($order_id, $order_key, $ts) {
        $payload = absint($order_id) . '|' . (string) $order_key . '|' . absint($ts);
        return hash_hmac('sha256', $payload, wp_salt('auth'));
    }

    private static function token_is_ours($order, $ts, $token) {
        return $ts > 0 && '' !== $token && hash_equals(self::build_token($order->get_id(), $order->get_order_key(), $ts), $token);
    }

    private static function token_is_expired($ts) {
        // Default 4 hours to accommodate slow 3DS flows and customer delays.
        $ttl = absint(apply_filters('rgy_wipay_return_token_ttl', 4 * HOUR_IN_SECONDS));
        return $ttl && (time() - $ts) > $ttl;
    }

    /**
     * Best-effort limit per order and IP address. The signed link and the hash
     * provide the real protection.
     */
    private static function rate_limit_ok($order_id) {
        $limit  = absint(apply_filters('rgy_wipay_return_rate_limit', 20));
        $window = absint(apply_filters('rgy_wipay_return_rate_window', 600));
        if ($limit < 1 || $window < 30) {
            return true;
        }

        $ip   = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        $key  = 'rgy_wipay_rl_' . absint($order_id) . '_' . md5($ip);
        $data = get_transient($key);
        if (!is_array($data) || !isset($data['count'], $data['started']) || (time() - absint($data['started'])) > $window) {
            $data = array('count' => 0, 'started' => time());
        }
        $data['count'] = absint($data['count']) + 1;
        set_transient($key, $data, $window);

        return $data['count'] <= $limit;
    }

    /**
     * Short lock in the options table. INSERT IGNORE succeeds for one request
     * only, so two returns for the same transaction cannot both complete an
     * order.
     *
     * @return array{key: string, value: string}|null
     */
    private static function acquire_lock($name, $ttl = 120) {
        global $wpdb;
        $key   = 'rgy_wipay_lock_' . hash('sha256', (string) $name);
        $value = time() . '|' . wp_generate_password(20, false, false);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            $key,
            $value
        ));
        if (1 !== (int) $inserted) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $current = (string) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key));
            $created = (int) strtok($current, '|');
            if ('' === $current || ($created > 0 && (time() - $created) <= $ttl)) {
                return null;
            }
            // Take over a lock left behind by a request that died.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $updated = $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
                $value,
                $key,
                $current
            ));
            if (1 !== (int) $updated) {
                return null;
            }
        }
        wp_cache_delete($key, 'options');
        wp_cache_delete('notoptions', 'options');
        return array('key' => $key, 'value' => $value);
    }

    private static function release_lock(array $lock) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
            $lock['key'],
            $lock['value']
        ));
        wp_cache_delete($lock['key'], 'options');
    }

    /**
     * IDs of other orders already paid with this WiPay transaction.
     */
    private static function orders_paid_with_transaction($transaction_id, $exclude_order_id) {
        $query = array(
            'limit'  => 5,
            'return' => 'ids',
            'status' => array_keys(wc_get_order_statuses()),
        );
        $found = array_merge(
            (array) wc_get_orders($query + array('transaction_id' => $transaction_id)),
            (array) wc_get_orders($query + array(
                'meta_key'   => RGY_WiPay_Gateway::META_PAID_TRANSACTION_ID, // phpcs:ignore WordPress.DB.SlowDBQuery
                'meta_value' => $transaction_id, // phpcs:ignore WordPress.DB.SlowDBQuery
            ))
        );
        return array_values(array_diff(array_unique(array_map('absint', $found)), array(absint($exclude_order_id), 0)));
    }

    private static function log($message, $level = 'info') {
        if ('yes' === RGY_WiPay_Settings::all()['debug_log']) {
            wc_get_logger()->log($level, $message, array('source' => 'rgy-wipay'));
        }
    }
}
