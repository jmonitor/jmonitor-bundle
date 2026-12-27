#!/bin/sh
set -eu

cd "$(dirname "$0")"

PORT="${JMONITOR_E2E_PORT:-8089}"
export JMONITOR_E2E_PORT="$PORT"
export JMONITOR_FIXTURE_FEATURES=embed,easyadmin,queues
BASE="http://127.0.0.1:$PORT"
ADMIN=admin:test
COMPOSE="docker compose -p jmonitor-bundle-e2e -f compose.yaml"

slow_loops=
cleanup() {
    [ -z "$slow_loops" ] || kill $slow_loops 2>/dev/null || true
    $COMPOSE down --volumes --remove-orphans >/dev/null 2>&1
}
trap cleanup EXIT
trap 'exit 1' INT TERM

fail() {
    echo "FAIL: $1" >&2
    $COMPOSE logs --no-color >&2 || true
    exit 1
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

$COMPOSE up --detach --quiet-pull

ready=0
for _ in $(seq 1 60); do
    if curl -sf -o /dev/null "$BASE/jmonitor/"; then
        ready=1
        break
    fi
    sleep 1
done
[ "$ready" = 1 ] || fail "the application did not answer on $BASE"

for _ in $(seq 1 30); do
    curl -sf -o /dev/null "$BASE/hello/world" || fail "GET /hello/world did not return 2xx"
done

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
    printf '%s\n' "$1" | grep -o 'data-jm-component="[a-z]*"' | sed 's/.*="\(.*\)"/\1/' | sort | tr '\n' ' '
}

server_of() {
    flat "$1" | sed -n 's|.*<span class="jm-srv__mention" data-jm-node="\([^"]*\)" title="Web server that answered">.*|\1|p'
}

release_calls() {
    $COMPOSE exec -T php sh -c 'cat /tmp/jmonitor-bundle-tests/*/release-calls 2>/dev/null' | grep -c . || true
}

released_packages() {
    $COMPOSE exec -T php php -r 'require "/app/vendor/autoload.php"; $n = 0; foreach (["jmonitor/jmonitor-bundle", "jmonitor/collector"] as $p) { $v = Composer\InstalledVersions::isInstalled($p) ? Composer\InstalledVersions::getPrettyVersion($p) : null; $n += $v !== null && preg_match("/^v?\d+\.\d+\.\d+$/", $v) === 1 ? 1 : 0; } echo $n;' || fail "the installed versions could not be read"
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
    [ "$(components_of "$1")" = 'php symfony system ' ] || fail "the card of the server and the pills of $2 are: $(components_of "$1")"
    [ -n "$(server_of "$1")" ] || fail "$2 does not name the web server that answered"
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
page="$(curl -sf "$BASE/jmonitor/overview")" || fail "GET /jmonitor/overview did not return 2xx"
cards="$(curl -sf "$BASE/jmonitor/_fragment/overview?cards=1")" || fail "GET /jmonitor/_fragment/overview?cards=1 did not return 2xx"
expect_overview "$page" /jmonitor/overview "$cards"
admin="$(curl -s -u "$ADMIN" -w '\n%{http_code}' "$BASE/admin/jmonitor")" || fail "GET /admin/jmonitor failed"
status="$(printf '%s\n' "$admin" | tail -n 1)"
[ "$status" = 200 ] || fail "GET /admin/jmonitor answered $status instead of 200"
cards="$(curl -sf -u "$ADMIN" "$BASE/admin/jmonitor/_fragment?cards=1")" || fail "GET /admin/jmonitor/_fragment?cards=1 did not return 2xx"
expect_overview "$admin" /admin/jmonitor "$cards"
calls="$(release_calls)"
[ "$calls" = 0 ] || fail "the displays of the Overview asked the source of the releases $calls times"
released="$(released_packages)"
[ "$released" -ge 1 ] || fail "no installed package of JMonitor is a released version: the count of the releases looks at nothing"
curl -sf -o /dev/null "$BASE/jmonitor/_fragment" || fail "GET /jmonitor/_fragment did not return 2xx"
calls="$(release_calls)"
[ "$calls" = "$released" ] || fail "a refresh of the Overview asked the source of the releases $calls times instead of once for each of the $released released packages: the count of the pages looks at nothing"

for _ in 1 2 3; do
    curl -sf -o /dev/null "$BASE/n-plus-one" || fail "GET /n-plus-one did not return 2xx"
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

expect_dcard /jmonitor/queries queries-activity Queries 39 'the Queries screen did not count 39 SQL queries'
titled "$page" Queries || fail "the Queries screen does not open as a modal titled by its name"
[ "$(dcard_value "$page" queries-activity SELECT)" -ge 36 ] || fail "the Queries screen does not count the 36 SELECT of the repeated query: $(dcard_of "$page" queries-activity)"
[ "$(dcard_value "$page" queries-repeats 'repeated query')" = 1 ] || fail "the Queries screen does not count 1 repeated query: $(dcard_of "$page" queries-repeats)"
heading_of "$page" queries-repeats | grep -q '<span class="jm-tag jm-tag--warn">Warning</span>' || fail "the repeated queries of the Queries screen are not told as a Warning: $(heading_of "$page" queries-repeats)"
repeated_line="$(check_line "$page" queries.repeated)"
printf '%s\n' "$repeated_line" | grep -q 'data-jm-severity="warn"' || fail "the Queries screen does not raise queries.repeated as a warning: $repeated_line"
printf '%s\n' "$repeated_line" | grep -q 'href="/jmonitor/queries?[^"]*#jm-nplus1-wrap"' || fail "the line of the repeated queries does not lead to their table: $repeated_line"
printf '%s\n' "$page" | grep -Eq 'data-jm-nplus1="GET app_n_plus_one"[^>]*data-jm-repeats-max="12"' || fail "the table of repeated queries does not name GET app_n_plus_one as the route that repeats a query 12 times"

for _ in 1 2 3; do
    curl -sf -o /dev/null "$BASE/cached" || fail "GET /cached did not return 2xx"
done
for _ in 1 2; do
    status="$(curl -s -o /dev/null -w '%{http_code}' "$BASE/boom")"
    [ "$status" = 500 ] || fail "GET /boom answered $status instead of 500"
done

expect_dcard /jmonitor/requests requests-traffic Requests 38 'the Requests screen did not count 38 requests'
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
[ "$(dcard_value "$admin" requests-traffic Requests)" = 38 ] || fail "the Requests screen inside EasyAdmin does not count 38 requests"
heading_of "$admin" requests-responses | grep -q '<span class="jm-tag jm-tag--bad">Critical</span>' || fail "the responses of the Requests screen inside EasyAdmin are not told as Critical"

expect_page /jmonitor/cache 'data-jm-pool="cache.app" data-jm-reads="3"' 'the Cache screen did not list 3 reads of cache.app'
[ "$(total_value "$(total "$page" totals Reads)")" = 3 ] || fail "the totals of the Cache screen do not count 3 reads"
[ "$(total_value "$(total "$page" totals 'Hit rate')")" = '67 %' ] || fail "the totals of the Cache screen do not say a hit rate of 67 %"
[ -z "$(check_line "$page" cache.low_hit_rate)" ] || fail "the Cache screen raises a check without a low hit rate"
expect_page /jmonitor/http 'id="jm-modal-title">HTTP<' 'the HTTP screen did not open as a modal'
[ "$(total_value "$(total "$page" totals Calls)")" = 0 ] || fail "the totals of the HTTP screen do not count 0 outgoing calls"
[ -z "$(check_line "$page" 'http\.[a-z]*')" ] || fail "the HTTP screen raises a check without a call without answer or an error response"
expect_page /jmonitor/exceptions 'data-jm-exception="RuntimeException" data-jm-count="2"' 'the Exceptions screen did not list 2 RuntimeException'
[ "$(dcard_value "$page" exceptions-totals Exceptions)" = 2 ] || fail "the Exceptions screen does not count 2 exceptions: $(dcard_of "$page" exceptions-totals)"
[ "$(dcard_value "$page" exceptions-totals Classes)" = 1 ] || fail "the Exceptions screen does not count 1 class: $(dcard_of "$page" exceptions-totals)"
[ "$(dcard_value "$page" exceptions-origin Requests)" = 2 ] || fail "the Exceptions screen does not count 2 exceptions thrown by requests: $(dcard_of "$page" exceptions-origin)"
if modal_of "$page" | grep -q 'data-jm-check='; then
    fail "the Exceptions screen shows a line of check"
fi
[ -z "$(tags_of "$(modal_of "$page")")" ] || fail "the Exceptions screen carries a tag: $(tags_of "$(modal_of "$page")" | tr '\n' ' ')"

$COMPOSE exec -T -u www-data php php tests/Fixtures/App/bin/console app:work || fail "app:work failed as the PHP-FPM pool user"
expect_page /jmonitor/background 'data-jm-command="app:work" data-jm-runs="1"' 'the Background screen did not list 1 run of app:work'
curl -sf -o /dev/null "$BASE/dispatch?count=1" || fail "GET /dispatch did not return 2xx"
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
admin="$(curl -s -u "$ADMIN" -w '\n%{http_code}' "$BASE/admin/jmonitor/background")" || fail "GET /admin/jmonitor/background failed"
status="$(printf '%s\n' "$admin" | tail -n 1)"
[ "$status" = 200 ] || fail "GET /admin/jmonitor/background answered $status instead of 200"
[ "$(total_value "$(total "$admin" messages Sent)")" = 1 ] || fail "the totals of the Messages part inside EasyAdmin do not count 1 sent message"
[ "$(total_value "$(total "$admin" commands Runs)")" = 1 ] || fail "the totals of the Commands part inside EasyAdmin do not count 1 run"

expect_page /back-office/monitoring/requests 'data-jm-route="GET app_hello"' 'the embedded Requests screen did not list "GET app_hello"' "$ADMIN"

status="$(curl -s -o /dev/null -w '%{http_code}' -u "$ADMIN" -H "Origin: $BASE" --data 'action=ping' "$BASE/back-office/monitoring-action/probe")"
[ "$status" = 303 ] || fail "POST /back-office/monitoring-action/probe answered $status instead of 303"
expect_page /back-office/monitoring/probe 'data-jm-probe-runs="1"' 'the embedded Probe screen did not count 1 run' "$ADMIN"

for path in /back-office/monitoring/ /back-office/monitoring/requests /back-office/monitoring/queries /back-office/monitoring/cache /back-office/monitoring/http /back-office/monitoring/background /back-office/monitoring/probe /back-office/monitoring-fragment/ '/back-office/monitoring-fragment/requests?menu=3&period=1h' /back-office/monitoring-fragment/queries /back-office/monitoring-fragment/cache /back-office/monitoring-fragment/http /back-office/monitoring-fragment/background /back-office/monitoring-fragment/probe; do
    curl -sf -o /dev/null -u "$ADMIN" "$BASE$path" || fail "GET $path did not return 2xx"
done
status="$(curl -s -o /dev/null -w '%{http_code}' "$BASE/teapot")"
[ "$status" = 418 ] || fail "GET /teapot answered $status instead of 418"
expect_page /jmonitor/requests 'data-jm-route="GET app_teapot"' 'the Requests screen did not list "GET app_teapot", requested after the embedded pages'
if printf '%s\n' "$page" | grep -q 'back_office_'; then
    fail "the Requests screen lists a request to an embedded page"
fi

pill() {
    flat "$1" | sed 's|<[a-z]* class="jm-pill |\n&|g' | grep "^<[a-z]* class=\"jm-pill [^>]*data-jm-component=\"$2\"" | sed 's|</li>.*||' || true
}

server_card() {
    flat "$1" | sed -n 's|.*\(<section [^>]*aria-labelledby="jm-stack-server"\)|\1|p' | sed 's|</section>.*||'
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

page="$(curl -sf "$BASE/jmonitor/stack")" || fail "GET /jmonitor/stack did not return 2xx"
flat "$page" | grep -q '<h1 class="jm-visually-hidden">Overview</h1>' || fail "/jmonitor/stack is not the page"
if flat "$page" | grep -q '<dialog [^>]*id="jm-modal"[^>]* open>'; then
    fail "/jmonitor/stack opens a modal"
fi

complete=0
for _ in $(seq 1 30); do
    page="$(curl -sf "$BASE/jmonitor/?rest=1")" || fail "GET /jmonitor/?rest=1 did not return 2xx"
    if [ "$(components_of "$page")" = 'php symfony system ' ] && ! printf '%s\n' "$page" | grep -q 'data-jm-reading'; then
        complete=1
        break
    fi
    sleep 1
done
[ "$complete" = 1 ] || fail "the page did not show the card of the server and the pills of php and symfony without data-jm-reading within 30 s: $(components_of "$page")"
flat "$page" | grep -Eq '<button type="button" class="jm-pill jm-pill--off" id="jm-absent-web-server" aria-describedby="jm-absent-web-server-reason"[^>]*> *<span class="jm-visually-hidden">Not detected</span>.*<span class="jm-pill__name">Web server</span> *</button> *<span class="jm-tip" id="jm-absent-web-server-tip" popover="manual" role="tooltip"><span class="jm-tip__title">Not detected</span><span class="jm-tip__text" id="jm-absent-web-server-reason">FrankenPHP, Apache and Nginx were not found serving this page\.</span>' || fail 'the page has no greyed-out "Web server" pill whose tooltip and description say why it is not detected'
if printf '%s\n' "$page" | grep -Eq 'Worth a look|Nothing to flag|jm-lead|jm-guide|How to read this screen|Read again now'; then
    fail 'the page shows a "Worth a look" block, a sentence, a guide or a "Read again now" button'
fi
server="$(server_card "$page")"
printf '%s\n' "$server" | grep -Eq 'data-jm-component="system" data-jm-verdict="(ok|warn|bad)" data-jm-read-at="[0-9]+"' || fail "the card of the server carries no verdict or does not say when it was read: $server"
printf '%s\n' "$server" | grep -q '<a [^>]*id="jm-component-system" href="/jmonitor/stack/system?period=1h" data-jm-modal="/jmonitor/_fragment/stack/system?period=1h"' || fail "the card of the server does not open its modal: $server"
for gauge in CPU Memory Disk; do
    printf '%s\n' "$server" | grep -Eq "data-jm-figure=\"$gauge\" data-jm-value=\"[0-9]+(\.[0-9])?[^0-9\"]+%\"" || fail "the card of the server has no $gauge figure in percent: $server"
done
for component in php symfony; do
    shown="$(pill "$page" "$component")"
    [ "$(printf '%s\n' "$shown" | grep -c .)" = 1 ] || fail "the page does not show one $component pill: $shown"
    printf '%s\n' "$shown" | grep -q "^<a class=\"jm-pill jm-pill--[a-z]*\" id=\"jm-component-$component\" href=\"/jmonitor/stack/$component?period=1h\" data-jm-modal=\"/jmonitor/_fragment/stack/$component?period=1h\"" || fail "the $component pill does not open its modal: $shown"
    printf '%s\n' "$shown" | grep -Eq 'data-jm-verdict="(ok|warn|bad)"' || fail "the $component pill carries no verdict: $shown"
    printf '%s\n' "$shown" | grep -Eq '<span class="jm-pill__version">[0-9]+\.[0-9]+\.[0-9]+</span>' || fail "the $component pill shows no version: $shown"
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
php_version="$(pill "$page" php | sed -n 's|.*<span class="jm-pill__version">\([^<]*\)</span>.*|\1|p')"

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
[ "$renewed" -gt "$second" ] || fail "PHP was still read at $second after 11 s"

status="$(curl -s -o /dev/null -w '%{http_code}' -H 'Sec-Fetch-Site: same-origin' --data 'action=refresh' "$BASE/jmonitor/_action/stack")"
[ "$status" = 404 ] || fail "POST /jmonitor/_action/stack answered $status instead of 404: the whole stack is not read again at once"

sleep 1
for _ in 1 2 3; do
    (for _ in $(seq 1 30); do curl -s -o /dev/null "$BASE/slow"; done) &
    slow_loops="$slow_loops $!"
done
sleep 0.2
before="$(date +%s)"
status="$(curl -s -o /dev/null -w '%{http_code}' -H 'Sec-Fetch-Site: same-origin' --data 'action=refresh' "$BASE/jmonitor/_action/stack/php")"
[ "$status" = 303 ] || fail "POST /jmonitor/_action/stack/php answered $status instead of 303"
page="$(curl -sf "$BASE/jmonitor/stack/php?inflight=e2e")" || fail "GET /jmonitor/stack/php did not return 2xx"
detail="$(curl -sf "$BASE/jmonitor/_fragment/stack/php?inflight=e2e")" || fail "GET /jmonitor/_fragment/stack/php did not return 2xx"
wait
slow_loops=
titled "$page" PHP || fail "the address of PHP does not open its modal over the page"
[ "$(components_of "$page" | tr ' ' '\n' | grep -c '^php$')" = 2 ] || fail "the address of PHP does not show the page, with its PHP pill, behind its modal: $(components_of "$page")"
detail_of "$detail" php PHP
[ "$(figure "$(box "$detail" 'Version')" Version)" = "$php_version" ] || fail "the version card of the modal of PHP does not show the version $php_version of its pill: $(box "$detail" 'Version')"
if printf '%s\n' "$head" | grep -q ">$php_version<" || [ "$(printf '%s\n' "$detail" | grep -c "data-jm-value=\"$php_version\"")" != 1 ]; then
    fail "the modal of PHP shows its version elsewhere than in its version card"
fi
fpm="$(box "$detail" PHP-FPM)"
[ "$(figure "$fpm" Pool)" = www ] || fail "the PHP-FPM box of the modal of PHP does not name the pool www: $fpm"
figure "$fpm" 'Busy workers' | grep -Eq '^[0-9]+[^0-9]+/[^0-9]+[0-9]+$' || fail "the PHP-FPM box of the modal of PHP does not count its busy workers against their total: $fpm"
read_at="$(printf '%s\n' "$head" | sed -n 's/.*data-jm-read-at="\([0-9]*\)".*/\1/p')"
[ -n "$read_at" ] && [ "$read_at" -ge "$before" ] || fail "\"Read again now\" did not read PHP again: read at ${read_at:-never}, asked at $before"
for address in inflight /hello/ /slow /n-plus-one /cached /boom /teapot; do
    if printf '%s\n' "$detail" | grep -q "$address"; then
        fail "the modal of PHP shows $address, the address of a request"
    fi
done
pools='/tmp/jmonitor-bundle-tests/*/cache/*/pools'
$COMPOSE exec -T php sh -c "grep -rlqF 'jmonitor.stack.' $pools" || fail "no entry of the stack found under $pools: the cache check has nothing to look at"
searched=0
$COMPOSE exec -T php sh -c "grep -rlqF 'inflight=e2e' $pools" || searched=$?
case "$searched" in
    0) fail "the cache of the stack holds the address of a request in flight" ;;
    1) ;;
    *) fail "the search of the cache of the stack under $pools failed with exit code $searched" ;;
esac

admin="$(curl -s -u "$ADMIN" -w '\n%{http_code}' "$BASE/admin/jmonitor/stack/php")" || fail "GET /admin/jmonitor/stack/php failed"
status="$(printf '%s\n' "$admin" | tail -n 1)"
[ "$status" = 200 ] || fail "GET /admin/jmonitor/stack/php answered $status instead of 200"
titled "$admin" PHP || fail "the address of PHP inside EasyAdmin does not open its modal over the page"
[ "$(components_of "$admin")" = 'php php symfony system ' ] || fail "the modal of PHP inside EasyAdmin does not show its head over the card of the server and the pills: $(components_of "$admin")"
flat "$admin" | grep -q '<form class="jm-modal__action" method="post" action="/admin/jmonitor/_action/stack/php">' || fail "the modal of PHP inside EasyAdmin has no \"Read again now\" button"

status="$(curl -s -o /dev/null -w '%{http_code}' -u "$ADMIN" "$BASE/admin/jmonitor/background")"
[ "$status" = 200 ] || fail "GET /admin/jmonitor/background answered $status instead of 200"
for path in /jmonitor/messages /jmonitor/cache-http /admin/jmonitor/messages; do
    status="$(curl -s -o /dev/null -w '%{http_code}' -u "$ADMIN" "$BASE$path")"
    [ "$status" = 404 ] || fail "GET $path answered $status instead of 404"
done

status="$(curl -s -o /dev/null -w '%{http_code}' "$BASE/jmonitor/background")"
[ "$status" = 200 ] || fail "GET /jmonitor/background answered $status instead of 200"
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
processes="$($COMPOSE exec -T php sh -c 'for f in /proc/[0-9]*/cmdline; do tr "\000" " " < "$f" 2>/dev/null; echo; done')" || fail "the processes of the php container could not be listed"
printf '%s\n' "$processes" | grep -q 'php-fpm' || fail "the process list of the php container does not show PHP-FPM: $processes"
if printf '%s\n' "$processes" | grep -q 'bin/console'; then
    fail "a console process still runs 10 s after the queues were counted: $(printf '%s\n' "$processes" | grep 'bin/console')"
fi

sleep 2
status="$(curl -s -o /dev/null -w '%{http_code}' "$BASE/teapot")"
[ "$status" = 418 ] || fail "GET /teapot answered $status instead of 418"
expect_page /jmonitor/requests 'data-jm-route="GET app_teapot"[^>]*data-jm-requests="2"' 'the Requests screen did not list a second "GET app_teapot" after the Stack and Background screens'
printf '%s\n' "$page" | grep -Eq 'data-jm-route="GET app_hello"[^>]*data-jm-requests="30"' || fail 'the Requests screen does not count 30 requests for "GET app_hello" after the Stack and Background screens'
if printf '%s\n' "$page" | grep -q 'data-jm-route="[A-Z]* [^"]*jmonitor'; then
    fail "the Requests screen lists a request to a JMonitor screen"
fi
if printf '%s\n' "$page" | grep -q '(unmatched)'; then
    fail "the Requests screen lists a request that matched no route"
fi
commands="$(curl -sf "$BASE/jmonitor/background")" || fail "GET /jmonitor/background did not return 2xx"
printf '%s\n' "$commands" | grep -q 'data-jm-command="app:work"' || fail "the Background screen no longer lists app:work"
if printf '%s\n' "$commands" | grep -q 'jmonitor:stack:queues'; then
    fail "the Background screen lists jmonitor:stack:queues"
fi

echo "OK: 30 requests, an N+1, cache reads, exceptions, a console command and a message recorded under PHP-FPM; the Overview opens /jmonitor, also inside EasyAdmin, with its title without pill, the web server that answered, its count of requests and the components it runs on, on the card of the server and the pills, its pages asking no release that its refresh asks for; the Requests screen opens as a modal over the page, counts the period and raises the server errors in its totals, also inside EasyAdmin, its card critical once the cards arrive after the page, and tags the server errors and the repeated query on their routes, the repeated query leading to the table of repeated queries; the Queries screen counts the period and the repeated query in its totals, its line of check leading to their table; the Cache screen counts the reads and the hit rate of the cache in its totals, the HTTP screen no call, neither raising a check; the Exceptions screen counts the exceptions, their classes and the requests that threw them in its cards, without a check nor a tag; the Background screen counts the message sent and the run of the command in the totals of their parts, also inside EasyAdmin, none of them told as a check, without a sentence nor a line of check; an embedded page served, its action run, its requests not recorded; the stack read live on the page as the card of the server and one pill per component, each with its version, without a web server it knows, without a sentence nor a button, /jmonitor/stack being the page; the modal of PHP opened over the page, also inside EasyAdmin, titled by the name of the component, its version in its own card and nowhere else, kept 10 s, read again by its button and by no other, its PHP-FPM card and a card for each check it raises, without the word Healthy outside a gauge; the queues counted by the PHP of the command line in the Queues card of the Background screen, a transport that hangs shown without a number with its reason, in a process that ends, without recording it"
