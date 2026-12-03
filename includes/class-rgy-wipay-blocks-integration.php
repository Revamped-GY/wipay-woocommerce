<?php
/**
 * WooCommerce Blocks payment method integration
 *
 * @package Revamped_WiPay_WooCommerce
 */

if (!defined('ABSPATH')) {
    exit;
}

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

class RGY_WiPay_Blocks_Integration extends AbstractPaymentMethodType {

    /**
     * Payment method name.
     *
     * Must match the gateway ID.
     *
     * @var string
     */
    protected $name = 'rgy_wipay';

    /**
     * Gateway settings.
     *
     * @var array
     */
    protected $settings = array();

    /**
     * Initialise the payment method type.
     */
    public function initialize() {
        $this->settings = RGY_WiPay_Settings::all();
    }

    /**
     * Determine if the payment method is active.
     *
     * @return bool
     */
    public function is_active() {
        return 'yes' === $this->settings['enabled'];
    }

    /**
     * Register and return the JS handles for Blocks.
     *
     * @return string[]
     */
    public function get_payment_method_script_handles() {
        $handle = 'rgy-wipay-blocks';

        if (!wp_script_is($handle, 'registered')) {
            wp_register_script(
                $handle,
                RGY_WIPAY_WC_URL . 'assets/js/blocks.js',
                array(
                    'wc-blocks-registry',
                    'wc-settings',
                    'wp-element',
                    'wp-html-entities',
                ),
                RGY_WIPAY_WC_VERSION,
                true
            );
        }

        return array($handle);
    }

    /**
     * Data exposed to the Blocks frontend JS.
     *
     * @return array
     */
    public function get_payment_method_data() {
        $logo = (string) apply_filters('rgy_wipay_gateway_icon_url', RGY_WIPAY_LOGO_URL);

        return array(
            'title'       => (string) $this->settings['title'],
            'description' => RGY_WiPay_Gateway::checkout_description($this->settings),
            'logo_url'    => $logo,
            'notes'       => array_values(RGY_WiPay_Gateway::checkout_notes($this->settings)),
            // Match gateway supports so Blocks can assess compatibility correctly.
            'supports'    => array('products'),
        );
    }
}
