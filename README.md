# Bachs Payments for WooCommerce

Bachs Payments for WooCommerce adds Bachs hosted checkout to a WooCommerce store. The plugin creates checkout sessions on the server, sends customers to Bachs to enter payment details, and updates orders after signed Bachs notifications or authenticated reconciliation.

> **Current version:** 0.5.0. It has been tested with simulated Bachs answers, not yet with a real Bachs account, so evaluate it in Sandbox first. Verify checkout, webhooks, refunds, and any enabled merchant tools against your Bachs account before using them in Live.

## Contents

- [What is included](#what-is-included)
- [Requirements](#requirements)
- [Install the plugin](#install-the-plugin)
- [Configure Sandbox](#configure-sandbox)
- [Configure API keys and webhook secrets](#configure-api-keys-and-webhook-secrets)
- [Bachs merchant tools](#bachs-merchant-tools)
- [How checkout works](#how-checkout-works)
- [Subscriptions](#subscriptions)
- [Billing link in My Account](#billing-link-in-my-account)
- [Refund an order](#refund-an-order)
- [Disputes and alerts](#disputes-and-alerts)
- [Reconcile an order](#reconcile-an-order)
- [Security and customer data](#security-and-customer-data)
- [Known limitations and roadmap](#known-limitations-and-roadmap)
- [Node.js and Python packages](#nodejs-and-python-packages)
- [Troubleshooting](#troubleshooting)
- [Developer notes](#developer-notes)
- [Contributing and security reports](#contributing-and-security-reports)
- [License](#license)

## What is included

- One-time WooCommerce product orders priced from the server-side order total.
- Automatic renewals, free trials, and card changes with WooCommerce Subscriptions.
- Bachs hosted checkout with the payment methods enabled for the merchant's Bachs account.
- Hosted redirect and optional Bachs overlay checkout.
- Separate Sandbox and Live API keys and webhook signing secrets.
- Signed webhook handling for payment, expiry, refund, and dispute events, with one-click webhook setup.
- Automatic recovery of payments whose webhook never arrived.
- Full or partial refunds from WooCommerce's own Refund button or the Bachs panel, including several partial refunds when the payment method allows it.
- Dispute evidence filled in from the order, and staff emails for disputes, failed payouts, and rejected webhooks.
- An optional Billing link in My Account.
- Manual payment and refund reconciliation against the Bachs API.
- A Bachs setup screen with a connection test, webhook health, and orders that need review.
- Classic checkout, Cart and Checkout Blocks registration, and HPOS compatibility declarations.

The gateway provides one-time and subscription payments plus a manager-only screen for selected Bachs merchant resources. It does not reproduce every Bachs dashboard or API feature. See [Known limitations and roadmap](#known-limitations-and-roadmap) for workflows that need a separate integration.

## Requirements

- WordPress 6.2 or later.
- WooCommerce 8.0 or later.
- PHP 7.4 or later.
- A Bachs merchant account with Sandbox access.
- A public HTTPS store URL for Live payments and webhook delivery.
- For automatic renewals, a WooCommerce Subscriptions release from 2023 or later.

## Install the plugin

### Install from a ZIP (recommended)

1. Open the [latest release](https://github.com/iamnelsonizah/bachs-woocommerce/releases/latest) and download `bachs-woocommerce.zip`.
2. In WordPress, open **Plugins → Add New Plugin → Upload Plugin**, choose the ZIP, and select **Install Now**.
3. Select **Activate Plugin**.

To update, back up the store, upload the new ZIP the same way, and choose **Replace current with uploaded**. Do not delete the old version first, because that removes the saved settings. Then open **Bachs tools → Setup** and choose **Reconnect** if it asks for more webhook events.

GitHub's **Code → Download ZIP** button gives a folder named `bachs-woocommerce-main`. Rename it to `bachs-woocommerce` before you upload it, or WordPress treats the next update as a second plugin.

After activation, confirm WooCommerce is active. Gateway settings are under **WooCommerce → Settings → Payments → Bachs**; merchant tools are under **WooCommerce → Bachs tools**.

The Bachs tools screen opens on **Setup**, which walks through the API key, webhook, checkout, and first order for the selected environment. Use **WooCommerce → Analytics** for orders, sales, and product reporting; the Bachs tools screen manages Bachs account resources such as disputes and payouts.

### Install manually

Copy the `bachs-woocommerce` plugin folder into:

```text
wp-content/plugins/bachs-woocommerce/
```

The main plugin file should be at `wp-content/plugins/bachs-woocommerce/bachs-woocommerce.php`. Then activate **Bachs Payments for WooCommerce** from **Plugins** in WordPress.

### Install with WP-CLI

```bash
wp plugin install /path/to/bachs-woocommerce.zip --activate
```

### Install from source

For development, clone the source from the WordPress root folder:

```bash
git clone https://github.com/iamnelsonizah/bachs-woocommerce.git wp-content/plugins/bachs-woocommerce
```

## Configure Sandbox

Complete Sandbox setup and a test order before switching the store to Live.

1. In the Bachs Developer Portal, create a restricted **Sandbox** API key with the scopes listed in [API key scopes](#api-key-scopes).
2. In WordPress, open **WooCommerce → Settings → Payments → Bachs**.
3. Enable Bachs and leave **Environment** set to **Sandbox**.
4. Choose **Hosted checkout redirect** or **Bachs overlay**. Redirect is the default and simplest option.
5. Enter the Sandbox API key and save the settings.
6. Open **WooCommerce → Bachs tools** and select **Test connection**.
7. Select **Connect automatically**. The plugin registers the webhook in Bachs and saves its signing secret. To do this by hand instead, copy the webhook address into the Bachs Developer Portal, subscribe it to the events under [Webhook events](#webhook-events), and paste its signing secret into the settings.
8. Place a Sandbox order from the storefront and complete payment on Bachs checkout.
9. Confirm the order is marked paid after the signed webhook arrives. The customer's browser returning to the store does not confirm payment.

The webhook URL follows this pattern, but copy the exact URL from your store's settings:

```text
https://your-store.example/wp-json/bachs-wc/v1/webhook
```

WordPress and Bachs must both be able to reach this URL. Local development sites need a public HTTPS tunnel. Security plugins, firewalls, or caching layers must allow requests to this WordPress REST route.

### Switch to Live

After Sandbox checkout, order updates, and refunds have been validated:

1. Create a separate restricted **Live** API key in Bachs.
2. In WooCommerce, enter the Live API key, then select **Live** and save.
3. In **Bachs tools**, test the connection and connect the Live webhook. Live and Sandbox use separate webhooks and signing secrets.
4. Confirm the store is served over HTTPS and run a controlled Live transaction before broad launch.

Sandbox and Live credentials and webhook destinations are separate. Keep the selected environment and credentials paired.

## Configure API keys and webhook secrets

### API key scopes

Create restricted keys with only the scopes this integration uses:

| Scope | Used for |
| --- | --- |
| `payments:write` | Create Bachs checkout sessions and charge saved cards for renewals. |
| `payments:read` | Reconcile payment state and check refund eligibility. |
| `refunds:write` | Request full or partial refunds. |
| `refunds:read` | Reconcile asynchronous refund state. |
| `products:read` | List Bachs catalog products in the merchant tools. |
| `products:write` | Create Bachs catalog products. |
| `customers:read` | Find an existing Bachs customer for a subscription or the Billing link. |
| `customers:write` | Create customers for subscriptions, and open customer portal sessions. |
| `disputes:read` | List and retrieve disputes. |
| `disputes:write` | Upload evidence, update it, and submit a dispute response. |
| `balance:read` | Read available and pending balances. |
| `balance:write` | Update automatic payout schedules. |
| `payouts:read` | List payout destinations and payout history. |
| `payouts:write` | Create a confirmed payout. |
| `webhooks:read` | Find this store's webhook and read its signing secret (automatic setup only). |
| `webhooks:write` | Create or update this store's webhook (automatic setup only). |
| `virtual_accounts:read` | Retrieve the merchant virtual account. |
| `virtual_accounts:write` | Create or retrieve the merchant virtual account. |

The two `webhooks` scopes are optional and can be removed from the key after setup. The current Bachs permissions reference does not list scope names for its subscription or account checkout-settings endpoints. Check the permissions shown in your Bachs account or ask Bachs support before enabling those tabs. See the [Bachs API permissions reference](https://docs.bachs.io/api-reference/permissions).

### Bachs merchant tools

The **WooCommerce → Bachs tools** page is available to users with the `manage_woocommerce` capability. It uses the API key for the currently selected Sandbox or Live environment. Give each key only the permissions needed for the tabs the store will use.

The **Setup** tab tests the API key, connects the webhook, and shows the last webhook received, rejected signatures, and Bachs orders on hold. The gateway settings page groups customer checkout choices and credentials by environment. If an overlay checkout expires, the customer can return directly to the WooCommerce payment page and try again; WooCommerce creates a fresh Bachs session when payment is resubmitted.

| Tab | What it does | Important behavior |
| --- | --- | --- |
| Products | List and create fixed-price or recurring Bachs catalog products. | Bachs catalog records are separate from WooCommerce products and prices. |
| Subscriptions | List Bachs subscriptions and cancel now or at period end. | These are subscriptions created in Bachs. Manage WooCommerce subscriptions under **WooCommerce → Subscriptions**. |
| Disputes | Review disputes, upload PDF/JPEG/PNG/GIF evidence (up to 10 MB) and attach it to the dispute, save evidence, and submit a response. Empty fields are filled in from the order. | Submission is explicit and may be final. Evidence files are sent directly to Bachs, not stored in the WordPress media library. |
| Balances and payouts | View balances, payout destinations and payout history; submit or reconcile a payout; view or update automatic payout schedules. | Payouts move merchant funds. The form requires confirmation, a usable destination, and a unique reference. Schedules automatically send eligible settled collections to the default destination. Fees are additional. |
| Virtual account | Create or retrieve the merchant's fixed NGN virtual account. | The account is shared at merchant level, not created per WooCommerce customer. Availability depends on the Bachs account. |
| Checkout settings | View and update enabled Bachs payment methods, currencies, and fee preference. | These settings apply to the Bachs account and may affect other integrations. |
| Customer portal | Create a short-lived billing portal link for a Bachs customer ID. | Enter the ID from Bachs. Customers can open their own portal with the [Billing link](#billing-link-in-my-account). Share the generated link only with that customer. |

The payout retry control retains the original payload and idempotency key after an uncertain response. Check Bachs payout history by reference before retrying. Crypto refund retries likewise require the saved address and original request details; reconcile an uncertain refund with Bachs before changing any of them.

### Store credentials in `wp-config.php`

For production, use `wp-config.php` or your deployment secret manager instead of storing credentials in the WordPress settings database. Add constants before the `/* That's all, stop editing! */` line:

```php
define( 'BACHS_WC_ENVIRONMENT', 'sandbox' ); // Set to 'live' when launching.
define( 'BACHS_WC_SANDBOX_SECRET_KEY', 'sk_sandbox_replace_me' );
define( 'BACHS_WC_LIVE_SECRET_KEY', 'sk_live_replace_me' );
define( 'BACHS_WC_SANDBOX_WEBHOOK_SECRET', 'replace_with_sandbox_signing_secret' );
define( 'BACHS_WC_LIVE_WEBHOOK_SECRET', 'replace_with_live_signing_secret' );
```

Do not leave placeholder values in place. When these constants are defined, they take precedence over the corresponding dashboard fields. `BACHS_WC_ENVIRONMENT` also takes precedence over the environment selector.

During webhook-secret rotation, configure the new secret as current and the old secret as previous. The plugin accepts both during the overlap period. Remove the previous secret when Bachs has stopped signing with it:

```php
define( 'BACHS_WC_SANDBOX_WEBHOOK_SECRET_PREVIOUS', 'old_sandbox_signing_secret' );
define( 'BACHS_WC_LIVE_WEBHOOK_SECRET_PREVIOUS', 'old_live_signing_secret' );
```

Never commit real keys or signing secrets to Git, publish them in an issue, or expose them in browser JavaScript. The settings page keeps saved secret values blank and does not render them back into HTML.

## How checkout works

1. WooCommerce calculates the order total and currency.
2. The plugin creates a Bachs checkout session on the server and stores its identifiers against the order.
3. The customer is redirected to Bachs hosted checkout or opens the Bachs overlay.
4. Bachs sends a signed webhook to the store.
5. The plugin verifies the signature and timestamp, matches the event to the order, and checks the reported status, amount, and currency. When the customer paid in another currency or crypto, it checks the original checkout price with the Bachs API instead.
6. WooCommerce marks the order paid only after those checks pass.

The plugin sends the order amount and currency, a generated order reference, the WooCommerce order ID in metadata, success and cancel URLs, and available billing name, email, and phone. Payment details are entered on Bachs checkout; the plugin does not collect card numbers, CVV values, or PINs.

The overlay's browser events provide checkout feedback only. A browser redirect, query parameter, or JavaScript event does not mark an order paid. If Bachs reports an underpayment, an accepted overpayment, or a mismatched amount/currency, the order is put on hold for review.

## Webhook events

Subscribe the endpoint to these event types in the Bachs Developer Portal:

- `collection.succeeded`
- `collection.failed`
- `collection.underpaid`
- `checkout.completed`
- `checkout.expired`
- `payment_method.saved`
- `refund.created`
- `refund.paid`
- `refund.failed`
- `dispute.created`
- `dispute.updated`
- `dispute.won`
- `dispute.lost`
- `payout.failed`

The plugin verifies Bachs's `X-Bachs-Signature-V2` header against the raw request body and timestamp. It supports multiple `v1` signatures during secret rotation and the legacy signature headers. Timestamps more than five minutes from the store clock are rejected, so keep the server clock synchronized.

Matched events update the relevant WooCommerce order. An event signed with the Sandbox secret can never change a Live order, or the reverse. An expired checkout adds a note and leaves the order payable, because a late bank transfer can still complete. Unknown orders are acknowledged without changing an order. Processing errors return a `5xx` response so Bachs can retry. Duplicate event IDs are ignored. Missed events are recovered automatically, as described under [Reconcile an order](#reconcile-an-order). You can also resend an event from the Bachs Developer Portal or use **Order actions → Reconcile payment with Bachs** on the order.

## Subscriptions

Install WooCommerce Subscriptions and sell a subscription product as usual. Bachs then appears for subscription carts.

1. At checkout, the customer is told that their card will be saved and charged for each renewal. Only cards are offered, because other methods cannot be charged again.
2. Bachs saves the card and sends `payment_method.saved`. The plugin links that card to the subscription, and My Account shows it, for example "Visa ending in 4242".
3. When a renewal is due, WooCommerce Subscriptions creates the order and the plugin charges the saved card. The order is paid only after Bachs confirms it.
4. If the card is declined, the order fails and WooCommerce Subscriptions applies its own retry rules. The customer can also pay the order with another card, which replaces the saved one.

A free trial saves a card and charges nothing. **Change payment** in My Account does the same, and the old card stays in use until the new one is confirmed.

- The webhook must receive `payment_method.saved`. Without it, no card is linked and staff get a note on the subscription.
- If Bachs does not answer a charge, the plugin looks for it before trying again, so the customer is not charged twice.
- Cards collect in USD and NGN. To sell subscriptions in another currency, turn on adaptive pricing in Bachs. Saving a card without a payment needs a USD card.
- Cards saved in Sandbox are never charged for Live renewals.
- Subscriptions that already use another gateway keep it until the customer changes their payment method.

## Billing link in My Account

Turn on **Add a Billing link to My Account** in the gateway settings to let customers open the Bachs customer portal, where they manage Bachs subscriptions, invoices, and saved cards. What they can do there depends on your portal settings in Bachs.

Bachs matches customers by email address, and WordPress does not check that people own the address they register with. So the first time, the plugin emails the customer a link that works for 30 minutes and only for their own login. The portal address signs the customer in, so it is never stored or logged.

## Refund an order

Use either way:

- **WooCommerce's Refund button**, below the order items, to refund by item and restock. Choose **Refund via Bachs**. WooCommerce records the refund at once. If Bachs fails it later, the plugin removes the refund, restores the order status, and adds a note. Correct the stock yourself if you restocked items.
- **The Bachs payment panel** at the side of the order, for a refund that WooCommerce records only once Bachs confirms it. Crypto payments must be refunded here, because they need a wallet address. Leave the amount blank to refund everything left.

Bachs refunds are asynchronous. If a request times out, retrying first checks Bachs by charge. A failed refund can be retried; a request still processing cannot.

**Review the refund limit before submitting:** some payments, such as USD cards, take several partial refunds. Most other methods take only one, so after a partial refund the rest cannot be refunded through Bachs. The plugin asks Bachs before every refund and blocks one it will not accept. A partial refund is also blocked when the payment settled in a different currency from the order, or when that currency is unknown. Refund availability depends on the payment method. Crypto refunds require a destination wallet address; confirm the address and network with the customer before submitting it. The plugin stores the address in protected WooCommerce order metadata while the refund is pending and removes it after a confirmed refund.

## Disputes and alerts

When a customer disputes a payment, the order gets a note and the Bachs panel links to the response form. The form fills empty fields from the order: name, email, address, items, activity (including the IP address and downloads), shipping details, and tracking numbers saved by WooCommerce Shipment Tracking. Check them, then save. Nothing is sent to Bachs until you do. Developers can change the suggestions with the `bachs_wc_dispute_evidence` filter.

Staff emails are under **WooCommerce → Settings → Emails**, where you can change the recipient or turn them off:

- **Bachs: new dispute**
- **Bachs: failed payout**
- **Bachs: webhooks rejected**, at most once a day, when a signed webhook fails the check twice within a day with no good delivery in between

## Reconcile an order

The plugin checks unfinished Bachs payments and refunds by itself. It asks Bachs when the customer returns to the store, then runs a background check every 15 minutes, with longer gaps for each order, for up to three days. This uses WooCommerce's Action Scheduler, so WordPress cron must be working.

To check an order at once:

1. Open the WooCommerce order.
2. Choose **Reconcile payment with Bachs** from **Order actions** and apply the action.
3. Review the order notes and status.

Reconciliation retrieves the payment using the stored Bachs charge or checkout ID. It also checks pending refunds and completed refunds reported by Bachs. API keys need the corresponding `payments:read` and `refunds:read` scopes.

## Security and customer data

- API calls use fixed Bachs hosts for each environment, WordPress's HTTP API, TLS verification, disabled redirects, and a bounded response size.
- Checkout and refund requests use persisted idempotency keys. Refund retries check Bachs state before repeating an uncertain request. See [Bachs idempotency guidance](https://docs.bachs.io/guides/idempotency).
- Webhook signatures are checked before order changes; payment amount, currency, status, and order identifiers are verified.
- Secret keys, webhook signatures, customer details, and full request/response bodies are not written to plugin logs.
- Order metadata stores Bachs checkout/payment/refund identifiers, the checkout URL, refund state, and a bounded list of processed event IDs.
- For subscriptions, the store keeps the saved card's brand, last four digits, expiry date, and Bachs ID. It never receives the full number.
- Uninstalling the plugin removes its gateway settings, customer links, and saved card details on user accounts. Subscription, payment and refund metadata remains attached to WooCommerce orders for financial history.

The integration sends checkout and billing data to Bachs and receives signed payment/refund notifications. Review the [Bachs Privacy Policy](https://bachs.io/privacy), [Bachs terms](https://bachs.io/buyer-terms), and [Bachs developer documentation](https://docs.bachs.io/) for provider-side handling.

## Known limitations and roadmap

This plugin covers WooCommerce payments, renewals, and the merchant tools listed above. It does not yet implement these broader workflows:

- Importing subscriptions created in Bachs into WooCommerce, or the reverse.
- Saved cards for customers who buy without a subscription.
- WooCommerce customer and product synchronization with Bachs. Product creation in the admin tab is a Bachs-side catalog action only.
- Payout destination creation or editing and cross-currency payout quotes for manual payouts.
- Connected accounts, persons, transfers, and platform fees for marketplace use.
- Per-customer virtual accounts and automatic matching of virtual-account deposits to WooCommerce orders.

The API reference covers additional Bachs resources that may be added in separate releases. An account's available resources and permissions depend on its Bachs configuration. Do not infer support for a feature from the presence of a corresponding Bachs API endpoint.

## Node.js and Python packages

This repository is a **PHP WordPress plugin**, so install it into WordPress as a plugin folder or ZIP. `npm install` and `pip install` do not install a WooCommerce plugin.

Bachs publishes separate server-side SDK packages for applications written in Node.js or Python. Those SDKs call the Bachs API from those applications; they do not install, configure, or extend this WooCommerce plugin:

```bash
npm install @bachs/sdk
pip install bachs
```

The official announcement lists Node.js 22+ and Python 3.10+ requirements. See [Bachs SDK announcement](https://bachs.io/blog/bachs-sdks-nodejs-python), [Node SDK documentation](https://docs.bachs.io/sdks/node), and [Python SDK documentation](https://docs.bachs.io/sdks/python).

## Troubleshooting

### Bachs does not appear at checkout

- Confirm WooCommerce is active and Bachs is enabled under **WooCommerce → Settings → Payments**.
- Confirm the selected environment matches the key prefix: Sandbox keys start with `sk_sandbox_`; Live keys start with `sk_live_`.
- Confirm a current webhook signing secret is configured for the selected environment.
- Live checkout requires HTTPS.

### Checkout cannot be created

- Check that the API key has `payments:write` and matches the selected environment.
- Confirm the currency and amount are supported by the Bachs account.
- Confirm the site's success and cancel URLs can be reached by the customer's browser.
- Review **WooCommerce → Status → Logs** and select the `bachs-woocommerce` source. Logs contain only operation names, HTTP statuses, and provider error codes.

### The order remains pending

- Confirm the correct Sandbox or Live webhook destination is enabled and subscribed to `collection.succeeded`.
- Confirm its signing secret matches the selected environment in WooCommerce.
- Verify the public REST endpoint can receive requests over HTTPS and that a firewall/security plugin is not blocking it.
- Check **Bachs tools → Setup** for the last webhook and any rejected signature, and the Bachs webhook delivery history for response codes.
- Use the order reconciliation action to check the payment at once.

### The order is on hold

Compare the payment status, amount, and currency in Bachs with the WooCommerce order. Do not fulfill an order until the difference is understood.

### A renewal was not charged

- Open the renewal order and read its notes, which say why.
- If the subscription has no saved card, check that the webhook receives `payment_method.saved`, then ask the customer to use **Change payment**.
- On a staging copy of the store, WooCommerce Subscriptions stops automatic payments on purpose.

### A refund cannot be requested

Check the payment's `is_refundable` value and its payment method in Bachs. Many payment methods take only one refund, and some do not support refunds.

## Developer notes

The plugin has no Composer dependencies or JavaScript build step. Main code areas:

| File | Responsibility |
| --- | --- |
| `bachs-woocommerce.php` | Plugin bootstrap and WooCommerce compatibility declarations. |
| `includes/class-wc-gateway-bachs.php` | Gateway settings, checkout, overlay, and refund requests. |
| `includes/class-bachs-api-client.php` | Fixed-host Bachs API client. |
| `includes/class-bachs-settings.php` | Environment and secret resolution. |
| `includes/class-bachs-webhook-verifier.php` | Raw-body timestamped HMAC verification. |
| `includes/class-bachs-webhook-controller.php` | Public REST webhook endpoint. |
| `includes/class-bachs-webhook-status.php` | Last verified and rejected webhook, and the event list. |
| `includes/class-bachs-reconciler.php` | Automatic recovery of missed payments and refunds. |
| `includes/class-bachs-lock.php` | Short database locks that prevent double processing. |
| `includes/class-bachs-order-service.php` | Order mapping, payment transitions, and refund recording. |
| `includes/class-bachs-customers.php` | Links users to Bachs customers and remembers saved cards. |
| `includes/class-bachs-subscriptions.php` | Card saving, renewal charges, and card changes. |
| `includes/class-bachs-billing-portal.php` | The My Account billing link. |
| `includes/class-bachs-dispute-evidence.php` | Evidence suggested from an order. |
| `includes/class-bachs-alerts.php`, `class-bachs-alert-email.php` | Staff emails. |
| `includes/class-bachs-admin-order-actions.php` | Manual payment/refund reconciliation. |
| `includes/class-bachs-admin-refund-panel.php` | Refund controls on classic and HPOS order screens. |
| `includes/class-bachs-admin-tools.php` | Protected admin workflows for selected Bachs merchant resources. |
| `includes/class-bachs-blocks-support.php` | Conditional Checkout Blocks registration. |
| `assets/js/` | Small no-build scripts for Checkout Blocks, the overlay, and admin screens. |

Before opening a pull request, run the automated tests described in [`tests/README.md`](tests/README.md), and these syntax checks from the repository root:

```bash
find . -name '*.php' -print0 | xargs -0 -n1 php -l
node --check assets/js/blocks.js
node --check assets/js/overlay-checkout.js
node --check assets/js/admin.js
```

See [`CONTRIBUTING.md`](CONTRIBUTING.md) for contribution guidelines and [`SECURITY.md`](SECURITY.md) for responsible vulnerability reporting.

## Contributing and security reports

Pull requests are welcome. Keep changes focused, explain their effect on the WooCommerce checkout/order lifecycle, and include the WordPress, WooCommerce, and PHP versions used for validation. Run the tests and syntax checks above and perform Sandbox checkout/webhook verification for changes that affect payment flows. Never include real merchant credentials, customer data, or webhook payloads containing personal information in commits or issues.

Report security vulnerabilities privately. Follow [`SECURITY.md`](SECURITY.md) and avoid public issue details until a fix is available.

## License

GPL-2.0-or-later. See [`LICENSE.txt`](LICENSE.txt).
