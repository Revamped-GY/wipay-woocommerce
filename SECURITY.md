# Security

## Supported versions

| Version | Security fixes |
|---|---|
| 1.4.x | Yes |
| 1.3.x and older | No. Please update |

## Report a problem

Please do not open a public issue. Use [private vulnerability reporting](https://github.com/Revamped-GY/Woocomerce-Wipay-Plugin-Revamped/security/advisories/new) or email contact@revamped.gy.

Include the plugin, WordPress and WooCommerce versions, the steps to reproduce the problem and its effect. You will get an answer within five working days. Please wait for a fixed release before you publish details. We credit reporters in the changelog if they want it.

Never include live API keys, account numbers, card numbers or customer details.

## How payments are protected

- Card details are entered on WiPay's page and never reach the store.
- Each return link is signed with HMAC-SHA256. After four hours it can no longer complete an order. A genuine payment then puts the order on hold.
- A payment counts only when its transaction ID was opened for that order and WiPay's hash matches the amount sent. A lower amount or a different currency or order ID in the answer is refused.
- One WiPay transaction pays one order, once.
- Test payments are refused in Live mode.
- Return links are rate limited for each order and IP address.
- Customer details are sent only to HTTPS addresses on `wipayfinancial.com`.
- The settings page and WooCommerce's REST API do not return saved API keys. The log leaves out keys and customer details.

## Updates

Each release has a ZIP and a SHA-256 checksum file. The download is compared with the checksum before WordPress unpacks it. An update with a missing or different checksum is refused.

## Keep your store safe

- Use HTTPS everywhere on the store.
- Keep WordPress, WooCommerce and this plugin updated.
- Switch off **Keep a log** when you finish troubleshooting.
- Give the Shop manager role only to people who may change payment settings.
