# Plan: Doli-Shopify module (Dolibarr <-> Shopify sync)

Status: decisions confirmed (see end), not implemented. Implement in a new session, task by task.

## Goal

A custom Dolibarr module **Doli-Shopify** (directory `htdocs/custom/dolishopify`, descriptor
`modDoliShopify`, module id `500400`) that connects one Shopify store to Dolibarr and keeps
collections, products, variants, metafields and stock in sync in both directions.

## Scope

1. Settings page with Shopify credentials and a **Test connection** button.
2. On first successful connection: create warehouse **"Shopify (<store name>)"** automatically.
3. Sync collections: Shopify collection = Dolibarr product category.
4. Sync products: title, description, SKU, barcode, price, status, options/variants, metafields, stock.
5. **Sync all products** button on the settings page (full import, runs in batches).
6. Cron job every 1 minute: two-way delta sync.
   - Dolibarr side: product changed => set a "dirty" flag => pushed on next run.
   - Shopify side: new sale (order) => stock movement in Dolibarr.

Out of scope for v1 (can be added later): images, customers, creating Dolibarr orders/invoices
from Shopify orders, multiple Shopify stores, multiple Shopify locations.

## Shopify API facts

- Use the **Admin GraphQL API** (REST Admin API is legacy). Endpoint:
  `https://<shop>.myshopify.com/admin/api/<version>/graphql.json`, header `X-Shopify-Access-Token`.
- Authentication: two supported ways, chosen on the settings page.
  - Admin API access token (`shpat_...`) from an existing custom app.
  - Client ID + Client secret of an app created in the Shopify Dev Dashboard. The module
    gets a token with the client-credentials grant and refreshes it before it expires.
- Required access scopes: `read_products, write_products, read_inventory, write_inventory,
  read_locations, read_orders` (+ `read_publications` if we publish to sales channels).
- Rate limit: GraphQL cost-based throttle. Read `extensions.cost.throttleStatus` from each
  response and sleep when `currentlyAvailable` is low. Retry on `THROTTLED`.
- Full import of large catalogs: `bulkOperationRunQuery` (JSONL result). Delta sync: normal
  paginated queries with `query: "updated_at:>'<last cursor time>'"`.
- Products: `productSet` mutation creates/updates product + options + variants in one call.
- Stock: `inventorySetQuantities` (name `available`) with `compareQuantity` to avoid
  overwriting a sale that happened in between.
- Metafields: `metafieldsSet`; definitions via `metafieldDefinitions(ownerType: PRODUCT)`.

## Data model mapping

| Shopify | Dolibarr |
|---|---|
| Shop (name, currency) | Constants `DOLISHOPIFY_SHOP_NAME`, currency check vs `MAIN_MONNAIE` |
| Location (one, chosen in settings) | Warehouse "Shopify (<store name>)" (`Entrepot`) |
| Collection (custom + smart) | Product category (`Categorie`, type product), under parent category "Shopify" |
| Product | Parent product (`Product`), or simple product if it has only the default variant |
| Product option **Size** / **Color** only | Dolibarr attribute chosen in settings as Size / Color (`ProductAttribute`). Other options/attributes are not synced. |
| Option value (S, M, L) | Attribute value (`ProductAttributeValue`) |
| Variant | Variant product (`ProductCombination` + child `Product`) |
| Variant SKU / barcode | Child product `ref` (or extrafield if SKU empty) / `barcode` |
| Variant price (one-way, Dolibarr -> Shopify) | Child product price **excl. tax** (`price`, not `price_ttc`) |
| `descriptionHtml` | `description` |
| `title`, `status`, `vendor`, `productType`, `tags`, `handle`, SEO title/description | `label`, `status`/`status_buy`, product extrafields `shopify_vendor`, `shopify_type`, `shopify_tags`, `shopify_handle`, `shopify_seo_title`, `shopify_seo_desc` |
| Product metafield `namespace.key` | Product extrafield `shopify_mf_<namespace>_<key>` (created automatically from Shopify metafield definitions; type mapped: text/number/boolean/date/json->text) |
| Inventory level `available` at the chosen location | Stock of child product in the Shopify warehouse |

Notes:
- Smart collections are rule-based in Shopify. They are imported to Dolibarr categories but
  category changes in Dolibarr are pushed only for custom (manual) collections.
- Variant price in Dolibarr is set through `ProductCombination::$variation_price` and
  `update()`, not directly on the child product (same rule as in the fastproduct plan).
- Reuse the cartesian / combination creation idea from `mystore`, but no cross-module dependency.

## New tables

- `llx_dolishopify_link` — one row per synced object.
  - `rowid, entity, object_type` (`product`, `variant`, `category`, `attribute`, `attrvalue`)
  - `fk_object` (Dolibarr id), `shopify_gid` (e.g. `gid://shopify/ProductVariant/123`)
  - `shopify_inventory_item_gid` (variants only)
  - `shopify_updated_at` (last seen Shopify `updatedAt`)
  - `dirty` (0/1: changed in Dolibarr, must be pushed), `dirty_fields` (bitmask: data, stock, category)
  - `last_pushed_at`, `last_pulled_at`, `last_error`, `last_stock_qty` (last value known on both sides)
  - Unique keys: `(entity, object_type, fk_object)` and `(entity, object_type, shopify_gid)`.
- `llx_dolishopify_order` — processed Shopify orders (idempotency).
  - `rowid, entity, shopify_order_gid, order_name, processed_at, status, fk_stock_movements (json)`
- `llx_dolishopify_log` — sync runs: start/end, direction, counts, errors. Shown on a log page.

## Settings page (`admin/setup.php`)

Fields:
- Shop domain (`mystore.myshopify.com`)
- API version (default: current stable, for example `2026-10`)
- Auth mode: Access token | Client credentials
- Admin API access token (password field, stored encrypted with `dolEncrypt`)
- Client ID, Client secret (password field, encrypted)
- Shopify location (select, filled after connection test)
- Size attribute (select of Dolibarr `ProductAttribute`, default: attribute with ref/label `Size`)
- Color attribute (select, default: attribute with ref/label `Color`)
- Price level (if `PRODUIT_MULTIPRICES`): which Dolibarr price level is pushed (default 1)
- Enable cron sync (yes/no)

Buttons:
- **Test connection**: calls `query { shop { name currencyCode } locations(first:50) { ... } }`.
  On success: save shop name, fill the location select, create the warehouse
  "Shopify (<shop name>)" if no warehouse is linked yet (`DOLISHOPIFY_WAREHOUSE_ID`).
  Idempotent: never creates a second warehouse.
- **Sync collections**: runs collection import now.
- **Sync all products**: full import. Runs as a background job (sets
  `DOLISHOPIFY_FULL_SYNC_REQUESTED=1`, cron picks it up with a bulk operation), because a large
  catalog does not finish inside one HTTP request. Page shows progress from `llx_dolishopify_log`.

## Classes

- `class/shopifyclient.class.php` — HTTP + GraphQL, auth/token refresh, throttle handling,
  bulk operation start/poll/download. No Dolibarr business logic.
- `class/shopifycollectionsync.class.php` — collections <-> categories.
- `class/shopifyproductsync.class.php` — products, options, variants, metafields.
- `class/shopifystocksync.class.php` — inventory push, order-based stock import.
- `class/shopifylink.class.php` — CRUD for `llx_dolishopify_link`, dirty flag helpers.
- `class/dolishopifycron.class.php` — `runSync()` called by Dolibarr cron.
- `core/triggers/interface_96_modDoliShopify_DoliShopifyDirty.class.php` — sets dirty flags.

## Dirty flag (Dolibarr -> Shopify)

Trigger listens to:
- `PRODUCT_MODIFY`, `PRODUCT_PRICE_MODIFY` => `dirty_fields |= data`
- `STOCK_MOVEMENT` in the Shopify warehouse => `dirty_fields |= stock`
- `CATEGORY_LINK`, `CATEGORY_UNLINK`, `CATEGORY_MODIFY` => `dirty_fields |= category`
- `PRODUCT_CREATE` for products in a category marked "push to Shopify" => new product (see open decision)

Loop prevention: while the sync writes to Dolibarr, it sets a static flag
(`DoliShopifySync::$inSync = true`). The trigger ignores events while the flag is set.

## Cron job (every 1 minute)

Descriptor entry: `jobtype method`, `frequency 1`, `unitfrequency 60`,
test `isModEnabled("dolishopify") && isModEnabled("stock") && isModEnabled("categorie")`.
Requires a system cron that runs `scripts/cron/cron_run_jobs.php` every minute (check the
production server).

Run order in `runSync()`:
1. Take a lock (`DOLISHOPIFY_CRON_LOCK` with timestamp; skip if another run started < 5 min ago).
2. **Pull orders** (Shopify -> Dolibarr stock): orders with `updated_at > last cursor`.
   - New order not in `llx_dolishopify_order`: for each line with a linked variant, remove
     quantity from the Shopify warehouse (`Product::correct_stock`, movement label
     "Shopify order #1001"). Record the order.
   - Cancelled order / refund with restock: add quantity back once (tracked per refund id).
   - Update `last_stock_qty` on the link so the push step does not echo the change back.
3. **Pull product changes** (Shopify -> Dolibarr): products with `updated_at > last cursor`,
   update Dolibarr unless the link is dirty (conflict rule decides).
4. **Pull collection changes**.
5. **Push dirty rows** (Dolibarr -> Shopify), max N per run (for example 50) to stay under
   1 minute and inside the rate limit:
   - data => `productSet` + `metafieldsSet` (price = Dolibarr price excl. tax)
   - stock => `inventorySetQuantities` with `compareQuantity = last_stock_qty`.
     On mismatch: re-pull orders, recompute, retry next run.
   - category => `collectionAddProducts` / `collectionRemoveProducts`
   - Clear the dirty flag only on success; store `last_error` on failure.
6. Save cursors, write `llx_dolishopify_log`, release lock.
7. If a full sync is requested: start or continue the bulk operation instead of steps 3-4.

## Permissions

`500401` read sync log, `500402` configure + run manual sync.

## Tests

PHPUnit tests in `test/` like nopcommerce, with a fake `ShopifyClient` (recorded JSON responses):
- mapping of a product with 2 options / 6 variants to attributes + combinations
- order import is idempotent (same order twice => one movement)
- cancel/refund restocks once
- dirty flag set by trigger, not set during sync (loop prevention)
- stock push with compareQuantity mismatch => no overwrite
- warehouse created once only

## Implementation tasks (in order)

1. Module skeleton: descriptor, SQL tables, extrafields, rights, menu, langs (en_US, + project languages).
2. `ShopifyClient` + settings page + Test connection + warehouse creation.
3. Collection sync.
4. Product sync (pull) incl. options/variants/metafields + **Sync all products** (bulk op).
5. Stock: initial stock import, order-based stock import.
6. Dirty trigger + push (data, stock, category).
7. Cron job, lock, log page.
8. Tests + doc (`doc/setup.md`: how to create the Shopify app and scopes).

## Confirmed decisions

1. **Master data owner.** Shopify is master at first import. After that, the side changed
   last wins, except a dirty Dolibarr row always wins over a Shopify change.
2. **Products created in Dolibarr** are pushed to Shopify only when they are in a category
   linked to a Shopify collection (custom collection). Otherwise they stay Dolibarr-only.
3. **Shopify sales in Dolibarr** = stock movement only in v1. No Dolibarr customer order,
   invoice or third party.
4. **Stock is reduced when the order is created** in Shopify. Cancelled order or refund with
   restock adds the quantity back, once.
5. **First sync matches existing Dolibarr products** by SKU = `ref` first, then by barcode,
   before creating new products.
6. **Price is one-way, Dolibarr -> Shopify, excluding tax.**
   - Push Dolibarr `price` (HT) of the product / variant, never `price_ttc`.
   - Shopify price changes are never pulled; the next push overwrites them.
   - On first import, Shopify price is used only to create missing products in Dolibarr
     (treated as HT), then Dolibarr owns it.
   - Shopify store must have "All prices include tax" **off**, otherwise Shopify reads the
     pushed HT price as TTC. Test connection reads `shop.taxesIncluded` and shows a warning when true.
7. **Only Size and Color attributes are synced.**
   - Settings map one Dolibarr attribute to Size and one to Color (default: match by ref/label).
     If an attribute does not exist on the Dolibarr side, that option is not synced.
   - Shopify -> Dolibarr: only options named Size / Color (case-insensitive) are mapped to
     attributes. Missing attribute values are created under the mapped attribute.
   - Dolibarr -> Shopify: only Size / Color combinations are pushed as options (max 2, inside
     Shopify's limit of 3).
   - A product with another option or attribute that makes variants differ (for example
     Size + Material) cannot be mapped without duplicates: it is skipped and logged with an error.
