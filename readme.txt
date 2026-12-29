=== Skillaria Agent Cart for WooCommerce ===
Contributors: skillariatop
Tags: woocommerce, ai, mcp, agents, cart
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI assistants find products and build a cart; the shopper opens it by link and pays at your regular checkout.

== Description ==

Shoppers increasingly ask AI assistants (ChatGPT, Claude, Perplexity and others) what to buy. Agent Cart gives those assistants a safe, structured way to shop in your store:

1. The assistant searches your catalog and reads product details, including variations (size, color…).
2. It builds a cart for the shopper.
3. The shopper gets a link, sees the prepared items on your site, confirms adding them to the cart, reviews it and pays with your usual checkout.

**The assistant never sees payment or personal data.** Prices, stock, shipping, coupons, taxes and payment all stay under your store's normal WooCommerce rules.

= Features =

* **MCP server** (Streamable HTTP, stateless) at `/wp-json/agent-cart/v1/mcp` with tools `search_products`, `get_product`, `create_cart`, `add_to_cart`, `get_cart`.
* **REST API** with the same operations at `/wp-json/agent-cart/v1/`.
* **Signed cart links** with expiry: the shopper sees the items and confirms before the WooCommerce cart is filled (nothing changes until they click).
* **Discovery for AI**: `/llms.txt` with your public catalog (hidden and password-protected products are never exposed) and Markdown versions of product pages (`?format=md` or `Accept: text/markdown`).
* **Admin dashboard** (WooCommerce → Agent Cart): on/off switch, rate limit, request log, funnel "built → opened → ordered → paid" and revenue from agent carts.
* Compatible with HPOS (custom order tables).

== Installation ==

1. Install and activate WooCommerce.
2. Install and activate Agent Cart.
3. Go to WooCommerce → Agent Cart and copy the MCP server URL into your AI client (for example as a custom connector).

== Frequently Asked Questions ==

= Can an AI agent place or pay for orders? =

No. The agent can only build a cart. Every order is placed and paid by the shopper on your site.

= What data does the plugin store? =

Agent carts are kept for 7 days. The request log keeps event type, cart id, user agent and a hashed IP address for 90 days. You can turn off the detailed request log; funnel events are always recorded.

= Shoppers see a "Coming soon" page instead of the cart =

WooCommerce hides the store from visitors while it is in "Coming soon" mode. Make the store live in WooCommerce → Settings → Site visibility. The Agent Cart page shows a warning while this mode is on.

= Does it work with the classic (shortcode) checkout? =

Yes. Both the block checkout and the classic `[woocommerce_checkout]` shortcode checkout are supported; orders placed from an agent cart are linked to it in either case.

= Does it work behind a proxy or CDN? =

The rate limit uses the visitor IP reported by PHP (`REMOTE_ADDR`). If your site is behind a proxy, make sure the real client IP is passed to WordPress.

== Changelog ==

= 0.1.0 =
* First release: MCP server, REST API, signed cart links, llms.txt, Markdown product pages, admin dashboard.
