#!/bin/sh
set -eu

cd "$(dirname "$0")"

PORT="${JMONITOR_E2E_PORT:-8090}"
export JMONITOR_E2E_PORT="$PORT"
export JMONITOR_FIXTURE_FEATURES=embed,easyadmin,queues,mysql,postgresql,redis
BASE="http://127.0.0.1:$PORT"
ADMIN=admin:test
COMPOSE="docker compose -p jmonitor-bundle-e2e-worker -f compose.yaml"
REDIS_CARD="redis.database:${JMONITOR_E2E_REDIS_PORT:-26380}"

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
    [ "$(dcard_value "$page" exceptions-totals Exceptions)" = 2 ] || fail "round $1: the Exceptions screen does not count 2 exceptions: $(dcard_of "$page" exceptions-totals)"
    [ "$(dcard_value "$page" exceptions-totals Classes)" = 1 ] || fail "round $1: the Exceptions screen does not count 1 class: $(dcard_of "$page" exceptions-totals)"
    [ "$(dcard_value "$page" exceptions-origin Requests)" = 2 ] || fail "round $1: the Exceptions screen does not count 2 exceptions thrown by requests: $(dcard_of "$page" exceptions-origin)"
    if modal_of "$page" | grep -q 'data-jm-check='; then
        fail "round $1: the Exceptions screen shows a line of check"
    fi
    [ -z "$(tags_of "$(modal_of "$page")")" ] || fail "round $1: the Exceptions screen carries a tag: $(tags_of "$(modal_of "$page")" | tr '\n' ' ')"
}

$COMPOSE build --quiet app

# The readiness check flushed, so no flush is due for five minutes and the lines stay in the buffer files.
start 300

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

dcard_of() {
    modal_of "$1" | sed 's|<section class="jm-card jm-dcard|\n&|g' | grep "^<section [^>]*id=\"jm-detail-$2\"" | sed 's|</section>.*||' || true
}

dcard_value() {
    figure_value "$(dcard_of "$1" "$2")" "$3"
}

heading_of() {
    modal_of "$1" | sed -n "s|.*\(<h3 class=\"jm-dheading\" id=\"jm-heading-$2\">\)|\1|p" | sed 's|</h3>.*||'
}

expect_dcard() {
    found=0
    for _ in $(seq 1 30); do
        page="$(curl -sf "$BASE$1")" || fail "GET $1 did not return 2xx"
        if [ "$(dcard_value "$page" "$2" "$3")" = "$4" ]; then
            found=1
            break
        fi
        sleep 1
    done
    [ "$found" = 1 ] || fail "$5 within 30 s"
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

components_of() {
    printf '%s\n' "$1" | grep -o 'data-jm-component="[^"]*"' | sed 's/.*="\([a-z]*\).*/\1/' | sort | tr '\n' ' '
}

server_of() {
    flat "$1" | sed -n 's|.*<span class="jm-srv__mention" data-jm-node="\([^"]*\)" title="Web server that answered">.*|\1|p'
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
            flat "$1" | grep -q '<h1 class="title">[ ]*Monitoring <span class="jm jm--easyadmin ea-not-prose" data-jm-theme="auto"><span class="jm-version" data-jm-slot="version">' || fail "$2 is not titled Monitoring in the header of EasyAdmin"
            flat "$1" | grep -q '<h2 class="jm-visually-hidden">Overview</h2>' || fail "$2 does not name the Overview for a screen reader"
            screens=/admin/jmonitor
            ;;
        *)
            flat "$1" | grep -q '<h1 class="jm-visually-hidden">Overview</h1>' || fail "$2 does not name the Overview for a screen reader"
            screens=/jmonitor
            ;;
    esac
    flat "$1" | grep -q '<div class="jm-digests" aria-busy="true" data-jm-awaited data-jm-curves="3" data-jm-far="[0-9]*"[^>]*>' || fail "$2 does not frame the cards it awaits"
    requests="$(digest_of "$3" requests)"
    [ "$(figure_value "$requests" Requests)" = 30 ] || fail "the Requests card that $2 awaits does not count 30 requests: $requests"
    printf '%s\n' "$requests" | grep -q "<a [^>]*id=\"jm-digest-requests-open\" href=\"$screens/requests?period=1h\"" || fail "the Requests card of $2 does not open the Requests screen: $requests"
    for component in frankenphp php; do
        components_of "$1" | grep -qw "$component" || fail "$2 has no pill for $component: $(components_of "$1")"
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
    cards="$(curl -sf "$BASE/jmonitor/_fragment?cards=1")" || fail "GET /jmonitor/_fragment?cards=1 did not return 2xx"
    if [ "$(figure_value "$(digest_of "$cards" requests)" Requests)" = 30 ]; then
        counted=1
        break
    fi
    sleep 1
done
[ "$counted" = 1 ] || fail 'the Overview did not count 30 requests on its Requests card within 30 s'
page="$(curl -sf "$BASE/jmonitor/")" || fail "GET /jmonitor/ did not return 2xx"
expect_overview "$page" /jmonitor/ "$cards"
if printf '%s\n' "$page" | grep -q 'class="jm-nav"'; then
    fail "the Overview still shows a menu in its header"
fi
hit /jmonitor/overview 200
admin="$(curl -s -u "$ADMIN" -w '\n%{http_code}' "$BASE/admin/jmonitor")" || fail "GET /admin/jmonitor failed"
status="$(printf '%s\n' "$admin" | tail -n 1)"
[ "$status" = 200 ] || fail "GET /admin/jmonitor answered $status instead of 200"
cards="$(curl -sf -u "$ADMIN" "$BASE/admin/jmonitor/_fragment?cards=1")" || fail "GET /admin/jmonitor/_fragment?cards=1 did not return 2xx"
expect_overview "$admin" /admin/jmonitor "$cards"
calls="$(release_calls)"
[ "$calls" = 0 ] || fail "the displays of the Overview asked the source of the releases $calls times"

for _ in 1 2 3 4 5; do
    hit /jmonitor/ 200
done
[ -n "$($COMPOSE exec -T redis redis-cli --scan --pattern '*jmonitor.stack.result.*')" ] || fail "the page kept no value of the stack in the cache of the application"
started="$(slow_entries)"
[ -z "$started" ] || fail "the first displays of the page read the version of FrankenPHP, a process of the stack: $started"
for _ in 1 2 3 4 5; do
    hit /jmonitor/_fragment 200
done
released="$(released_packages)"
[ "$released" -ge 1 ] || fail "no installed package of JMonitor is a released version: the count of the releases looks at nothing"
calls="$(release_calls)"
[ "$calls" = "$released" ] || fail "five refreshes of the page asked the source of the releases $calls times instead of once for each of the $released released packages: the count of the pages looks at nothing"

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

pill() {
    flat "$1" | sed 's|<[a-z]* class="jm-pill |\n&|g' | grep "^<[a-z]* class=\"jm-pill [^>]*data-jm-component=\"$2\"" | sed 's|</li>.*||' || true
}

server_card() {
    flat "$1" | sed -n 's|.*\(<section [^>]*aria-labelledby="jm-stack-server"\)|\1|p' | sed 's|</section>.*||'
}

modal() {
    timed "/jmonitor/_fragment/stack/$1"
    detail="$page"
}

refresh() {
    status="$(curl -s -o /dev/null -w '%{http_code}' -H 'Sec-Fetch-Site: same-origin' --data 'action=refresh' "$BASE/jmonitor/_action/stack/$1")"
    [ "$status" = 303 ] || fail "POST /jmonitor/_action/stack/$1 answered $status instead of 303"
}

in_view() {
    printf '%s\n' "$1" | sed -e 's/ title="[^"]*"//g' -e 's/<\([a-z0-9]*\) class="jm-visually-hidden">[^<]*<\/\1>//g'
}

detail_head() {
    flat "$1" | sed -n 's|.*\(<div class="jm-modal__head".*\)|\1|p' | sed 's|<div class="jm-modal__body.*||'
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
    head="$(detail_head "$1")"
    printf '%s\n' "$head" | grep -q "^<div class=\"jm-modal__head\" data-jm-component=\"$2\"" || fail "the head of the modal of $3 does not name its component $2: $head"
    printf '%s\n' "$head" | grep -q "<h2 class=\"jm-modal__title\" id=\"jm-modal-title\">$3</h2>" || fail "the modal of $3 is not titled by the name of the component: $head"
    printf '%s\n' "$head" | grep -q "<form class=\"jm-modal__action\" method=\"post\" action=\"/jmonitor/_action/stack/${2%%.*}\">.*>Read again now</button>" || fail "the head of the modal of $3 has no \"Read again now\" button: $head"
    if printf '%s\n' "$1" | grep -Eq 'Worth a look|Nothing to flag'; then
        fail "the modal of $3 shows a \"Worth a look\" block or \"Nothing to flag\""
    fi
    if printf '%s\n' "$1" | grep '>Healthy<' | grep -v 'jm-visually-hidden' | grep -Evq 'jm-dgauge__word|jm-dcard__word'; then
        fail "the modal of $3 shows the word Healthy elsewhere than under a gauge or in the head of its card"
    fi
    verdict="$(printf '%s\n' "$head" | sed -n 's/.*data-jm-verdict="\([a-z]*\)".*/\1/p')"
    serious="$(printf '%s\n' "$1" | grep -Ec 'data-jm-check="[^"]*" data-jm-severity="(bad|warn)"' || true)"
    case "$verdict" in
        ok) [ "$serious" = 0 ] || fail "the modal of $3 is healthy and shows $serious cards of a critical or warning check" ;;
        bad | warn) [ "$serious" -gt 0 ] || fail "the modal of $3 is $verdict and shows no card of a critical or warning check" ;;
        unknown) ;;
        *) fail "the head of the modal of $3 carries no verdict: $head" ;;
    esac
    for id in $(printf '%s\n' "$1" | grep -o 'data-jm-check="[^"]*"' | sed 's/.*="\(.*\)"/\1/'); do
        check_card "$1" "$id" | grep -q ">$id<" || fail "the card of $id in the modal of $3 does not write its identifier: $(check_card "$1" "$id")"
    done
}

php_read_at() {
    detail="$(curl -sf "$BASE/jmonitor/_fragment/stack/php")" || fail "GET /jmonitor/_fragment/stack/php did not return 2xx"
    value="$(detail_head "$detail" | sed -n 's/.*data-jm-component="php"[^>]*data-jm-read-at="\([0-9]*\)".*/\1/p')"
    [ -n "$value" ] || fail "the head of the modal of PHP carries no data-jm-read-at"
    echo "$value"
}

timed /jmonitor/stack
flat "$page" | grep -q '<h1 class="jm-visually-hidden">Overview</h1>' || fail "/jmonitor/stack is not the page"
if flat "$page" | grep -q '<dialog [^>]*id="jm-modal"[^>]* open>'; then
    fail "/jmonitor/stack opens a modal"
fi

complete=0
for _ in $(seq 1 30); do
    page="$(curl -sf "$BASE/jmonitor/?rest=1")" || fail "GET /jmonitor/?rest=1 did not return 2xx"
    if [ "$(components_of "$page")" = 'frankenphp mysql php postgresql redis symfony system ' ] && ! printf '%s\n' "$page" | grep -q 'data-jm-reading'; then
        complete=1
        break
    fi
    sleep 1
done
[ "$complete" = 1 ] || fail "the page did not show the card of the server and the pills of frankenphp, mysql, php, postgresql, redis and symfony without data-jm-reading within 30 s: $(components_of "$page")"
[ -n "$(slow_entries)" ] || fail "the cache holds no version of FrankenPHP once the page was asked again: the check of its first displays looks at nothing"
if printf '%s\n' "$page" | grep -Eq 'Worth a look|Nothing to flag|jm-lead|jm-guide|How to read this screen|Read again now|Not detected'; then
    fail 'the page shows a "Worth a look" block, a sentence, a guide, a "Read again now" button or a component not detected'
fi
server="$(server_card "$page")"
printf '%s\n' "$server" | grep -Eq 'data-jm-component="system" data-jm-verdict="(ok|warn|bad)" data-jm-read-at="[0-9]+"' || fail "the card of the server carries no verdict or does not say when it was read: $server"
printf '%s\n' "$server" | grep -q '<a [^>]*id="jm-component-system" href="/jmonitor/stack/system?period=1h" data-jm-modal="/jmonitor/_fragment/stack/system?period=1h"' || fail "the card of the server does not open its modal: $server"
for gauge in CPU Memory Disk; do
    printf '%s\n' "$server" | grep -Eq "data-jm-figure=\"$gauge\" data-jm-value=\"[0-9]+(\.[0-9])?[^0-9\"]+%\"" || fail "the card of the server has no $gauge figure in percent: $server"
done
for component in php symfony frankenphp mysql postgresql redis; do
    shown="$(pill "$page" "$component")"
    [ "$(printf '%s\n' "$shown" | grep -c .)" = 1 ] || fail "the page does not show one $component pill: $shown"
    printf '%s\n' "$shown" | grep -q "^<a class=\"jm-pill jm-pill--[a-z]*\" id=\"jm-component-$component\" href=\"/jmonitor/stack/$component?period=1h[^\"]*\" data-jm-modal=\"/jmonitor/_fragment/stack/$component?period=1h[^\"]*\"" || fail "the $component pill does not open its modal: $shown"
    printf '%s\n' "$shown" | grep -Eq 'data-jm-verdict="(ok|warn|bad)"' || fail "the $component pill is unknown or carries no verdict: $shown"
    printf '%s\n' "$shown" | grep -Eq '<span class="jm-pill__version">[0-9]+\.[0-9]+(\.[0-9]+)?</span>' || fail "the $component pill shows no version: $shown"
    if printf '%s\n' "$shown" | grep -q 'data-jm-verdict="ok"'; then
        if printf '%s\n' "$shown" | grep -q 'class="jm-pill__info"'; then
            printf '%s\n' "$shown" | grep -q ' title="[^"]' || fail "the $component pill has a blue dot and tells no check: $shown"
        elif printf '%s\n' "$shown" | grep -q ' title='; then
            fail "the $component pill is healthy and tells a check without a blue dot: $shown"
        fi
    else
        printf '%s\n' "$shown" | grep -q ' title="[^"]' || fail "the $component pill is not healthy and tells no check: $shown"
    fi
done

first="$(php_read_at)"
sleep 1
second="$(php_read_at)"
if [ "$first" != "$second" ]; then
    sleep 1
    third="$(php_read_at)"
    [ "$second" = "$third" ] || fail "PHP was read again within a second, twice in a row: read at $first, then $second, then $third"
fi
sleep 11
renewed="$(php_read_at)"
[ "$renewed" -gt "$second" ] || fail "PHP was still read at $second in the worker after 11 s"

status="$(curl -s -o /dev/null -w '%{http_code}' -H 'Sec-Fetch-Site: same-origin' --data 'action=refresh' "$BASE/jmonitor/_action/stack")"
[ "$status" = 404 ] || fail "POST /jmonitor/_action/stack answered $status instead of 404: the whole stack is not read again at once"
sleep 1
refresh php
refreshed="$(php_read_at)"
[ "$refreshed" -gt "$renewed" ] || fail "PHP was still read at $renewed after \"Read again now\""

hit /jmonitor/stack/php 200
timed /jmonitor/stack/frankenphp
titled "$page" FrankenPHP || fail "the address of FrankenPHP does not open its modal over the page"
[ "$(components_of "$page")" = 'frankenphp frankenphp mysql php postgresql redis symfony system ' ] || fail "the address of FrankenPHP does not show the page behind its modal: $(components_of "$page")"
modal frankenphp
detail_of "$detail" frankenphp FrankenPHP
printf '%s\n' "$head" | grep -Eq 'data-jm-read-at="[0-9]+"' || fail "the head of the modal of FrankenPHP does not say when it was read: $head"
figure "$(box "$detail" Threads)" 'Total threads' | grep -Eq '^[0-9]+$' || fail "the Threads card of the modal of FrankenPHP does not count its threads: $(box "$detail" Threads)"
figure "$(box "$detail" Threads)" Idle | grep -Eq '^[0-9]+$' || fail "the Threads card of the modal of FrankenPHP does not share its threads: $(box "$detail" Threads)"
workers="$(box "$detail" 'Workers · worker.php')"
[ -n "$workers" ] || fail "the modal of FrankenPHP has no card for the worker script"
printf '%s\n' "$workers" | grep -q 'title="/app/tests/E2E/frankenphp-worker/worker.php"' || fail "the card of the worker script does not say its path: $workers"
figure "$workers" 'Busy workers' | grep -Eq '^[0-9]+(\.[0-9])?[^0-9]+%$' || fail "the card of the worker script has no gauge of its busy workers: $workers"
figure "$workers" Ready | grep -Eq '^[0-9]+[^0-9]+/[^0-9]+[0-9]+$' || fail "the card of the worker script does not count its ready workers: $workers"
figure "$(box "$detail" Version)" Caddy | grep -Eq '^[0-9]+\.[0-9]+\.[0-9]+$' || fail "the Version card of the modal of FrankenPHP does not name its Caddy: $(box "$detail" Version)"
figure "$(box "$detail" 'FrankenPHP information')" Memory | grep -Eq '^[0-9.]+[^0-9]+B$' || fail "the modal of FrankenPHP does not say the memory of its process: $(box "$detail" 'FrankenPHP information')"

admin="$(curl -s -u "$ADMIN" -w '\n%{http_code}' "$BASE/admin/jmonitor/stack")" || fail "GET /admin/jmonitor/stack failed"
status="$(printf '%s\n' "$admin" | tail -n 1)"
[ "$status" = 200 ] || fail "GET /admin/jmonitor/stack answered $status instead of 200"
[ "$(components_of "$admin")" = 'frankenphp mysql php postgresql redis symfony system ' ] || fail "the page inside EasyAdmin shows the card of the server and the pills: $(components_of "$admin")"
pill "$admin" mysql | grep -q '^<a [^>]*href="/admin/jmonitor/stack/mysql?period=1h[^"]*" data-jm-modal="/admin/jmonitor/_fragment/stack/mysql?period=1h' || fail "the mysql pill inside EasyAdmin does not open its modal: $(pill "$admin" mysql)"

modal 'mysql?connection=reports'
instances="$(printf '%s\n' "$detail" | tr '\n' ' ' | sed -n 's|.*\(<div class="jm-instances".*\)|\1|p' | sed 's|</div>.*||')"
printf '%s\n' "$instances" | grep -q 'href="/jmonitor/stack/mysql?connection=main" data-jm-modal="/jmonitor/_fragment/stack/mysql?connection=main"' || fail "the selector of the modal of MySQL does not open main in the modal: $instances"
printf '%s\n' "$instances" | grep -q 'href="/jmonitor/stack/mysql?connection=reports" data-jm-modal="/jmonitor/_fragment/stack/mysql?connection=reports" aria-current="true"' || fail "the selector of the modal of MySQL does not show reports as the current connection: $instances"
detail_of "$detail" mysql.reports 'MySQL · reports'
flat "$head" | grep -q '<input type="hidden" name="connection" value="reports">' || fail "\"Read again now\" of the modal of reports does not name its connection: $head"
database="$(box "$detail" 'Database · jmonitor')"
for size in Size Data Indexes; do
    printf '%s\n' "$database" | grep -q "data-jm-figure=\"$size\" data-jm-value=" || fail "the Database card of the modal of MySQL of reports has no $size figure: $database"
done
admin="$(curl -s -u "$ADMIN" -w '\n%{http_code}' "$BASE/admin/jmonitor/stack/mysql?connection=reports")" || fail "GET /admin/jmonitor/stack/mysql?connection=reports failed"
status="$(printf '%s\n' "$admin" | tail -n 1)"
[ "$status" = 200 ] || fail "GET /admin/jmonitor/stack/mysql?connection=reports answered $status instead of 200"
titled "$admin" 'MySQL · reports' || fail "the address of the MySQL connection reports inside EasyAdmin does not open its modal over the page"

modal 'postgresql?connection=pg_reports'
instances="$(printf '%s\n' "$detail" | tr '\n' ' ' | sed -n 's|.*\(<div class="jm-instances".*\)|\1|p' | sed 's|</div>.*||')"
printf '%s\n' "$instances" | grep -q 'href="/jmonitor/stack/postgresql?connection=pg_main" data-jm-modal="/jmonitor/_fragment/stack/postgresql?connection=pg_main"' || fail "the selector of the modal of PostgreSQL does not open pg_main in the modal: $instances"
printf '%s\n' "$instances" | grep -q 'href="/jmonitor/stack/postgresql?connection=pg_reports" data-jm-modal="/jmonitor/_fragment/stack/postgresql?connection=pg_reports" aria-current="true"' || fail "the selector of the modal of PostgreSQL does not show pg_reports as the current connection: $instances"
detail_of "$detail" postgresql.pg_reports 'PostgreSQL · pg_reports'
for card in 'PostgreSQL information' 'Database · jmonitor' Connections Transactions 'Shared buffers' 'Tables · public' Config; do
    printf '%s\n' "$(box "$detail" "$card")" | grep -q 'data-jm-figure=' || fail "the modal of PostgreSQL of pg_reports has no $card card with figures"
done
admin="$(curl -s -u "$ADMIN" -w '\n%{http_code}' "$BASE/admin/jmonitor/stack/postgresql?connection=pg_reports")" || fail "GET /admin/jmonitor/stack/postgresql?connection=pg_reports failed"
status="$(printf '%s\n' "$admin" | tail -n 1)"
[ "$status" = 200 ] || fail "GET /admin/jmonitor/stack/postgresql?connection=pg_reports answered $status instead of 200"
titled "$admin" 'PostgreSQL · pg_reports' || fail "the address of the PostgreSQL connection pg_reports inside EasyAdmin does not open its modal over the page"

modal redis
detail_of "$detail" "$REDIS_CARD" "Redis · ${REDIS_CARD#redis.}"
for card in 'Redis information' Persistence Memory Connections Commands; do
    printf '%s\n' "$(box "$detail" "$card")" | grep -q 'data-jm-figure=' || fail "the modal of Redis has no $card card with figures"
done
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
timed '/jmonitor/?rest=1'
faster_than 3 || fail "the page took $took s with a stopped MySQL server"
echo "the page with a stopped MySQL server: $took s"
mysql="$(pill "$page" mysql)"
printf '%s\n' "$mysql" | grep -q 'data-jm-verdict="bad"' || fail "the MySQL pill is not critical with a stopped server: $mysql"
printf '%s\n' "$mysql" | grep -q '>Critical<' || fail "the MySQL pill does not say Critical with a stopped server: $mysql"
printf '%s\n' "$mysql" | grep -q ' title="MySQL cannot be reached">.*>MySQL cannot be reached<' || fail "the MySQL pill does not say that MySQL cannot be reached, on hover and for a screen reader: $mysql"
if printf '%s\n' "$page" | grep -q 'SQLSTATE'; then
    fail "the page shows the error of the driver of a stopped MySQL server"
fi
timed '/jmonitor/?rest=1'
faster_than 1 || fail "the display after a stopped MySQL server took $took s"
echo "the next display: $took s"
pill "$page" mysql | grep -q 'data-jm-verdict="bad"' || fail "the MySQL pill is no longer critical on the next display"
modal mysql
faster_than 1 || fail "the modal of MySQL took $took s with a stopped server"
detail_of "$detail" mysql.main 'MySQL · main'
before="$(read_at "$head")"
printf '%s\n' "$head" | grep -q 'data-jm-verdict="bad"' || fail "the head of the modal of MySQL is not critical with a stopped server: $head"
printf '%s\n' "$head" | grep -Eq '>read [^<]* ago<' || fail "the head of the modal of MySQL does not say how old its values are with a stopped server: $head"
failure="$(check_card "$detail" mysql.failed)"
[ "$(printf '%s\n' "$failure" | grep -c .)" = 1 ] || fail "the modal of MySQL does not show one card of mysql.failed with a stopped server"
printf '%s\n' "$failure" | grep -q 'data-jm-severity="bad"' || fail "the card of mysql.failed in the modal of MySQL is not critical: $failure"
printf '%s\n' "$failure" | grep -Eq '>Critical ?<' || fail "the card of mysql.failed in the modal of MySQL does not say Critical: $failure"
printf '%s\n' "$failure" | grep -q '>MySQL cannot be reached<' || fail "the card of mysql.failed in the modal of MySQL does not say that MySQL cannot be reached: $failure"
in_view "$failure" | grep -q 'SQLSTATE' || fail "the card of mysql.failed in the modal of MySQL does not show the error of the driver in view: $(in_view "$failure")"
figure "$(box "$detail" 'Connections')" 'Connection usage' | grep -Eq '^[0-9]+(\.[0-9])?[^0-9]+%$' || fail "the Connections card of the modal of MySQL does not keep the connections it last read with a stopped server: $(box "$detail" 'Connections')"
hit /teapot 418
expect_page /jmonitor/requests 'data-jm-route="GET app_teapot"[^>]*data-jm-requests="1"' 'the Requests screen did not list 1 "GET app_teapot" after the stopped MySQL server'
printf '%s\n' "$page" | grep -Eq 'data-jm-route="GET app_hello"[^>]*data-jm-requests="30"' || fail 'the Requests screen does not count 30 requests for "GET app_hello" after the stopped MySQL server'
if printf '%s\n' "$page" | grep -q 'data-jm-route="[A-Z]* [^"]*jmonitor'; then
    fail "the Requests screen lists a request to a JMonitor screen after the stopped MySQL server"
fi
[ "$(dcard_value "$page" requests-traffic Requests)" = 31 ] || fail "the Requests screen does not count 31 requests after the stopped MySQL server"
[ "$(dcard_value "$page" requests-responses 5xx)" = 0 ] || fail "the responses of the Requests screen do not show 0 server error: $(dcard_of "$page" requests-responses)"
[ "$(dcard_value "$page" requests-time 'Slow requests')" = 0 ] || fail "the response time of the Requests screen does not show 0 slow request: $(dcard_of "$page" requests-time)"
if modal_of "$page" | grep -q 'data-jm-check='; then
    fail "the Requests screen raises a check without a server error, a slow request or a repeated query"
fi

$COMPOSE up --detach --wait mysql >/dev/null 2>&1 || fail "the MySQL server could not be started again"
refresh mysql
readable=0
for _ in $(seq 1 30); do
    modal mysql
    head="$(detail_head "$detail")"
    after="$(read_at "$head")"
    page="$(curl -sf "$BASE/jmonitor/?rest=1")" || fail "GET /jmonitor/?rest=1 did not return 2xx"
    mysql="$(pill "$page" mysql)"
    if [ -n "$after" ] && [ "$after" -gt "$before" ] && ! printf '%s\n%s\n' "$head" "$mysql" | grep -Eq 'data-jm-verdict="(bad|unknown)"|data-jm-reading|Reading…'; then
        readable=1
        break
    fi
    sleep 1
done
[ "$readable" = 1 ] || fail "MySQL was not read again within 30 s of \"Read again now\", once the server was back: $head $mysql"
if printf '%s\n' "$detail" | grep -q 'data-jm-check="mysql.failed"'; then
    fail "the modal of MySQL still carries the card of its failure once the server is back: $(check_card "$detail" mysql.failed)"
fi
if printf '%s\n' "$mysql" | grep -q 'cannot be reached'; then
    fail "the MySQL pill still says that MySQL cannot be reached once the server is back: $mysql"
fi

$COMPOSE stop postgres >/dev/null 2>&1 || fail "the PostgreSQL server could not be stopped"
sleep 11
timed '/jmonitor/?rest=1'
faster_than 3 || fail "the page took $took s with a stopped PostgreSQL server"
echo "the page with a stopped PostgreSQL server: $took s"
postgresql="$(pill "$page" postgresql)"
printf '%s\n' "$postgresql" | grep -q 'data-jm-verdict="bad"' || fail "the PostgreSQL pill is not critical with a stopped server: $postgresql"
printf '%s\n' "$postgresql" | grep -q '>Critical<' || fail "the PostgreSQL pill does not say Critical with a stopped server: $postgresql"
printf '%s\n' "$postgresql" | grep -q ' title="PostgreSQL cannot be reached">.*>PostgreSQL cannot be reached<' || fail "the PostgreSQL pill does not say that PostgreSQL cannot be reached, on hover and for a screen reader: $postgresql"
timed '/jmonitor/?rest=1'
faster_than 1 || fail "the display after a stopped PostgreSQL server took $took s"
echo "the next display: $took s"
pill "$page" postgresql | grep -q 'data-jm-verdict="bad"' || fail "the PostgreSQL pill is no longer critical on the next display"
for connection in pg_main pg_reports; do
    modal "postgresql?connection=$connection"
    faster_than 1 || fail "the modal of PostgreSQL of $connection took $took s with a stopped server"
    detail_of "$detail" "postgresql.$connection" "PostgreSQL · $connection"
    printf '%s\n' "$head" | grep -q 'data-jm-verdict="bad"' || fail "the head of the modal of PostgreSQL of $connection is not critical with a stopped server: $head"
    check_card "$detail" postgresql.failed | grep -q '>PostgreSQL cannot be reached<' || fail "the modal of PostgreSQL of $connection does not say that PostgreSQL cannot be reached: $(check_card "$detail" postgresql.failed)"
done

$COMPOSE up --detach --wait postgres >/dev/null 2>&1 || fail "the PostgreSQL server could not be started again"
before="$(date +%s)"
refresh postgresql
readable=0
for _ in $(seq 1 30); do
    readable=1
    for connection in pg_main pg_reports; do
        modal "postgresql?connection=$connection"
        postgresql="$(detail_head "$detail")"
        after="$(read_at "$postgresql")"
        if [ -z "$after" ] || [ "$after" -lt "$before" ] || printf '%s\n' "$postgresql" | grep -Eq 'data-jm-verdict="(bad|unknown)"'; then
            readable=0
        fi
    done
    [ "$readable" = 1 ] && break
    sleep 1
done
[ "$readable" = 1 ] || fail "the PostgreSQL connections were not read again within 30 s of \"Read again now\", once the server was back: $postgresql"
page="$(curl -sf "$BASE/jmonitor/?rest=1")" || fail "GET /jmonitor/?rest=1 did not return 2xx"
if pill "$page" postgresql | grep -Eq 'data-jm-verdict="(bad|unknown)"'; then
    fail "the PostgreSQL pill is still critical once the server is back: $(pill "$page" postgresql)"
fi

# A paused server accepts the connection and never answers: opening it waits as long as the time limit of PHP.
$COMPOSE pause postgres >/dev/null 2>&1 || fail "the PostgreSQL server could not be paused"
sleep 11
timed '/jmonitor/?rest=1'
faster_than 40 || fail "the page took $took s with a frozen PostgreSQL server"
echo "the page with a frozen PostgreSQL server: $took s"
postgresql="$(pill "$page" postgresql)"
printf '%s\n' "$postgresql" | grep -q 'data-jm-verdict="bad"' || fail "the PostgreSQL pill is not critical with a frozen server: $postgresql"
printf '%s\n' "$postgresql" | grep -q '>Critical<' || fail "the PostgreSQL pill does not say Critical with a frozen server: $postgresql"
timed '/jmonitor/?rest=1'
faster_than 1 || fail "the display after a frozen PostgreSQL server took $took s"
echo "the next display: $took s"
pill "$page" postgresql | grep -q 'data-jm-verdict="bad"' || fail "the PostgreSQL pill is no longer critical on the next display"
if printf '%s\n' "$page" | grep -q 'data-jm-reading'; then
    fail "the page is still reading on the display after a frozen PostgreSQL server"
fi
for connection in pg_main pg_reports; do
    modal "postgresql?connection=$connection"
    faster_than 1 || fail "the modal of PostgreSQL of $connection took $took s after a frozen server"
    detail_head "$detail" | grep -q 'data-jm-verdict="bad"' || fail "the head of the modal of PostgreSQL of $connection is not critical with a frozen server: $(detail_head "$detail")"
done

$COMPOSE unpause postgres >/dev/null 2>&1 || fail "the PostgreSQL server could not be unpaused"
before="$(date +%s)"
refresh postgresql
readable=0
for _ in $(seq 1 30); do
    readable=1
    for connection in pg_main pg_reports; do
        modal "postgresql?connection=$connection"
        postgresql="$(detail_head "$detail")"
        after="$(read_at "$postgresql")"
        if [ -z "$after" ] || [ "$after" -lt "$before" ] || printf '%s\n' "$postgresql" | grep -Eq 'data-jm-verdict="(bad|unknown)"'; then
            readable=0
        fi
    done
    [ "$readable" = 1 ] && break
    sleep 1
done
[ "$readable" = 1 ] || fail "the PostgreSQL connections were not read again within 30 s of \"Read again now\", once the frozen server answered again: $postgresql"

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
expect_page /jmonitor/requests 'data-jm-route="GET app_teapot"[^>]*data-jm-requests="2"' 'the Requests screen did not list 2 "GET app_teapot" after the stack and the Background screen'
printf '%s\n' "$page" | grep -Eq 'data-jm-route="GET app_hello"[^>]*data-jm-requests="30"' || fail 'the Requests screen does not count 30 requests for "GET app_hello" after the stack and the Background screen'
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
expect_dcard /jmonitor/queries queries-activity Queries 40 'the Queries screen did not count 40 SQL queries'
titled "$page" Queries || fail "the Queries screen does not open as a modal titled by its name"
[ "$(dcard_value "$page" queries-activity SELECT)" -ge 36 ] || fail "the Queries screen does not count the 36 SELECT of the repeated query: $(dcard_of "$page" queries-activity)"
[ "$(dcard_value "$page" queries-repeats 'repeated query')" = 1 ] || fail "the Queries screen does not count 1 repeated query: $(dcard_of "$page" queries-repeats)"
heading_of "$page" queries-repeats | grep -q '<span class="jm-tag jm-tag--warn">Warning</span>' || fail "the repeated queries of the Queries screen are not told as a Warning: $(heading_of "$page" queries-repeats)"
repeated_line="$(check_line "$page" queries.repeated)"
printf '%s\n' "$repeated_line" | grep -q 'data-jm-severity="warn"' || fail "the Queries screen does not raise queries.repeated as a warning: $repeated_line"
printf '%s\n' "$repeated_line" | grep -q 'href="/jmonitor/queries?[^"]*#jm-nplus1-wrap"' || fail "the line of the repeated queries does not lead to their table: $repeated_line"
printf '%s\n' "$page" | grep -Eq 'data-jm-nplus1="GET app_n_plus_one"[^>]*data-jm-repeats-max="12"' || fail "the table of repeated queries does not name GET app_n_plus_one as the route that repeats a query 12 times"

# The first round runs in a worker that has already served the requests above, the second in a new one.
captures_round 1
expect_dcard /jmonitor/requests requests-traffic Requests 40 'the Requests screen did not count 40 requests'
titled "$page" Requests || fail "the Requests screen does not open as a modal titled by its name"
[ "$(dcard_value "$page" requests-responses 5xx)" = 2 ] || fail "the responses of the Requests screen do not count 2 server errors: $(dcard_of "$page" requests-responses)"
heading_of "$page" requests-responses | grep -q '<span class="jm-tag jm-tag--bad">Critical</span>' || fail "the responses of the Requests screen are not told as Critical: $(heading_of "$page" requests-responses)"
errors_line="$(check_line "$page" requests.server_errors)"
printf '%s\n' "$errors_line" | grep -q 'data-jm-severity="bad"' || fail "the Requests screen does not raise requests.server_errors as critical: $errors_line"
printf '%s\n' "$errors_line" | grep -q 'href="/jmonitor/requests?[^"]*sort=problems[^"]*#jm-routes-wrap"' || fail "the line of the server errors does not lead to the routes sorted by their problems: $errors_line"
boom="$(route_row "$page" 'GET app_boom')"
[ "$(tags_of "$boom")" = '2 × 5xx' ] || fail "the route GET app_boom of the Requests screen is not tagged 2 × 5xx: $boom"
printf '%s\n' "$boom" | grep -q '<a [^>]*href="/jmonitor/exceptions[?"][^>]*>2 × 5xx<' || fail "the 2 × 5xx tag of GET app_boom does not lead to the Exceptions screen: $boom"
n_plus_one="$(route_row "$page" 'GET app_n_plus_one')"
tags_of "$n_plus_one" | grep -qxF 'N+1' || fail "the route GET app_n_plus_one of the Requests screen is not tagged N+1: $n_plus_one"
printf '%s\n' "$n_plus_one" | grep -q '<a [^>]*href="/jmonitor/queries?[^"]*#jm-nplus1-wrap"[^>]*>N+1<' || fail "the N+1 tag of GET app_n_plus_one does not lead to the table of repeated queries of the Queries screen: $n_plus_one"
digest_of "$page" requests | grep -q 'jm-digest--awaited' || fail "the Requests card behind the modal does not arrive after the page: $(digest_of "$page" requests)"
cards="$(curl -sf "$BASE/jmonitor/_fragment?cards=1")" || fail "GET /jmonitor/_fragment?cards=1 did not return 2xx"
digest_of "$cards" requests | grep -q 'data-jm-verdict="bad"' || fail "the Requests card is not critical with a server error: $(digest_of "$cards" requests)"
digest_of "$cards" queries | grep -q 'data-jm-verdict="warn"' || fail "the Queries card is not a warning with a repeated query: $(digest_of "$cards" queries)"
admin="$(curl -s -u "$ADMIN" -w '\n%{http_code}' "$BASE/admin/jmonitor/requests")" || fail "GET /admin/jmonitor/requests failed"
status="$(printf '%s\n' "$admin" | tail -n 1)"
[ "$status" = 200 ] || fail "GET /admin/jmonitor/requests answered $status instead of 200"
[ "$(dcard_value "$admin" requests-traffic Requests)" = 40 ] || fail "the Requests screen inside EasyAdmin does not count 40 requests"
heading_of "$admin" requests-responses | grep -q '<span class="jm-tag jm-tag--bad">Critical</span>' || fail "the responses of the Requests screen inside EasyAdmin are not told as Critical"

# The Redis server is also the one of cache.app, so of the cache of the stack.
$COMPOSE stop redis >/dev/null 2>&1 || fail "the Redis server could not be stopped"
sleep 11
timed /jmonitor/
faster_than 3 || fail "the page took $took s with a stopped Redis server"
echo "the page with a stopped Redis server: $took s"
printf '%s\n' "$page" | grep -q 'The live stack needs a working cache' || fail "the page does not say that the cache of the stack is out of order with a stopped Redis server"
[ -n "$(pill "$page" redis)" ] || fail "the page shows no Redis pill with a stopped Redis server: $(components_of "$page")"

$COMPOSE up --detach --wait redis >/dev/null 2>&1 || fail "the Redis server could not be started again"
# A phpredis connection that lost its server does not open again: cache.app comes back with a new worker.
start 1
readable=0
for _ in $(seq 1 30); do
    page="$(curl -sf "$BASE/jmonitor/?rest=1")" || fail "GET /jmonitor/?rest=1 did not return 2xx"
    redis="$(pill "$page" redis)"
    if [ -n "$redis" ] && ! printf '%s\n' "$page" | grep -q 'The live stack needs a working cache' && ! printf '%s\n' "$redis" | grep -Eq 'data-jm-verdict="(bad|unknown)"|Reading…'; then
        readable=1
        break
    fi
    sleep 1
done
[ "$readable" = 1 ] || fail "the Redis pill was not read again within 30 s, once the server was back: $redis"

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
status="$(curl -s -o /dev/null -w '%{http_code}' "$BASE/jmonitor/")"
[ "$status" = 200 ] || fail "GET /jmonitor/ answered $status instead of 200 with a status page that is an address of the application"
probed=0
for _ in $(seq 1 30); do
    page="$(curl -sf "$BASE/jmonitor/?rest=1")" || fail "GET /jmonitor/?rest=1 did not return 2xx"
    frankenphp="$(pill "$page" frankenphp)"
    if [ -n "$frankenphp" ] && ! printf '%s\n' "$frankenphp" | grep -q 'Reading…'; then
        probed=1
        break
    fi
    sleep 1
done
[ "$probed" = 1 ] || fail "the FrankenPHP pill was still read 30 s after a status page that is an address of the application: $frankenphp"
printf '%s\n' "$frankenphp" | grep -q 'data-jm-verdict="unknown"' || fail "the FrankenPHP pill is not unknown when its status page is an address of the application: $frankenphp"
printf '%s\n' "$frankenphp" | grep -q '>Unknown<' || fail "the FrankenPHP pill does not say Unknown when its status page is an address of the application: $frankenphp"
printf '%s\n' "$frankenphp" | grep -q ' title="[^"]' || fail "the FrankenPHP pill does not say why it is unknown when its status page is an address of the application: $frankenphp"
if printf '%s\n' "$page" | grep -q 'answered HTTP 404'; then
    fail "the page says that the application answered HTTP 404 to the probe of the status page"
fi
modal frankenphp
failure="$(check_card "$detail" frankenphp.failed)"
printf '%s\n' "$failure" | grep -q 'data-jm-severity="info"' || fail "the modal of FrankenPHP carries no informative card of frankenphp.failed when its status page is an address of the application: $failure"
in_view "$failure" | grep -q 'http://localhost/no-status-page answered HTTP 404' || fail "the card of frankenphp.failed in the modal of FrankenPHP does not show in view that the application answered HTTP 404: $(in_view "$failure")"
status="$(curl -s -o /dev/null -w '%{http_code}' "$BASE/teapot")"
[ "$status" = 418 ] || fail "GET /teapot answered $status instead of 418"
expect_page /jmonitor/requests 'data-jm-route="GET app_teapot"' 'the Requests screen did not list "GET app_teapot" after the probe of an address of the application'
if printf '%s\n' "$page" | grep -q '(unmatched)'; then
    fail "the Requests screen lists the probe of an address of the application"
fi
if printf '%s\n' "$page" | grep -q 'data-jm-route="[A-Z]* [^"]*jmonitor'; then
    fail "the Requests screen lists a request to a JMonitor screen"
fi

echo "OK: worker mode records correct durations, memory, counts, SQL queries, cache reads, exceptions, a console command and a message; the Overview opens /jmonitor, also inside EasyAdmin, with its title without pill, the web server that answered, its count of requests and the components it runs on, its first displays start no slow read of the stack, which its refresh starts, its pages ask no release and its refreshes ask once; the Requests screen opens as a modal over the page, counts the period in its totals, raises nothing, then raises the server errors in its totals, also inside EasyAdmin, its card critical once the cards arrive after the page, and tags the server errors and the repeated query on their routes, the repeated query leading to the table of repeated queries; the Queries screen counts the period and the repeated query in its totals, its line of check leading to their table; the Cache screen counts the reads and the hit rate of the cache in its totals, the HTTP screen no call, neither raising a check; the Exceptions screen counts the exceptions, their classes and the requests that threw them in its cards, without a check nor a tag; the Background screen counts the message sent and the run of the command in the totals of their parts, also inside EasyAdmin, none of them told as a check, without a sentence nor a line of check; it serves an embedded page and runs its action without recording them; it reads the stack live on the page with FrankenPHP, as the card of the server and one pill per component, each with its version, /jmonitor/stack being the page, also inside EasyAdmin, keeps PHP 10 s and reads it again by the button of its modal and by no other; it shows one pill for two connections of a MySQL server, one for two PostgreSQL connections, one for a Redis server, and the modal of each connection, opened over the page, also inside EasyAdmin, titled by the name of its component with its cards, the Workers card and table of FrankenPHP and the keys of Redis in its Memory card, closes what it opened, says at once, on its pill, that a stopped MySQL or PostgreSQL server cannot be reached, with the error of the driver in view on the card of the check of its modal only, above the figures it last read, and reads it again once it is back, waits once for a frozen PostgreSQL server, within the time limit, and keeps it critical, answers at once with a stopped Redis server that holds its cache, and reads it in a new worker once it is back; it counts the queues in the Queues card of the Background screen, a transport that hangs shown without a number with its reason, in a process that ends, without recording it; a status page that is an address of the application leaves the pill unknown, its cause in its modal, and the Requests screen untouched"
