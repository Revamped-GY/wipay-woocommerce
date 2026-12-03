<?php
/**
 * Settings page. Loaded by RGY_WiPay_Admin::render().
 *
 * @package Revamped_WiPay_WooCommerce
 *
 * @var RGY_WiPay_Admin $this
 * @var array           $settings
 */

if (!defined('ABSPATH')) {
    exit;
}

$currency    = $this->currency();
$return_url  = home_url('/wc-api/rgy_wipay_return');
$convertible = '' !== $currency && 'USD' !== $currency;
$sections    = array(
    'overview' => array('dashboard', __('Overview', 'revamped-wipay-woocommerce')),
    'account'  => array('admin-network', __('WiPay account', 'revamped-wipay-woocommerce')),
    'checkout' => array('cart', __('Checkout', 'revamped-wipay-woocommerce')),
    'money'    => array('money-alt', __('Currency and fees', 'revamped-wipay-woocommerce')),
    'advanced' => array('admin-tools', __('Advanced', 'revamped-wipay-woocommerce')),
    'help'     => array('editor-help', __('Help', 'revamped-wipay-woocommerce')),
);
?>
<div class="wrap rgyw">
    <div class="rgyw-top">
        <img src="<?php echo esc_url(RGY_WIPAY_WC_URL . 'assets/images/wipay-mark.webp'); ?>" width="44" height="36" alt="">
        <h1><?php esc_html_e('WiPay', 'revamped-wipay-woocommerce'); ?></h1>
        <span data-rgyw="badge"><?php $this->mode_badge($settings); ?></span>
    </div>
    <hr class="wp-header-end">
    <?php if (isset($_GET['saved'])) : // phpcs:ignore WordPress.Security.NonceVerification ?>
        <div class="notice notice-success"><p><?php esc_html_e('Changes saved.', 'revamped-wipay-woocommerce'); ?></p></div>
    <?php endif; ?>
    <?php if (!class_exists('WooCommerce')) : ?>
        <div class="notice notice-error inline"><p><?php esc_html_e('WooCommerce is not active. Turn it on under Plugins, then set up WiPay here.', 'revamped-wipay-woocommerce'); ?></p></div>
    <?php endif; ?>

    <div class="rgyw-layout">
        <nav class="rgyw-nav" aria-label="<?php esc_attr_e('WiPay settings', 'revamped-wipay-woocommerce'); ?>">
            <?php foreach ($sections as $id => $section) : ?>
                <a href="#<?php echo esc_attr($id); ?>"<?php echo 'overview' === $id ? ' aria-current="true"' : ''; ?>><span class="dashicons dashicons-<?php echo esc_attr($section[0]); ?>" aria-hidden="true"></span><?php echo esc_html($section[1]); ?></a>
            <?php endforeach; ?>
        </nav>

        <form class="rgyw-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" autocomplete="off" novalidate>
            <input type="hidden" name="action" value="rgy_wipay_save">
            <?php wp_nonce_field(RGY_WiPay_Admin::NONCE); ?>

            <?php $this->open('overview', __('Overview', 'revamped-wipay-woocommerce'), __('See whether customers can pay and what is left to do.', 'revamped-wipay-woocommerce')); ?>
                <div data-rgyw="status"><?php $this->overview_status($settings); ?></div>
                <div class="rgyw-box">
                    <?php
                    $this->toggle('enabled', 'yes' === $settings['enabled'], __('Offer WiPay at checkout', 'revamped-wipay-woocommerce'), __('Customers can choose to pay by credit or debit card.', 'revamped-wipay-woocommerce'));
                    if ($this->can_set_auto_updates()) {
                        $this->toggle('auto_update', $this->auto_updates_on(), __('Update automatically', 'revamped-wipay-woocommerce'), __('New versions are installed by WordPress, usually within a day of release. Recommended, because updates include security fixes.', 'revamped-wipay-woocommerce'));
                    }
                    ?>
                </div>
                <h3 class="rgyw-subhead"><?php esc_html_e('Before you take real payments', 'revamped-wipay-woocommerce'); ?></h3>
                <div data-rgyw="steps"><?php $this->overview_steps($settings); ?></div>
            </section>

            <?php $this->open('account', __('WiPay account', 'revamped-wipay-woocommerce'), __('Copy these details from your WiPay business account.', 'revamped-wipay-woocommerce')); ?>
                <div class="rgyw-box">
                    <?php
                    $this->cards('environment', $settings['environment'], __('Mode', 'revamped-wipay-woocommerce'), array(
                        'sandbox' => __('Try it with test cards. No money is collected.', 'revamped-wipay-woocommerce'),
                        'live'    => __('Take real card payments.', 'revamped-wipay-woocommerce'),
                    ));
                    $this->select('country', $settings['country'], __('Country of your WiPay account', 'revamped-wipay-woocommerce'), __('The country where the account was opened, not where your customers are.', 'revamped-wipay-woocommerce'));
                    ?>
                    <div data-show-when="environment=live">
                        <?php
                        $this->text('account_number_live', $settings['account_number_live'], __('Live account number', 'revamped-wipay-woocommerce'), __('The number WiPay gave your business.', 'revamped-wipay-woocommerce'), array('inputmode' => 'numeric'));
                        $this->secret('api_key_live', $settings['api_key_live'], __('Live API key', 'revamped-wipay-woocommerce'), __('Used to prove that a payment came from WiPay. Leave empty to keep the saved key.', 'revamped-wipay-woocommerce'));
                        ?>
                    </div>
                    <div data-show-when="environment=sandbox">
                        <?php
                        $this->text('account_number_sandbox', $settings['account_number_sandbox'], __('Test account number', 'revamped-wipay-woocommerce'), __('WiPay\'s public test account is 1234567890.', 'revamped-wipay-woocommerce'), array('inputmode' => 'numeric'));
                        $this->secret('api_key_sandbox', $settings['api_key_sandbox'], __('Test API key', 'revamped-wipay-woocommerce'), __('The key for the public test account is 123. Leave empty to keep the saved key.', 'revamped-wipay-woocommerce'));
                        $this->cards('sandbox_visibility', $settings['sandbox_visibility'], __('Who sees WiPay in Test mode', 'revamped-wipay-woocommerce'), array(
                            'staff'    => __('Signed-in administrators and shop managers.', 'revamped-wipay-woocommerce'),
                            'everyone' => __('Customers too. They can place orders without paying.', 'revamped-wipay-woocommerce'),
                        ), array('staff' => __('Recommended', 'revamped-wipay-woocommerce')));
                        ?>
                    </div>
                    <div class="rgyw-field rgyw-js">
                        <button type="button" class="rgyw-btn" data-action="rgy_wipay_test"><?php esc_html_e('Check connection', 'revamped-wipay-woocommerce'); ?></button>
                        <p class="rgyw-help"><?php esc_html_e('Saves your changes, then asks WiPay for a payment page. No card is charged.', 'revamped-wipay-woocommerce'); ?></p>
                        <p class="rgyw-result" role="status" data-result="rgy_wipay_test" hidden></p>
                    </div>
                </div>
            </section>

            <?php $this->open('checkout', __('Checkout', 'revamped-wipay-woocommerce'), __('What customers read when they choose how to pay.', 'revamped-wipay-woocommerce')); ?>
                <div class="rgyw-box rgyw-split">
                    <div>
                        <?php
                        $this->text('title', $settings['title'], __('Name at checkout', 'revamped-wipay-woocommerce'), __('Shown beside the WiPay logo.', 'revamped-wipay-woocommerce'), array('maxlength' => '120', 'required' => 'required'));
                        $this->text('description', $settings['description'], __('Text under the name', 'revamped-wipay-woocommerce'), __('Shown when the customer selects WiPay. Optional.', 'revamped-wipay-woocommerce'), array('type' => 'textarea'));
                        $this->select('card_type', $settings['card_type'], __('Card type', 'revamped-wipay-woocommerce'), __('Choose a card only if you want to skip that step on WiPay\'s page.', 'revamped-wipay-woocommerce'));
                        ?>
                    </div>
                    <div class="rgyw-preview rgyw-js" aria-hidden="true">
                        <p class="rgyw-preview-label"><?php esc_html_e('Preview', 'revamped-wipay-woocommerce'); ?></p>
                        <div class="rgyw-preview-method">
                            <div><i></i><b data-preview="title"></b><img src="<?php echo esc_url(RGY_WIPAY_LOGO_URL); ?>" height="28" alt=""></div>
                            <p><span data-preview="description"></span> <span data-show-when="charge_currency=usd"><?php $convertible && esc_html_e('WiPay will charge you in USD. The final USD amount is calculated when you place the order.', 'revamped-wipay-woocommerce'); ?></span></p>
                        </div>
                    </div>
                </div>
            </section>

            <?php $this->open('money', __('Currency and fees', 'revamped-wipay-woocommerce'), __('How customers are charged and who pays WiPay\'s fee.', 'revamped-wipay-woocommerce')); ?>
                <div class="rgyw-box">
                    <?php
                    $accepted = in_array($currency, RGY_WiPay_Settings::supported_currencies(), true);
                    $this->cards('charge_currency', $settings['charge_currency'], __('Charge customers in', 'revamped-wipay-woocommerce'), array(
                        /* translators: %s: currency code */
                        'store' => sprintf(__('%s, with no conversion.', 'revamped-wipay-woocommerce'), $currency),
                        'usd'   => $convertible
                            ? sprintf(
                                /* translators: %s: currency code */
                                __('Totals in %s are converted at the current rate and rounded up to the next whole dollar.', 'revamped-wipay-woocommerce'),
                                $currency
                            )
                            : __('Your store already uses US dollars.', 'revamped-wipay-woocommerce'),
                    ), array(
                        /* translators: %s: currency code */
                        'store' => '' === $currency || $accepted ? '' : sprintf(__('WiPay does not accept %s', 'revamped-wipay-woocommerce'), $currency),
                    ));
                    if ($convertible) :
                        ?>
                        <div class="rgyw-rate" data-show-when="charge_currency=usd">
                            <p role="status" data-result="rgy_wipay_rate"><?php echo esc_html($this->rate_text($this->saved_rate())); ?></p>
                            <button type="button" class="rgyw-btn rgyw-js" data-action="rgy_wipay_rate"><?php esc_html_e('Get the latest rate', 'revamped-wipay-woocommerce'); ?></button>
                            <p class="rgyw-help"><a href="https://www.exchangerate-api.com" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Rates by Exchange Rate API', 'revamped-wipay-woocommerce'); ?></a></p>
                        </div>
                        <?php
                    endif;
                    $this->cards('fee_structure', $settings['fee_structure'], __('WiPay fee', 'revamped-wipay-woocommerce'), array(
                        'merchant_absorb' => __('Customers pay exactly the order total.', 'revamped-wipay-woocommerce'),
                        'customer_pay'    => __('WiPay adds its fee to the total on its page.', 'revamped-wipay-woocommerce'),
                        'split'           => __('WiPay adds part of its fee to the total on its page.', 'revamped-wipay-woocommerce'),
                    ), array('merchant_absorb' => __('Recommended', 'revamped-wipay-woocommerce')));
                    ?>
                </div>
            </section>

            <?php $this->open('advanced', __('Advanced', 'revamped-wipay-woocommerce'), __('Most stores never need to change these.', 'revamped-wipay-woocommerce')); ?>
                <div class="rgyw-box">
                    <?php
                    $this->toggle('debug_log', 'yes' === $settings['debug_log'], __('Keep a log', 'revamped-wipay-woocommerce'), __('Records each payment step for troubleshooting, without customer details. Switch it off when you are done.', 'revamped-wipay-woocommerce'));
                    ?>
                    <p class="rgyw-under"><a href="<?php echo esc_url(admin_url('admin.php?page=wc-status&tab=logs')); ?>"><?php esc_html_e('Open the WooCommerce logs', 'revamped-wipay-woocommerce'); ?></a></p>
                    <?php
                    $this->toggle('avs', 'yes' === $settings['avs'], __('Address check (AVS)', 'revamped-wipay-woocommerce'), __('Asks the card issuer to compare the billing address. Use it only if WiPay has turned it on for your account.', 'revamped-wipay-woocommerce'));
                    $this->text('fx_cache_minutes', $settings['fx_cache_minutes'], __('Update the exchange rate every', 'revamped-wipay-woocommerce'), __('Minutes, from 5 to 1440. Used only when charging in US dollars.', 'revamped-wipay-woocommerce'), array('type' => 'number', 'min' => '5', 'max' => '1440', 'step' => '1', 'inputmode' => 'numeric'));
                    $this->text('origin', $settings['origin'], __('Origin name', 'revamped-wipay-woocommerce'), __('Sent to WiPay with each payment. Change it only if WiPay asks you to.', 'revamped-wipay-woocommerce'), array('spellcheck' => 'false'));
                    $this->text('api_base_url', $settings['api_base_url'], __('WiPay address', 'revamped-wipay-woocommerce'), __('Leave empty to use the address for your country. It must be an https address on wipayfinancial.com.', 'revamped-wipay-woocommerce'), array('type' => 'url', 'placeholder' => 'https://gy.wipayfinancial.com', 'spellcheck' => 'false'));
                    ?>
                    <div class="rgyw-field">
                        <label for="rgyw-return"><?php esc_html_e('Return address', 'revamped-wipay-woocommerce'); ?></label>
                        <div class="rgyw-join">
                            <input type="text" id="rgyw-return" readonly value="<?php echo esc_attr($return_url); ?>">
                            <button type="button" class="rgyw-btn rgyw-js" data-copy="rgyw-return"><?php esc_html_e('Copy', 'revamped-wipay-woocommerce'); ?></button>
                        </div>
                        <p class="rgyw-help"><?php esc_html_e('Sent to WiPay automatically. Copy it only if WiPay asks for it.', 'revamped-wipay-woocommerce'); ?></p>
                    </div>
                </div>
            </section>

            <?php $this->open('help', __('Help', 'revamped-wipay-woocommerce'), __('Set up, test and solve common problems.', 'revamped-wipay-woocommerce')); ?>
                <div class="rgyw-box rgyw-prose">
                    <h3><?php esc_html_e('Set up in five steps', 'revamped-wipay-woocommerce'); ?></h3>
                    <ol>
                        <li><?php esc_html_e('Stay in Test mode and switch on "Offer WiPay at checkout".', 'revamped-wipay-woocommerce'); ?></li>
                        <li><?php esc_html_e('If WiPay does not accept your store currency, charge customers in US dollars.', 'revamped-wipay-woocommerce'); ?></li>
                        <li><?php esc_html_e('Place an order on your own store while signed in and pay with a test card.', 'revamped-wipay-woocommerce'); ?></li>
                        <li><?php esc_html_e('Check that the order changed to Processing or Completed in WooCommerce.', 'revamped-wipay-woocommerce'); ?></li>
                        <li><?php esc_html_e('Switch to Live, enter your live account number and API key, then make one small real payment.', 'revamped-wipay-woocommerce'); ?></li>
                    </ol>
                    <h3><?php esc_html_e('Test cards', 'revamped-wipay-woocommerce'); ?></h3>
                    <dl class="rgyw-cards-list">
                        <div><dt>Visa</dt><dd>4111 1111 1111 1111</dd></div>
                        <div><dt>Mastercard</dt><dd>5111 1111 1111 1111</dd></div>
                    </dl>
                    <p><?php esc_html_e('Choose the matching card type on WiPay\'s page. Use any future expiry date and any three-digit security code. These cards work only in Test mode.', 'revamped-wipay-woocommerce'); ?></p>
                </div>
                <div class="rgyw-box rgyw-prose">
                    <h3><?php esc_html_e('Common problems', 'revamped-wipay-woocommerce'); ?></h3>
                    <details><summary><?php esc_html_e('WiPay does not appear at checkout', 'revamped-wipay-woocommerce'); ?></summary><p><?php esc_html_e('The Overview says why. In Test mode, only signed-in store staff see it unless you change that under WiPay account.', 'revamped-wipay-woocommerce'); ?></p></details>
                    <details><summary><?php esc_html_e('The customer paid but the order is still Pending', 'revamped-wipay-woocommerce'); ?></summary><p><?php esc_html_e('WiPay confirms a payment through the customer\'s browser. If the customer closed the page too early, the store was not told. Find the payment in your WiPay account by its order number, then update the order yourself.', 'revamped-wipay-woocommerce'); ?></p></details>
                    <details><summary><?php esc_html_e('An order note says the hash did not match', 'revamped-wipay-woocommerce'); ?></summary><p><?php esc_html_e('The saved API key is not the one in your WiPay account. Copy it again for the mode you use and save. Check the payment in your WiPay account before you complete the order.', 'revamped-wipay-woocommerce'); ?></p></details>
                    <details><summary><?php esc_html_e('An order is On hold after a WiPay payment', 'revamped-wipay-woocommerce'); ?></summary><p><?php esc_html_e('The order note gives the reason, for example a payment that arrived late or a total that changed. Compare the order with your WiPay account, then complete or refund it.', 'revamped-wipay-woocommerce'); ?></p></details>
                    <details><summary><?php esc_html_e('How do I refund a payment?', 'revamped-wipay-woocommerce'); ?></summary><p><?php esc_html_e('WiPay has no automatic refunds. Refund the payment in your WiPay account, then use "Refund manually" on the WooCommerce order.', 'revamped-wipay-woocommerce'); ?></p></details>
                </div>
                <div class="rgyw-box rgyw-prose">
                    <h3><?php esc_html_e('Contact support', 'revamped-wipay-woocommerce'); ?></h3>
                    <p><?php esc_html_e('Include the order number, the time of the payment and the WiPay transaction ID from the order. Never send your API key.', 'revamped-wipay-woocommerce'); ?></p>
                    <p class="rgyw-links">
                        <a href="mailto:contact@revamped.gy">contact@revamped.gy</a>
                        <a href="https://wa.me/5927203747" target="_blank" rel="noopener noreferrer"><?php esc_html_e('WhatsApp', 'revamped-wipay-woocommerce'); ?> +592 720 3747</a>
                        <a href="https://github.com/<?php echo esc_attr(RGY_WIPAY_GITHUB_REPO); ?>" target="_blank" rel="noopener noreferrer">GitHub</a>
                    </p>
                    <p class="rgyw-help"><?php
                        /* translators: 1: version number, 2: Revamped GY */
                        printf(esc_html__('Version %1$s. Made by %2$s.', 'revamped-wipay-woocommerce'), esc_html(RGY_WIPAY_WC_VERSION), '<a href="https://revamped.gy" target="_blank" rel="noopener noreferrer">Revamped GY</a>');
                    ?></p>
                </div>
            </section>

            <div class="rgyw-save" data-rgyw="savebar">
                <p role="status" data-rgyw="message"></p>
                <button type="button" class="rgyw-btn rgyw-js" data-rgyw="discard"><?php esc_html_e('Discard', 'revamped-wipay-woocommerce'); ?></button>
                <button type="submit" class="rgyw-btn is-primary" data-rgyw="submit"><?php esc_html_e('Save changes', 'revamped-wipay-woocommerce'); ?></button>
            </div>
        </form>
    </div>
</div>
