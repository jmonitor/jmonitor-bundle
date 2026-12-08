# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added
- `/jmonitor` page: requests, response times and errors per route, stored in the application database.
- `jmonitor:setup` command: creates or upgrades the `jmonitor_aggregates` and `jmonitor_keys` tables.
- `/jmonitor` Queries screen: SQL queries run through Doctrine DBAL with their executions, time and slow count, and the queries repeated within one request (N+1).
- Requests screen: where the average request goes, between your PHP code, SQL and outgoing HTTP calls.
- `recording.sql` option: turns SQL recording off or changes its slow query and N+1 thresholds.
- `/jmonitor` HTTP tab: outgoing calls of the `http_client` service and scoped clients, per host.
- `/jmonitor` Cache tab: reads, hit rate and writes per cache pool.
- `/jmonitor` Exceptions screen: the exceptions behind 5xx responses, per class and per route.
- `/jmonitor` Users screen: requests, time and errors per signed-in user.
- `recording.exceptions`, `recording.users`, `recording.http_client` and `recording.cache` options: each turns its recording off.
- The `/jmonitor` page says when its buffer directory is unusable.
- `/jmonitor` Background screen: runs, duration and failures per console command.
- `/jmonitor` Background screen: messages sent and handled per class, with duration, failures and retries.
- `/jmonitor` Background screen: scheduled tasks with their schedule, next run, last run and failures.
- Exceptions screen: exceptions thrown by console commands and message handlers.
- `recording.commands`, `recording.messenger` and `recording.scheduler` options: each turns its recording off, and `recording.commands.ignore` lists commands that are not recorded.
- `JmonitorPage` service: shows the `/jmonitor` screens inside another page, with the routes, frame and access control of that page.
- Light theme for the screens shown inside another page.
- `easyadmin` option: shows the screens inside an EasyAdmin back office, under every dashboard, with its colours, font and margins.
- EasyAdmin: the JMonitor menu link stays selected on every screen.
- `data-jm-theme="auto"`: the screens shown inside another page follow the Bootstrap colour mode of that page.
- `/jmonitor` Stack screen: the server, PHP and Symfony read live, with what to check and a detail per component.
- `stack` option: turns the live stack, one of its components or one of its two outgoing calls off, and silences a check with `ignore_checks`.
- `/jmonitor` Stack screen: FrankenPHP, Apache and Nginx read live from their status page, with what to check and a detail each.
- `/jmonitor` Background screen: the messages waiting in each Messenger transport, shown even without storage or recording.
- `stack` options `frankenphp`, `apache`, `nginx` and `symfony.messenger`: turn a web server or the queue count off, or set the address of a status page.
- `/jmonitor` Stack screen: the MySQL and MariaDB servers of the Doctrine connections read live, one card per server, with what to check and a detail per connection.
- `stack` options `mysql` and `exclude_connections`: choose the Doctrine connections the Stack screen reads.
- Stack screen: a server of the application that cannot be reached raises a `Critical` check.
- `/jmonitor` Stack screen: the PostgreSQL databases of the Doctrine connections read live, one card per connection, with what to check and a detail.
- `/jmonitor` Stack screen: the Redis and Valkey servers of the application read live, found in `stack.redis.connections`, the cache, the sessions or `REDIS_URL`.
- `stack` options `postgresql` and `redis`.
- `/jmonitor` navigation: three entries, Overview, Application and Stack, with an icon on each tab; Background is a tab of Application.
- Live indicator: says how old the figures are, and when a refresh failed.
- `/jmonitor` tabs: a badge when something is worth a look, with the critical checks and the warnings counted apart.
- `/jmonitor` tables: a bar on what costs the most and a Problems column.
- Background screen: where the average message and command go, between your PHP code, SQL and outgoing HTTP calls.
- Exceptions screen: key figures, then one table, with under each class where it was thrown.
- `/jmonitor` opens on an Overview of four cards: the components, the application, the versions with the latest release, and the settings; a row that needs a look carries a warning or critical icon, its screen says why.
- Navigation: a badge on Application when something is worth a look.
- Requests screen: key figures, then the table of routes; a problem shows on its figure and on the tag of its route.
- Queries screen: key figures, then the table of queries and the table of repeated queries; a problem shows on its figure and on the tag of its query.
- Cache and HTTP screens: key figures, then the table of pools or of hosts; a problem shows on its figure and on the tag of its pool or host.
- The N+1 tag of Requests and Queries, and the Repeated queries figure, lead to the table of repeated queries.
- Users screen: key figures, then the table of users; a 5xx tag leads to Exceptions.
- Exceptions, Users and Background screens: their key figures at zero when nothing was recorded in the period.
- Background screen: a Messages, a Scheduled tasks and a Commands part, each with its key figures and its table; a failure shows on its figure and on the tag of its row.
- Background screen: a `failed` tag leads to Exceptions.
- Stack screen: its tabs, then a grid of cards, one per component, with an icon for its state, its version and its key figures; a critical or warning check is written under its head, in its colour.
- Stack screen: a component that cannot be read says why on its card, with the technical reason on hover.
- Stack screen: the `Not detected` line names the components, with their reason on hover.
- Stack screen: `Answered by` only shows when another web server answers a refresh.
- Stack screen: the detail of a component shows its name, its version and its address, one card per check with its explanation, then its figures and its tables.
- `/jmonitor` header: the tabs are set apart from the content, every screen opens on its name, and inside EasyAdmin the page uses the EasyAdmin header and badges.
- Application screens: each table in a card under its name, tighter rows, and a narrower page; on Background, one card per part.
- Server and PHP details: gauges, settings, and the INI files and extensions of PHP, in cards; the checks of a component in one card.
- MySQL and PostgreSQL details: version, settings, gauges and figures in cards; the MySQL character set and server time zones, the PostgreSQL build, rows written and deadlocks.
- FrankenPHP and Apache details in cards: version, threads or workers in gauges, the totals of the FrankenPHP workers, the Apache traffic and scoreboard.
- Nginx, Redis and Symfony details in cards: more Nginx settings and its counters since start, the Redis port, replicas, RSS, error replies, AOF file size and average TTL per database, the PHP settings Symfony recommends and the state of the Flex recipes.
- Stack details: the `Checks` card comes first, counts its checks by severity in its head, and folds; the browser remembers it.
- `php.realpath_cache_ttl` check: `realpath_cache_ttl` below 600 seconds.
- Overview: the Components card lists, after the components read, those not detected with the reason.
- MySQL, PostgreSQL and Redis details: a long server address holds on one line, whole on hover.
- `/jmonitor` tabs of Application and Stack: underlined on the page, outlined pills under EasyAdmin, further from the content.

### Changed
- Requires PHP 8.2.
- Requires `symfony/twig-bundle`.
- HTTP requests are recorded by default, except in the `test` environment; `recording.enabled: false` turns this off.
- Recording creates the `jmonitor_aggregates` and `jmonitor_keys` tables in the default Doctrine connection on its first flush, even when the routes are not imported.
- `storage.retention` is at most 7 days: a longer one is refused.
- `/jmonitor` period: a period longer than `storage.retention` is no longer recorded nor offered.
- Tables created by a newer version of the bundle are written as they are, and `jmonitor:setup` says so, instead of stopping the recording.
- The `jmonitor_aggregates` and `jmonitor_keys` tables take less room; those of an earlier development build are recreated.
- Emptying or dropping `jmonitor_keys` by hand no longer loses the stored metrics: the tables are repaired at the next write, or by `jmonitor:setup`, which says so.
- A localized route is one route on every screen, whatever the locale, and `ignore_routes` matches its name without the locale.
- Conflicts with `doctrine/doctrine-bundle` older than 2.6, under which no SQL query would be recorded.
- A flush that keeps failing is logged once, then once an hour with the number of failed flushes, instead of at every flush; a notice says when it works again.
- A connection the database server closed, as in a worker left idle longer than `wait_timeout`, is opened again instead of failing the flush.
- Stack screen: a MariaDB server that just started shows no buffer pool hit rate instead of a negative one, and raises no check on it.
- Stack screen: a MySQL or MariaDB server that has read too little since it started raises no check on its buffer pool hit rate, nor on its temporary tables on disk while it has created fewer than 100.
- Stack screen: a buffer pool hit rate that cannot be told yet says why on hover.

### Removed
- The `jmonitor:collect` command and its `project_api_key`, `http_client` and `collectors` options: a configuration that still sets one of them is refused.
- The `/jmonitor/php-metrics` endpoint, which returned the PHP metrics as JSON: the `jmonitor_expose_php_metrics` route of `config/routes/jmonitor.yaml` has to be removed.

## [2.3.0] - 2026-10-31

### Added
- `cloudflare` collector: monitors a Cloudflare zone (edge traffic, cache, security, Web Analytics, R2 and Images) through the Cloudflare APIs.

### Changed
- Requires `jmonitor/collector` `^2.5.1` (was `^2.2`).

## [2.2.1] - 2026-10-22

### Fixed
- A network timeout no longer disables the Flex recipes check or logs an error; the check is retried an hour later.
- A failed Flex recipes check is no longer reported as outdated recipes.

## [2.2.0] - 2026-09-15

### Added
- Scheduler tasks now report their arguments in a separate `arguments` field.

### Fixed
- A scheduled task with arguments (e.g. `#[AsPeriodicTask(..., arguments: ['--apply'])]`) no longer causes the whole `symfony` collector to be skipped: the command name is now correctly extracted from its arguments.
- A scheduled command that cannot be found now reports a `null` description instead of failing.
- An unexpected error in a Symfony component (flex, scheduler, messenger) now only affects that component: at boot it is disabled until worker restart, during collection it is logged and the other components are still collected.

## [2.1.0] - 2026-08-14

### Added
- The bundle's version is now reported alongside the collector's.

### Changed
- Requires `jmonitor/collector` `^2.2` (was `^2.0`).

## [2.0.1] - 2026-07-22

### Fixed
- The worker now resets the logger after each iteration (if it implements a `reset()` interface), preventing a memory leak with buffering handlers (e.g. `fingers_crossed`).

## [2.0.0] - 2026-07-02

### Changed
- **BREAKING**: Requires `jmonitor/collector` `^2.0` (was `^1.3`). This does not change the bundle's own PHP floor (already `^8.1`), but composer will now refuse to resolve `jmonitor/collector` 1.x.

## [1.4.0] - 2026-06-01

### Added
- PostgreSQL monitoring support.
- Option to choose which database connection the MySQL collector uses (`connection` option).

## [1.3.0] - 2026-05-08

### Added
- Configurable command and timeout for the Messenger stats collector via `jmonitor.symfony.messenger.command` and `jmonitor.symfony.messenger.timeout` (default: 3 seconds).
- Collectors that fail at startup (e.g. missing binary or misconfigured service) are now automatically disabled, preventing the worker from crashing.

### Changed
- Flex recipes are now refreshed at least once per day (previously cached for the entire lifetime of the worker process).
- Collector errors are now propagated instead of being silently ignored.

## [1.2.0] - 2026-05-04

### Added
- FrankenPHP support: when running under FrankenPHP (`PHP_SAPI === 'frankenphp'`), component collectors now spawn subprocesses via `frankenphp php-cli` instead of the standard PHP binary.
- Configurable timeout for the Flex recipes collector via `jmonitor.symfony.flex.timeout` (default: 5 seconds).

## [1.1.1] - 2026-03-27

### Changed
- MessengerStatsCollector now runs ```messenger:stats``` in a separate process to avoid "MySQL server has gone away" errors.

## [1.1.0] - 2026-03-20

### Added
- Minor improvements

## [1.0.0] - 2026-03-20

### Added
- Initial release
