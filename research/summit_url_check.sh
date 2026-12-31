#!/bin/bash
# Checks the one-address-per-summit links (/summits/W6/SD-459, summit_route.php and summitUrl(), 2026-12-28).
# Run before and after any change to that code:
#   bash research/summit_url_check.sh [slot] [ref] [dashboard1] [copy1] [dashboard2] [copy2]
# slot: a, b or c (default a), or "" for the plain staging site.
# ref and the four numbers: a summit that sits on two of KI6CR's dashboards, and its summit id on each
# (default EI/IE-002: dashboard 29 = summit 411, dashboard 71 = summit 1351).
# Signs in with Developer access as KI6CR. Writes nothing: the one save it tries is an empty
# Advisory Notice, which is refused before anything is stored. Exits 1 if any check fails.
set -u
slot=${1-a}; ref=${2-EI/IE-002}; d1=${3-29}; s1=${4-411}; d2=${5-71}; s2=${6-1351}
B="https://christopherreddick.com/sotaplanner${slot:+-$slot}"
P="/sotaplanner${slot:+-$slot}"
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
u=$(awk -F': *' 'NR==1{print $2}' ~/.ssh/sota_staging_login.txt | tr -d '\r\n')
p=$(awk 'NR==2{sub(/^[^:]*: */,""); print}' ~/.ssh/sota_staging_login.txt | tr -d '\r\n')
printf 'user = "%s:%s"\n' "$u" "$p" > "$T/auth"; chmod 600 "$T/auth"   # keeps the password out of ps

c() { curl -s -K "$T/auth" -H "Referer: $B/index.php" -H "Sec-Fetch-Site: same-origin" "$@"; }
code() { c "${@:2}" -o "$T/page" -w '%{http_code}' "$B/$1"; }
loc() { c "${@:2}" -o /dev/null -D - "$B/$1" | grep -i '^location:' | tr -d '\r' | sed 's/^[Ll]ocation: //'; }
copy() { c -b "$T/jar" -c "$T/jar" "$B/$1" | grep -o 'action="summit_detail.php?id=[0-9]*"' | head -1 | grep -o '[0-9]*'; }
fail=0
check() { if [ "$2" = "$3" ]; then echo "ok   $1"; else echo "FAIL $1 (expected '$3', got '$2')"; fail=1; fi; }
up=$(echo "$ref" | tr a-z A-Z); low=$(echo "$ref" | tr A-Z a-z)

# Signed out
check "guest, new address: public page"            "$(code "summits/W7O/NC-001")" 200
check "guest, public page has Save this summit"    "$(grep -c 'Save this summit' "$T/page" | tr -d ' ' | sed 's/^[1-9][0-9]*$/yes/')" yes
check "guest, lower case and short number work"    "$(code "summits/w7o/nc-1")" 200
check "guest, unknown summit: not found"           "$(code "summits/W6/ZZ-999")" 404
check "guest, old /s/ link forwards"               "$(loc "s/w7o-nc-001")" "$P/summits/W7O/NC-001"
check "guest, old summit_share.php link forwards"  "$(loc "summit_share.php?s=w7o-nc-001")" "$P/summits/W7O/NC-001"
check "guest, old summit page link: public page"   "$(loc "summit_detail.php?id=$s2")" "$P/summits/$up"

# Signed in as KI6CR
c -c "$T/jar" -o /dev/null "$B/login.php"
c -c "$T/jar" -b "$T/jar" -o /dev/null --data 'callsign=KI6CR&dev_login=1' "$B/login.php"
[ -n "$(copy "summits/$up?dashboard=$d1")" ] || { echo "FAIL could not sign in"; exit 1; }
check "member, ?dashboard=$d1 opens that copy"     "$(copy "summits/$up?dashboard=$d1")" "$s1"
check "member, no ?dashboard: current dashboard"    "$(copy "summits/$low")" "$s1"
check "member, ?dashboard=$d2 opens that copy"     "$(copy "summits/$up?dashboard=$d2")" "$s2"
check "member, old link, current dashboard: clean"  "$(loc "summit_detail.php?id=$s2&saved=1" -b "$T/jar")" "$P/summits/$up?saved=1"
check "member, old link, other dashboard: names it" "$(loc "summit_detail.php?id=$s1" -b "$T/jar")" "$P/summits/$up?dashboard=$d1"
check "member, save goes back with message and #"   "$(loc "summit_detail.php?id=$s2" -b "$T/jar" --data 'add_advisory=1&advisory_level=caution&advisory_message=')" \
      "$P/summits/$up?advisory_error=Type+a+message+for+the+notice.#advisory-form"
check "member, summit not on any dashboard: public" "$(c -b "$T/jar" "$B/summits/W7O/NC-001" | grep -c 'Save this summit' | sed 's/^[1-9][0-9]*$/yes/')" yes
exit $fail
