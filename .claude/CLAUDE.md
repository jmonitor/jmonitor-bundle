# CLAUDE.md

## Project Overview

This is a **Symfony Bundle** (`jmonitor/jmonitor-bundle`) that records the activity of the application (requests, queries, commands, messages…) in its database and shows it on the `/jmonitor` page and, when the `jmonitor.easyadmin` option is on, inside an EasyAdmin back office, with the live state of its stack (the server, PHP, Symfony, the web server, the databases and Redis), read on demand.

## Commands

Never prepend `cd [path]` before commands, and never use `git -C "[path]"` for git commands. The shell is already running at the project root — use commands directly as-is.

```bash
# Run unit tests
composer phpunit

# Static analysis
composer phpstan

# Lint check / fix
composer lint:check
composer lint:fix

# To run a single test file:
./vendor/bin/phpunit tests/path/to/TestFile.php
```

`composer phpunit` lifts the memory limit, which the full suite needs, and Composer's time limit on scripts; a direct call of `vendor/bin/phpunit` on the whole suite needs `-d memory_limit=-1`.

## Working on this repository

- This file holds what the code does not say: a trap, an invariant, a command. What a screen shows, its layout and its sizes are read in `templates/` and `public/jmonitor.css`, never written here, and a request about a screen changes that screen, not this file.
- What has to last from one session to the next is written in the repositories, never in the memory of Claude: work goes on from several machines. The rules about this code go here; the tracking of the JMonitor 2.0 work and its method go in the private application repository (`jmonitor/jmonitor`, checked out next to this one), under `docs/v2/`. Read `docs/v2/methode.md` there before working on `3.x`.
- A merge into `3.x` is only over once the steps that follow it in `docs/v2/methode.md` are done, in the same turn: the tracking, and the mockups when a screen changed.
- PHP, Composer and the tests run in the `jmonitor-dev-app` image, never on the host: `docker run --rm --user "$(id -u):$(id -g)" -e HOME=/tmp -v "$PWD":/app -w /app --entrypoint php jmonitor-dev-app vendor/bin/phpunit tests/Twig`. Without `--user`, PHPUnit runs as root and the tests of file permissions fail. The image only has PHP 8.4: PHP 8.2 and 8.3 are covered by the CI.
- The test servers are those of `tests/compose.yaml` (MySQL on 33306, MariaDB on 33307, PostgreSQL on 35432, Redis on 36379, user `jmonitor`, password `jmonitor`), reached from the container with `--add-host host.docker.internal:host-gateway`. They hold one shared database: never two MySQL or PostgreSQL suites at once.
- MariaDB is read in place of MySQL, by the tests that read MySQL: `JMONITOR_TEST_MYSQL_URL` is pointed at it, by hand locally (`mysql://jmonitor:jmonitor@host.docker.internal:33307/jmonitor`) and in the two MariaDB jobs of the CI (10.11 and 12.3). `JMONITOR_TEST_MARIADB_VERSION` chooses the release of the local one (10.11 by default), recreated with `--force-recreate --renew-anon-volumes`. A test that names the product of the server asks the server (`SELECT VERSION()`), never the page it checks.
- Locally, only the tests a change touches run: `tests/Twig`, the folders of the classes changed, the functional tests of the screens changed. The CI of the pull request runs the whole suite on every combination. No file changes while a suite runs: it reads the templates and the stylesheets as they are.
- The CI also runs phpstan under DBAL 3 (PHP 8.2 with Symfony 6.4, PHP 8.3 with Symfony 7.4). An error that only shows there is reproduced in a throwaway copy (`git ls-files -z | tar -c --null -T - | tar -x -C <copy>`; `git archive` leaves out `tests/` and `phpstan.neon`) with `doctrine/dbal:^3.8`, Symfony Flex installed so that `SYMFONY_REQUIRE` applies.
- The CI is read job by job, in one call: `gh api repos/jmonitor/jmonitor-bundle/commits/<sha>/check-runs --jq '.check_runs[] | "\(.name)\t\(.status)\t\(.conclusion)"'`. `gh pr checks --watch | tail` returns 0 even when a job fails. The jobs without EasyAdmin and without Doctrine and the end-to-end runs do not pin Symfony: a new minor version can turn them red alone, which the `Locking symfony/*` lines of two runs tell.
- A service whose class extends or implements a type of a package the bundle does not require is declared under a `class_exists()` or an `interface_exists()` of that type: from Symfony 8.0 on, a service whose class does not load stops the compilation, even one a compiler pass removes afterwards. The CI runs `tests/Functional/WithoutDoctrineTest.php` alone with `doctrine/dbal` and `doctrine/doctrine-bundle` uninstalled, on the latest Symfony: no test of that file loads a class of Doctrine.
- Tests that fail without a defect on a loaded machine or under WSL2, whose clock jumps: `DbalLinkTest::testAQueryLongerThanTheTimeoutOnAConnectionTheLinkOpenedWaitsOnce`, the delays of `ProcessRunnerTest`, `Functional/StackScreenTest` and `MessagesQueuesTest` once the load exceeds the cores, `StackEngineTest::testDetectingRedisOpensNoConnection` and `testASecondReadThroughTheContainerReusesTheFirst`. One is run again alone before looking for a cause.
- In a test, no `:has()` in a selector of the Crawler (css-selector only reads it from Symfony 8.1), and an attribute with a capital letter (`viewBox`) is read in the markup: the Crawler gives `null` under Symfony 6.4. A test never writes the version of an installed package: a copy gives `1.0.0+no-version-set`, the CI `dev-<sha>`.
- No check nor text of the page depends on the debug mode or on the environment to spare a developer: in development, the page shows what production would show in the same state. Only a setting that is normal in development and not in production is judged apart (`StackChecks`).
- A test that displays the Overview, or the address of a detail, which renders the Overview behind its modal, reads the stack of the machine it runs on, and its flush measures that machine for the curves of the server: it asserts nothing the machine decides.
- A wait of a functional test (`requestUntil()`) carries the final count the test checks, never the mere presence of a row.
- A functional test never sleeps until a flush is due: it moves `TestClock` forward (`requestUntil()`, `advanceUntil()`), and a wait that never ends fails the test.
- `TestKernel` compiles each configuration once per run, for every test that uses it: a path that changes from one test to another goes through `runtimeVarDir()` or an environment variable, never as a literal in the container.
- `symfony/polyfill-mbstring` does not provide `mb_strcut`, and the bundle does not require `ext-mbstring`: a new `mb_*` function is looked up in the polyfill first.
- `Report::$keyCount` does not count the `(other)` row, and a period may only have that row: a text that counts keys plans for it.
- What a page says of one fact in two places comes from one read: two reads a few milliseconds apart can disagree after a flush or a purge.
- `tests/Benchmark/*.php` is read neither by the suite nor by phpstan: a change of constructor is carried there by hand. `tests/Benchmark/overhead.php` measures the reads of each screen on the three databases, from the change that writes the screen; a budget of SQL queries does not see a read that is slow.
- A screen that changed is looked at in a browser, wide and narrow, on the standalone page and under EasyAdmin, whose content box is narrower than the window.
- In the stylesheet, every selector starts under `.jm` and a custom property is only set on `.jm`: a value that changes with a card is written in the rule of that card. A rule of one class on an `h1`, an `h2`, a `p`, or on an element that already carries a styled class, loses to `.jm h2` or to that other rule: it is written `.jm .class`. Under EasyAdmin, a `dt` turns bold and what follows a `<p>` gets the spacing of its prose: the weight goes on the class of the label, and no `<p>` sits beside a button or a form.
- `dev/` holds a local dev environment (the test application with EasyAdmin, its databases and traffic), excluded by `.git/info/exclude` with `.playwright-mcp/` and `docs/superpowers/`; its source is kept in the private application repository. Nothing local is committed to this public repository.
- In a worktree, after a merge, `git checkout --detach origin/3.x`: a `checkout -B 3.x` there moves the branch checked out in the main folder.

## Storage

The tables that hold the recorded metrics, `jmonitor_aggregates` and `jmonitor_keys` (`src/Storage/`):

- A row of `jmonitor_aggregates` is one bucket of one metric type for one key. Its `resolution` is the size of that bucket in seconds; how long a resolution is kept is a setting, never data.
- Every stored value merges by sum (`entry_count`, `value_sum`) or by maximum (`value_max`): no average nor computed percentile is stored.
- The purge only deletes the resolutions the bundle writes.
- From schema version 4 on, the two tables only change by addition, a nullable column, an index or a new table: they are never dropped nor recreated, and their primary key never changes. Only the tables of an earlier version, which no release created, are dropped and recreated.
- Tables of a schema newer than the code are written as they are: never upgraded, created nor dropped. The version of the schema is a plain integer, in the `schema` row of `jmonitor_keys`.
- Without a readable version (no `jmonitor_keys`, no `schema` row, or one that is not an integer), a `jmonitor_aggregates` that has the `resolution` column is of version 4: it is kept with its rows, and the `schema` row is written again. Without that column, or without `jmonitor_aggregates`, the tables are of an earlier version.
- A table missing beside one that is kept is created, the other left as it is: `jmonitor_aggregates` under a current `schema` row, `jmonitor_keys` beside a `jmonitor_aggregates` of version 4.
- The `resolution` column only proves version 4: a later version of the schema brings its own proof before a missing `schema` row is written at it.
- A flush and `jmonitor:setup` apply the same rule (`DbalStorage::ensureSchema()`); the command also looks for a missing `jmonitor_aggregates` under a current `schema` row, and says `Repaired` when it kept tables.
- `storage.retention` is at most 7 days; a period longer than it is neither written, offered nor read (`Period::kept()`).
- Every service that logs receives `RedactingLogger` (`src/Log/`), never the `logger` service nor the one of `jmonitor.logger`: it removes the secrets from the message, the context, the exception and its causes (`Secrets::redact()`). The account a database server names stays in the logs; `ErrorMessage::clean()` also removes it, for the page. A message printed by a command goes through `Secrets::redact()`.
- A failed flush is logged through `FlushFailures`, whose count lives in a file of the buffer directory, a PHP-FPM process keeping nothing from one request to the next: once, then once per `REMINDER_SECONDS`, at once when the class of the exception changes, and a `notice` when a flush stores again; a purge alone proves nothing, it succeeds without the tables.
- The CPU, the memory and the disk of the web server are measured at each flush (`ServerMeasure`), even with an empty buffer, as `system.cpu`, `system.memory` and `system.disk` under the name of the web server (`WebNode`), one entry per measure; a curve is the `value_sum / entry_count` of each bucket (`ReaderInterface::averages()`). No measure is taken without recording, with `stack.system` off or outside Linux. One `store()` holds at most one row per bucket, type and key.
- `DbalStorage` runs a write again once, on a new connection, only when the server closed the one it ran on: a `ConnectionLost`, a connection DBAL closed, or a `SELECT 1` that fails as on a closed connection. Any other failure keeps the connection, which is the one of the application: an open unbuffered result makes every query fail on a connection that works, and closing an in-memory SQLite database empties it.
- A drain hands what waits in batches (`FileBuffer::batches()`), each discarded once its call of the consumer returned: a consumer stores each call on its own and keeps nothing for the next, and the measures of the server go with the first. The `draining` file of the buffer directory only outlives a drain PHP stopped, and says whether the entries were being read: only then is a file blamed and thrown away, never for a stop in the store, which a database that does not answer causes. `FileBufferTest::drainStoppedByPhp()` plays one. The texts of the queries are pruned once per flush, after its last batch.
- What the buffer directory keeps of the data (the slots, `hot-keys.json`, `labels/`) is deleted by `Delete all data` (`JmonitorScreen::run()`): a new file that holds a name taken from the data is deleted there too, and forgets a name not seen for `storage.retention`.
- The queries are counted by statement in the attributes of their unit (`Entry::STATEMENT_ATTRIBUTES`), written with its children and so sampled and weighted as they are, then stored under one key (`Family::Statement`, `Aggregator::ALL`). `Other` is never stored: it is the queries of a bucket minus the four statements.
- A command run by a scheduled task counts for the task alone, its queries and its errors included: no unit of its own is opened while a task is the innermost one (`Recorder::isIn()`).
- A `beginTransaction()` that fails leaves the connection counting a transaction, under DBAL 3 and 4: `DbalStorage` rolls it back before it rethrows.

## EasyAdmin integration

The `jmonitor.easyadmin` option shows the screens under every EasyAdmin dashboard. EasyAdmin is only a development dependency (`require-dev` and `suggest`), so:

- Every class or service that names an EasyAdmin type lives in `src/EasyAdmin/` and `config/easyadmin.php`, and its template in `templates-easyadmin/` (registered as `@JmonitorEasyAdmin` by `EasyAdminTemplatesPass`, only when the option is on). Nothing elsewhere: `tests/EasyAdmin/IsolationTest.php` enforces it.
- A test that loads an EasyAdmin class, even through a container built with the option on, carries `#[Group('easyadmin')]`, and no test class extends or implements an EasyAdmin type. The CI runs the suite once without EasyAdmin, with `--exclude-group easyadmin`.
- `JmonitorController` is instantiated by EasyAdmin while the routes load: it only receives the `JmonitorPage` service and a service locator, and any new dependency goes through that locator, never into its constructor. The permission is checked by `Access` on the page, on its refresh and on the actions, at request time.

## Dashboard

The `/jmonitor` page. The Overview is the page; every other screen of the bundle opens in its modal (`dialog#jm-modal`), at an address that renders the Overview behind it. A component of the stack is also a page of its own, a tab (`TabScreenInterface`), at `dashboards/<component>`.

- The page of the Overview answers before it reads: it neither flushes nor reads the application, and its cards come by its fragment (`cards=1`).
- Every variable a block template reads is set by the bundle, by `PageRenderer` or by the `include()` of the block (`block`, `page_title`, `host_header`, `in_modal`, and `section`, `null` outside a section), so that a Twig global of the host never stands in for one.
- A tab takes the place of the Overview under its top bar, which is read whole at each display of the tab, its fragment included, so that it counts its raised checks. Its period is shown off, without a link, unless what the tab shows changes with it (`TabScreenInterface::readsPeriod()`): the curves of the server.
- A tab is drawn in the frame of the modal (`_modal.html.twig` with `as_page`), without what `public/jmonitor.js` reads of a dialog (`data-jm-modal-content`, `data-jm-modal-body`, `data-jm-opener`): the script replaces it as the content of the page, and a link of a tab that opens a modal loads the page of that modal.
- Only a detected component has a tab: the address of another answers 404, where its modal says why it is missing.
- The row of tabs (`Tabs`, `_tabs.html.twig`) is made of the stack the Overview shows: every component that has a detail is in it, hidden unless the browser pinned it or its page is the one displayed. `public/jmonitor.js` pins by showing a tab and writing the `jmonitor_tabs` cookie, without a request; the page reads that cookie (`Pins`) to draw the same row at once, and never writes it.
- What the script changes of a pin (`showPins()`) is what the page renders for the same cookie: the `hidden` of a tab (`data-jm-pinnable`) and its place in the row (`Tabs::$row`: the pinned tabs in the order of the cookie, then the others in the order of the menu), the `aria-checked` of a switch and the two words of a button (`data-jm-pin`). A new place that tells a pin is written in both.
- A detail is pinned from its modal when `dashboards/<its id>` is a tab (`PageRenderer::pinned()`), which `DashboardsScreen::child()` answers without building anything of the stack for an id that is no component.
- The page holds each zone of the top bar twice, in its place and in the `<template>` of the screen: a test scopes a selector of the row to `nav.jm-tabs`, or it finds every id twice.
- A link that opens a modal (`data-jm-modal`) is a real link: without `public/jmonitor.js` it loads the page of that address.
- What a refresh replaces and the keyboard can reach carries an `id` made of what it is (its screen, its component, its table, its action), never of its rank nor of its text: `public/jmonitor.js` gives the focus back by it.
- The tests and the end-to-end scripts find the page by `data-jm-figure`, `data-jm-value`, `data-jm-component`, `data-jm-verdict`, `data-jm-read-at`, `data-jm-check` and `data-jm-severity`: none is renamed without them.
- A tone is never told by colour alone: a dot has a shape and a hidden word of its own, a tag and a part of a split carry their word. A dot takes its tone by `color`, and the border of a card is transparent, never absent, so that forced colours draw both.
- A line icon of `templates/dashboard/icon/` is an icon of Lucide, named in the first line of `LICENSE-lucide` beside it, its shapes merged into one `path`: a host page restyles the other elements of an SVG.
- The room and the rows of the tables are read from the catalog of MySQL and PostgreSQL, with `information_schema_stats_expiry` at 0 for the read, and counted on SQLite; never through the schema manager of Doctrine, whose filter (`SchemaAssetFilter`) hides the tables. Emptying them is a `TRUNCATE`, else a `DELETE`, then an `ANALYZE` so that the estimates follow.
- In TV mode a tab keeps its layout and scrolls, without a scale (`data-jm-tv-plain`, `.jm-full`): its content stays usable, and `public/jmonitor.js` places the marks of a curve by distances of the window. The rules under `.jm-tv` lay out the Overview alone, and a new rule of the shell of the mode is written for both.
- In TV mode the scale is a `transform`, never a `zoom`, which freezes Chromium under EasyAdmin, whose style sheet sets `all: revert-layer` on the content. What the mode alone shows is rendered by the page and hidden outside the mode by the stylesheet, never added by `public/jmonitor.js`: a refresh brings it.
- A check of the application (`src/Dashboard/Check/`) is only raised through `ApplicationChecks`, and its texts live in its class, the same wherever it shows.
- `ignore_checks` holds the identifiers of both kinds of checks. A tag, a tone or an order that comes from a check of the application asks `ApplicationChecks::isIgnored()` first; the figure itself stays.
- The versions of the packages read the latest releases on GitHub (`Releases`, `PackageVersions::fetchReleases()`) only while the Overview is displayed as a fragment without `cards`, at most once a day per package, a failure kept an hour; the version of the page and the modal of JMonitor read the cache alone. A development, pre-release or unknown installed version gets no tag and is not looked up.
- The cache of the releases is `jmonitor.release.cache`, a child of `cache.app` that is not declared under `framework.cache.pools`, so that its reads are not counted on the Cache screen. No test reads GitHub: the test kernel puts `FakeReleaseSource` in its place.
- The base rule of the links is `.jm :where(a)`, so that a class set on a link keeps its colour.
- A key of the legend of a plot hides its series by a link to the address that names it (`hide`, `HidingScreenInterface`): the page draws what is left, never `public/jmonitor.js`, and the links of the modal keep it through `ScreenView::$query`. A table that folds shows itself whole the same way (`all`, `ExpandingScreenInterface`, `Fold`).
- A strip or a bar that tells its buckets on hover (`data-jm-curve-points`) centres the mark of a bucket on `rank × width / (buckets − 1)`: `public/jmonitor.js` places its tooltip there, so the first and the last overflow by half, into the padding of their box.
- What a screen compares with the time before the period (`ReaderInterface::before()`, `seenBefore()`) is `null` while nothing was stored that far back: the screen then shows neither the comparison nor its tag, never a zero.
- `public/jmonitor.js` has no test suite in the repository: a change to it is checked in a browser.

## Live stack

The engine that reads the server, PHP, Symfony, the web server, the databases and Redis on demand, behind a cache:

- Its code lives in `src/Stack/` and `config/stack.php`.
- Nothing collects outside a call to `StackReaderInterface`: no event listener or scheduled task. Only the CPU, the memory and the disk are also measured at each flush, by `ServerMeasure` (see Storage). Its only command, `jmonitor:stack:queues`, is only started by a read of the queues.
- The queues are only read by `StackReaderInterface::queues()`, never by the Overview screen nor by the modal of a component.
- A status page is read through `StatusPageFetcher`, a command run through `ProcessRunner`, never through the executor of the library.
- `ProcessRunner` gives a command the variables of the environment that neither `$_SERVER` nor `$_ENV` has, never the whole `getenv()`: Symfony Process drops them in debug mode under `php -S`, where the command would start without `PATH` nor `HOME`, and it alone gives `$_ENV` first and removes what a web request sets.
- The main collector of a component carries the name of the component.
- What a collector of the library returns is filtered before it is kept.
- Every collector declares a lifetime (`Lifetime`) and a cost class (`CostClass`). A collector that starts a process or calls a service outside the stack over the network is `CostClass::Slow`.
- Detection touches no server: it only says which components exist and builds their collectors.
- A shared value is the same for every instance of its component: its cache keys name the component, never the instance.
- `jmonitor.stack.cache` is not declared under `framework.cache.pools`, or its reads would be counted on the Cache screen.
- No test calls the network or `composer`: fake fetchers and process runners stand in for them, and the test kernel turns `stack.end_of_life`, `stack.symfony.flex`, `stack.symfony.advisories` and `stack.symfony.messenger` off unless a test sets `stack` itself. Its `auditReport` plays `composer audit`, packagist.org not answering.
- No PHPUnit test starts the console in a process: the test kernel plays the command counting the queues (`queuesOutput`) and the web servers with their status pages (`fakeWebServer`). Only the kernel of `TestKernel::fromEnvironment()`, used by the end-to-end runs, starts the real command.
- Its screens live in `src/Stack/Screen/`: `ComponentScreen` and `OverviewGlance` get the reader and the checks through a service locator, read by `StackScreenParts`, so that they are only built when the Overview screen or the modal of a component is displayed. `StackScreen` shows nothing: it only leads to the `ComponentScreen` of each component. `DashboardsScreen` leads to the same detail as a tab (`ComponentTab`), and asks `ComponentRegistry` through a locator whether the component is detected.
- The Overview screen reads the stack through `StackGlanceInterface` (`OverviewGlance`): with `ReadMode::Page` when the page or its cards (`cards=1`) are displayed, which starts no slow collector, and with `ReadMode::Fragment` when it is asked again, by its fragment or with `rest=1`. Behind the modal of a detail it is read with `ReadMode::Page`.
- The modal of an application screen reads nothing of the stack and builds no reader: at its address, only the Overview behind it reads the stack.
- Every check of `StackChecks` has a stable identifier, which the page shows and users put in `ignore_checks`, and a case at its threshold and just below in `StackChecksTest`.
- The percentages and byte sizes a check judges and a screen shows are formatted by `Figures`, so that both show the same value.
- `Ratios::percent()` and `Ratios::complement()` give no rate when the part exceeds its total, between two samples as since the start: a MariaDB from 11.4 on that just started counts more `Innodb_buffer_pool_reads` than `Innodb_buffer_pool_read_requests`.
- A rate since the server started is never judged on the uptime alone: its counters hold a volume of their own first, 100 requests per page of the buffer pool for its hit rate (a pool loaded again at startup counts up to a quarter of its pages as disk reads, without a request), 100 tables for the temporary tables on disk.
- The OPcache hit rate is only judged once OPcache has looked up 100 times the scripts it caches since it started (`StackChecks::judgesOpcacheHitRate()`), over the last two samples as since the start: every script is a miss the first time, and a restart of OPcache puts its counters back to zero.
- A block of `src/Dashboard/View/` names no type of `src/Stack/`.
- Where a Doctrine connection leads is read by `DoctrineConnections`, from its parameters, never by building the connection.
- A database collector queries through the `DbalLink` of its instance, which alone asks the container for the connection, and closes it at the end of the read when it opened it.
- A collector only read on the detail is `detailOnly`; a value shared by the connections of one server is `perServer`.
- A PHPUnit test only reaches the servers of `tests/compose.yaml`, and skips without its variable (`JMONITOR_TEST_MYSQL_URL`, `JMONITOR_TEST_PGSQL_URL`, `JMONITOR_TEST_REDIS_URL`), or a closed port of the machine (`127.0.0.1:1`) to play a server that is down.
- A failure keeps its kind (`FailureKind`): an unreachable server, a missing prerequisite or another error are kept and judged apart.
- A failure is kept with the connection it happened on, a value with its server. While a remote connection cannot be reached, none of its collectors runs but a shared one; when the collector that cannot reach it is only read for the detail, only the collectors of the detail are held.
- A connection that failed on a value of its server reads the server again itself, at the end of its pause and after a `Read again now`, and is healthy again only when its own read succeeds.
- A server that does not answer makes one connection wait per display: its failure is copied to the other connections of that server read in the same display.
- A request that PHP stops while it reads lifts its witnesses; the collector it was running fails, as a server that did not answer only when PHP stopped it for its time limit. Once the request is stopped, a cache operation that takes longer than a second leaves the cache alone.
- The time limit of the request is only raised by `SnapshotProvider`, around a remote collector, and put back at the end of the read.
- A Redis server is read through the `RedisLink` of its instance, which opens a connection of its own and only sends `INFO`.
- Of a Redis DSN, only the scheme, the host, the port and the socket come out (`RedisTarget`).
- No query text of a session is kept. A PostgreSQL slow query is only kept when it starts with a statement whose values are replaced, and its text goes through `SqlNormalizer`.
- The security advisories of the packages are read by one collector, `symfony.advisories`: `composer audit` first, packagist.org when Composer gives no report, whatever the reason; nothing tells ahead which one answers. Only packagist.org needs its advisories filtered by the installed version, and by the versions a branch stands for. A report of Composer that names a repository it could not reach is no report.
- `symfony.advisories` lasts an hour, not a day: a value kept a day is not read again by `Read again now`, which is what one does after an update of the packages.
- What an advisory carries comes from outside: its link is only kept when it starts with `https://`, its CVE and its severity when they have their form. Only the names of the packages installed for production go to packagist.org, never the root package nor a version.

## CHANGELOG

Record changes under `## [Unreleased]`, creating the section if absent: one short line per change, as the user sees it, without class names nor mechanism; the technical explanation goes in the commit message or the pull request.

Never write a version number or a date in `CHANGELOG.md`, even when the task names a target version. Only the `release` skill assigns one, by renaming `## [Unreleased]` to `## [X.Y.Z] - DATE`.

## Documentation

The public documentation is `README.md`, `docs/stack.md`, `docs/embedding.md` and `UPGRADE-3.0.md`. It is short on purpose: it says how to install the bundle, open its page and let it read the servers, and nothing more.

- Nothing exhaustive: no list of the screens, the checks, the thresholds, what is recorded or the known limits, and no page for them. What the page shows is read on the page, and `config:dump-reference jmonitor` lists the options, each with its `info()`.
- A new option goes to `README.md` only when most users would change it. A new server setting, what to install or grant before JMonitor can read it, goes to `docs/stack.md`.
- The refusal of the Symfony Flex recipe stays in a callout above the command, and in the prompt for AI agents, as long as the recipe is the one of 2.x.
- The documentation shows one image, the Overview in `README.md`, faded out at the bottom. No other screen is captured: a capture turns wrong at the first change of its screen.
- `docs/images/` is left out of the Composer archive (`.gitattributes`).
