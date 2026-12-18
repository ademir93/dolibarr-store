# Doli-Shopify testing

## Automated checks (2026-12-18)

| Check | Result |
|---|---|
| PHPUnit 9.6.36, `test/`, PHP 8.4 | 96 tests, 490 assertions, all pass |
| PHPStan 2.1.12 with `phpstan.neon.dist`, module without `test/` | No module issue left. The remaining messages come from analysing the module alone (`main.inc.php` include paths, `llxHeader`, `llxFooter`) |

The tests use in-memory replacements for the database and a fake Shopify HTTP layer. They do not
verify the SQL of the module or the answers of the real Shopify API. The end-to-end test below does.

Run the tests from the module folder:

```bash
phpunit --no-configuration test/
```

## End-to-end test with a Shopify development store

**Status: all steps run on 2026-12-18** against a development store. Steps 4 to 8 and 12 used a
draft test product (`TEST Dolibarr sync`, later set to active) and a test collection. The order steps
used order #1050 (created after the connection) and order #1024 (placed before it).

Not covered: cancelling an order placed before the connection **with** restock. Shopify reported
`NO_RESTOCK` for #1024. The unit tests cover that case.

Findings of the run:

- Order #1050 failed because Dolibarr forbids negative stock and the sold products had no stock.
  Fixed: a Shopify sale is always recorded. The next run made one movement per line, a further run
  made none.

- Saving a parent product in Dolibarr sets each variant price again from the parent price and the
  variant price difference. This is Dolibarr behaviour. To change the price of one variant, change
  its price difference, or change the variant price after the parent.

- The store uses the option names `Boja` and `Veličina`. Fixed: the names are now settings.
- The full sync was refused until bulk queries were enabled for the app (see [setup.md](setup.md)).
  Before that, the import ran through the paginated product query: 433 products and 2576 variants on
  the first run, 34 more products after the next fix.
- The bulk full sync then ran in 21 seconds: 467 products updated, none created, no errors, no new
  stock movement.
- Products with emoji in the title or description were rejected, because the database connection is
  `utf8`. Fixed: emoji are dropped from titles and kept as HTML entities in descriptions.
- The orders query was refused until the app had Level 1 access to protected customer data.
- The first order sync stored its start date and made no stock movement.
- The requested query cost is 362 for products and 429 for orders, below the limit of 1,000.
- Two pairs of collections have equal titles. Fixed: the second category gets the handle as suffix.
- The local tables had no `is_smart` column until the module was initialised again.
- 34 collections imported as categories. A second run updated them and created none.
- The imported products got 1 % VAT, the Dolibarr default for Serbia on the test instance.
- The Shopify currency is RSD and the Dolibarr currency is EUR.

Preparation: a development store with "All prices include tax" off, an app as described in
[setup.md](setup.md), and a Dolibarr test database.

In the store, create at least:

- A product without variants, with SKU and stock.
- A product with options Size and Color, with SKUs and stock.
- A product with one extra option that has a single value.
- A product with a variant that does not track inventory.
- A manual collection that contains some of these products.
- One order placed before the module is connected.

| # | Step | Expected result | Result |
|---|---|---|---|
| 1 | Save the settings, click **Test connection** | Shop name and locations shown, warehouse "Shopify (name)" created once | Passed |
| 2 | **Sync all products**, **Check now** | Products, variants, categories, memberships and stock imported. No error about query cost | Passed |
| 3 | Run **Sync all products** again | No duplicate product, no stock change | Passed |
| 4 | Enable the cron sync, wait two runs | No error in the sync log. The orders query is accepted | Passed |
| 5 | Change stock in the Shopify warehouse in Dolibarr | Shopify shows the new quantity after one run | Passed |
| 6 | Change a price and a label in Dolibarr | Shopify shows the price excluding tax and the label. Collections unchanged | Passed |
| 7 | Change the product with the extra option in Dolibarr | The extra option stays in Shopify | Passed |
| 8 | Change the untracked product in Dolibarr | The variant stays untracked | Passed |
| 9 | Place an order in Shopify | Stock movement in Dolibarr after one run, once | Passed after fix |
| 10 | Cancel the order with restock | Quantity added back once | Passed |
| 11 | Cancel the order placed before the connection | No double count | Passed (cancelled without restock) |
| 12 | Add a product to a new category that is linked to a collection | The product is added to the collection | Passed |

In step 2 and step 4, also check the requested cost of the product and order queries
(`extensions.cost.requestedQueryCost`). Shopify refuses a single query above 1,000 points.
