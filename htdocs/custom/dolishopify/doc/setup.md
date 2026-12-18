# Doli-Shopify setup

## 1. Shopify app and access

Doli-Shopify connects to one Shopify store through the Admin GraphQL API. Use one of the two
authentication modes.

### Client credentials (app created in the Dev Dashboard)

1. Open the Shopify Dev Dashboard (<https://dev.shopify.com/dashboard>) and create an app.
2. In the app version, select the access scopes listed below, then release the version.
3. Install the app on your store. The client credentials grant works only for a store of the same
   organization as the app.
4. Copy the **Client ID** and **Client secret** from the app settings.

The module requests the access token itself and renews it before it expires.

### Access token (existing custom app)

Use this mode only if you already have a custom app with an Admin API access token (`shpat_...`).
Check that the app has the scopes below.

### Required scopes

`read_products`, `write_products`, `read_inventory`, `write_inventory`, `read_locations`,
`read_orders`

### Access to bulk queries

**Sync all products** uses a Shopify bulk query. In the Dev Dashboard, open the app, go to
**Settings > Access requests** and click **Enable bulk queries**. Without this, the full sync fails
with "Access denied for bulkOperationRunQuery field". Shopify removes the access when the app runs
no bulk query for some time (the Dev Dashboard says 60 days). Enable it again before the next full sync.

### Access to orders (protected customer data)

`read_orders` is not enough. Shopify also requires that the app is allowed to access protected
customer data. In the Dev Dashboard, open the app, go to **Settings > Access requests**, click
**Manage** next to **Protected customer data**, click **Select** under **Level 1: Customer data**,
choose the reason (order management) and click **Save**. No Level 2 field is needed. Without this,
the order sync fails with "This app is not approved to access the Order object". The module reads no customer name, address or email.

## 2. Shopify tax setting

Turn **off** the setting that includes tax in product prices ("All prices include tax", in
**Settings > Taxes and duties**). Doli-Shopify sends prices **excluding tax**. With the setting on,
Shopify reads them as tax included, and you sell below your price. **Test connection** shows a
warning when the setting is on.

## 3. Dolibarr settings

1. Enable the module **Doli-Shopify**. It also enables Products, Stock, Categories and Variants.
   After each update of the module code, disable and enable it again, so that new table columns are
   created.
2. Open the module setup and fill in:
   - **Shop domain**: `mystore.myshopify.com`.
   - **Admin API version**: from `2026-04` to `2026-07` (default `2026-07`).
   - **Authentication mode** and the matching token, or client ID and secret.
3. Click **Test connection**. On success the module creates the warehouse
   **Shopify (store name)** once, and fills the list of locations.
4. Select the **Shopify location**. Only this location is synchronised.
5. Select the Size and Color attributes (see below), then **Save**.

The Shopify and Dolibarr currencies should be the same. Prices are not converted.

### Size and Color attributes

Only the options **Size** and **Color** are synchronised. Create the attributes in
**Products > Variant attributes**, then map them:

| Dolibarr attribute | Shopify option name |
|---|---|
| Size attribute | Setting **Shopify option name for size**, default `Size` |
| Color attribute | Setting **Shopify option name for color**, default `Color` |

If your products use other names, for example `Veličina` and `Boja`, enter them in the two settings.
The case does not matter. One name per setting.

An attribute with the reference or label `Size` or `Color` is preselected. Save the page to store
the choice. Missing attribute values (S, M, Red, ...) are created during the import.

A product whose variants differ by another option (for example Material), or by Size/Color without
a mapped attribute, is **skipped** and logged as an error. Another option with a single value does
not block the import.

## 4. Scheduled sync (system cron required)

The sync runs as the Dolibarr scheduled job **Doli-Shopify sync**, every minute. Dolibarr does not
start scheduled jobs by itself: the server needs a system cron that runs
`scripts/cron/cron_run_jobs.php` every minute.

1. Enable the Dolibarr module **Scheduled jobs**. If Doli-Shopify was already enabled before the job
   was added, disable and enable it once so that the job is created.
2. In **Home > Setup > Modules > Scheduled jobs**, set or read the security key (`CRON_KEY`).
3. Add this line to the crontab of the web server user (`crontab -e -u www-data`). Replace the path,
   the key and the Dolibarr login that runs the jobs:

   ```
   * * * * * php /var/www/html/dolibarr/scripts/cron/cron_run_jobs.php SECURITY_KEY LOGIN > /var/log/dolibarr_cron.log 2>&1
   ```

   With Docker, run it from the host, for example
   `* * * * * docker exec -u www-data CONTAINER php /var/www/scripts/cron/cron_run_jobs.php SECURITY_KEY LOGIN`
   (check the path inside the container).
4. In the Doli-Shopify settings, set **Enable cron sync** to yes. The job does nothing while this is
   off or before a successful **Test connection**.

### Behaviour

- Only one run at a time. The lock is the constant `DOLISHOPIFY_CRON_LOCK`. A lock with no activity
  for 5 minutes is taken over.
- A run stops pushing after 45 seconds. The remaining items are pushed by the next runs.
- Runs and errors are listed in **Products > Shopify sync log**. Empty runs are removed from the log
  after one day.

## 5. First "Sync all products"

Click **Sync all products** in the module setup. The import starts with the next scheduled run, or
immediately with **Check now**. Shopify first prepares an export (a bulk operation), then the module
processes it. The setup page shows the progress.

For every Shopify product:

1. Each variant is matched to an existing Dolibarr product by **SKU = reference**, then by
   **barcode**. A matched product is not duplicated.
2. **Matched products are overwritten with Shopify data**: label, description, status and the
   Shopify fields (for variants: status only). Their price is not changed. The barcode is filled
   only when empty.
3. Other products are created. The Shopify price is used as the Dolibarr price excluding tax. This
   happens only at creation.
4. The stock of the Shopify warehouse is set to the available quantity at the selected location
   (movement "Shopify initial stock"). Untracked variants get no stock.
5. Collections become product categories under the category **Shopify**, and products are put in
   them.
6. Product metafields with a definition become product extrafields.

Orders placed before the import (or before the first scheduled run, if that comes first) are not
imported. Their quantities are already part of the initial stock.

Make a database backup before the first import into a Dolibarr that already has products.

After the import, Dolibarr owns the prices. A Shopify price is overwritten the next time the product
is pushed, that is, after a change in Dolibarr. See [sync.md](sync.md).
