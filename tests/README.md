# Tests

These tests run the plugin inside a real WordPress and WooCommerce. Only Bachs is simulated, so no account, key, or internet connection is needed to run them, and no email is sent.

```bash
tests/setup.sh /tmp/bachs-test-site
tests/run.sh /tmp/bachs-test-site
```

`setup.sh` needs PHP, WP-CLI, git, and a MySQL server. It creates a new database (`bachs_tests` unless you set `DB_NAME`) and refuses to reuse one. The tests refuse to run on any other site, because they create orders and customers.

Every suite runs twice: with HPOS and with legacy order storage. To run one suite, add its name: `tests/run.sh /tmp/bachs-test-site refunds`.

| Suite | Covers |
| --- | --- |
| `payments` | Webhook signatures, amounts, currencies, double payments, checkout sessions |
| `refunds` | The Bachs panel, WooCommerce's Refund button, restocking, failures, missed payments |
| `subscriptions` | Saving cards, renewals, declines, timeouts, card changes, free trials |
| `billing` | Who may open the billing portal |
| `admin` | Setup, settings, dispute evidence, email alerts, every tools tab |

## What they do not cover

- A real Bachs account. Place a Sandbox order before each release.
- The paid WooCommerce Subscriptions plugin. The tests use its free engine, which has no schedule, so they start each renewal themselves.
