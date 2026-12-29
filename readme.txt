=== Bachs Payments for WooCommerce ===
Contributors: bachs
Requires at least: 6.2
Requires PHP: 7.4
WC requires at least: 8.0
Stable tag: 0.5.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept WooCommerce payments through Bachs hosted checkout with signed webhook confirmation.

== Description ==

Bachs Payments for WooCommerce adds a native WooCommerce payment method for Bachs. It creates checkout sessions server-side, sends customers to Bachs hosted checkout or an optional overlay, and updates orders after a signed Bachs webhook or authenticated reconciliation confirms payment.

The plugin supports one-time payments, automatic renewals with WooCommerce Subscriptions, asynchronous refund requests (including crypto refund addresses), Sandbox/Live configuration, automatic and manual payment reconciliation, WooCommerce Checkout Blocks, and HPOS. The WooCommerce admin also includes Bachs tools for products, Bachs subscriptions, disputes, balances and payouts, virtual accounts, account checkout settings, and customer portal sessions.

WooCommerce Subscriptions is a separate paid plugin that runs the renewal schedule. The Bachs admin subscription list shows subscriptions created in Bachs; it does not create WooCommerce subscription orders or manage product access. Product creation adds a product to Bachs and does not synchronize WooCommerce products or change checkout pricing. Connected-account marketplace workflows, payout destination creation or editing, cross-currency payout quotes, and per-customer virtual-account reconciliation are not included. See `README.md` for the current scope and roadmap.

== Installation ==

1. Clone `https://github.com/iamnelsonizah/bachs-woocommerce.git` into `wp-content/plugins/bachs-woocommerce/`, or download the GitHub source ZIP and rename the extracted folder to `bachs-woocommerce`.
2. To create a ZIP for WordPress's Upload Plugin screen, run `git archive --format=zip --prefix=bachs-woocommerce/ HEAD --output=bachs-woocommerce.zip` from the checked-out repository and upload that file under Plugins > Add Plugin > Upload Plugin.
3. Activate Bachs Payments for WooCommerce.
4. Open WooCommerce > Settings > Payments > Bachs.
5. Add a Sandbox API key and save.
6. Open WooCommerce > Bachs tools, test the connection, and select Connect automatically to set up the webhook.
7. To set up the webhook by hand instead, follow "Webhook events" in `README.md`.
8. Complete a Sandbox order and confirm its status changes after the signed webhook arrives. Customer return redirects do not confirm payment.

See `README.md` for full installation, API permission, merchant tools, security, refund, and troubleshooting instructions. This PHP plugin is installed as a WordPress plugin; the separate Bachs Node.js and Python SDKs do not install this plugin.

== External services ==

This plugin connects to Bachs (`https://bachs.io/`) to create checkout sessions, retrieve payments, request refunds, manage selected account resources in WooCommerce admin, and receive signed payment and refund webhooks. Checkout is hosted by Bachs; this plugin does not collect card numbers or CVV values.

Data sent to Bachs can include the order amount and currency, an order reference and ID, return URLs, and available customer name, email, and phone. When staff answer a dispute, it can also include the address, items, delivery details, and IP address on the order. The plugin stores Bachs IDs and payment state in WooCommerce order metadata, and the brand, last four digits, and expiry date of cards saved for subscriptions. The provider's terms and privacy policy apply to its processing.

== Changelog ==

= 0.5.0 =
* Added automatic renewals for WooCommerce Subscriptions. The customer's card is saved at checkout and charged when a renewal is due.
* Added free trials that save a card without charging it, and card changes from My Account.
* Added support for WooCommerce's own Refund button, including refunds by item and restocking. A refund that Bachs fails later is removed from the order.
* Added an optional Billing link in My Account that opens the Bachs customer portal after the customer confirms their email address.
* Added dispute evidence filled in from the order: customer, items, activity, delivery, and tracking numbers.
* Added staff emails for new disputes, failed payouts, and webhooks that keep being rejected.
* Added automated tests and a GitHub check that runs them.
* Changed the webhook events. Choose Reconnect under Bachs tools > Setup to add checkout.completed, payment_method.saved, and payout.failed.

= 0.4.0 =
* Added a Setup screen with an API key test, automatic webhook connection, webhook health, and orders on hold.
* Added automatic recovery of payments and refunds whose webhook never arrived, including a check when the customer returns.
* Added dispute notes and status on orders, and uploads that attach to the dispute by themselves.
* Added several partial refunds per order when the payment method allows it.
* Added a test mode badge at checkout, a redesigned overlay page, order panel, and merchant tools.
* Fixed overlay checkout, which never opened after placing an order and rejected Sandbox sessions.
* Fixed the refund button on order screens, which posted to the wrong place and could stop order edits from saving.
* Fixed orders matching the wrong payment event on stores that use the older order storage.
* Fixed payments made in another currency or crypto being held for review.
* Fixed refunds being recorded with settlement-currency amounts on orders in another currency.
* Fixed a refused refund, payout, or product request blocking a corrected one.
* Fixed settings errors that were never shown, and saved secrets that could not be removed.
* Changed expired checkouts to leave the order payable instead of cancelling it.

= 0.3.0 =
* Add a setup overview to Bachs tools with environment readiness checks and WooCommerce Analytics guidance.
* Group gateway settings into customer checkout, Sandbox, Live, and webhook sections.
* Add a clear recovery action when an overlay checkout session is missing or expired.

= 0.2.0 =
* Add Bachs admin tools for product creation, subscription cancellation, dispute evidence, balances and payouts, virtual accounts, checkout settings, and customer portal sessions.
* Add review and management of automatic payout schedules by balance currency.
* Support crypto refund wallet addresses and clear them after a confirmed refund.
* Preserve the original refund payload and idempotency key during uncertain refund retries.

= 0.1.0 =
* Initial modular gateway with hosted and overlay checkout, webhook verification, refunds, reconciliation, Checkout Blocks, and HPOS declarations.
