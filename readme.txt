=== Kaupia for WooCommerce ===
Contributors: kaupia
Tags: ai agents, marketplace, orders, chatgpt, agentic commerce
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.2.2
License: GPLv2 or later

Sell to AI agents. Products, prices and stock stay in sync with Kaupia; agent orders land in WooCommerce; ship and get paid.

== Description ==

AI agents such as ChatGPT, Claude, Perplexity and Muse shop for people. Kaupia gives them your products with a delivered price
and a delivery date, takes the customer's payment, and sends you the order. This plugin keeps Kaupia's copy of your products,
prices and stock current (every change here is sent the moment it happens), puts agent orders straight into WooCommerce, and
tells Kaupia when you ship, which pays you through Stripe. A cancellation on either side reaches the other and puts the stock back.

== Installation ==

1. Plugins -> Add New -> Upload Plugin, choose kaupia-for-woocommerce.zip, activate.
2. In Kaupia -> Integrate -> WooCommerce, create a key; paste it in WooCommerce -> Kaupia and save. That is the whole setup:
   the plugin registers itself with Kaupia.
3. Send a test order from Kaupia -> Integrate -> WooCommerce. It appears in WooCommerce -> Orders.

== Shipping ==

Open a Kaupia order, enter the carrier and tracking number in the "Kaupia shipment" box, save, and set it to Completed.
Tracking added with the WooCommerce Shipment Tracking extension is picked up too.

== External services ==

This plugin connects to Kaupia (https://kaupia.com), the marketplace where AI agents buy from your store. It only does so
once you have pasted a Kaupia API key into WooCommerce -> Kaupia: before that, nothing is sent. Clear the key and the plugin
stops contacting Kaupia entirely: no shipment, cancellation or product update is sent, and messages from Kaupia to your site
are refused.

What is sent, and when:

* When you save the key: your site's webhook address, so Kaupia can send you orders (api.kaupia.com/v1/merchant/webhook).
* When a product is created, edited, restocked, trashed, published or unpublished: the ids of the products that changed
  (api.kaupia.com/v1/merchant/catalog/changed). Kaupia then reads those products from your store's public Store API, the same
  data any visitor sees.
* When you complete a Kaupia order: the carrier and tracking number (api.kaupia.com/v1/merchant/orders/.../ship).
* When you cancel a Kaupia order: the cancellation (api.kaupia.com/v1/merchant/orders/.../cancel).

Kaupia sends your site orders placed by AI agents (name, shipping address, items), signed with a secret so they can be verified.
No customer data from your other orders, and nothing from your WordPress users, is ever sent.

Terms: https://kaupia.com/terms/  Privacy: https://kaupia.com/privacy/

== Changelog ==

= 0.2.2 =
* The Terms links on the settings page and in this readme open kaupia.com/terms/.

= 0.2.1 =
* Without a saved key the plugin contacts nothing: completing or cancelling an earlier Kaupia order no longer sends a request.
* The webhook route checks Kaupia's signature in its permission callback.
* The settings page says what is sent before you save a key.

= 0.2.0 =
* One key sets everything up: the plugin registers its own webhook endpoint with Kaupia.
* Products, prices and stock reach Kaupia the moment they change.
* Cancellations go both ways and put the stock back.

= 0.1.0 =
* Agent orders become WooCommerce orders; completing one with a tracking number tells Kaupia.
