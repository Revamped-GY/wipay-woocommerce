<?php
/**
 * Customer status box and staff payment panel, against a running WordPress
 * and WooCommerce.
 *
 *   wp eval-file tests/integration/order-view-tests.php
 *
 * Use a disposable site only: the script creates orders.
 */

if (!defined('ABSPATH') || !class_exists('RGY_WiPay_Order_View')) {
    exit(1);
}
if ('local' !== wp_get_environment_type()) {
    fwrite(STDERR, "Run this only where WP_ENVIRONMENT_TYPE is local.\n");
    exit(1);
}

$failed = 0;
$total  = 0;
$check  = static function ($ok, $label) use (&$failed, &$total) {
    $total++;
    if (!$ok) {
        $failed++;
    }
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n";
};

$order = static function ($status, $tx = '', array $meta = array(), $method = 'rgy_wipay') {
    $o   = wc_create_order();
    $fee = new WC_Order_Item_Fee();
    $fee->set_name('Goods');
    $fee->set_total('1200.00');
    $fee->set_tax_status('none');
    $o->add_item($fee);
    $o->set_currency('GYD');
    $o->set_payment_method($method);
    $o->calculate_totals();
    $meta += array(
        RGY_WiPay_Gateway::META_ENVIRONMENT    => 'live',
        RGY_WiPay_Gateway::META_SENT_CURRENCY  => 'USD',
        RGY_WiPay_Gateway::META_STORE_CURRENCY => 'GYD',
        RGY_WiPay_Gateway::META_ORIGINAL_TOTAL => '6.00',
    );
    foreach ($meta as $key => $value) {
        $o->update_meta_data($key, $value);
    }
    if ('' !== $tx) {
        $o->update_meta_data(RGY_WiPay_Gateway::META_PAID_TRANSACTION_ID, $tx);
        $o->add_meta_data(RGY_WiPay_Gateway::META_KNOWN_PAYMENT, $tx);
        $o->set_transaction_id($tx);
    }
    $o->save();
    $o->set_status($status);
    $o->save();
    return wc_get_order($o->get_id());
};

// Customer box. The unsigned total and message on the return link are
// stored too, and must never be shown.
$paid = $order('processing', 'TX-PAID', array(
    RGY_WiPay_Gateway::META_CHARGED_TOTAL    => '600.00',
    RGY_WiPay_Gateway::META_RESPONSE_MESSAGE => 'Approved by the browser',
    RGY_WiPay_Gateway::META_ATTEMPTS         => array('TX-PAID' => array('total' => '6.00', 'currency' => 'USD', 'environment' => 'live')),
));
$box  = RGY_WiPay_Order_View::box($paid);
$check('paid' === RGY_WiPay_Order_View::state($paid), 'a paid WiPay order is paid');
$check(false !== strpos($box, 'rgy-wipay-status--paid') && false === strpos($box, '600'), 'the paid box shows no amount from the return link');
$check(false === strpos($box, 'No money was taken'), 'a live payment has no test note');

// The paid page's mode counts, not a later page opened in the other mode.
$test = $order('processing', 'TX-TEST', array(
    RGY_WiPay_Gateway::META_ENVIRONMENT => 'live',
    RGY_WiPay_Gateway::META_ATTEMPTS    => array('TX-TEST' => array('total' => '6.00', 'currency' => 'USD', 'environment' => 'sandbox')),
));
$check(false !== strpos(RGY_WiPay_Order_View::box($test), 'No money was taken'), 'a test payment says no money was taken');

$hold = $order('on-hold', 'TX-HOLD');
$check('review' === RGY_WiPay_Order_View::state($hold), 'an order on hold with a WiPay payment is being checked');
$check(false !== strpos(RGY_WiPay_Order_View::box($hold), 'Please do not pay again'), 'the review box asks the customer not to pay again');

$pending = $order('pending');
$box     = RGY_WiPay_Order_View::box($pending);
$check('unpaid' === RGY_WiPay_Order_View::state($pending), 'a pending order is unpaid');
$check(false !== strpos($box, esc_url($pending->get_checkout_payment_url())), 'the unpaid box links to the order payment page');

// Anyone can add the waiting address to an order. Without a WiPay payment
// on the order it changes nothing.
$busy = $order('pending');
$check('unpaid' === RGY_WiPay_Order_View::state($busy, true), 'the waiting address alone does not say WiPay took a payment');

// After the waiting link, the busy payment is kept as unconfirmed, so every
// later view still says it is being checked.
$waiting = $order('pending');
$waiting->add_meta_data(RGY_WiPay_Gateway::META_UNCONFIRMED, 'TX-WAIT');
$waiting->save();
$waiting = wc_get_order($waiting->get_id());
$check('review' === RGY_WiPay_Order_View::state($waiting) && false === strpos(RGY_WiPay_Order_View::box($waiting), 'Pay now'), 'a busy payment is being checked without the waiting link');
$check('review' === RGY_WiPay_Order_View::state($waiting, true), 'a busy payment is being checked with the waiting link');
$actions = wc_get_account_orders_actions($waiting);
$check(!isset($actions['pay']) && !isset($actions['cancel']) && isset(wc_get_account_orders_actions($pending)['pay']), 'WooCommerce offers no Pay or Cancel button while a payment waits for a check');
// WooCommerce must still see the order as unpaid, or Classic Checkout
// would complete it without a payment.
$check($waiting->needs_payment(), 'the waiting order still needs payment as far as WooCommerce is concerned');
$check(false !== strpos(RGY_WiPay_Order_View::instance()->failed_text('Declined.', $waiting), 'do not pay again') && 'Declined.' === RGY_WiPay_Order_View::instance()->failed_text('Declined.', $pending), 'the failed order text does not ask the customer to try again');

// Classic Checkout would reuse the waiting order for the same cart.
WC()->frontend_includes();
WC()->initialize_session();
WC()->initialize_cart();
$product = new WC_Product_Simple();
$product->set_name('Test goods');
$product->set_regular_price('10');
$product->save();
WC()->cart->empty_cart();
WC()->cart->add_to_cart($product->get_id());
$waiting->set_cart_hash(WC()->cart->get_cart_hash());
$waiting->save();
WC()->session->set('order_awaiting_payment', $waiting->get_id());
$errors = new WP_Error();
RGY_WiPay_Order_View::instance()->hold_checkout(array(), $errors);
$check($errors->has_errors(), 'Classic Checkout stops instead of reusing the waiting order');
WC()->session->set('order_awaiting_payment', $pending->get_id());
$errors = new WP_Error();
RGY_WiPay_Order_View::instance()->hold_checkout(array(), $errors);
$check(!$errors->has_errors(), 'an ordinary unpaid order goes through Classic Checkout');
// The order pay page sends the customer away before WooCommerce saves the
// payment method they chose; an ordinary order passes through.
$redirected = '';
$catch      = static function ($location) use (&$redirected) {
    $redirected = $location;
    throw new RuntimeException('redirect');
};
add_filter('wp_redirect', $catch, -100000);
try {
    RGY_WiPay_Order_View::instance()->hold_pay_page($waiting);
} catch (RuntimeException $e) {
    // Stands in for exit.
}
$waiting_redirect = $redirected;
$redirected       = '';
RGY_WiPay_Order_View::instance()->hold_pay_page($pending);
remove_filter('wp_redirect', $catch, -100000);
$check(false !== strpos($waiting_redirect, 'order-received') && '' === $redirected, 'the order pay page takes no payment for the waiting order only');
$thrown = static function ($o) {
    try {
        RGY_WiPay_Order_View::instance()->hold_store_api($o);
    } catch (Exception $e) {
        return 409 === $e->getCode() || 'rgy_wipay_payment_waiting' === $e->getErrorCode();
    }
    return false;
};
$check($thrown($waiting) && !$thrown($pending), 'the Checkout block takes no payment for the waiting order only');
// Placing the order in the Checkout block is refused before the order it
// would reuse is changed.
$place = static function ($o, $method = 'POST') {
    WC()->session->set('store_api_draft_order', $o->get_id());
    try {
        RGY_WiPay_Order_View::instance()->hold_store_api_checkout(WC()->customer, new WP_REST_Request($method, '/wc/store/v1/checkout'));
    } catch (Exception $e) {
        return true;
    }
    return false;
};
$check($place($waiting) && !$place($waiting, 'PUT') && !$place($pending), 'placing the waiting order in the Checkout block is refused first');
WC()->session->set('store_api_draft_order', $waiting->get_id());
$other_pay = new WP_REST_Request('POST', '/wc/store/v1/checkout/' . $pending->get_id());
$other_pay->set_param('id', $pending->get_id());
$refused = false;
try {
    RGY_WiPay_Order_View::instance()->hold_store_api_checkout(WC()->customer, $other_pay);
} catch (Exception $e) {
    $refused = true;
}
$check(!$refused, 'paying another order through the Store API is not refused');
WC()->session->set('store_api_draft_order', 0);
$gateway = new RGY_WiPay_Gateway();
wc_clear_notices();
$result = $gateway->process_payment($waiting->get_id());
$check('failure' === $result['result'], 'WiPay opens no new payment page for the waiting order');
wc_clear_notices();
WC()->cart->empty_cart();
WC()->session->set('order_awaiting_payment', 0);
$product->delete(true);
$check(array() === apply_filters('woocommerce_valid_order_statuses_for_cancel', array('pending', 'failed'), $waiting), 'the customer cannot cancel it either');
$check(false === apply_filters('woocommerce_cancel_unpaid_order', true, $waiting) && true === apply_filters('woocommerce_cancel_unpaid_order', true, $pending), 'WooCommerce does not cancel it for being unpaid');

// A paid order the store set back to Pending keeps its paid date.
$again = $order('completed', 'TX-FIRST');
$again->set_status('pending');
$again->add_meta_data(RGY_WiPay_Gateway::META_UNCONFIRMED, 'TX-AGAIN');
$again->save();
$check('review' === RGY_WiPay_Order_View::state(wc_get_order($again->get_id())), 'a busy payment on a reopened order is being checked');

// Staff refunded it in WiPay and set the order to Refunded.
$dropped = $order('pending');
$dropped->add_meta_data(RGY_WiPay_Gateway::META_UNCONFIRMED, 'TX-DROP');
$dropped->save();
$dropped = wc_get_order($dropped->get_id());
$dropped->set_status('refunded');
$dropped->save();
$dropped = wc_get_order($dropped->get_id());
$check('' === RGY_WiPay_Order_View::state($dropped) && array() === RGY_WiPay_Order_View::unconfirmed($dropped) && in_array('TX-DROP', RGY_WiPay_Order_View::payments($dropped), true), 'once the store deals with the order, the busy payment counts as recorded');
$dropped->set_status('pending');
$dropped->save();
$check('unpaid' === RGY_WiPay_Order_View::state(wc_get_order($dropped->get_id())), 'and the store can reopen the order for payment');

// A payment stopped part way, then the store held and reopened the order.
$half = $order('pending', '', array(RGY_WiPay_Gateway::META_IN_PROGRESS => 'TX-HALF4'));
$half->set_status('on-hold');
$half->save();
$half = wc_get_order($half->get_id());
$half->set_status('pending');
$half->save();
$half = wc_get_order($half->get_id());
$check('unpaid' === RGY_WiPay_Order_View::state($half) && in_array('TX-HALF4', RGY_WiPay_Order_View::payments($half), true), 'a payment stopped part way counts as recorded once the store moves the order on');

// WooCommerce cancelled the order while the customer was paying.
$late = $order('cancelled');
$late->add_meta_data(RGY_WiPay_Gateway::META_UNCONFIRMED, 'TX-LATE');
$late->save();
$check('review' === RGY_WiPay_Order_View::state(wc_get_order($late->get_id())), 'a payment on a cancelled order is being checked');

// Two tabs: one payment is busy while the other completes the order with
// a copy of it read before the busy payment was written.
$race  = $order('pending');
$early = wc_get_order($race->get_id());
$race->add_meta_data(RGY_WiPay_Gateway::META_UNCONFIRMED, 'TX-RB');
$race->save_meta_data();
$race = $early;
$race->update_meta_data(RGY_WiPay_Gateway::META_PAID_TRANSACTION_ID, 'TX-RA');
$race->add_meta_data(RGY_WiPay_Gateway::META_KNOWN_PAYMENT, 'TX-RA');
$race->set_transaction_id('TX-RA');
$race->set_status('processing');
$race->save();
$check(false !== strpos(RGY_WiPay_Order_View::panel(wc_get_order($race->get_id())), 'More than one payment'), 'a busy payment is kept when another payment completes the order');

$by_hand = $order('processing');
$check('' === RGY_WiPay_Order_View::state($by_hand, true), 'an old waiting link on an order accepted by hand shows nothing');

$other_half = $order('pending', '', array(RGY_WiPay_Gateway::META_IN_PROGRESS => 'TX-HALF3'), 'bacs');
global $wp_meta_boxes;
if (!function_exists('wc_get_page_screen_id')) {
    // Loaded in the admin area only.
    require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';
}
$screen = wc_get_page_screen_id('shop-order');
$wp_meta_boxes = array();
RGY_WiPay_Order_View::instance()->add_panel($screen, $other_half);
$check(isset($wp_meta_boxes[$screen]['side']['high']['rgy-wipay-payment']), 'the panel is added to another method\'s order when a WiPay payment stopped part way');
$panel = RGY_WiPay_Order_View::panel($waiting);
$check(false !== strpos($panel, 'Needs checking') && false !== strpos($panel, 'TX-WAIT'), 'staff see the busy payment and its ID');

$paid_waiting = $order('processing', 'TX-A');
$paid_waiting->add_meta_data(RGY_WiPay_Gateway::META_UNCONFIRMED, 'TX-B');
$paid_waiting->save();
$check(false !== strpos(RGY_WiPay_Order_View::panel(wc_get_order($paid_waiting->get_id())), 'TX-A, TX-B'), 'a busy second payment on a paid order is flagged with both IDs');

$stopped = $order('pending', '', array(RGY_WiPay_Gateway::META_IN_PROGRESS => 'TX-HALF'));
$check('review' === RGY_WiPay_Order_View::state($stopped), 'a payment stopped part way is being checked, not unpaid');
$check(false !== strpos(RGY_WiPay_Order_View::panel($stopped), 'Needs checking'), 'staff see a payment stopped part way as needing a check');

$stopped_failed = $order('failed', '', array(RGY_WiPay_Gateway::META_IN_PROGRESS => 'TX-HALF2'));
$check('review' === RGY_WiPay_Order_View::state($stopped_failed), 'a payment stopped part way on a failed order is being checked');
$left = $order('completed', 'TX-LEFT', array(RGY_WiPay_Gateway::META_IN_PROGRESS => 'TX-LEFT'));
$check(false === strpos(RGY_WiPay_Order_View::panel($left), 'Needs checking'), 'a mark left on an order the store completed is ignored');

// The store set a held order back to Pending for the customer to pay again.
$reopened = $order('pending', 'TX-OLD');
$check('unpaid' === RGY_WiPay_Order_View::state($reopened), 'a reopened order can be paid again');
$opened = $order('pending', '', array(RGY_WiPay_Gateway::META_ATTEMPTS => array('TX-OPEN' => array('total' => '6.00', 'currency' => 'USD', 'environment' => 'live'))));
$box    = RGY_WiPay_Order_View::box($opened);
$check(false !== strpos($box, 'Payment not confirmed') && false !== strpos($box, 'contact the store'), 'after a payment page was opened, the customer is told to ask before paying again');
$check(false !== strpos(RGY_WiPay_Order_View::box($pending), 'Payment not completed'), 'an order never sent to WiPay is simply not paid');

$check('paid' === RGY_WiPay_Order_View::state($paid, true), 'an old waiting link shows paid once the order is complete');
$twice_done = $order('completed', 'TX-D1');
$twice_done->add_meta_data(RGY_WiPay_Gateway::META_KNOWN_PAYMENT, 'TX-D2');
$twice_done->save();
$check('paid' === RGY_WiPay_Order_View::state(wc_get_order($twice_done->get_id()), true), 'an old waiting link shows the order as paid once the store completed it');
$refunded = $order('refunded', 'TX-REF');
$check('' === RGY_WiPay_Order_View::state($refunded, true), 'an old waiting link on a refunded order shows nothing');
$hold_link = $order('on-hold', 'TX-HOLD2');
$check('review' === RGY_WiPay_Order_View::state($hold_link, true), 'the waiting link on an order on hold is still being checked');

$failed_order = $order('failed');
$check('' === RGY_WiPay_Order_View::box($failed_order), 'a failed order is left to WooCommerce, which has its own Pay button');

$other = $order('processing', '', array(), 'bacs');
$check('' === RGY_WiPay_Order_View::box($other), 'another payment method shows nothing');
$check('' === RGY_WiPay_Order_View::box($other, true), 'the review address shows nothing without a WiPay payment');

$extra = $order('processing', 'TX-EXTRA', array(), 'bacs');
$check('review' === RGY_WiPay_Order_View::state($extra, true), 'a WiPay payment on an order paid another way is shown as being checked');
$stripe = $order('processing', '', array(), 'bacs');
$stripe->set_transaction_id('ch_123');
$stripe->add_meta_data(RGY_WiPay_Gateway::META_KNOWN_PAYMENT, 'TX-WIPAY');
$stripe->save();
$panel = RGY_WiPay_Order_View::panel(wc_get_order($stripe->get_id()));
$check(false !== strpos($panel, 'TX-WIPAY') && false === strpos($panel, 'ch_123') && false !== strpos($panel, 'Needs checking'), 'staff see the WiPay payment, not the other method\'s transaction');

$check('' === RGY_WiPay_Order_View::box(false), 'a missing order shows nothing');

// Values from WiPay are escaped.
$evil  = $order('processing', '<script>x</script>', array(RGY_WiPay_Gateway::META_RESPONSE_MESSAGE => '<img src=x onerror=alert(1)>'));
$panel = RGY_WiPay_Order_View::panel($evil);
$check(false === strpos($panel, '<script>') && false === strpos($panel, '<img'), 'the panel escapes the transaction ID and shows no return message');
$bad   = $order('processing', 'TX-BAD', array(RGY_WiPay_Gateway::META_ORIGINAL_TOTAL => '6.00"><b>', RGY_WiPay_Gateway::META_SENT_CURRENCY => 'US<b>'));
$check('' === RGY_WiPay_Order_View::sent_amount($bad), 'an amount that is not a number is not shown');

// Staff panel.
$panel = RGY_WiPay_Order_View::panel($paid);
$check(false !== strpos($panel, '>Paid<') && false !== strpos($panel, "6.00\u{00A0}USD") && false !== strpos($panel, 'TX-PAID'), 'the panel shows status, the signed amount and transaction');
$check(false === strpos($panel, '600') && false === strpos($panel, 'Approved by the browser'), 'the panel shows nothing from the unsigned return link');
$rate  = $order('processing', 'TX-RATE', array(RGY_WiPay_Gateway::META_FX_RATE => '0.004785', RGY_WiPay_Gateway::META_FX_FETCHED_AT => time()));
$check(false !== strpos(RGY_WiPay_Order_View::panel($rate), '1 GYD = 0.004785 USD'), 'the panel shows the exchange rate used');
$check(false !== strpos(RGY_WiPay_Order_View::panel($pending), 'Amount sent to WiPay'), 'an unpaid order shows the amount sent to WiPay');

// Without the box (a guest past WooCommerce's time limit), the page text
// still asks the customer not to pay again.
$_GET[RGY_WiPay_Return::NOTICE] = 'review';
$text = RGY_WiPay_Order_View::instance()->received_text('Thank you.');
$check(false !== strpos($text, 'Please do not pay again'), 'the waiting message shows when the box cannot be drawn');
ob_start();
RGY_WiPay_Order_View::instance()->received_box($hold->get_id());
ob_end_clean();
$check('Thank you.' === RGY_WiPay_Order_View::instance()->received_text('Thank you.'), 'the page text is left alone when the box was drawn');
unset($_GET[RGY_WiPay_Return::NOTICE]);

// The order tracking page uses the account hook, but shows no box.
ob_start();
RGY_WiPay_Order_View::instance()->account_box($pending->get_id());
$check('' === ob_get_clean(), 'the box is not drawn outside the account pages');

$twice = $order('processing', 'TX-ONE');
$twice->add_meta_data(RGY_WiPay_Gateway::META_KNOWN_PAYMENT, 'TX-TWO');
$twice->save();
$panel = RGY_WiPay_Order_View::panel(wc_get_order($twice->get_id()));
$check(false !== strpos($panel, 'More than one payment') && false !== strpos($panel, 'TX-ONE, TX-TWO'), 'two payments are flagged with both IDs');

// The panel is added to WiPay orders only, on the order screen.
$wp_meta_boxes = array();
RGY_WiPay_Order_View::instance()->add_panel($screen, $paid);
$check(isset($wp_meta_boxes[$screen]['side']['high']['rgy-wipay-payment']), 'the panel is added to a WiPay order');
$wp_meta_boxes = array();
RGY_WiPay_Order_View::instance()->add_panel($screen, $other);
$check(empty($wp_meta_boxes[$screen]), 'the panel is not added to another order');
RGY_WiPay_Order_View::instance()->add_panel('post', $paid);
$check(empty($wp_meta_boxes['post']), 'the panel is not added to other screens');

// The logo sits beside the method's name, so screen readers skip it.
$gateway = new RGY_WiPay_Gateway();
$check(false !== strpos($gateway->get_icon(), 'alt=""'), 'the checkout logo is not read out twice');

foreach (array($paid, $test, $hold, $pending, $busy, $waiting, $again, $dropped, $half, $late, $race, $by_hand, $other_half, $paid_waiting, $stopped, $stopped_failed, $left, $reopened, $opened, $twice_done, $refunded, $hold_link, $failed_order, $other, $extra, $stripe, $evil, $bad, $rate, $twice) as $o) {
    $o->delete(true);
}

echo "\n" . ($failed ? "$failed of $total checks failed." : "All $total checks passed.") . "\n";
exit($failed ? 1 : 0);
