# JMonitor Bundle

[![Packagist Version](https://img.shields.io/packagist/v/jmonitor/jmonitor-bundle?style=flat-square)](https://packagist.org/packages/jmonitor/jmonitor-bundle)
[![Tests](https://img.shields.io/github/actions/workflow/status/jmonitor/jmonitor-bundle/tests.yml?branch=3.x&label=tests&style=flat-square)](https://github.com/jmonitor/jmonitor-bundle/actions)
[![License](https://img.shields.io/github/license/jmonitor/jmonitor-bundle?style=flat-square)](LICENSE)

> [!IMPORTANT]
> Version 3.0 is not released yet: this page describes the `3.x` branch, which can still change.

A monitoring page for your Symfony application and its stack, installed with Composer and nothing else.

![The Overview of JMonitor](docs/images/overview.png)

## Requirements

- PHP 8.2 or later
- Symfony 6.4, 7 or 8

## Installation

### With an AI agent

Copy this prompt into your coding agent:

```text
Read the documentation at https://github.com/jmonitor/jmonitor-bundle, then install the bundle in this application with Composer. Do not execute its Symfony Flex recipe.
```

### By hand

> [!WARNING]
> **Refuse the Symfony Flex recipe: answer `n` when Composer asks whether to execute it.** It is the recipe of 2.x and does not fit 3.0. Already executed? Undo it with steps 2 to 4 of [this guide](UPGRADE-3.0.md#2-clean-the-configuration).

```bash
composer require jmonitor/jmonitor-bundle
```

Register the bundle:

```php
// config/bundles.php
Jmonitor\JmonitorBundle\JmonitorBundle::class => ['all' => true],
```

Import its routes:

```yaml
# config/routes/jmonitor.yaml
jmonitor:
    resource: '@JmonitorBundle/config/routes.php'
    prefix: /jmonitor
```

Install its assets:

```bash
php bin/console assets:install
```

Open `/jmonitor`: recording starts by itself, in two tables created in your default Doctrine connection. If your database user may not create tables, run `php bin/console jmonitor:setup` with one that may.

## Access

Without a permission, the page is open to everyone in debug mode and answers 404 otherwise. To open it in production, set the role it requires:

```yaml
# config/packages/jmonitor.yaml
jmonitor:
    dashboard:
        permission: ROLE_ADMIN
```

The page must sit behind one of your firewalls.

## Your data

What is recorded stays in your database, for about a week. The SQL queries are kept without their values; the URLs and the messages of the exceptions are not kept. The identifier of the signed-in users is: set `recording.users` to `false` to go without it.

## Configuration

Everything is optional. The options you are most likely to change, with their defaults:

```yaml
# config/packages/jmonitor.yaml
jmonitor:
    ignore_checks: []            # checks to silence, by the identifier the page shows
    recording:
        slow_threshold: 1000     # ms from which a request counts as slow
        slow_routes: {}          # routes with their own threshold, e.g. { app_report: 5000 }
        ignore_routes: []        # routes not recorded, e.g. ['app_health*']
        users: true              # record the requests of each signed-in user
        sql:
            slow_threshold: 100  # ms from which a query counts as slow
    storage:
        connection: 'default'    # Doctrine DBAL connection
```

All the others:

```bash
php bin/console config:dump-reference jmonitor
```

Some servers need a setting before JMonitor can read them, such as the status page of Nginx: see [Reading your servers](docs/stack.md).

## Inside EasyAdmin

With EasyAdmin 5.11.2 or later, the page also shows inside your back office:

```yaml
# config/packages/jmonitor.yaml
jmonitor:
    easyadmin:
        permission: ROLE_ADMIN   # without it, every user of the back office sees the page
```

```php
// In the configureMenuItems() of your dashboard, whose route is "admin" here
yield MenuItem::linkToRoute('JMonitor', 'internal:desktop', 'admin_jmonitor_index')
    ->setPermission('ROLE_ADMIN');
```

For another back office, see [Inside another page](docs/embedding.md).

## Need help?

Open an issue on https://github.com/jmonitor/jmonitor-bundle/issues
