# Doli-Shopify setup

## Scheduled sync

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
