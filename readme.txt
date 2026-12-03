=== Revamped WiPay Gateway for WooCommerce ===
Contributors: revampedgy
Tags: wipay, woocommerce, payment gateway, credit card, caribbean
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.4.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Take credit and debit card payments in WooCommerce with WiPay in Guyana, Trinidad and Tobago, Jamaica and Barbados.

== Description ==

Take Visa and Mastercard payments in your WooCommerce store with WiPay.

Customers pay on WiPay's own page, so card numbers never touch your store. When they return, the payment is checked and the order is updated.

**Easy to set up**

* One settings page with clear steps, in plain words, on a computer or a phone
* A connection check that asks WiPay whether your details work
* A preview of what customers see at checkout
* A Test mode that only store staff can see

**Made for Caribbean stores**

* WiPay accounts in Guyana, Trinidad and Tobago, Jamaica and Barbados
* Charging in US dollars when WiPay does not accept your store currency, such as GYD
* A choice of who pays WiPay's fee: the store, the customer or both

**Works with your store**

* Classic checkout and the Checkout block
* High-Performance Order Storage (HPOS)
* WiPay transaction ID on the order page and in order emails
* Updates through the normal WordPress updater

You need a verified WiPay business account and HTTPS on your store to take live payments.

== Installation ==

1. Download the ZIP from the latest release on GitHub or from revamped.gy.
2. In WordPress, go to Plugins > Add New Plugin > Upload Plugin, choose the ZIP and activate it.
3. Open WiPay in the WordPress menu. It starts in Test mode with WiPay's public test account.
4. If WiPay does not accept your store currency, choose US dollars under Currency and fees.
5. Switch on "Offer WiPay at checkout" and place a test order while signed in.
6. Enter your live account number and API key, switch to Live and make one small real payment.

== Frequently Asked Questions ==

= Why does WiPay not appear at checkout? =
Open the WiPay page. The panel at the top of Overview gives the reason. In Test mode only signed-in store staff see WiPay.

= Which currencies can I charge? =
WiPay accepts JMD, TTD and USD. For any other store currency, choose US dollars. The total is converted at the current rate and rounded up to the next whole dollar.

= Where do I find my account number and API key? =
In your WiPay business account. Your account number and API key are different for each WiPay country.

= Why can a customer pay more than the order total? =
If the customer pays or shares WiPay's fee, WiPay adds it on its page. Choose "You pay the fee" to charge exactly the order total.

= How do I refund a payment? =
WiPay has no refund API. Refund the payment in your WiPay dashboard, then use "Refund manually" on the WooCommerce order.

= A customer paid but the order is still Pending. What do I do? =
WiPay confirms a payment when the customer returns to your store. If they closed the browser first, look up the payment in your WiPay dashboard and update the order by hand.

= How do updates work? =
New versions appear on the Plugins screen like any other update. Switch on "Update automatically" on the WiPay page to install them without clicking anything. Each download is checked against its published SHA-256 value first.

= Where are the logs? =
Switch on "Keep a log" under Advanced, then open WooCommerce > Status > Logs and choose rgy-wipay.

== External services ==

**WiPay** takes the payment. When a customer places an order with WiPay, the order total, currency, order reference, your WiPay account number and the customer's billing name, email, phone number and address are sent to WiPay's server for your country on wipayfinancial.com. The customer then pays on WiPay's page. See [WiPay](https://wipayfinancial.com) for its terms and privacy policy.

**ExchangeRate-API** (open.er-api.com) gives the US dollar rate. It is used only when you charge in US dollars and your store uses another currency. Your store currency code is sent and no customer details are. See its [terms](https://www.exchangerate-api.com/terms).

**GitHub** (api.github.com and github.com) and **revamped.gy** provide updates. Your site asks them for the newest version a few times a day. The request carries the plugin version and no customer details. See the [GitHub privacy statement](https://docs.github.com/site-policy/privacy-policies/github-privacy-statement).

== Screenshots ==

1. Overview: whether customers can pay and what is left to do
2. WiPay account details with the connection check
3. WiPay at the Checkout block

== Changelog ==

= 1.4.1 =
* Checkout shows a larger WiPay logo, that customers pay on WiPay's secure page and which cards are accepted, on both checkouts
* The order received page and the account's order page show the payment status: confirmed, being checked, or not paid with a Pay now button. A payment WiPay took that the store has not recorded yet always shows as being checked, and WooCommerce does not offer to pay for or cancel that order
* A WiPay payment panel on the order screen shows the status, mode, transaction ID, amount sent to WiPay, exchange rate and any second payment
* The update details window no longer calls the plugin untested on a WordPress point release, and shows the real release time

= 1.4.0 =
* New settings page with clear sections, instant saving, a connection check, a checkout preview and a phone layout
* Test mode shows WiPay to store staff only, so customers cannot place orders without paying. Choose "Everyone" to change this
* The WiPay transaction ID appears on the customer's order page and in order emails
* A switch on the WiPay page turns automatic updates on
* A payment made on an earlier payment page for the same order is accepted
* A genuine payment on an expired link, or after the order total went up, puts the order on hold with a note
* Each WiPay payment counts once, so an old return link cannot complete an order again after a refund
* A payment that fails its checks marks the order failed, so WooCommerce emails the store
* A WiPay payment made after the customer switched to another payment method is reported on the order
* Security: test payments are refused once the store is live
* Security: the settings page and WooCommerce's REST API no longer return saved API keys
* Security: customer details are only sent to wipayfinancial.com and are left out of the log
* The WiPay logo is loaded from your own site
* Tested with WooCommerce 11.3

= 1.3.0 =
* Security: a successful return always needs a valid WiPay hash
* Security: one WiPay transaction can pay only one order
* Security: updates are checked against the release SHA-256 value before install
* Security: added the Update URI header
* Fixed updates for copies installed from GitHub
* Fixed the stale pending order clean-up for sites that updated from an older version
* Fixed the Plugin URI
* WiPay is hidden at checkout when the store currency cannot be charged
* Removed the refund button that always returned an error
* Tested with WordPress 7.1 and WooCommerce 11.2

= 1.2.0 =
* Fixed billing prefill field names to match WiPay API (fname, lname, addr1, addr2, zipcode)
* Fixed Overview page reading wrong settings keys for country and account number
* Fixed exchange rate status card comparison that broke on translated sites
* Fixed USD rounding: store-currency USD orders are no longer rounded up unnecessarily
* Fixed order_id length to stay within WiPay 16-character limit for all order sizes
* Fixed Classic Checkout icon to pass through the woocommerce_gateway_icon filter
* Fixed double order save in process_payment by using set_status then a single save
* Fixed admin page indentation and capability check
* Added API key requirement for live mode so hash validation cannot be skipped
* Added currency validation: unsupported store currencies are blocked at checkout with a clear message
* Added exchange rate fallback: last known good rate is used when the FX API is unavailable
* Added plugin version and optional data parameter to WiPay requests
* Added refund support declaration with a helpful message directing admins to the WiPay dashboard
* Added uninstall handler to clean up settings and transients when the plugin is deleted
* Added daily cron to auto-cancel stale pending WiPay orders after 4 hours
* Added currency and API key warnings on the Overview page
* Added refund and GY country code guidance to the Help page
* Added wp-html-entities support and redirect notice to Blocks checkout
* Added translatable copy button text on admin pages
* Added rgy-notice-info CSS class for admin notices
* Increased return token TTL from 2 hours to 4 hours to accommodate slow 3DS flows
* Removed dead code branch in mask_sensitive

= 1.1.7 =
* Fixed a parse error in the Overview and Help admin pages caused by duplicated content outside the class methods
* Aligned the internal version constant with the plugin version

= 1.1.6 =
* Added improved Overview and Help pages with status cards, quick links and currency conversion guidance.

= 1.1.5 =
* Added an option to charge in USD. The plugin converts the store currency to USD using a live exchange rate then rounds up to the next whole USD before redirecting to WiPay
* Stored the sent currency, original store currency, exchange rate and fetch time on the order to help troubleshooting

= 1.1.4 =
* Fixed a fatal error caused by an invalid WooCommerce FeaturesUtil reference in the main plugin loader
* Removed the duplicate Blocks compatibility declaration and kept Blocks compatibility declared only inside the Blocks integration class

= 1.1.3 =
* Fixed fatal errors caused by malformed admin and updater class files
* Kept only the native WordPress updater flow using the Update JSON URL
* Declared WooCommerce Blocks Checkout compatibility at the correct time

= 1.1.2 =
* Switched the updater to use a fixed Update JSON URL so updates work without an Updates admin page

= 1.1.1 =
* Added a neat "View details" link on the Plugins page that opens the WordPress plugin details popup with the description and changelog

= 1.1.0 =
* Added a self hosted updater that reads a JSON metadata file and shows updates inside WordPress
* Added an Updates admin page to set the JSON URL, force an update check and confirm the remote version

= 1.0.5 =
* Added stronger return validation including order ID and currency matching, transaction ID matching and stricter hash checks
* Added replay protection so completed orders cannot be reprocessed with a different transaction ID
* Added a signed return token with expiry to reduce return URL tampering and random endpoint probing
* Added lightweight rate limiting on the return endpoint and improved sanitised logging

= 1.0.4 =
* Fixed WooCommerce Blocks Checkout registration timing so the gateway no longer shows as incompatible on block based checkout
* Switched the Blocks checkout icon rendering to use the native icon slot so the logo stays small beside the payment method label
* Updated the default logo URL to the new WiPay transparent logo

= 1.0.3 =
* Fixed block based Cart and Checkout support by adding the required Blocks integration class and frontend registration script
* Adjusted the WiPay logo to display as a small icon next to the payment method label, similar to other gateways

= 1.0.2 =
* Improved WooCommerce Blocks Checkout support by loading the Blocks integration only when Blocks is available
* Added the official WiPay logo icon so it appears next to the payment method in both Classic and Blocks checkout

= 1.0.1 =
* Improved debug logs by recording a sanitised version of the WiPay request payload to help troubleshooting
* Added a Help section with sandbox test card guidance to reduce failed test attempts

= 1.0.0 =
* Released the first version with the WiPay hosted checkout redirect flow
* Added sandbox and live settings, fee structure options, optional AVS and card type selection
* Added a branded Overview and Help page with copy buttons and setup guidance
* Added WooCommerce Blocks Checkout compatibility

== Upgrade Notice ==

= 1.4.1 =
Clearer checkout, payment status for customers and a WiPay payment panel on the order screen.

= 1.4.0 =
New settings page and security improvements. In Test mode, only store staff now see WiPay at checkout.
