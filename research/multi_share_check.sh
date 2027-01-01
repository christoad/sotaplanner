#!/bin/bash
# Checks who can open Multi-Activate routes (multi_share_resolve() in invite_lib.php, 2026-12-12).
# Run before and after any change to that code:
#   bash research/multi_share_check.sh [slot] [old_route_id]
# slot: a, b or c (default c), or "" for the plain staging site. old_route_id: a route saved
# before 2026-12-12 (default 93), whose ?id= link must still open for guests.
# Signs in to the slot with Developer access as KI6CR, saves a test route from the first two
# summits on the dashboard (shared live database), runs the checks, then deletes the route.
# Exits 1 if any check fails.
set -u
slot=${1-c}; old=${2-93}
B="https://christopherreddick.com/sotaplanner${slot:+-$slot}"
T=$(mktemp -d)
u=$(awk -F': *' 'NR==1{print $2}' ~/.ssh/sota_staging_login.txt | tr -d '\r\n')
p=$(awk 'NR==2{sub(/^[^:]*: */,""); print}' ~/.ssh/sota_staging_login.txt | tr -d '\r\n')
printf 'user = "%s:%s"\n' "$u" "$p" > "$T/auth"; chmod 600 "$T/auth"   # keeps the password out of ps

c() { curl -s -K "$T/auth" -H "Referer: $B/index.php" -H "Sec-Fetch-Site: same-origin" "$@"; }
code() { c "${@:2}" -o "$T/page" -w '%{http_code}' "$B/$1"; }
loc() { c "${@:2}" -o /dev/null -D - "$B/$1" | grep -i '^location:' | tr -d '\r' | sed 's/^[Ll]ocation: //; s/&.*//'; }
fail=0
check() { if [ "$2" = "$3" ]; then echo "ok   $1"; else echo "FAIL $1 (expected '$3', got '$2')"; fail=1; fi; }

mid=''
cleanup() {
    [ -n "$mid" ] && c -b "$T/jar" --data "multi_ids=$mid" "$B/bulk_delete_summits.php" | grep -q '"deleted_multis":1' \
        && echo "ok   test route $mid deleted" || { [ -n "$mid" ] && echo "FAIL could not delete test route $mid, delete it by hand"; }
    rm -rf "$T"
}
trap cleanup EXIT

# Sign in (member)
c -c "$T/jar" -o /dev/null "$B/login.php"
c -c "$T/jar" -b "$T/jar" -o /dev/null --data 'callsign=KI6CR&dev_login=1' "$B/login.php"
c -b "$T/jar" -o "$T/idx" "$B/index.php"
g=$(grep -o 'CURRENT_GROUP_ID = [0-9]*' "$T/idx" | grep -o '[0-9]*$')
ids=$(grep -o 'data-summit-id="[0-9]*"' "$T/idx" | grep -o '[0-9]*' | awk '!s[$0]++' | head -2 | paste -sd, -)
[ -n "$g" ] && [ -n "$ids" ] || { echo "FAIL could not sign in or read the dashboard"; exit 1; }

# Save a test route and read its share link
c -b "$T/jar" -L -o "$T/route" "$B/multi_activate.php?ids=$ids&group=$g"
mid=$(grep -o 'name="multi_id" value="[0-9]*"' "$T/route" | head -1 | grep -o '[0-9]*')
tok=$(grep -o 'multi_activate.php?t=[0-9a-z]*' "$T/route" | head -1 | sed 's/.*t=//')
[ -n "$mid" ] || { echo "FAIL no test route was saved"; exit 1; }
check "share link has an 8 character code" "$(echo "$tok" | grep -cE '^[0-9a-z]{8}$')" 1

# Guests
check "guest, new route by code: opens"          "$(code "multi_activate.php?t=$tok")" 200
check "guest, new route by code: Save button"    "$(grep -c "multi_add_to_dashboard.php?t=$tok" "$T/page")" 2
check "guest, new route by number: refused"      "$(code "multi_activate.php?id=$mid")" 404
check "guest, refused page explains why"         "$(grep -c "only works for the route" "$T/page")" 1
check "guest, address bar copy: refused"         "$(code "multi_activate.php?id=$mid&ids=$ids&bk=1&group=$g")" 404
check "guest, made-up code: refused"             "$(code "multi_activate.php?t=zzzzzzzz")" 404
check "guest, save new route by number: refused" "$(loc "multi_add_to_dashboard.php?id=$mid")" login.php
check "guest, login on new route by number: refused" "$(loc "multi_login.php?id=$mid")" login.php
check "guest, old route $old by number: opens"   "$(code "multi_activate.php?id=$old")" 200
check "guest, old route $old: Save button"       "$(grep -c 'multi_add_to_dashboard.php?' "$T/page")" 2

# Member
check "member, new route by number: editable"    "$(loc "multi_activate.php?id=$mid" -b "$T/jar")" "multi_activate.php?id=$mid"
check "member, new route by code: editable"      "$(loc "multi_activate.php?t=$tok" -b "$T/jar")" "multi_activate.php?id=$mid"

exit $fail
