# The live stack

The top of the page (`/jmonitor`) tells whether the server, PHP, Symfony, the web server that answers, and the MySQL, MariaDB, PostgreSQL, Redis and Valkey servers of your application are fine right now. Nothing is stored in the database: they are read when the page is displayed, and found from the configuration of your application.

What each server needs before it can be read, a status page or a privilege, is in [The servers of the stack](stack-servers.md).

## What it shows

The server, with its processor, its memory and its disk, then one name per component, in the state of the worst of its servers or connections: it tells its worst critical or warning check on hover, or its `Info` checks, by a blue dot, when it is healthy, and opens the detail of its component over the page: `/jmonitor/stack/system`, `/jmonitor/stack/php`, `/jmonitor/stack/symfony`, `/jmonitor/stack/frankenphp`, `/jmonitor/stack/apache`, `/jmonitor/stack/nginx`, `/jmonitor/stack/mysql`, `/jmonitor/stack/postgresql` and `/jmonitor/stack/redis`. A detail lists every check of the component, with why it matters and what to change, then its figures and its settings. When none is raised, it says that no problem is detected: this only covers the checks listed [below](#checks), on what the bundle could read. A component with several servers or connections opens on the worst one, and its detail leads to the others. `/jmonitor/stack` is the page itself.

![The detail of a Redis server](images/stack-redis.png)

- A component that was looked for and not found keeps a greyed-out pill, with the reason on hover or on a tap.
- A component that cannot be read stays on the page, and its detail says why.
- The Server card is read on Linux only. In a container, the load is the one of the host node, so a high load is only an `Info` there.
- The curves of the CPU, the memory and the disk draw the web server that answered over the other servers of the period, and a minute without a measure leaves a gap: see [The curves of the server](recording.md#the-curves-of-the-server).

## When it reads

Nothing is read while nobody looks at it: no listener and no scheduled task reads the stack. Only the CPU, the memory and the disk of the server are also measured when the recording writes to the database, for their curves.

- What is read is kept in the cache for a lifetime of its own: 10 seconds for the figures of the server, PHP, Symfony, the web server, the databases and Redis. However many people watch the page, each web server reads them at most once every 10 seconds, and a database or a Redis server is read at most once every 10 seconds for all your web servers.
- A value that takes longer to read shows `Reading…` and fills in within a few seconds.
- The values that take longer, such as the end-of-life dates or the outdated Flex recipes, are only read during a refresh, never while the page is being displayed.
- `Read again now`, in the detail of a component, forgets what the cache holds of that component and reads it again, apart from the end-of-life dates. It works at most once every 10 seconds for the same component.

## Configuration

Defaults, all optional:

```yaml
# config/packages/jmonitor.yaml
jmonitor:
    stack:
        enabled: true            # false: no stack on the page and nothing read; `stack: false` does the same
        end_of_life: true        # look up the support dates on endoflife.date, once a day
        exclude_connections: []  # Doctrine connections never read, as fnmatch patterns, e.g. ['*_replica']
        system: auto             # auto | true | false
        php: auto
        symfony:
            enabled: auto        # `symfony: false` does the same
            flex: true           # run `composer recipes` once an hour to list the outdated Flex recipes
            advisories: true     # look up the security advisories of the installed packages, once an hour
            messenger: true      # count the messages waiting in each transport, on the Background screen
        frankenphp:
            enabled: auto
            endpoint: 'http://localhost:2019/metrics'
        apache:
            enabled: auto
            endpoint: 'http://localhost/server-status'
        nginx:
            enabled: auto
            endpoint: 'http://localhost/nginx_status'
        mysql:
            enabled: auto
            connections: []      # names of the Doctrine connections to read, e.g. ['default', 'reports']; all of them when empty
        postgresql:
            enabled: auto
            connections: []      # names of the Doctrine connections to read; all of them when empty
            schema: public       # schema whose tables are counted and sized, for every connection
        redis:
            enabled: auto
            connections: {}      # DSN of the servers to read, each under an id, e.g. { cache: '%env(REDIS_URL)%' }
```

- `auto` reads the component when it is found, and shows it as not detected otherwise. `true` keeps it on the page when it cannot be read, and its detail says why. `false` never reads it. A component also takes the value alone: `nginx: false`.
- `stack` and `stack.enabled` cannot be read from an environment variable: the services of the stack are registered when the container is built.

## What it reads outside PHP

Each with its switch under `stack`:

| What | Time limit | How often | Switch |
|---|---|---|---|
| The status page of the web server | 2 s | at most once every 10 seconds on each web server | `frankenphp`, `apache`, `nginx` |
| An HTTPS request to `endoflife.date` for PHP, Symfony, Apache, Nginx, MySQL, MariaDB, PostgreSQL, Redis and Valkey | 3 s | once a day for each, shared by all your web servers | `end_of_life` |
| `composer recipes`, in the project directory, when `symfony/flex` is installed | 5 s | once an hour on each web server | `symfony.flex` |
| `composer audit --no-dev --no-plugins`, in the project directory; when Composer gives no report, an HTTPS request to `packagist.org` | 10 s, then 5 s | once an hour on each web server | `symfony.advisories` |
| `nginx -V`, `nginx -T` and `getconf _NPROCESSORS_ONLN`, when Nginx serves the page | 3 s each | once an hour on each web server | `nginx` |
| `frankenphp version`, when FrankenPHP serves the page | 3 s | once an hour on each web server | `frankenphp` |
| `bin/console jmonitor:stack:queues`, when the Background screen is displayed | 3 s | at most once every 30 seconds, shared by all your web servers | `symfony.messenger` |
| The MySQL or MariaDB server of each Doctrine connection | 10 s without an answer; up to 30 s to open a connection; longer on a connection your application holds open | its status at most once every 10 seconds, the rest once a minute to once an hour | `mysql` |
| The PostgreSQL database of each Doctrine connection | up to 30 s to open a connection; no bound once it is open | its statistics at most once every 10 seconds, the rest once a minute to once an hour | `postgresql` |
| `INFO` on each Redis or Valkey server | 1 s to connect, 2 s for the answer | at most once every 10 seconds | `redis` |

- None of these delays the first display of the screen: they run when the page reads what it still lacks or what has gone out of date.
- A command runs in the environment of PHP, without the headers of the web request, as its user, who must be able to run it. When it cannot, the screen says so: an `Info` check on the detail of its component, the card of the Flex recipes for `composer recipes`, a notice on the detail of Nginx when `nginx -T` gives no settings, or `Not counted` in `Queues`. A command that cannot be found is tried again an hour later.
- Turned off, `end_of_life` skips the end-of-life and security-fixes checks, `symfony.flex` hides the Flex recipes, and `symfony.advisories` hides the security advisories and the abandoned packages.
- The request to `packagist.org` sends the names of the installed packages, those of private repositories included, without their versions; it leaves out the application itself and the packages only required for development. `composer audit` asks the repositories of your `composer.json`, as it does from a terminal.
- Composer applies the `audit` section of your `composer.json`, such as the advisories it ignores, and names the abandoned packages. `packagist.org` does neither: every advisory that affects an installed version is listed, and no abandoned package is.

## The recommendations of Symfony

The detail of Symfony compares the application with the [performance page of Symfony](https://symfony.com/doc/current/performance.html), each line beside the value Symfony recommends: in green when it is followed, in orange when it is not.

| Line | Followed when |
|---|---|
| `OPcache` | OPcache is enabled |
| `deepclone extension` | the `deepclone` extension is loaded; the line only shows on a Symfony that uses it |
| `Composer autoloader` | every Composer autoloader is authoritative (`composer dump-autoload --no-dev --classmap-authoritative`) |
| `Service container` | the container is dumped into a single file (`.container.dumper.inline_factories: true`) |
| `Enabled locales` | `framework.enabled_locales` names the locales; the line only shows when the Translation component is installed |
| `opcache.memory_consumption` | 256 MB or more |
| `opcache.interned_strings_buffer` | 32 MB or more |
| `opcache.max_accelerated_files` | 16,230 or more, which OPcache rounds up to 32,531; the line shows the rounded value |
| `opcache.validate_timestamps` | off |
| `opcache.preload` | a file is set |
| `realpath_cache_size` | 4,096,000 bytes or more |
| `realpath_cache_ttl` | 600 seconds or more |

- They are the same in every environment: a development setup shows in orange what production would show in orange with the same settings.
- A line in orange is not a check: it has no identifier, and changes neither the state of Symfony nor the counters of the header. Only `realpath_cache_size` and `realpath_cache_ttl` are also checks; silenced by `ignore_checks`, their lines are neither green nor orange.
- The detail of PHP follows the same rule for the `preload` and `revalidate_freq` lines of OPcache: in orange without a preloaded file, and while `opcache.validate_timestamps` is on. They are not checks either.
- The settings are those of the PHP that answers the web request, not those of the command line.
- `Last deploy` is the time the service container was built: the last time the cache was cleared or warmed up, which a deployment does. In debug mode the container is built again each time a configuration file changes.

## The cache of the stack

The values live in the `jmonitor.stack.cache` pool, built on `cache.app` with keys of their own. It shows in `cache:pool:list` and in the Cache panel of the profiler, `cache:pool:clear jmonitor.stack.cache` empties it, and its reads are not counted on the Cache screen.

The stack needs a cache that keeps its values from one request to the next. With `cache.app` on the `array` or `null` adapter, or a cache that is down, the screen says so and only shows what PHP reads in its own process, without the end-of-life dates, the Flex recipes, the security advisories or the queues.

## Several web servers

Each web server keeps its own figures in that cache, under its host name: those of the server, PHP, Symfony and the web server are those of the web server that answered, while those of the databases and of Redis are shared. When a refresh is answered by another web server than the one before, as behind a load balancer, a line above the title says so.

In containers, give each web server its own host name: two containers that share one, through a fixed `hostname` in Compose for instance, mix their values.

## Checks

To silence a check, add its identifier to `jmonitor.ignore_checks`, the list that also [silences those of the application](screens.md#silencing-a-check): it is no longer shown, nor counted in the state of its component nor in the counters of the header. A check is a `Warning` unless the table says otherwise.

| Identifier | Raised when |
|---|---|
| `system.memory` | memory is 85% used or more on average over the last 10 minutes, from [the measures of the server](recording.md#the-curves-of-the-server), so that a short peak raises nothing (`Critical` from 95%, on average or at the time of the reading); without a measure in those minutes, the reading alone is judged |
| `system.disk` | the disk is 85% full or more (`Critical` from 95%) |
| `system.load` | the load over 1 minute reaches 100% of the CPU cores (`Critical` from 200%, `Info` in a container) |
| `php.opcache_disabled` | OPcache is not running, or its status cannot be read (`Info` in debug mode) |
| `php.opcache_memory` | OPcache memory is 90% full or more, wasted memory counting as used (`Critical` when full) |
| `php.opcache_hit_rate` | the OPcache hit rate is below 85% over at least 1,000 lookups, outside debug mode, once OPcache has looked up 100 times the scripts it caches since it started or was reset: until then it still fills, each script being a miss the first time |
| `php.apcu_memory` | APCu memory is 90% full or more |
| `php.fpm_queue` | requests are waiting for a PHP-FPM worker |
| `php.fpm_max_children` | PHP-FPM reached `pm.max_children` between two readings (`Info` when only since it started) |
| `php.display_errors` | `display_errors` is on, outside debug mode |
| `php.realpath_cache_size` | `realpath_cache_size` is below 4,096,000 bytes (`Info`) |
| `php.realpath_cache_ttl` | `realpath_cache_ttl` is below 600 seconds (`Info`) |
| `symfony.debug_in_prod` | debug mode is on in the `prod` environment (`Critical`) |
| `symfony.flex_recipes` | Flex recipes are outdated (`Info`) |
| `symfony.advisories` | a security advisory affects the installed version of a package (`Critical` when one is rated `high` or `critical`) |
| `symfony.abandoned` | an installed package is abandoned (`Info`) |
| `frankenphp.queue` | requests are waiting for a FrankenPHP thread |
| `frankenphp.worker_queue` | requests are waiting for a worker of a worker script |
| `frankenphp.worker_crashes` | a worker crashed between two readings (`Info` when only since FrankenPHP started) |
| `apache.workers` | 90% or more of the slots of the scoreboard are taken (`Critical` at 100%); the scoreboard can hold more slots than `MaxRequestWorkers` |
| `apache.idle_workers` | no worker is idle while some are busy (`Info`), counted on the scoreboard, or on the counters of `mod_status` without it |
| `nginx.connections` | open connections reach 85% of `worker_processes` × `worker_connections` (`Critical` from 95%); needs the settings from `nginx -T` |
| `nginx.refused` | Nginx refused connections between two readings (`Info` when only since it started) |
| `mysql.connections` | the server holds 80% of its `max_connections` or more (`Critical` from 95%) |
| `mysql.buffer_pool_hit_rate` | the buffer pool hit rate is below 95%, over at least 1,000 reads between two readings, otherwise over at least 100 reads per page of its buffer pool since the server started, once it has run an hour |
| `mysql.disk_temporary_tables` | 25% or more of the temporary tables were written to disk, over at least 100 tables between two readings, otherwise over at least 100 tables since the server started, once it has run an hour |
| `mysql.table_lock_waits` | 5% or more of the table locks had to wait, over at least 100 locks between two readings |
| `postgresql.connections` | the server holds 80% of its `max_connections` or more, every database included (`Critical` from 95%) |
| `postgresql.cache_hit_rate` | the cache hit rate of the database is below 95%, over at least 10,000 blocks between two readings, otherwise over at least 100,000 blocks since the statistics were reset |
| `postgresql.rollbacks` | 10% or more of the transactions were rolled back, over at least 100 transactions between two readings |
| `postgresql.dead_rows` | 20% or more of the rows of the schema are dead, and at least 10,000 |
| `postgresql.idle_in_transaction` | a session has been idle in a transaction for 5 minutes or more; for a role without privilege, among the sessions it can read |
| `postgresql.blocked_sessions` | a session has been waiting for a lock for 30 seconds or more; for a role without privilege, among the sessions it can read |
| `postgresql.autovacuum_off` | `autovacuum` or `track_counts` is off (`Critical`) |
| `postgresql.limited_role` | the role of the connection cannot see the state of the sessions of other roles (`Info`) |
| `redis.memory` | under a policy that has nothing to evict, `noeviction` or a `volatile-*` one while no key has an expiry, the server uses 90% of its `maxmemory` or more (`Critical` from 98%) |
| `redis.evictions` | keys were evicted between two readings (`Info`) |
| `redis.rejected_connections` | connections were refused between two readings |
| `redis.rdb_failed` | the last RDB snapshot failed (`Critical`) |
| `redis.aof_failed` | the last rewrite of the AOF failed (`Critical`) |
| `redis.hit_rate` | the hit rate is below 80%, over at least 1,000 lookups between two readings (`Info`) |
| `php.end_of_life`, `symfony.end_of_life`, `apache.end_of_life`, `nginx.end_of_life`, `mysql.end_of_life`, `postgresql.end_of_life`, `redis.end_of_life` | the version has reached its end of life (`Critical`) |
| `php.security_only`, `symfony.security_only`, `apache.security_only`, `nginx.security_only`, `mysql.security_only`, `postgresql.security_only`, `redis.security_only` | the version only receives security fixes |
| `system.failed`, `php.failed`, `symfony.failed` | the component could not be read |
| `mysql.failed`, `postgresql.failed`, `redis.failed` | the server cannot be reached (`Critical`), or could not be read |
| `frankenphp.failed`, `apache.failed`, `nginx.failed` | the metrics or the status page could not be read (`Info`; a `Warning` when the component itself could not be read) |
| `symfony.advisories.failed` | neither `composer audit` nor `packagist.org` gave the security advisories (`Info`) |
| `nginx.config.failed` | `nginx -V` or `nginx -T` ran longer than its time limit (`Info`) |
| `frankenphp.version.failed` | `frankenphp version` could not run (`Info`) |
| `apache.software.failed` | the request that read the version Apache gives PHP was stopped before its end (`Info`); a version that Apache hides raises nothing |
| `mysql.variables.failed`, `mysql.sizes.failed`, `mysql.slow_queries.failed` | the settings of the server, the size of the database or its slowest queries could not be read (`Info`) |
| `postgresql.settings.failed`, `postgresql.database.failed`, `postgresql.slow_queries.failed` | the settings of the server, the tables of the database or its slowest statements could not be read (`Info`) |

- A component that was read before but cannot be read again keeps its last reading in its detail, and its `.failed` check says why.
- A database server that cannot be reached is `Critical`: the application cannot reach it either.
- The support status of MySQL and MariaDB is not looked up for Percona Server, TiDB and Aurora, whose versions follow cycles of their own. A Percona Server that does not say its name is recognised by its build number, as in `8.4.10-10`.
