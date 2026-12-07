# Plan: Fast Product module (Quick Create)

Status: decisions confirmed, not implemented. Implement in a new session, task by task.

## Goal

A custom Dolibarr module `fastproduct` with one page, **Quick Create**, that creates a
product with a much smaller form than `product/card.php?action=create`:

| Field | Behaviour |
|---|---|
| Name | Required. Saved as product `label`. |
| Warehouse | Select of open warehouses. Required when module `stock` is enabled. Saved as `fk_default_warehouse` (variants inherit it) and used as the target warehouse for the initial quantities in step 2. |
| Variations | Multi-select of all attribute values (grouped by attribute). Shown only if module `variants` is enabled. On save, one variant is created per combination (cartesian product). |
| Price | Number input. Uses the default price base type (`PRODUCT_PRICE_BASE_TYPE`, HT or TTC) and the default VAT rate, same as the original page. |
| Barcode | Shown only if module `barcode` is enabled and `BARCODE_USE_ON_PRODUCT` is set, with the same permission check, barcode-type select, auto-numbering and validation as the original page. |

The page works in two steps on the same URL:

- **Step 1 (create):** the fields above. Submit creates the parent product and all variants.
- **Step 2 (stock and prices):** the page reloads as `quickcreate.php?id=<parent id>`. Step 1 fields stay visible (read-only), and a new section opens under them: one row per variant, with the variant name, a quantity input and a price input (prefilled with the parent price). Submit adds the quantities as stock into the selected warehouse and saves changed prices.

Example: product "Jeans", attribute Size with S, M, L, XL. After step 1 the new section shows:

| Variant | Quantity | Price |
|---|---|---|
| S | [ ] | [49.00] |
| M | [ ] | [49.00] |
| L | [ ] | [49.00] |
| XL | [ ] | [49.00] |

With two attributes (Size x Color) there is one row per combination, for example "S / Red". A product without variants shows one row for the product itself.

Left menu entry: **Products > Quick Create**, placed right after **Statistics**.

## Facts found in the codebase (Dolibarr core)

- Original create form and save logic: `htdocs/product/card.php`
  - Barcode generator loading: lines ~1411-1427 (`BARCODE_PRODUCT_ADDON_NUM`, `$conf->modules_parts['barcode']`).
  - Barcode create permission: line ~234 (`$createbarcode`, `MAIN_USE_ADVANCED_PERMS` + `barcode->creer_advance`).
  - Barcode display permission: line ~1607 (`barcode->lire_advance`).
  - Barcode form: lines ~1612-1640 (`FormBarCode::selectBarcodeType`, `PRODUIT_DEFAULT_BARCODE_TYPE`, `$modBarCodeProduct->getNextValue()`, hidden `barcode_auto`).
  - Barcode save: lines ~619-633 (sets `barcode_type`, `barcode`, and `barcode_type_code/coder/label` via `fetch_barcode()` on a stdobject).
  - Warehouse select: line ~1660 (`FormProduct::selectWarehouses(..., 'fk_default_warehouse', 'warehouseopen', 1, ...)`).
  - Price input: lines ~1862-1864, save at lines ~558-570.
  - Ref generation: lines ~148 and ~1461 (`PRODUCT_CODEPRODUCT_ADDON`, default `mod_codeproduct_leopard`), `PRODUCT_GENERATE_REF_AFTER_FORM` at line ~736.
- Variants API: `htdocs/variants/class/ProductCombination.class.php::createProductCombination()` (line ~759).
  - Clones the parent, so the variant inherits `fk_default_warehouse`.
  - Sets `$newproduct->barcode = -1` so each variant gets its own (auto) barcode.
  - Builds variant ref as `parentref` + `PRODUIT_ATTRIBUTES_SEPARATOR` + value ref.
- Variant price change: set `ProductCombination::$variation_price` (= new price - parent price, `variation_price_percentage = 0`) and call `ProductCombination::update($user)`; it calls `updateProperties()`, which recomputes the child product price (line ~410 / ~516). Do not edit the child price directly: the next parent price change would overwrite it.
- Variant list for step 2: `ProductCombination::fetchAllByFkProductParent($parentid, true)`; label from `fk_product_child` product (`ref` / description) or the combination values.
- Stock in: `Product::correct_stock($user, $warehouseid, $qty, 0, $label)` (`htdocs/product/class/product.class.php` ~6205; movement `0` = add).
- Attribute lists: `ProductAttribute::fetchAll()`, `ProductAttributeValue::fetchAllByProductAttribute()`.
- Existing cartesian-product logic: `htdocs/custom/mystore/class/actions_mystore.class.php::createAllVariantCombinations()` (line ~299). Reuse the idea, not the class (no cross-module dependency).
- Menu: core products left menu is built in `htdocs/core/menus/standard/eldy.lib.php` (~2195-2218). Module entries with `fk_menu => 'fk_mainmenu=products,fk_leftmenu=product'` are appended after the last child of the Products block by `Menubase::menuLeftCharger()`, which is after Statistics.
- Module ids in use: `500100` (mystore), `500200` (nopcommerce). Use `500300`.

## Confirmed decisions

1. **Product ref.** If the ref numbering module is automatic (`code_auto`), use `getNextValue()`. Otherwise generate the ref from the name (slug, upper case, max 128 chars), with a numeric suffix if it already exists.
2. **Warehouse.** Required (when `stock` is enabled). Default warehouse of parent and variants, and the warehouse that receives the step-2 quantities.
3. **Variant price.** Same as parent by default. The user can change the price of each variant in step 2.
4. **Product type.** Always `type = 0`, on sale and on purchase.
5. **After save.** Stay on Quick Create, open step 2 (quantity + price per variant).

## Tasks

Each task is small enough for one commit. Do them in order.

### Task 1 - Module skeleton

Create `htdocs/custom/fastproduct/`:

- `core/modules/modFastProduct.class.php`
  - `numero = 500300`, `rights_class = 'fastproduct'`, family `products`, picto `product`.
  - `depends = array('modProduct')`. Barcode, stock and variants are optional (checked at runtime).
  - `langfiles = array('fastproduct@fastproduct')`.
  - No own rights: the page uses `product->creer`.
  - No SQL tables, no config page (optional later).
  - One `leftblock` hook (`class/actions_fastproduct.class.php`) to order the menu entry, see Task 2.
- `langs/en_US/fastproduct.lang` with `ModuleFastProductName`, `ModuleFastProductDesc`, `QuickCreate`, `QuickCreateTitle`, `Variations`, `VariationsHelp`, `QuickCreateStockAndPrices`, `QuickCreateInitialStock`, `ErrorTooManyCombinations` etc.
- `README.md` (short).

Done when: module shows in Setup > Modules and can be enabled without errors.

### Task 2 - Left menu entry

In `modFastProduct` add one menu:

```php
$this->menu[$r++] = array(
	'fk_menu'  => 'fk_mainmenu=products,fk_leftmenu=product',
	'type'     => 'left',
	'titre'    => 'QuickCreate',
	'mainmenu' => 'products',
	'leftmenu' => 'fastproduct',
	'url'      => '/fastproduct/quickcreate.php',
	'langs'    => 'fastproduct@fastproduct',
	'position' => 1000 + $r,
	'enabled'  => "isModEnabled('fastproduct') && isModEnabled('product')",
	'perms'    => '$user->hasRight("product", "creer")',
	'target'   => '',
	'user'     => 0,
);
```

Done when: after disable + enable of the module, "Quick Create" shows under Products, directly after Statistics. Check that it still sits after Statistics when `CATEGORY_EDIT_IN_MENU_NOT_IN_POPUP` is on (Categories is a separate level-1 entry; adjust if needed).

### Task 3 - Page shell and step-1 form (GET)

Create `htdocs/custom/fastproduct/quickcreate.php`:

- Standard custom-module bootstrap (`main.inc.php` lookup loop, like `mystore/mystoreindex.php`).
- Access: `if (!$user->hasRight('product', 'creer')) accessforbidden();`
- `llxHeader('', $langs->trans('QuickCreateTitle'), '', '', 0, 0, '', '', '', 'mod-fastproduct page-quickcreate');`
- Page mode: no `id` = step 1 (editable form); `id` set = step 2 (see Task 6).
- Form `method="POST"`, `token`, `action=add`.
- Fields, in this order, in a `table.border.centpercent`, `fieldrequired` on Name and Warehouse:
  1. Name: `<input name="label">`.
  2. Warehouse: `FormProduct::selectWarehouses(GETPOSTINT('fk_default_warehouse'), 'fk_default_warehouse', 'warehouseopen', 1, ...)` if `isModEnabled('stock')`. Preselect when only one open warehouse exists.
  3. Variations: `<select name="features[]" multiple>` with one `<optgroup>` per attribute (`ProductAttribute::fetchAll()`), options `value="<attrid>-<valueid>"` (same format as `variants/combinations.php`). Use select2 (`ajax_combobox()` or `$form->multiselectarray()`-style) for search. Only if `isModEnabled('variants')`.
  4. Price: `<input name="price">` + `Form::selectPriceBaseType(getDolGlobalString('PRODUCT_PRICE_BASE_TYPE'), 'price_base_type')`.
  5. Barcode: copy the block from `product/card.php` ~1607-1640, including the generator loading (~1411-1427), the `lire_advance` check, `selectBarcodeType`, `getNextValue()` prefill and hidden `barcode_auto`.
- Buttons: Create / Cancel (`$form->buttonsSaveCancel('Create')`).
- Re-fill all fields from POST when the form comes back with an error.

Done when: the page renders with each optional field hidden when its module is off.

### Task 4 - Step-1 save: parent product (POST `action=add`, no variants yet)

With CSRF token check:

1. Validate: label required; warehouse required when `stock` is on; price numeric and >= 0 if set; barcode via `$product->check_barcode()` when filled.
2. Build ref (decision 1).
3. Fill `Product`: `ref`, `label`, `type = 0`, `status = 1`, `status_buy = 1`, `price_base_type`, `price` or `price_ttc`, `tva_tx` = default VAT (`get_default_tva($mysoc, $mysoc)`), `fk_default_warehouse`.
4. Barcode: same as `product/card.php` ~619-633 (`barcode_type`, `barcode`, `barcode_type_code/coder/label` via `fetch_barcode()`); respect `$createbarcode` (`creer_advance`).
5. `$db->begin()`, `$product->create($user)`; on error rollback + `setEventMessages()` and show step 1 again with POST values.
6. On success: commit, then redirect (POST-redirect-GET) to `quickcreate.php?id=<id>` with a success message.

Done when: a plain product is created with label, price, VAT, default warehouse and barcode identical to what the original page stores for the same input, and the page lands on step 2.

### Task 5 - Step-1 save: variant combinations

Put the logic in `htdocs/custom/fastproduct/lib/fastproduct.lib.php`:

- `fastproductGroupFeatures(array $features)`: parse `attrid-valueid`, validate both ids exist, deduplicate, group by attribute.
- `fastproductCartesian(array $grouped)`: return list of combinations `array(attrid => valueid, ...)`.
- In the Task 4 handler, after `$product->create()` and inside the same transaction, call `ProductCombination::createProductCombination($user, $product, $combination, array())` for each combination (price impact 0, so variants start at the parent price).
- Guard: cap the number of combinations (for example 200) and show an error above it.
- Any failure rolls back the parent and all variants.

Done when: selecting Size {S, M} and Color {Red, Blue} creates 1 parent + 4 variants, each with the default warehouse and its own barcode (auto, when a barcode generator is set).

### Task 6 - Step-2 section: quantity and price per variant (GET with `id`)

When `id` is set:

- Fetch the parent (`Product::fetch`), check it exists and the user can create products. Refuse a variant id (only parents).
- Show the step-1 data read-only (name with `getNomUrl(1)`, warehouse, price, barcode) and a link to the full product card.
- Under it, a new section (`load_fiche_titre($langs->trans('QuickCreateStockAndPrices'))`) with a form `action=savestock`:
  - Table `noborder centpercent`, header: Variant | Quantity | Price (+ price base type label HT/TTC).
  - Rows from `ProductCombination::fetchAllByFkProductParent($id, true)`. Variant label = values of the combination joined with " / " (for example "S", or "S / Red"); add the child ref as small text.
  - Inputs: `qty[<childid>]` (empty = 0, integer or decimal per `MAIN_MAX_DECIMALS_STOCK`), `price[<childid>]` prefilled with the current child price in the parent's base type.
  - No variants: one row for the parent itself (`qty[<parentid>]`, `price[<parentid>]`).
  - Show the current stock in the selected warehouse per row (useful if the page is opened again).
- Buttons: Save / "Create another product" (link to `quickcreate.php` without `id`).

Done when: the "Jeans" example shows rows S, M, L, XL with quantity and prefilled price inputs.

### Task 7 - Step-2 save (POST `action=savestock`)

With CSRF token check, in one transaction:

1. Validate all rows: quantity >= 0 numeric, price >= 0 numeric; child ids must belong to this parent (or be the parent itself when no variants). Abort with errors on any invalid row, keep entered values.
2. Quantity > 0: `$child->correct_stock($user, $parent->fk_default_warehouse, $qty, 0, $langs->trans('QuickCreateInitialStock'), 0, 'FASTPRODUCT-'.dol_print_date(dol_now(), '%Y%m%d%H%M%S'))`. Skip when module `stock` is off.
3. Price changed (variant): set `$comb->variation_price = newprice - parentprice` (same base type, HT or TTC), `variation_price_percentage = 0`, `$comb->update($user)` (recomputes child price via `updateProperties`).
4. Price changed (no variants, parent row): `$product->updatePrice($newprice, $price_base_type, $user, $product->tva_tx)`.
5. Commit, success message "Stock and prices saved", reload step 2 (POST-redirect-GET) so current stock shows the new values. Submitting again adds stock again: show the current stock column so this is visible.

Done when: Jeans S=5, M=10 -> stock movements of +5 and +10 in the selected warehouse; changing XL price to 55 changes only the XL variant price; parent price unchanged.

### Task 8 - Polish

- Link to the full product form ("Advanced create") on step 1.
- `backtopage` support.
- Translations for every language used in production.

### Task 9 - Verification

- Manual test matrix: barcode on/off, barcode generator set/not set, `MAIN_USE_ADVANCED_PERMS` on with/without `barcode->creer_advance`, stock on/off, variants on/off, price HT vs TTC, duplicate barcode, duplicate name/ref, 1 attribute vs 2 attributes, product without variants, step 2 saved twice, tampered child id in step 2, user without `product->creer` (no menu, page forbidden).
- Check the stock movements list (`product/stock/movement_list.php`) shows the step-2 movements with the right warehouse and label.
- `php -l` on all new files; run PHPCS with the repo ruleset (`dev/setup/codesniffer/ruleset.xml`) on `htdocs/custom/fastproduct`.
- Deploy note: the module must be enabled on production (menus are stored in DB at enable time). No core files are changed, so nothing goes into `mystore/doc/CORE-CHANGES.md`.

## Out of scope

Description, images, categories, multiprices (price levels), customer prices, extrafields, lots/serials, weight.
