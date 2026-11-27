# Sell.AI Stock – Multi-Warehouse & Suppliers for WooCommerce

Sell products from several warehouses or suppliers in WooCommerce. Each warehouse has its own stock level and, optionally, its own price. Customers choose a warehouse (or one is assigned automatically), every warehouse ships as a separate package, and an authenticated REST API lets ERP systems, Baselinker or any other integration keep stock and prices in sync.

- Author: [creatywniwsieci.pl](https://creatywniwsieci.pl/)
- License: GPL-2.0-or-later
- Text domain: `sell-ai-stock`. Translations come from translate.wordpress.org; the Polish translation is in `translations/` (import it there, or copy it to `wp-content/languages/plugins/` on a site).

## Free and Pro

**Sell.AI Stock** (this plugin, free, for WordPress.org) is complete on its own: warehouses, per-warehouse stock and prices, the warehouse choice, split shipping, orders, the stock table, CSV import/export, the data exchange log, the REST API and WP-CLI.

**Sell.AI Stock Pro** (paid add-on, 299 PLN once per shop, 14-day trial, folder `pro/` of this repository, built with `bin/build-pro-zip.sh`) adds the sections marked **(Pro)** below: the Base (Baselinker) connector, wholesaler files (data sources), the compatibility mode for another stock integration, webhooks and delivery times per warehouse. It needs the free plugin, checks its licence on the Sell.AI licence server (`trysellai.com/sellai-license/`, product `sell-ai-stock-pro`) and gets updates from there (`update.php`). Without a valid licence or trial its features pause; settings and sources are kept.

---

## Contents

1. [Features](#features)
2. [Requirements](#requirements)
3. [Installation](#installation)
4. [How it works](#how-it-works)
5. [Theme compatibility](#theme-compatibility)
6. [Universal connector – overview](#universal-connector--overview)
7. [REST API for integrators](#rest-api-for-integrators)
8. [WooCommerce REST API compatibility](#woocommerce-rest-api-compatibility)
9. [Delivery times](#delivery-times-pro)
10. [Outgoing webhooks](#outgoing-webhooks-pro)
11. [Data sources (pull)](#data-sources-pull-pro)
12. [Data exchange log](#data-exchange-log)
13. [CSV export and import](#csv-export-and-import)
14. [WP-CLI and system cron](#wp-cli-and-system-cron)
15. [PHP API and hooks for adapters](#php-api-and-hooks-for-adapters)
16. [Data reference](#data-reference)
17. [Limitations and roadmap](#limitations-and-roadmap)
18. [Polski – szybki start](#polski--szybki-start)

---

## Features

**Warehouse registry**: warehouses (or suppliers) are defined once under **WooCommerce → Warehouses**, each with:
- an ID (the code integrations send, e.g. `WAW`, `BL_WAR`), a customer-facing name and an active flag,
- a shipping info text (shown on the product page and under local pickup),
- a minimum order value,
- the shipping methods allowed for packages from that warehouse.

Deleting a warehouse (× in the list, then *Save*) also removes its stock and price from every product and variation. The WooCommerce stock is recalculated from the remaining warehouses; a product left without any warehouse keeps its current stock and is handled by WooCommerce alone. To hide a warehouse temporarily without losing data, untick *Active* instead.

**Products**
- **Stock & prices table** (WooCommerce → Warehouses → Stock & prices): every product and variation in one editable grid, with a stock and a price column per warehouse. You can search by name or SKU, filter by category and by "with / without warehouses", and page through the list. Only changed rows are saved. The table detects changes made elsewhere (API, data source, order) after the page was loaded and does not overwrite them. Enter moves to the next row, and you are warned before leaving with unsaved changes.
- **CSV export and import** of stock and prices (same tab, or WP-CLI): export, edit in Excel / Google Sheets, upload, check the preview of every change and apply. Nothing is saved before you confirm.
- "Warehouses" tab in the product editor for simple products, and a warehouse table inside every variation of a variable product: stock and optional price per warehouse.
- Prices can be typed with a comma or a dot (`12,50`, `1 234,50`, `1,234.50`), whatever the shop's decimal separator.
- The WooCommerce stock quantity is kept equal to the sum of the warehouse stocks, so core stock checks, feeds and reports stay correct.

**Storefront** (classic and block cart/checkout, any theme)
- Warehouse selector on the product page, in **5 styles** to match the theme: cards, compact list, buttons, drop-down and minimal (theme look). You can also set the accent colour and the corners (square / rounded / extra round), and a live preview of every style is shown in the settings.
- Simple products: the selector works without JavaScript. Variable products: the selector of the chosen variation appears when the customer picks it. The price, stock text and maximum quantity update when a warehouse is picked.
- Warehouse picker dialog for multi-warehouse products added from product tiles.
- Automatic, server-side assignment when no warehouse was chosen (tiles without the picker, quick-order forms, "order again", custom code). You can choose "first warehouse with enough stock" or "cheapest warehouse with enough stock".
- The same product from different warehouses becomes separate cart lines, each with the price of its warehouse.
- "Warehouse: …" under each cart, mini-cart and checkout line, plus a "Change warehouse" dialog in the cart.
- A notice when the cart spans several warehouses, and an optional fee for every additional warehouse.
- Stock is validated per warehouse when a product is added and on the cart and checkout pages.

**Shipping**
- One shipping package per warehouse, each with its own shipping method choice. Items without a warehouse are merged into the single warehouse package, or put into an "Other products" package when several warehouses are involved.
- Per-warehouse allowed shipping methods.
- Per-warehouse minimum order value (gross, after discounts).
- Warehouse saved on order shipping lines and shown next to the method name on the storefront and in emails.

**Cart & Checkout blocks**
- Same server-side behaviour as the classic pages: prices, packages, validation, order meta and stock.
- A panel in the block order summary shows the multi-warehouse notice and lets the customer move an item to another warehouse. It uses a Store API extension and does not reload the page.
- Pickup info is shown as the description of local pickup rates.

**Orders**
- Warehouse saved on every order line: shown in emails, My Account and the admin, and available to integrations as order item meta.
- Warehouse stock always follows the quantity WooCommerce took from stock (`_reduced_stock` of each line). It is reduced when the order reduces stock and restored on cancellation. It also follows quantity edits and removed lines in wp-admin, refunds with "restock items", and REST order updates. Each change is logged as an order note. This can be switched off.
- In the wp-admin order editor you can change the warehouse of a line; the stock moves from the old warehouse to the new one. Products added to an order in wp-admin get a warehouse automatically.
- Compatible with HPOS (High-Performance Order Storage).

**Integrations (universal connector)**
- **Push in**: REST API with bulk, idempotent upsert of stock and prices by SKU or product ID, dry-run mode, protection against out-of-order updates, and per-item results with error codes.
- **WooCommerce REST API**: systems that only talk to `/wp-json/wc/v3/` can read and write per-warehouse stock on products, variations and `/batch`, and see the warehouse of every order line.
- **Pull in**: data sources configured in the admin (URL, headers, body, pagination, field mapping), no code per system. They run from a button, WP-CLI, a token-protected URL or hourly.
- **Push out**: signed webhooks for stock changes and orders, sent once per request, with a retry queue and a delivery log.
- Deny-by-default authentication: an API token (stored as a SHA-256 hash, compared with `hash_equals`) or a WordPress user / application password with `manage_woocommerce`.
- Filters and actions for writing adapters for specific systems.
- Works with a system cron (WP-CLI or URL), so `DISABLE_WP_CRON` hosting is fine.

---

## Requirements

- WordPress 6.2+
- WooCommerce 7.6+ (tested up to 10.3)
- PHP 7.4+
- Works with the classic cart and checkout (`[woocommerce_cart]`, `[woocommerce_checkout]`) and with the Cart & Checkout blocks.

---

## Installation

1. **Plugins → Add New → Upload Plugin** and choose `sell-ai-stock.zip`. Alternatively, upload the `sell-ai-stock` folder to `wp-content/plugins/` over FTP.
2. Activate **Sell.AI Stock**. A reminder on the dashboard leads to **WooCommerce → Warehouses → Start here**.
3. Follow the checklist (progress bar, the next step is highlighted):
   1. **Add your warehouses or suppliers** – just type names; the code integrations use is made from the name (shown only on request).
   2. **Enter stock and prices** – one table for all products, or CSV export → Excel → import.
   3. **Choose how the warehouse choice looks** – 5 styles with a live preview (or keep the default).
   4. **Connect Base or a wholesaler (optional)** – "a file link from a wholesaler" needs only the link; "Base (Baselinker)" needs the API token. Connections to ERP systems are coming later.

Developer tabs (API token, webhooks) are hidden until switched on under **Settings → For developers**, or automatically once a token or a webhook is in use. Every field that is not self-explanatory has a "?" with a plain-language explanation.

If a data source is scheduled but does not run (typical with `DISABLE_WP_CRON`), the Start, Data sources and source screens show a warning with step-by-step instructions for Plesk (e.g. RGB365) and cPanel and a ready URL / command to copy.

---

## How it works

### Stock

- The product's WooCommerce stock = the sum of the stocks in **active** warehouses. Stock management is switched on automatically for products that have warehouse data.
- Each order line remembers how much was taken from its warehouse (`_sellai_stock_reduced`). Whenever WooCommerce changes its own `_reduced_stock` for the line (order placed, cancelled, quantity edited, line removed, refund with restock), the plugin moves the warehouse stock by the difference. That makes double reductions impossible.
- Turn off **Settings → Stock → Reduce the stock of the chosen warehouse…** when the ERP is the only source of truth and pushes stock back through the API.

### Keeping another integration (compatibility mode) (Pro)

For shops where another integration already writes the WooCommerce stock – typically the **official Base integration** – and only some products get more warehouses. **Settings → Another integration updates the WooCommerce stock** → choose the warehouse that this stock belongs to (e.g. "Main warehouse"):

- Switching it on copies the current WooCommerce stock of every product without warehouses to that warehouse (about 20 seconds in the request, the rest in the background through Action Scheduler). Products that already have warehouses are not changed.
- **Stock written by an integration** (WooCommerce REST API, including `/products/batch` and variations, another plugin saving the product, or another plugin calling `wc_update_product_stock()`) becomes the stock of that warehouse. The WooCommerce stock stays the total of all warehouses. Writes through `wc_update_product_stock()` are checked at the end of the request; the resulting stock is always taken as the warehouse's stock (WooCommerce does not say whether it was set or increased). A value equal to the current total is applied too when it comes through the REST API.
- **Stock typed by a person in the WooCommerce admin** (product page, quick edit, bulk edit) is the total they see: the difference goes to that warehouse.
- New products created by the integration get that warehouse automatically.
- Orders, cancellations, refunds and order edits work as usual: requests in which WooCommerce changes the stock of an order are never taken as a write from outside. The plugin's own writes are ignored.
- Every change from outside is listed in the **Log** ("Another integration (WooCommerce stock)", "WooCommerce admin (stock field)").
- Prices: leave the price of that warehouse empty, so the regular price – which the integration keeps up to date – is used.

Things to check in the other integration:

- It must **send** stock to the shop. If it reads the stock from the shop instead (in Base: a warehouse of the shop type), it will now read the total of all warehouses.
- Orders for products from your other warehouses also reach it. Make sure it does not reduce its own stock for them – check its order settings, or keep those warehouses in Base too.
- Integrations that write the stock straight into the database, without WooCommerce, are not detected.

### Prices

- The warehouse price replaces the product price in the cart. It is entered on the same tax basis as your regular WooCommerce prices ("Prices entered with tax" setting).
- An empty price (`null` in the API) means "use the regular product price".

### Warehouse assignment

1. If the request contains a warehouse (`sellai_stock_wh` field of the add-to-cart form), it is validated against the product and the stock.
2. Otherwise a warehouse is assigned automatically according to the chosen strategy. You can override the choice with `sellai_stock_auto_assign_warehouse`.
3. The customer can change the warehouse in the cart. Lines are merged when the product is already in the cart from the target warehouse.

---

## Theme compatibility

The plugin only uses standard WooCommerce hooks and ships its own CSS/JS:

| Place | Hook |
|---|---|
| Product page selector | `woocommerce_before_add_to_cart_button` |
| Tile picker | `woocommerce_loop_add_to_cart_args` (adds `data-sellai-stock-picker`) |
| Cart line label | `woocommerce_get_item_data` |
| "Change warehouse" button | `woocommerce_after_cart_item_name` |
| Notices | `woocommerce_before_cart_table`, `woocommerce_checkout_before_customer_details` |
| Packages | `woocommerce_cart_shipping_packages`, `woocommerce_shipping_package_name`, `woocommerce_package_rates`, `woocommerce_after_shipping_rate` |
| Block cart / checkout | Store API extension `sell-ai-stock` (cart item data + `cart/extensions` update), slot `ExperimentalOrderMeta` |

**Custom themes**
- **Own AJAX add-to-cart on the product page**: forward all fields of `form.cart`, including `sellai_stock_wh`. If that field is dropped, the warehouse is assigned automatically.
- **Own product tile buttons**: enter their CSS selector (e.g. `.js-quick-add`) under **Settings → Product tiles → Additional selectors**. The plugin reads the product ID from `data-product_id`, `data-product-id` or `data-id` on the button or its container. For products with 2+ warehouses it opens the picker; otherwise it lets the theme's own handler run.
- **Custom cart templates** must call the standard actions above, in particular `woocommerce_after_cart_item_name` and `wc_get_formatted_cart_item_data()`.
- **Styling**: choose one of the 5 selector styles and set the accent colour and corners under **Settings**. For finer control, override the CSS custom properties `--sellai-stock-accent`, `--sellai-stock-border`, `--sellai-stock-muted`, `--sellai-stock-surface`, `--sellai-stock-subtle`, `--sellai-stock-radius`. Every selector carries a `sellai-stock-style-{cards|list|pills|dropdown|minimal}` class.
- **Events**: after a picker add the plugin triggers WooCommerce's jQuery `added_to_cart` event (with fragments) and a DOM `sellai_stock_added_to_cart` event.
- **Store API** (headless / custom block front ends): every cart item has `extensions["sell-ai-stock"] = { warehouse, warehouse_name, options: [ { id, label, disabled } ] }`. To move an item, call `POST /wp-json/wc/store/v1/cart/extensions` with `{ "namespace": "sell-ai-stock", "data": { "key": "<cart item key>", "warehouse": "<ID>" } }`.

---

## Universal connector – overview

One plugin, four ways to exchange data. Pick whatever your system supports; they can be combined.

| Direction | Channel | For systems that… |
|---|---|---|
| In (push) | `POST /wp-json/sell-ai-stock/v1/stock` | can call a URL (ERP, middleware, Make / n8n, scripts) |
| In (push) | `/wp-json/wc/v3/products` with `sellai_stock` | already integrate with WooCommerce's own API |
| In (pull) | **Data sources** (WooCommerce → Warehouses → Data sources) | Base (Baselinker), or a wholesaler's product file (XML, CSV, JSON) |
| Out (push) | **Webhooks** (WooCommerce → Warehouses → Webhooks) | need to know about stock changes and orders |

All incoming paths use the same sync service: the same validation, error codes, WooCommerce stock total and hooks.

---

## REST API for integrators

Base URL: `https://your-shop.example/wp-json/sell-ai-stock/v1`

### Authentication

Access is **denied by default**. A request is accepted when it carries either:

1. **An API token** (generate it under WooCommerce → Warehouses → API & integrations):
   - `X-SellAI-Stock-Token: <token>` (recommended, because some hosts strip `Authorization`), or
   - `Authorization: Bearer <token>`.
2. **Or a WordPress user with `manage_woocommerce`**, for example through an [application password](https://make.wordpress.org/core/2020/11/05/application-passwords-integration-guide/) (HTTP Basic).

The token is shown once and stored only as a SHA-256 hash. It is never accepted in the URL or request body. Regenerating the token invalidates the old one immediately. Always use HTTPS.

### Endpoints

| Method | Path | Purpose |
|---|---|---|
| `GET` | `/status` | Connection and authentication test |
| `GET` | `/warehouses` | List the warehouse registry |
| `POST` | `/warehouses` | Create or update warehouses (partial update by ID) |
| `GET` | `/stock?sku=…` or `?product_id=…` | Current stock and prices of one product |
| `POST` | `/stock` | **Bulk upsert** of stock and prices |

### `POST /stock`

Request:

```json
{
  "create_missing_warehouses": false,
  "dry_run": false,
  "items": [
    {
      "sku": "ABC-1",
      "timestamp": "2026-10-27T12:00:00Z",
      "replace": false,
      "warehouses": [
        { "warehouse_id": "WAW", "stock": 12, "price": 49.99 },
        { "warehouse_id": "KRK", "stock": 0 }
      ]
    },
    {
      "product_id": 456,
      "warehouses": [ { "warehouse_id": "WAW", "stock": 3, "price": null } ]
    }
  ]
}
```

| Field | Type | Required | Description |
|---|---|---|---|
| `items` | array | yes | 1–500 items (limit: `sellai_stock_sync_max_items` filter). |
| `create_missing_warehouses` | bool | no | Create unknown warehouse IDs in the registry (name from `warehouses[].name`). Default `false`: unknown IDs are rejected. |
| `dry_run` | bool | no | Validate and report without saving. Changed items get status `would_update`. |
| `items[].sku` | string | one of | Product or **variation** SKU. |
| `items[].product_id` | int | one of | Product or variation ID. When both are sent they must point to the same product. |
| `items[].warehouses` | array | yes | Entries to set. May be empty together with `replace: true` to remove all warehouses. |
| `items[].warehouses[].warehouse_id` | string | yes | Registry ID (`id` is accepted as an alias). Allowed characters: `A–Z a–z 0–9 _ - .`, max 64. |
| `items[].warehouses[].stock` | number | yes | **Absolute** stock. Negative values are stored as 0. |
| `items[].warehouses[].price` | number \| null | no | Absolute price, on the same tax basis as WooCommerce prices. `null` removes the override. Omitted = keep the current price. |
| `items[].warehouses[].name` | string | no | Name used only when the warehouse is created via `create_missing_warehouses`. |
| `items[].replace` | bool | no | `true`: warehouses not listed are removed from the product. `false` (default): only listed warehouses change. |
| `items[].timestamp` | ISO 8601 \| Unix (s or ms) | no | Source time of the data. Items older than the last applied timestamp for the product are skipped (`stale_update`). |

Response (HTTP 200 when the batch was processed, even if some items failed):

```json
{
  "success": false,
  "dry_run": false,
  "summary": { "received": 2, "updated": 1, "unchanged": 0, "skipped": 0, "failed": 1 },
  "results": [
    {
      "index": 0, "status": "updated", "product_id": 123, "sku": "ABC-1", "total_stock": 12,
      "warehouses": [
        { "warehouse_id": "WAW", "stock": 12, "price": 49.99 },
        { "warehouse_id": "KRK", "stock": 0, "price": null }
      ]
    },
    { "index": 1, "status": "error", "code": "product_not_found", "message": "Product not found.", "product_id": 456 }
  ]
}
```

`success` is `true` only when no item failed. `results[].index` is the position of the item in the request.

Item statuses: `updated`, `unchanged`, `would_update` (dry run), `skipped` (`stale_update`), `error`.

**Idempotency**: values are absolute, never deltas. Sending the same request again returns `unchanged` and writes nothing, so retries after timeouts are safe. Each item is applied completely or not at all.

### Error codes

Request-level (HTTP error status, standard WP REST error body `{ "code", "message", "data": { "status" } }`):

| HTTP | Code | Meaning |
|---|---|---|
| 401 | `sellai_stock_unauthorized` | Missing or invalid token / insufficient user |
| 400 | `sellai_stock_invalid_payload` | `items` / `warehouses` missing or malformed |
| 400 | `rest_invalid_param`, `rest_invalid_json` | Type validation by WordPress (e.g. `items` is not an array, invalid JSON) |
| 404 | `sellai_stock_product_not_found` | `GET /stock`: product not found |
| 413 | `sellai_stock_batch_too_large` | More items than the limit |

Item-level (`results[].code`):

| Code | Meaning |
|---|---|
| `missing_identifier` | Neither `sku` nor `product_id` sent |
| `product_not_found` | No product with that SKU / ID |
| `identifier_mismatch` | `sku` and `product_id` point to different products |
| `unsupported_product_type` | Variable, grouped or external parent: send the variation instead |
| `invalid_item` | Item is not a JSON object |
| `invalid_warehouses` | `warehouses` not an array, entry not an object or missing `warehouse_id` |
| `unknown_warehouse` | Warehouse ID not in the registry (and `create_missing_warehouses` is false) |
| `invalid_stock` | `stock` missing or not numeric |
| `invalid_price` | `price` negative or not numeric |
| `invalid_timestamp` | `timestamp` not parseable |
| `stale_update` | (status `skipped`) A newer timestamp was already applied |

### `POST /warehouses`

```json
{ "warehouses": [ { "id": "WAW", "name": "Warsaw", "enabled": true, "shipping_info": "Ships within 24 h", "min_order": 0, "shipping_methods": ["flat_rate:3"] } ] }
```

Only the keys you send are changed on existing warehouses. The response lists `created`, `updated` and the full registry.

### `GET /stock?sku=ABC-1`

```json
{
  "product_id": 123, "sku": "ABC-1", "wc_stock": 12, "total_stock": 12,
  "last_timestamp": "2026-10-27T12:00:00+00:00",
  "warehouses": [ { "warehouse_id": "WAW", "name": "Warsaw", "enabled": true, "stock": 12, "price": 49.99 } ]
}
```

### Examples

```bash
TOKEN='sais_…'
BASE='https://your-shop.example/wp-json/sell-ai-stock/v1'

curl -s "$BASE/status" -H "X-SellAI-Stock-Token: $TOKEN"

curl -s -X POST "$BASE/stock" \
  -H 'Content-Type: application/json' \
  -H "X-SellAI-Stock-Token: $TOKEN" \
  -d '{"items":[{"sku":"ABC-1","warehouses":[{"warehouse_id":"WAW","stock":12,"price":49.99}]}]}'
```

### Integration guidelines

- Send changes in batches of up to 500 items. For a full resync, page through your catalogue.
- Send `timestamp` when updates can arrive out of order, for example from webhooks or queues.
- Use `dry_run: true` to test the mapping of a new integration.
- Order lines carry the warehouse as order item meta `_sellai_stock_wh_id` / `_sellai_stock_wh_name`. Shipping lines carry the same keys. Read them through the WooCommerce REST API (`line_items[].meta_data`) to route orders to the right warehouse in your ERP.
- **Base (Baselinker)**: use the built-in Base data source (see [Base (Baselinker)](#base-baselinker)) – no adapter is needed.

---

## WooCommerce REST API compatibility

**Products and variations** (`/wc/v3/products`, `/wc/v3/products/{id}/variations/{id}`, `/batch`):

```json
PUT /wp-json/wc/v3/products/123
{ "sellai_stock": [ { "warehouse_id": "WAW", "stock": 12, "price": 49.99 } ] }
```

- Write formats: a list of `{ warehouse_id, stock, price }` (merge), `{ "replace": true, "warehouses": [...] }`, or `meta_data: [ { "key": "_sellai_stock", "value": { "WAW": { "stock": 12, "price": null } } } ]`.
- Same rules as `POST /stock` (absolute values, `price: null` = product price, unknown warehouses rejected).
- Updates are validated **before** the product is saved: an invalid payload returns `400 sellai_stock_<code>` and nothing is changed. When creating a product, the product is created first; an invalid warehouse payload then returns 400 without warehouse data.
- Responses include `sellai_stock` (current warehouses) and the updated `stock_quantity`.
- Authentication: the usual WooCommerce REST keys.

**Orders** (`/wc/v3/orders`): every `line_items[]` and `shipping_lines[]` entry has `"sellai_stock_warehouse": { "id": "WAW", "name": "Warsaw" }` (or `null`).

---

## Delivery times (Pro)

**WooCommerce → Warehouses → Delivery times** sets, for every warehouse:

| Field | Meaning |
|---|---|
| Dispatch time | Working days from the order to dispatch, `from – to`. `0` = the same day. Empty = the warehouse keeps its static *Shipping info* text. |
| Order by | Cut-off hour. Orders placed later count from the next dispatch day. Empty = the whole day counts. |
| Dispatch days | Weekdays the warehouse ships (default Monday–Friday). |
| When out of stock | Dispatch time for backorders (the product allows them and the warehouse has no stock, or the cart holds more than the warehouse stock). Empty = the same as above. |
| Courier | Working days from dispatch to the customer (Monday–Friday). Used for the estimated delivery date; empty = no date. |

Days off: Polish public holidays (fixed ones, Easter Sunday and Monday, Pentecost, Corpus Christi and, from 2025, Christmas Eve) can be skipped, and the shop can add its own dates (stocktaking, company holiday). Neither dispatch nor delivery is counted on these days. Everything is counted in the shop's time zone (Settings → General).

What customers see:

- **Product page and tile picker**: the shipping text of every warehouse becomes e.g. *Ships today if you order by 14:00 · delivery Mon, 9 Nov*, *Ships tomorrow*, *Ships on Monday*, *Ships in 3–5 working days*. With the countdown enabled, a small script turns the first one into *Ships today – order within 2 h 15 min*. The page carries the texts for the next four days (`window.sellaiStockEta`, attribute `data-sellai-eta`), so a page served from a full-page cache still switches from "today" to "tomorrow" at the cut-off hour.
- **Cart, mini cart, checkout** (classic and blocks): a *Delivery time* line under every item, counted for the quantity in the cart (more than the warehouse stock = backorder time).
- **Order** (thank-you page, account, e-mails, wp-admin): *Planned dispatch* and *Estimated delivery* as dates, saved at checkout in the line item meta `_sellai_stock_eta` (`ship_from`, `ship_to`, `deliver_from`, `deliver_to`, `Y-m-d`).

A different dispatch time for one product (e.g. a supplier that needs longer for it) is set in the product, in the warehouse table (*Dispatch time* column, also for each variation; a variation without its own value uses the parent product's).

For developers:

- `GET /wp-json/sell-ai-stock/v1/delivery/{product_id}?qty=1` (public, published products only) returns `warehouses[]` with `text`, `ship_from`, `ship_to`, `order_deadline` (ISO 8601 or `null`), `delivery_from`, `delivery_to`.
- `apply_filters( 'sellai_stock_eta', null, $product_id, $warehouse_id, $qty )` returns the same data in PHP (one warehouse, or all keyed by ID when `$warehouse_id` is `''`); `null` when Pro is not active or the warehouse has no dispatch time.
- Front-end: after rendering warehouse cards, the free plugin fires `document` event `sellai_stock_rendered` (`detail.root`); the Pro script refreshes the texts inside it.

## Outgoing webhooks (Pro)

Configure endpoints under **WooCommerce → Warehouses → Webhooks**. Each endpoint has its own events, signing secret and active flag.

| Event | When | `data` |
|---|---|---|
| `stock.changed` | Stock of one warehouse changed | `product_id, parent_id, sku, warehouse_id, warehouse_name, stock_before, stock, total_stock, reason` |
| `order.placed` | Classic or block checkout created an order | `order_id, order_number, status, currency, total, created_at, api_url, lines[] (sku, quantity, total, warehouse_id…), shipping[] (method, total, warehouse_id)` |
| `order.status_changed` | Any status change | same as `order.placed` + `status_from` |
| `ping` | "Save & test" in the admin | `message` |

`reason` is `order`, `restore`, `admin`, `sync` (API / pull), `import` (CSV) or `warehouse_removed` (warehouse deleted from the registry). By default, changes with `reason: sync` are **not** sent, so a system does not get its own updates echoed back. Tick "Also send stock changes made by the API / pull" to receive them anyway.

Customer details are not included; fetch them from `api_url` (WooCommerce REST) if needed.

**Delivery**: all events of one request go in one POST per endpoint:

```json
{
  "id": "6f1c…-uuid",
  "site": "https://shop.example/",
  "created_at": "2026-10-28T09:12:00+00:00",
  "events": [
    { "event": "stock.changed", "occurred_at": "2026-10-28T09:12:00+00:00",
      "data": { "product_id": 123, "sku": "ABC-1", "warehouse_id": "WAW", "stock_before": 5, "stock": 4, "total_stock": 7, "reason": "order" } }
  ]
}
```

Headers: `X-SellAI-Stock-Delivery` (unique ID, use it to drop duplicates), `X-SellAI-Stock-Timestamp`, `X-SellAI-Stock-Attempt`, `X-SellAI-Stock-Signature`.

**Verify the signature** (PHP example):

```php
$expected = 'sha256=' . hash_hmac( 'sha256', $_SERVER['HTTP_X_SELLAI_STOCK_TIMESTAMP'] . '.' . file_get_contents( 'php://input' ), $secret );
if ( ! hash_equals( $expected, $_SERVER['HTTP_X_SELLAI_STOCK_SIGNATURE'] ) ) { http_response_code( 401 ); exit; }
```

Answer with any 2xx status within 5 seconds. Other answers and timeouts go to the retry queue: after 5 min, 30 min, 2 h, 6 h and 24 h (6 attempts in total). Retries run on later requests, hourly via WP-Cron, with `wp sellai-stock webhooks retry`, or with `POST /wp-json/sell-ai-stock/v1/webhooks/retry` (API token). The admin shows the queue and the last 30 deliveries.

On PHP-FPM hosting the delivery happens after the visitor's response was sent, so checkout is not slowed down.

---

## Data sources (pull) (Pro)

Base or your wholesaler is the **source** of stock and prices; the shop only reads (nothing is sent back). Configure under **WooCommerce → Warehouses → Data sources**. A new source is either **a file link from a wholesaler** (below) or **Base (Baselinker)** (see [Base (Baselinker)](#base-baselinker)); connections to ERP systems are shown as "Coming soon".

1. **Connection** – the link to the file (JSON, XML or CSV; detected automatically), a login when the link needs one, and a schedule.
2. **Fetch an example product** – the plugin downloads the data, finds the list of products and the product code by itself and shows one product as a table: every field with its real value and a *What is it?* list next to it (product code, EAN, stock of a warehouse, a price, a custom field…). Choosing an option creates the mapping; "— not used —" removes it. Advanced users can open the raw data tree and click any node.
3. **What goes where** – every mapping is a card with a plain sentence and a worked example, e.g. *„net” (prices) goes to Regular price, adding 23 % VAT, with 10 % markup, rounded to .99. Example: 81.30 → 109.99*. Options are named for shop owners: *keep in reserve*, *show at most*, *with fewer than N pcs show "out of stock"*, *the price in your system is net – add VAT*, *markup %*, *round to .99*, *never below*; conditions and raw multipliers are under *More options*.
4. **Save & test** – shows, product by product, what a run would change (now → from the source), the errors and the identifiers not found in the shop. Nothing is saved.

### Base (Baselinker)

Choose **Base (Baselinker)** when adding a data source:

1. Paste the API token (Base panel → *My account → API*) and click **Connect to Base**. The token is stored encrypted; the plugin only calls read methods (`getInventories`, `getInventoryWarehouses`, `getInventoryPriceGroups`, `getInventoryProductsList`) – nothing is changed in Base.
2. Choose the **catalog** and how products are matched: **SKU** or **EAN** (the WooCommerce GTIN / EAN field). Variants in Base are matched to variations by their own SKU / EAN; a main product that has variants is skipped (its stock lives on the variations).
3. Next to every Base warehouse (`bl_…`, and the warehouses of connected shops / marketplaces) and every price group, choose where it goes in the shop: a warehouse's stock or price, the WooCommerce stock, the regular or sale price. Several Base warehouses sent to the same place are added up. A price group in another currency is flagged; prices in Base are gross, so when the shop enters prices without tax, VAT is removed automatically.
4. **Save & test** shows what a run would change; the schedule (hourly by default) does the rest.

The choices become ordinary field rules (`stock.bl_206` → a warehouse, `prices.105` → the regular price), so reserve, markup, rounding and the other options are available under *Details*. Products are read 1000 per request, so 10 000 products take 10 requests – well within the Base limit of 100 requests per minute. The API address can be changed with the `sellai_stock_base_endpoint` filter (e.g. for a proxy).

### Connection

| Setting | Notes |
|---|---|
| Format | JSON, XML (attributes as `@name`, text with attributes as `#text`, prefixed tags such as `g:price` without the prefix) or CSV (`;`, `,`, tab or `\|`, header row, Windows-1250 files converted). |
| Login | Asked for only when the link needs it: none, Bearer token, API key in a header, API key in the address, user + password (Basic). The secret is **encrypted** in the database (libsodium, key from the site salts) and never shown again. |
| Schedule | Manual / external cron, every 15 minutes, hourly, daily (WP-Cron), or `wp sellai-stock pull` / `POST /pull/<id>` from a system cron. |

### Matching products

SKU, **GTIN / EAN** (the WooCommerce field), the value of any meta field (e.g. `_supplier_code`) or the WooCommerce ID. Variations are matched by their own SKU / GTIN. Lookups are done in batches of 500. Identifiers that match nothing are listed under **Not found in the shop**.

### Field rules

A rule takes a value from a product row and writes it to one target:

| Target | Notes |
|---|---|
| Warehouse *X* – stock | Adds the product to the warehouse when needed. Several rows of one product (e.g. one per location) are added up. |
| Warehouse *X* – price | Only for warehouses the product has stock in (or gets stock in the same run). |
| Stock quantity | WooCommerce stock of products **without** warehouses (stores with one stock). Refused for products that use warehouses. |
| Regular price / Sale price | An empty or zero sale price removes the sale. A regular price of 0 is never written. |
| Custom field (meta) | Any meta key except WooCommerce internals (`_price`, `_stock`, `_sku` …). |

**Paths** (relative to one product row):

| Expression | Meaning |
|---|---|
| `qty`, `prices.net` | field, nested field |
| `stock.bl_123` | key of a map |
| `stocks[store=W1].qty` | element of a list whose `store` is `W1` (the picker writes this for you) |
| `stocks[*].qty` | sum over all elements |
| `qty_a + qty_b` | sum of several fields |
| `@id`, `#text` | XML attribute, XML text |

*Only when* limits a rule to rows where `field=value` (or `field!=value`), e.g. for sources with one row per product and warehouse.

**Adjustments**

- Stock: minus a safety stock, maximum, "below N show 0". Decimals are rounded down, negatives become 0.
- Price: markup %, net → gross or gross → net with a VAT rate, rounding (ending .99, ending .90, whole amount), minimum price; under *More options* also × multiplier and + amount.

Example – Base-style data `{"products":{"123":{"sku":"A","stock":{"bl_1":5,"bl_2":3},"prices":{"7":81.3}}}}`:

| Field | Goes to | Adjust |
|---|---|---|
| `stock.bl_1` | Warsaw – stock | minus 1 |
| `stock.bl_2` | Kraków – stock | |
| `prices.7` | Regular price | net → gross 23 %, ending .99 |

### Sources created before 1.8.1

Sources created earlier with the "ERP with an API" form (address, POST body, headers, pagination, warehouses named by the source) keep working and can still be edited; new ones of this kind cannot be added until the ERP connections are released.

### Large sources

Fetching and matching run in one request; applying runs in the background (WooCommerce Action Scheduler) in parts of 300 products when a source has more than that (filter `sellai_stock_pull_chunk_size`). The list shows the progress. A source never runs twice at the same time. The test checks the first 1000 matched products.

Each run stores its result: counts, the first changes and errors, and the identifiers not found in the shop – shown on the source page.

**Running**: "Run now" in the admin, `wp sellai-stock pull [<id>] [--dry-run]`, `POST /wp-json/sell-ai-stock/v1/pull/<id>?dry_run=1` (API token), or the schedule.

---

## Data exchange log

**WooCommerce → Warehouses → Log** shows every exchange with your other systems in plain language – runs of data sources, data sent to the API (`POST /stock`, WooCommerce REST, `sellai_stock_sync()`) and CSV imports:

- one card per run: source, how it started (by hand, on schedule, by an API call, by a server command), when, and a sentence such as *Checked 1 240 products: 12 products changed, 2 with a problem, 6 codes not found in the shop*;
- a status: *All good*, *Done, needs a look*, *Failed* – with what to do about connection errors (wrong API key, wrong address, the system is down or too slow, rate limits);
- **Show details**: what changed, product by product (*Warsaw – stock: 5 pcs → 3 pcs*, *Regular price: 100.00 → 99.99*), the problems and the codes the other system has but the shop does not;
- filters by source and "only runs that need a look", and a **product history** search (name or SKU);
- a box **Stock & prices from your systems** in the product editor with the latest changes of the product and its variations.

Tests (dry runs) are not logged. The log is kept for 30 days by default (Settings → Data exchange log, 1–365 days) and cleaned daily. Data: tables `{prefix}sellai_stock_runs` and `{prefix}sellai_stock_log`; filter `sellai_stock_log_enabled` turns logging off for a channel.

---

## CSV export and import

WooCommerce → Warehouses → **Stock & prices** → *Export CSV* / *Import CSV (preview first)*.

The export contains the products shown by the current filters (all products when no filter is set), one row per simple product or variation:

```
product_id;parent_id;sku;name;stock:WAW;price:WAW;stock:KRK;price:KRK
94;0;ABC-1;"Cable YDY 3x2.5";12;49,99;3;
98;97;VAR-RED;"Wire colour – Red";2;;;
```

- Separator `;` with decimal comma (opens directly in Excel set to Polish and most European languages) or `,` with decimal dot (English Excel, Google Sheets). The file is UTF-8 with BOM.
- `parent_id` and `name` are for reference only; they are not imported.
- Text cells starting with `=`, `+`, `-` or `@` are prefixed with `'` so a spreadsheet does not run them as formulas. The prefix is removed again on import.

**Import rules**

| | |
|---|---|
| Product match | `product_id` (or `id`); when empty, `sku`. |
| Columns | `stock:<WAREHOUSE_ID>` and optionally `price:<WAREHOUSE_ID>` (Polish `stan:` / `cena:` also accepted). IDs are case sensitive and must exist in the registry; other columns are listed as ignored. |
| Only what is in the file | Warehouses without a column in the file are not touched. You can import a file with just `sku;stock:WAW`. |
| Empty stock | The product is no longer sold from that warehouse (entry removed). |
| Empty price | Regular product price. Without a `price:` column, the current warehouse price is kept. |
| Numbers | Stock: whole number ≥ 0. Price: ≥ 0, comma or dot decimal, thousands separators allowed (`1 234,50`, `1,234.50`). |
| Skipped rows | Product not found, variable product (stock belongs to its variations), duplicate product, invalid number. Each is listed with its line number; the remaining rows are still imported. |
| Limits | 10 MB per upload, 50 000 rows per file. |

**Flow**: upload → preview (rows that change with their before/after values, ignored columns, errors) → *Apply import* or *Cancel*. On apply the file is compared with the current data again, so changes made in the meantime (orders, API) are not lost for products whose row did not change. The uploaded file is kept in a non-public folder (`uploads/sellai-stock-import`, protected by `.htaccess`) and deleted after applying or cancelling, or after a day at the latest.

Saved changes go through the same code as the table and the API: the WooCommerce stock is updated to the warehouse total, `sellai_stock_stock_changed` fires with reason `import`, and webhooks are sent.

```bash
wp sellai-stock export stock.csv [--delimiter=,] [--has=yes|no]
wp sellai-stock import stock.csv --dry-run   # show what would change
wp sellai-stock import stock.csv
```

---

## WP-CLI and system cron

```bash
wp sellai-stock pull                      # (Pro) all active sources
wp sellai-stock pull erp --dry-run        # (Pro) one source, nothing saved
wp sellai-stock webhooks retry [--force]  # (Pro) deliver queued webhooks
wp sellai-stock sync stock.json           # apply a file in the POST /stock format
wp sellai-stock export stock.csv          # CSV export (see "CSV export and import")
wp sellai-stock import stock.csv --dry-run
```

Example for a Plesk / cPanel cron (every 15 minutes), with WP-CLI:

```
*/15 * * * * cd /var/www/vhosts/shop.example/httpdocs && wp sellai-stock pull --quiet && wp sellai-stock webhooks retry --quiet
```

Without WP-CLI, call the URL instead:

```
*/15 * * * * curl -s -X POST -H "X-SellAI-Stock-Token: TOKEN" https://shop.example/wp-json/sell-ai-stock/v1/pull/erp
```

---

## PHP API and hooks for adapters

### Functions

```php
sellai_stock_get_warehouses( $enabled_only = true );   // registry
sellai_stock_get_product_warehouses( $product_id );    // [ id => [ id, name, stock, price, shipping_info, min_order ] ]
sellai_stock_sync( $items, $args );                    // same code path as POST /stock
sellai_stock_get_cart_item_warehouse( $cart_item );    // warehouse ID of a cart line
```

### Filters

| Filter | Arguments | Use |
|---|---|---|
| `sellai_stock_sync_items` | `$items, $args` | Convert a foreign payload into the canonical format |
| `sellai_stock_sync_item` | `$item, $args` | Adjust a single item |
| `sellai_stock_resolve_product_id` | `$product_id, $item` | Match products by EAN, ERP ID, … |
| `sellai_stock_map_warehouse_id` | `$warehouse_id, $entry, $item` | Map external warehouse codes |
| `sellai_stock_sync_max_items` | `$max` | Batch limit (default 500) |
| `sellai_stock_auto_assign_warehouse` | `$id, $owner_id, $qty, $list` | Custom assignment strategy |
| `sellai_stock_warehouse_price` | `$price, $product_id, $warehouse_id` | Dynamic prices |
| `sellai_stock_product_warehouses` | `$list, $product_id` | Hide or adjust warehouses per product |
| `sellai_stock_warehouses` | `$list, $enabled_only` | Registry |
| `sellai_stock_shipping_packages` | `$packages, $original` | Adjust per-warehouse packages |
| `sellai_stock_package_rates` | `$allowed, $rates, $wh_id, $package` | Per-warehouse rates |
| `sellai_stock_reduce_stock_on_order` | `$enabled, $order` | Per-order control of stock reduction |
| `sellai_stock_sync_wc_stock` | `$sync, $product_id` | Disable syncing the WooCommerce stock with the warehouse total |
| `sellai_stock_enqueue_assets` | `$needed` | Control where the front-end assets load |
| `sellai_stock_public_entry` | `$entry, $product, $wh` | Public data of one warehouse of a product (selector, picker, cart). Change `shippingInfo`; set `shippingEta` (printed as `data-sellai-eta` next to the shipping text) |
| `sellai_stock_eta` | `null, $product_id, $warehouse_id, $qty` | (Pro) Delivery time of a product: one warehouse, or all when `$warehouse_id` is `''` |
| `sellai_stock_admin_tabs` | `$tabs, $dev_mode` | Add tabs to the plugin page (render on `sellai_stock_admin_tab_{slug}`) |
| `sellai_stock_settings_defaults` / `sellai_stock_settings_sanitize` | `$defaults` / `$out, $input` | Add-on settings keys |
| `sellai_stock_start_steps` | `$steps` | Add steps to the Start checklist |
| `sellai_stock_log_sources` / `sellai_stock_log_source_labels` | `$sources` / `$labels` | Name add-on channels in the log |
| `sellai_stock_log_hint` | `$hint, $message` | Plain-language hint for an add-on's connection errors |
| `sellai_stock_dev_features_in_use` | `$in_use` | Keep the developer tabs visible |
| `sellai_stock_pro_state` / `sellai_stock_pro_license_url` | `$state` / `$url` | Reported by the Pro add-on |
| `sellai_stock_webhook_event_data` | `$data, $event` | (Pro) Change or drop (`null`) an outgoing event |
| `sellai_stock_pull_request_args` | `$args, $url, $source, $page` | Change the HTTP request of a data source (e.g. signing) |
| `sellai_stock_pull_response` | `$data, $source, $page` | Reshape a data source response before mapping |
| `sellai_stock_pull_resolve` | `$map, $identifiers, $source` | Custom product matching (identifier → product ID) |
| `sellai_stock_pull_chunk_size` | `$size` | Products per background part (default 300) |

### Actions

| Action | Arguments | When |
|---|---|---|
| `sellai_stock_loaded` | — | Plugin loaded; register adapters here (the Pro add-on boots here) |
| `sellai_stock_settings_rows` | `$settings, $option` | Add rows to the settings table |
| `sellai_stock_start_notices` | — | Notices at the top of the Start tab |
| `sellai_stock_api_endpoint_rows` | `$base` | Add rows to the endpoint list of the API tab |
| `sellai_stock_rest_register_routes` | `$namespace` | Register adapter REST routes |
| `sellai_stock_product_table_head` / `sellai_stock_product_table_cells` | `$product_id` / `$warehouse_id, $input_prefix, $product_id` | Extra columns in the product warehouse table |
| `sellai_stock_before_sync` / `sellai_stock_after_sync` | `$items, $args` / `$response, $items, $args` | Around a batch |
| `sellai_stock_item_synced` | `$product_id, $new, $old, $item, $args` | A product was updated by a sync |
| `sellai_stock_product_saved` | `$product_id, $new, $old, $reason` | Any change (`admin`, `sync`, `order`, `restore`, `import`, `warehouse_removed`) |
| `sellai_stock_stock_changed` | `$product_id, $warehouse_id, $before, $after, $reason` | Stock of one warehouse changed, e.g. to push back to an ERP |
| `sellai_stock_warehouses_removed` | `$warehouse_ids, $products` | Warehouses deleted from the registry and from all products |
| `sellai_stock_order_stock_reduced` / `sellai_stock_order_stock_restored` | `$order` | After per-warehouse order stock changes |
| `sellai_stock_webhook_delivered` | `$ok, $endpoint, $body, $code` | After each webhook delivery attempt |
| `sellai_stock_pull_finished` | `$result, $source` | After a data source ran (also after the last background part) |

### Example adapter

```php
add_action( 'sellai_stock_rest_register_routes', function ( $namespace ) {
	register_rest_route( $namespace, '/adapters/my-erp', array(
		'methods'             => 'POST',
		'permission_callback' => array( 'SellAI_Stock_REST_API', 'authorize' ), // same token check
		'callback'            => function ( WP_REST_Request $request ) {
			$items = array();
			foreach ( (array) $request->get_json_params() as $row ) { // e.g. [{ "code": "ABC-1", "store": "01", "qty": 5 }]
				$items[] = array(
					'sku'        => $row['code'],
					'warehouses' => array( array( 'warehouse_id' => 'ERP_' . $row['store'], 'stock' => $row['qty'] ) ),
				);
			}
			return rest_ensure_response( sellai_stock_sync( $items, array( 'source' => 'my-erp' ) ) );
		},
	) );
} );
```

---

## Data reference

| Where | Key | Content |
|---|---|---|
| Option | `sellai_stock_warehouses` | Registry: list of `{ id, name, enabled, shipping_info, min_order, shipping_methods[] }` |
| Option | `sellai_stock_settings` | General settings |
| Option | `sellai_stock_api_token` | `{ hash, hint, created }` (SHA-256, never the token itself) |
| Option | `sellai_stock_last_sync` | Summary of the last REST sync |
| Option | `sellai_stock_webhooks`, `sellai_stock_webhook_queue`, `sellai_stock_webhook_log` | Webhook endpoints (with signing secrets), retry queue, delivery log |
| Option | `sellai_stock_pull_sources` | Data sources (including their request headers / API keys) |
| Product / variation meta | `_sellai_stock` | `{ WAREHOUSE_ID: { stock: int, price: float\|null } }` |
| Product / variation meta | `_sellai_stock_synced_at` | Last applied sync timestamp |
| Cart item | `sellai_stock_wh` | Warehouse ID |
| Order line / shipping line meta | `_sellai_stock_wh_id`, `_sellai_stock_wh_name` | Warehouse of the line |
| Order line meta | `_sellai_stock_reduced` | Quantity taken from the warehouse (restored on cancel) |

On uninstall, data is deleted only when **Settings → Uninstall** is ticked. Order meta is always kept.

---

## Limitations and roadmap

- **Compatibility mode**: tested with the WooCommerce REST API, product saves and `wc_update_product_stock()`; integrations that bypass WooCommerce and write `_stock` directly in the database are not detected.
- **Base (Baselinker)**: reservations (`getInventoryProductsStock`) are not read – the stock is the stock shown in Base. The connector was tested against a recorded copy of the Base API; report any difference you see on a real account.
- **ERP systems**: a data source for ERP programs is "Coming soon" – it will be released once it is tested on real ERP systems. Developers can already push stock with the REST API.
- **One direction**: data sources only read from Base or the wholesaler file; the shop does not send stock or prices back.
- **Block product tiles** (Product Collection / "Add to cart" button block): no picker by default, the warehouse is assigned automatically and can be changed in the cart. You can enter the button selector under Settings → Product tiles to open the picker.
- **Block checkout "Local pickup" locations** (the pickup toggle of the checkout block) were not tested together with split packages. Regular shipping methods, including the classic local pickup method, are tested.

---

## Polski – szybki start

1. **Wtyczki → Dodaj nową → Wyślij wtyczkę na serwer** → `sell-ai-stock.zip` → Aktywuj. Polskie tłumaczenie jest w paczce.
2. Na kokpicie pojawi się przypomnienie, a w **WooCommerce → Magazyny → Zacznij tutaj** lista 4 kroków z paskiem postępu:
   1. **Dodaj magazyny lub dostawców** – wpisz same nazwy (np. „Magazyn główny”, „Hurtownia XYZ”); kody tworzą się same.
   2. **Wpisz stany i ceny** – w jednej tabeli dla wszystkich produktów albo przez eksport CSV → Excel → import (z podglądem zmian).
   3. **Wybierz wygląd** wyboru magazynu w sklepie – 5 stylów z podglądem albo „Domyślny wygląd mi pasuje”.
   4. **Podłącz Base lub hurtownię (opcjonalnie, dodatek Pro)** – „Link do pliku od hurtowni”: wklejasz link, klikasz *Pobierz przykładowy produkt* i przy każdym polu wybierasz, co to jest. Jeśli link wymaga logowania, wtyczka sama o to poprosi.
      **Base (Baselinker)**: wklejasz token API (Base → Moje konto → API), klikasz *Połącz z Base*, wybierasz katalog, a przy każdym magazynie i grupie cenowej z Base – gdzie ma trafić w sklepie.
3. Przy trudniejszych polach jest „?” z wyjaśnieniem. Opcje dla programistów (token API, webhooki, selektory motywu) są schowane – włączysz je w **Ustawienia → Dla programistów**.
4. Jeśli automatyczne pobieranie nie działa (np. RGB365 z wyłączonym WP-Cron), wtyczka pokaże instrukcję dla Pleska: *Zaplanowane zadania → Pobierz adres URL* z gotowym adresem do skopiowania.
5. **Masz już oficjalną integrację Base** (dodatek Pro) (albo inną wtyczkę, która wpisuje stany do WooCommerce)? Zostaw ją. W **Ustawienia → Inna integracja aktualizuje stany WooCommerce** wybierz magazyn, którego stan wpisuje (np. „Magazyn główny”). Wtyczka przepisze obecne stany do tego magazynu, a później każdą zmianę z integracji; Twoje kolejne magazyny są doliczane do sumy.
6. **Dziennik** opisuje zwykłym językiem każdą wymianę danych, a historia zmian jest też w edycji produktu.
7. Usunięcie magazynu (× i *Zapisz*) usuwa jego stany ze wszystkich produktów; żeby tylko go ukryć, odznacz *Aktywny*.

---

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
