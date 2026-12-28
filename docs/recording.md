# Recording

JMonitor measures each HTTP request, console command, Messenger message and scheduled task while it runs, with the SQL queries, outgoing HTTP calls, cache operations, exception and signed-in user behind it. The measures are buffered in files, then written to the database of your application in batches.

Each kind of recording has its switch under `jmonitor.recording`: see the [configuration](../README.md#configuration).

## What is recorded

### Requests

Main requests only, per method and route name.

- Not recorded: the routes whose name starts with `jmonitor_`, a JMonitor page shown by another host (EasyAdmin included), the web debug toolbar and the profiler, sub-requests, and the routes matching `ignore_routes` (fnmatch patterns, such as `app_health*`).
- A request that matches no route is recorded as `(unmatched)`.
- A localized route is one route, whatever the locale: `app_home`, not `app_home.fr` and `app_home.en`. `ignore_routes` and `slow_routes` match that name.
- A request is slow from `slow_threshold` on, or from the threshold of its route in `slow_routes`: see [Silencing a check](screens.md#silencing-a-check).
- Methods other than GET, HEAD, POST, PUT, PATCH, DELETE and OPTIONS are grouped under `OTHER`.

### SQL queries

Every query run through Doctrine DBAL during a recorded request, command, message or task, on every connection.

- The values bound to a query as parameters are never read, so they are never stored.
- The text of a query is read with the rules of the database of its connection (MySQL or MariaDB, PostgreSQL, SQLite): its comments are removed, the numbers and strings written in it are replaced by `?`, and its `IN (…)` and multi-row `VALUES (…)` lists are folded.
- A query whose text cannot be delimited with certainty is counted on the `Other queries` row, and its text is not kept: an unterminated string or comment, a text longer than 64 KiB, a connection to another database. The rarer cases are in [Known limits](limits.md#sql-texts).
- A query is also counted under its statement, `SELECT`, `INSERT`, `UPDATE` or `DELETE`, read from the keyword it starts with. A query whose text is not kept is counted under none.
- This reading assumes the server accepts the query. A query the server rejects can be stored with a value in it: pass sensitive values as bound parameters rather than concatenating them into the SQL.
- The same `SELECT` run `n_plus_one_threshold` times or more (10 by default) within one request, command, message or task is reported as an N+1.

### Exceptions

Only the class of the exception is kept: for a request, only when its final response is a 5xx; for a command, a message or a task, when it is thrown out of the command or the handler. Its message, file and stack trace are never kept: they are in your logs.

### Users

The identifier of the signed-in user (`getUserIdentifier()`, often a username or an email address) is stored in clear in the database of your application, in the `jmonitor_keys` table. Set `recording.users: false` to go without it. It needs the SecurityBundle.

- Anonymous requests are not counted. Under `switch_user`, the request counts for the impersonated user.
- A request is attributed to a user only when your application resolved the user during that request. JMonitor never triggers a lazy authentication itself, so the public pages a signed-in user visits may not be counted.

### Outgoing HTTP calls

Only the calls made through the `http_client` service and the scoped clients declared under `framework.http_client.scoped_clients`, that is the clients your application receives by injection. A client created by hand with `HttpClient::create()`, Guzzle or curl is not seen.

- Only the host and port of a call are kept, never its scheme, credentials, path or query string.
- A retried call counts once, and its duration covers every attempt and the pauses between them.
- The time a request spends in outgoing calls adds up their durations: concurrent calls can make it longer than the request itself.

### Cache

`cache.app`, whatever its adapter, and the pools declared under `framework.cache.pools` in YAML or PHP. Only counters are kept, hits, misses, writes and deletes per pool, never a key nor a value.

Not counted: the declared pools built on the system adapter (`cache.adapter.system`), those with `early_expiration_message_bus`, a pool decorated by a class that is not an adapter of Symfony (`AdapterInterface`), and the pools Symfony or other bundles create for their own use. A pool decorated by an adapter is counted under its own name.

### Commands

A command is recorded from its start, the boot of the kernel excluded, to its end, and fails when its exit code is not 0.

Not recorded: the commands run by a [scheduled task](#scheduled-tasks), `messenger:consume`, `messenger:failed:*`, `messenger:stats`, `jmonitor:*`, `cache:*`, `assets:*`, `importmap:*`, `asset-map:*`, `secrets:*`, `tailwind:*`, `sass:*`, `list`, `help`, `_complete`, `completion`, `debug:*`, `lint:*`, `server:*` and `doctrine:database:*`. `recording.commands.ignore` adds to this list; no option takes a command out of it.

A command your build runs without a database is worth adding to `ignore`: otherwise its write fails when it ends and is logged as an error.

### Messages

Only the messages a Messenger worker (`messenger:consume`) receives from a transport are measured, per message class. Each attempt counts as one in `Handled`. `Sent` counts the messages sent to a transport during a recorded request, command, message or task.

- Not seen: the messages handled synchronously, those handled by a batch handler (`BatchHandlerInterface`), and the time a message waits in its queue. With a `sync://` transport, a message counts in `Sent` and never in `Handled`.
- What the worker does after a failure, such as sending the message again for a retry or to the failure transport, is not counted in the message time.

### Scheduled tasks

A task of the Scheduler shows under `Scheduled tasks`, not under `Messages`. When it runs a command (`RunCommandMessage`), the run counts for the task alone, with its queries and its errors, and not under `Commands`; the label of the task shows the arguments of the command.

- The tasks of every schedule are listed, run or not.
- `Next run` is written in the time zone of your browser. For a periodic task without a starting point (`#[AsPeriodicTask]` by default, or `RecurringMessage::every()` without `from`), it is counted from the last run recorded, and shows `—` until there is one: the worker counts from its own start, so a restart moves the real one. The random delay of a jitter is left out of it.

#### Late tasks

A task is late once the run that follows its last one is overdue by more than 5 minutes, plus the longest run of that task still kept, plus `flush_interval`: a run is only recorded when it ends, so one that is under way is not seen yet. `Next run` then says how late it is. The usual cause is a worker that is stopped, or busy with a longer task.

- A periodic task without a starting point is only late after two missed runs, since a restart of the worker can put its run off by one interval. A jitter adds its longest delay.
- A task that has no recorded run is never late. Neither is one whose next run cannot be told ahead, such as a callback trigger, one whose message provider may give no message (`CallbackMessageProvider`), nor any task while the recording is off.
- A run that a listener of `PreRunEvent` cancels is not recorded, and looks missed.
- The last run is forgotten after `storage.retention`, 7 days at most: a task that runs once a week or less cannot be watched, and a daily one that stopped is no longer told late after a few days.
- A worker that was down at the time of a task does not catch it up, unless the schedule is `stateful()`: the task stays late until its next run.
- A cron expression without a time zone follows the one of PHP. When the web server and the worker have different ones (`date.timezone`), a task can be told late although it ran.

### The curves of the server

Each time a web server, a worker or a command writes to the database, it also measures the CPU, the memory and the disk of the server it runs on, as the Server card shows them, and stores them under its host name, for the curves of the Server card and the [`system.memory`](stack.md#checks) check.

- A measure reads a few files of `/proc` and of the cgroup and the free space of `/`, about 0.1 ms, and adds 3 rows per period kept to the write. A write then happens at each `flush_interval`, even when nothing was recorded since the last one, as long as a request or a worker runs, and at each refresh of an open page.
- No measure is taken without recording, with `stack.system: false` or `stack: false`, or outside Linux. A minute without any write, on an application without traffic that nobody watches, leaves a gap in the curves.
- Each server keeps its own curves. The strong line is the one of the web server that answered; behind it, a thin line shows each of the other servers of the period, seven at most, those measured last. Where the server that answered has no measure, before a deployment that replaced the server for instance, pointing at the curve tells the value of another one, with its name.
- A worker or a scheduled task that runs on a machine of its own counts as a server there.

### Which period a measure falls in

A request counts in the period it starts in. A command, a message or a task counts in the period it ends in, while `Last run` shows when it started.

## What is kept individually

To bound the size of the tables, only the heaviest keys are tracked one by one. The rest is added up on an `Other …` row.

| Kept | How many |
|---|---|
| Routes (method and route) | the 300 most requested of each flush |
| SQL queries | about 200 per server, the heaviest by total time |
| N+1: couples of a query and a route, command, message or task | 100 per server, the heaviest by total time |
| Users | about 200 per server, the most active |
| Called hosts | 50 per server, the heaviest by total time |
| Cache pools | 20 per flush |
| Exception classes | 50 per flush |
| Couples of an exception class and a route, command, message or task | 100 per flush |
| Commands, message classes, tasks | 100 per flush |

Under heavy load, the detail of a request (its queries, user, outgoing calls, cache operations and exception) is sampled. The requests themselves, with their SQL time, number of queries and time spent in outgoing calls, are still counted, up to 16 MB of buffer per `flush_interval` on each server: beyond it, a request is not counted until the next interval starts.

## The buffer

What is recorded is first written to files, in a subdirectory of the system temporary directory (or of `recording.buffer_dir`) that only the user running PHP can access. The text of the recorded queries and the identifiers of the signed-in users are kept there too: an identifier leaves it once its user made no request for as long as `storage.retention`.

- When the web server and the console run as different users, each keeps and flushes its own buffer.
- `buffer_dir` must exist and be writable by every user that runs PHP: give it the permissions of `/tmp` (mode `1777`, sticky) rather than a plain `0777`. JMonitor never creates it: while it is missing, the system temporary directory is used instead and a warning is logged once.
- When the subdirectory cannot be used, nothing is recorded and the page shows `Buffer directory unusable`.
- A write reads what waits 4 MB at a time, and stores each part before it reads the next. When PHP stops a write, on its memory or time limit for instance, the next one reads the first file of that part alone. A file that stops a write alone, while it is read, is thrown away, and a warning says so in the logs; a write stopped while it waits for the database keeps its files.
- While the database cannot be written to, the files wait, and each write that fails throws away those older than an hour: once the database answers again, the last hour is written, and what came before is lost, without a line in the logs to say how much. At worst that hour holds its 16 MB per `flush_interval`: 360 files with the default of 10 seconds, about 5.6 GB for each server and each user that runs PHP. A shorter interval keeps more files, a longer one fewer.

## The database

Recording needs a Doctrine DBAL connection, `default` unless `storage.connection` names another: MySQL, MariaDB, PostgreSQL or SQLite.

**Batched writes.** Your database never receives one write per request or per query. On each server, each user that runs PHP writes at most once per `flush_interval` (10 seconds by default): a web request after its response is sent, a Messenger worker between two messages and when it stops. A command writes when it ends, at most once per second. The page is the exception: each [refresh](screens.md#period-and-refresh) of the Overview or of a screen of the application writes what waits and the measures of the server, every 10 seconds while it is in view, for each browser that shows it and whatever `flush_interval`.

**Two tables.** `jmonitor_aggregates` and `jmonitor_keys` are created in that connection at the first flush, even when the routes of the page are not imported. Doctrine migrations will not try to drop them.

- A later version of the bundle upgrades them by itself. Tables created by a newer version, after a rollback for instance, are written as they are.
- Tables left without their version row, after `jmonitor_keys` was emptied by hand for instance, are repaired and keep their figures. The names that table held (routes, query texts, users…) come back as they are recorded again; one that is never recorded again stays lost.
- If the database user of your application is not allowed to create tables, run `php bin/console jmonitor:setup` at deployment with a user that is. It creates, upgrades or repairs the two tables, or tells you they are up to date.

**Retention.** The figures are kept `storage.retention` seconds, 7 days by default and at most, and the names they go with (a route, the text of a query, the identifier of a user) a day longer. What is too old is deleted by the writes, every 5 minutes: an application that records nothing deletes nothing. A period longer than the retention is neither recorded nor offered on the page: a retention of 3 days keeps what `24h` shows, not more.

**Size.** The JMonitor screen, opened by the version in the header, shows the room the two tables take and the rows they hold. MySQL, MariaDB and PostgreSQL estimate the rows of a table, shown with `~`; SQLite counts them.

### Deleting all data

`Delete all data`, on the JMonitor screen, empties both tables but the row of their version, and throws away what the buffer directory holds of the data, for the server and the user that answer the page: what waits to be written, the texts of the queries and the identifiers of the users. The directory of another server or another user keeps its own, and what waits there is written later, as usual. The action asks first, and says whether the database gives the room back:

- PostgreSQL gives it back.
- MySQL and MariaDB give it back with `innodb_file_per_table`, on by default. The tables are emptied with `TRUNCATE`, which needs the `DROP` privilege: without it they are emptied row by row, the room is kept for the next rows, and a warning says so in the logs.
- SQLite keeps it: its file does not shrink.

## Logs

A flush that fails is logged as an error, then once an hour while it keeps failing, with the number of flushes that failed and since when. The page shows `Storage unavailable` meanwhile.

When a flush works again, one line says so at the `notice` level. Many production setups of Monolog drop that level: there, the end of the hourly errors is the only sign.

When the database server closed the connection, as it does to a worker left idle longer than its `wait_timeout`, the flush opens it again.

These lines go to the `logger` service, on the `jmonitor` channel when the MonologBundle is installed; `jmonitor.logger` names another logger service.

Passwords, tokens, keys and the credentials of an address are removed from them, in the message as in the exception and its causes. An exception that carried one is logged as a `RedactedException`, whose message starts with the original class. The arguments of a stack trace are only removed from that one: keep `zend.exception_ignore_args` on in production, as the `php.ini-production` of PHP does.

## The `test` environment

Recording is off by default in the `test` environment. Forcing it on with a test setup that keeps the connection inside a transaction (`dama/doctrine-test-bundle` for instance) only logs refused flushes: nothing is written while a transaction is open.
