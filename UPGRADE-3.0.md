# Upgrading to 3.0

Version 3.0 is a new product under the same name. The 2.x bundle collected the metrics of your stack in a worker and sent them to jmonitor.io. The 3.0 bundle records what your application does in its own database, reads its stack live, and shows both on a page of your application. It sends nothing to jmonitor.io.

- [From 2.x](#from-2x)
- [From jmonitor/easyadmin-bundle 1.x](#from-jmonitoreasyadmin-bundle-1x)
- [What turns on by itself](#what-turns-on-by-itself)

## From 2.x

Do steps 2 to 4 before step 5: Composer clears the cache when it is done, and the 3.0 bundle refuses to boot on the options of 2.x.

### 1. Stop the worker

Remove `jmonitor:collect` from Supervisor, systemd or whatever runs it. The command no longer exists, and 3.0 needs no worker.

### 2. Clean the configuration

In `config/packages/jmonitor.yaml`, remove `project_api_key`, `http_client` and `collectors`, in every `when@` block. `logger` stays. A file left with nothing but `jmonitor:` can be deleted: every option of 3.0 has a default.

Remove `JMONITOR_API_KEY` from your `.env` files and from the environment of your servers.

### 3. Replace the route

The `/jmonitor/php-metrics` endpoint is gone. In `config/routes/jmonitor.yaml`, replace the `jmonitor_expose_php_metrics` route, and its `when@prod` copy, with the import of the page:

```yaml
# config/routes/jmonitor.yaml
jmonitor:
    resource: '@JmonitorBundle/config/routes.php'
    prefix: /jmonitor
```

In `config/packages/security.yaml`, remove the firewall or the `access_control` rule you had set for `^/jmonitor/php-metrics$`. The page of 3.0 must sit behind one of your firewalls: see [Access](README.md#access).

### 4. Register the bundle everywhere

The recipe of 2.x registered the bundle for `dev` and `prod` only. Register it for every environment; recording stays off in `test`.

```php
// config/bundles.php
Jmonitor\JmonitorBundle\JmonitorBundle::class => ['all' => true],
```

### 5. Update the package

```bash
composer require jmonitor/jmonitor-bundle:^3.0
```

It now requires PHP 8.2 and `symfony/twig-bundle`, and conflicts with `doctrine/dbal` older than 3.8 and `doctrine/doctrine-bundle` older than 2.6.

### 6. Read what turns on by itself

See [below](#what-turns-on-by-itself): recording starts, and two tables are created.

### What replaces the collectors

The stack is no longer configured: it is detected from your application, and read when the page is displayed. See [The live stack](docs/stack.md).

| `collectors` of 2.x | In 3.0 |
|---|---|
| `system` | detected, on Linux; `stack.system` |
| `php`, and its `endpoint` | read in the web process, no endpoint; `stack.php` |
| `symfony`, with `flex` and `messenger` | `stack.symfony`, with `flex` and `messenger`; their `command` and `timeout` have no equivalent |
| `symfony.scheduler` | the `Scheduled tasks` section of the Background screen; `recording.scheduler` |
| `apache.server_status_url` | `stack.apache.endpoint` |
| `nginx.endpoint` | `stack.nginx.endpoint` |
| `caddy`, with `frankenphp: true` | `stack.frankenphp.endpoint`; Caddy in front of PHP-FPM is not read |
| `mysql.connection`, `postgresql.connection`, a service identifier | every MySQL, MariaDB and PostgreSQL connection of Doctrine is read; `stack.mysql.connections` and `stack.postgresql.connections` take connection names, such as `default` |
| `mysql.db_name` | the database of the connection |
| `postgresql.schema` | `stack.postgresql.schema` |
| `slow_queries` and its options | the 10 slowest queries on average, no option; `auto_create_extension` has no equivalent: [create the extension](docs/stack-servers.md#postgresql) yourself |
| `redis.dsn` | found in the cache, the sessions or `REDIS_URL`, or named under `stack.redis.connections`; `adapter` has no equivalent |
| `cloudflare` | no equivalent |

## From jmonitor/easyadmin-bundle 1.x

The pages of `jmonitor/easyadmin-bundle` are now part of this bundle, behind the `jmonitor.easyadmin` option. That option refuses to work while `jmonitor/easyadmin-bundle` is installed: both declare the same routes.

1. Delete the `jmonitor_easyadmin` configuration: Symfony refuses to boot with a configuration no bundle reads.
2. Swap the packages. The bundle conflicts with `doctrine/dbal` older than 3.8: update it first if needed.

   ```bash
   composer remove jmonitor/easyadmin-bundle
   composer require jmonitor/jmonitor-bundle
   ```

   Without Symfony Flex, remove the line of the former bundle from `config/bundles.php` and add the one of this bundle: see [Installation](README.md#installation).

3. Update EasyAdmin to 5.11.2 or later if needed.
4. Turn the option on, with `easyadmin: true` or with the permission you had:

   ```yaml
   # config/packages/jmonitor.yaml
   jmonitor:
       easyadmin:
           permission: ROLE_ADMIN
   ```

The menu link and its route name, `admin_jmonitor_index` for a dashboard whose route is `admin`, do not change. See [Inside EasyAdmin](docs/easyadmin.md).

### The options

| `jmonitor_easyadmin` | `jmonitor` |
|---|---|
| `permission` | `easyadmin.permission` |
| `exclude_connections` | `stack.exclude_connections` |
| `components.system`, `components.php` | `stack.system`, `stack.php` |
| `components.symfony.enabled`, `.flex`, `.messenger` | `stack.symfony.enabled`, `.flex`, `.messenger` |
| `components.symfony.scheduler` | `recording.scheduler`: the tasks show on the Background screen |
| `components.frankenphp`, `components.apache`, `components.nginx` (`enabled` and `endpoint`) | `stack.frankenphp`, `stack.apache`, `stack.nginx` (`enabled` and `endpoint`) |
| `components.mysql.enabled`, `.connections` | `stack.mysql.enabled`, `.connections` |
| `components.postgresql.enabled`, `.connections`, `.schema` | `stack.postgresql.enabled`, `.connections`, `.schema` |
| `components.redis.enabled`, `.connections` given as DSN | `stack.redis.enabled`, `.connections` |
| `cache_pool`, `polling_interval`, `static_ttl`, the `schema` of a single PostgreSQL connection, a Redis connection given as `{ service: … }`, `components.cloudflare` | no equivalent |

### The pages

- The former tabs now open from the top of the page, each from the name of its component. Their addresses, such as `/admin/jmonitor/mysql`, answer 404: the detail of MySQL is at `/admin/jmonitor/stack/mysql`, and so on for each component.
- The Messenger transports are counted on the Background screen: see [The queues of Messenger](docs/screens.md#the-queues-of-messenger).
- The Cloudflare tab has no equivalent.
- The pages also show what your application does: Requests, Queries, Cache, HTTP, Exceptions, Users and Background.

## What turns on by itself

Once 3.0 is installed, without any configuration:

- **Recording starts**, except in the `test` environment: requests, SQL queries, commands, messages, scheduled tasks, outgoing HTTP calls, cache, exceptions and users. `recording.enabled: false` turns it off.
- **Two tables are created** in your default Doctrine connection, at the first write: `jmonitor_aggregates` and `jmonitor_keys`. Doctrine migrations will not try to drop them. If the database user of your application may not create tables, run `php bin/console jmonitor:setup` at deployment with a user that may.
- **The identifier of each signed-in user is stored** in clear in `jmonitor_keys`, with the text of the SQL queries. `recording.users: false` goes without the users.
- **The `/jmonitor` page is open in debug mode**, and answers 404 otherwise until you set `dashboard.permission`.

What is recorded, and what never is, is in [Recording](docs/recording.md).
