# The servers of the stack

What [the live stack](stack.md) needs from each server before it can read it, and what a server that does not answer costs a display.

- [The web server](#the-web-server)
- [MySQL and MariaDB](#mysql-and-mariadb)
- [PostgreSQL](#postgresql)
- [Redis and Valkey](#redis-and-valkey)
- [A server that does not answer](#a-server-that-does-not-answer)

## The web server

The web server that serves the page gets its own card. It is recognised from what PHP sees, without any request:

- **FrankenPHP** when PHP runs inside it;
- **Apache** when PHP runs as its module (`mod_php`), or when Apache passes a `SERVER_SOFTWARE` starting with `Apache` to PHP-FPM;
- **Nginx** when it passes a `SERVER_SOFTWARE` starting with `nginx` to PHP-FPM, as the `fastcgi_params` file it ships does.

Behind another server, such as Caddy in front of PHP-FPM, none is recognised.

Its figures come from its status page, which you expose. PHP reads it with `allow_url_fopen`, within 2 seconds, without following redirects, so the address must be reachable from PHP itself: from inside its container when PHP runs in one. Set it with `endpoint` when the default does not fit.

### Apache

Turn `mod_status` on, and expose its page to local requests only. It is read at `http://localhost/server-status`, in its machine-readable form (`?auto`):

```apache
<Location "/server-status">
    SetHandler server-status
    Require local
</Location>
```

If a `.htaccess` sends every address without a file to `index.php`, as the one of `symfony/apache-pack` does, `/server-status` may reach your application instead. Leave the page out of the rewriting with `RewriteCond %{REQUEST_URI} !=/server-status` before its `RewriteRule`.

### Nginx

Add a `stub_status` location to the `server` block that answers `http://localhost`. It is read at `http://localhost/nginx_status`:

```nginx
location = /nginx_status {
    stub_status;
    allow 127.0.0.1;
    allow ::1;
    deny all;
}
```

Its version and settings (`worker_processes`, `worker_connections`, `keepalive_timeout`, `gzip`…) come from `nginx -V` and `nginx -T`, and the CPU count from `getconf _NPROCESSORS_ONLN`, run on the machine or in the container of PHP. Only the version and those settings are kept, never the rest of the configuration.

- Without the `nginx` command there, as when Nginx and PHP-FPM run in two containers, the version comes from the `SERVER_SOFTWARE` that Nginx passes, unless `server_tokens off` hides it.
- `nginx -T` only gives the settings when PHP is allowed to run it, as root in practice. Without them, the connection limit is unknown and the `nginx.connections` check cannot run.
- Only the directives written outside the `server` blocks are read: a value set for one site does not show.
- A directive that is not written there shows the default of Nginx, which the detail says on hover, even when a `server` block sets it: without `worker_processes` and `worker_connections`, the connection limit is 1 × 512. `user`, `access_log` and `error_log` show nothing then: their default depends on how Nginx was built.

### FrankenPHP

Turn the Caddy metrics on with the `metrics` global option of the Caddyfile. They are read at `http://localhost:2019/metrics`, served by the Caddy admin API, which is on by default:

```caddyfile
{
	metrics
}
```

Its version, and the version of the Caddy it is built on, come from `frankenphp version`.

The same export gives what the detail says beside the threads and the workers, without another request:

- when the process started and the memory it holds, PHP included (`process_start_time_seconds`, `process_resident_memory_bytes`);
- in classic mode, the requests per second and the time per request, which FrankenPHP does not count without a worker: they are those of the `php` handler of Caddy (`caddy_http_requests_total`, `caddy_http_request_duration_seconds`), every site of the Caddyfile added up, the wait for a thread included.

In worker mode, each worker script has its own card. FrankenPHP counts the requests that wait for a worker among its busy workers: the detail shows at most as many busy workers as the script has, and the others in its queue.

### In two containers

When PHP and the web server run in two containers, the request comes from the address of the PHP container, which `Require local` and `allow 127.0.0.1` refuse. Open the page to that address, or to its network, and set `endpoint` to the name of the web server, such as `http://nginx/nginx_status`.

### A status page that cannot be read

The card says so, and the detail of the web server gives the reason and what to do. An address that answers something other than a status page, a 404 or a redirection to a login page of your application for instance, is tried again an hour later; one where nothing answers, a minute later.

That probe leaves no line on the Requests screen, unless your application has a catch-all route. A request is not recorded when it carries the `X-Jmonitor-Probe` header, matches no route, comes from a loopback or private address (or from the address of the server), and carries no relay header (`X-Forwarded-For`, `Forwarded`, `X-Real-IP`, `Via`, `X-Forwarded-Proto`, `X-Forwarded-Host`, `CF-Connecting-IP`, `True-Client-IP`).

## MySQL and MariaDB

Every Doctrine DBAL connection whose driver is MySQL (`pdo_mysql`, `mysqli`, a `driverClass` that extends the MySQL driver of DBAL, or a `mysql://` or `mysql2://` URL) is read, whether the server behind it is MySQL or MariaDB. Where a connection leads is read from the parameters DoctrineBundle gives it: no connection is built, and none is opened, to learn its server.

**Which connections.** `stack.mysql.connections` names the connections to read; empty, every MySQL connection is read. `stack.exclude_connections` leaves out every connection whose name matches one of its patterns (`*` and `?`), such as a replica or a backup the screen should never open. A connection both listed and excluded stops the container build.

- A listed name that is not a Doctrine connection, or whose parameters cannot be read, shows as unavailable, with the reason.
- A URL whose password holds a `/`, `?` or `#` that is not encoded cannot be read: encode the password (`%2F`, `%3F`, `%23`).

**Read once per server.** The connections that lead to one server are read once on the page. Two connections lead to one server when their configuration gives the same host and port: `localhost` and `127.0.0.1` count as two servers, and so do a host name and its address. A Unix socket is a server of its own. The page reads the first connection of each server, up to 8 servers, and says how many more there are.

**One detail per connection**, at `/jmonitor/stack/mysql?connection=<name>`.

| What | How often | Where |
|---|---|---|
| The status of the server (`SHOW GLOBAL STATUS`): connections, queries, buffer pool, temporary tables, locks | at most once every 10 seconds for each server, shared by all your web servers through the cache | cards and details |
| Its settings (`SHOW GLOBAL VARIABLES`): version, `max_connections`, `innodb_buffer_pool_size`… | once an hour for each server | cards and details |
| The size of the data and of the indexes of the database (`information_schema.TABLES`) | once an hour for each connection | detail only |
| The slowest queries of the database (`performance_schema.events_statements_summary_by_digest`) | once a minute for each connection | detail only |

**Privileges.** The status and the settings need none. The size counts the tables the database user of the connection can see. The slowest queries need `SELECT` on one table; without it the detail says so, and the rest is read as usual:

```sql
GRANT SELECT ON performance_schema.events_statements_summary_by_digest TO 'app'@'%';
```

MariaDB turns `performance_schema` off by default: set `performance_schema = ON` in the configuration of the server and restart it, or the detail shows no slowest query.

**The slowest queries** are the digests of `performance_schema`, the 10 slowest on average. Every value is replaced by `?`, so no value of your data shows. Their counts and times add up since the server started. The queries that name `performance_schema` or `information_schema` are left out, those of the screen among them.

**The sizes.** On MySQL 8, `information_schema` keeps the sizes in a cache of its own for a day (`information_schema_stats_expiry`): they can be up to a day old. The query that renews that cache takes longer: 4 to 7 seconds for 2,000 tables, measured on MySQL 8.4 and 8.0. A reading of the sizes that takes more than 10 seconds shows as unreadable on the detail only: the server is not said to be down.

**The connections of your application.** A connection the screen opened is closed at the end of the read, and its wait for an answer is bounded to 10 seconds. A connection your application had already opened is used as it is and left open. A primary/replica connection is read on its primary.

## PostgreSQL

Every Doctrine DBAL connection whose driver is PostgreSQL (`pdo_pgsql`, `pgsql`, a `driverClass` that extends the PostgreSQL driver of DBAL, or a `postgres://`, `postgresql://` or `pgsql://` URL) is read, found the same way as a MySQL one. `stack.postgresql.connections` names the connections to read, and `stack.exclude_connections` applies to them too.

**Read connection by connection**, since the figures PostgreSQL gives are those of one database: its cache hit rate and transactions per second are those of the database of the connection, while its connections are those of the whole server. The page reads up to 8 connections, and says how many more there are. The detail is at `/jmonitor/stack/postgresql?connection=<name>`.

| What | How often | Where |
|---|---|---|
| The statistics of the database (`pg_stat_database`), its sessions (`pg_stat_activity`), the connections of the server, when it started and its clock | at most once every 10 seconds for each connection, shared by all your web servers through the cache | cards and details |
| The settings of the server (`pg_settings`): version, `max_connections`, `shared_buffers`, `autovacuum`… | once an hour for each connection | cards and details |
| The rows, the scans and the sizes of the tables of the schema (`pg_stat_user_tables`), and the size of the database | once a minute for each connection | checks and details |
| The slowest statements of the database (`pg_stat_statements`) | once a minute for each connection | detail only |

The tables counted are those of one schema, `public` by default, set with `stack.postgresql.schema` for every connection. The size of the database covers all its schemas.

**Privileges.** A role without privilege only sees the state of its own sessions. The screen says so, with how many sessions of other roles it cannot see, and judges the transactions left idle and the sessions waiting for a lock among the sessions it can read only. Grant the role `pg_monitor` to see everything:

```sql
GRANT pg_monitor TO app;
```

**The slowest statements** need the `pg_stat_statements` extension, loaded by the server and created in the database. Without it, the detail says so and the rest is read as usual.

```ini
# postgresql.conf, then restart the server
shared_preload_libraries = 'pg_stat_statements'
```

```sql
CREATE EXTENSION IF NOT EXISTS pg_stat_statements;
```

- A role sees the text of its own statements only: those of other roles are counted, not shown, unless the role has `pg_read_all_stats` or `pg_monitor`.
- Only the statements that start with `SELECT`, `INSERT`, `UPDATE`, `DELETE` or `WITH` are shown, the 10 slowest on average: PostgreSQL keeps the text of the others as it was written, a password among them in `CREATE ROLE … PASSWORD`.
- Each text is read again with the rules of the Queries screen, its values replaced by `?`, and left out when it cannot be read.
- Their counts and times add up since the statistics were reset.
- The text of the queries of the sessions, blocked or blocking, is never kept nor shown.

Under DoctrineBundle 3 and DBAL 4, a PostgreSQL connection without `server_version` nor `charset` cannot be opened, by your application or by the screen: its detail gives the error of DBAL.

## Redis and Valkey

The Redis and Valkey servers of your application each get a card. They are found without opening a connection, from the first of these that gives one:

1. `stack.redis.connections`, each DSN under an id of yours; an environment variable is accepted, and a `%` written in a DSN is doubled (`%%`), as in any Symfony parameter;
2. the DSN of the cache pools on Redis, `cache.app` among them, and of the sessions when `framework.session.handler_id` is a Redis DSN;
3. the `REDIS_URL` environment variable.

The DSN of Messenger and of the Lock component are not looked for: name such a server under `stack.redis.connections`.

```yaml
# config/packages/jmonitor.yaml
jmonitor:
    stack:
        redis:
            connections:
                cache: '%env(REDIS_URL)%'
                queues: 'redis://queues:6379'
```

**Read once per server**, at the host and port, or the socket, of its DSN. Two DSN that only differ by their database lead to one server, since `INFO` is the same for every database of a server, but `localhost` and `127.0.0.1` count as two servers. The page reads up to 8 servers. The detail is at `/jmonitor/stack/redis?connection=<id>`.

**What is sent.** Only `INFO`, besides the password and the choice of the database the DSN gives, at most once every 10 seconds for each server, shared by all your web servers through the cache. `CONFIG` is never sent, and no key is read. Of a DSN, only the scheme, the host, the port and the socket are kept and shown, never the user nor the password.

**What it needs.** The `redis` extension or the `predis/predis` package. The screen opens a connection of its own, never one of your application: 1 second to connect, 2 seconds for the answer, never persistent, closed at the end of the read. The options of the DSN that would keep it open or let it wait longer (`timeout`, `read_timeout`, `retry_interval`, `persistent`, `persistent_id`, `lazy`, `class`) are left out of it; the others, such as `dbindex` or `ssl`, are kept.

**What is not read.** Redis Cluster, Sentinel and the DSN with several hosts: the card, or the greyed-out pill of a component not detected, says so. So is a DSN whose password holds a `/`, `?` or `#` that is not encoded.

- A user that may not run `INFO`, or may not select the database of the DSN, raises a `Warning` with the reason, not a server that cannot be reached.
- Valkey is recognised, by its schemes `valkey://` and `valkeys://` and by what its server tells, and its support dates are those of Valkey.
- When the Redis server also holds `cache.app`, its failure takes down the cache of the stack too: the page answers at once, says that the live stack needs a working cache, and only shows what PHP reads in its own process until the server is back.

## A server that does not answer

A database or a Redis server that cannot be reached raises a `Critical` check: its detail says so and keeps its last reading, if it had one. The reason never shows the password, the database user nor the URL of the connection.

What it costs a display depends on how the server fails.

MySQL and MariaDB:

- a closed port, such as a stopped server on a host that answers: nothing, the refusal comes at once;
- a host that does not answer at all: a display waits up to 30 seconds;
- a server that accepts the connection and then stops answering: a display waits 10 seconds, when the screen opens the connection itself and PHP lets it call `ini_set` (not listed in `disable_functions`); otherwise it waits as long as the timeouts of your application;
- a connection your application already holds open, as under the worker mode of FrankenPHP once a request has used it, or a persistent one (`persistent: true`, or `PDO::ATTR_PERSISTENT` in its `options`): it is used with the timeouts of your application, and a server that stops answering can keep a display waiting much longer.

PostgreSQL, which has no bound of its own on the wait for an answer:

- a closed port: nothing, the refusal comes at once;
- a server that accepts the connection and then stops answering: a display waits up to 30 seconds, once;
- a connection your application already holds open: a server that stops answering keeps the display waiting as long as it does not answer, and the worker with it.

Redis: a server that does not answer makes one display wait 2 seconds. A host name that the DNS does not answer can make it wait longer, since PHP does not bound the resolution.

After such a wait, none of the readings of that connection is asked again for five times the wait, one minute at least and ten minutes at most. `Read again now`, in the detail of a component, asks every connection of that component again at once.

- The wait is for each connection shown. The page reads one connection per MySQL server, so a server that does not answer makes one display wait once.
- A PostgreSQL server that keeps a display waiting 2 seconds or more makes the other connections to it, read in the same display, show its failure at once rather than wait in turn.
- A connection that fails for a reason of its own, such as a refused password, does not make the other connections of its server show as failed. It stays `Critical` until it is read again itself.

**The time limit of PHP.** Before it reads a database or a Redis server, the screen raises the time limit of its own request (`max_execution_time`) to 45 seconds when it is shorter, so that a server that keeps it waiting fails on the bound of its connection rather than on the limit of PHP. The former limit is put back at the end of the read. A limit of 0, or of 45 seconds or more, is left as it is, and so is any limit when `set_time_limit` is listed in `disable_functions`.

- If PHP stops the request anyway while it waits for a server, the next display shows that server `Critical`, and does not wait for it again before the end of its pause.
- Under PHP-FPM, `request_terminate_timeout` ends the process without letting PHP know: when it is shorter than the wait, the screen keeps its former readings and stays in its reading state five minutes before it asks again.
