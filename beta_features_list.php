<?php
/**
 * What beta testers see on beta.php. Edit this list when a feature enters or leaves beta.
 *
 * status:  'testing'  live for testers now, shown with its test cases
 *          'next'     coming soon, shown as a short preview (no test cases needed)
 *          'public'   graduated to everyone; drop it from the list (or keep briefly as a thank-you)
 * since:   date it opened to testers (YYYY-MM-DD), for 'testing'
 * where:   ['text' => 'button label', 'url' => 'page.php'] where testers start, optional
 * video:   ['youtube' => '<video id>', 'title' => '...'], optional walkthrough shown under the summary
 * focus:   what we most want to hear about (short bullets)
 * cases:   specific test cases: title, steps (list), expect (what should happen)
 *
 * The real feature code must also check canSeeBeta() so only testers (and Admin Mode) get it.
 * User-facing text: no spaced em dashes, no emoji.
 */
return [
    [
        'key'     => 'gpx_editor',
        'name'    => 'GPX editor',
        'status'  => 'testing',
        'since'   => '2026-11-29',
        'summary' => 'Fix a summit\'s track right inside SOTAplanner: trim the drive home off the end, erase a wrong turn, re-route a bad section, '
                   . 'or draw a track where none exists, following the trails on the map. Saving changes the track on your dashboard, '
                   . 'and the track as it was before is kept, so you can always put it back. Your edit is also offered to every SOTAplanner user '
                   . 'who has that summit (under + Add in the GPX Track box), so one good cleanup helps everyone.',
        'video'   => ['youtube' => 'XiXaAilf23I', 'title' => 'Watch the walkthrough: the GPX editor in action'],
        'where'   => ['text' => 'Open your dashboard', 'url' => 'index.php'],
        'focus'   => [
            'Could you clean up a messy recorded track without fighting the tools?',
            'Was it clear which tool to use for each job? Where did you get stuck or confused?',
            'When you erased something, which way of joining the gap did you pick (along trails, straight line, or a gap), and did it come out right?',
            'Anything you reached for that was missing (a tool from GPX.studio, Gaia GPS, CalTopo...)?',
            'If you tried Draw: did the line follow the trail you expected? Where did it go wrong?',
        ],
        'cases'   => [
            [
                'title'  => 'Clean the slop out of a recorded track',
                'steps'  => [
                    'Open one of your own summits that has a recorded track, ideally a messy one: the drive home left on, a walk around on top, GPS jumps, or a wrong turn. Click Edit track above the map.',
                    'Select (V): drag a single track point somewhere else, then press Cmd+Z. Did undo put it back?',
                    'Move (M): draw a loop around a group of points and drag them together. Undo again.',
                    'Erase (E): set the eraser size, pick how the gap is joined (straight line, along trails, or leave a gap), then scrub over a side trip or a wander on top.',
                    'Fix section (F): click the first and last point of a bad stretch, like a little loop, and pick Along trails, Straight line or Draw it myself.',
                    'Crop (C): if the recording runs on in the car, drag the green or red handle on the bar above the elevation profile, like trimming a video (or click the track where it should end), and click Apply crop.',
                    'Watch the distance and climb in the Track card (top right of the map) and the Edit history as you go, then click Save track.',
                ],
                'expect' => 'The cleaned track replaces the old one on the summit page, with a shorter, more believable distance and climb. The old track is still in the summit\'s track list.',
            ],
            [
                'title'  => 'Switch tracks and put the original back',
                'steps'  => [
                    'On a summit you saved an edit for, scroll to the GPX Track box and open the "Track in use" dropdown.',
                    'Pick the original track. It shows as a dashed purple line on the map so you can compare it with your edit.',
                    'Click Use this track.',
                    'Then pick your edited one from the dropdown and click Use this track again.',
                    'Click + Add at the top of the GPX Track box, click a SOTA Maps route to see it on the map, and click Use this route.',
                    'Give the track in use a name with Name it (for example "Gate open" for a road that closes in winter).',
                    'On a summit another tester has edited, open + Add and look under "Edited by SOTAplanner users". Preview their edit and try Use this track.',
                ],
                'expect' => 'Each switch changes the distance, climb and hike time on the page, and nothing is lost: every track you have used stays in the dropdown, and a name you gave shows first.',
            ],
            [
                'title'  => 'Bail out without saving',
                'steps'  => [
                    'Open the editor on any track and make a few changes.',
                    'Click Cancel at the top right (or the SOTAplanner logo).',
                    'Choose Discard changes.',
                ],
                'expect' => 'You are asked first, and after discarding, the summit\'s track is exactly as it was.',
            ],
            [
                'title'  => 'Mess around',
                'steps'  => [
                    'Try every tool on the left, plus Track tools at the bottom (reverse direction, simplify, extend to summit, join pieces, add a GPX file).',
                    'Try undo and redo (Cmd+Z, Shift+Cmd+Z) and clicking steps in the Edit history list.',
                    'Resize the window, hide and show Points, switch between Topo, Street and Satellite.',
                    'You do not need to save anything for this one. Use Cancel when done.',
                ],
                'expect' => 'Nothing breaks, freezes or behaves in a way you did not expect. Anything confusing is worth a note in the feedback box below.',
            ],
            [
                'title'  => 'Draw a track from scratch',
                'steps'  => [
                    'One or two summits is plenty: there is no need to draw tracks for every summit without one, since smarter tools for that are on the way.',
                    'Pick a summit on your dashboard with no GPX track (or add one with + Add Summits). On a summit with no track, the GPX Track box offers SOTA Maps routes and a place to drop a file first; check those, then above the map click Draw a track.',
                    'Turn on Parking and trailheads (top left of the map) to see where people can park.',
                    'Choose Draw (D), keep "Click points" and "Follow trails" on, and click where you would park.',
                    'Keep clicking along the route up to the summit. You do not need to be precise: the line follows the trails between your clicks. Press Esc when you reach the top.',
                    'Where no trail is mapped, turn Follow trails off, or switch to "Drag to draw" and sketch that part by hand.',
                    'Check the distance, climb and the elevation profile, then click Save track and Save and exit.',
                ],
                'expect' => 'The summit page now shows your track on the map, and its distance, climb and hike time come from it. Tell us how close it was to the real hike.',
            ],
        ],
    ],
    [
        // Status 'next' until Chris opens it to testers: then set 'testing' and 'since' here AND turn on the beta switch
        // (discovered_publish.php, Admin Mode). Testers cannot see Find routes or the panel while that switch is off.
        'key'     => 'discovered_routes',
        'name'    => 'Discover routes',
        'status'  => 'next',
        'summary' => 'Many summits have no recorded track yet. SOTAplanner can now look for hiking routes on its own: it searches the trails and roads '
                   . 'in OpenStreetMap from the summit down to every spot you could drive to, and from every parking lot and trailhead mapped nearby. '
                   . 'Each route shows its starting point, distance, climb and hike time, a Map check (is there mapped parking, a road a car can reach, '
                   . 'and a path all the way to the top) and how likely it is to be where people usually start. Change the search and run it again, '
                   . 'pick the route that looks right, and use it for your dashboard or fix it up in the GPX editor. Computer generated, not verified: '
                   . 'your votes and picks teach it what is right. Map data from OpenStreetMap contributors.',
        'where'   => ['text' => 'Open your dashboard', 'url' => 'index.php'],
        'focus'   => [
            'On summits you know: did one of the routes start where you would park? If not, how far off was it?',
            'Did the Map check dot (green, amber, red) match what you know about the road and the trail?',
            'Was anything confusing: the search settings, the words on the route cards, the map?',
            'Did a route ever look fine here but would not work in real life (gate, private land, no trail)? Tell us which summit.',
        ],
        'cases'   => [
            [
                'title'  => 'Find routes for a summit you know',
                'steps'  => [
                    'Open a summit on your dashboard that you have hiked. In the GPX Track box, click + Add, then Auto-Discover routes.',
                    'Wait for the search (about 15 to 25 seconds). Every route found is listed, best first, with the top 3 in color on the map.',
                    'Hover or tap a route to highlight it on the map. Open "Map check" and "Why this rating" on a few routes.',
                    'Try the sort (Shortest hike, Least climb, Map check) and the two filters.',
                    'Change Search distance or Start from and click Run search again.',
                ],
                'expect' => 'One of the routes starts where you would actually park, or you can tell us why none does.',
            ],
            [
                'title'  => 'Use a found route, then put your old track back',
                'steps'  => [
                    'On the Find routes page, pick the best route and click Use this route, then confirm.',
                    'Back on the summit page, check the track on the map and the distance, climb and hike time.',
                    'Open the "Track in use" dropdown in the GPX Track box, pick the track you had before, and click Use this track.',
                ],
                'expect' => 'The found route fills in the hike data, and your old track comes back exactly as it was.',
            ],
            [
                'title'  => 'Fix a found route in the GPX editor',
                'steps'  => [
                    'On the Find routes page, click Edit in the GPX editor under a route that is almost right.',
                    'Fix the part that is wrong (Fix section or Draw), then Save track.',
                ],
                'expect' => 'Your fixed route becomes the track on your dashboard; the old one stays in the track list.',
            ],
            [
                'title'  => 'A summit with no track: the Possible routes panel',
                'steps'  => [
                    'Open a summit with no track and no hike data of its own that has routes found ahead of time (summits that were on a tester dashboard on December 20, 2026, with no GPX track).',
                    'Above the map, the Possible routes panel shows up to 3 routes. Mark each one Looks viable or Not viable.',
                ],
                'expect' => 'Your votes are counted on each card. Use this route fills in the hike data.',
            ],
            [
                'title'  => 'Discover routes for a summit you just added',
                'steps'  => [
                    'Add a summit with no GPX track to your dashboard (one nobody has recorded a track for).',
                    'Open it. The GPX Track box says No GPX routes available. Click Auto-Discover routes and watch the search run.',
                    'When it finishes, the top 3 routes show above the map. Mark any that would not work as Not viable (the tile turns grey).',
                    'If none of the 3 work, click See all routes found and pick one from the full list; otherwise click Use this route on the best one.',
                ],
                'expect' => 'The search finds routes for the new summit, and the one you pick becomes its track with distance, climb and hike time filled in.',
            ],
        ],
    ],
];
