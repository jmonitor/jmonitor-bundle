#!/bin/sh
set -eu

cd "$(dirname "$0")"

PORT="${JMONITOR_E2E_PORT:-8090}"
export JMONITOR_E2E_PORT="$PORT"
export JMONITOR_FIXTURE_FEATURES=embed,easyadmin,queues,mysql,postgresql,redis
BASE="http://127.0.0.1:$PORT"
ADMIN=admin:test
COMPOSE="docker compose -p jmonitor-bundle-e2e-worker -f compose.yaml"
REDIS_CARD="redis.database:${JMONITOR_E2E_REDIS_PORT:-36380}"

cleanup() {
    $COMPOSE down --volumes --remove-orphans >/dev/null 2>&1
}
trap cleanup EXIT
trap 'exit 1' INT TERM

fail() {
    echo "FAIL: $1" >&2
    $COMPOSE logs --no-color >&2 || true
    exit 1
}

start() {
    counter=0
    JMONITOR_FLUSH_INTERVAL="$1" $COMPOSE up --detach --force-recreate --quiet-pull app
    ready=0
    for _ in $(seq 1 60); do
        if curl -sf -o /dev/null "$BASE/jmonitor/"; then
            ready=1
            break
        fi
        sleep 1
    done
    [ "$ready" = 1 ] || fail "the application did not answer on $BASE"
}

counter=0
hit() {
    headers="$(curl -s ${3:+-u "$3"} -D - -o /dev/null "$BASE$1")" || fail "GET $1 failed"
    if [ -n "${2:-}" ]; then
        status="$(printf '%s\n' "$headers" | sed -n '1s/^HTTP\/[0-9.]* \([0-9]*\).*/\1/p')"
        [ "$status" = "$2" ] || fail "GET $1 answered $status instead of $2"
    fi
    value="$(printf '%s\n' "$headers" | tr -d '\r' | sed -n 's/^[Xx]-[Ww]orker-[Rr]equests: //p')"
    [ -n "$value" ] || fail "GET $1 carried no X-Worker-Requests header: not served by the worker script"
    [ "$value" -gt "$counter" ] || fail "worker request counter did not increase on GET $1: $value after $counter"
    counter="$value"
}

expect_page() {
    found=0
    for _ in $(seq 1 30); do
        page="$(curl -sf ${4:+-u "$4"} "$BASE$1")" || fail "GET $1 did not return 2xx"
        if printf '%s\n' "$page" | grep -q "$2"; then
            found=1
            break
        fi
        sleep 1
    done
    [ "$found" = 1 ] || fail "$3 within 30 s"
}

captures_round() {
    for _ in 1 2 3; do
        hit /cached 200
    done
    hit /boom 500
    hit /boom 500
    expect_page /jmonitor/cache 'data-jm-pool="cache.app" data-jm-reads="3"' "round $1: the Cache screen did not list 3 reads of cache.app"
    [ "$(total_value "$(total "$page" totals Reads)")" = 3 ] || fail "round $1: the totals of the Cache screen do not count 3 reads"
    total_value "$(total "$page" totals 'Hit rate')" | grep -q ' %$' || fail "round $1: the totals of the Cache screen show no hit rate"
    [ -z "$(check_line "$page" cache.low_hit_rate)" ] || fail "round $1: the Cache screen raises a check without a low hit rate"
    expect_page /jmonitor/http 'id="jm-modal-title">HTTP<' "round $1: the HTTP screen did not open as a modal"
    [ "$(total_value "$(total "$page" totals Calls)")" = 0 ] || fail "round $1: the totals of the HTTP screen do not count 0 outgoing calls"
    [ -z "$(check_line "$page" 'http\.[a-z]*')" ] || fail "round $1: the HTTP screen raises a check without a call without answer or an error response"
    expect_page /jmonitor/exceptions 'data-jm-exception="RuntimeException" data-jm-count="2"' "round $1: the Exceptions screen did not list 2 RuntimeException"
    exceptions_total="$(total "$page" totals Exceptions)"
    [ "$(total_value "$exceptions_total")" = 2 ] || fail "round $1: the totals of the Exceptions screen do not count 2 exceptions: $exceptions_total"
    [ "$(total_value "$(total "$page" totals Classes)")" = 1 ] || fail "round $1: the totals of the Exceptions screen do not count 1 class"
    if modal_of "$page" | grep -q 'data-jm-check='; then
        fail "round $1: the Exceptions screen shows a line of check"
    fi
    [ -z "$(tags_of "$(modal_of "$page")")" ] || fail "round $1: the Exceptions screen carries a tag: $(tags_of "$(modal_of "$page")" | tr '\n' ' ')"
}

$COMPOSE build --quiet app

# The readiness check flushed, so no flush is due for an hour and the lines stay in the buffer files.
start 3600

sleep 5
for i in 1 2 3 4; do
    hit /hello/idle
    [ "$i" = 4 ] || sleep 3.5
done
hit /slow
hit /teapot
hit /alloc
hit /teapot
hit /n-plus-one
hit /n-plus-one

echo "worker request counter after the timing phase: $counter"
$COMPOSE exec -T app php /app/tests/E2E/frankenphp-worker/check.php || fail "timing, duration or memory assertion failed"

start 1

for _ in $(seq 1 30); do
    hit /hello/world
done
echo "worker request counter after the page phase: $counter"

listed=0
for _ in $(seq 1 30); do
    page="$(curl -sf "$BASE/jmonitor/requests")" || fail "GET /jmonitor/requests did not return 2xx"
    if printf '%s\n' "$page" | grep -Eq 'data-jm-route="GET app_hello"[^>]*data-jm-requests="30"'; then
        listed=1
        break
    fi
    sleep 1
done
[ "$listed" = 1 ] || fail 'the Requests screen did not list 30 requests for "GET app_hello" within 30 s'

css_path="$(printf '%s\n' "$page" | sed -n 's|.*href="\(/bundles/jmonitor/jmonitor\.css?v=[0-9a-f]*\)".*|\1|p' | head -n 1)"
[ -n "$css_path" ] || fail "the page links no /bundles/jmonitor/jmonitor.css?v=..."
css="$(curl -s -o /dev/null -w '%{http_code}' "$BASE$css_path")"
[ "$css" = 200 ] || fail "$css_path answered $css"

slow_entries() {
    $COMPOSE exec -T redis redis-cli --scan --pattern '*frankenphp.version*' || fail "the keys of the Redis server could not be listed"
}

flat() {
    printf '%s\n' "$1" | tr -s '\n ' '  '
}

modal_of() {
    flat "$1" | sed -n 's|.*\(<dialog [^>]*id="jm-modal".*\)|\1|p' | sed 's|</dialog>.*||'
}

totals_of() {
    modal_of "$1" | sed 's|<section class="jm-card jm-mtotals"|\n&|g' | grep "aria-labelledby=\"jm-modal-totals-$2\"" | sed 's|</section>.*||' || true
}

total() {
    totals_of "$1" "$2" | sed 's|<div class="jm-dlist__figure|\n&|g' | grep "data-jm-figure=\"$3\"" | sed 's|</div>.*||' || true
}

total_value() {
    printf '%s\n' "$1" | sed -n 's|.*data-jm-value="\([^"]*\)".*|\1|p'
}

word_of() {
    printf '%s\n' "$1" | sed -n 's|.*<span class="jm-visually-hidden"> *\([^<]*\)</span>.*|\1|p'
}

check_line() {
    modal_of "$1" | sed 's|<li class="jm-mchecks__line"|\n&|g' | grep "data-jm-check=\"$2\"" | sed 's|</li>.*||' || true
}

queues_of() {
    modal_of "$1" | sed 's|<section class="jm-card jm-mtally|\n&|g' | grep '^<section class="jm-card jm-mtally' | sed 's|</section>.*||' || true
}

titled() {
    flat "$1" | grep -q "<dialog [^>]*id=\"jm-modal\"[^>]* open>.*<h2 class=\"jm-modal__title\" id=\"jm-modal-title\">$2</h2>"
}

tags_of() {
    printf '%s\n' "$1" | grep -o 'class="jm-tag[^"]*"[^>]*>[^<]*<' | sed 's/.*>\(.*\)</\1/' || true
}

route_row() {
    flat "$1" | sed 's/<tr[ >]/\n&/g' | grep "data-jm-route=\"$2\"" || true
}

digest_of() {
    flat "$1" | sed -n "s|.*\(<section [^>]*aria-labelledby=\"jm-digest-$2\"\)|\1|p" | sed 's|</section>.*||'
}

figure_value() {
    printf '%s\n' "$1" | sed -n "s|.*data-jm-figure=\"$2\" data-jm-value=\"\([^\"]*\)\".*|\1|p"
}

card_of() {
    flat "$1" | sed -n "s|.*\(<section [^>]*aria-labelledby=\"jm-card-$2\"\)|\1|p" | sed 's|</section>.*||'
}

names_of() {
    printf '%s\n' "$1" | sed 's|<li |\n&|g' | grep -v 'jm-card__row--absent' | grep -o 'class="jm-card__name">[^<]*<' | sed 's/.*>\(.*\)</\1/' | sort | tr '\n' ' '
}

server_of() {
    flat "$1" | sed -n 's|.*title="Web server that answered">\(.*\)|\1|p' | sed 's|</span> *</div>.*||' | sed 's|.*</span>||'
}

release_calls() {
    $COMPOSE exec -T app sh -c 'cat /tmp/jmonitor-bundle-tests/*/release-calls 2>/dev/null' | grep -c . || true
}

released_packages() {
    $COMPOSE exec -T app php -r 'require "/app/vendor/autoload.php"; $n = 0; foreach (["jmonitor/jmonitor-bundle", "jmonitor/collector"] as $p) { $v = Composer\InstalledVersions::isInstalled($p) ? Composer\InstalledVersions::getPrettyVersion($p) : null; $n += $v !== null && preg_match("/^v?\d+\.\d+\.\d+$/", $v) === 1 ? 1 : 0; } echo $n;' || fail "the installed versions could not be read"
}

expect_overview() {
    case "$2" in
        /admin/*)
            flat "$1" | grep -q '<h1 class="title">[ ]*Monitoring[ ]*</h1>' || fail "$2 is not titled Monitoring in the header of EasyAdmin"
            flat "$1" | grep -q '<h2 class="jm-visually-hidden">Overview</h2>' || fail "$2 does not name the Overview for a screen reader"
            screens=/admin/jmonitor
            ;;
        *)
            flat "$1" | grep -q '<h1 class="jm-visually-hidden">Overview</h1>' || fail "$2 does not name the Overview for a screen reader"
            screens=/jmonitor
            ;;
    esac
    requests="$(digest_of "$1" requests)"
    [ "$(figure_value "$requests" Requests)" = 30 ] || fail "the Requests card of $2 does not count 30 requests: $requests"
    printf '%s\n' "$requests" | grep -q "<a [^>]*id=\"jm-digest-requests-open\" href=\"$screens/requests?period=1h\"" || fail "the Requests card of $2 does not open the Requests screen: $requests"
    for name in FrankenPHP PHP; do
        names_of "$(card_of "$1" components)" | grep -qw "$name" || fail "the Components card of $2 has no row for $name: $(names_of "$(card_of "$1" components)")"
    done
    [ -n "$(server_of "$1")" ] || fail "$2 does not name the web server that answered"
}

expect_total() {
    found=0
    for _ in $(seq 1 30); do
        page="$(curl -sf "$BASE$1")" || fail "GET $1 did not return 2xx"
        if [ "$(total_value "$(total "$page" totals "$2")")" = "$3" ]; then
            found=1
            break
        fi
        sleep 1
    done
    [ "$found" = 1 ] || fail "$4 within 30 s"
}

counted=0
for _ in $(seq 1 30); do
    page="$(curl -sf "$BASE/jmonitor/")" || fail "GET /jmonitor/ did not return 2xx"
    if [ "$(figure_value "$(digest_of "$page" requests)" Requests)" = 30 ]; then
        counted=1
        break
    fi
    sleep 1
done
[ "$counted" = 1 ] || fail 'the Overview did not count 30 requests on its Requests card within 30 s'
expect_overview "$page" /jmonitor/
if printf '%s\n' "$page" | grep -q 'class="jm-nav"'; then
    fail "the Overview still shows a menu in its header"
fi
hit /jmonitor/overview 200
admin="$(curl -s -u "$ADMIN" -w '\n%{http_code}' "$BASE/admin/jmonitor")" || fail "GET /admin/jmonitor failed"
status="$(printf '%s\n' "$admin" | tail -n 1)"
[ "$status" = 200 ] || fail "GET /admin/jmonitor answered $status instead of 200"
expect_overview "$admin" /admin/jmonitor
calls="$(release_calls)"
[ "$calls" = 0 ] || fail "the displays of the Overview asked the source of the releases $calls times"

for _ in 1 2 3 4 5; do
    hit /jmonitor/ 200
    hit /jmonitor/_fragment 200
done
[ -n "$($COMPOSE exec -T redis redis-cli --scan --pattern '*jmonitor.stack.result.*')" ] || fail "the Overview kept no value of the stack in the cache of the application"
started="$(slow_entries)"
[ -z "$started" ] || fail "ten displays of the Overview read the version of FrankenPHP, a process of the stack: $started"
released="$(released_packages)"
[ "$released" -ge 1 ] || fail "no installed package of JMonitor is a released version: the count of the releases looks at nothing"
calls="$(release_calls)"
[ "$calls" = "$released" ] || fail "five refreshes of the Overview asked the source of the releases $calls times instead of once for each of the $released released packages: the count of the pages looks at nothing"

cards_of() {
    printf '%s\n' "$1" | grep -o 'data-jm-component="[^"]*"' | sed 's/.*="\([a-z]*\).*/\1/' | sort | tr '\n' ' '
}

read_at() {
    printf '%s\n' "$1" | sed -n 's/.*data-jm-read-at="\([0-9]*\)".*/\1/p' | head -n 1
}

timed() {
    answer="$(curl -s ${2:+-u "$2"} -w '\n%{http_code} %{time_total}' "$BASE$1")" || fail "GET $1 failed"
    took="$(printf '%s\n' "$answer" | tail -n 1)"
    page="$(printf '%s\n' "$answer" | sed '$d')"
    [ "${took%% *}" = 200 ] || fail "GET $1 answered ${took%% *} instead of 200"
    took="${took#* }"
}

faster_than() {
    awk -v took="$took" -v limit="$1" 'BEGIN { exit !(took < limit) }'
}

mysql_sessions() {
    $COMPOSE exec -T -e MYSQL_PWD=root mysql mysql -uroot -N -B -e "SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE USER = 'jmonitor'" || fail "the sessions of the MySQL server could not be counted"
}

postgresql_sessions() {
    $COMPOSE exec -T postgres psql -U jmonitor -d jmonitor -tAc "SELECT COUNT(*) FROM pg_stat_activity WHERE usename = 'jmonitor' AND backend_type = 'client backend' AND pid <> pg_backend_pid()" || fail "the sessions of the PostgreSQL server could not be counted"
}

redis_clients() {
    $COMPOSE exec -T redis redis-cli CLIENT LIST | grep -v ' cmd=client|list ' || true
}

card() {
    printf '%s\n' "$1" | tr '\n' ' ' | sed 's/<[a-z][a-z0-9]* [^>]*data-jm-component="/\n&/g' | grep "data-jm-component=\"$2\"" | sed 's|</section>.*||'
}

in_view() {
    printf '%s\n' "$1" | sed -e 's/ title="[^"]*"//g' -e 's/<\([a-z0-9]*\) class="jm-visually-hidden">[^<]*<\/\1>//g'
}

titles_of() {
    flat "$1" | grep -o '<h1[^>]*>[^<]*<' | sed 's/<h1[^>]*>//;s/<$//'
}

detail_head() {
    flat "$1" | sed -n "s|.*\(<[a-z0-9]* [^>]*data-jm-component=\"$2\".*\)|\1|p" | sed -e 's|<[a-z0-9]* [^>]*data-jm-check=.*||' -e 's|<[a-z0-9]* [^>]*data-jm-figure=.*||'
}

box() {
    flat "$1" | sed 's|<[a-z0-9]* [^>]*aria-label="|\n&|g' | grep "^<[a-z0-9]* [^>]*aria-label=\"$2\"" || true
}

figure() {
    printf '%s\n' "$1" | sed -n "s|.*data-jm-figure=\"$2\" data-jm-value=\"\([^\"]*\)\".*|\1|p" | head -n 1
}

check_card() {
    flat "$1" | sed 's|<[a-z0-9]* [^>]*data-jm-check="|\n&|g' | grep "^<[a-z0-9]* [^>]*data-jm-check=\"$2\"" | sed 's|<[a-z0-9]* [^>]*data-jm-figure=.*||' || true
}

detail_of() {
    [ "$(titles_of "$1")" = "$3" ] || fail "the only first-level title of the $3 screen is not the name of the component: $(titles_of "$1")"
    head="$(detail_head "$1" "$2")"
    printf '%s\n' "$head" | grep -q "<h1[^>]*>$3<" || fail "the title of the $3 screen is not in the head of the component: $head"
    if printf '%s\n' "$1" | grep -Eq 'Worth a look|Nothing to flag'; then
        fail "the $3 screen shows a \"Worth a look\" block or \"Nothing to flag\""
    fi
    if printf '%s\n' "$1" | grep '>Healthy<' | grep -vq 'jm-dgauge__word'; then
        fail "the $3 screen shows the word Healthy elsewhere than under a gauge"
    fi
    verdict="$(printf '%s\n' "$head" | sed -n 's/.*data-jm-verdict="\([a-z]*\)".*/\1/p')"
    serious="$(printf '%s\n' "$1" | grep -Ec 'data-jm-check="[^"]*" data-jm-severity="(bad|warn)"' || true)"
    case "$verdict" in
        ok) [ "$serious" = 0 ] || fail "the $3 screen is healthy and shows $serious cards of a critical or warning check" ;;
        bad | warn) [ "$serious" -gt 0 ] || fail "the $3 screen is $verdict and shows no card of a critical or warning check" ;;
        unknown) ;;
        *) fail "the head of the $3 screen carries no verdict: $head" ;;
    esac
    for id in $(printf '%s\n' "$1" | grep -o 'data-jm-check="[^"]*"' | sed 's/.*="\(.*\)"/\1/'); do
        check_card "$1" "$id" | grep -q ">$id<" || fail "the card of $id on the $3 screen does not write its identifier: $(check_card "$1" "$id")"
    done
}

php_read_at() {
    page="$(curl -sf "$BASE/jmonitor/stack?rest=1")" || fail "GET /jmonitor/stack?rest=1 did not return 2xx"
    value="$(printf '%s\n' "$page" | sed -n 's/.*data-jm-component="php"[^>]*data-jm-read-at="\([0-9]*\)".*/\1/p' | head -n 1)"
    [ -n "$value" ] || fail "the PHP card of the Stack screen carries no data-jm-read-at"
    echo "$value"
}

hit /jmonitor/stack 200

complete=0
for _ in $(seq 1 30); do
    page="$(curl -sf "$BASE/jmonitor/stack?rest=1")" || fail "GET /jmonitor/stack?rest=1 did not return 2xx"
    if [ "$(cards_of "$page")" = 'frankenphp mysql php postgresql postgresql redis symfony system ' ] && ! printf '%s\n' "$page" | grep -q 'data-jm-reading'; then
        complete=1
        break
    fi
    sleep 1
done
[ "$complete" = 1 ] || fail "the Stack screen did not show the frankenphp, mysql, two postgresql, redis, system, php and symfony cards without data-jm-reading within 30 s: $(cards_of "$page")"
[ -n "$(slow_entries)" ] || fail "the cache holds no version of FrankenPHP once the Stack screen has read it: the check of the Overview looks at nothing"
if printf '%s\n' "$page" | grep -Eq 'Worth a look|Nothing to flag|jm-lead|jm-guide|How to read this screen'; then
    fail 'the Stack screen shows a "Worth a look" block, a sentence or a guide'
fi
[ "$(printf '%s\n' "$page" | grep -o '<h1[^>]*>[^<]*<' | sed 's/<h1[^>]*>//;s/<$//')" = Stack ] || fail 'the only first-level title of the Stack screen is not the name of the screen'
printf '%s\n' "$page" | grep -q '<button type="submit" class="jm-button">Read again now</button>' || fail 'the Stack screen has no "Read again now" button'
for component in system php symfony frankenphp mysql.main postgresql.pg_main postgresql.pg_reports "$REDIS_CARD"; do
    shown="$(card "$page" "$component")"
    [ "$(printf '%s\n' "$shown" | grep -c .)" = 1 ] || fail "the Stack screen does not show one $component card: $shown"
    printf '%s\n' "$shown" | grep -Eq 'data-jm-read-at="[0-9]+"' || fail "the $component card of the Stack screen does not say when it was read: $shown"
    if printf '%s\n' "$shown" | grep -q 'data-jm-verdict="ok"'; then
        if printf '%s\n' "$shown" | grep -q 'data-jm-check='; then
            fail "the $component card of the Stack screen is healthy and carries a line of check: $shown"
        fi
    else
        printf '%s\n' "$shown" | grep -q 'data-jm-check=' || fail "the $component card of the Stack screen is not healthy and carries no line of check: $shown"
    fi
done
mysql="$(card "$page" mysql.main)"
[ "$(printf '%s\n' "$page" | grep -c 'data-jm-component="mysql\.')" = 1 ] || fail "the two connections of one MySQL server do not share one card: $(cards_of "$page")"
printf '%s\n' "$mysql" | grep -Eq '>MySQL [0-9]+\.[0-9]+\.[0-9]+<' || fail "the MySQL card shows no version: $mysql"
if printf '%s\n' "$mysql" | grep -q 'data-jm-verdict="unknown"'; then
    fail "the MySQL card is unknown: $mysql"
fi
for connection in pg_main pg_reports; do
    postgresql="$(card "$page" "postgresql.$connection")"
    printf '%s\n' "$postgresql" | grep -Eq '>PostgreSQL [0-9]+\.[0-9]+<' || fail "the PostgreSQL card of $connection shows no version: $postgresql"
    if printf '%s\n' "$postgresql" | grep -q 'data-jm-verdict="unknown"'; then
        fail "the PostgreSQL card of $connection is unknown: $postgresql"
    fi
done
redis="$(card "$page" "$REDIS_CARD")"
printf '%s\n' "$redis" | grep -Eq '>Redis [0-9]+\.[0-9]+\.[0-9]+<' || fail "the Redis card shows no version: $redis"
if printf '%s\n' "$redis" | grep -q 'data-jm-verdict="unknown"'; then
    fail "the Redis card is unknown: $redis"
fi
frankenphp="$(card "$page" frankenphp)"
if printf '%s\n' "$frankenphp" | grep -q 'data-jm-verdict="unknown"'; then
    fail "the FrankenPHP card is unknown: $frankenphp"
fi
printf '%s\n' "$frankenphp" | grep -Eq '>[0-9]+\.[0-9]+\.[0-9]+<' || fail "the FrankenPHP card shows no version: $frankenphp"

first="$(php_read_at)"
sleep 1
second="$(php_read_at)"
[ "$first" = "$second" ] || fail "the PHP card was read again within a second: read at $first, then $second"
sleep 11
renewed="$(php_read_at)"
[ "$renewed" -gt "$second" ] || fail "the PHP card was still read at $second in the worker after 11 s"

sleep 1
status="$(curl -s -o /dev/null -w '%{http_code}' -H 'Sec-Fetch-Site: same-origin' --data 'action=refresh' "$BASE/jmonitor/_action/stack")"
[ "$status" = 303 ] || fail "POST /jmonitor/_action/stack answered $status instead of 303"
refreshed="$(php_read_at)"
[ "$refreshed" -gt "$renewed" ] || fail "the PHP card was still read at $renewed after a refresh"

hit /jmonitor/stack/php 200
hit /jmonitor/stack/frankenphp 200
detail="$(curl -sf "$BASE/jmonitor/stack/frankenphp")" || fail "GET /jmonitor/stack/frankenphp did not return 2xx"
detail_of "$detail" frankenphp FrankenPHP
printf '%s\n' "$head" | grep -Eq 'data-jm-read-at="[0-9]+"' || fail "the head of the FrankenPHP screen does not say when it was read: $head"
figure "$(box "$detail" Threads)" 'Busy request threads' | grep -Eq '^[0-9]+(\.[0-9])?[^0-9]+%$' || fail "the Threads card of the FrankenPHP screen has no gauge of its busy request threads: $(box "$detail" Threads)"
figure "$(box "$detail" Threads)" 'Total threads' | grep -Eq '^[0-9]+$' || fail "the Threads card of the FrankenPHP screen does not count its threads: $(box "$detail" Threads)"
figure "$(box "$detail" Workers)" Scripts | grep -Eq '^1$' || fail "the Workers card of the FrankenPHP screen does not count its worker script: $(box "$detail" Workers)"
flat "$detail" | grep -q 'id="jm-workers-title"[^>]*>Workers<' || fail "the FrankenPHP screen has no Workers table"
printf '%s\n' "$detail" | grep -q 'data-jm-worker="/app/tests/E2E/frankenphp-worker/worker.php"' || fail "the Workers table of the FrankenPHP screen has no row for the worker script"

admin="$(curl -s -u "$ADMIN" -w '\n%{http_code}' "$BASE/admin/jmonitor/stack")" || fail "GET /admin/jmonitor/stack failed"
status="$(printf '%s\n' "$admin" | tail -n 1)"
[ "$status" = 200 ] || fail "GET /admin/jmonitor/stack answered $status instead of 200"
[ "$(cards_of "$admin")" = 'frankenphp mysql php postgresql postgresql redis symfony system ' ] || fail "the Stack screen inside EasyAdmin shows the cards: $(cards_of "$admin")"

hit '/jmonitor/stack/mysql?connection=reports&rest=1' 200
detail="$(curl -sf "$BASE/jmonitor/stack/mysql?connection=reports&rest=1")" || fail "GET /jmonitor/stack/mysql?connection=reports&rest=1 did not return 2xx"
instances="$(printf '%s\n' "$detail" | tr '\n' ' ' | sed -n 's|.*\(<div class="jm-instances".*\)|\1|p' | sed 's|</div>.*||')"
printf '%s\n' "$instances" | grep -q 'href="/jmonitor/stack/mysql?connection=main"' || fail "the selector of the MySQL detail does not link to main: $instances"
printf '%s\n' "$instances" | grep -q 'href="/jmonitor/stack/mysql?connection=reports" aria-current="true"' || fail "the selector of the MySQL detail does not show reports as the current connection: $instances"
detail_of "$detail" mysql.reports 'MySQL · reports'
database="$(box "$detail" 'Database · jmonitor')"
for size in Data Indexes Total; do
    printf '%s\n' "$database" | grep -q "data-jm-figure=\"$size\" data-jm-value=" || fail "the Database card of the MySQL detail of reports has no $size figure: $database"
done
status="$(curl -s -o /dev/null -w '%{http_code}' -u "$ADMIN" "$BASE/admin/jmonitor/stack/mysql?connection=reports")"
[ "$status" = 200 ] || fail "GET /admin/jmonitor/stack/mysql?connection=reports answered $status instead of 200"

hit '/jmonitor/stack/postgresql?connection=pg_reports&rest=1' 200
detail="$(curl -sf "$BASE/jmonitor/stack/postgresql?connection=pg_reports&rest=1")" || fail "GET /jmonitor/stack/postgresql?connection=pg_reports&rest=1 did not return 2xx"
instances="$(printf '%s\n' "$detail" | tr '\n' ' ' | sed -n 's|.*\(<div class="jm-instances".*\)|\1|p' | sed 's|</div>.*||')"
printf '%s\n' "$instances" | grep -q 'href="/jmonitor/stack/postgresql?connection=pg_main"' || fail "the selector of the PostgreSQL detail does not link to pg_main: $instances"
printf '%s\n' "$instances" | grep -q 'href="/jmonitor/stack/postgresql?connection=pg_reports" aria-current="true"' || fail "the selector of the PostgreSQL detail does not show pg_reports as the current connection: $instances"
detail_of "$detail" postgresql.pg_reports 'PostgreSQL · pg_reports'
for card in 'Connections and activity' 'Cache and I/O' 'Sessions and locks' Tables Settings; do
    printf '%s\n' "$(box "$detail" "$card")" | grep -q 'data-jm-figure=' || fail "the PostgreSQL detail of pg_reports has no $card card with figures"
done
status="$(curl -s -o /dev/null -w '%{http_code}' -u "$ADMIN" "$BASE/admin/jmonitor/stack/postgresql?connection=pg_reports")"
[ "$status" = 200 ] || fail "GET /admin/jmonitor/stack/postgresql?connection=pg_reports answered $status instead of 200"

hit /jmonitor/stack/redis 200
detail="$(curl -sf "$BASE/jmonitor/stack/redis")" || fail "GET /jmonitor/stack/redis did not return 2xx"
detail_of "$detail" "$REDIS_CARD" "Redis · ${REDIS_CARD#redis.}"
for card in 'Redis information' Persistence Memory Performance; do
    printf '%s\n' "$(box "$detail" "$card")" | grep -q 'data-jm-figure=' || fail "the Redis detail has no $card card with figures"
done
figure "$(box "$detail" Memory)" db0 | grep -Eq '^[0-9,]+ keys?(, [0-9,]+ expiring)?$' || fail "the Memory card of the Redis detail does not count the keys of db0: $(box "$detail" Memory)"
status="$(curl -s -o /dev/null -w '%{http_code}' -u "$ADMIN" "$BASE/admin/jmonitor/stack/redis")"
[ "$status" = 200 ] || fail "GET /admin/jmonitor/stack/redis answered $status instead of 200"

sleep 10
sessions="$(mysql_sessions)"
[ "$sessions" = 0 ] || fail "the MySQL server still holds $sessions sessions of the application 10 s after the last display"
sessions="$(postgresql_sessions)"
[ "$sessions" = 0 ] || fail "the PostgreSQL server still holds $sessions sessions of the application 10 s after the last display"
clients="$(redis_clients)"
[ "$(printf '%s\n' "$clients" | grep -c ' cmd=')" = 1 ] || fail "the Redis server holds other connections than the one of the cache of the application 10 s after the last display: $clients"
if printf '%s\n' "$clients" | grep -q ' cmd=info '; then
    fail "the connection that read the Redis server is still open 10 s after the last display: $clients"
fi

$COMPOSE stop mysql >/dev/null 2>&1 || fail "the MySQL server could not be stopped"
timed '/jmonitor/stack?rest=1'
faster_than 3 || fail "the Stack screen took $took s with a stopped MySQL server"
echo "the Stack screen with a stopped MySQL server: $took s"
mysql="$(card "$page" mysql.main)"
before="$(read_at "$mysql")"
printf '%s\n' "$mysql" | grep -q 'data-jm-verdict="bad"' || fail "the MySQL card is not critical with a stopped server: $mysql"
printf '%s\n' "$mysql" | grep -q '>Critical<' || fail "the MySQL card does not say Critical with a stopped server: $mysql"
printf '%s\n' "$mysql" | grep -q 'data-jm-check="mysql.failed"' || fail "the MySQL card carries no line of its check with a stopped server: $mysql"
printf '%s\n' "$mysql" | grep -q '>MySQL cannot be reached<' || fail "the MySQL card does not say that MySQL cannot be reached: $mysql"
if in_view "$mysql" | grep -q 'SQLSTATE'; then
    fail "the MySQL card shows the error of the driver in view: $(in_view "$mysql")"
fi
[ "$(printf '%s\n' "$mysql" | grep -o 'SQLSTATE' | wc -l)" = 2 ] || fail "the MySQL card does not carry the error of the driver twice, on hover and for a screen reader: $mysql"
timed '/jmonitor/stack?rest=1'
faster_than 1 || fail "the display after a stopped MySQL server took $took s"
echo "the next display: $took s"
printf '%s\n' "$(card "$page" mysql.main)" | grep -q 'data-jm-verdict="bad"' || fail "the MySQL card is no longer critical on the next display"
timed '/jmonitor/stack/mysql?rest=1'
faster_than 1 || fail "the detail of MySQL took $took s with a stopped server"
detail_of "$page" mysql.main 'MySQL · main'
printf '%s\n' "$head" | grep -q 'data-jm-verdict="bad"' || fail "the head of the MySQL detail is not critical with a stopped server: $head"
printf '%s\n' "$head" | grep -Eq '>read [^<]* ago<' || fail "the head of the MySQL detail does not say how old its values are with a stopped server: $head"
failure="$(check_card "$page" mysql.failed)"
[ "$(printf '%s\n' "$failure" | grep -c .)" = 1 ] || fail "the MySQL detail does not show one card of mysql.failed with a stopped server"
printf '%s\n' "$failure" | grep -q 'data-jm-severity="bad"' || fail "the card of mysql.failed on the MySQL detail is not critical: $failure"
printf '%s\n' "$failure" | grep -Eq '>Critical ?<' || fail "the card of mysql.failed on the MySQL detail does not say Critical: $failure"
printf '%s\n' "$failure" | grep -q '>MySQL cannot be reached<' || fail "the card of mysql.failed on the MySQL detail does not say that MySQL cannot be reached: $failure"
in_view "$failure" | grep -q 'SQLSTATE' || fail "the card of mysql.failed on the MySQL detail does not show the error of the driver in view: $(in_view "$failure")"
figure "$(box "$page" 'Traffic and pressure')" 'Connection usage' | grep -Eq '^[0-9]+(\.[0-9])?[^0-9]+%$' || fail "the Traffic and pressure card of the MySQL detail does not keep the connections it last read with a stopped server: $(box "$page" 'Traffic and pressure')"
hit /teapot 418
expect_page /jmonitor/requests 'data-jm-route="GET app_teapot"[^>]*data-jm-requests="1"' 'the Requests screen did not list 1 "GET app_teapot" after the stopped MySQL server'
printf '%s\n' "$page" | grep -Eq 'data-jm-route="GET app_hello"[^>]*data-jm-requests="30"' || fail 'the Requests screen does not count 30 requests for "GET app_hello" after the stopped MySQL server'
if printf '%s\n' "$page" | grep -q 'data-jm-route="[A-Z]* [^"]*jmonitor'; then
    fail "the Requests screen lists a request to a JMonitor screen after the stopped MySQL server"
fi
[ "$(total_value "$(total "$page" totals Requests)")" = 31 ] || fail "the totals of the Requests screen do not count 31 requests after the stopped MySQL server"
for label in 'Server errors' 'Slow requests'; do
    problem="$(total "$page" totals "$label")"
    [ "$(total_value "$problem")" = 0 ] || fail "the $label total of the Requests screen does not show 0 without a server error or a slow request: $problem"
done
if modal_of "$page" | grep -q 'data-jm-check='; then
    fail "the Requests screen raises a check without a server error, a slow request or a repeated query"
fi

$COMPOSE up --detach --wait mysql >/dev/null 2>&1 || fail "the MySQL server could not be started again"
status="$(curl -s -o /dev/null -w '%{http_code}' -H 'Sec-Fetch-Site: same-origin' --data 'action=refresh' "$BASE/jmonitor/_action/stack")"
[ "$status" = 303 ] || fail "POST /jmonitor/_action/stack answered $status instead of 303"
readable=0
for _ in $(seq 1 30); do
    page="$(curl -sf "$BASE/jmonitor/stack?rest=1")" || fail "GET /jmonitor/stack?rest=1 did not return 2xx"
    mysql="$(card "$page" mysql.main)"
    after="$(read_at "$mysql")"
    if [ -n "$after" ] && [ "$after" -gt "$before" ] && ! printf '%s\n' "$mysql" | grep -Eq 'data-jm-verdict="(bad|unknown)"'; then
        readable=1
        break
    fi
    sleep 1
done
[ "$readable" = 1 ] || fail "the MySQL card was not read again within 30 s of a refresh, once the server was back: $mysql"
if printf '%s\n' "$mysql" | grep -q 'data-jm-check="mysql.failed"'; then
    fail "the MySQL card still carries the line of its failure once the server is back: $mysql"
fi

$COMPOSE stop postgres >/dev/null 2>&1 || fail "the PostgreSQL server could not be stopped"
sleep 11
timed '/jmonitor/stack?rest=1'
faster_than 3 || fail "the Stack screen took $took s with a stopped PostgreSQL server"
echo "the Stack screen with a stopped PostgreSQL server: $took s"
for connection in pg_main pg_reports; do
    postgresql="$(card "$page" "postgresql.$connection")"
    printf '%s\n' "$postgresql" | grep -q 'data-jm-verdict="bad"' || fail "the PostgreSQL card of $connection is not critical with a stopped server: $postgresql"
    printf '%s\n' "$postgresql" | grep -q '>Critical<' || fail "the PostgreSQL card of $connection does not say Critical with a stopped server: $postgresql"
done
[ "$(printf '%s\n' "$page" | grep -c 'PostgreSQL cannot be reached')" = 2 ] || fail "the Stack screen does not say twice that PostgreSQL cannot be reached"
before="$(read_at "$(card "$page" postgresql.pg_main)")"
timed '/jmonitor/stack?rest=1'
faster_than 1 || fail "the display after a stopped PostgreSQL server took $took s"
echo "the next display: $took s"
for connection in pg_main pg_reports; do
    printf '%s\n' "$(card "$page" "postgresql.$connection")" | grep -q 'data-jm-verdict="bad"' || fail "the PostgreSQL card of $connection is no longer critical on the next display"
done

$COMPOSE up --detach --wait postgres >/dev/null 2>&1 || fail "the PostgreSQL server could not be started again"
status="$(curl -s -o /dev/null -w '%{http_code}' -H 'Sec-Fetch-Site: same-origin' --data 'action=refresh' "$BASE/jmonitor/_action/stack")"
[ "$status" = 303 ] || fail "POST /jmonitor/_action/stack answered $status instead of 303"
readable=0
for _ in $(seq 1 30); do
    page="$(curl -sf "$BASE/jmonitor/stack?rest=1")" || fail "GET /jmonitor/stack?rest=1 did not return 2xx"
    readable=1
    for connection in pg_main pg_reports; do
        postgresql="$(card "$page" "postgresql.$connection")"
        after="$(read_at "$postgresql")"
        if [ -z "$after" ] || [ "$after" -le "$before" ] || printf '%s\n' "$postgresql" | grep -Eq 'data-jm-verdict="(bad|unknown)"'; then
            readable=0
        fi
    done
    [ "$readable" = 1 ] && break
    sleep 1
done
[ "$readable" = 1 ] || fail "the PostgreSQL cards were not read again within 30 s of a refresh, once the server was back: $postgresql"

# A paused server accepts the connection and never answers: opening it waits as long as the time limit of PHP.
$COMPOSE pause postgres >/dev/null 2>&1 || fail "the PostgreSQL server could not be paused"
sleep 11
timed '/jmonitor/stack?rest=1'
faster_than 40 || fail "the Stack screen took $took s with a frozen PostgreSQL server"
echo "the Stack screen with a frozen PostgreSQL server: $took s"
for connection in pg_main pg_reports; do
    postgresql="$(card "$page" "postgresql.$connection")"
    printf '%s\n' "$postgresql" | grep -q 'data-jm-verdict="bad"' || fail "the PostgreSQL card of $connection is not critical with a frozen server: $postgresql"
    printf '%s\n' "$postgresql" | grep -q '>Critical<' || fail "the PostgreSQL card of $connection does not say Critical with a frozen server: $postgresql"
done
before="$(read_at "$(card "$page" postgresql.pg_main)")"
timed '/jmonitor/stack?rest=1'
faster_than 1 || fail "the display after a frozen PostgreSQL server took $took s"
echo "the next display: $took s"
for connection in pg_main pg_reports; do
    printf '%s\n' "$(card "$page" "postgresql.$connection")" | grep -q 'data-jm-verdict="bad"' || fail "the PostgreSQL card of $connection is no longer critical on the next display"
done
if printf '%s\n' "$page" | grep -q 'data-jm-reading'; then
    fail "the Stack screen is still reading on the display after a frozen PostgreSQL server"
fi

$COMPOSE unpause postgres >/dev/null 2>&1 || fail "the PostgreSQL server could not be unpaused"
status="$(curl -s -o /dev/null -w '%{http_code}' -H 'Sec-Fetch-Site: same-origin' --data 'action=refresh' "$BASE/jmonitor/_action/stack")"
[ "$status" = 303 ] || fail "POST /jmonitor/_action/stack answered $status instead of 303"
readable=0
for _ in $(seq 1 30); do
    page="$(curl -sf "$BASE/jmonitor/stack?rest=1")" || fail "GET /jmonitor/stack?rest=1 did not return 2xx"
    readable=1
    for connection in pg_main pg_reports; do
        postgresql="$(card "$page" "postgresql.$connection")"
        after="$(read_at "$postgresql")"
        if [ -z "$after" ] || [ "$after" -le "$before" ] || printf '%s\n' "$postgresql" | grep -Eq 'data-jm-verdict="(bad|unknown)"'; then
            readable=0
        fi
    done
    [ "$readable" = 1 ] && break
    sleep 1
done
[ "$readable" = 1 ] || fail "the PostgreSQL cards were not read again within 30 s of a refresh, once the frozen server answered again: $postgresql"

hit /jmonitor/background 200
counted=0
for _ in $(seq 1 30); do
    page="$(curl -sf "$BASE/jmonitor/background?rest=1")" || fail "GET /jmonitor/background?rest=1 did not return 2xx"
    queues="$(queues_of "$page")"
    if printf '%s\n' "$queues" | grep -q 'data-jm-figure="counted" data-jm-value="3"'; then
        counted=1
        break
    fi
    sleep 1
done
[ "$counted" = 1 ] || fail 'the Queues card of the Background screen did not count 3 messages in the "counted" transport within 30 s'
printf '%s\n' "$queues" | grep -q 'data-jm-figure="hanging" data-jm-value=""[^>]*title="did not answer in time"' || fail "the \"hanging\" transport of the Queues card is not without a number for not answering in time: $queues"
sleep 10
processes="$($COMPOSE exec -T app sh -c 'for f in /proc/[0-9]*/cmdline; do tr "\000" " " < "$f" 2>/dev/null; echo; done')" || fail "the processes of the container could not be listed"
printf '%s\n' "$processes" | grep -q 'frankenphp' || fail "the process list of the container does not show FrankenPHP: $processes"
if printf '%s\n' "$processes" | grep -q 'bin/console'; then
    fail "a console process still runs 10 s after the queues were counted: $(printf '%s\n' "$processes" | grep 'bin/console')"
fi
sessions="$(mysql_sessions)"
[ "$sessions" = 0 ] || fail "the MySQL server still holds $sessions sessions of the application once it was read again"

sleep 2
hit /teapot 418
expect_page /jmonitor/requests 'data-jm-route="GET app_teapot"[^>]*data-jm-requests="2"' 'the Requests screen did not list 2 "GET app_teapot" after the Stack and Background screens'
printf '%s\n' "$page" | grep -Eq 'data-jm-route="GET app_hello"[^>]*data-jm-requests="30"' || fail 'the Requests screen does not count 30 requests for "GET app_hello" after the Stack and Background screens'
if printf '%s\n' "$page" | grep -q 'data-jm-route="[A-Z]* [^"]*jmonitor'; then
    fail "the Requests screen lists a request to a JMonitor screen"
fi
if printf '%s\n' "$page" | grep -q '(unmatched)'; then
    fail "the Requests screen lists a request that matched no route"
fi
$COMPOSE exec -T app php tests/Fixtures/App/bin/console app:work || fail "app:work failed"
expect_page /jmonitor/background 'data-jm-command="app:work"' 'the Background screen did not list app:work, run after the queues were counted'
if printf '%s\n' "$page" | grep -q 'jmonitor:stack:queues'; then
    fail "the Background screen lists jmonitor:stack:queues"
fi

for _ in 1 2 3; do
    hit /n-plus-one
done

repeated=0
for _ in $(seq 1 30); do
    page="$(curl -sf "$BASE/jmonitor/queries")" || fail "GET /jmonitor/queries did not return 2xx"
    if printf '%s\n' "$page" | grep -q 'data-jm-nplus1="GET app_n_plus_one"'; then
        repeated=1
        break
    fi
    sleep 1
done
[ "$repeated" = 1 ] || fail 'the Queries screen did not list the N+1 of "GET app_n_plus_one" within 30 s'
expect_total /jmonitor/queries Queries 40 'the totals of the Queries screen did not count 40 SQL queries'
titled "$page" Queries || fail "the Queries screen does not open as a modal titled by its name"
repeated_total="$(total "$page" totals 'Repeated queries')"
[ "$(total_value "$repeated_total")" = 1 ] || fail "the totals of the Queries screen do not count 1 repeated query: $repeated_total"
[ "$(word_of "$repeated_total")" = Warning ] || fail "the repeated queries of the Queries screen are not told as a Warning: $repeated_total"
repeated_line="$(check_line "$page" queries.repeated)"
printf '%s\n' "$repeated_line" | grep -q 'data-jm-severity="warn"' || fail "the Queries screen does not raise queries.repeated as a warning: $repeated_line"
printf '%s\n' "$repeated_line" | grep -q 'href="/jmonitor/queries?[^"]*#jm-nplus1-wrap"' || fail "the line of the repeated queries does not lead to their table: $repeated_line"
printf '%s\n' "$page" | grep -Eq 'data-jm-nplus1="GET app_n_plus_one"[^>]*data-jm-repeats-max="12"' || fail "the table of repeated queries does not name GET app_n_plus_one as the route that repeats a query 12 times"

# The first round runs in a worker that has already served the requests above, the second in a new one.
captures_round 1
expect_total /jmonitor/requests Requests 40 'the totals of the Requests screen did not count 40 requests'
titled "$page" Requests || fail "the Requests screen does not open as a modal titled by its name"
server_errors="$(total "$page" totals 'Server errors')"
[ "$(total_value "$server_errors")" = 2 ] || fail "the totals of the Requests screen do not count 2 server errors: $server_errors"
[ "$(word_of "$server_errors")" = Critical ] || fail "the server errors of the Requests screen are not told as Critical: $server_errors"
errors_line="$(check_line "$page" requests.server_errors)"
printf '%s\n' "$errors_line" | grep -q 'data-jm-severity="bad"' || fail "the Requests screen does not raise requests.server_errors as critical: $errors_line"
printf '%s\n' "$errors_line" | grep -q 'href="/jmonitor/requests?[^"]*sort=problems[^"]*#jm-routes-wrap"' || fail "the line of the server errors does not lead to the routes sorted by their problems: $errors_line"
boom="$(route_row "$page" 'GET app_boom')"
[ "$(tags_of "$boom")" = '2 × 5xx' ] || fail "the route GET app_boom of the Requests screen is not tagged 2 × 5xx: $boom"
printf '%s\n' "$boom" | grep -q '<a [^>]*href="/jmonitor/exceptions[?"][^>]*>2 × 5xx<' || fail "the 2 × 5xx tag of GET app_boom does not lead to the Exceptions screen: $boom"
n_plus_one="$(route_row "$page" 'GET app_n_plus_one')"
tags_of "$n_plus_one" | grep -qxF 'N+1' || fail "the route GET app_n_plus_one of the Requests screen is not tagged N+1: $n_plus_one"
printf '%s\n' "$n_plus_one" | grep -q '<a [^>]*href="/jmonitor/queries?[^"]*#jm-nplus1-wrap"[^>]*>N+1<' || fail "the N+1 tag of GET app_n_plus_one does not lead to the table of repeated queries of the Queries screen: $n_plus_one"
digest_of "$page" requests | grep -q 'jm-card__dot--bad' || fail "the Requests card behind the modal is not critical with a server error: $(digest_of "$page" requests)"
digest_of "$page" queries | grep -q 'jm-card__dot--warn' || fail "the Queries card behind the modal is not a warning with a repeated query: $(digest_of "$page" queries)"
admin="$(curl -s -u "$ADMIN" -w '\n%{http_code}' "$BASE/admin/jmonitor/requests")" || fail "GET /admin/jmonitor/requests failed"
status="$(printf '%s\n' "$admin" | tail -n 1)"
[ "$status" = 200 ] || fail "GET /admin/jmonitor/requests answered $status instead of 200"
[ "$(total_value "$(total "$admin" totals Requests)")" = 40 ] || fail "the totals of the Requests screen inside EasyAdmin do not count 40 requests"
[ "$(word_of "$(total "$admin" totals 'Server errors')")" = Critical ] || fail "the server errors of the Requests screen inside EasyAdmin are not told as Critical"

# The Redis server is also the one of cache.app, so of the cache of the Stack screen.
$COMPOSE stop redis >/dev/null 2>&1 || fail "the Redis server could not be stopped"
sleep 11
timed /jmonitor/stack
faster_than 3 || fail "the Stack screen took $took s with a stopped Redis server"
echo "the Stack screen with a stopped Redis server: $took s"
printf '%s\n' "$page" | grep -q 'The live stack needs a working cache' || fail "the Stack screen does not say that its cache is out of order with a stopped Redis server"
[ -n "$(card "$page" "$REDIS_CARD")" ] || fail "the Stack screen shows no Redis card with a stopped Redis server: $(cards_of "$page")"

$COMPOSE up --detach --wait redis >/dev/null 2>&1 || fail "the Redis server could not be started again"
# A phpredis connection that lost its server does not open again: cache.app comes back with a new worker.
start 1
readable=0
for _ in $(seq 1 30); do
    page="$(curl -sf "$BASE/jmonitor/stack?rest=1")" || fail "GET /jmonitor/stack?rest=1 did not return 2xx"
    redis="$(card "$page" "$REDIS_CARD")"
    if [ -n "$redis" ] && ! printf '%s\n' "$page" | grep -q 'The live stack needs a working cache' && ! printf '%s\n' "$redis" | grep -Eq 'data-jm-verdict="(bad|unknown)"|data-jm-reading'; then
        readable=1
        break
    fi
    sleep 1
done
[ "$readable" = 1 ] || fail "the Redis card was not read again within 30 s, once the server was back: $redis"

captures_round 2

$COMPOSE exec -T app php tests/Fixtures/App/bin/console app:work || fail "app:work failed"
expect_page /jmonitor/background 'data-jm-command="app:work" data-jm-runs="1"' 'the Background screen did not list 1 run of app:work'
hit '/dispatch?count=1' 200
expect_page /jmonitor/background 'data-jm-message="[^"]*\\Ping"[^>]*data-jm-sent="1"' 'the Background screen did not list 1 sent Ping message'
for expected in messages:Sent:1 messages:Handled:0 messages:Failed:0 commands:Runs:1 commands:Failed:0; do
    part="${expected%%:*}"
    label="${expected#*:}"
    label="${label%%:*}"
    shown="$(total "$page" "$part" "$label")"
    [ "$(total_value "$shown")" = "${expected##*:}" ] || fail "the $label total of the $part part of the Background screen does not show ${expected##*:}: $shown"
    [ -z "$(word_of "$shown")" ] || fail "the $label total of the $part part of the Background screen is told as a check without a failed message or command run: $shown"
done
titled "$page" Background || fail "the Background screen does not open as a modal titled by its name"
if modal_of "$page" | grep -Eq 'data-jm-check=|Nothing to flag|jm-lead__title'; then
    fail "the Background screen shows a sentence or a line of check"
fi
hit /admin/jmonitor/background 200 "$ADMIN"
expect_page /admin/jmonitor/background 'data-jm-message="[^"]*\\Ping"[^>]*data-jm-sent="1"' 'the Background screen inside EasyAdmin did not list 1 sent Ping message' "$ADMIN"
[ "$(total_value "$(total "$page" messages Sent)")" = 1 ] || fail "the totals of the Messages part inside EasyAdmin do not count 1 sent message"
[ "$(total_value "$(total "$page" commands Runs)")" = 1 ] || fail "the totals of the Commands part inside EasyAdmin do not count 1 run"
for path in /jmonitor/messages /jmonitor/cache-http /admin/jmonitor/messages; do
    hit "$path" 404 "$ADMIN"
done

hit /hello/host
expect_page /back-office/monitoring/requests 'data-jm-route="GET app_hello"' 'the embedded Requests screen did not list "GET app_hello"' "$ADMIN"

status="$(curl -s -o /dev/null -w '%{http_code}' -u "$ADMIN" -H "Origin: $BASE" --data 'action=ping' "$BASE/back-office/monitoring-action/probe")"
[ "$status" = 303 ] || fail "POST /back-office/monitoring-action/probe answered $status instead of 303"
expect_page /back-office/monitoring/probe 'data-jm-probe-runs="1"' 'the embedded Probe screen did not count 1 run' "$ADMIN"

for path in /back-office/monitoring/ /back-office/monitoring/requests /back-office/monitoring/queries /back-office/monitoring/cache /back-office/monitoring/http /back-office/monitoring/background /back-office/monitoring/probe /back-office/monitoring-fragment/ '/back-office/monitoring-fragment/requests?menu=3&period=1h' /back-office/monitoring-fragment/queries /back-office/monitoring-fragment/cache /back-office/monitoring-fragment/http /back-office/monitoring-fragment/background /back-office/monitoring-fragment/probe; do
    hit "$path" 200 "$ADMIN"
done
hit /teapot 418
expect_page /jmonitor/requests 'data-jm-route="GET app_teapot"' 'the Requests screen did not list "GET app_teapot", requested after the embedded pages'
if printf '%s\n' "$page" | grep -q 'back_office_'; then
    fail "the Requests screen lists a request to an embedded page"
fi

# Two workers, so that the probe of the status page is not left waiting for the worker that sends it.
export JMONITOR_E2E_WORKERS=2 JMONITOR_FIXTURE_FRANKENPHP_ENDPOINT=http://localhost/no-status-page
start 1
status="$(curl -s -o /dev/null -w '%{http_code}' "$BASE/jmonitor/stack")"
[ "$status" = 200 ] || fail "GET /jmonitor/stack answered $status instead of 200 with a status page that is an address of the application"
probed=0
for _ in $(seq 1 30); do
    page="$(curl -sf "$BASE/jmonitor/stack?rest=1")" || fail "GET /jmonitor/stack?rest=1 did not return 2xx"
    frankenphp="$(card "$page" frankenphp)"
    if [ -n "$frankenphp" ] && ! printf '%s\n' "$frankenphp" | grep -q 'data-jm-reading'; then
        probed=1
        break
    fi
    sleep 1
done
[ "$probed" = 1 ] || fail "the FrankenPHP card was still read 30 s after a status page that is an address of the application: $frankenphp"
printf '%s\n' "$frankenphp" | grep -q 'data-jm-verdict="unknown"' || fail "the FrankenPHP card is not unknown when its status page is an address of the application: $frankenphp"
printf '%s\n' "$frankenphp" | grep -q '>Unknown<' || fail "the FrankenPHP card does not say Unknown when its status page is an address of the application: $frankenphp"
printf '%s\n' "$frankenphp" | grep -q 'data-jm-check="frankenphp.failed"' || fail "the FrankenPHP card carries no line of its check when its status page is an address of the application: $frankenphp"
if in_view "$frankenphp" | grep -q 'answered HTTP 404'; then
    fail "the FrankenPHP card shows in view that the application answered HTTP 404: $(in_view "$frankenphp")"
fi
[ "$(printf '%s\n' "$frankenphp" | grep -o 'http://localhost/no-status-page answered HTTP 404' | wc -l)" = 2 ] || fail "the FrankenPHP card does not say twice, on hover and for a screen reader, that the application answered HTTP 404: $frankenphp"
status="$(curl -s -o /dev/null -w '%{http_code}' "$BASE/teapot")"
[ "$status" = 418 ] || fail "GET /teapot answered $status instead of 418"
expect_page /jmonitor/requests 'data-jm-route="GET app_teapot"' 'the Requests screen did not list "GET app_teapot" after the probe of an address of the application'
if printf '%s\n' "$page" | grep -q '(unmatched)'; then
    fail "the Requests screen lists the probe of an address of the application"
fi
if printf '%s\n' "$page" | grep -q 'data-jm-route="[A-Z]* [^"]*jmonitor'; then
    fail "the Requests screen lists a request to a JMonitor screen"
fi

echo "OK: worker mode records correct durations, memory, counts, SQL queries, cache reads, exceptions, a console command and a message; the Overview opens /jmonitor, also inside EasyAdmin, with its title without pill, the web server that answered, its count of requests and the components it runs on, ten displays of it start no slow read of the stack, its pages ask no release and its refreshes ask once; the Requests screen opens as a modal over the page, counts the period in its totals, raises nothing, then raises the server errors in its totals, also inside EasyAdmin, its card behind it critical, and tags the server errors and the repeated query on their routes, the repeated query leading to the table of repeated queries; the Queries screen counts the period and the repeated query in its totals, its line of check leading to their table; the Cache screen counts the reads and the hit rate of the cache in its totals, the HTTP screen no call, neither raising a check; the Exceptions screen counts the exceptions and their classes in its totals, without a check nor a tag; the Background screen counts the message sent and the run of the command in the totals of their parts, also inside EasyAdmin, none of them told as a check, without a sentence nor a line of check; it serves an embedded page and runs its action without recording them; it reads the Stack screen live with FrankenPHP as one card per component, without a sentence nor a list of checks, keeps it 10 s, refreshes it and shows it inside EasyAdmin; it reads one card for two connections of a MySQL server, one card per PostgreSQL connection, one card for a Redis server and their details, each titled by the head of its component with its cards, the Workers card and table of FrankenPHP and the keys of Redis in its Memory card, closes what it opened, says at once and once only, on its card, that a stopped MySQL or PostgreSQL server cannot be reached, with the error of the driver in view on the card of the check of its detail, above the figures it last read, and reads it again once it is back, waits once for a frozen PostgreSQL server, within the time limit, and keeps it critical, answers at once with a stopped Redis server that holds its cache, and reads it in a new worker once it is back; it counts the queues in the Queues card of the Background screen, a transport that hangs shown without a number with its reason, in a process that ends, without recording it; a status page that is an address of the application leaves the card unknown and the Requests screen untouched"
