# Reading your servers

JMonitor finds the servers of your application by itself. Some need a setting before it can read them; until then, the page says what is missing.

## Nginx

Read at `http://localhost/nginx_status`:

```nginx
location = /nginx_status {
    stub_status;
    allow 127.0.0.1;
    allow ::1;
    deny all;
}
```

## Apache

Turn `mod_status` on. Read at `http://localhost/server-status`:

```apache
<Location "/server-status">
    SetHandler server-status
    Require local
</Location>
```

If your `.htaccess` sends everything to `index.php`, add `RewriteCond %{REQUEST_URI} !=/server-status` before its `RewriteRule`.

## FrankenPHP

Turn the metrics on in the Caddyfile. Read at `http://localhost:2019/metrics`:

```caddyfile
{
	metrics
}
```

## PHP and the web server in two containers

Allow the address of the PHP container on the status page, and give JMonitor its address:

```yaml
# config/packages/jmonitor.yaml
jmonitor:
    stack:
        nginx:                   # or apache
            endpoint: 'http://nginx/nginx_status'
```

## MySQL and MariaDB

Only the slowest queries need a privilege:

```sql
GRANT SELECT ON performance_schema.events_statements_summary_by_digest TO 'app'@'%';
```

On MariaDB, also set `performance_schema = ON` in the configuration of the server, then restart it.

## PostgreSQL

To see the sessions of the other roles:

```sql
GRANT pg_monitor TO app;
```

To see the slowest queries, load `pg_stat_statements`, restart the server, then create the extension:

```ini
# postgresql.conf
shared_preload_libraries = 'pg_stat_statements'
```

```sql
CREATE EXTENSION IF NOT EXISTS pg_stat_statements;
```

## Redis and Valkey

The `redis` extension or `predis/predis` is required. The servers of your cache and of your sessions, or else `REDIS_URL`, are found by themselves. To choose them yourself:

```yaml
# config/packages/jmonitor.yaml
jmonitor:
    stack:
        redis:
            connections:
                cache: '%env(REDIS_URL)%'
                queues: 'redis://queues:6379'
```

## Outgoing calls

JMonitor makes three outgoing calls of its own, never with your recorded data:

- `endoflife.date`, for the support dates: `stack.end_of_life: false` turns it off;
- `packagist.org`, for the security advisories, when `composer audit` gives none: it receives the names of your production packages, private ones included. `stack.symfony.advisories: false` turns it off;
- GitHub, for the latest releases of the packages the page shows.
