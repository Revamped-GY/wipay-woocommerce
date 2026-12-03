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

    const NOTICE = 'rgy_wipay_notice';

    /** @var array<string,array> Locks this request holds. */
    private static $locks = array();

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

        // The same answer for a missing order and a wrong token, and nothing
        // is written, so the address cannot be used to find orders or fill
        // their notes.
        if (!$order instanceof WC_Order || !self::token_is_ours($order, $ts, self::param('token'))) {
            self::log('WiPay return rejected: the link is not valid. order=' . $order_id, 'warning');
            return self::stop(__('Payment verification failed. Please try again or contact the store.', 'revamped-wipay-woocommerce'));
        }

        if (!self::rate_limit_ok($order_id)) {
            self::log('WiPay return rate limited. order=' . $order_id, 'warning');
            return self::stop(__('Too many payment verification attempts. Please try again later.', 'revamped-wipay-woocommerce'));
        }

        // Returns for one order are handled one after the other.
        $lock = self::lock_order($order_id);
        if (!$lock) {
            return self::busy($order);
        }
        try {
            return self::process_locked($order_id, self::token_is_expired($ts));
        } finally {
            self::unlock($lock);
        }
    }

    /**
     * Another request is working on the order. Open the same link again a few
     * times, then leave a note so a genuine payment is not lost.
     */
    private static function busy($order) {
        self::log('WiPay return is waiting for another request. order=' . $order->get_id(), 'warning');
        // Seconds between tries. Together they outlast a lock left by a
        // request that was killed.
        $delays = array(3, 10, 40, 60);
        $try    = absint(self::param('rgy_try'));
        if (isset($delays[$try])) {
            $query = array();
            foreach (array_keys($_GET) as $name) { // phpcs:ignore WordPress.Security.NonceVerification
                $query[$name] = rawurlencode(self::param($name));
            }
            $query['rgy_try'] = $try + 1;
            $again = add_query_arg($query, WC()->api_request_url('rgy_wipay_return'));
            header('Refresh: ' . $delays[$try] . '; url=' . esc_url_raw($again));
            wp_die(
                '<p>' . esc_html__('Your payment is being confirmed. Please keep this page open. It reloads by itself.', 'revamped-wipay-woocommerce') . '</p><p><a href="' . esc_url($again) . '">' . esc_html__('Reload now', 'revamped-wipay-woocommerce') . '</a></p>',
                esc_html__('Confirming your payment', 'revamped-wipay-woocommerce'),
                array('response' => 503)
            );
        }

        // Read the order again: the lock was held for a while.
        $fresh          = self::fresh_order($order->get_id());
        $order          = $fresh ? $fresh : $order;
        $transaction_id = substr(self::param('transaction_id'), 0, 100);
        if ('success' !== strtolower(self::param('status'))
            || '' !== self::check_success($order, self::find_attempt($order, $transaction_id), $transaction_id)
        ) {
            return self::stop(__('Your payment could not be confirmed yet. Please contact the store before you try again.', 'revamped-wipay-woocommerce'));
        }
        if (!self::is_known($order, $transaction_id) && !in_array($transaction_id, RGY_WiPay_Order_View::unconfirmed($order), true)) {
            // Its own row, added without saving the rest of the order, so
            // nothing the request holding the lock wrote is overwritten. The
            // order then shows as being checked and cannot be paid again.
            $order->add_meta_data(RGY_WiPay_Gateway::META_UNCONFIRMED, $transaction_id);
            $order->save_meta_data();
            $order->add_order_note(sprintf(
                /* translators: %s: transaction id */
                __('WiPay took a payment for this order, but the order was busy and could not be updated. Transaction ID: %s. Check the WiPay dashboard, then complete or refund the order.', 'revamped-wipay-woocommerce'),
                $transaction_id
            ));
        }
        return self::received_url($order, 'review');
    }

    private static function process_locked($order_id, $expired) {
        $order          = self::fresh_order($order_id);
        $success        = 'success' === strtolower(self::param('status'));
        $transaction_id = substr(self::param('transaction_id'), 0, 100);
        if (!$order) {
            return wc_get_checkout_url();
        }

        self::log('WiPay return received. order=' . $order_id . ' status=' . ($success ? 'success' : 'failed') . ' transaction=' . $transaction_id . ($expired ? ' (link expired)' : ''));

        $attempt = $success ? self::find_attempt($order, $transaction_id) : null;
        $problem = $success ? self::check_success($order, $attempt, $transaction_id) : '';
        $genuine = $success && '' === $problem;

        // Each WiPay payment counts once, whatever the shop did with the order
        // afterwards. It may have been refunded since.
        if ($genuine && self::is_known($order, $transaction_id) && !self::was_interrupted($order, $transaction_id)) {
            return self::received_url($order, $order->has_status('on-hold') ? 'review' : '');
        }

        $ours = 'rgy_wipay' === $order->get_payment_method();
        if (!$ours || self::is_settled($order)) {
            if ($genuine) {
                self::note_extra_payment($order, $transaction_id);
                return self::received_url($order, 'review');
            }
            return $order->needs_payment() ? self::stop(self::not_completed()) : $order->get_checkout_order_received_url();
        }

        if (!$success) {
            return self::record_failure($order, $expired);
        }
        if (!$genuine) {
            return self::refuse($order, $problem, $transaction_id, $expired);
        }
        return self::complete($order, $transaction_id, $attempt, $expired);
    }

    private static function not_completed() {
        return __('Your card payment was not completed. Please try again or choose another payment method.', 'revamped-wipay-woocommerce');
    }

    /**
     * WooCommerce shows no notices on the order received page, so the address
     * asks RGY_WiPay_Order_View to show the waiting message.
     */
    private static function received_url($order, $notice = '') {
        $url = $order->get_checkout_order_received_url();
        return '' !== $notice ? add_query_arg(self::NOTICE, $notice, $url) : $url;
    }

    private static function stop($message) {
        wc_add_notice($message, 'error');
        return wc_get_checkout_url();
    }

    /**
     * Whether a WiPay payment was already recorded on the order.
     */
    private static function is_known($order, $transaction_id) {
        return in_array($transaction_id, self::known_payments($order), true);
    }

    private static function known_payments($order) {
        // Orders from before 1.4.0 have only these two.
        $known = array((string) $order->get_meta(RGY_WiPay_Gateway::META_PAID_TRANSACTION_ID), (string) $order->get_transaction_id());
        foreach ($order->get_meta(RGY_WiPay_Gateway::META_KNOWN_PAYMENT, false) as $row) {
            $known[] = (string) $row->value;
        }
        return array_values(array_unique(array_filter($known, 'strlen')));
    }

    /**
     * Saved before the order changes. WooCommerce can store the details of an
     * order before its status, so a request that dies in between would leave
     * a payment that looks recorded on an unpaid order.
     */
    private static function begin($order, $transaction_id) {
        $order->update_meta_data(RGY_WiPay_Gateway::META_IN_PROGRESS, $transaction_id);
        $order->save();
        if (!self::is_known($order, $transaction_id)) {
            $order->add_meta_data(RGY_WiPay_Gateway::META_KNOWN_PAYMENT, $transaction_id);
        }
    }

    private static function finish($order) {
        $order->delete_meta_data(RGY_WiPay_Gateway::META_IN_PROGRESS);
        $order->save();
    }

    private static function was_interrupted($order, $transaction_id) {
        return $transaction_id === (string) $order->get_meta(RGY_WiPay_Gateway::META_IN_PROGRESS)
            && $order->has_status(array('pending', 'failed', 'cancelled'))
            && !$order->get_date_paid();
    }

    /**
     * Paid or dealt with by the shop. Pending and failed orders can always be
     * paid, also after the shop set a paid order back to Pending.
     */
    private static function is_settled($order) {
        if ($order->is_paid() || $order->has_status('refunded')) {
            return true;
        }
        return !$order->has_status(array('pending', 'failed'))
            && ($order->get_date_paid() || '' !== (string) $order->get_meta(RGY_WiPay_Gateway::META_PAID_TRANSACTION_ID));
    }

    /**
     * Tell the shop once about a genuine payment that could not simply
     * complete the order.
     */
    private static function note_extra_payment($order, $transaction_id) {
        $known = array_diff(self::known_payments($order), array($transaction_id));
        self::begin($order, $transaction_id);
        if ('rgy_wipay' !== $order->get_payment_method()) {
            /* translators: 1: transaction id, 2: payment method */
            $note = sprintf(__('WiPay took a payment for this order, but the customer had changed the payment method to %2$s. Transaction ID: %1$s. Check the WiPay dashboard, then complete the order or refund the payment.', 'revamped-wipay-woocommerce'), $transaction_id, $order->get_payment_method_title());
        } elseif ($known) {
            /* translators: 1: transaction id, 2: transaction ids already recorded */
            $note = sprintf(__('WiPay took another payment for this order. Transaction ID: %1$s. Already recorded: %2$s. Check the WiPay dashboard and refund any payment that is not needed.', 'revamped-wipay-woocommerce'), $transaction_id, implode(', ', $known));
        } else {
            /* translators: 1: transaction id, 2: order status */
            $note = sprintf(__('WiPay took a payment for this order when it was already %2$s. Transaction ID: %1$s. Check that the customer has not paid twice.', 'revamped-wipay-woocommerce'), $transaction_id, wc_get_order_status_name($order->get_status()));
            $order->set_transaction_id($transaction_id);
        }
        self::record_for_review($order, $note);
    }

    /**
     * Unpaid and cancelled orders go on hold so the shop sees them. The
     * payment and the status are saved together.
     */
    private static function record_for_review($order, $note) {
        if ($order->has_status(array('pending', 'failed', 'cancelled'))) {
            $order->set_status('on-hold', $note);
            $order->save();
        } else {
            $order->save();
            $order->add_order_note($note);
        }
        self::finish($order);
    }

    /**
     * A success that cannot be trusted fails the order, so the shop gets
     * WooCommerce's failed order email. A genuine return can still pay it.
     */
    private static function refuse($order, $problem, $transaction_id, $expired) {
        self::log('WiPay return refused. order=' . $order->get_id() . ' reason=' . $problem, 'warning');
        if ('' !== $transaction_id) {
            /* translators: %s: transaction id */
            $problem .= ' ' . sprintf(__('Transaction ID: %s.', 'revamped-wipay-woocommerce'), $transaction_id);
        }
        if (!$expired && $order->has_status('pending')) {
            $order->update_status('failed', $problem);
        } else {
            $order->add_order_note($problem);
        }
        return self::stop(__('Payment verification failed. Please contact the store before paying again.', 'revamped-wipay-woocommerce'));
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
        return self::stop(self::not_completed());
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
            return __('WiPay returned a transaction that was not opened for this order. The order was not marked paid.', 'revamped-wipay-woocommerce');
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
    private static function complete($order, $transaction_id, $attempt, $expired) {
        $order_id = $order->get_id();

        // One WiPay transaction pays one order. The lock stops two orders
        // being completed by the same transaction at once.
        $lock = self::wait_for_lock('tx|' . $transaction_id);
        if (!$lock) {
            return self::busy($order);
        }

        try {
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

            self::begin($order, $transaction_id);
            $order->update_meta_data(RGY_WiPay_Gateway::META_PAID_TRANSACTION_ID, $transaction_id);
            $order->update_meta_data(RGY_WiPay_Gateway::META_TRANSACTION_ID, $transaction_id);
            $order->update_meta_data(RGY_WiPay_Gateway::META_CHARGED_TOTAL, self::param('total'));
            $order->update_meta_data(RGY_WiPay_Gateway::META_RESPONSE_MESSAGE, self::param('message'));

            $review = self::reason_to_review($order, $attempt, $expired);
            if ('' !== $review) {
                self::hold($order, $transaction_id, $review);
                return self::received_url($order, 'review');
            }

            $before = $order->get_status();
            $order->payment_complete($transaction_id);
            $order = self::fresh_order($order_id);
            if ($order->has_status($before) || $order->get_transaction_id() !== $transaction_id) {
                $order->update_meta_data(RGY_WiPay_Gateway::META_PAID_TRANSACTION_ID, $transaction_id);
                self::hold($order, $transaction_id, __('WooCommerce could not mark the order paid.', 'revamped-wipay-woocommerce'));
                return self::received_url($order, 'review');
            }

            /* translators: 1: transaction id, 2: message */
            $note = sprintf(__('WiPay payment completed. Transaction ID: %1$s. Message: %2$s', 'revamped-wipay-woocommerce'), $transaction_id, '' !== self::param('message') ? self::param('message') : '-');
            if (is_numeric($attempt['store_total']) && (float) $attempt['store_total'] > (float) $order->get_total() + 0.009) {
                $note .= ' ' . self::total_changed($order, $attempt) . ' ' . __('Refund the difference if the customer paid too much.', 'revamped-wipay-woocommerce');
            }
            if ('sandbox' === self::attempt_environment($attempt)) {
                $note .= ' ' . __('This was a test payment. No money was collected.', 'revamped-wipay-woocommerce');
            }
            $order->add_order_note($note);
            self::finish($order);
            return $order->get_checkout_order_received_url();
        } finally {
            self::unlock($lock);
        }
    }

    private static function hold($order, $transaction_id, $reason) {
        $order->set_transaction_id($transaction_id);
        self::record_for_review($order, sprintf(
            /* translators: 1: transaction id, 2: reason */
            __('WiPay took a payment for this order. Transaction ID: %1$s. %2$s Check the WiPay dashboard, then complete or refund the order.', 'revamped-wipay-woocommerce'),
            $transaction_id,
            $reason
        ));
    }

    private static function reason_to_review($order, $attempt, $expired) {
        if ($expired) {
            return __('The customer came back after the payment link had expired.', 'revamped-wipay-woocommerce');
        }
        $same_currency = '' === $attempt['store_currency'] || strtoupper($attempt['store_currency']) === strtoupper($order->get_currency());
        if (!$same_currency || (is_numeric($attempt['store_total']) && ((float) $attempt['store_total'] + 0.009) < (float) $order->get_total())) {
            return self::total_changed($order, $attempt);
        }
        return '';
    }

    private static function total_changed($order, $attempt) {
        return sprintf(
            /* translators: 1: total when the payment page was opened, 2: total now */
            __('The order total was %1$s when the payment page was opened and is %2$s now.', 'revamped-wipay-woocommerce'),
            $attempt['store_currency'] . ' ' . $attempt['store_total'],
            $order->get_currency() . ' ' . number_format((float) $order->get_total(), 2, '.', '')
        );
    }

    /**
     * The order as it is in the database now, not as this request read it
     * before waiting for a lock or for WiPay.
     *
     * @return WC_Order|false
     */
    public static function fresh_order($order_id) {
        clean_post_cache($order_id);
        WC_Cache_Helper::invalidate_cache_group('object_' . $order_id);
        // Passed on to the HPOS data store when it has this method.
        WC_Data_Store::load('order')->clear_cached_data(array($order_id));
        $cache = 'Automattic\\WooCommerce\\Caches\\OrderCache';
        if (class_exists($cache)) {
            wc_get_container()->get($cache)->remove($order_id);
        }
        $order = wc_get_order($order_id);
        return $order instanceof WC_Order ? $order : false;
    }

    /**
     * @return array{key: string, value: string}|null
     */
    public static function lock_order($order_id) {
        return self::wait_for_lock('order|' . absint($order_id));
    }

    /**
     * Try for up to five seconds. A database deadlock also counts as a miss.
     */
    private static function wait_for_lock($name) {
        for ($i = 0; $i < 20; $i++) {
            $lock = self::acquire_lock($name);
            if ($lock) {
                return $lock;
            }
            usleep(250000);
        }
        return null;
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
        // A fatal error skips "finally", so the lock is also released at the end.
        if (!self::$locks) {
            register_shutdown_function(array(__CLASS__, 'unlock_all'));
        }
        self::$locks[$key] = array('key' => $key, 'value' => $value);
        return self::$locks[$key];
    }

    public static function unlock_all() {
        array_map(array(__CLASS__, 'unlock'), self::$locks);
    }

    public static function unlock(array $lock) {
        global $wpdb;
        unset(self::$locks[$lock['key']]);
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
            )),
            (array) wc_get_orders($query + array(
                'meta_key'   => RGY_WiPay_Gateway::META_KNOWN_PAYMENT, // phpcs:ignore WordPress.DB.SlowDBQuery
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
