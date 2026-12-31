#!/usr/bin/env bash
# CI smoke test: serves the site with PHP's built-in server, signs in as a
# member and as admin, and loads every page. Fails on HTTP 5xx, PHP errors or
# warnings, or a syntax error in any inline <script> (checked with node).
# SMOKE_PART=public|admin|flows runs one part (they can run side by side, each with its own SMOKE_PORT).
# Usage: tests/smoke.sh   (needs php, curl, node; DB_* env set; ADMIN_PASSWORD_HASH for 'ci-admin')
set -uo pipefail
cd "$(dirname "$0")/.."

PORT="${SMOKE_PORT:-8123}"; PART="${SMOKE_PART:-all}"
part() { [ "$PART" = all ] || [ "$PART" = "$1" ]; }
BASE="http://127.0.0.1:$PORT"
WORK="$(mktemp -d)"
php -S 127.0.0.1:$PORT >"$WORK/server.log" 2>&1 &
SERVER=$!
trap 'kill $SERVER 2>/dev/null' EXIT
for _ in $(seq 1 30); do curl -s -o /dev/null "$BASE/index.php" && break; sleep 0.3; done

FAILED=0
fail() { echo "  FAIL $1"; FAILED=1; }
# has <text> <curl args…>: does the response contain the text? Saved to a file first: with
# pipefail, `curl | grep -q` reports failure when grep finds a match before curl is done.
# Returns 0 yes, 1 no; a request that fails is reported, never read as "not there".
has() {
  local text="$1" c; shift
  c=$(curl -s -o "$WORK/has.html" -w '%{http_code}' "$@")
  [ "$c" = 200 ] || { fail "request for ${*: -1} returned HTTP $c"; return 1; }
  grep -qF -- "$text" "$WORK/has.html"
}

check() { # check <label> <jar> <path>
  local label="$1" jar="$2" path="$3" out="$WORK/page.html" code
  code=$(curl -s -L -b "$jar" -c "$jar" -o "$out" -w '%{http_code}' "$BASE/$path")
  if [ "$code" -ge 500 ]; then fail "$label $path → HTTP $code"; return; fi
  # PHP messages look like "<b>Warning</b>:  … on line <b>3</b>" (html_errors) or "Warning: … on line 3".
  local perr='(Fatal error|Parse error|Warning|Deprecated|Notice)(</b>)?: .* on line (<b>)?[0-9]+|Uncaught (Error|Exception|TypeError)'
  if grep -qE "$perr" "$out"; then
    fail "$label $path → PHP error: $(grep -oE "$perr" "$out" | head -1 | sed 's/<[^>]*>//g' | cut -c1-220)"
    return
  fi
  # Every inline script must parse.
  python3 - "$out" "$WORK/js" <<'PY'
import re, sys, os
html = open(sys.argv[1], encoding='utf-8', errors='replace').read()
os.makedirs(sys.argv[2], exist_ok=True)
for f in os.listdir(sys.argv[2]): os.remove(os.path.join(sys.argv[2], f))
for i, m in enumerate(re.finditer(r'<script(?![^>]*\bsrc=)(?![^>]*type="application/(?:ld\+)?json")(?![^>]*type="text/tailwindcss")[^>]*>(.*?)</script>', html, re.S | re.I)):
    open(os.path.join(sys.argv[2], f'{i}.js'), 'w', encoding='utf-8').write(m.group(1))
PY
  for js in "$WORK"/js/*.js; do
    [ -s "$js" ] || continue
    if ! node --check "$js" 2>"$WORK/node.err"; then fail "$label $path → script error: $(grep -m1 -E 'SyntaxError' "$WORK/node.err")"; fi
  done
  echo "  ok   $label $path ($code)"
}

G="$WORK/guest.jar"
if part public; then echo "Public pages"; for p in index.php events.php "events.php?event=1" speaker.php "speaker.php?s=ci-speaker" "speaker.php?s=nobody" "events.php?event=999" "events.php?event=1&k=bad" "events.php?ics=999" videos.php publications.php resources.php "resources.php?view=talks" "resources.php?view=talks&event=1" "resources.php?cat=digital-twins" "talk.php?s=ci-swarm-robotics" "talk.php?s=ci-members-talk" "talk.php?s=nope" "embed.php?s=ci-swarm-robotics" community.php directory.php partners.php people.php search.php?q=robot verify.php verify.php?id=nope login.php register.php register-individual.php register-lab.php forgot-password.php sitemap.php robots.php; do
  check guest "$G" "$p"
done; fi

echo "Member pages"
M="$WORK/member.jar"
curl -s -c "$M" -b "$M" -o "$WORK/login.html" "$BASE/login.php"
TOKEN=$(grep -o 'name="csrf_token" value="[^"]*"' "$WORK/login.html" | head -1 | sed 's/.*value="//;s/"//')
curl -s -c "$M" -b "$M" -o /dev/null --data-urlencode "csrf_token=$TOKEN" -d "email=ci@example.com&password=ci-password" "$BASE/login.php"
if part public; then for p in dashboard.php membership.php profile.php events.php community.php "share.php?type=event&id=999"; do check member "$M" "$p"; done; else check member "$M" dashboard.php; fi
grep -q 'Sign in\|name="password"' "$WORK/page.html" && fail "member login did not work"

echo "Admin pages"
A="$WORK/admin.jar"
curl -s -c "$A" -b "$A" -o /dev/null -d "step=password&u=admin&p=ci-admin" "$BASE/admin/login.php"
if part admin; then for p in index.php members.php member-check.php import-members.php sections.php publications.php community.php events.php videos.php talks.php speakers.php "speakers.php?edit=ci-speaker" "event-photos.php?event=1" "event-thanks.php?event=1" resources.php people.php \
         certificates.php "certificates.php?view=history" membership-certificates.php templates.php inbox.php newsletter.php compose-email.php email-queue.php email-check.php \
         settings.php security.php partnerships.php plans.php migrate.php backup.php standing.php "standing.php?show=below" id-cards.php "id-cards.php?show=nophoto"; do
  check admin "$A" "admin/$p"
done; else check admin "$A" admin/index.php; fi
grep -q 'name="u"' "$WORK/page.html" && fail "admin login did not work"

if part flows; then
echo "Guest event registration (events seeded by tests/ci-db.php)"
GJ="$WORK/guest-reg.jar"
post_guest() { # post_guest <out-file> <form fields…>: submits the registration form, follows redirects, prints the final URL
  local out="$1"; shift
  curl -s -L -c "$GJ" -b "$GJ" -o "$out" -w '%{url_effective}' --data-urlencode "csrf_token=$GT" -d action=guest_register "$@" "$BASE/events.php"
}
valid_guest=(--data-urlencode "g_country=United Kingdom" --data-urlencode "g_institution=University of CI" -d g_position=researcher -d g_member=0 --data-urlencode "g_interest=Swarm robotics")
check guest-reg "$GJ" "events.php?event=1"
grep -q 'data-guest-open="1"' "$WORK/page.html" || fail "public event has no Register button for guests"
GT=$(grep -o 'name="csrf_token" value="[^"]*"' "$WORK/page.html" | head -1 | sed 's/.*value="//;s/"//')
post_guest "$WORK/g-bad.html" -d event_id=1 -d g_name=X >/dev/null
grep -q 'Please check the highlighted fields' "$WORK/g-bad.html" || fail "an incomplete guest form was not sent back with errors"
URL=$(post_guest "$WORK/g-ok.html" -d event_id=1 --data-urlencode "g_name=Ada Guest" -d g_email=ada@example.com "${valid_guest[@]}")
case "$URL" in *"events.php?guest="*) check guest-reg "$GJ" "${URL#"$BASE"/}"; grep -q 'Ada Guest' "$WORK/page.html" || fail "guest registration page does not show the guest";;
  *) fail "guest registration did not land on the private registration page (got $URL)";; esac
post_guest "$WORK/g-dup.html" -d event_id=1 --data-urlencode "g_name=Ada Updated" -d g_email=ada@example.com "${valid_guest[@]}" >/dev/null
grep -q 'Your details are updated' "$WORK/g-dup.html" || fail "registering again with the same email did not update the existing registration"
check guest-reg "$GJ" "events.php?event=2"
grep -q 'data-guest-open="2"' "$WORK/page.html" && fail "link-only event opened without its key"
check guest-reg "$GJ" "events.php?event=2&k=c1c1c1c1c1c1c1c1c1c1c1c1"
grep -q 'data-guest-open="2"' "$WORK/page.html" || fail "link-only event with its key has no Register button"
post_guest "$WORK/g-l1.html" -d event_id=2 -d k=c1c1c1c1c1c1c1c1c1c1c1c1 --data-urlencode "g_name=Ben Guest" -d g_email=ben@example.com "${valid_guest[@]}" >/dev/null
grep -q 'Ben Guest' "$WORK/g-l1.html" || fail "guest could not register for a link-only event with its key"
post_guest "$WORK/g-full.html" -d event_id=2 -d k=c1c1c1c1c1c1c1c1c1c1c1c1 --data-urlencode "g_name=Cy Guest" -d g_email=cy@example.com "${valid_guest[@]}" >/dev/null
grep -q 'fully booked' "$WORK/g-full.html" || fail "capacity was not enforced for guests"
URL=$(post_guest "$WORK/g-mo.html" -d event_id=3 --data-urlencode "g_name=Di Guest" -d g_email=di@example.com "${valid_guest[@]}")
case "$URL" in *"guest="*) fail "a guest registered for a members-only event";; esac
check admin "$A" "admin/event-registrations.php?event=1"
grep -q 'Ada Updated' "$WORK/page.html" || fail "guest is missing from the admin attendee list"
has 'Swarm robotics' -b "$A" "$BASE/admin/event-registrations.php?event=1&export=csv" || fail "attendee CSV is missing the guest's research interest"
check admin "$A" "admin/events.php"

echo "View-only talks (seeded by tests/ci-db.php)"
code() { curl -s -o "$WORK/slide.bin" -w '%{http_code}' "$@"; }
want() { [ "$2" = "$3" ] && echo "  ok   $1 ($3)" || fail "$1: expected $2, got $3"; }
curl -s -b "$G" "$BASE/talk.php?s=ci-swarm-robotics" >"$WORK/talk.html"
SRC=$(python3 - "$WORK/talk.html" <<'PY'
import re, sys, json
m = re.search(r"data-viewer='([^']+)'", open(sys.argv[1], encoding='utf-8').read())
print(json.loads(m.group(1))['src'] if m else '')
PY
)
[ -n "$SRC" ] || fail "the talk page has no viewer"
want "page with a signed link" 200 "$(code -H 'X-RARL-Viewer: 1' "$BASE/$SRC&p=1")"
[ "$(head -c 3 "$WORK/slide.bin" | od -An -tx1 | tr -d ' \n')" != ffd8ff ] || fail "a page was sent as a plain JPEG"
want "same link opened directly" 403 "$(code "$BASE/$SRC&p=1")"
want "same link in an <img>" 403 "$(code -H 'X-RARL-Viewer: 1' -H 'Sec-Fetch-Dest: image' "$BASE/$SRC&p=1")"
want "tampered link" 403 "$(code -H 'X-RARL-Viewer: 1' "$BASE/${SRC%?}x&p=1")"
want "link used for another talk" 403 "$(code -H 'X-RARL-Viewer: 1' "$BASE/${SRC/d=1&/d=2&}&p=1")"
want "page past the end" 404 "$(code -H 'X-RARL-Viewer: 1' "$BASE/$SRC&p=3")"
want "hidden talk" 404 "$(code "$BASE/talk.php?s=ci-hidden-talk")"
want "hidden talk's cover" 404 "$(code "$BASE/slide.php?cover=ci-hidden-talk")"
want "public cover" 200 "$(code "$BASE/slide.php?cover=ci-swarm-robotics")"
has 'data-viewer=' "$BASE/talk.php?s=ci-members-talk" && fail "a visitor got the viewer of a members-only talk"
has 'data-viewer=' -b "$M" "$BASE/talk.php?s=ci-members-talk" || fail "a member cannot open a members-only talk"
has 'CI Hidden Talk' "$BASE/resources.php?view=talks" && fail "a hidden talk is listed"

echo "Event and speaker pages"
curl -s "$BASE/events.php?event=1" >"$WORK/ev.html"
for t in 'CI Swarm Robotics' 'speaker.php?s=ci-speaker' 'data-guest-open="1"' '"@type":"Event"'; do grep -qF -- "$t" "$WORK/ev.html" || fail "the event page lacks: $t"; done
grep -qE 'CI Hidden Talk|example.com/join' "$WORK/ev.html" && fail "the event page shows a hidden talk or the join link"
has 'CI Link-only Workshop' "$BASE/events.php?event=2" && fail "a link-only event opens without its key"
has 'CI Members Seminar' "$BASE/events.php?event=3" && fail "a visitor sees a members-only event"
has 'CI Members Seminar' -b "$M" "$BASE/events.php?event=3" || fail "a member cannot open a members-only event"
want "unknown speaker" 404 "$(code "$BASE/speaker.php?s=nobody")"
has 'CI Hidden Talk' "$BASE/speaker.php?s=ci-speaker" && fail "a hidden talk is on the speaker's page"
has 'speaker.php?s=ci-speaker' "$BASE/sitemap.php" || fail "speakers are missing from the sitemap"
want "thank-you page without signing in" 302 "$(code -d "event=1&do=send" "$BASE/admin/event-thanks.php")"
want "backup copy without signing in" 302 "$(code "$BASE/admin/backup.php?copy=x")"
want "backup copy: other files" 404 "$(code -b "$A" "$BASE/admin/backup.php?copy=../../config.php")"
want "event photos without signing in" 302 "$(code -d "event=1" "$BASE/admin/event-photos.php")"
want "event photo without the token" 403 "$(code -b "$A" -d "event=1" "$BASE/admin/event-photos.php")"

echo "Duplicate warnings"
AT=$(curl -s -b "$A" "$BASE/admin/talks.php" -o "$WORK/talks.html"; grep -o 'name="acsrf" value="[^"]*"' "$WORK/talks.html" | head -1 | sed 's/.*value="//;s/"//')
c=$(curl -s -b "$A" -o "$WORK/th.jpg" -w '%{http_code} %{content_type}' "$BASE/admin/talks.php?thumb=1&n=2"); [ "$c" = "200 image/jpeg" ] && echo "  ok   page pictures for choosing a thumbnail" || fail "thumbnail choices: $c"
c=$(curl -s -o /dev/null -w '%{http_code}' "$BASE/admin/talks.php?thumb=1&n=2"); [ "$c" = 302 ] && echo "  ok   page pictures need an admin" || fail "page picture without admin: $c"
curl -s -o "$WORK/c1" "$BASE/slide.php?cover=ci-swarm-robotics"
curl -s -b "$A" -o /dev/null --data-urlencode "acsrf=$AT" -d "action=save&id=1&title=CI Swarm Robotics&speaker_name=Ci Speaker&event_id=1&watermark=1&cover_page=2" "$BASE/admin/talks.php"
curl -s -o "$WORK/c2" "$BASE/slide.php?cover=ci-swarm-robotics"
[ -s "$WORK/c2" ] && ! cmp -s "$WORK/c1" "$WORK/c2" && echo "  ok   another page becomes the thumbnail" || fail "changing the thumbnail page did nothing"
has 'CI Public Webinar' -b "$A" -d "acsrf=$AT&dup_kind=event" --data-urlencode "ev_title=CI public webinar" "$BASE/admin/duplicates.php" || fail "a duplicate event was not noticed"
has '"matches":[]' -b "$A" -d "acsrf=$AT&dup_kind=event" --data-urlencode "ev_title=Something entirely new" "$BASE/admin/duplicates.php" || fail "a new event was called a duplicate"
want "duplicate check without signing in" 302 "$(code -d "dup_kind=event&ev_title=x" "$BASE/admin/duplicates.php")"

echo "Finding things"
want "admin search without signing in" 302 "$(code "$BASE/admin/search.php?q=tester")"
has '"label":"Ci Tester"' -b "$A" "$BASE/admin/search.php?q=ci@example" || fail "the admin search does not find a member by email"
has 'CI Hidden Talk' -b "$A" "$BASE/admin/search.php?q=hidden" || fail "the admin search does not find a talk"
has '"items":[]' -b "$A" "$BASE/admin/search.php?q=%25%25" || fail "a % in the admin search matched everything"
want "page not found" 404 "$(code "$BASE/404.php")"
grep -q "We can't find that page" "$WORK/slide.bin" || fail "the not-found page has no explanation"

echo "Inbox"
want "inbox without signing in" 302 "$(code "$BASE/admin/inbox-api.php?do=list&box=1")"
want "inbox request without its token" 403 "$(code -b "$A" -d "do=list&box=1" "$BASE/admin/inbox-api.php")"
has 'ci@example.com' -b "$A" -d "acsrf=$AT&do=people&q=ci" "$BASE/admin/inbox-api.php" || fail "the inbox does not suggest members"
want "a mailbox that is not connected" 404 "$(code -b "$A" -d "acsrf=$AT&do=list&box=999" "$BASE/admin/inbox-api.php")"

echo "Certificates"
CERT="$BASE/admin/certificates.php"
want "an event's people without signing in" 302 "$(code "$CERT?action=people&event=1")"
# Only people registered for the event are listed; being a RARL member is not enough.
curl -s -b "$A" "$CERT?action=people&event=1" | grep -o '"event":\[.*\],"members"' > "$WORK/people" || fail "the event's people did not load"
grep -q 'ada' "$WORK/people" && ! grep -q '"ci@example.com"' "$WORK/people" && echo "  ok   only the event's own people are listed" || fail "the certificate list is not the event's own people: $(head -c 300 "$WORK/people")"
make() { curl -s -b "$A" --data-urlencode "acsrf=$1" -d "action=issue_people&event_id=1&template_id=0" --data-urlencode 'people=[{"name":"Zoe \"Z\" Quinn","email":"zoe@example.com"},{"name":"","email":"x@example.com"}]' "$CERT"; }
make "$AT" | grep -q '"issued":1,"duplicate":0,"invalid":1' && echo "  ok   a certificate is made, an empty name is refused" || fail "making a certificate"
make "$AT" | grep -q '"issued":0,"duplicate":1' && echo "  ok   nobody gets two" || fail "a second certificate was made for the same person"
make wrong | grep -q '"ok":false' && echo "  ok   refused without the security token" || fail "certificates made without a security token"

echo "Pages fetched before the click"
curl -s -b "$A" -o /dev/null --data-urlencode "acsrf=$AT" -d "action=add_person&name=" "$BASE/admin/people.php"
curl -s -b "$A" -o /dev/null -H 'Sec-Purpose: prefetch' "$BASE/admin/people.php"
has 'A name is required' -b "$A" "$BASE/admin/people.php" || fail "an early fetch used up a message meant for the admin"
fi

if grep -qE 'PHP (Fatal|Parse)' "$WORK/server.log"; then fail "server log has PHP errors:"; grep -E 'PHP (Fatal|Parse)' "$WORK/server.log" | head -5; fi
[ "$FAILED" = 0 ] && echo "All smoke checks passed." || { echo "Smoke checks FAILED."; exit 1; }
