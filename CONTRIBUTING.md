# Contributing

Bug reports, translations and pull requests are welcome.

## Report a bug

Open an issue with your WordPress, WooCommerce and WiPay plugin versions, the steps that cause the problem and any lines from the `rgy-wipay` log. For a payment problem, add the WiPay transaction ID.

Never post API keys, account numbers or customer details. Report security problems privately, as described in [SECURITY.md](SECURITY.md).

## Send a change

1. Open an issue first for anything larger than a small fix.
2. Branch from `main` and keep one change per pull request.
3. Say what changed, why and how you tested it.
4. Add the change to `CHANGELOG.md` and `readme.txt` when store owners will notice it.

Existing stores depend on the plugin slug, the main file name, the gateway ID `rgy_wipay` and the option `woocommerce_rgy_wipay_settings`. These stay as they are.

## Code style

- Four spaces, `array()` and PHP 7.4 syntax, like the code around your change.
- Classes start with `RGY_WiPay_`. Hooks, options and transients start with `rgy_wipay_`.
- Clean every input and escape every output.
- Read and write orders with the WooCommerce CRUD methods, for HPOS.
- Use the text domain `revamped-wipay-woocommerce`.

## Test

These run without WordPress:

```
php tests/run-settings-tests.php
php tests/run-updater-tests.php
```

The payment and order page checks need a disposable WordPress site with WooCommerce, WP-CLI and `WP_ENVIRONMENT_TYPE` set to `local`. They change settings and create orders.

```
wp eval-file tests/integration/payment-return-tests.php
wp eval-file tests/integration/order-view-tests.php
```

After a change to payments, also place one order in Test mode with the block checkout and one with the classic checkout.

## Release

1. Set the new version in the plugin header, `RGY_WIPAY_WC_VERSION` and the `Stable tag` in `readme.txt`.
2. Add the version to `CHANGELOG.md` and `readme.txt`.
3. Run `bin/build.sh`. It checks the versions, runs the tests and builds the ZIP.
4. Merge to `main` and start the Release workflow from the Actions tab. WordPress sites are offered the update from the published release.
