# Known limits

What JMonitor does not do, or does not see. Each line is a choice or a limit that is known and kept.

## Platform

- JMonitor is developed and tested on Linux. The Server card of the page only exists there. Nothing else is known to depend on it, and nothing else was run on macOS or Windows.
- The databases the test suite runs on are MySQL 8.4, MariaDB 10.11 and 12.3, PostgreSQL 17 and SQLite. A compatible server that Doctrine DBAL takes for MySQL or PostgreSQL, such as TiDB or CockroachDB, is read with the rules of MySQL or PostgreSQL; none was tried.
- In [TV mode](screens.md#tv-mode), the browser keeps the screen on only over HTTPS or on `localhost`.

## The database

- `Delete all data` gives the room back to the disk on PostgreSQL, and on MySQL or MariaDB with `innodb_file_per_table` and the `DROP` privilege; never on SQLite. See [Deleting all data](recording.md#deleting-all-data).
- `Delete all data` only empties the buffer directory of the server and the user that answer the page. With several web servers, or a console that runs as another user, the others keep the texts of the queries and the identifiers of the users they hold, until those are no longer recorded.

## What is not recorded

- Behind the `HttpCache` of Symfony (`framework.http_cache`), a response served from the cache is not recorded, as behind any reverse proxy. A response your application computes is.
- The messages handled synchronously, and the time a message waits in its queue: see [Messages](recording.md#messages).
- The outgoing calls of a client your application creates by hand: see [Outgoing HTTP calls](recording.md#outgoing-http-calls).
- A cache pool, or the adapter that decorates it, injected by its concrete class rather than by its interface breaks once counted, as it does under the profiler of Symfony: turn `recording.cache` off, or inject the interface.

- A scheduled task that runs once a week or less is not watched for lateness: see [Late tasks](recording.md#late-tasks).

## SQL texts

A query whose text cannot be read with certainty is counted on the `Other queries` row, without its text. Beyond the cases of [SQL queries](recording.md#sql-queries):

- A double-quoted token is a string under MySQL, always replaced, and an identifier under PostgreSQL, kept. Under SQLite, which accepts both, it is replaced only where a value is expected: right after `=`, `<`, `>` or `LIKE`, in a `VALUES (…)` list, or in an `IN (…)` list made only of values.
- Not kept: a query with a backslash whose meaning depends on a session setting of the server, when the possible readings differ, and a MySQL optimizer hint or versioned comment that is not plain (letters, digits, parentheses, commas…).
- Not kept: every query of a connection whose `charset` option, or a driver option such as an init command, names a multi-byte encoding in which a backslash can be part of a character (Big5, GBK, GB18030, Shift_JIS…). Such an encoding set another way, by the server default or a `SET NAMES` query, is not detected, and a value can then survive.

## The live stack

- Redis Cluster, Sentinel and the DSN with several hosts are not read: see [Redis and Valkey](stack-servers.md#redis-and-valkey).
- A web server other than FrankenPHP, Apache and Nginx is not recognised, such as Caddy in front of PHP-FPM.
- Of the Nginx configuration, only the directives written outside the `server` blocks are read: see [Nginx](stack-servers.md#nginx).
- A path of `access_log` or `error_log` of Nginx that holds a space is cut at the space.
- A database that stops answering on a connection your application already holds open, or on a persistent one, keeps a display waiting without a bound of the screen: see [A server that does not answer](stack-servers.md#a-server-that-does-not-answer).
- Under the worker mode of FrankenPHP, a connection of the `redis` extension that lost its server does not open again: `cache.app`, and the cache of the stack with it, stays out of order until the worker restarts.
- Behind a proxy that adds no relay header, a visitor can hide their requests to addresses that do not exist, by sending the header of the status page probe: see [A status page that cannot be read](stack-servers.md#a-status-page-that-cannot-be-read).
- The tables of a PostgreSQL database are counted in one schema, the same for every connection.
- The curves of the CPU, the memory and the disk draw eight servers at most, the one that answered and the seven others measured last: see [The curves of the server](recording.md#the-curves-of-the-server).
- Without Composer on the web server, the abandoned packages are not told and the advisories your `composer.json` ignores are listed: see [What it reads outside PHP](stack.md#what-it-reads-outside-php).

## EasyAdmin

- A dashboard at `/` puts the pages at `/jmonitor`, the address of the standalone page: see [Addresses](easyadmin.md#addresses).
- The pages exist under every dashboard of the application: they cannot be limited to some of them, only protected by `easyadmin.permission`.
