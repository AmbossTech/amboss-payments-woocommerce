# Amboss Payments for WooCommerce

WooCommerce payment gateway that sends customers to the Amboss hosted checkout to pay with Bitcoin Lightning or Cash App.

## How it works

1. At checkout the plugin calls `create_receive` with a `checkout` input and redirects the customer to the checkout URL.
2. Amboss sends a signed webhook when the payment completes, fails or expires. The plugin checks the signature and that `wallet_id` matches this store.
3. If the webhook is late or no webhook secret is saved, the thank-you page and a scheduled check look up `payment.transaction.find_one` with Payments: Read and mark the order paid. A polled `EXPIRED` status does not fail the order, because a late payment can still settle. A signed `payment.expired` webhook still marks a pending order failed.

## Setup

Before you start:

- The store must use HTTPS. The API rejects non-HTTPS return URLs. Webhooks also need the store to be reachable from the internet.
- The store currency must be USD.

### 1. Install the plugin

1. Install and activate the plugin (WooCommerce 8.3+, PHP 7.4+).
2. Go to **WooCommerce → Settings → Payments → Bitcoin Lightning**. Keep this page open in a tab.

### 2. Open your Amboss environment

1. Go to <https://app.amboss.tech/pay> and log in.
2. Under **Environments**, click the environment that you use for the store (normally the live one).

All the next steps use the left sidebar of this environment.

### 3. Get the wallet ID

1. In the sidebar, click **Wallets**.
2. Click the wallet that must receive the payments. The wallet asset must be BTC or a USD stablecoin.
3. At the top right, click the **WALLET ID** chip. This copies the ID.
4. In WooCommerce, paste the ID into **Wallet ID**.

### 4. Create the API key

1. In the sidebar, click **API Keys**, then click **New API key**.
2. In **Key Name**, type a name, for example `WooCommerce store`.
3. Optional: in **Scope to Wallet**, select the wallet from step 3.
4. In **Expiration**, keep **Never**. If you select a date, the store stops taking payments on that date.
5. Do not click **Read Only** or **Full Access**. Set the permissions one by one:

   | Resource           | Access       |
   | ------------------ | ------------ |
   | Environments       | Read         |
   | Wallets            | Read         |
   | Wallet Credentials | No access    |
   | Payments           | Read + Write |
   | Webhooks           | No access    |

6. Click **Create API Key**.
7. Click the copy icon next to the key. The key shows only one time.
8. In WooCommerce, paste the key into **API key**.
9. In Amboss, select **I've saved my API key somewhere safe**, then click **Done**.

### 5. Create the webhook (optional)

A webhook is the fastest way to mark an order paid. You can skip this step: with the API key and wallet ID saved, the store confirms payment when the customer returns to the thank-you page, and a scheduled check looks up recent pending orders. Leave **Webhook secret** blank in that case. The webhook URL still rejects unsigned requests.

1. In WooCommerce, copy the webhook URL from the **Webhook secret** help text. It ends in `/wp-json/amboss/v1/webhook`.
2. In Amboss, in the sidebar, click **Webhooks**, then click **New endpoint**.
3. In **URL**, paste the webhook URL. Do not use the webhook.site test URL.
4. Under **Event Types**, click **Select all**. All four events must be on: `payment.pending`, `payment.completed`, `payment.failed`, `payment.expired`.
5. Click **Create Endpoint**.
6. Click the copy icon next to **Signing secret**. The secret shows only one time.
7. In WooCommerce, paste the secret into **Webhook secret**.
8. In Amboss, select **I've saved my signing secret somewhere safe**, then click **Done**.

### 6. Finish the settings

1. In WooCommerce, select **Enable Amboss Payments**.
2. Select the payment options: **Pay with Bitcoin / Crypto**, **Pay with Cash App**, or both. Each option is a separate payment method at checkout. Cash App opens the checkout with Cash App selected (`?wallet=cashapp`).
3. Optional: in **Discount (%)**, type a discount for customers who pay with Amboss.
4. Click **Save changes**. The plugin loads the wallet. If it shows an error, check the API key and the wallet ID.
5. Optional: in **Checkout style**, select a style, then click **Save changes** again. To make a style, go to **Checkout** in the Amboss sidebar.
6. Place a test order to make sure that the order changes to **Processing** (or **Completed** for downloadable products) after payment.

## Supported currencies

For a USD stablecoin wallet, the plugin sends the exact order total in the asset's base units as `amount`. For a BTC wallet, it sends the order total as `fiat_amount`, and Amboss converts it to sats.

| Store currency | Wallet asset                                       |
| -------------- | -------------------------------------------------- |
| USD            | BTC, any USD stablecoin (symbol starts with `USD`) |

## AI agent checkout

Turn on **Let AI agents buy from this store** on the Bitcoin Lightning settings page. The box is off until you do. While it is off, `/.well-known/amboss-agent` and `/wp-json/amboss-agent/v1` answer HTTP 404.

No new API key, wallet, or secret. The plugin writes an L402 signing secret into `wp_options` the first time you enable the box. Agents pay the same Amboss wallet. The webhook, the thank-you lookup, or the scheduled check marks the order paid.

With the box on:

1. `GET /.well-known/amboss-agent` describes the L402 checkout.
2. `GET /wp-json/amboss-agent/v1/catalog` lists purchasable products (`id`, `name`, `price`, `currency`, `stock`, `type`, `required_inputs`), 100 per page. Use `?page=<n>&per_page=<1-100>`, and follow `next` until it is `null`.
3. `POST /wp-json/amboss-agent/v1/checkout` with `email` and `items`. Add `shipping_address` for physical goods. Add `billing_address` (at least `country`) when `required_inputs` asks for it: that is a taxable digital product in a store that taxes by customer address. WooCommerce calculates tax and shipping, and holds the stock until the order is paid or cancelled. The response is HTTP 402 with `WWW-Authenticate: L402 macaroon="...", invoice="..."`.
4. The agent pays the Lightning invoice, then repeats the POST with `Authorization: L402 <macaroon>:<preimage>`. The store checks the macaroon and that `sha256(preimage)` matches the invoice payment hash, marks the order paid once, tags it **Paid by AI agent**, and returns download links for downloadable products. The replay also works after the invoice expiry, because only a paid invoice gives a preimage. HTTP 503 means the order is being updated: retry the same request.

v1 sells simple downloadable or virtual products, and simple physical products that ship by **flat rate** or **free shipping**. Anything else is HTTP 422. Unpaid agent orders are cancelled after the invoice expires. New pending orders are rate limited: 20 per IP and 200 for the store, per hour. Behind a reverse proxy every request has the proxy's IP. If you trust your proxy, return the client IP from the `amboss_agent_client_ip` filter.

```bash
curl -s https://shop.example/.well-known/amboss-agent

curl -s https://shop.example/wp-json/amboss-agent/v1/catalog

curl -si -X POST https://shop.example/wp-json/amboss-agent/v1/checkout \
  -H 'Content-Type: application/json' \
  -d '{"email":"buyer@example.com","items":[{"product_id":123,"quantity":1}]}'

curl -s -X POST https://shop.example/wp-json/amboss-agent/v1/checkout \
  -H 'Authorization: L402 <macaroon>:<hex-preimage>'
```

The Amboss discount, when you set one, applies to these orders too. The store still has to be USD, and the API key and wallet from the steps above still have to be in place.

## Development

```bash
docker run --rm -v "$PWD":/app -w /app php:8.3-cli \
  php -d zend.assertions=1 -d assert.exception=1 tests/selfcheck.php
```

## Release

Releases use [release-please](https://github.com/googleapis/release-please), as in the SDK.

1. Merge pull requests to `main` with [Conventional Commits](https://www.conventionalcommits.org) titles (`feat:`, `fix:` and so on).
2. release-please opens or updates a release pull request. It sets the next version in `amboss-payments.php` and `.release-please-manifest.json`, and adds the changes to `CHANGELOG.md`.
3. Merge the release pull request. release-please tags `vX.Y.Z` and publishes a GitHub release. Then the `publish` job runs the self-check, builds `amboss-payments.zip` with `scripts/build-zip.sh` and attaches the zip to the release.

The build stops if the tag and the plugin version are different.

To build the zip locally: `scripts/build-zip.sh v0.1.0 origin/main`.
