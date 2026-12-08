# Fast Product

Adds **Products > Quick Create**, a short form to create a product and its variants.

- Requires the Products module. Stock, Variants and Barcode are optional.
- No permissions of its own: uses `product->creer`.
- Menus and hooks are stored in the database. Disable and enable the module after changing them.
- A `leftblock` hook keeps Quick Create right after Statistics. Without it, the entry
  goes below Tags/categories when `CATEGORY_EDIT_IN_MENU_NOT_IN_POPUP` is on.

Status: module skeleton and menu entry only. The page `quickcreate.php` is not written yet.
See `docs/plans/fast-product-module.md`.
