# WiPay for WooCommerce

Take credit and debit card payments in WooCommerce with [WiPay](https://wipayfinancial.com). Works with WiPay accounts in Guyana, Trinidad and Tobago, Jamaica and Barbados.

Customers pay on WiPay's own page, so card numbers never touch your store. When they return, the payment is checked and the order is updated.

[Download the latest version](https://github.com/Revamped-GY/Woocomerce-Wipay-Plugin-Revamped/releases/latest/download/revamped-wipay-woocommerce.zip) · [Product page](https://revamped.gy/wipay-woocommerce-plugin/) · [Changelog](CHANGELOG.md)

![WiPay settings overview in WordPress](.github/images/settings-overview.webp)

## Features

- Visa and Mastercard payments on WiPay's hosted page
- Classic checkout and the WooCommerce Checkout block
- One settings page with clear steps, a connection check and a checkout preview. It works on a phone
- Test mode that only store staff can see
- Charging in US dollars for stores whose currency WiPay does not accept, such as GYD
- Three fee options: the store pays, the customer pays or the fee is split
- WiPay transaction ID on the order page and in order emails
- High-Performance Order Storage (HPOS) support
- Updates through the normal WordPress updater

## Requirements

| | Minimum | Tested up to |
|---|---|---|
| WordPress | 6.0 | 7.1 |
| WooCommerce | 6.0 | 11.3 |
| PHP | 7.4 | 8.4 |

You also need HTTPS on your store and a verified WiPay business account for live payments.

## Install

1. Download [revamped-wipay-woocommerce.zip](https://github.com/Revamped-GY/Woocomerce-Wipay-Plugin-Revamped/releases/latest/download/revamped-wipay-woocommerce.zip).
2. In WordPress, open **Plugins → Add New Plugin → Upload Plugin**, choose the ZIP and activate it.
3. Open **WiPay** in the WordPress menu.

## Set up

1. Leave the mode on **Test**. WiPay's public test account is already filled in.
2. If WiPay does not accept your store currency, open **Currency and fees** and choose **US dollars**.
3. Switch on **Offer WiPay at checkout**, then place an order while signed in as an administrator or shop manager. Test card numbers are under **Help**.
4. Check that the order moved to Processing or Completed.
5. Open **WiPay account**, choose **Live**, enter your live account number and API key and make one small real payment.

![WiPay at the WooCommerce Checkout block](.github/images/checkout.webp)

## Currencies

WiPay accepts JMD, TTD and USD. For any other store currency, choose US dollars. The order total is converted at the current rate from [ExchangeRate-API](https://www.exchangerate-api.com) and rounded up to the next whole dollar. The rate and both totals are saved on the order.

WiPay stays hidden at checkout when it cannot charge the order, and the settings page says why.

## Updates

New versions appear on the WordPress Plugins screen. To install them without clicking anything, switch on **Update automatically** on the WiPay page.

Each release carries a SHA-256 checksum. The download is compared with it before WordPress installs the update.

## Common questions

**WiPay does not appear at checkout.** Open the WiPay page. The panel at the top of Overview gives the reason. In Test mode only signed-in store staff see WiPay.

**The customer paid but the order is still Pending.** The customer probably closed the browser before returning to the store. Look up the payment in your WiPay dashboard, then update the order by hand.

**An order note says the hash did not match.** The saved API key differs from the one in your WiPay account. Copy it again.

**How do I refund a payment?** WiPay has no refund API. Refund the payment in your WiPay dashboard, then use **Refund manually** on the WooCommerce order.

**Where are the logs?** Switch on **Keep a log** under Advanced, then open **WooCommerce → Status → Logs** and choose `rgy-wipay`. Customer details and API keys are not logged.

## For developers

| Filter | Purpose |
|---|---|
| `rgy_wipay_supported_currencies` | Currencies charged without conversion |
| `rgy_wipay_request_data` | Text WiPay sends back with the payment (`data`) |
| `rgy_wipay_return_token_ttl` | How long a return link works. The default is 4 hours |
| `rgy_wipay_pending_order_max_age` | When unpaid orders are cancelled. The default is 4 hours |
| `rgy_wipay_fx_fallback_max_age` | How old a stored exchange rate may be. The default is 7 days |
| `rgy_wipay_gateway_icon_url` | Logo shown at checkout |

Read [CONTRIBUTING.md](CONTRIBUTING.md) before you open a pull request. Report security problems as described in [SECURITY.md](SECURITY.md).

## Support

Email [contact@revamped.gy](mailto:contact@revamped.gy) or send a WhatsApp message to [+592 720 3747](https://wa.me/5927203747). Include the order number, the time of the payment and the WiPay transaction ID. Never send your API key.

## Licence

[GPLv2 or later](LICENSE). Made by [Revamped GY](https://revamped.gy). WiPay and WooCommerce are trademarks of their respective owners.
