<?php
/**
 * Settings and USD total checks without WordPress. Run with: php tests/run-settings-tests.php
 */

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');

function __($text, $domain = '') { return $text; }
function apply_filters(string $hook, $value) { return $value; }
function sanitize_text_field($t) { return trim(strip_tags((string) $t)); }
function wp_kses_post($h) { return strip_tags((string) $h, '<a><b><strong><em>'); }
function wp_parse_url(string $url, int $component = -1) { return parse_url($url, $component); }
class WC_Payment_Gateway {}

require dirname(__DIR__) . '/includes/class-rgy-wipay-settings.php';
require dirname(__DIR__) . '/includes/class-rgy-wipay-gateway.php';

$tests = 0;
$failures = 0;
function check(bool $ok, string $message): void {
    global $tests, $failures;
    $tests++;
    if (!$ok) {
        $failures++;
        fwrite(STDERR, "FAIL: {$message}\n");
    }
}

$saved = array_merge(RGY_WiPay_Settings::defaults(), array('account_number_live' => '555', 'api_key_live' => 'kept%41<key>'));
$form  = array_merge($saved, array('api_key_live' => '', 'api_key_sandbox' => '', 'fx_cache_minutes' => '60'));

list($clean, $errors) = RGY_WiPay_Settings::validate($form, $saved);
check(array() === $errors && $clean === $saved, 'A form saved without changes keeps every value, API keys included.');

list($clean) = RGY_WiPay_Settings::validate(array('api_key_live' => ' new<key>%42&x ') + $form, $saved);
check('new<key>%42&x' === $clean['api_key_live'], 'A new API key is stored exactly, without outer spaces.');
list($clean) = RGY_WiPay_Settings::validate(array('api_key_live_clear' => 'yes') + $form, $saved);
check('' === $clean['api_key_live'], 'A saved API key can be removed.');
list($clean, $errors) = RGY_WiPay_Settings::validate(array('api_key_live' => "a\nb") + $form, $saved);
check(isset($errors['api_key_live']) && 'kept%41<key>' === $clean['api_key_live'], 'A key with a line break is refused and the saved key stays.');

$bad = array(
    'title'               => '  ',
    'environment'         => 'other',
    'country'             => '../x',
    'account_number_live' => '12;34',
    'fx_cache_minutes'    => '2',
    'origin'              => 'two words',
    'api_base_url'        => 'https://example.com',
);
foreach ($bad as $key => $value) {
    list($clean, $errors) = RGY_WiPay_Settings::validate(array($key => $value) + $form, $saved);
    check(array($key) === array_keys($errors) && $clean[$key] === $saved[$key], "A bad value for {$key} is refused and the saved one stays.");
}
list($clean, $errors) = RGY_WiPay_Settings::validate(array('title' => array('x')) + $form, $saved);
check(isset($errors['title']), 'A list in place of text is refused.');
list($clean) = RGY_WiPay_Settings::validate(array('account_number_live' => ' 123 456 ', 'unknown' => 'x') + $form, $saved);
check('123456' === $clean['account_number_live'] && !isset($clean['unknown']), 'Spaces are removed from account numbers and unknown fields are dropped.');

$old = array('origin' => 'my shop', 'fx_cache_minutes' => 9999, 'api_base_url' => 'https://proxy.example', 'account_number_live' => '12.3') + $saved;
list($clean, $errors) = RGY_WiPay_Settings::validate(array_map('strval', $old), $old);
check(array() === $errors && 1440 === $clean['fx_cache_minutes'] && 'my shop' === $clean['origin'], 'Values saved by an older version do not block saving.');

check('https://tt.wipayfinancial.com' === RGY_WiPay_Settings::trusted_api_base(' https://TT.wipayfinancial.com/ '), 'A WiPay address is accepted.');
foreach (array('http://tt.wipayfinancial.com', 'https://wipayfinancial.com.evil.example', 'https://evilwipayfinancial.com', 'https://a@tt.wipayfinancial.com', 'https://tt.wipayfinancial.com:8443', 'https://tt.wipayfinancial.com/?x=1', 'https://evil.example\\.wipayfinancial.com', 'javascript:alert(1)', '') as $url) {
    check('' === RGY_WiPay_Settings::trusted_api_base($url), 'Refused as a WiPay address: ' . ('' === $url ? '(empty)' : $url));
}

$live = array_merge($saved, array('enabled' => 'yes', 'environment' => 'live'));
check('currency' === RGY_WiPay_Settings::blocker($live, 'GYD'), 'GYD cannot be charged without conversion.');
check('' === RGY_WiPay_Settings::blocker(array('charge_currency' => 'usd') + $live, 'GYD'), 'GYD can be charged in US dollars.');
check('' === RGY_WiPay_Settings::blocker($live, 'TTD'), 'TTD is charged as it is.');
check('key' === RGY_WiPay_Settings::blocker(array('api_key_live' => '') + $live, 'USD'), 'Live mode needs an API key.');
check('account' === RGY_WiPay_Settings::blocker(array('account_number_live' => '') + $live, 'USD'), 'Live mode needs an account number.');
check('disabled' === RGY_WiPay_Settings::blocker($saved, 'USD'), 'WiPay is off until it is switched on.');

check(48.0 === RGY_WiPay_Gateway::usd_total(10000, 1 / 209.07), 'USD totals are rounded up to a whole dollar.');
check(5.0 === RGY_WiPay_Gateway::usd_total(1000, 0.005), 'An exact USD total is not rounded up again.');
check(1.0 === RGY_WiPay_Gateway::usd_total(1, 0.005), 'The smallest charge is one dollar.');

if ($failures > 0) {
    fwrite(STDERR, "{$failures} of {$tests} settings tests failed.\n");
    exit(1);
}
fwrite(STDOUT, "All {$tests} settings tests passed.\n");
