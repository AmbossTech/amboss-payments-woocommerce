# Amboss Payments for WooCommerce

WooCommerce payment gateway that sends customers to the Amboss hosted checkout to pay with Bitcoin Lightning or Cash App.

## How it works

1. At checkout the plugin calls `create_receive` with a `checkout` input and redirects the customer to the checkout URL.
2. Amboss sends a signed webhook when the payment completes, fails or expires.
3. The plugin verifies the signature, checks the amount and asset, and marks the order paid.

## Setup

Before you start:

- The store must use HTTPS and be reachable from the internet. The API rejects non-HTTPS return URLs, and Amboss must be able to send webhooks to the store.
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

### 5. Create the webhook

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

No new API key, wallet, or secret. The plugin writes an L402 signing secret into `wp_options` the first time you enable the box. Agents pay the same Amboss wallet, and the existing webhook still marks the order paid.

The main checkbox does not list products by itself. Pick one or more **Categories**. Only published simple products in those categories are listed. On a product, **Exclude this product from the AI agent catalog** can force that product out. It cannot force a product in. **Shipping countries** defaults to the countries the store already sells to, and the manifest keeps a country only when a flat-rate or free-shipping zone covers it. **List this store in the Amazap directory** is off until you turn it on. That checkbox only sets `list_in_directory` on the manifest.

Amboss only handles the payment. Your customers' name, email, shipping address and the items they buy go straight to your own store and are saved on your WooCommerce order. Amboss receives the amount, your wallet and an order number, nothing else.

With the box on and at least one category selected:

1. `GET /.well-known/amboss-agent` describes the L402 checkout. It adds `quote`, `products`, `orders`, `currency`, `ships_to`, `categories`, and `list_in_directory` to the existing document.
2. `GET /wp-json/amboss-agent/v1/catalog` lists purchasable products. The original fields stay (`id`, `name`, `price`, `currency`, `stock`, `type`, `required_inputs`). Each record also has `description`, `sku`, `url`, `image`, `in_stock`, `categories`, and `input_schema`. Optional filters: `category` (id or slug) and `in_stock=1`. Out-of-stock products are never listed. 100 per page. Use `?page=<n>&per_page=<1-100>`, and follow `next` until it is `null`.
3. `GET /wp-json/amboss-agent/v1/products/{id}` returns one product, including `input_schema` (a JSON Schema for `email`, `items`, and `shipping_address` or `billing_address` when that product needs it).
4. `POST /wp-json/amboss-agent/v1/quote` with `items` and, for physical goods, `shipping_address`. WooCommerce prices shipping and tax. The response is a signed `quote_id` valid for 10 minutes. No order is created and no stock is held.
5. `POST /wp-json/amboss-agent/v1/checkout` with `email` and `items`. Add `shipping_address` for physical goods. Add `billing_address` (at least `country`) when `required_inputs` asks for it. Pass `quote_id` when you have one: checkout prices the cart again and returns HTTP 409 with a new quote if the quote is expired or the total moved. Checkout without `quote_id` still works. WooCommerce holds the stock until the order is paid or cancelled. The response is HTTP 402 with `WWW-Authenticate: L402 macaroon="...", invoice="..."` and an `order_token`.
6. The agent pays the Lightning invoice, then repeats the POST with `Authorization: L402 <macaroon>:<preimage>`. The store checks the macaroon and that `sha256(preimage)` matches the invoice payment hash, marks the order paid once, tags it **Paid by AI agent**, and returns download links for downloadable products. The replay also works after the invoice expiry when the stock can still be filled. If the order was already cancelled and the stock is gone, the order is put on hold for a manual refund and `needs_merchant_review` is true. HTTP 503 means the order is being updated: retry the same request.
7. `GET /wp-json/amboss-agent/v1/orders/{id}?token=<order_token>` returns the status. The token is the `order_token` from checkout.

The store sells simple downloadable or virtual products, and simple physical products that ship by **flat rate** or **free shipping**, in USD. Anything else is HTTP 422. Unpaid agent orders are cancelled after the invoice expires. New pending orders are rate limited: 20 per IP and 200 for the store, per hour. Quotes are separate and higher: 100 per IP and 2,000 for the store, per hour. One product can have at most 20 open holds at a time. Behind a reverse proxy every request has the proxy's IP. If you trust your proxy, return the client IP from the `amboss_agent_client_ip` filter.

Agent orders show an **AI agent** label on the WooCommerce orders list and on the order screen, and the list has an **AI agent orders** filter. The same Bitcoin Lightning settings page shows views, quotes requested, payments requested, and orders paid for the last 7 and 30 days. Views count requests, not visitors. The totals are daily counts with no IP addresses or customer details.

```bash
curl -s https://shop.example/.well-known/amboss-agent

curl -s https://shop.example/wp-json/amboss-agent/v1/catalog

curl -s https://shop.example/wp-json/amboss-agent/v1/products/123

curl -s -X POST https://shop.example/wp-json/amboss-agent/v1/quote \
  -H 'Content-Type: application/json' \
  -d '{"items":[{"product_id":123,"quantity":1}],"shipping_address":{"address_1":"1 Market St","city":"San Francisco","state":"CA","postcode":"94105","country":"US"}}'

curl -si -X POST https://shop.example/wp-json/amboss-agent/v1/checkout \
  -H 'Content-Type: application/json' \
  -d '{"email":"buyer@example.com","quote_id":"<quote_id>","items":[{"product_id":123,"quantity":1}],"shipping_address":{"address_1":"1 Market St","city":"San Francisco","state":"CA","postcode":"94105","country":"US"}}'

curl -s -X POST https://shop.example/wp-json/amboss-agent/v1/checkout \
  -H 'Authorization: L402 <macaroon>:<hex-preimage>'

curl -s 'https://shop.example/wp-json/amboss-agent/v1/orders/456?token=<order_token>'
```

The Amboss discount, when you set one, applies to these orders too. The store still has to be USD, and the API key, wallet, and webhook from the steps above still have to be in place.

### Universal Commerce Protocol

When the agent catalog is on and **List this store in the Amazap directory** is checked, the store also speaks [UCP 2026-08-25](https://ucp.dev/2026-08-25/specification/overview/):

- `GET /.well-known/ucp` is the business profile.
- `POST /wp-json/amboss-agent/v1/ucp/mcp` is the MCP endpoint (`search_catalog`, `lookup_catalog`, `get_product`, cart, checkout, `get_order`, `ask_business`).
- `GET /agents.md` and `GET /llms.txt` describe the profile, the categories, and Lightning payment.

Payment is the `lightning_l402` handler. `complete_checkout` returns a macaroon and a BOLT11 invoice. The agent pays it and calls `complete_checkout` again with credential `macaroon:preimage`. Cart ids are the same signed quotes as `POST /quote`. With either the catalog or the directory opt-in off, those UCP URLs are HTTP 404. `/.well-known/amboss-agent` is unchanged. If WooCommerce core is already serving UCP, this plugin does not register `/.well-known/ucp` or the MCP tools.

## Development

```bash
docker run --rm -v "$PWD":/app -w /app php:8.3-cli \
  php -d zend.assertions=1 -d assert.exception=1 tests/selfcheck.php
```
