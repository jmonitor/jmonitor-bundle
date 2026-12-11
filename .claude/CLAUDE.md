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

- What has to last from one session to the next is written in the repositories, never in the memory of Claude: work goes on from several machines. The rules about this code go here; the tracking of the JMonitor 2.0 work and its method go in the private application repository (`jmonitor/jmonitor`, checked out next to this one), under `docs/v2/`. Read `docs/v2/methode.md` there before working on `3.x`.
- PHP, Composer and the tests run in the `jmonitor-dev-app` image, never on the host: `docker run --rm --user "$(id -u):$(id -g)" -e HOME=/tmp -v "$PWD":/app -w /app --entrypoint php jmonitor-dev-app vendor/bin/phpunit tests/Twig`. Without `--user`, PHPUnit runs as root and the tests of file permissions fail. The image only has PHP 8.4: PHP 8.2 and 8.3 are covered by the CI.
- The test servers are those of `tests/compose.yaml` (MySQL on 33306, MariaDB on 33307, PostgreSQL on 35432, Redis on 36379, user `jmonitor`, password `jmonitor`), reached from the container with `--add-host host.docker.internal:host-gateway`. They hold one shared database: never two MySQL or PostgreSQL suites at once.
- MariaDB is read in place of MySQL, by the tests that read MySQL: `JMONITOR_TEST_MYSQL_URL` is pointed at it, by hand locally (`mysql://jmonitor:jmonitor@host.docker.internal:33307/jmonitor`) and in the two MariaDB jobs of the CI (10.11 and 12.3). `JMONITOR_TEST_MARIADB_VERSION` chooses the release of the local one (10.11 by default), recreated with `--force-recreate --renew-anon-volumes`. A test that names the product of the server asks the server (`SELECT VERSION()`), never the page it checks.
- Locally, only the tests a change touches run: `tests/Twig`, the folders of the classes changed, the functional tests of the screens changed. The CI of the pull request runs the whole suite on every combination. No file changes while a suite runs: it reads the templates and the stylesheets as they are.
- The CI also runs phpstan under DBAL 3 (PHP 8.2 with Symfony 6.4, PHP 8.3 with Symfony 7.4). An error that only shows there is reproduced in a throwaway copy (`git ls-files -z | tar -c --null -T - | tar -x -C <copy>`; `git archive` leaves out `tests/` and `phpstan.neon`) with `doctrine/dbal:^3.8`, Symfony Flex installed so that `SYMFONY_REQUIRE` applies.
- The CI is read job by job, in one call: `gh api repos/jmonitor/jmonitor-bundle/commits/<sha>/check-runs --jq '.check_runs[] | "\(.name)\t\(.status)\t\(.conclusion)"'`. `gh pr checks --watch | tail` returns 0 even when a job fails. The job without EasyAdmin and the end-to-end runs do not pin Symfony: a new minor version can turn them red alone, which the `Locking symfony/*` lines of two runs tell.
- Tests that fail without a defect on a loaded machine or under WSL2, whose clock jumps: `DbalLinkTest::testAQueryLongerThanTheTimeoutOnAConnectionTheLinkOpenedWaitsOnce`, the delays of `ProcessRunnerTest`, `Functional/StackScreenTest` and `MessagesQueuesTest` once the load exceeds the cores, `StackEngineTest::testDetectingRedisOpensNoConnection` and `testASecondReadThroughTheContainerReusesTheFirst`, the end-to-end check of the PHP card read again within a second. One is run again alone before looking for a cause.
- In a test, no `:has()` in a selector of the Crawler (css-selector only reads it from Symfony 8.1), and an attribute with a capital letter (`viewBox`) is read in the markup: the Crawler gives `null` under Symfony 6.4. A test never writes the version of an installed package: a copy gives `1.0.0+no-version-set`, the CI `dev-<sha>`.
- A test that displays the Overview, or the address of a detail, which renders the Overview behind its modal, reads the stack of the machine it runs on: it asserts nothing the machine decides (see Live stack).
- A wait of a functional test (`requestUntil()`) carries the final count the test checks, never the mere presence of a row.
- `symfony/polyfill-mbstring` does not provide `mb_strcut`, and the bundle does not require `ext-mbstring`: a new `mb_*` function is looked up in the polyfill first.
- `Report::$keyCount` does not count the `(other)` row, and a period may only have that row: a text that counts keys plans for it.
- What a page says of one fact in two places comes from one read: two reads a few milliseconds apart can disagree after a flush or a purge.
- `tests/Benchmark/*.php` is read neither by the suite nor by phpstan: a change of constructor is carried there by hand. `tests/Benchmark/overhead.php` measures the reads of each screen on the three databases, from the change that writes the screen; a budget of SQL queries does not see a read that is slow.
- A screen is looked at in a browser at 1280 and 400 px, on the standalone page and under EasyAdmin, whose content box is about 965 px wide at 1280 px (measured, never assumed): no text nor box wider than its parent (`scrollWidth` against `clientWidth`), keyboard focus kept across a refresh, forced colours. A contrast is measured on the painted pixels.
- In the stylesheet, a rule of one class on an `h1`, an `h2`, a `p`, or on an element that already carries a styled class, loses to `.jm h2` or to that other rule: it is written `.jm .class`. Under EasyAdmin, a `dt` turns bold and what follows a `<p>` gets the spacing of its prose: the weight goes on the class of the label, and no `<p>` sits beside a button or a form.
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
- A failed flush is logged through `FlushFailures`, whose count lives in a file of the buffer directory, a PHP-FPM process keeping nothing from one request to the next: once, then once per `REMINDER_SECONDS`, at once when the class of the exception changes, and a `notice` when a flush stores again; a purge alone proves nothing, it succeeds without the tables.
- `DbalStorage` runs a write again once, on a new connection, only when the server closed the one it ran on: a `ConnectionLost`, a connection DBAL closed, or a `SELECT 1` that fails as on a closed connection. Any other failure keeps the connection, which is the one of the application: an open unbuffered result makes every query fail on a connection that works, and closing an in-memory SQLite database empties it.
- A `beginTransaction()` that fails leaves the connection counting a transaction, under DBAL 3 and 4: `DbalStorage` rolls it back before it rethrows.

## EasyAdmin integration

The `jmonitor.easyadmin` option shows the screens under every EasyAdmin dashboard. EasyAdmin is only a development dependency (`require-dev` and `suggest`), so:

- Every class or service that names an EasyAdmin type lives in `src/EasyAdmin/` and `config/easyadmin.php`, and its template in `templates-easyadmin/` (registered as `@JmonitorEasyAdmin` by `EasyAdminTemplatesPass`, only when the option is on). Nothing elsewhere: `tests/EasyAdmin/IsolationTest.php` enforces it.
- A test that loads an EasyAdmin class, even through a container built with the option on, carries `#[Group('easyadmin')]`, and no test class extends or implements an EasyAdmin type. The CI runs the suite once without EasyAdmin, with `--exclude-group easyadmin`.
- `JmonitorController` is instantiated by EasyAdmin while the routes load: it only receives the `JmonitorPage` service and a service locator, and any new dependency goes through that locator, never into its constructor. The permission is checked by `Access` on the page, on its refresh and on the actions, at request time.
- Under EasyAdmin the page takes the header of EasyAdmin: `JmonitorController` asks for it (`JmonitorPage::page()` with `hostHeader`), `templates-easyadmin/page.html.twig` puts `Monitoring` in `content_title` and the actions (`PageContent::$actions`: period, actions of the screen, Live) in `page_actions`. Another back office keeps its actions in the page.

## Dashboard

The `/jmonitor` page, its screens and their blocks:

- The header lists no screen: the Overview leads to the other screens, by the button of a card and by the rows of `Components`. Only the screens of the stack have tabs, which a screen brings as its first block (`Page::tabs()`).
- A tab is underlined while it is current or hovered on the standalone page; under EasyAdmin it is an outlined pill, filled while it is current or hovered.
- A tab's icon is decorative and found by its name (`SubNavItem::$icon`, `_icon.html.twig`); a tab without a known icon shows without one.
- The header of the standalone page holds the brand and the toolbar on one row; under a host header it holds neither. The tabs of a screen show under that row (`data-jm-slot="subnav"`), a slot that takes no room while it is empty: `page.html.twig` renders them once, the refreshed part (`_screen.html.twig`) carries them in `<template data-jm-slot-content="subnav">`, and `public/jmonitor.js` refills the slot when they change, keeping the focus of a tab. A tab carries an `id` made of the screen it leads to (`jm-tab-<path>`).
- The tabs of the standalone page never wrap: they scroll sideways, the open one revealed, so that the header of a screen with tabs keeps one height, the one `scroll-margin-top` counts on. Under EasyAdmin the actions scroll sideways or shorten, and the tabs wrap.
- Every screen opens on its name: an `h1` (`jm-heading__title`), or, under a host header, an `h2` read but not shown (`jm-visually-hidden`). Its sentence (`heading()` and the period) only follows when the screen opens on a block that is not ready, a notice, nothing, or a Stack overview without the tile of a component. The head of a component that opens the screen (`Block::componentHead()`) is that name, in place of the title; no tile, status or other head is the title of a page. A screen that opens on the cards of the screens (`Block::digests()`) reads its name without showing it, an `h1.jm-visually-hidden` on the standalone page, and takes the width of the page (`jm-screen--wide`, set by the template).
- The Overview screen (`OverviewScreen`) is the default screen, the first available one, whatever the storage. It is addressed by the empty path, which stays the path of the page: the links of a page opened by `/jmonitor` stay on `/jmonitor`, its actions post to the id of the screen, and `/jmonitor/overview` answers the same page.
- A storage screen or a composed screen other than the default one is a detail (`PageRenderer::isDetail()`): it shows in the modal of the page (`dialog#jm-modal`, `_modal.html.twig`), over the default screen. At its address the server renders the default screen with the modal open, both built after one flush and from one `Display`, under the title of the detail and the toolbar of the page; its fragment is the modal alone. Another screen, of the stack or of a host, stays a page of its own, without the modal.
- The reads of one display go through one `DisplayReader` (`ScreenBuilder::display()`), which keeps each answer, at one instant (`Display::$now`): the page and the modal over it read the totals of the checks once. A read that throws is not kept, and nothing is read after a flush failed.
- The modal is made by `Modal::of()` from the page of its screen: the checks its tiles carry (`Tile::$check`), one card of totals per row of tiles, `Totals` or the title of its section, then the tallies of the sections, in a column beside the rest; a cause of the page, an empty state, the tables and the sections, reduced to their tables and their own blocks, keep their order. A section left with nothing only has its totals, and a modal with nothing to show says the sentence of its screen (`heading()`). A tally is a card of that column (`jm-mtally`): its tag in its head and, without a figure, its status or its reason in view.
- A line of `Checks` is written by its check (`CheckInterface::headline()`, through `ApplicationChecks::line()`), followed by its identifier. It is a link while the table its tile names is on the page, or else the first table when the tile only has a sort: to that table (`jm-<table>-wrap`), sorted by the sort of the tile; in a section, to the anchor of the section while it has a table. It carries an `id` made of its check (`jm-modal-check-<id>`).
- The dot of a modal takes the tone of the worst check it lists, else `ok`, its word told to a screen reader; its head names the screen in an `h2` (`jm-modal-title`) and says the period, which is only chosen on the page. In a modal, the title of a table, of a section and of a state is an `h3` (`in_modal`).
- A total that a check judges takes the tone of the tag of its tile, the word of that tag told to a screen reader; no total is a link. A card of totals draws the curve of its first tile that has one, or else the bar of the tile that is a share (`Tile::$share`).
- The modal has two widths: the wide one as soon as one of its tables is `wide` (`Table::$wide`). Its two columns are laid out by its own width, with a container query (`jm-modal`), the totals first while they are stacked; below 720 px it fills the window.
- A link that opens a modal or stays in it carries `data-jm-modal`, the address of the fragment: the button of a card, a sort header, a line of `Checks`, a tag that leads to a detail. `public/jmonitor.js` loads it into the modal and writes the `href` of the link in the address bar; without the script the link loads the page of that address, and the cross and the veil behind the modal (`jm-modal__veil`) are links to the page.
- While the modal is open, a refresh reads its fragment alone (`data-jm-fragment-url` of its frame), and the page once when it closes. Closing gives the focus back to the button of its card (`jm-digest-<id>-open`); a sort header of a modal carries an `id` (`jm-<table>-sort-<sort>`), so that the keyboard focus stays on it across a refresh.
- Under a host the modal sits in the `jm` box of the page, where its tokens are defined, and covers the window as a modal dialog, on the background of the host (`--jm-modal-bg`).
- The reading order of a screen is set by `ScreenBuilder` alone: the tag of the web server, cards or tiles, tables. A storage screen with nothing to show shows the empty state its view brings (`ScreenView::$emptyState`), unless that view brings tiles.
- A storage screen whose view is empty and brings tiles shows them alone, without table nor empty state; a cause of the page, no connection or a read that fails still shows in their place.
- A composed screen (`ComposedScreen`) is made of sections (`SectionInterface`, in `src/Dashboard/Section/`). It is available while one of its sections is; an unavailable section does not exist for the page.
- A section never replaces the page. A cause that touches the whole page is told once, above the sections: no connection, a failed flush, a read that throws and, as soon as one section is empty, recording off or an unusable buffer directory.
- A composed screen reads its raised checks before its sections, which receive them. A read that throws, the checks or a section, stops the next ones: a database that does not answer makes the page wait once.
- A section is one card: its title in the head, then its row of tiles, then each table, without a frame of its own. It brings nothing to the top of the page. Without data and without a cause of the page, it shows its title, its own blocks and its tiles, without a table.
- With a cause of the page, or with a view that brings neither tile nor table, a section shows its title and its own blocks.
- A section with nothing to show, neither tile, table nor block of its own, is not rendered. A composed screen left without a block keeps its visible title.
- A tally (`Tally`, `_tally.html.twig`) is a tile of several named figures, or of one word, under an optional tag. A figure without value shows `—` and tells its reason on hover and to a screen reader; a tag that carries a tone frames the tally and is followed by its definition for a screen reader.
- The own blocks of a section (`BlockSourceInterface`) are read even without storage; one that throws only breaks its section.
- One sort is chosen per page, named by its section (`sort=<section>.<column>`). The other sections keep their default sort, and an invalid sort chooses nothing.
- A composed screen and the Overview screen are `RecordedScreenInterface`: `PageRenderer` flushes the buffer before they read.
- Every variable a block template reads is set by the bundle, by `PageRenderer` or by the `include()` of the block (`block`, `page_title`, `host_header`, `in_modal`, and `section`, `null` outside a section), so that a Twig global of the host never stands in for one.
- A link of a block to a screen (a row of a card of the Overview, the button of a digest, a tag of a table) is only rendered when that screen is available (`screens`, set by `PageRenderer`); otherwise its text stays without the link.
- A tag can lead to a table (`Tag::$table`), on the screen of its path or else on the current page, where it is only a link while that table is on the page (`Page::showsTable()`); a link to a table of the current page keeps its period, its sort and its connection.
- Outside a section, a table is a card, headed by its title while it is `titled`; every table of an Application screen is.
- The anchor of a table (`jm-<id>-wrap`) is its panel while the panel shows its title, so that a link to it shows the title; otherwise, and in a section, it is its scrolling box. Both stop under the sticky header of the standalone page (`scroll-margin-top`), and keep a gutter of their own below 720 px, where the header scrolls with the page.
- A check of the application (`src/Dashboard/Check/`) is raised by one entry of one of its metrics in the period, or by its keys when it is judged key by key, and only through `ApplicationChecks`. Its texts live in its class, the same wherever it shows.
- A check judged key by key implements `KeyedCheckInterface`: its metrics are read key by key in the statement of the other totals, which stays one query.
- The threshold of the cache hit rate lives in `CacheHitRateCheck`, which the check, the tag and the hit rate of a pool, and the tile of the low pools with its label and its definition share.
- A check of the application has one screen: it gives its tone to the card of that screen on the Overview (`ApplicationChecks::tone()`) and is listed in its modal. Users, which shows the checks of Requests for the signed-in users, takes the tone of the worst one its own tiles carry (`Tile::worstTone()`).
- A badge (`NavBadge`) tells its critical checks and its warnings apart, one pill each, never their sum.
- Every badge (`jm-tag`, `jm-mark`, `jm-nav__badge`, `jm-method`, `jm-server__tag`) has one shape, that of an EasyAdmin badge, 20 px high, in a regular weight, whatever its tone, its place or its host: no rule of a tone or a context changes its size nor its weight.
- The Overview screen shows the tag of the web server that answered (`StackGlance::$node`), a cause once, one card per screen of the application (`Block::digests()`), then two columns of cards (`Cards`): `Components` in the main one, `Versions` and `Configuration` in the side one. A page with a cause has no card of a screen.
- The Overview screen reads the totals of the checks once, then asks each available screen of the application for its digest (`DigestSourceInterface::digest()`), in the order of the cards: Requests, Queries, Exceptions, HTTP calls, Users, Background, Cache. A digest reads the report the table of its screen reads, up to the cap of its family, and picks its lines in PHP; the report of the repeated queries is read once for the page (`DigestContext::repeats()`), only while that check is raised. The period is empty only when no check is raised and every digest is empty. A digest that throws, without a read of the storage having failed, is logged and left out; the other cards stand.
- A digest (`Digest`, `_digest.html.twig`) is the card of one screen, which exists while that screen is available, asked to itself (`isAvailable()`), and brings a figure. Its head holds its dot, in the tone of the worst of its own raised checks, else `ok`, its name and a button that opens its screen, only while that screen is one of the page (`screens`); its figures follow, in groups, then at most three lines (`Digest::MAX_LINES`).
- A figure of a digest (`DigestFigure`) is the tile of its screen that carries its label (`DigestFigure::ofTile()`), in the tone of the tag of that tile; at `0` or without value it is muted and draws no curve. It carries `data-jm-figure` and `data-jm-value`, which the tests and the end-to-end scripts wait on.
- A line of a digest is a name, then its worst tag or, without one, a value (`DigestLine::of()`); it is never a link. The rows that raise a check come first, the worst first, then the heaviest ones; Background only lists what failed, Cache the pools under its threshold.
- A composed screen builds its digest from its sections (`DigestPartInterface`): one group of figures per section that brings one, named by the title of its section for a screen reader (`Digest::$names`), and the lines of what failed, the most failures first.
- The cards of the screens are laid out by the room they have, never by a media query nor `:has()`: on thirds of their row (`--jm-grid-gap`), or in one column as soon as three of them do not fit in a row (container query `jm-digests`). The two columns under them share that gap, two thirds and one third. The button of a card carries an `id` made of its screen (`jm-digest-<id>-open`).
- A row of `Components` is an instance read or in error, as on the Stack overview; its dot is the tone of its worst critical or warning check, else the tone of its verdict; under its name, only `Reading…`, while no such check tones it and the instance has no reason of its own. The `Info` checks of the stack stay on their screen. The components not detected follow the rows, the same as on the Stack overview (`StackScreenParts::notDetected()`), each without link.
- A dot (`_dot.html.twig`) never tells its tone by colour alone: `ok` is a plain dot, `warn` a triangle with `!`, `bad` a disc with `!`, `unknown` a ring with `?`, `info` a ring with `i`, `off` an empty ring; the row starts with its word in hidden text (`Healthy`, `Warning`, `Critical`, `Unknown`, `Not detected`), and so does a message in the tone of a check. Every tone is given by `color`, so that in forced colours one rule draws every dot in the colour of the text.
- `Versions` reads the latest releases on GitHub (`Releases`) only while the Overview is displayed as a fragment, at most once a day per package, a failure kept an hour; a page reads the cache alone. A development, pre-release or unknown installed version gets no tag and is not looked up.
- The cache of the releases is `jmonitor.release.cache`, a child of `cache.app` that is not declared under `framework.cache.pools`, so that its reads are not counted on the Cache screen. No test reads GitHub: the test kernel puts `FakeReleaseSource` in its place.
- `Configuration` (`OverviewSettings`) reads the parameters of the container, its `Storage` row saying `none` when the page has no connection to store the metrics; its `Permission` row is the one of the host that shows the page, told by the `_controller` of the main request, and is absent under another back office.
- The two columns are laid out by their own width, with a container query, and stacked by default: a browser without them still reads them.
- A part of a split and a tag always carry their word: neither is told by colour alone.
- A tile of a problem carries its tag and its check (`Tile::$check`) while it is above `0`, with the sort and the table that list what raised it; a tile at `0` has neither.
- A tag of a table that is a link carries an `id` set by `table.html.twig` from its table, the key of its row and what it leads to, its screen and its table, never from its text, its value, its rank in its cell nor the rank of its row, so that the keyboard focus stays on it across a refresh. A tag that leads out of the page (`Tag::$href`) takes its address in place of a screen and a table, and sends no referrer. Only tags of one cell that lead to the same place are told apart by their rank among themselves.
- A tile at `0` or without value (`Tile::NO_VALUE`) is muted (`Tile::isMuted()`).
- The hidden name of a legend header and the room of the table of routes hold without `:has()`: `_legend.html.twig` and `table.html.twig` set the classes they need (`jm-legend-heading`, `jm-table--legend`).
- The figures of the tiles of Requests are read in the report its table reads, the `Other routes` row included, never in the totals of the checks.
- On Requests, a check shows in the modal, on its total and on the tag of its route; `queries.repeated` only as the `N+1` tag of a listed route, which leads to the table of repeated queries of Queries.
- The figures of the tiles of Queries are read in the reports its tables read: the totals of the report of the table of queries, the `Other queries` row included, and the report of the repeated queries; never in the totals of the checks.
- On Queries, a check shows in the modal, on its total and on the tag of its query. The report of the repeated queries (`RepeatedQueriesCheck::query()`) is read while that check is raised, for the `N+1` tags and its table.
- The figures of the tiles of Cache and of HTTP are read in the report their table reads, the `Other pools` or `Other hosts` row included, never in the totals of the checks.
- On Cache and on HTTP, a check shows in the modal, on its total and on the tag of its pool or host.
- The figures of the tiles of Exceptions are read in the report its table reads, the `Other exceptions` row included; the curve of `Exceptions` only shows above zero.
- Exceptions shows no check and no tag, and reads the places only while a class is listed.
- The figures of the tiles of Users are read in the report its table reads, the `Other users` row included; the total of the requests behind the share of `Requests` is read in the statement of the totals of the checks.
- On Users, a check of Requests shows in the modal, on its total and on the tag of a user; the `× 5xx` tag of a user leads to Exceptions, `slow` has no link.
- On Users, the line of the server errors leads to the table sorted by `problems` and the one of the slow requests to the table sorted by `slow`, a sort without a header: the database ranks `problems` by server errors alone, so beyond the limit a user who only made slow requests would not be listed under it.
- The figures of the tiles of a section of Background are read in the totals of the report its table reads, the `Other` row included, never in the totals of the checks.
- On Background, a check shows in the modal, on the `Failed` total of its section and on the `failed` tag of its row. The `failed` tag leads to Exceptions; `retried` has no link.
- The split of an average run (`Cell::averageSplit()`) names the larger of SQL and HTTP, and nothing without either; Requests, the messages and the commands share it.
- The `× 5xx` and `× 4xx` tags of a host are warnings (`warn`), like the `http.errors` check; only `no answer` is in the bad tone.
- The base rule of the links is `.jm :where(a)`, so that a class set on a link keeps its colour.
- `public/jmonitor.js` has no test suite in the repository: a change to it is checked in a browser.

## Live stack

The engine that reads the server, PHP, Symfony, the web server, the databases and Redis on demand, behind a cache:

- Its code lives in `src/Stack/` and `config/stack.php`.
- Nothing collects outside a call to `StackReaderInterface`: no event listener or scheduled task. Its only command, `jmonitor:stack:queues`, is only started by a read of the queues.
- The queues are only read by `StackReaderInterface::queues()`, never by the Stack overview nor by the Overview screen.
- `QueuesBlocks` renders the queues as one tally, whatever their state: counted under `now`, being counted, `Not counted` with its reason, or the last count under `stale`. It renders nothing when no transport is to count, and a count in progress always asks for the rest of the page.
- A status page is read through `StatusPageFetcher`, a command run through `ProcessRunner`, never through the executor of the library.
- The main collector of a component carries the name of the component.
- What a collector of the library returns is filtered before it is kept.
- Every collector declares a lifetime (`Lifetime`) and a cost class (`CostClass`). A collector that starts a process or calls a service outside the stack over the network is `CostClass::Slow`.
- Detection touches no server: it only says which components exist and builds their collectors.
- A shared value is the same for every instance of its component: its cache keys name the component, never the instance.
- `jmonitor.stack.cache` is not declared under `framework.cache.pools`, or its reads would be counted on the Cache screen.
- No test calls the network or `composer`: fake fetchers and process runners stand in for them, and the test kernel turns `stack.end_of_life`, `stack.symfony.flex`, `stack.symfony.advisories` and `stack.symfony.messenger` off unless a test sets `stack` itself. Its `auditReport` plays `composer audit`, packagist.org not answering.
- A test that displays the Overview screen never asserts on what the stack reads of the machine it runs on: it turns the stack off, fakes its collectors, or only asserts on what it is about.
- No PHPUnit test starts the console in a process: the test kernel plays the command counting the queues (`queuesOutput`) and the web servers with their status pages (`fakeWebServer`). Only the kernel of `TestKernel::fromEnvironment()`, used by the end-to-end runs, starts the real command.
- Its screens live in `src/Stack/Screen/`: `StackScreen`, `ComponentScreen` and `OverviewGlance` get the reader, the checks and the summary through a service locator, read by `StackScreenParts`, so that the reader and the checks are only built when a Stack screen or the Overview screen is displayed.
- The Overview screen reads the stack through `StackGlanceInterface` (`OverviewGlance`), always with `ReadMode::Page`, a refresh included: it never starts a slow collector.
- The modal of an application screen reads nothing of the stack and builds no reader: at its address, only the Overview behind it reads the stack.
- The summary (`StackSummary::remember()`) is written by `OverviewGlance` at each read, and by the Stack overview (`StackScreen::blocks()`) once nothing is reading, or when no summary exists. It keeps the verdict and the counts of each instance they read.
- The detail of a component (`ComponentScreen::blocks()`) replaces in the summary the instances it just read (`StackSummary::update()`); while it is still reading, it only worsens them. It adds neither a summary, a component nor an instance, and keeps the date of the read of the whole stack.
- On a detail, the tab of its component tells the worst of what the detail reads and of what the summary keeps of that component: a tab says the same on every screen.
- The tabs of a detail are those of the Stack overview, every component that has an instance (`StackState::$available`), told by the detection with the read of the detail; its own tab always shows. The summary only gives the badge of the other tabs: without a summary, they show without one.
- The Stack overview (`StackScreen::blocks()`) only renders its tabs, the causes of the page (a cache out of order, no component read, a stack that could not be read) and the grid of cards of the components (`Block::componentTiles()`), each of one width.
- A card of a component (`ComponentTile`) is made of the card of `CardBuilder` and of the critical and warning checks of its instance (`StackHealth::of()`); an `Info` check only shows there as the `Unknown` line of a card without figures. Its head holds its dot, its name and its version; its lines follow, then its figures, label and value on one row. It shows no badge and no word of its verdict: the word of its dot and of each line is only told to a screen reader.
- A card without figures always says why: the line of its `.failed` check, at `Unknown` when that check is `Info`, or else an `Unknown` line saying that the component could not be read. A card never read says `Reading…` once, without a figure.
- An instance that is read or in error (`StackScreenParts::tells()`) has its card; `N more…` does not count an instance that has a card.
- The dot of a card takes the tone of its first line, else of its verdict (`ComponentTile::tone()`), and its lines come in the order of `StackHealth::of()`, each in its tone; no tone frames a card.
- A linked card is one link to its detail, the whole card, and carries an `id` made of its identifier, URL-encoded (`jm-component-<id>`), never of its rank, so that the keyboard focus stays on it across a refresh.
- The headline of a failure and its cause are composed at the source (`Finding::failure()`): its sentence is the sum of both, never cut afterwards.
- The technical cause of a failure is never written in view on the Stack overview nor on the Overview screen: the Stack overview gives it on hover and to a screen reader. It is in view on the detail of the component.
- A component not detected is named with its reason apart (`AbsentComponent`): on the Stack overview the name is in view, the reason on hover and for a screen reader; on `Components` of the Overview both are in view.
- The `Answered by` line of a Stack screen is rendered hidden, with `data-jm-node` and `data-jm-node-changed` on the same element; `public/jmonitor.js` shows it when another web server answers a refresh, and `.jm-node[hidden]` keeps a host page from showing it.
- The detail of a component (`ComponentScreen::blocks()`) renders, in this order: its tabs, the notice of an unknown connection, its head, the selector of its instances, the notice of a cache out of order, the card of its checks, the notices of its own, its rows of cards (`DetailRow`), one row of boxes, then its tables. A cause of the page (a stack that could not be read, a component that is not part of the stack, an unknown connection) keeps the title of the screen and its notice.
- The head of a detail (`ComponentHead`) tells the name and the version of the card of `CardBuilder`, the address of the server when it is not the name (`CardBuilder::address()`), then its mentions (`CardBuilder::mentions()`): the age of an older main value and, once its renewal failed, when it is tried next. The head of a detail made of cards leaves the version to them, and the address to the row of the card of the version (`DetailCard::VERSION`) while it is shown. Under a host header, it only shows its mentions and `Reading…`, and takes no room without them (`jm-chead--bare`). It always carries `data-jm-component`, `data-jm-verdict`, `data-jm-read-at` and `data-jm-reading`.
- A card of `CardBuilder` that carries a reason keeps the version that a collector other than the failed one read: FrankenPHP, Apache, Nginx, MySQL and PostgreSQL, on the Stack overview, on `Components` of the Overview and in the head of the detail.
- The version of a component shows in the head of its detail, and not under a host header, or in a card of its detail made of cards (`BigValue`), on both hosts; never in a box. Neither its head nor a box shows the word of a verdict: the card of the checks says what is wrong.
- The card of the checks (`component_checks.html.twig`) has one line per check (`ComponentCheck`), every check of the instance, the `Info` ones included, in the order of `StackHealth::of()`: a dot of its tone, its severity told to a screen reader, its headline in its tone, its identifier, the age of the value judged, the technical cause of a failure and its explanation, all in view. The card folds as a whole, open by default; its head counts its checks by severity, and `public/jmonitor.js` keeps it folded or open for every detail, across a refresh and the next pages, in the storage of the browser.
- A section of a detail (`DetailInterface::sections()`) is a row of cards (`DetailRow`), a box of figures (`FigureBox`), a notice or a table. `ComponentScreen` renders the notices, then every box in one block, then the tables; in that block, `figure_boxes.html.twig` sets the boxes of names on a row of their own, after the others.
- A figure of a box (`Figure`) is a label over a value: what goes with it is read on hover, and by a screen reader when the value is missing. A figure a check judges carries the tag of its severity (`Sections::mark()`), and its box is framed by the worst tone of its figures, an `Info` tag framing nothing.
- A figure that is a share carries a bar: counted against a limit it shows `used / limit`, its percentage on hover (`Sections::counted()`); a memory, a load or the hit rate of OPcache and of APCu shows its percentage, what goes with it on hover (`Sections::percentage()`). Without a known limit it has no bar.
- A card of a detail (`DetailCard`) is made of zones (`DetailZone`), side by side once the card is wide enough and stacked otherwise, or of tabs (`DetailTab`); a zone or a tab holds gauges (`Gauge`), lists of figures (`FigureList`), a value (`BigValue`), names (`NameList`) or a note in place of values it could not show (`DetailNote`). A value is the content of its card, titled by it, or, `labelled`, a zone among others with its label under it and the tag of the check that judges it. A card of settings or of names is `bounded`: its body scrolls, reachable from the keyboard, and does not stretch its row.
- A gauge is green while the check that judges it lets it pass, in the tone of that check once it is raised, and blue when no check judges it: one silenced by `stack.ignore_checks` or left out in debug mode (`StackChecks::judges()`), or a value it cannot judge yet. What a check needs to judge a value, a volume or an interval, is a static method of its class (`MysqlChecks::judgesBufferPoolHitRate()`), shared by the check and the gauge. Under a judged gauge, a word says its tone.
- An address is cut to one line, whole on hover (`Figure::$cut`), so that its label never wraps.
- A value written in a badge (`Figure::$badge`) is a setting good or bad by itself; a value a check judges carries the tag of its severity instead.
- The identifiers of a card are made of its key (`jm-detail-<key>`, its body, its tabs and their panels), so that `public/jmonitor.js` keeps the tab shown and the scrolling of a bounded body across a refresh.
- A box without a figure nor a name is not rendered, and a table without a row is not built: what goes well is not told.
- A detail says `Reading…` once: in its head while the instance was never read, and then neither box nor table is rendered; otherwise in one box, the last of the row, while a collector other than the main one was never read; never with a cache out of order.
- A collector that failed renders nothing in its place: its check `<collector>.failed` tells it, with its cause, but for an end-of-life date, which raises none, and for a failure that came with its server, which the check of the server tells. The Flex recipes are the exception: their card says why under `Not checked` (`DetailNote`), and no check is raised. An instance without a value whose cause no check carries shows a notice with it.
- The boxes and the tables of a collector other than the main one that shows an older value of its own, not one that is old with its server, carry its age beside their title (`BoxAge`), in the warning tone and with the reason once its renewal failed; the age of the main value is told by the head.
- The end-to-end scripts find the head, a check card, a box and a figure of a detail by their stable attributes (`data-jm-component`, `data-jm-verdict`, `data-jm-read-at`, `data-jm-check`, `data-jm-severity`, `data-jm-figure`, `data-jm-value`) and by the name of the box (`aria-label`), not by a class.
- Every check of `StackChecks` has a stable identifier, which users put in `stack.ignore_checks` and `docs/stack.md` lists, and a case at its threshold and just below in `StackChecksTest`.
- The percentages and byte sizes a check judges and a screen shows are formatted by `Figures`, so that both show the same value.
- `Ratios::percent()` and `Ratios::complement()` give no rate when the part exceeds its total, between two samples as since the start: a MariaDB from 11.4 on that just started counts more `Innodb_buffer_pool_reads` than `Innodb_buffer_pool_read_requests`.
- A rate since the server started is never judged on the uptime alone: its counters hold a volume of their own first, 100 requests per page of the buffer pool for its hit rate (a pool loaded again at startup counts up to a quarter of its pages as disk reads, without a request), 100 tables for the temporary tables on disk.
- The OPcache hit rate is only judged once OPcache has looked up 100 times the scripts it caches since it started (`StackChecks::judgesOpcacheHitRate()`), over the last two samples as since the start: every script is a miss the first time, and a restart of OPcache puts its counters back to zero.
- A block of `src/Dashboard/View/` names no type of `src/Stack/`.
- A `Mark` always carries a word: a verdict or a severity is never told by colour alone.
- Where a Doctrine connection leads is read by `DoctrineConnections`, from its parameters, never by building the connection.
- A database collector queries through the `DbalLink` of its instance, which alone asks the container for the connection, and closes it at the end of the read when it opened it.
- A collector only read on the detail is `detailOnly`; a value shared by the connections of one server is `perServer`.
- A PHPUnit test only reaches the servers of `tests/compose.yaml`, and skips without its variable (`JMONITOR_TEST_MYSQL_URL`, `JMONITOR_TEST_PGSQL_URL`, `JMONITOR_TEST_REDIS_URL`), or a closed port of the machine (`127.0.0.1:1`) to play a server that is down.
- A failure keeps its kind (`FailureKind`): an unreachable server, a missing prerequisite or another error are kept and judged apart.
- A failure is kept with the connection it happened on, a value with its server. While a remote connection cannot be reached, none of its collectors runs but a shared one; when the collector that cannot reach it is only read for the detail, only the collectors of the detail are held.
- A component says itself whether it is grouped by server (`Component::groupsByServer()`); the server of an instance only says where it leads.
- A connection that failed on a value of its server reads the server again itself, at the end of its pause and after a `Read again now`, and is healthy again only when its own read succeeds.
- A server that does not answer makes one connection wait per display: its failure is copied to the other connections of that server read in the same display.
- A request that PHP stops while it reads lifts its witnesses; the collector it was running fails, as a server that did not answer only when PHP stopped it for its time limit. Once the request is stopped, a cache operation that takes longer than a second leaves the cache alone.
- The time limit of the request is only raised by `SnapshotProvider`, around a remote collector, and put back at the end of the read.
- A Redis server is read through the `RedisLink` of its instance, which opens a connection of its own and only sends `INFO`.
- Of a Redis DSN, only the scheme, the host, the port and the socket come out (`RedisTarget`).
- No query text of a session is kept. A PostgreSQL slow query is only kept when it starts with a statement whose values are replaced, and its text goes through `SqlNormalizer`.
- A PostgreSQL role without privilege is told by the sessions of other roles it cannot read (`hidden_sessions`).
- The security advisories of the packages are read by one collector, `symfony.advisories`: `composer audit` first, packagist.org when Composer gives no report, whatever the reason; nothing tells ahead which one answers. Only packagist.org needs its advisories filtered by the installed version, and by the versions a branch stands for. A report of Composer that names a repository it could not reach is no report.
- `symfony.advisories` lasts an hour, not a day: a value kept a day is not read again by `Read again now`, which is what one does after an update of the packages.
- The table of the advisories has one row per package, the most severe first: each advisory is a tag under its CVE, or else its identifier, with its severity when it is rated, its title on hover and for a screen reader, leading to its page. Its head counts the advisories in the tone of their check (`Table::$badge`).
- What an advisory carries comes from outside: its link is only kept when it starts with `https://`, its CVE and its severity when they have their form. Only the names of the packages installed for production go to packagist.org, never the root package nor a version.

## CHANGELOG

Record changes under `## [Unreleased]`, creating the section if absent: one short line per change, as the user sees it, without class names nor mechanism; the technical explanation goes in the commit message or the pull request.

Never write a version number or a date in `CHANGELOG.md`, even when the task names a target version. Only the `release` skill assigns one, by renaming `## [Unreleased]` to `## [X.Y.Z] - DATE`.

## Documentation

The public documentation is `README.md`, the pages of `docs/` and `UPGRADE-3.0.md`. Read them for context on how the bundle works or is configured, and keep them up to date whenever a change affects the end user (new option, changed behaviour, new check).

- `README.md` stays short: what the bundle is, its requirements, the installation, the access, what is recorded, the options but those of `stack`, the backward compatibility. A detail goes to its page of `docs/`.
- `docs/screens.md` holds the screens, the checks of the application and the queues; `docs/recording.md` what is recorded, the buffer, the tables and the logs; `docs/stack.md` what the stack reads, its options and the identifiers of its checks; `docs/stack-servers.md` what each server needs before it is read; `docs/limits.md` what is known not to work, one line each.
- The documentation says what a screen cannot say itself: what to install or grant, what is read and stored, what it costs, the thresholds, the identifiers, the limits. It does not describe the layout of a screen, and only quotes a label to say what the screen does not say about it.
- An option is written in the block of `README.md`, or of `docs/stack.md` under `stack`, with its default.
- `docs/images/` is left out of the Composer archive (`.gitattributes`).
