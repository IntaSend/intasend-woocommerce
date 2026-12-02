=== IntaSend Payment === 
Contributors: felixcheruiyot
Donate link: https://intasend.com
Tags: Payments,Checkout,Visa,Mastercard,M-Pesa,Payment Gateway
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 7.4
Requires Plugins: woocommerce
Stable tag: 2.0.0
WC requires at least: 8.0
WC tested up to: 11.3
License: GPLv3
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Securely collect M-Pesa and card payments (Visa and Mastercard) (WooCommerce Plugin).

== Description ===

IntaSend enables businesses to get paid with mobile and card payments (Visa and Mastercard). We automatically help customers to complete payments at checkout. Customer securely pay for your goods and services and you are able to track from the IntaSend dashboard and monitor every transaction.

== Frequently Asked Questions ==

= How do I start using IntaSend for Payment Collection? =

1. Add the plugin "IntaSend Payment for WooCommerce" to your site.
2. Create account at [IntaSend Payment Gateway](https://intasend.com) to get generate API keys.
3. Add your publishable and secret API keys under WooCommerce > Settings > Payments > IntaSend.
4. In the IntaSend dashboard, go to Webhooks and add a webhook for Collection events:
   * URL: `https://yourdomain.com/wc-api/intasend_webhook/` (replace yourdomain.com with your store's domain). If your WordPress permalinks are set to "Plain", use `https://yourdomain.com/?wc-api=intasend_webhook` instead. The exact URL for your site is shown on the plugin settings page.
   * Challenge: any secret string you choose. Enter the same value in the plugin's "Webhook Challenge" field.
5. Publish and start accepting card and mobile payments.

= What is my webhook URL? =

`https://yourdomain.com/wc-api/intasend_webhook/`, where yourdomain.com is your store's domain. If WordPress permalinks are set to "Plain", it is `https://yourdomain.com/?wc-api=intasend_webhook`. The plugin settings page (WooCommerce > Settings > Payments > IntaSend) shows the exact URL for your site. The URL must be publicly reachable over HTTPS.

= Why do I need webhooks? =

If a customer closes the browser after paying, before returning to your store, the order is still confirmed by the IntaSend webhook. Every webhook is double-checked against the IntaSend payment status API (invoice ID + your API keys) before the order is updated.

= How do it test before live publishing? =

Generate test keys from the [sandbox](https://sandbox.intasend.com/) and configure the plugin to be on test mode. Use the following [test cards](https://developers.intasend.com/sandbox-and-live-environments#test-card-numbers) for your test.

= How much does it cost to use IntaSend? =

Please check our [pricing here](https://intasend.com/collect-payments/)

= How do I get support? =

Feel free to contact us through https://support.intasend.com for both transaction queries and developers support respectively.

== Changelog ==

= 2.0.0 =
* Webhooks are reliable: the existing webhook URL (/wc-api/intasend_webhook/) now accepts IntaSend's collection_event payload, checks the webhook challenge, and confirms every event with the IntaSend payment status API (invoice_id + API keys) before changing the order. Orders are confirmed even if the customer closes the browser.
* Amount, currency and order reference are checked before marking an order paid. Mismatches are put on hold for review.
* New secret key settings, used server-side for status checks. Without a secret key the publishable key is used, as before.
* All payments use the IntaSend hosted checkout and redirect back to your store. The Popup option is removed; stores that used it switch to redirect automatically.
* All API calls go to api.intasend.com, which routes to sandbox or live based on your API key.
* Trust badge toggle and API key format checks are kept from 1.0.20. Key checks now also cover the secret key fields.
* Rebuilt Cart & Checkout blocks integration; HPOS compatible.
* Orders stay "Pending payment" until confirmed. Each payment is confirmed once, even when the webhook and the customer's return arrive together.
* A failed attempt reported by webhook is noted without failing the order, so the customer can retry on the same payment page.
* The return URL uses a single query parameter (/?intasend_return=<order key>), as IntaSend requires. Old return links still work.
* Fixed direct access to order properties (PHP notices), stock being reduced twice, and the checkout description growing on each render.
* Optional debug logging (WooCommerce > Status > Logs, source "intasend").

= 1.0.20 =
* Redirect and Popup option

= 1.0.19 =
* DOM error fix

= 1.0.18 =
* Multiple buttons fix

= 1.0.16 =
* On site checkout

= 1.0.14 =
* WooCommerce remote logging and HPOS support

= 1.0.11 =
* Dynamic properties support

= 1.0.7 =
* PHP 8.2 support

= 1.0.6 =
* WooCommerce blocks support

= 1.0.5 =
* Offline payment support

= 1.0.4 =
* Improved messaging

= 1.0.3 =
* API keys validation
* Remove special characters from checkout fields

= 1.0.0 =
* Initial setup
* Enabled sandbox and live support
* Card and mobile payments
* Default currency setup

== Upgrade Notice ==

= 2.0.0 =
More reliable payment confirmation through webhooks. Your settings are kept. After updating, add your secret key and set a webhook challenge (in both the IntaSend dashboard and the plugin settings).

= 1.0.1 =
This version fixes a security related bug.
