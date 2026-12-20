# Discovered routes on the summit page: design notes (started 2026-11-24)

Chris's idea (2026-11-24). Trail discovery (BRouter, see `research/trail-discovery-status.md` on branch `brouter-paths`) computes candidate routes for summits with no hike data. When a user adds such a summit to a dashboard, the summit detail page offers the pre-computed routes and lets the user decide what is viable.

## 1. What Chris asked for

1. **Save every route computed, for every summit** (all candidates, not only the top 3), once we trust the discovery results.
2. On `summit_detail.php`, for a summit with discovered routes, show the **top 3 as options**. The user marks which look viable and picks one to use.
3. **"None of these: find more options"**: run a wider or different search for that summit.
4. **"Edit or create my own"**: hand off to the GPX editor (roadmap item "In-site GPX editor") to refine a discovered route or draw a new one.

## 2. Hard rules that apply

- **Nothing discovered is visible to the public before Four Days in May 2027.** Everything sits behind a launch switch in `app_settings` (`discovered_routes_public`, off). Before launch only Admin Mode sees it (beta testers only if Chris says so: they are outside users, so ask first).
- Global scope only; no country-specific data.
- Credit OpenStreetMap contributors (ODbL) wherever routes, parking or trailheads are shown. Routing by BRouter.
- Copy says "Starting Point", "Travel Time", "Dashboard". No emoji; inline SVG icons. No " — " in any text.
- Shared database: tables are additive, created with a `db_migrate_*.php` script. Only one database-changing feature at a time.
- Global GPX library rule: never edit a shared file in place. A chosen or edited route becomes the dashboard's own GPX file.

## 3. Storage (proposal)

Today each test run already saves all candidates per summit in `/home/chrisr069/sota_discovered/runs/<run>/<REF>.json.gz` (route shape with elevation, distance, climb, time, start road type, gate-closed fallback, confidence and reasons). For the real thing:

- **`discovered_routes`**: one row per route. `sota_ref`, `route_no`, `run_id`, `start_lat`, `start_lon`, `start_kind` (paved, dirt, lot, trailhead), `start_name`, `dist_m`, `gain_m`, `time_min`, `confidence`, `rank_shown` (1 to 3, null when not in the top 3), `has_closed_fallback`, `file` (shape), `created_at`.
- **`discovered_summits`**: one row per summit. `sota_ref` (PK), `run_id`, `summit_conf`, `band`, `n_routes`, `status` (found, none), `searched_at`, `settings_json`.
- **Route shapes** stay as gzip files outside the web roots (e.g. `sota_discovered/published/<REF>.json.gz`), served through a PHP endpoint that checks the launch switch or Admin Mode.
- **Publishing**: a Admin Mode action or CLI script copies a finished run into these tables ("publish run N"). A later run for the same summit replaces it; keep the old file for history.
- **`discovered_route_votes`**: `sota_ref`, `route_no`, `callsign`, `planning_group_id`, `verdict` (viable, not_viable, used), `created_at`. This is the ground truth that refits the confidence score (Chris's plan: every user confirmation counts).

## 4. Summit page flow (proposal)

Shown when the summit has discovered routes AND no hike data of its own (no uploaded GPX, no community track). Placed where the GPX / route section is today.

1. **Panel "Possible routes (computer generated, not verified)"**: map with the 3 routes in 3 colors, plus mapped parking and trailheads near each start. One card per route: starting point name or road, distance, climb, hike time, confidence (high / review), "If the dirt road is gated: park at ..." line when there is a fallback.
2. Per card: **Looks viable / Not viable** (vote, saved), and **Use this route**.
3. **Use this route**: writes a GPX file into the dashboard's own GPX folder, inserts a `gpx_tracks` row (source `discovered`), sets the starting point and hike distance, climb and time on the summit, and records a `used` vote. The summit stays flagged "review required" until the user confirms (or uploads a real track).
4. **None of these: find more options**: runs `td_discover()` again for this summit with a wider search (10 or 12 km, rings plus parking, closer probe spacing) or excluding the rejected starts. About 15 to 40 s and up to a few hundred BRouter calls, so: one at a time per user, show a progress counter, rate limit per user per day, results added to the stored routes.
5. **Edit or create my own**: opens the GPX editor with the selected route loaded (or empty, centered on the summit). Until the editor exists, this offers the existing GPX upload and "move the starting point on the map".
6. Summits where discovery found nothing keep today's "Needs Research" state, with a "Search for routes" button (same as step 4).

## 5. Confidence bands for users (decided 2026-11-24)

Recalibrated on runs 11 to 14: high (70+) is right 80% of the time overall (95 to 100% in the US test regions, about 60% in Scotland and Tyrol). Below 70, summits are right about half the time and nothing we have tried separates "medium" from "low". **Chris decided 2026-11-24: keep three levels (high 70+, medium 40 to 69, low under 40).**

**Which 3 routes are shown (Chris, 2026-11-24): no paved rule.** The default pick is `confidence_any`: the top 3 by route confidence, with no paved start forced in. Runs 13 to 18 already used it and new runs will too; the publisher needs no change.

## 6. Build order (suggested)

1. Migration for the 3 tables, publish script, read endpoint gated by Admin Mode / launch switch.
2. Summit page panel with map, cards, votes and "Use this route" (Admin Mode only).
3. "Find more options" (on-demand discovery with limits).
4. "Edit or create my own" placeholder, then the real hook once the GPX editor exists.
5. Admin Mode view of votes; feed votes into the refit script.

## 7. Chris's answers (2026-11-24)

- **Three levels** (High 70+, Medium 40 to 69, Low under 40), not two.
- **Incubate on its own, Admin Mode only** (no beta testers). Chris wants to keep developing the summit page without this feature in the way. Chosen design: a plug-in panel plus a Admin Mode **"Discovery mode"** switch (user chip menu on the summit page, remembered per callsign in `app_settings` as `discovery_mode_<CALLSIGN>`). Switch off = the summit page is exactly as before, even for Admin Mode. A full clone of `summit_detail.php` was rejected (two 3,600-line copies drift apart).
- **"Use this route" fills in the hike data straight away**; the panel shows "Review required" until someone clicks "Looks right".
- **No daily limit decided.** Chris's goal: run discovery on every summit without hike data before Four Days in May, so users normally never call BRouter. "Find more options" (step 3) is for the leftovers; settle its limit when building it.

## 8. What is built (steps 1 and 2, branch `discovered-routes`, staging slot B, 2026-11-24)

- **Tables** (`db_migrate_discovered.php`, run 2026-11-24 after a database backup, deleted from the server): `discovered_summits`, `discovered_routes` (every candidate, `rank_shown` 1 to 3 for the shown ones), `discovered_route_votes` (`verdict` viable / not_viable / used / confirmed, with `run_id` + `route_no` + start point so votes survive a republish). Launch switch `discovered_routes_public` created as `0`.
- **`discovered_routes_lib.php`**: switches (`dr_public`, `dr_can_see`, `dr_mode_on`, `dr_panel_on`, `dr_menu_link`), own run file reader (never edits trail discovery), `dr_publish_run()`, `dr_render_panel()`, `dr_summit_payload()`, `dr_votes()`, `dr_route_gpx()`.
- **`discovered_publish.php`**: Admin Mode page listing trail discovery runs with "Publish run N"; also CLI `php discovered_publish.php --run=N` for big runs. Writes slim copies to `sota_discovered/published/<REF>.json.gz` (about 14 KB per summit). Runs 11 to 14 published (457 summits, 4,905 routes).
- **`discovered_routes.php`**: gated endpoint (Admin Mode or launch switch): GET routes + votes + mapped parking within 600 m of each start; POST vote / use / confirm (use and confirm need the summit on the current dashboard); `?action=mode` switch.
- **Panel** (`dr_ui.js`, `dr_ui.css`): since 2026-11-24 (Chris: no separate map) the routes are drawn on the summit page's main map (`window.summitMap`, set right after the map is created in `summit_detail.php`), so the Street / Topo / Satellite buttons, expand and every other map layer still work: 3 colored routes (purple, blue, green, chosen to stand apart from the brown community track), numbered starts, dashed gate-closed fallback with square marker, dashed off-trail finish, P / T parking and trailheads. Hovering a card or a route line highlights that route (thicker, full color) and fades the others and the brown track, like Multi-Activate; clicking a card zooms the map to that route and keeps it highlighted. 3 cards (start, round trip distance, climb, hike time with the dashboard's pace, warnings, level, "Why this score" for Admin Mode), Looks viable / Not viable toggles with counts, Use this route with an inline confirm. "Find more options" and "Edit or create my own" are shown disabled.
- **Summit page hooks** (3 lines in `summit_detail.php`): the `require_once`, `dr_menu_link()` in the user chip, `dr_render_panel()` just above the map.
- **"Use this route"**: writes `gpx_files/disc_<summit>_grp<group>_<time>.gpx` (route only, ascent, summit point appended for an off-trail finish), replaces the dashboard's `gpx_tracks` row (an older discovered file is deleted; uploads and library files are never deleted), sets starting point, round trip distance and climb, `gpx_source = 'discovered'`, records a `used` vote, logs to the summit change history.
- **Beta Features page (Chris, 2026-11-24):** listed under "Coming next" in `beta_features_list.php` as "Suggested routes for summits with no track" (a preview text only; the feature itself stays Admin Mode only).
- **Start next to a mapped lot (Chris, 2026-11-24, Waterman W6/CT-012 route 3):** the start was the picnic area at the end of a dirt track, while the mapped lot "FEE AREA" 206 m away is where the community track starts. Cause: trail discovery's dedupe merges the lot route into the slightly quicker picnic area route ("cause (c)" in the trail discovery handoff). Fixed by DEV-A on `brouter-paths` (2026-11-24, not yet on production): a mapped lot within 400 m of a quicker start whose walk joins it now becomes that start. Saved runs 11 to 16 need a re-search (not a rescore); Republished 2026-11-24 from the fresh runs 17 (W6/CT) and 18 (W4C/WM); Waterman now shows "Parking: FEE AREA" as Route 2, about 26 m from the community start. Published now: runs 17, 18, 13 (GM/SS), 14 (OE/TI). Meanwhile the card says "Mapped parking (name) N m from this starting point, not on the route" (`near_lot`, any unrestricted lot or trailhead 40 to 500 m from a road start).
- After launch the panel is meant only for summits with no hike data of their own; in Discovery mode Admin Mode sees it on every published summit (the test summits all have community tracks).
- **Edit in the GPX editor (step 4, built 2026-12-12, slot B):** each route card has "Edit in the GPX editor" (`gpx_editor.php?id=N&new=1&disc=<run>-<route_no>`, beta gate `canSeeBeta()`, Admin Mode passes). The editor page loads the route with `dr_editor_route()` (only while that run is the published one for the summit; off-trail finish included via `dr_route_points()`, shared with `dr_route_gpx()`), opens it as an unsaved track (Save works without changes) with the track in use as the brown guide, and saves it as the dashboard's own edited track (default name "Discovered route N, edited"; the old track stays in the dropdown). The bottom "Edit or create my own" is now "Draw my own" (empty editor). Not done: saving an edited discovered route records no vote, so it does not feed the confidence refit yet.
- **Find routes page (step 3, built 2026-12-13, slot B; Chris: "a new page that loads and re-runs the auto discovery function"):** `find_routes.php` + `find_routes.js`, opened from the GPX box's Add panel ("Find routes automatically", shown when `dr_panel_on()`) and from the panel's "Find more options". Runs `td_discover()` live (about 15 s at the defaults) and lists every route, best Usual start first, with the 3 picks in color and "On the summit page" marked; settings to re-run with: search distance (4 to 12 km), start from (roads and parking / parking only / roads only), search detail (probe spacing), paths (BRouter profile); sort and filters in the browser. The latest search per user and summit is saved as `sota_discovered/live/<summit>_<CALLSIGN>.json.gz` and shown again for an hour; one search at a time per user (lock file), no hourly limit yet (add one before launch). "Use this route" saves through `ge_save()` (track history keeps the old track, hike data and start follow) and records a `used` vote with `run_id` 0; "Edit in the GPX editor" uses `disc=live-N` (`dr_editor_live_route()`).
- **Map check and Usual start (2026-12-13):** each card shows Map check (`dr_map_check()`) and the score renamed "Usual start" (`DRUI` helpers at the top of `dr_ui.js`, shared with the Find routes page). The panel's "Use this route" now keeps the old track in the track box list (`ge_history_note_current()` / `ge_history_add()`) and no longer deletes an older discovered file.
- **Before beta (2026-12-20, Chris: "throw those fixes in and lets test it a bit more before rolling out to beta testers"):**
  - **Beta switch** `discovered_routes_beta` in `app_settings` (button on `discovered_publish.php`; off). When on, `dr_beta_user()` (beta tester, `isBetaTester()`) gets `dr_can_see()` and `dr_panel_on()`: Find routes on every summit, the panel only on summits with no hike data of their own, tagged "Beta" (`dr_tag_html()`). To open it to testers: turn the switch on AND set `discovered_routes` to `'testing'` (with `since`) in `beta_features_list.php` (test cases already written there; it replaced the two old "next" entries).
  - **Hourly limit:** 10 Find routes searches per user per hour (`FR_RUNS_PER_HOUR`, `live/<CALLSIGN>.runs.json`), Admin Mode exempt. Not exercised yet (Admin Mode is exempt).
  - **Order:** `dr_sort_routes()` puts unranked dirt drive-ups (`td_unranked()`) after the real hikes in the panel (at publish) and on Find routes, so a maybe-gated road is never Route 1 (Mt. Carmel W1/HH-002, Howe Mtn W1/CB-007).
  - **Words, no numbers:** "Usual start: likely / maybe" and "Less common start" (grey); summit line "One of these is probably / may be the usual start" or "Not sure any of these is..."; the percentage only in Admin Mode ("Why this rating" and next to the summit line). Colored status dot before each route name = Map check.
  - **Connecticut, every summit (run 27, published):** 20 of 20 got routes; 8 have a mapped path to the top on every route, 9 none (red dots, 170 to 570 m off trail); Peak Mtn W1/MR-003 (the one with a community track) matched, our start 15 m from theirs.
  - **Bug found by the end to end test:** `ge_save()` calls `summit_log_event()` but `gpx_edit_lib.php` did not load `summit_changelog_lib.php`, so Use this route on Find routes saved the track and then crashed. `gpx_edit_lib.php` now loads it itself. Tested on a temporary Higby Mtn on "test dashboard for cr" (summit and test vote deleted afterward).
- **Beta cohort plan (Chris, 2026-12-20):** before opening it to testers, run trail discovery on every summit with no GPX track on a beta tester's dashboard, so testers get the real experience: such summits show a blue **VERIFY** pill on the dashboard; the summit page offers the top 3; "See all routes found" opens Find routes; or "None of these work".
  - **Count (2026-12-20):** 12 testers (KI6CR included), 34 dashboards, 2,265 summit rows, 1,392 with no GPX track = 1,193 distinct summits, 18 already published, **1,175 searched in run 28** (LA 804, mostly LB8VA; W6 139; HB 81; SM 54; I 47; about 50 elsewhere). Runner: `/home/chrisr069/td_beta_run.sh 28` (one `td_beta_run.php --ref` process per summit with a 5 minute cap, Norway last, slot B code; rerunning it resumes; log `td_beta_run.log`). When the list is done it publishes run 28 itself (`dr_publish_run`) and deletes its own scripts; delete the logs afterward.
  - **Alpine summits hung the first try (2026-12-20):** in the high Alps BRouter spends its full 60 s on each probe it cannot route, so HB/BE-001 (Finsteraarhorn) ran 30+ minutes. `TD_SEARCH_BUDGET` (90 s) now stops starting ring and lot routes after that (`td_route_many(..., $deadline)`), keeps what was found and sets `stats.cut_short`; such summits take about 110 s, glaciated peaks end as "none". Normal summits unchanged (HB/BE-003 16 s).
  - **Review fixes (2026-12-20):** Find routes opens on the published routes (saved as the user's live search, `precomputed`) instead of searching again; a search counts toward the hourly limit only when it worked; the limit was checked as tester KO6MZB (11th search refused with "Try again in 10 min"); VERIFY also covers route members hidden by a filter; the switches are read on the page's own DB connection (`dr_db()`).
  - **VERIFY is worked out, never stored** (`dr_verify_ids()`, `index.php` status cell): production shares the database and has no such status. Shown while `dr_panel_on()`, for summits with no track and no hand-entered distance whose published routes were found, unless this dashboard has a `used` or `none_viable` vote for the summit; never over "Activated this year". Style `.badge-verify` (solid blue).
  - **"None of these work"** (panel, `discovered_routes.php` action `none` / `none_undo`): one `none_viable` row per dashboard (`route_no` -1), logged to the summit change history, Undo in the panel notice. "Find more options" is now "See all routes found".
