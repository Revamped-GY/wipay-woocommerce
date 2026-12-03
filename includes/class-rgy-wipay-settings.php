<?php
/**
 * Gateway settings: defaults, choices and validation.
 *
 * The settings stay in WooCommerce's own option, so the gateway, the REST API
 * and the settings page all read the same values.
 *
 * @package Revamped_WiPay_WooCommerce
 */

if (!defined('ABSPATH')) {
    exit;
}

final class RGY_WiPay_Settings {

    const OPTION = 'woocommerce_rgy_wipay_settings';
    const API_DOMAIN = 'wipayfinancial.com';
    const SANDBOX_ACCOUNT = '1234567890';
    const SANDBOX_KEY = '123';

    public static function defaults() {
        return array(
            'enabled'                => 'no',
            'title'                  => __('Credit or Debit Card (WiPay)', 'revamped-wipay-woocommerce'),
            'description'            => __('You will pay by card on WiPay\'s secure page.', 'revamped-wipay-woocommerce'),
            'environment'            => 'sandbox',
            'sandbox_visibility'     => 'staff',
            'country'                => 'gy',
            'api_base_url'           => '',
            'account_number_live'    => '',
            'api_key_live'           => '',
            'account_number_sandbox' => self::SANDBOX_ACCOUNT,
            'api_key_sandbox'        => self::SANDBOX_KEY,
            'fee_structure'          => 'merchant_absorb',
            'charge_currency'        => 'store',
            'fx_cache_minutes'       => 60,
            'avs'                    => 'no',
            'origin'                 => 'revamped-gy-woocommerce',
            'card_type'              => '',
            'debug_log'              => 'no',
        );
    }

    /**
     * Saved settings with a default for every missing key.
     */
    public static function all() {
        $saved = get_option(self::OPTION, array());
        return array_merge(self::defaults(), is_array($saved) ? $saved : array());
    }

    /**
     * Allowed values for every setting with a fixed list.
     */
    public static function choices() {
        return array(
            'environment' => array(
                'sandbox' => __('Test', 'revamped-wipay-woocommerce'),
                'live'    => __('Live', 'revamped-wipay-woocommerce'),
            ),
            'sandbox_visibility' => array(
                'staff'    => __('Only store staff', 'revamped-wipay-woocommerce'),
                'everyone' => __('Everyone', 'revamped-wipay-woocommerce'),
            ),
            'country' => array(
                'gy' => __('Guyana', 'revamped-wipay-woocommerce'),
                'tt' => __('Trinidad and Tobago', 'revamped-wipay-woocommerce'),
                'jm' => __('Jamaica', 'revamped-wipay-woocommerce'),
                'bb' => __('Barbados', 'revamped-wipay-woocommerce'),
            ),
            'fee_structure' => array(
                'merchant_absorb' => __('You pay the fee', 'revamped-wipay-woocommerce'),
                'customer_pay'    => __('The customer pays the fee', 'revamped-wipay-woocommerce'),
                'split'           => __('Split the fee', 'revamped-wipay-woocommerce'),
            ),
            'charge_currency' => array(
                'store' => __('Store currency', 'revamped-wipay-woocommerce'),
                'usd'   => __('US dollars', 'revamped-wipay-woocommerce'),
            ),
            'card_type' => array(
                ''           => __('Let the customer choose', 'revamped-wipay-woocommerce'),
                'visa'       => __('Visa', 'revamped-wipay-woocommerce'),
                'mastercard' => __('Mastercard', 'revamped-wipay-woocommerce'),
            ),
        );
    }

    /**
     * Check submitted values against the saved ones.
     *
     * An empty API key keeps the saved key, because saved keys are never sent
     * to the browser. A key is removed with api_key_live_clear or
     * api_key_sandbox_clear.
     *
     * @param array $input   Unslashed form values.
     * @param array $current Saved settings.
     * @return array{0: array, 1: array<string,string>} Clean settings and errors by field.
     */
    public static function validate(array $input, array $current) {
        $clean  = $current;
        $errors = array();
        // A value saved by an older version never blocks the rest of the form.
        $same   = static function ($key, $value) use ($current) {
            return isset($current[$key]) && (string) $current[$key] === $value;
        };
        $text   = static function ($key) use ($input) {
            return isset($input[$key]) && is_scalar($input[$key]) ? trim((string) $input[$key]) : '';
        };

        foreach (array('enabled', 'avs', 'debug_log') as $key) {
            $clean[$key] = 'yes' === $text($key) ? 'yes' : 'no';
        }

        foreach (self::choices() as $key => $options) {
            $value = $text($key);
            if (array_key_exists($value, $options)) {
                $clean[$key] = $value;
            } else {
                $errors[$key] = __('Choose one of the options.', 'revamped-wipay-woocommerce');
            }
        }

        $title = sanitize_text_field($text('title'));
        if ('' === $title) {
            $errors['title'] = __('Enter the name customers see at checkout.', 'revamped-wipay-woocommerce');
        } else {
            $clean['title'] = $title;
        }
        $clean['description'] = wp_kses_post($text('description'));

        foreach (array('account_number_live', 'account_number_sandbox') as $key) {
            $value = preg_replace('/\s+/', '', $text($key));
            if ('' !== $value && !$same($key, $value) && !preg_match('/^[A-Za-z0-9_-]{1,40}$/', $value)) {
                $errors[$key] = __('Use only the numbers and letters WiPay gave you.', 'revamped-wipay-woocommerce');
            } else {
                $clean[$key] = $value;
            }
        }

        foreach (array('api_key_live', 'api_key_sandbox') as $key) {
            $value = $text($key);
            if ('yes' === $text($key . '_clear')) {
                $clean[$key] = '';
            } elseif (strlen($value) > 255 || preg_match('/[\x00-\x1F\x7F]/', $value)) {
                $errors[$key] = __('This does not look like a WiPay API key. Copy it again from WiPay.', 'revamped-wipay-woocommerce');
            } elseif ('' !== $value) {
                $clean[$key] = $value;
            }
        }

        $base = $text('api_base_url');
        if ($same('api_base_url', $base)) {
            $clean['api_base_url'] = $base;
        } elseif ('' !== $base && '' === self::trusted_api_base($base)) {
            $errors['api_base_url'] = __('Enter an https address on wipayfinancial.com, or leave this empty.', 'revamped-wipay-woocommerce');
        } else {
            $clean['api_base_url'] = self::trusted_api_base($base);
        }

        $minutes = $text('fx_cache_minutes');
        if ($same('fx_cache_minutes', $minutes)) {
            $clean['fx_cache_minutes'] = max(5, min(1440, (int) $minutes));
        } elseif (!ctype_digit($minutes) || (int) $minutes < 5 || (int) $minutes > 1440) {
            $errors['fx_cache_minutes'] = __('Enter a number of minutes from 5 to 1440.', 'revamped-wipay-woocommerce');
        } else {
            $clean['fx_cache_minutes'] = (int) $minutes;
        }

        $origin = sanitize_text_field($text('origin'));
        if ('' !== $origin && !$same('origin', $origin) && !preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $origin)) {
            $errors['origin'] = __('Use letters, numbers, dots, dashes and underscores.', 'revamped-wipay-woocommerce');
        } else {
            $clean['origin'] = '' !== $origin ? $origin : self::defaults()['origin'];
        }

        return array($clean, $errors);
    }

    /**
     * The base URL when it is HTTPS on WiPay's own domain, otherwise an empty
     * string. Customer details are sent to this address.
     */
    public static function trusted_api_base($url) {
        $parts = wp_parse_url(trim((string) $url));
        if (!is_array($parts) || empty($parts['host']) || 'https' !== strtolower((string) ($parts['scheme'] ?? ''))) {
            return '';
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || isset($parts['query']) || isset($parts['fragment'])) {
            return '';
        }
        $host    = strtolower($parts['host']);
        if (!preg_match('/^[a-z0-9.-]+$/', $host)) {
            return '';
        }
        $domains = (array) apply_filters('rgy_wipay_api_domains', array(self::API_DOMAIN));
        foreach ($domains as $domain) {
            $domain = strtolower((string) $domain);
            if ('' !== $domain && ($host === $domain || substr($host, -strlen('.' . $domain)) === '.' . $domain)) {
                return 'https://' . $host . rtrim((string) ($parts['path'] ?? ''), '/');
            }
        }
        return '';
    }

    /**
     * Currencies WiPay accepts for card payments.
     */
    public static function supported_currencies() {
        return (array) apply_filters('rgy_wipay_supported_currencies', array('JMD', 'TTD', 'USD'));
    }

    public static function account_number(array $settings, $environment) {
        if ('live' === $environment) {
            return trim((string) $settings['account_number_live']);
        }
        $account = trim((string) $settings['account_number_sandbox']);
        return '' !== $account ? $account : self::SANDBOX_ACCOUNT;
    }

    public static function api_key(array $settings, $environment) {
        if ('live' === $environment) {
            return (string) $settings['api_key_live'];
        }
        $key = (string) $settings['api_key_sandbox'];
        return '' !== $key ? $key : self::SANDBOX_KEY;
    }

    public static function environment(array $settings) {
        return 'live' === $settings['environment'] ? 'live' : 'sandbox';
    }

    /**
     * Why customers cannot use WiPay, or an empty string when they can.
     *
     * @return string disabled, account, key, currency or ''.
     */
    public static function blocker(array $settings, $currency) {
        if ('yes' !== $settings['enabled']) {
            return 'disabled';
        }
        $environment = self::environment($settings);
        if ('' === self::account_number($settings, $environment)) {
            return 'account';
        }
        if ('' === self::api_key($settings, $environment)) {
            return 'key';
        }
        $currency = strtoupper((string) $currency);
        if ('usd' !== $settings['charge_currency'] && '' !== $currency && !in_array($currency, self::supported_currencies(), true)) {
            return 'currency';
        }
        return '';
    }
}
