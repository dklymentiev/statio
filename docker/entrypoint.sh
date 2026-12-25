#!/bin/sh
set -e

# 1. Run pending migrations (safe to re-run; tracks applied in schema_migrations)
php /app/scripts/migrate.php 2>&1 

# 2. Ensure partitions exist for the next 12 months
php /app/scripts/ensure-partitions.php 2>&1 

# 3. A folder docker made for a volume belongs to root; the app writes there as www-data
chown www-data:www-data /app/data /app/logs

# 4. Hand off to supervisord (nginx + php-fpm)
exec supervisord -c /etc/supervisor/conf.d/statio.conf -n
