# The screens

![The Requests screen](images/requests.png)

The page opens on the **Overview**, which leads to every other screen; its header holds the counters of the raised checks, the period and the `Live` button. A screen of the application opens over the Overview, from the button of its card or by its address, and closes back to it. So does a component of the stack, from its name on the page.

| Screen | Address | What it shows |
|---|---|---|
| Overview | `/jmonitor` | the server and the components of the stack, read live, one card per screen of the application, with what needs a look; the version of the bundle in the header, and its settings in a panel |
| Requests | `/jmonitor/requests` | the traffic, the responses by the family of their status (2xx, 3xx, 4xx, 5xx) and the response times, over the period and [bucket by bucket](#the-requests-screen); then per route: requests, statuses, total, average and p95 response times, where the average request goes between your PHP code, SQL and outgoing HTTP calls, 5xx errors, slow requests, N+1 |
| Queries | `/jmonitor/queries` | the queries by statement (`SELECT`, `INSERT`, `UPDATE`, `DELETE`), over the period and [bucket by bucket](#the-queries-screen), and where the SQL time goes; the slow queries, then the queries repeated within one request, command, message or task (N+1) with where they run; then per SQL query: runs, total, average and maximum time, slow runs |
| Cache | `/jmonitor/cache` | per cache pool: hit rate, reads, misses, writes and deletes, and its hits and misses [bucket by bucket](#the-cache-screen); the hit rate of all the pools beside the one of the stretch before; the pools that were not read are named under them |
| HTTP | `/jmonitor/http` | per called host: calls, total, average and maximum time, calls without an answer, 4xx and 5xx responses, and for the first hosts their average time and what went wrong [bucket by bucket](#the-http-screen) |
| Exceptions | `/jmonitor/exceptions` | the exceptions of the period beside the stretch before it, and what threw them: requests, messages, commands or scheduled tasks; then per exception class, [bucket by bucket](#the-exceptions-screen): its count, its last occurrence, and the routes, commands, messages and tasks where it was thrown |
| Users | `/jmonitor/users` | the signed-in users at work [bucket by bucket](#the-users-screen); then per user: when they made requests, their requests, average response time, 5xx errors and slow requests |
| Background | `/jmonitor/background` | `Messages`: what was sent beside what the workers handled, [bucket by bucket](#the-background-screen); then per class, sent, handled, average and p95 time, last run, failures, retries, and the [queues](#the-queues-of-messenger). `Scheduled tasks`: schedule, next run or how late it is, last run, runs, failures. `Commands`: runs, average and maximum duration, last run, failures. What ran before the period stays listed, with its last run |
| A component of the stack | `/jmonitor/stack/php`, `/jmonitor/stack/mysql`… | the server, PHP, Symfony, the web server, a database or Redis, read live: see [The live stack](stack.md) |
| JMonitor | `/jmonitor/jmonitor` | what JMonitor itself takes and runs on: its tables, its buffer and the versions of its packages |

What each screen counts, and what it never keeps, is in [Recording](recording.md).

A card or a section only appears when its component is installed and its recording option is on: HTTP needs the `http_client` service of the framework, Users the SecurityBundle, `Messages` needs `symfony/messenger` and `Scheduled tasks` needs `symfony/scheduler`. A screen left without any section disappears, and its address answers 404. The cards never depend on what was recorded: one without data says `Nothing recorded`. The bottom of the Overview names the card of HTTP calls or of Users that your application cannot have, unless its recording option is off.

## Period and refresh

The period offers `1h`, `6h`, `24h` and `7d`, without those longer than `storage.retention`. The stack has no period: it shows what is true now.

The page refreshes itself every 10 seconds while it is in view. The `Live` button tells how old the figures are; a click pauses the refresh, a choice your browser remembers. A refused refresh, once your session has expired for instance, stops it. When one has no answer after a minute, the button says so; after five, it is given up and tried again. Without JavaScript, the page does not refresh.

While a screen is open over the Overview, only that screen is refreshed, and the Overview once it closes. Its period is the one of the page: close the screen to choose another. Without JavaScript, each screen is a page of its own: the button of a card and the cross that closes the screen are plain links.

## Width of the page

The mark on the right edge of the `/jmonitor` page expands the Overview, then brings it back, a choice your browser remembers. The mark is hidden on a window narrower than 1728 px. EasyAdmin has its own.

Where its card is narrow, a table leaves out the p95 of Requests, the average time of Queries and of Users, and the namespace of a class, whose full name shows on hover. The first two are back once the page is expanded. A card you sort by one of these columns shows it in place of its neighbour.

## TV mode

The screen icon of the header, on the Overview, shows the page in full screen on a monitor you only look at: the same data, without scrolling, at a size that follows the one of the screen. The header works as on the page: the version, the raised checks and their details, the period and `Live`. The screen icon brings the page back, as `Esc` does. The cards themselves do not answer to a click. It is made to be read from afar: the CPU, the memory and the disk of the server are three large gauges, and the stack only lists the components that are not healthy, the critical ones first and three at most, with what their check says; the others are counted. The tables under a curve show their first three rows, without the columns a narrow card leaves out. The other cards are those of the page, with the sort chosen for each.

- The page refreshes itself even if you had paused `Live`, which is paused again when you leave the mode, unless you used `Live` in the mode: your choice is kept. When a refresh fails, the figures fade and `Live` says since when.
- The browser keeps the screen on only over HTTPS or on `localhost`. Elsewhere, the sleep settings of the machine apply.
- The browser only enters full screen on a click: a page that reloads, once your session has expired for instance, leaves the mode.
- The button is hidden on a narrow window, and where the browser does not allow full screen.

## The Requests screen

- The curves have 60 points: one per minute over `1h`, per 6 minutes over `6h`, per 24 minutes over `24h` and per 2 h 48 min over `7d`. The last one is still filling up.
- The success rate is the share of the 2xx and 3xx responses. No check judges it: only a 5xx response raises `requests.server_errors`.
- A key of the legend of the responses hides its family, and shows it again; the scale follows what is left. The address keeps the choice (`?hide=2xx,3xx`), so that a link or a reload shows the same plot.
- The median, the p95 and the p99 are estimates: a request is counted under the first of ten bounds it does not exceed, from 10 ms to 10 s, and a percentile is read between two bounds. The average and the slowest request are exact.
- The dashed line of the slow requests is `recording.slow_threshold`. It is drawn on the distribution when the threshold is one of the ten bounds, and on the curve of the response times once its scale reaches it. The threshold of a route in `recording.slow_routes` is not drawn.

## The Queries screen

- A query counts under `SELECT`, `INSERT`, `UPDATE` or `DELETE` by the keyword it starts with; a `WITH` that only reads counts as a `SELECT`. `Other` is every query left: another statement such as `CREATE TABLE` or `REPLACE`, a `WITH` that writes, and a query whose text is not kept.
- A key of the legend of the queries hides its statement, and shows it again; the scale follows what is left. The address keeps the choice (`?hide=select`), as it keeps a table shown whole (`?all=slow,nplus1`).
- `Where the SQL time goes` ranks the five requests, commands and messages that spent the most time in SQL, each with its share of the SQL time of the period. The queries of a scheduled task count in the figures of the screen, but a task is not ranked there.
- The tables of the slow and of the repeated queries show five rows until you ask for all of them: at most the fifty queries with the most slow runs, and the repeated queries that are tracked one by one.

## The Exceptions screen

- A class, and each place where it was thrown, has a strip of 60 cells: one per minute over `1h`, per 6 minutes over `6h`, per 24 minutes over `24h` and per 2 h 48 min over `7d`. A cell is darker as it counts more, on four levels that cut in four the largest count of a cell of the listed classes; the key over the strips gives their bounds, and pointing at a cell tells its count.
- `Hour before` is what the hour that ended as the period started counted, `6 hours before` over `6h`. It is read in the buckets of the next period, so it ends up to 6 minutes before the period starts, 24 minutes over `6h`. It is not told over `24h` and `7d`, nor while nothing was stored that far back.
- `New` marks a class that was not thrown before the period started, as far back as `storage.retention` goes. No class is marked over `7d`, nor while nothing older than the period is stored, nor when classes were counted together under `Other exceptions` before it: nothing tells which ones.
- The bar counts the exceptions by what threw them. Its `Other` part is what was thrown where the place is not tracked one by one.
- At most the 100 places that threw the most are listed under their classes.

## The Cache screen

- The first six pools of the sort have a card each, the others a row in the table under them. At most 50 pools are shown; the pools that are not tracked one by one count together as `Other pools`.
- The bars of a card stack the hits and the misses of each bucket, on a scale of its own: 60 buckets, one per minute over `1h`, per 6 minutes over `6h`, per 24 minutes over `24h` and per 2 h 48 min over `7d`. Pointing at a bar tells both counts.
- A read is an item asked by `get()`, `getItem()` or `getItems()`; a `get()` that computes its value is a miss and a write. `Deletes` counts the items removed by their key. `hasItem()`, the clearing of a pool and the invalidation of a tag are not counted: a pool that was cleared shows by its misses, which rise at once.
- `Hour before` is the hit rate of the hour that ended as the period started, `6 hours before` over `6h`, read as [on the Exceptions screen](#the-exceptions-screen). It is not told over `24h` and `7d`, while nothing was stored that far back, nor when that stretch had no read.
- When a single pool was used over the period, it tells its figures on its card, without totals.
- The word after the name of a pool is where it keeps its items, named after its adapter when the container is compiled: `Redis`, `Filesystem`, `APCu`, `Array`… A chain names each of its adapters (`Array + Redis`), `cache.app` on `cache.adapter.system` reads `PHP files`, and an adapter of your own is named by the pool it decorates, else by its class. Nothing is stored for it, and a pool that is no longer declared has none.
- A declared pool that was neither read nor written over the period is named under the cards. While the pools are too many to be tracked one by one, none is named: `Other pools` may count it.

## The HTTP screen

- The first six hosts of the sort have a card each, the others a row in the table under them. At most 50 hosts are shown; the hosts that are not tracked one by one count together as `Other hosts`.
- The curve of a card is the average time of the calls of each bucket, on a scale of its own: 60 buckets, one per minute over `1h`, per 6 minutes over `6h`, per 24 minutes over `24h` and per 2 h 48 min over `7d`. It breaks where no call was made.
- The strip under the curve has one cell per bucket where a call was made. The cell is taller when a call was answered with a 4xx or 5xx status, and the tallest when one got no answer; pointing at the curve tells the average of the bucket and what went wrong in it.
- A check listed in `ignore_checks` no longer marks its cells: with `http.errors` ignored, a bucket with a 4xx response is drawn as answered.

## The Users screen

- The curve counts the users who made at least one request in each bucket: 60 buckets, one per minute over `1h`, per 6 minutes over `6h`, per 24 minutes over `24h` and per 2 h 48 min over `7d`. `Last minute` is the last bucket that is over, the one still filling up left aside; `Peak` is the bucket with the most users, the latest one when several tie.
- Only the users tracked one by one are counted there. Those added up as `Other users` are not: where they exist, a bucket had more users than the curve tells.
- The line of a user is filled over the buckets where they made a request. A mark stands where one of their requests was slow, a taller one where one was answered with a 5xx status; pointing at a mark tells how many, and how long ago.
- A check listed in `ignore_checks` no longer draws its marks: with `requests.slow` ignored, a bucket with a slow request is drawn as any other.
- An anonymous request is on no line: see [Users](recording.md#users) for what is attributed to a user.

## The Background screen

- The curve sets the messages sent beside those the workers handled in each bucket: 60 buckets, one per minute over `1h`, per 6 minutes over `6h`, per 24 minutes over `24h` and per 2 h 48 min over `7d`. `Peak` is the bucket where the most messages were sent, the latest one when several tie.
- The strip under the curve has a cell on each bucket where an attempt was retried, a taller one where a message failed for good; pointing at the curve tells how many.
- Each row of the three tables has a bar on each bucket where it ran. The bar of a message is as high as the times it was handled in the bucket; the bar of a scheduled task or of a command, as high as the average duration of its runs in the bucket. Both are drawn against the highest bar of their own row: the heights of two rows do not compare. Pointing at a bar tells what it counts and how long ago.
- A bar is marked where an attempt was retried, and taller where a message or a run failed. A check listed in `ignore_checks` no longer marks its bars nor its cells: with `messages.failed` ignored, a bucket with a failed message is drawn as any other. The failed messages and runs are still counted, on the card and beside the title of `Scheduled tasks` and `Commands`.
- A part with nothing to list is left out: `Scheduled tasks` lists the declared tasks before their first run, `Messages` and `Commands` come with the first message or run recorded.

## Tables

Each table lists the first 50 rows of its sort and says how many more are not shown; the key figures of its screen count them all. What is not tracked one by one is added up on an `Other …` row: see [What is kept individually](recording.md#what-is-kept-individually).

A card of the Overview and the screen it opens start on the same sort: by `Problems` as soon as a row has one, the worst first, or else by the column below. Cache always starts by its reads, a hit rate under the threshold in amber. The tables of the Background screen keep their own sorts.

| Card | Sorted by, without a problem |
|---|---|
| Requests | the highest average time |
| Queries | the highest total time |
| Exceptions | the most frequent |
| HTTP calls | the highest average time |
| Users | the most requests |
| Background, `Messages` and `Commands` | the latest run |
| Background, `Scheduled tasks` | the late tasks, the latest first, then the next run, the soonest first, whether a run failed or not |

A click on a header sorts a card by that column, a second one turns the order around. A card names its sort beside its title, as in `Top 5 routes by avg`, or `Bottom 5` in the ascending order: a click on it lists the sorts. A card without a table is sorted from that list, where the sort it already has turns the order around. `Messages` and `Commands` are sorted each on its own, and `Scheduled tasks` always follows its next runs. Your browser remembers the sort of each card, in its `localStorage`, and sends it with each refresh: the address of the page does not hold it. The button of the card then opens its screen on the same sort, but for Background. Without JavaScript, the cards keep the sort they start on.

## The checks of the application

A check is raised as soon as one occurrence is recorded in the period shown, but for `tasks.late`, which is judged now, whatever the period. It is listed with its identifier in its screen, and shows there on its key figure and on the tag of its row. On the Overview it shows on the card of its screen.

The two counters of the header add up the critical checks and the warnings raised: those of the application over the period shown, the late tasks of now, and those of the stack at its last read, an `Info` check of the stack not counting. A click lists them, the critical ones first; each line opens the screen or the component that raised it.

| Check | Severity | Screen | Raised by | Threshold |
|---|---|---|---|---|
| `requests.server_errors` | Critical | Requests | a response with a 5xx status | none |
| `requests.slow` | Warning | Requests | a request that took the threshold or more | `recording.slow_threshold`, or the one of its route in `recording.slow_routes` |
| `queries.slow` | Warning | Queries | a query execution that took the threshold or more | `recording.sql.slow_threshold` |
| `queries.repeated` | Warning | Queries | the same `SELECT` run the threshold number of times or more within one request, command, message or task (N+1) | `recording.sql.n_plus_one_threshold` |
| `http.failures` | Critical | HTTP | an outgoing call that got no answer: a timeout or a network error | none |
| `http.errors` | Warning | HTTP | an outgoing call answered with a 4xx or 5xx status | none |
| `cache.low_hit_rate` | Warning | Cache | a cache pool that found less than half of its reads | 20 reads or more in the period, not configurable |
| `messages.failed` | Critical | Background | a message that failed in a worker and will not be retried | none |
| `tasks.failed` | Critical | Background | a run of a scheduled task that ended with an exception | none |
| `tasks.late` | Critical | Background | a scheduled task that should have run by now: see [Late tasks](recording.md#late-tasks) | 5 minutes after its time, plus its longest run, not configurable |
| `commands.failed` | Critical | Background | a command run that ended with a non-zero exit code | none |

- `cache.low_hit_rate` leaves aside the pools added up on the `Other pools` row.
- Exceptions shows no check of its own: the errors behind its exceptions show on Requests and Background. Users shows the two checks of Requests for the signed-in users.

### Silencing a check

A route that is slow by nature, such as one that waits for an AI service, keeps its check with a threshold of its own:

```yaml
# config/packages/jmonitor.yaml
jmonitor:
    recording:
        slow_threshold: 1000
        slow_routes:
            app_ai_estimate: 10000   # slow from 10 s on
            'app_export_*': 30000
```

The key is the name of the route, without its method. An exact name comes before a pattern, and the first pattern that matches is used. The threshold applies when a request is recorded: the requests already counted as slow stay so until they leave the period.

Any check, of the application or of [the stack](stack.md#checks), is silenced by its identifier:

```yaml
jmonitor:
    ignore_checks:
        - http.errors
        - symfony.flex_recipes
        - 'cache.low_hit_rate:app.search'   # this cache pool only
```

- A silenced check is no longer tagged, listed nor counted in the header. The figure stays on its screen, but for `tasks.late`: no task is said late any more.
- It applies at once, to what is already recorded too.
- Only `cache.low_hit_rate` takes a name, the one of a pool.

## The Overview

`/jmonitor` opens on the Overview, whatever is recorded. It shows:

- **Server** and **Stack**: the processor, the memory and the disk of the server, then each component of the stack, read right now, with its state and its version. The components that were looked for and not found follow, with the reason on hover. See [The live stack](stack.md).
- **One card per screen of the application**. Requests, Queries and Exceptions show their count over the period with its curve, over a table of at most five rows: pointing at a curve tells the value of all three at the same moment. Users shows the first users of its sort, each with their requests, or their average time once sorted by it, then everybody else as one. Cache shows the hit rate of its first three pools, and HTTP calls its first three hosts. Background has one card per section: `Scheduled tasks` is the task that runs next, or the one that is late, then the three that follow; `Messages` is the messages handled, then its first classes; `Commands` is their last runs. Sorted by another figure, either shows that one. A message or a command that did not run in the period stays listed with its last run, as far as `storage.retention` goes. What is not tracked one by one comes last, on its `Other …` row, while there is room. The button of a card opens its screen, at its section for Background.
- **The version of the bundle**, in the header, with a blue dot once a later release of `jmonitor/jmonitor-bundle` or `jmonitor/collector` is out. It opens the JMonitor screen: the room its two tables take in your database and the rows they hold, what waits in the buffer, when it was last written and purged, and the installed and latest versions of both packages. That screen also deletes all data: see [Deleting all data](recording.md#deleting-all-data).
- **Preferences**, in the `Settings` panel: whether the card of Users shows avatars or a table, on the page and in TV mode, and whether an avatar is an initial or a picture from Gravatar. The choices are kept in the browser, not in the configuration.
- **Configuration file**, in the same panel: the settings that change what the screens show, each with its key in `config/packages/jmonitor.yaml`.

Five things to know:

- The page is shown without reading the database. Its cards follow in one more request, which first writes what the buffer holds, then reads them with the counters of the header. Without JavaScript, `Load the rest` displays the whole page at once.
- Without a database to read, after a flush or a read that failed, or with nothing stored while the recording is off or its buffer directory cannot be used, the page says why in place of the cards. The screens of the application are then opened by their address.
- The latest releases are read from GitHub, only during a refresh of the Overview, never while the page is being displayed. A release is kept a day in a cache pool of its own, under `cache.app`. When GitHub cannot be read, nothing is shown and it is not asked again for an hour.
- Gravatar is off until it is chosen in a browser. Then, for each user whose identifier is an email address, that browser asks `gravatar.com` for a picture, with the SHA-256 hash of the address and without a referrer: Gravatar sees the address of the browser and the hash it knows the user by. A user without a picture keeps its initial, and so does every user when the Content Security Policy of the application does not allow images from `gravatar.com`.
- The slow readings of the stack, such as the end-of-life dates or the outdated Flex recipes, only start during a refresh of the Overview or of a component, never while the page is being displayed. The Overview does not count the queues: they show on the Background screen.

## The queues of Messenger

On the Background screen, `Queues` shows how many messages wait in each Messenger transport. It is read live, like the stack: it needs neither a database nor the recording. The transports are only counted while the Background screen is open.

**How it counts.** The transports are counted by the console of your application, `bin/console jmonitor:stack:queues`, a hidden command started in a process of its own, so that a transport that hangs cannot hold the page. It needs:

- `bin/console` in the project directory;
- a PHP of the command line that the web server can run, found as Symfony does, through `PhpExecutableFinder`. FrankenPHP alone is not enough: its image must also ship `php`, as the official one does.

Counting a transport connects to it as `messenger:stats` does: a Doctrine transport left with `auto_setup` creates its table on the first count, and an AMQP transport left with `auto_setup` declares its queues. The scheduler and `sync://` transports are left out, and at most 50 transports are counted.

**How often.** The count is kept 30 seconds, shared by all your web servers through the cache: however many people watch the screen, the transports are counted at most once every 30 seconds. `Read again now`, in the detail of Symfony, forgets the count too.

**When it fails.** A transport that cannot be counted shows `—`, with the reason on hover:

- `this transport cannot count`: it does not implement `MessageCountAwareInterface`, like the in-memory transport;
- the error of the transport, such as a broker that cannot be reached, without the credentials of the addresses it names;
- `did not answer in time`: the count took longer than 3 seconds;
- `not counted: an earlier transport did not answer in time`.

A count that fails as a whole, because the command fails or lists nothing within 3 seconds, shows `Not counted`, or keeps the last known numbers under a `stale` tag. It is tried again 10 minutes later, or an hour later when `bin/console` or the PHP of the command line is missing; `cache:pool:clear jmonitor.stack.cache` asks again at once. `Not counted` also shows when the cache of the application does not work.

**Turning it off.** `stack.symfony.messenger: false` removes `Queues`, and the command is never started.
