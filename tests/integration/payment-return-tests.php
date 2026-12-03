<?php
/**
 * Payment return checks against a running WordPress and WooCommerce.
 *
 *   wp eval-file tests/integration/payment-return-tests.php
 *
 * Use a disposable site only: the script changes the WiPay settings and
 * creates orders. It calls the return address over HTTP, as a browser does.
 */

if (!defined('ABSPATH') || !class_exists('RGY_WiPay_Return')) {
    exit(1);
}
if ('local' !== wp_get_environment_type()) {
    fwrite(STDERR, "Run this only where WP_ENVIRONMENT_TYPE is local.\n");
    exit(1);
}

$GLOBALS['rgy_failed'] = 0;
$GLOBALS['rgy_total']  = 0;

function rgy_check($ok, $label) {
    $GLOBALS['rgy_total']++;
    if (!$ok) {
        $GLOBALS['rgy_failed']++;
    }
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n";
}

function rgy_settings(array $changes = array()) {
    update_option(RGY_WiPay_Settings::OPTION, array_merge(RGY_WiPay_Settings::defaults(), array(
        'enabled'             => 'yes',
        'environment'         => 'live',
        'account_number_live' => '5550001111',
        'api_key_live'        => 'live-test-key-0001',
        'charge_currency'     => 'usd',
        'debug_log'           => 'yes',
    ), $changes));
}

/**
 * An order as it stands after the customer was sent to WiPay.
 */
function rgy_order($tx, array $options = array()) {
    $options += array('total' => '1200.00', 'usd' => '6.00', 'env' => 'live', 'method' => 'rgy_wipay', 'attempts' => true, 'status' => 'pending');
    $order = wc_create_order();
    $fee   = new WC_Order_Item_Fee();
    $fee->set_name('Goods');
    $fee->set_total($options['total']);
    $fee->set_tax_status('none');
    $order->add_item($fee);
    $order->set_currency('GYD');
    $order->set_payment_method($options['method']);
    $order->calculate_totals();
    $order->update_meta_data(RGY_WiPay_Gateway::META_WIPAY_ORDER_ID, 'wc_' . $order->get_id());
    $order->update_meta_data(RGY_WiPay_Gateway::META_ORIGINAL_TOTAL, $options['usd']);
    $order->update_meta_data(RGY_WiPay_Gateway::META_SENT_CURRENCY, 'USD');
    $order->update_meta_data(RGY_WiPay_Gateway::META_STORE_CURRENCY, 'GYD');
    $order->update_meta_data(RGY_WiPay_Gateway::META_STORE_TOTAL, $options['total']);
    $order->update_meta_data(RGY_WiPay_Gateway::META_ENVIRONMENT, $options['env']);
    $order->update_meta_data(RGY_WiPay_Gateway::META_REQUEST_TRANSACTION_ID, $tx);
    $order->update_meta_data(RGY_WiPay_Gateway::META_RETURN_TS, time());
    if ($options['attempts']) {
        $order->update_meta_data(RGY_WiPay_Gateway::META_ATTEMPTS, array($tx => array(
            'total'          => $options['usd'],
            'currency'       => 'USD',
            'store_total'    => $options['total'],
            'store_currency' => 'GYD',
            'environment'    => $options['env'],
        )));
    }
    $order->set_status($options['status']);
    $order->save();
    return $order;
}

/**
 * Follow the return link. Values set to null are left out.
 */
function rgy_return($order, $tx, array $changes = array(), $age = 0, $key = 'live-test-key-0001', $usd = '6.00') {
    $ts    = time() - $age;
    $query = array_merge(array(
        'wc_order'       => $order->get_id(),
        'ts'             => $ts,
        'token'          => RGY_WiPay_Return::build_token($order->get_id(), $order->get_order_key(), $ts),
        'status'         => 'success',
        'transaction_id' => $tx,
        'total'          => $usd,
        'currency'       => 'USD',
        'order_id'       => 'wc_' . $order->get_id(),
        'message'        => '[1-R1]: Transaction is approved.',
        'hash'           => md5($tx . $usd . $key),
    ), $changes);
    $url      = add_query_arg(array_map('rawurlencode', array_filter($query, static function ($v) { return null !== $v; })), home_url('/wc-api/rgy_wipay_return/'));
    $response = wp_remote_get($url, array('redirection' => 0, 'timeout' => 60));
    clean_post_cache($order->get_id());
    wp_cache_flush();
    return is_wp_error($response) ? '' : (string) wp_remote_retrieve_header($response, 'location');
}

function rgy_fresh($order) {
    return wc_get_order($order->get_id());
}

function rgy_notes($order) {
    return implode("\n", wp_list_pluck(wc_get_order_notes(array('order_id' => $order->get_id())), 'content'));
}

$rgy_owner = get_users(array('role' => 'administrator', 'number' => 1, 'fields' => 'ids'))[0];
$run       = strtoupper(wp_generate_password(6, false, false));
rgy_settings();

// A genuine payment, then the same link again.
$order    = rgy_order("T{$run}1");
$location = rgy_return($order, "T{$run}1");
rgy_check(rgy_fresh($order)->is_paid() && false !== strpos($location, 'order-received'), 'A genuine payment marks the order paid.');
rgy_check("T{$run}1" === rgy_fresh($order)->get_transaction_id(), 'The WiPay transaction ID is stored on the order.');
$notes = rgy_notes($order);
rgy_return($order, "T{$run}1");
rgy_check($notes === rgy_notes($order), 'Opening the link again changes nothing.');
rgy_return($order, "T{$run}1", array('status' => 'failed'));
rgy_check(rgy_fresh($order)->is_paid(), 'A failed status cannot undo a paid order.');
$rows = rgy_fresh($order)->get_order_item_totals();
rgy_check("T{$run}1" === ($rows['rgy_wipay_transaction']['value'] ?? ''), 'The customer sees the transaction ID.');

// The shop refunds or cancels a paid order, and the customer reopens the link.
rgy_fresh($order)->update_status('refunded');
rgy_return($order, "T{$run}1");
rgy_return($order, "T{$run}1", array('status' => 'failed'));
rgy_check('refunded' === rgy_fresh($order)->get_status(), 'A refunded order stays refunded.');
$order = rgy_order("T{$run}2");
rgy_return($order, "T{$run}2");
rgy_fresh($order)->update_status('cancelled');
rgy_return($order, "T{$run}2");
rgy_check('cancelled' === rgy_fresh($order)->get_status(), 'A paid order the shop cancelled is not revived.');

// Forged links.
$order  = rgy_order("T{$run}3");
$before = rgy_notes($order);
rgy_return($order, "T{$run}3", array('token' => str_repeat('a', 64)));
rgy_return($order, "T{$run}3", array('token' => null));
rgy_check('pending' === rgy_fresh($order)->get_status() && $before === rgy_notes($order), 'A forged or missing token changes nothing and writes no note.');
rgy_return($order, "T{$run}3", array('hash' => md5('guess')));
rgy_return($order, "T{$run}3", array('hash' => null));
rgy_check('failed' === rgy_fresh($order)->get_status() && false !== strpos(rgy_notes($order), "T{$run}3"), 'A wrong or missing hash fails the order and the note names the transaction.');
rgy_return($order, "T{$run}3", array('transaction_id' => "T{$run}X", 'hash' => md5("T{$run}X" . '6.00' . 'live-test-key-0001')));
rgy_check(!rgy_fresh($order)->is_paid(), 'A transaction that was not opened for the order is refused.');
rgy_return($order, "T{$run}3", array('total' => '1.00'));
rgy_check(!rgy_fresh($order)->is_paid(), 'A lower total is refused.');
rgy_return($order, "T{$run}3", array('currency' => 'TTD'));
rgy_check(!rgy_fresh($order)->is_paid(), 'Another currency is refused.');
rgy_return($order, "T{$run}3", array('order_id' => 'wc_1'));
rgy_check(!rgy_fresh($order)->is_paid(), 'Another WiPay order ID is refused.');
rgy_return($order, "T{$run}3");
rgy_check(rgy_fresh($order)->is_paid(), 'The genuine return still works afterwards.');

// One transaction, two orders.
$second = rgy_order("T{$run}3");
rgy_return($second, "T{$run}3");
rgy_check('on-hold' === rgy_fresh($second)->get_status(), 'A transaction that paid another order puts this one on hold.');

// Two payment pages for one order: the customer pays on the first.
$order    = rgy_order("T{$run}4A");
$attempts = $order->get_meta(RGY_WiPay_Gateway::META_ATTEMPTS);
$attempts["T{$run}4B"] = array('total' => '6.00') + $attempts["T{$run}4A"];
$order->update_meta_data(RGY_WiPay_Gateway::META_ATTEMPTS, $attempts);
$order->update_meta_data(RGY_WiPay_Gateway::META_REQUEST_TRANSACTION_ID, "T{$run}4B");
$order->save();
rgy_return($order, "T{$run}4A");
rgy_check(rgy_fresh($order)->is_paid(), 'A payment made on an earlier payment page is accepted.');
rgy_return($order, "T{$run}4B");
rgy_check(false !== strpos(rgy_notes($order), 'another payment'), 'A second payment for the order is reported to the shop.');

// The order total went up after the payment page was opened.
$order = rgy_order("T{$run}5");
$fee   = new WC_Order_Item_Fee();
$fee->set_name('More goods');
$fee->set_total('5000');
$fee->set_tax_status('none');
$order->add_item($fee);
$order->calculate_totals();
$order->save();
rgy_return($order, "T{$run}5");
rgy_check('on-hold' === rgy_fresh($order)->get_status(), 'A payment for less than the current total goes on hold.');

// The order total went down.
$order = rgy_order("T{$run}5L");
$order->update_meta_data(RGY_WiPay_Gateway::META_ATTEMPTS, array("T{$run}5L" => array('total' => '6.00', 'currency' => 'USD', 'store_total' => '1500.00', 'store_currency' => 'GYD', 'environment' => 'live')));
$order->save();
rgy_return($order, "T{$run}5L");
rgy_check(rgy_fresh($order)->is_paid() && false !== strpos(rgy_notes($order), 'Refund the difference'), 'A payment for more than the current total is noted.');

// The shop set a paid order back to Pending.
$order = rgy_order("T{$run}6A");
rgy_return($order, "T{$run}6A");
$again = rgy_fresh($order);
$again->update_meta_data(RGY_WiPay_Gateway::META_ATTEMPTS, $again->get_meta(RGY_WiPay_Gateway::META_ATTEMPTS) + array("T{$run}6B" => array('total' => '6.00', 'currency' => 'USD', 'store_total' => '1200.00', 'store_currency' => 'GYD', 'environment' => 'live')));
$again->set_status('pending');
$again->save();
rgy_return($order, "T{$run}6A");
rgy_check('pending' === rgy_fresh($order)->get_status(), 'The old payment does not pay a reopened order again.');
rgy_return($order, "T{$run}6B");
rgy_check(rgy_fresh($order)->is_paid() && "T{$run}6B" === rgy_fresh($order)->get_transaction_id(), 'A new payment pays a reopened order.');
rgy_fresh($order)->update_status('pending');
rgy_return($order, "T{$run}6A");
rgy_return($order, "T{$run}6B");
rgy_check('pending' === rgy_fresh($order)->get_status(), 'Neither payment counts again when the order is reopened twice.');

// The shop marked the order paid by hand first.
$order = rgy_order("T{$run}6C");
rgy_fresh($order)->update_status('completed');
rgy_return($order, "T{$run}6C");
rgy_check('completed' === rgy_fresh($order)->get_status() && "T{$run}6C" === rgy_fresh($order)->get_transaction_id() && false !== strpos(rgy_notes($order), 'paid twice'), 'A payment for an order marked paid by hand is recorded.');
rgy_fresh($order)->update_status('cancelled');
rgy_return($order, "T{$run}6C");
rgy_check('cancelled' === rgy_fresh($order)->get_status(), 'It does not revive the order after the shop cancels it.');

// A request that died after the order details were saved.
$order = rgy_order("T{$run}6G");
$order->add_meta_data(RGY_WiPay_Gateway::META_KNOWN_PAYMENT, "T{$run}6G");
$order->update_meta_data(RGY_WiPay_Gateway::META_PAID_TRANSACTION_ID, "T{$run}6G");
$order->update_meta_data(RGY_WiPay_Gateway::META_IN_PROGRESS, "T{$run}6G");
$order->set_transaction_id("T{$run}6G");
$order->save();
rgy_return($order, "T{$run}6G");
rgy_check(rgy_fresh($order)->is_paid() && '' === rgy_fresh($order)->get_meta(RGY_WiPay_Gateway::META_IN_PROGRESS), 'An interrupted payment is completed when the link is opened again.');

// A payment noted on one order cannot pay another.
$first = rgy_order("T{$run}6H", array('method' => 'bacs'));
rgy_return($first, "T{$run}6H");
$order = rgy_order("T{$run}6H");
rgy_return($order, "T{$run}6H");
rgy_check('on-hold' === rgy_fresh($order)->get_status() && !rgy_fresh($order)->get_date_paid(), 'A payment noted on one order cannot pay another.');

// Trashed.
$order = rgy_order("T{$run}6D");
rgy_fresh($order)->delete(false);
rgy_return($order, "T{$run}6D");
rgy_check('trash' === rgy_fresh($order)->get_status() && false === strpos(rgy_notes($order), 'payment completed') && false !== strpos(rgy_notes($order), "T{$run}6D"), 'A payment for a trashed order is noted and not called complete.');

// Two payments for one order at the same moment.
$order    = rgy_order("T{$run}6E");
$attempts = $order->get_meta(RGY_WiPay_Gateway::META_ATTEMPTS);
$attempts["T{$run}6F"] = $attempts["T{$run}6E"];
$order->update_meta_data(RGY_WiPay_Gateway::META_ATTEMPTS, $attempts);
$order->save();
$ts    = time();
$multi = curl_multi_init();
$calls = array();
foreach (array('6E', '6F', '6E', '6F') as $suffix) {
    $call = curl_init(add_query_arg(array(
        'wc_order'       => $order->get_id(),
        'ts'             => $ts,
        'token'          => RGY_WiPay_Return::build_token($order->get_id(), $order->get_order_key(), $ts),
        'status'         => 'success',
        'transaction_id' => "T{$run}{$suffix}",
        'total'          => '6.00',
        'hash'           => md5("T{$run}{$suffix}" . '6.00' . 'live-test-key-0001'),
    ), home_url('/wc-api/rgy_wipay_return/')));
    curl_setopt($call, CURLOPT_RETURNTRANSFER, true);
    curl_multi_add_handle($multi, $call);
    $calls[] = $call;
}
do {
    curl_multi_exec($multi, $running);
    curl_multi_select($multi, 1);
} while ($running);
wp_cache_flush();
rgy_check(rgy_fresh($order)->is_paid() && 1 === substr_count(rgy_notes($order), 'payment completed') && 1 === substr_count(rgy_notes($order), 'another payment'), 'Two payments at once: one completes the order and one is reported.');

// Late returns.
$order = rgy_order("T{$run}6");
rgy_return($order, "T{$run}6", array(), 5 * HOUR_IN_SECONDS);
rgy_check('on-hold' === rgy_fresh($order)->get_status() && "T{$run}6" === rgy_fresh($order)->get_transaction_id(), 'A genuine payment on an expired link goes on hold with its transaction ID.');
$order = rgy_order("T{$run}7");
rgy_return($order, "T{$run}7", array('status' => 'failed'), 5 * HOUR_IN_SECONDS);
rgy_check('pending' === rgy_fresh($order)->get_status(), 'An expired link cannot fail an order.');

// A declined card, then a second try.
$order    = rgy_order("T{$run}8");
$location = rgy_return($order, "T{$run}8", array('status' => 'failed', 'message' => '<script>alert(1)</script>Declined', 'hash' => null));
rgy_check('failed' === rgy_fresh($order)->get_status() && false === strpos(rgy_notes($order), '<script'), 'A declined card fails the order and the note holds no markup.');
rgy_check(false !== strpos($location, wc_get_checkout_url()), 'The customer goes back to the checkout.');

// Other payment methods and test payments.
$order = rgy_order("T{$run}9", array('method' => 'bacs'));
rgy_return($order, "T{$run}9", array('status' => 'failed'));
rgy_return($order, "T{$run}9", array('hash' => 'x'));
rgy_check('pending' === rgy_fresh($order)->get_status(), 'A failed return leaves an order with another payment method alone.');
rgy_return($order, "T{$run}9");
rgy_check('on-hold' === rgy_fresh($order)->get_status() && 1 === substr_count(rgy_notes($order), "T{$run}9"), 'A genuine payment after the method changed puts the order on hold.');
$notes = rgy_notes($order);
rgy_return($order, "T{$run}9");
rgy_check($notes === rgy_notes($order), 'It is reported once.');
$again = rgy_fresh($order);
$again->set_payment_method('rgy_wipay');
$again->set_status('pending');
$again->save();
rgy_return($order, "T{$run}9");
rgy_check('pending' === rgy_fresh($order)->get_status(), 'It does not pay the order after the shop reopens it.');
$order = rgy_order("T{$run}10", array('env' => 'sandbox'));
rgy_return($order, "T{$run}10", array(), 0, '123');
rgy_check(!rgy_fresh($order)->is_paid(), 'A test payment is refused while the store is live.');
rgy_settings(array('environment' => 'sandbox'));
rgy_return($order, "T{$run}10", array(), 0, '123');
rgy_check(rgy_fresh($order)->is_paid() && false !== strpos(rgy_notes($order), 'test payment'), 'A test payment works in Test mode and the note says so.');

// No key saved.
rgy_settings(array('api_key_live' => ''));
$order = rgy_order("T{$run}11");
rgy_return($order, "T{$run}11", array(), 0, '');
rgy_check(!rgy_fresh($order)->is_paid(), 'Nothing is accepted without a saved live API key.');
rgy_settings();

// Orders sent to WiPay by version 1.3.0.
$order = rgy_order("T{$run}12", array('attempts' => false));
rgy_return($order, "T{$run}12");
rgy_check(rgy_fresh($order)->is_paid(), 'An order opened before the update is still completed.');

// Another request holds the order.
$order = rgy_order("T{$run}12B");
$lock  = RGY_WiPay_Return::lock_order($order->get_id());
$page  = rgy_return($order, "T{$run}12B");
rgy_check('' === $page && !rgy_fresh($order)->is_paid() && false === strpos(rgy_notes($order), "T{$run}12B"), 'A busy order shows a page that tries again.');
$page = rgy_return($order, "T{$run}12B", array('rgy_try' => 4));
rgy_check(false !== strpos($page, 'rgy_wipay_notice=review') && false !== strpos(rgy_notes($order), "T{$run}12B"), 'After the last try the payment is noted.');
rgy_check(array("T{$run}12B") === RGY_WiPay_Order_View::unconfirmed(rgy_fresh($order)) && 'review' === RGY_WiPay_Order_View::state(rgy_fresh($order)), 'Every later view of the busy order says the payment is being checked.');
rgy_return($order, "T{$run}12B", array('rgy_try' => 4));
rgy_check(1 === substr_count(rgy_notes($order), "T{$run}12B"), 'Opening the last try again adds no second note.');
rgy_check(!isset(wc_get_account_orders_actions(rgy_fresh($order))['pay']), 'WooCommerce does not offer to pay the busy order again.');
$page = rgy_return($order, "T{$run}12C", array('status' => 'failed', 'rgy_try' => 4));
rgy_check(false === strpos($page, 'rgy_wipay_notice=review'), 'A declined payment on a busy order is not shown as taken.');
RGY_WiPay_Return::unlock($lock);
rgy_return($order, "T{$run}12B");
rgy_check(rgy_fresh($order)->is_paid(), 'The same link completes the order once it is free.');
rgy_check(array() === RGY_WiPay_Order_View::unconfirmed(rgy_fresh($order)) && 'paid' === RGY_WiPay_Order_View::state(rgy_fresh($order)), 'Once recorded, the payment no longer waits for a check.');

// Too many tries.
$order = rgy_order("T{$run}13");
for ($i = 0; $i < 21; $i++) {
    rgy_return($order, "T{$run}13", array('status' => 'success', 'hash' => 'x'));
}
rgy_return($order, "T{$run}13");
rgy_check(!rgy_fresh($order)->is_paid(), 'Repeated tries on one order are limited.');

// Who is offered WiPay.
$gateway = new RGY_WiPay_Gateway();
wp_set_current_user(0);
rgy_check($gateway->is_available(), 'Customers are offered WiPay in Live mode.');
rgy_settings(array('environment' => 'sandbox'));
$gateway = new RGY_WiPay_Gateway();
rgy_check(!$gateway->is_available(), 'Customers are not offered WiPay in Test mode.');
wp_set_current_user($rgy_owner);
rgy_check($gateway->is_available(), 'Store staff are offered WiPay in Test mode.');
wp_set_current_user(0);
rgy_settings(array('environment' => 'sandbox', 'sandbox_visibility' => 'everyone'));
$gateway = new RGY_WiPay_Gateway();
rgy_check($gateway->is_available(), 'Everyone is offered WiPay in Test mode when the store chooses that.');
rgy_settings(array('charge_currency' => 'store'));
$gateway = new RGY_WiPay_Gateway();
rgy_check(!$gateway->is_available(), 'WiPay is hidden when it cannot charge the store currency.');

// Daily clean-up of unpaid orders.
rgy_settings();
$old = rgy_order("T{$run}14");
$old->set_date_created(time() - 6 * HOUR_IN_SECONDS);
$old->update_meta_data(RGY_WiPay_Gateway::META_RETURN_TS, time() - 6 * HOUR_IN_SECONDS);
$old->save();
$retry = rgy_order("T{$run}15");
$retry->set_date_created(time() - 6 * HOUR_IN_SECONDS);
$retry->save();
$held = rgy_order("T{$run}15B");
$held->set_date_created(time() - 6 * HOUR_IN_SECONDS);
$held->update_meta_data(RGY_WiPay_Gateway::META_RETURN_TS, time() - 6 * HOUR_IN_SECONDS);
$held->add_meta_data(RGY_WiPay_Gateway::META_UNCONFIRMED, "T{$run}15B");
$held->save();
rgy_wipay_do_cleanup_pending_orders();
rgy_check('pending' === rgy_fresh($held)->get_status(), 'An old order with a payment waiting for a check is kept.');
rgy_check(false === apply_filters('woocommerce_cancel_unpaid_order', true, rgy_fresh($held)), 'WooCommerce does not cancel it for being unpaid.');
rgy_check('cancelled' === rgy_fresh($old)->get_status(), 'An abandoned order is cancelled.');
rgy_check('pending' === rgy_fresh($retry)->get_status(), 'An old order with a new payment page is kept.');

// Opening WiPay, with WiPay's answer replaced.
$order     = rgy_order("T{$run}16", array('attempts' => false));
$paid_tx   = '';
$fake_page = static function ($answer, $args, $url) use ($order, $run, &$paid_tx) {
    if (false === strpos($url, 'wipayfinancial.com')) {
        return $answer;
    }
    if ('' !== $paid_tx) {
        wc_get_order($order->get_id())->payment_complete($paid_tx);
    }
    return array('headers' => array(), 'cookies' => array(), 'response' => array('code' => 200, 'message' => 'OK'), 'body' => wp_json_encode(array('url' => 'https://gy.wipayfinancial.com/pay', 'transaction_id' => "T{$run}17")));
};
add_filter('pre_http_request', $fake_page, 10, 3);
rgy_settings(array('charge_currency' => 'usd'));
$gateway = new RGY_WiPay_Gateway();
$result  = $gateway->process_payment($order->get_id());
$stored  = rgy_fresh($order)->get_meta(RGY_WiPay_Gateway::META_ATTEMPTS);
rgy_check('https://gy.wipayfinancial.com/pay' === $result['redirect'] && isset($stored["T{$run}17"]), 'Opening WiPay stores the transaction on the order.');
$paid_tx = "T{$run}18";
$result  = $gateway->process_payment($order->get_id());
rgy_check(rgy_fresh($order)->is_paid() && false !== strpos($result['redirect'], 'order-received'), 'An order paid while WiPay answers stays paid.');
remove_filter('pre_http_request', $fake_page, 10);

// WooCommerce's REST API.
wp_set_current_user($rgy_owner);
$answer = rest_do_request(new WP_REST_Request('GET', '/wc/v3/payment_gateways/rgy_wipay'));
rgy_check(200 === $answer->get_status() && false === strpos(wp_json_encode($answer->get_data()), 'live-test-key'), 'The REST API does not return the saved API key.');
$write = new WP_REST_Request('PUT', '/wc/v3/payment_gateways/rgy_wipay');
$write->set_body_params(array('settings' => array('api_key_live' => '', 'title' => 'Card')));
rest_do_request($write);
$stored = RGY_WiPay_Settings::all();
rgy_check('live-test-key-0001' === $stored['api_key_live'] && 'Card' === $stored['title'], 'Writing the settings back through the REST API keeps the key.');

echo $GLOBALS['rgy_total'] - $GLOBALS['rgy_failed'] . ' of ' . $GLOBALS['rgy_total'] . " checks passed.\n";
exit($GLOBALS['rgy_failed'] ? 1 : 0);
