# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

Coming from 2.x or from `jmonitor/easyadmin-bundle`: see [UPGRADE-3.0.md](UPGRADE-3.0.md).

### Added
- `/jmonitor` page: what the application does, recorded in its own database and shown over the last hour, 6 hours, 24 hours or 7 days.
- Application screens: Requests, Queries with the repeated queries (N+1), Cache, HTTP, Exceptions, Users, and Background for the messages, the scheduled tasks and the commands. Each opens over the Overview, from its card.
- Checks on the application: server errors, slow requests and queries, N+1, failed calls, messages, tasks and commands, listed at the top of their screen.
- Header: two counters, critical checks and warnings of the application and the stack, which list them and open the screen or the component of each.
- Live stack: the server, PHP, Symfony, the web server, MySQL, MariaDB, PostgreSQL, Redis and Valkey read live at the top of the page, with their checks and a detail per component.
- Server card: curves of the CPU and of the memory over the period of the page, measured each time the recording writes to the database.
- Overview: one card per screen of the application, with its key figures and what needs a look. It leads to every other screen.
- Overview: the page shows at once, and its cards follow as soon as their figures are read.
- Header: a button that opens the installed versions, the settings and the choice of the avatars of the users, their initial or their picture on Gravatar.
- Symfony detail: the security advisories that affect the installed packages, and the abandoned packages.
- Background screen: the messages waiting in each Messenger transport.
- `easyadmin` option: shows the screens inside an EasyAdmin back office, in place of `jmonitor/easyadmin-bundle`.
- `JmonitorPage` service: shows the screens inside a page of your own.
- `jmonitor:setup` command: creates or upgrades the two tables when the application may not.
- `recording`, `storage`, `dashboard`, `easyadmin` and `stack` options.

### Changed
- Requires PHP 8.2 and `symfony/twig-bundle`; conflicts with `doctrine/doctrine-bundle` older than 2.6.
- Recording is on by default, except in the `test` environment, and creates the `jmonitor_aggregates` and `jmonitor_keys` tables in the default Doctrine connection.
- Nothing is sent to jmonitor.io anymore.

### Removed
- The `jmonitor:collect` command and its `project_api_key`, `http_client` and `collectors` options: a configuration that still sets one of them is refused.
- The `/jmonitor/php-metrics` endpoint: the `jmonitor_expose_php_metrics` route of `config/routes/jmonitor.yaml` has to be removed.
- The Cloudflare collector.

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
