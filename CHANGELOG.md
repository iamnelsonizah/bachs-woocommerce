# Changelog

## 0.5.0

- Added automatic renewals for WooCommerce Subscriptions. The customer's card is saved at checkout and charged when a renewal is due.
- Added free trials that save a card without charging it, and card changes from My Account.
- Added support for WooCommerce's own Refund button, including refunds by item and restocking. A refund that Bachs fails later is removed from the order.
- Added an optional Billing link in My Account that opens the Bachs customer portal after the customer confirms their email address.
- Added dispute evidence filled in from the order: customer, items, activity, delivery, and tracking numbers.
- Added staff emails for new disputes, failed payouts, and webhooks that keep being rejected.
- Added automated tests and a GitHub check that runs them.
- Fixed Sandbox checkouts being refused when Bachs opens them on `checkout.bachs.io`.
- Changed the webhook events. Choose **Reconnect** under **Bachs tools → Setup** to add `checkout.completed`, `payment_method.saved`, and `payout.failed`.

## 0.4.0

- Added a **Setup** screen with an API key test, automatic webhook connection, webhook health, and orders on hold.
- Added automatic recovery of payments and refunds whose webhook never arrived, including a check when the customer returns.
- Added dispute notes and status on orders, and uploads that attach to the dispute by themselves.
- Added several partial refunds per order when the payment method allows it.
- Added a test mode badge at checkout, a redesigned overlay page, order panel, and merchant tools.
- Fixed overlay checkout, which never opened after placing an order and rejected Sandbox sessions.
- Fixed the refund button on order screens, which posted to the wrong place and could stop order edits from saving.
- Fixed orders matching the wrong payment event on stores that use the older order storage.
- Fixed payments made in another currency or crypto being held for review.
- Fixed refunds being recorded with settlement-currency amounts on orders in another currency.
- Fixed a refused refund, payout, or product request blocking a corrected one.
- Fixed settings errors that were never shown, and saved secrets that could not be removed.
- Changed expired checkouts to leave the order payable instead of cancelling it.

## 0.3.0

- Added a Bachs tools overview with environment readiness checks, a Sandbox-first setup checklist, and a link to WooCommerce Analytics.
- Grouped gateway settings into customer checkout, Sandbox, Live, and webhook sections.
- Added recovery guidance and a direct retry action when an overlay checkout session is missing or expires.
- Clarified customer-facing payment instructions and updated installation and feature documentation.

## 0.2.0

- Added the **WooCommerce → Bachs tools** area for Bachs products, subscription administration, disputes, balances and payouts, virtual accounts, checkout settings, and customer portal sessions.
- Added validated dispute evidence file uploads and explicit dispute submission.
- Added manager-confirmed payout creation with reference lookup and idempotent retry handling.
- Added per-currency automatic payout schedule review and updates with an explicit confirmation step.
- Added crypto refund destination collection and secure retry checks that preserve the original request payload.
- Expanded installation, API permission, security, and feature-scope documentation.

## 0.1.0

- Added the native WooCommerce Bachs payment gateway.
- Added hosted redirect and Bachs overlay checkout.
- Added server-side checkout session creation with idempotency.
- Added timestamped webhook signature verification, deduplication, and order updates.
- Added full and partial refund requests with WooCommerce refund records created only after provider confirmation.
- Added manual payment reconciliation, Checkout Blocks support, and HPOS compatibility declarations.
