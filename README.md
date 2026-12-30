# JMonitor Bundle

[![Packagist Version](https://img.shields.io/packagist/v/jmonitor/jmonitor-bundle?style=flat-square)](https://packagist.org/packages/jmonitor/jmonitor-bundle)
[![Tests](https://img.shields.io/github/actions/workflow/status/jmonitor/jmonitor-bundle/tests.yml?branch=3.x&label=tests&style=flat-square)](https://github.com/jmonitor/jmonitor-bundle/actions)
[![License](https://img.shields.io/github/license/jmonitor/jmonitor-bundle?style=flat-square)](LICENSE)

> [!IMPORTANT]
> Version 3.0 is not released yet: this page describes the `3.x` branch, which can still change. The 2.x releases are documented in the README of [v2.3.0](https://github.com/jmonitor/jmonitor-bundle/blob/v2.3.0/README.md).

A monitoring page inside your Symfony application, installed with Composer and nothing else:

- **what your application does**: requests, SQL queries, console commands, Messenger messages, scheduled tasks, outgoing HTTP calls, cache, exceptions and users, and what slows it down;
- **the live state of its stack**: the server, PHP, Symfony, the web server, the databases and Redis, detected from the configuration of your application;
- on a `/jmonitor` page or inside an EasyAdmin back office, with the measures kept in the database of your application. No account to open, no process to keep running.

![The Overview of JMonitor](docs/images/overview.png)

## Requirements

- PHP 8.2 or later, Symfony 6.4, 7 or 8.
- A connection of Doctrine DBAL 3.8 or later to MySQL, MariaDB, PostgreSQL or SQLite, usually through `doctrine/doctrine-bundle` 2.6 or later. The test suite runs on MySQL 8.4, MariaDB 10.11 and 12.3, PostgreSQL 17 and SQLite. Without one, only the live stack and the queues of Messenger show.
- Linux. JMonitor is developed and tested on Linux. The Server card of the page only exists there; nothing else is known to depend on it, and nothing else was run on macOS or Windows.

Optional: the SecurityBundle to protect the page and count the requests of each user, Messenger, the Scheduler, EasyAdmin 5.11.2 or later, and the `redis` extension or `predis/predis` to read Redis.

## Installation

```bash
composer require jmonitor/jmonitor-bundle
```

Symfony Flex only knows the recipe of 2.x for now, which does not fit 3.0: answer `n` when it asks whether to execute it. If it was applied already, undo it with steps 2 to 4 of the [upgrade guide](UPGRADE-3.0.md#2-clean-the-configuration).

Register the bundle and import its routes by hand, then run `assets:install`:

```php
// config/bundles.php
Jmonitor\JmonitorBundle\JmonitorBundle::class => ['all' => true],
```

```yaml
# config/routes/jmonitor.yaml
jmonitor:
    resource: '@JmonitorBundle/config/routes.php'
    prefix: /jmonitor
```

Open `/jmonitor`. Nothing else to set up: recording starts by itself, and the two tables it needs are created in your default Doctrine connection.

Coming from 2.x? Read the [upgrade guide](UPGRADE-3.0.md).

## Access

- **Without `dashboard.permission`, the page is open in debug mode and answers 404 otherwise.** Open that way, it shows whoever reaches it the SQL queries of your application, the identifiers of its users, and the host names, versions and settings of your servers.
- With `dashboard.permission`, the page requires that role or voter attribute in every environment. It needs the SecurityBundle, and the route must sit behind one of your firewalls: outside any firewall nobody is authenticated, so the page is denied to everyone.
- The page answers with `X-Frame-Options: SAMEORIGIN`: no other site can show it in a frame. Inside EasyAdmin, the headers are those of your back office.

```yaml
# config/packages/jmonitor.yaml
jmonitor:
    dashboard:
        permission: ROLE_ADMIN
```

If your `access_control` ends with a catch-all rule, add a rule that covers `/jmonitor` before it, since the first rule that matches is the one applied:

```yaml
# config/packages/security.yaml
security:
    access_control:
        - { path: ^/jmonitor, roles: ROLE_ADMIN }
        - { path: ^/, roles: ROLE_CUSTOMER }
```

If your routes carry a `host`, give the import the same one:

```yaml
# config/routes/jmonitor.yaml
jmonitor:
    resource: '@JmonitorBundle/config/routes.php'
    prefix: /jmonitor
    host: admin.example.com
```

## What is recorded

| | Recorded | Never kept |
|---|---|---|
| Requests | per route name: count, duration, status | the URL, its parameters, the headers |
| SQL queries | the text of the query, its executions and its time | the values: bound parameters are never read, and those written in the text are replaced by `?` |
| Exceptions | the class, and the route, command, message or task it was thrown in | the message, the file, the stack trace |
| Outgoing HTTP calls | the host and port, the duration, the status | the scheme, credentials, path and query string |
| Cache | hits, misses, writes and deletes per pool | the keys and the values |
| Commands, messages, scheduled tasks | per name or class: runs, duration, failures | the content of a message |
| Users | **the identifier of the signed-in user**, with its requests | anything else about the user |

The identifier of a user (`getUserIdentifier()`, often a username or an email address) is personal data, stored in clear in the database of your application: `recording.users: false` goes without it. Everything stays in your database and never leaves your servers. The figures are kept 7 days at most, and the names they go with, the identifier of a user included, a day longer: see [Retention](docs/recording.md#the-database). The bundle makes three outgoing calls of its own: the support dates on endoflife.date, the latest releases on GitHub and, when Composer gives no report of the security advisories, packagist.org, which receives the names of the packages installed for production, without their versions. See [What it reads outside PHP](docs/stack.md#what-it-reads-outside-php).

Your database never receives one write per request: the measures are buffered in files and written in batches, every 10 seconds by default. The details, and the few cases where a value can survive in a query text, are in [Recording](docs/recording.md).

## Configuration

Defaults, all optional:

```yaml
# config/packages/jmonitor.yaml
jmonitor:
    ignore_checks: []            # identifiers of the checks to silence, e.g. ['symfony.flex_recipes']
    logger: ~                    # name of a logger service; default: "logger", on the "jmonitor" channel with Monolog
    recording:
        enabled: ~               # default: true, except in the "test" environment
        flush_interval: 10       # seconds between two writes to the database (300 maximum)
        slow_threshold: 1000     # ms from which a request counts as slow
        slow_routes: {}          # routes with their own threshold, in ms, fnmatch patterns allowed (e.g. app_report: 5000)
        ignore_routes: []        # route names not recorded, fnmatch patterns allowed (e.g. 'app_health*')
        buffer_dir: ~            # existing directory for the buffer; default: the system temporary directory
        sql:
            enabled: true             # record the SQL queries run through Doctrine DBAL
            slow_threshold: 100       # ms from which a query counts as slow
            n_plus_one_threshold: 10  # executions of the same SELECT that make an N+1
        exceptions: true         # count the exceptions behind 5xx responses, commands, messages and tasks
        users: true              # record the requests of each signed-in user
        http_client: true        # record the outgoing calls of the http_client service and the scoped clients
        cache: true              # count the reads, writes and deletes of cache.app and of the pools you declare
        commands:
            enabled: true        # record the console commands
            ignore: []           # command names not recorded on top of the default ones, fnmatch patterns allowed
        messenger: true          # record the messages handled by the Messenger workers and the messages sent
        scheduler: true          # record the scheduled tasks run by the Messenger workers
    storage:
        connection: 'default'    # name of the Doctrine DBAL connection
        retention: 604800        # seconds the data is kept (7 days by default and at most, 3600 minimum)
    dashboard:
        enabled: true            # false: the /jmonitor page answers 404
        permission: ~            # role or voter attribute required to see the page
    easyadmin:
        enabled: false           # show the screens inside EasyAdmin
        permission: ~            # role or voter attribute required to see them there
    stack: ~                     # the live stack: see docs/stack.md
```

`php bin/console config:dump-reference jmonitor` prints every option. `recording.enabled` can come from an environment variable, read at runtime, to switch recording off without a new deployment:

```yaml
jmonitor:
    recording:
        enabled: '%env(bool:JMONITOR_RECORDING)%'
```

## Inside EasyAdmin

With EasyAdmin 5.11.2 or later, the same screens show inside your back office:

```yaml
# config/packages/jmonitor.yaml
jmonitor:
    easyadmin: true
```

```php
yield MenuItem::linkToRoute('JMonitor', 'internal:desktop', 'admin_jmonitor_index');
```

Set `easyadmin.permission` too: without it, every user of the back office sees these pages. See [Inside EasyAdmin](docs/easyadmin.md).

## Documentation

- [The screens](docs/screens.md): what each one shows, the checks of the application and their thresholds, the queues of Messenger.
- [Recording](docs/recording.md): what is recorded and what is not, the buffer, the tables, the logs.
- [The live stack](docs/stack.md): what it reads and when, its configuration, the identifiers of its checks.
- [The servers of the stack](docs/stack-servers.md): the status page of Apache, Nginx and FrankenPHP, the privileges on MySQL, MariaDB and PostgreSQL, Redis.
- [Inside EasyAdmin](docs/easyadmin.md) and [inside another page](docs/embedding.md).
- [Known limits](docs/limits.md).
- [Upgrading to 3.0](UPGRADE-3.0.md), the [changelog](CHANGELOG.md), and how to [report a vulnerability](SECURITY.md).

## Backward compatibility

From 3.0 on, these only change with a new major version:

- the names of the options under `jmonitor:`; a default value may change in a minor version, and the changelog then says so;
- the `jmonitor:setup` command;
- the `@JmonitorBundle/config/routes.php` import and the addresses of the screens, such as `/jmonitor/requests`;
- to show the screens inside another page: `Embed\JmonitorPage`, `Embed\PageContent`, `Embed\HostUrlsInterface`, the `_jmonitor` route default, the `jm` class of the element that wraps the screens and its `data-jm-theme` attribute;
- under EasyAdmin: the `easyadmin` option and the name of its route, `admin_jmonitor_index` for a dashboard whose route is `admin`;
- the identifiers of the checks;
- the names of the two tables, which are never dropped nor recreated.

Everything else is internal and may change in a minor version: every other class, the service identifiers, the Twig templates, the `jm-*` CSS classes and `data-jm-*` attributes, the columns of the tables and what they hold, the files of the buffer and the names of the cache pools.

## Need help?

Open an issue on https://github.com/jmonitor/jmonitor-bundle/issues
