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
            'Could you draw a believable track for a summit that had none? How long did it take?',
            'Could you clean up a messy recorded track without fighting the tools?',
            'Was it clear which tool to use for each job? Where did you get stuck or confused?',
            'Did "Follow trails" follow the path you expected? Where did it go wrong?',
            'Anything you reached for that was missing (a tool from GPX.studio, Gaia GPS, CalTopo...)?',
        ],
        'cases'   => [
            [
                'title'  => 'Draw a track for a summit that has none',
                'steps'  => [
                    'Pick a summit on your dashboard with no GPX track (or add one with + Add Summits).',
                    'Above its map, click Draw a track. The editor opens in its own dark screen.',
                    'Turn on Parking and trailheads (top right of the map) to see where people can park.',
                    'Choose Draw (D), keep "Click points" and "Follow trails" on, and click where you would park.',
                    'Keep clicking along the route up to the summit. The line follows the trails between your clicks.',
                    'Where no trail is mapped, turn Follow trails off, or switch to "Drag to draw" and sketch that part by hand.',
                    'If a part comes out wrong, press Cmd+Z, or use Erase or Fix section on it.',
                    'Check the distance, climb and the elevation profile, then click Save track and Save and exit.',
                ],
                'expect' => 'The summit page now shows your track on the map, and its distance, climb and hike time come from it. Tell us how close it was to the real hike.',
            ],
            [
                'title'  => 'Clean the slop out of a recorded track',
                'steps'  => [
                    'Open a summit whose track is messy: the drive home left on, wandering around on top, GPS jumps, or a wrong turn. Click Edit track.',
                    'Drive home or drive in still recorded: choose Crop (C) and drag the green or red handle on the bar above the elevation profile, like trimming a video. Click Apply crop.',
                    'Wandering around the summit or a wrong turn: choose Erase (E) and scrub over it. Pick how the gap is joined (along trails, straight, or left open).',
                    'A section that cut a corner or jumped: choose Fix section (F), click where it starts and ends, and pick Along trails, Straight line or Draw it myself.',
                    'A whole stretch drawn in the wrong place: choose Move (M), draw a loop around those points and drag them where they belong.',
                    'Single bad points: choose Select (V) and drag them, or select one and press Delete.',
                    'Watch the Track numbers and the history list on the right as you go, then Save track.',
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
                    'On a summit with no track, check that the GPX Track box offers SOTA Maps routes and a place to drop a GPX file straight away.',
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
                    'Try every tool on the left, plus Track tools (reverse, simplify, extend to summit, join pieces, add a GPX file).',
                    'Try undo and redo (Cmd+Z, Shift+Cmd+Z) and clicking steps in the Edit history list.',
                    'Resize the window, hide and show Points, switch between Topo, Street and Satellite.',
                    'You do not need to save anything for this one. Use Cancel when done.',
                ],
                'expect' => 'Nothing breaks, freezes or behaves in a way you did not expect. Anything confusing is worth a note in the feedback box below.',
            ],
        ],
    ],
    [
        'key'     => 'route_discovery',
        'name'    => 'Hiking route auto-discovery',
        'status'  => 'next',
        'summary' => 'Many summits have no recorded track yet. For those, SOTAplanner will look for likely hiking routes on its own. '
                   . 'Starting at the summit, it searches outward along the trails and roads in OpenStreetMap until it reaches a spot you can drive to, '
                   . 'and it also tries every parking lot and trailhead mapped in OpenStreetMap nearby. '
                   . 'Each summit gets up to three possible routes with the starting point, distance, climb and hike time. '
                   . 'Every route carries a probability score: our estimate of how likely it is to be the way people actually go, '
                   . 'based on how often the search kept arriving at that start, whether it is a mapped parking lot or trailhead, '
                   . 'and how it compares with real tracks hikers have recorded on other summits. '
                   . 'When a dirt road might be gated or closed, you will also see where to park on the paved road instead. '
                   . 'You will be able to mark a route as right or wrong, and those votes make the scores better over time. '
                   . 'Map data from OpenStreetMap contributors.',
        'focus'   => [],
        'cases'   => [],
    ],
];
