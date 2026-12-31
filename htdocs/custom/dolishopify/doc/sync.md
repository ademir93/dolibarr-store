# Doli-Shopify synchronisation rules

A Shopify sale is always recorded as a stock movement, also when Dolibarr forbids negative stock.
The stock in the Shopify warehouse can then be below zero.

## Field mapping

Direction: **both** = imported from Shopify and pushed from Dolibarr. A push happens only for items
changed in Dolibarr.

| Shopify | Dolibarr | Direction | Notes |
|---|---|---|---|
| Product | Product, or parent product when there are several variants | both | |
| Variant | Variant product (combination) | both | |
| `title` | Label | both | A variant label is managed by Dolibarr |
| `descriptionHtml` | Description | both | |
| `status` | On sale / On purchase | both | Active = 1. Draft and archived = 0, pushed back as Draft |
| `vendor`, `productType`, `tags`, `handle` | Extrafields `shopify_vendor`, `shopify_type`, `shopify_tags`, `shopify_handle` | both | |
| SEO title and description | Extrafields `shopify_seo_title`, `shopify_seo_desc` | both | |
| Variant SKU | Product reference | both | Without SKU, a reference is generated and pushed as SKU on the next push |
| Variant barcode | Barcode | both | Import fills only an empty barcode |
| Variant price | Price excluding tax | Dolibarr to Shopify | Imported only when a product or variant is created |
| Options Size and Color | Mapped attributes and their values | both | The Shopify option names are settings |
| Product metafield `namespace.key` | Extrafield `shopify_mf_<namespace>_<key>` | both | Only metafields with a definition. An empty extrafield does not clear the metafield |
| Available quantity at the selected location | Stock in the Shopify warehouse | see [Stock](#stock) | |
| Orders, cancellations, refunds with restock | Stock movements | Shopify to Dolibarr | |
| Collection (custom and smart) | Product category under "Shopify" | Shopify to Dolibarr | |
| Collection membership | Product in the category | both | Smart collections: Shopify to Dolibarr only |

## Conflict rules

1. **Master data.** Shopify is master at the first import. After that, the last change wins, except
   that a product changed in Dolibarr and not yet pushed always wins over a Shopify change.
2. **Products created in Dolibarr** are pushed only when they are in a category linked to a custom
   collection. Other products stay in Dolibarr only.
3. **Shopify sales** create stock movements only. No Dolibarr order, invoice or third party.
4. **Stock is removed when the order is created** in Shopify. A cancelled order, or a refund with
   restock, adds the quantity back once.
5. **Matching** of existing Dolibarr products is by SKU = reference, then by barcode.
6. **Price is one-way**, Dolibarr to Shopify, excluding tax. Shopify price changes are never
   imported. The next push overwrites them.
7. **Only Size and Color** options and attributes are synchronised. A product that needs another
   option to distinguish its variants is skipped and logged.

## Stock

- Dolibarr to Shopify: only the Shopify warehouse counts. The push states the last synchronised
  quantity, and Shopify refuses it when the quantity changed in the meantime. After an order, the
  next run imports the order and retries.
- Shopify to Dolibarr: only the initial import and orders.
- **A manual stock change in the Shopify admin is not imported.** The next Dolibarr push for that
  variant is refused and stays in the error list. To resolve it, set the Shopify quantity back to
  the last synchronised value (column `last_stock_qty` of `llx_dolishopify_link`), or set that
  column to `NULL` to let Dolibarr overwrite Shopify. Change stock in Dolibarr to avoid this.
- Orders placed before the synchronisation started do not move stock.

## Options that are not synchronised

A Shopify product can have an option that the module does not synchronise, with a single value.
When you change such a product in Dolibarr, the module updates its data, prices, SKUs and barcodes
without replacing its options and variants. A variant added in Dolibarr is then **not** created in
Shopify, and the product is listed in error. Add the variant in Shopify.

In other cases the push replaces the options and variants of the product with those of Dolibarr.

## Not synchronised

- Images.
- Customers.
- Dolibarr orders and invoices.
- Options and attributes other than Size and Color.
- Deletions of products, variants and collections, in both directions. A product deleted in
  Dolibarr is created again when Shopify changes it.
- Category names and descriptions from Dolibarr to Shopify, and new collections from Dolibarr.
- Other Shopify locations and other Dolibarr warehouses.

## Errors

**Products > Shopify sync log** lists the runs and the links in error. **Retry all** pushes the
items in error again, and Dolibarr data then overwrites Shopify data.
