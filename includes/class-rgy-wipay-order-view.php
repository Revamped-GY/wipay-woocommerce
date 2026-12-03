<?php
/**
 * What customers and staff see about a WiPay payment on an order.
 *
 * Customers see a status box at the top of the order received page and on
 * their account's order page. Staff see a WiPay payment panel on the order
 * screen. Everything shown here is read from the order. Nothing is changed.
 *
 * While WiPay may have taken a payment that the order does not show yet,
 * the customer is not offered Pay or Cancel, no checkout or order pay page
 * takes a payment for it and WooCommerce does not cancel it for being
 * unpaid. The order still needs payment as far as WooCommerce is concerned:
 * changing that would let Classic Checkout complete it without any payment.
 *
 * @package Revamped_WiPay_WooCommerce
 */

if (!defined('ABSPATH')) {
    exit;
}

final class RGY_WiPay_Order_View {

    private static $instance = null;

    // True once woocommerce_before_thankyou ran, so the customer can see the
    // order and the status box was drawn.
    private static $thankyou_ran = false;

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        // Both the classic template and the order confirmation block print
        // this hook at the top of the page.
        add_action('woocommerce_before_thankyou', array($this, 'received_box'), 5);
        add_action('woocommerce_view_order', array($this, 'account_box'), 5);
        add_filter('woocommerce_thankyou_order_received_text', array($this, 'received_text'), 20);
        add_action('wp_enqueue_scripts', array($this, 'enqueue_front'));
        add_action('add_meta_boxes', array($this, 'add_panel'), 10, 2);
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin'));
        add_filter('woocommerce_my_account_my_orders_actions', array($this, 'hold_actions'), 10, 2);
        add_filter('woocommerce_valid_order_statuses_for_cancel', array($this, 'hold_cancel'), 10, 2);
        add_filter('woocommerce_cancel_unpaid_order', array($this, 'hold_unpaid_cancel'), 10, 2);
        add_filter('woocommerce_thankyou_order_failed_text', array($this, 'failed_text'), 10, 2);
        // Classic Checkout, the order pay page and the Store API (the
        // Checkout block and its order pay route) reuse an unpaid order.
        add_action('woocommerce_after_checkout_validation', array($this, 'hold_checkout'), 10, 2);
        add_action('woocommerce_before_pay_action', array($this, 'hold_pay_page'));
        // The Checkout block, before it touches the order it would reuse. The
        // later hooks are a second line, for the order pay route and for
        // orders reached another way.
        add_action('woocommerce_store_api_checkout_update_customer_from_request', array($this, 'hold_store_api_checkout'), 10, 2);
        add_action('woocommerce_store_api_checkout_update_order_meta', array($this, 'hold_store_api'));
        add_action('woocommerce_store_api_checkout_update_order_from_request', array($this, 'hold_store_api'));
        add_action('woocommerce_store_api_checkout_order_processed', array($this, 'hold_store_api'));
        add_action('woocommerce_order_status_changed', array($this, 'settle_marks'), 10, 4);
    }

    /* ---------------------------------------------------------------------
     * Holding an order while a payment waits for a check
     * ------------------------------------------------------------------- */

    /**
     * The Pay and Cancel buttons in the account's order list and on the
     * order page.
     */
    public function hold_actions($actions, $order = null) {
        if (is_array($actions) && $order instanceof WC_Order && self::needs_check($order)) {
            unset($actions['pay'], $actions['cancel']);
        }
        return $actions;
    }

    public function hold_cancel($statuses, $order = null) {
        return $order instanceof WC_Order && self::needs_check($order) ? array() : $statuses;
    }

    public function hold_unpaid_cancel($cancel, $order = null) {
        return $order instanceof WC_Order && self::needs_check($order) ? false : $cancel;
    }

    /**
     * WooCommerce's text for a failed order asks the customer to try again.
     * Its buttons are hidden by the stylesheet next to the status box.
     */
    public function failed_text($text, $order = null) {
        return $order instanceof WC_Order && self::needs_check($order)
            ? esc_html__('WiPay may have taken a payment for this order. The store will check it. Please do not pay again.', 'revamped-wipay-woocommerce')
            : $text;
    }

    /**
     * Whether WiPay was ever used for the order.
     */
    private static function touched($order) {
        $attempts = $order->get_meta(RGY_WiPay_Gateway::META_ATTEMPTS);
        return 'rgy_wipay' === $order->get_payment_method()
            || (is_array($attempts) && array() !== $attempts)
            || '' !== (string) $order->get_meta(RGY_WiPay_Gateway::META_REQUEST_TRANSACTION_ID)
            || array() !== self::all_payments($order)
            || '' !== (string) $order->get_meta(RGY_WiPay_Gateway::META_IN_PROGRESS);
    }

    public static function hold_message() {
        return __('WiPay may already have taken a payment for this order. The store is checking it. Please contact the store before you pay again.', 'revamped-wipay-woocommerce');
    }

    /**
     * Classic Checkout reuses the unpaid order in the session when the cart,
     * with its totals worked out again, has not changed.
     *
     * @param array    $data
     * @param WP_Error $errors
     */
    public function hold_checkout($data, $errors) {
        if (!$errors instanceof WP_Error || !function_exists('WC') || !WC()->session || !WC()->cart) {
            return;
        }
        $order = wc_get_order(absint(WC()->session->get('order_awaiting_payment')));
        if ($order instanceof WC_Order
            && $order->has_status(array('pending', 'failed'))
            && $order->has_cart_hash(WC()->cart->get_cart_hash())
            && self::needs_check($order)
        ) {
            $errors->add('rgy_wipay_payment_waiting', self::hold_message());
        }
    }

    /**
     * The order pay page. WooCommerce saves the chosen payment method right
     * after this hook, so the customer goes to the order's status box first.
     */
    public function hold_pay_page($order) {
        if ($order instanceof WC_Order && self::needs_check($order)) {
            wp_safe_redirect($order->get_checkout_order_received_url());
            exit;
        }
    }

    /**
     * Placing an order in the Checkout block reuses the session's unpaid
     * order when the cart has not changed. WooCommerce writes a payment
     * method on that order before its later hooks run, so this refuses
     * while the order is still untouched.
     */
    public function hold_store_api_checkout($customer, $request = null) {
        // The order pay route (it carries an order ID) is checked on the order
        // being paid, in hold_store_api().
        if (($request instanceof WP_REST_Request && ('POST' !== $request->get_method() || !empty($request['id']))) || !function_exists('WC') || !WC()->session || !WC()->cart) {
            return;
        }
        $order = wc_get_order(absint(WC()->session->get('store_api_draft_order', 0)));
        if (!$order instanceof WC_Order || !$order->has_status(array('pending', 'failed')) || !self::needs_check($order)) {
            return;
        }
        // WooCommerce works the totals out next; the hash covers them.
        WC()->cart->calculate_totals();
        if ($order->has_cart_hash(WC()->cart->get_cart_hash())) {
            self::refuse_store_api();
        }
    }

    /**
     * The Store API sends the order to a payment method right after this.
     */
    public function hold_store_api($order) {
        if ($order instanceof WC_Order && self::needs_check($order)) {
            self::refuse_store_api();
        }
    }

    private static function refuse_store_api() {
        if (class_exists('Automattic\WooCommerce\StoreApi\Exceptions\RouteException')) {
            throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException('rgy_wipay_payment_waiting', esc_html(self::hold_message()), 409);
        }
    }

    /**
     * Once the order is paid, held, refunded or set to another status, the
     * payments that waited for a check count as recorded. A second payment
     * then shows as one, and the store can reopen the order for payment.
     */
    public function settle_marks($order_id, $from, $to, $order = null) {
        $open = array('pending', 'failed', 'cancelled');
        if (!in_array($from, $open, true) || in_array($to, $open, true)) {
            return;
        }
        $order = $order instanceof WC_Order ? $order : wc_get_order($order_id);
        if (!$order || !self::touched($order)) {
            return;
        }
        // The order is saved at this point. A copy read again from the
        // database also has rows another request added meanwhile, and the
        // order being saved keeps its own state for other plugins.
        $order = RGY_WiPay_Return::fresh_order($order_id);
        if (!$order) {
            return;
        }
        $half = (string) $order->get_meta(RGY_WiPay_Gateway::META_IN_PROGRESS);
        if (array() === $order->get_meta(RGY_WiPay_Gateway::META_UNCONFIRMED, false) && '' === $half) {
            return;
        }
        $marks = self::unconfirmed($order);
        if ('' !== $half) {
            $marks[] = $half;
        }
        $known = self::payments($order);
        $order->delete_meta_data(RGY_WiPay_Gateway::META_UNCONFIRMED);
        $order->delete_meta_data(RGY_WiPay_Gateway::META_IN_PROGRESS);
        foreach (array_unique($marks) as $transaction_id) {
            if (!in_array($transaction_id, $known, true)) {
                $order->add_meta_data(RGY_WiPay_Gateway::META_KNOWN_PAYMENT, $transaction_id);
            }
        }
        $order->save_meta_data();
    }

    /* ---------------------------------------------------------------------
     * Reading the order
     * ------------------------------------------------------------------- */

    /**
     * The WiPay transaction that paid the order, or the one put on hold.
     */
    public static function transaction_id($order) {
        $id = (string) $order->get_meta(RGY_WiPay_Gateway::META_PAID_TRANSACTION_ID);
        if ('' !== $id) {
            return $id;
        }
        // Another method's transaction is not WiPay's.
        return 'rgy_wipay' === $order->get_payment_method() ? (string) $order->get_transaction_id() : '';
    }

    /**
     * Every WiPay payment recorded on the order.
     *
     * @return string[]
     */
    public static function payments($order) {
        $known = array((string) $order->get_meta(RGY_WiPay_Gateway::META_PAID_TRANSACTION_ID));
        foreach ($order->get_meta(RGY_WiPay_Gateway::META_KNOWN_PAYMENT, false) as $row) {
            $known[] = (string) $row->value;
        }
        return array_values(array_unique(array_filter($known, 'strlen')));
    }

    /**
     * Genuine WiPay payments that arrived while the order was busy and are not
     * recorded yet.
     *
     * @return string[]
     */
    public static function unconfirmed($order) {
        $waiting = array();
        foreach ($order->get_meta(RGY_WiPay_Gateway::META_UNCONFIRMED, false) as $row) {
            $waiting[] = (string) $row->value;
        }
        return array_values(array_diff(array_unique(array_filter($waiting, 'strlen')), self::payments($order)));
    }

    /**
     * Recorded and unconfirmed WiPay payments together.
     *
     * @return string[]
     */
    private static function all_payments($order) {
        return array_values(array_unique(array_merge(self::payments($order), self::unconfirmed($order))));
    }

    /**
     * WiPay may have taken a payment that the order does not show yet: a
     * return arrived while the order was busy, or stopped part way. Only
     * orders that are not paid count. A busy payment counts as recorded once
     * the order moves on (settle_unconfirmed()).
     */
    public static function needs_check($order) {
        if (!$order->has_status(array('pending', 'failed', 'cancelled'))) {
            return false;
        }
        if (array() !== self::unconfirmed($order)) {
            return true;
        }
        // As RGY_WiPay_Return::was_interrupted() decides.
        return '' !== (string) $order->get_meta(RGY_WiPay_Gateway::META_IN_PROGRESS) && !$order->get_date_paid();
    }

    /**
     * Whether a WiPay payment page was opened for the order.
     */
    private static function page_opened($order) {
        $attempts = $order->get_meta(RGY_WiPay_Gateway::META_ATTEMPTS);
        return (is_array($attempts) && array() !== $attempts) || '' !== (string) $order->get_meta(RGY_WiPay_Gateway::META_REQUEST_TRANSACTION_ID);
    }

    /**
     * paid, review, unpaid or '' when there is nothing to say.
     *
     * @param WC_Order $order
     * @param bool     $review The return sent the customer here to wait for a check.
     */
    public static function state($order, $review = false) {
        if (!$order instanceof WC_Order) {
            return '';
        }
        $ours        = 'rgy_wipay' === $order->get_payment_method();
        $payments    = self::all_payments($order);
        $transaction = self::transaction_id($order);
        $check       = self::needs_check($order);

        if ($review) {
            // The link alone proves nothing: anyone can add it to an address.
            if (!$check && array() === $payments && !($ours && $order->has_status('on-hold'))) {
                return self::state($order);
            }
            // The store finished with the order after the link was made.
            if (!$check && ($order->has_status(array('completed', 'refunded', 'cancelled')) || ($ours && $order->is_paid() && '' === $transaction))) {
                return self::state($order);
            }
            if ($ours && '' !== $transaction && $order->is_paid() && count($payments) <= 1) {
                return 'paid';
            }
            // The return could not update the order, or WiPay took a second
            // payment. Either way the customer must not pay again.
            return 'review';
        }
        if ($check) {
            return 'review';
        }
        if (!$ours) {
            return '';
        }
        if ($order->has_status('on-hold') && ('' !== $transaction || array() !== $payments)) {
            return 'review';
        }
        if ($order->is_paid() && '' !== $transaction) {
            return 'paid';
        }
        // A transaction left on a pending order means the store set it back
        // to Pending for the customer to pay again.
        if ($order->has_status('pending') && $order->needs_payment()) {
            return 'unpaid';
        }
        // WooCommerce has its own message and Pay button for failed orders.
        return '';
    }

    /**
     * The payment page that the paying transaction was opened with, if known.
     */
    private static function attempt($order) {
        $attempts    = $order->get_meta(RGY_WiPay_Gateway::META_ATTEMPTS);
        $transaction = self::transaction_id($order);
        return is_array($attempts) && '' !== $transaction && isset($attempts[$transaction]) && is_array($attempts[$transaction])
            ? $attempts[$transaction]
            : array();
    }

    /**
     * The amount the store asked WiPay for, such as "6.00 USD", or ''.
     *
     * This is the total in WiPay's signed hash. The total on the return link
     * is not signed, so it is never shown.
     */
    public static function sent_amount($order) {
        $attempt  = self::attempt($order);
        $total    = isset($attempt['total']) ? (string) $attempt['total'] : (string) $order->get_meta(RGY_WiPay_Gateway::META_ORIGINAL_TOTAL);
        $currency = isset($attempt['currency']) ? (string) $attempt['currency'] : (string) $order->get_meta(RGY_WiPay_Gateway::META_SENT_CURRENCY);
        $currency = strtoupper($currency);
        if ('' === $total || !is_numeric($total) || !preg_match('/^[A-Z]{3}$/', $currency)) {
            return '';
        }
        return self::money($total, $currency);
    }

    /**
     * An amount and its currency, kept on one line.
     */
    private static function money($amount, $currency) {
        return number_format((float) $amount, 2, '.', ',') . "\u{00A0}" . $currency;
    }

    /**
     * sandbox or live, from the payment page that was paid when known.
     */
    private static function environment($order) {
        $attempt = self::attempt($order);
        return isset($attempt['environment']) ? (string) $attempt['environment'] : (string) $order->get_meta(RGY_WiPay_Gateway::META_ENVIRONMENT);
    }

    /* ---------------------------------------------------------------------
     * Customers
     * ------------------------------------------------------------------- */

    /**
     * Set by the return handler when the customer must wait for a check.
     */
    private static function review_requested() {
        $notice = isset($_GET[RGY_WiPay_Return::NOTICE]) && is_string($_GET[RGY_WiPay_Return::NOTICE]) ? sanitize_key(wp_unslash($_GET[RGY_WiPay_Return::NOTICE])) : ''; // phpcs:ignore WordPress.Security.NonceVerification
        return 'review' === $notice;
    }

    public function received_box($order_id) {
        self::$thankyou_ran = true;
        echo self::box(wc_get_order($order_id), self::review_requested()); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    }

    /**
     * When WooCommerce will not show the order, for example to a guest who
     * comes back after its time limit, the box is not drawn. The page text
     * still tells the customer not to pay again.
     */
    public function received_text($text) {
        if (self::$thankyou_ran || !self::review_requested()) {
            return $text;
        }
        return esc_html__('WiPay took your card payment. The store will check it before your order goes ahead. Please do not pay again.', 'revamped-wipay-woocommerce');
    }

    public function account_box($order_id) {
        // The order tracking page uses the same hook.
        if (function_exists('is_account_page') && is_account_page()) {
            echo self::box(wc_get_order($order_id)); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        }
    }

    /**
     * The customer's status box. Returns escaped HTML.
     */
    public static function box($order, $review = false) {
        $state = self::state($order, $review);
        if ('' === $state) {
            return '';
        }

        $action = '';
        if ('paid' === $state) {
            $title = __('Payment confirmed', 'revamped-wipay-woocommerce');
            $text  = __('WiPay confirmed your card payment.', 'revamped-wipay-woocommerce');
            if ('sandbox' === self::environment($order)) {
                $text .= ' ' . __('This was a test payment. No money was taken.', 'revamped-wipay-woocommerce');
            }
        } elseif ('review' === $state) {
            $title = __('Your payment is being checked', 'revamped-wipay-woocommerce');
            $text  = __('WiPay took your card payment. The store will check it before your order goes ahead. Please do not pay again.', 'revamped-wipay-woocommerce');
        } elseif (self::page_opened($order)) {
            // WiPay sends no confirmation of its own, so a customer who
            // closed the page after paying looks the same as one who did not pay.
            $title  = __('Payment not confirmed', 'revamped-wipay-woocommerce');
            $text   = __('WiPay has not confirmed a payment for this order. If you completed the payment, please contact the store before you pay again.', 'revamped-wipay-woocommerce');
            $action = '<a class="rgy-wipay-status__action button wp-element-button" href="' . esc_url($order->get_checkout_payment_url()) . '">' . esc_html__('Pay now', 'revamped-wipay-woocommerce') . '</a>';
        } else {
            $title  = __('Payment not completed', 'revamped-wipay-woocommerce');
            $text   = __('Your order is saved, but it has not been paid yet.', 'revamped-wipay-woocommerce');
            $action = '<a class="rgy-wipay-status__action button wp-element-button" href="' . esc_url($order->get_checkout_payment_url()) . '">' . esc_html__('Pay now', 'revamped-wipay-woocommerce') . '</a>';
        }

        return '<div class="rgy-wipay-status rgy-wipay-status--' . esc_attr($state) . '" role="status">'
            . self::icon('paid' === $state ? 'check' : ('review' === $state ? 'clock' : 'alert'), 'rgy-wipay-status__icon')
            . '<div class="rgy-wipay-status__body"><p class="rgy-wipay-status__title">' . esc_html($title) . '</p>'
            . '<p class="rgy-wipay-status__text">' . esc_html($text) . '</p></div>'
            . $action
            . '</div>';
    }

    /**
     * Checkout, order pay, order received and account pages. The styles take
     * their colours and fonts from the theme.
     */
    public function enqueue_front() {
        if ((function_exists('is_checkout') && is_checkout()) || (function_exists('is_account_page') && is_account_page())) {
            wp_enqueue_style('rgy-wipay', RGY_WIPAY_WC_URL . 'assets/css/wipay.css', array(), RGY_WIPAY_WC_VERSION);
        }
    }

    /**
     * Small line icons. They are decorative: the text next to them says the same.
     */
    public static function icon($name, $class) {
        $paths = array(
            'lock'  => '<rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
            'card'  => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 10h18M7 15h3"/>',
            'check' => '<circle cx="12" cy="12" r="9"/><path d="m8 12.5 2.5 2.5L16 9.5"/>',
            'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
            'alert' => '<circle cx="12" cy="12" r="9"/><path d="M12 7.5v5.5M12 16.5h.01"/>',
        );
        return '<svg class="' . esc_attr($class) . '" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $paths[$name] . '</svg>';
    }

    /* ---------------------------------------------------------------------
     * Staff
     * ------------------------------------------------------------------- */

    private static function order_screens() {
        $screens = array('shop_order');
        if (function_exists('wc_get_page_screen_id')) {
            $screens[] = wc_get_page_screen_id('shop-order');
        }
        return array_unique($screens);
    }

    /**
     * @param string           $screen
     * @param WP_Post|WC_Order $object The order, or its post with legacy order storage.
     */
    public function add_panel($screen, $object = null) {
        if (!in_array($screen, self::order_screens(), true)) {
            return;
        }
        $order = $object instanceof WC_Order ? $object : ($object instanceof WP_Post ? wc_get_order($object->ID) : null);
        if (!$order || ('rgy_wipay' !== $order->get_payment_method() && array() === self::all_payments($order) && !self::needs_check($order))) {
            return;
        }
        add_meta_box('rgy-wipay-payment', __('WiPay payment', 'revamped-wipay-woocommerce'), array($this, 'render_panel'), $screen, 'side', 'high');
    }

    public function enqueue_admin() {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ($screen && in_array($screen->id, self::order_screens(), true)) {
            wp_enqueue_style('rgy-wipay-order', RGY_WIPAY_WC_URL . 'assets/admin/order.css', array(), RGY_WIPAY_WC_VERSION);
        }
    }

    public function render_panel($object) {
        $order = $object instanceof WC_Order ? $object : wc_get_order($object->ID);
        if ($order) {
            echo self::panel($order); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        }
    }

    /**
     * The staff panel. Returns escaped HTML.
     */
    public static function panel($order) {
        $payments    = self::all_payments($order);
        $waiting     = self::unconfirmed($order);
        $transaction = self::transaction_id($order);
        $state       = self::state($order);
        $ours        = 'rgy_wipay' === $order->get_payment_method();

        if (count($payments) > 1) {
            $badge = array('warning', __('More than one payment', 'revamped-wipay-woocommerce'));
        } elseif (!$ours && array() !== $payments) {
            $badge = array('warning', __('Needs checking', 'revamped-wipay-woocommerce'));
        } elseif ('paid' === $state) {
            $badge = array('success', __('Paid', 'revamped-wipay-woocommerce'));
        } elseif ('review' === $state) {
            $badge = array('warning', __('Needs checking', 'revamped-wipay-woocommerce'));
        } elseif ('' !== $transaction || array() !== $payments) {
            $badge = array('neutral', __('Payment recorded', 'revamped-wipay-woocommerce'));
        } else {
            $badge = array('neutral', __('Not paid', 'revamped-wipay-woocommerce'));
        }

        $rows = array();
        $mode = self::environment($order);
        if ('' !== $mode) {
            $rows[] = array(__('Mode', 'revamped-wipay-woocommerce'), 'sandbox' === $mode ? __('Test (no money is taken)', 'revamped-wipay-woocommerce') : __('Live', 'revamped-wipay-woocommerce'), '');
        }
        if ('' === $transaction && 1 === count($payments)) {
            $transaction = $payments[0];
        }
        if ('' !== $transaction) {
            $rows[] = array(__('Transaction ID', 'revamped-wipay-woocommerce'), $transaction, 'code');
        }
        $sent = self::sent_amount($order);
        if ('' !== $sent) {
            // A card fee the customer pays is added by WiPay on top.
            $rows[] = array(__('Amount sent to WiPay', 'revamped-wipay-woocommerce'), $sent, '');
        }

        $rate  = (string) $order->get_meta(RGY_WiPay_Gateway::META_FX_RATE);
        $store = strtoupper((string) $order->get_meta(RGY_WiPay_Gateway::META_STORE_CURRENCY));
        $to    = strtoupper((string) $order->get_meta(RGY_WiPay_Gateway::META_SENT_CURRENCY));
        if (is_numeric($rate) && (float) $rate > 0 && preg_match('/^[A-Z]{3}$/', $store) && preg_match('/^[A-Z]{3}$/', $to) && $store !== $to) {
            /* translators: 1: store currency, 2: rate, 3: charge currency, such as 1 GYD = 0.004785 USD */
            $value   = sprintf(__('1 %1$s = %2$s %3$s', 'revamped-wipay-woocommerce'), $store, rtrim(rtrim(sprintf('%.8F', (float) $rate), '0'), '.'), $to);
            $fetched = absint($order->get_meta(RGY_WiPay_Gateway::META_FX_FETCHED_AT));
            $detail  = $fetched ? sprintf(
                /* translators: %s: date and time */
                __('Rate from %s', 'revamped-wipay-woocommerce'),
                wp_date(get_option('date_format') . ' ' . get_option('time_format'), $fetched)
            ) : '';
            $rows[] = array(__('Exchange rate', 'revamped-wipay-woocommerce'), $value, 'rate', $detail);
        }

        $attempts = $order->get_meta(RGY_WiPay_Gateway::META_ATTEMPTS);
        if (is_array($attempts) && count($attempts) > 1) {
            $rows[] = array(__('Payment pages opened', 'revamped-wipay-woocommerce'), (string) count($attempts), '');
        }

        $html  = '<div class="rgy-wipay-panel">';
        $html .= '<p class="rgy-wipay-panel__badge rgy-wipay-panel__badge--' . esc_attr($badge[0]) . '">' . esc_html($badge[1]) . '</p>';
        if (count($payments) > 1) {
            /* translators: %s: transaction IDs */
            $html .= '<p class="rgy-wipay-panel__warning">' . esc_html(sprintf(__('WiPay recorded these payments: %s. Check the order notes and refund any payment that is not needed.', 'revamped-wipay-woocommerce'), implode(', ', $payments))) . '</p>';
        } elseif (!$ours && array() !== $payments) {
            /* translators: 1: payment method, 2: transaction ID */
            $html .= '<p class="rgy-wipay-panel__warning">' . esc_html(sprintf(__('This order uses %1$s, but WiPay took a payment for it: %2$s. Refund it in WiPay if it is not needed.', 'revamped-wipay-woocommerce'), $order->get_payment_method_title() ? $order->get_payment_method_title() : $order->get_payment_method(), $payments[0])) . '</p>';
        } elseif (array() !== $waiting && self::needs_check($order)) {
            /* translators: %s: transaction ID */
            $html .= '<p class="rgy-wipay-panel__warning">' . esc_html(sprintf(__('WiPay took payment %s while the order was busy, so it is not recorded here. Check the WiPay dashboard, then complete the order, or refund the payment and set the order to Refunded.', 'revamped-wipay-woocommerce'), $waiting[0])) . '</p>';
        }
        if ($rows) {
            $html .= '<dl class="rgy-wipay-panel__list">';
            foreach ($rows as $row) {
                $value = 'code' === $row[2] ? '<code>' . esc_html($row[1]) . '</code>' : esc_html($row[1]);
                if (!empty($row[3])) {
                    $value .= '<span class="rgy-wipay-panel__detail">' . esc_html($row[3]) . '</span>';
                }
                $html .= '<div><dt>' . esc_html($row[0]) . '</dt><dd>' . $value . '</dd></div>';
            }
            $html .= '</dl>';
        }
        $html .= '<p class="rgy-wipay-panel__help">' . esc_html__('WiPay has no automatic refunds. Refund in your WiPay dashboard, then use "Refund manually" here.', 'revamped-wipay-woocommerce') . '</p>';
        if (current_user_can(RGY_WiPay_Admin::CAPABILITY)) {
            $html .= '<p class="rgy-wipay-panel__link"><a href="' . esc_url(RGY_WiPay_Admin::url()) . '">' . esc_html__('WiPay settings', 'revamped-wipay-woocommerce') . '</a></p>';
        }
        return $html . '</div>';
    }
}
