# Changelog

## 0.2.0

### Features

* AI agents can check out through the WooCommerce Store API. With **Let AI agents buy from this store** on, a request that sends `X-Amboss-Agent` gets a Lightning invoice (`bolt11`, `payment_hash`, `expires_at`) in the checkout response instead of a hosted-checkout redirect. The invoice sent to Amboss does not include the buyer's address, name, email, phone, or any URL that carries the WooCommerce order key.

## [0.1.1](https://github.com/AmbossTech/amboss-payments-woocommerce/compare/v0.1.0...v0.1.1) (2026-11-25)


### Features

* send Apollo client name and version headers ([#8](https://github.com/AmbossTech/amboss-payments-woocommerce/issues/8)) ([5c1cfe9](https://github.com/AmbossTech/amboss-payments-woocommerce/commit/5c1cfe94884ff51693a652ce5a43c3ce08e71c35))
* turn on Pay with Cash App by default ([#6](https://github.com/AmbossTech/amboss-payments-woocommerce/issues/6)) ([66932df](https://github.com/AmbossTech/amboss-payments-woocommerce/commit/66932df638b2bd53d29cdd3b4bd8bfdcae455953))

## 0.1.0 (2026-11-23)


### Features

* WooCommerce gateway for the Amboss hosted checkout ([#1](https://github.com/AmbossTech/amboss-payments-woocommerce/issues/1)) ([0a3df9c](https://github.com/AmbossTech/amboss-payments-woocommerce/commit/0a3df9c6670f426793305489019ad2da2536a546))
