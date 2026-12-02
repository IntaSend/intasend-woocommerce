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
* Webhook support (collection_event): orders are confirmed even when the customer closes the browser.
* Webhook challenge validation and server-side status verification with invoice_id + API keys before any order change.
* Amount, currency and order reference are checked before marking an order paid. Mismatches are put on hold.
* Status checks authenticate with the secret key. Test mode uses sandbox.intasend.com and live mode uses api.intasend.com.
* Compatible with WooCommerce Cart & Checkout blocks and High-Performance Order Storage (HPOS).
* Orders stay "Pending payment" until confirmed instead of "On hold".
* Fixed stock being reduced twice, the checkout description growing on each render, and use of deprecated WooCommerce APIs.
* Failed or cancelled payment attempts reported by webhook are noted without failing the order, so customers can retry on the same checkout. A failed payment on return marks the order failed so the customer can pay again.
* The return URL uses a single query parameter (/?intasend_return=<order key>), as IntaSend requires. Old return links still work.
* Optional debug logging (WooCommerce > Status > Logs, source "intasend").

= 1.0.0 =
* Initial setup
* Enabled sandbox and live support
* Card and mobile payments
* Default currency setup

== Upgrade Notice ==

= 2.0.0 =
Adds webhooks and block checkout support. After updating, add your secret key and configure the webhook URL and challenge in the IntaSend dashboard.

= 1.0.1 =
This version fixes a security related bug.
