# Changelog

## 0.2.0

### Features

* Add an opt-in agent catalog for simple products: richer catalog records, product detail with `input_schema`, a stateless 10-minute quote, and order status. Nothing is listed until the merchant picks categories.
* Add shipping-country settings, a per-product exclude box, and an off-by-default Amazap directory flag on the manifest.
* Show an AI agent label and filter on WooCommerce orders (HPOS and legacy storage), and 7- and 30-day activity totals on the plugin settings page.
* Keep a paid replay from completing an already-cancelled order when the stock is gone. The order is held for a manual refund.
* Speak Universal Commerce Protocol 2026-08-25 when the agent catalog is listed in the directory: `/.well-known/ucp`, an MCP endpoint, `/agents.md`, and `/llms.txt`. Checkout completes with Lightning (`lightning_l402`). The surfaces stay hidden when the directory opt-in is off, and they are not registered when WooCommerce core already serves UCP.

## [0.1.1](https://github.com/AmbossTech/amboss-payments-woocommerce/compare/v0.1.0...v0.1.1) (2026-11-25)


### Features

* send Apollo client name and version headers ([#8](https://github.com/AmbossTech/amboss-payments-woocommerce/issues/8)) ([5c1cfe9](https://github.com/AmbossTech/amboss-payments-woocommerce/commit/5c1cfe94884ff51693a652ce5a43c3ce08e71c35))
* turn on Pay with Cash App by default ([#6](https://github.com/AmbossTech/amboss-payments-woocommerce/issues/6)) ([66932df](https://github.com/AmbossTech/amboss-payments-woocommerce/commit/66932df638b2bd53d29cdd3b4bd8bfdcae455953))

## 0.1.0 (2026-11-23)


### Features

* WooCommerce gateway for the Amboss hosted checkout ([#1](https://github.com/AmbossTech/amboss-payments-woocommerce/issues/1)) ([0a3df9c](https://github.com/AmbossTech/amboss-payments-woocommerce/commit/0a3df9c6670f426793305489019ad2da2536a546))
