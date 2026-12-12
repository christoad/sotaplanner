<?php
/**
 * Privacy Policy (public). Drafted 2026-12-01 from the legal review.
 * Keep it true: when a feature starts collecting or sharing something new (a new table with callsigns,
 * a new outside service the browser loads, a new cookie or browser storage key), update this page.
 * Shared layout: legal_page_lib.php. No spaced dashes in the wording (Chris's writing rule).
 */
require_once 'config.php';
session_start();
session_write_close();
require_once 'legal_page_lib.php';

legal_page_start('Privacy Policy', 'December 1, 2026',
    'SOTAplanner collects as little as it can. There are no ads, no analytics and no tracking, and we never sell or rent anyone\'s information. This page explains what we keep, why, who else sees it, and how to have it changed or deleted.');

legal_toc([
    'who'       => 'Who is responsible',
    'collect'   => 'What we collect',
    'public'    => 'What other people can see',
    'services'  => 'Outside services',
    'cookies'   => 'Cookies and browser storage',
    'why'       => 'Why we use it (legal bases)',
    'keep'      => 'How long we keep it',
    'rights'    => 'Your choices and rights',
    'where'     => 'Where it is stored',
    'children'  => 'Children',
    'security'  => 'Security',
    'changes'   => 'Changes and contact',
]);
?>

<section class="legal-section" id="who">
  <h2>1. Who is responsible</h2>
  <p>SOTAplanner is a free, non-commercial hobby project run by Chris Reddick, KI6CR, in California, USA. He decides how SOTAplanner uses personal information (in EU and UK terms, he is the "controller"). Contact: <?= legal_mail_link() ?>.</p>
</section>

<section class="legal-section" id="collect">
  <h2>2. What we collect</h2>
  <h3>When you sign in</h3>
  <p>You sign in with your SOTA account. SOTA tells us your <strong>callsign</strong> and your <strong>SOTA account number</strong>. We never see your SOTA password, and SOTA does not give us your name or email address. The sign-in keys SOTA issues are kept only for your current session.</p>

  <h3>What you add</h3>
  <ul>
    <li><strong>Dashboards:</strong> names, settings, and the callsigns of the members you add.</li>
    <li><strong>Starting addresses:</strong> the addresses you enter and the map coordinates found for them, used to work out travel times.</li>
    <li><strong>Summit research:</strong> notes, links, hike data, starting points, status and activation history.</li>
    <li><strong>Planned activations:</strong> date, times, the callsigns taking part, your message, travel notes and any live tracking link you add (for example an inReach or SPOT page).</li>
    <li><strong>GPX tracks</strong> you upload or edit. A track recorded by a GPS device can include the times and places you were.</li>
    <li><strong>Multi-Activate routes</strong> and their settings.</li>
    <li><strong>Community contributions:</strong> Advisory Notices, community notes, alternate start pins, votes and shared tracks, stored with your callsign.</li>
    <li><strong>Beta testers only:</strong> an email address you give us so we can tell you about new features, and the feedback you send (with the browser type you sent it from).</li>
  </ul>
  <p>Please do not put sensitive information (health details, other people's private details) into notes or messages.</p>

  <h3>Collected automatically</h3>
  <ul>
    <li><strong>Activity log:</strong> a record of actions such as signing in, adding a summit or scheduling an activation, with your callsign and your <strong>IP address</strong>. We use it to keep the site secure and fix problems. IP addresses are erased after 90 days; the rest of the record stays as part of the dashboard's history.</li>
    <li><strong>Visit counts:</strong> which callsigns used the site on which days, so we can see how many people use it. No page-by-page tracking.</li>
    <li><strong>Server logs:</strong> our web host keeps standard logs (IP address, page requested, browser type, time) for security and troubleshooting.</li>
  </ul>

  <h3>Guests on an invitation page</h3>
  <p>If you open an activation invite and type your own address to see your travel times, that address is sent to Google to calculate the drive. We do not save it.</p>
</section>

<section class="legal-section" id="public">
  <h2>3. What other people can see</h2>
  <ul>
    <li><strong>Dashboards are private</strong> to the owner and the members the owner adds.</li>
    <li><strong>Community contributions</strong> (Advisory Notices, community notes, alternate start pins, tracks you choose to share) are visible to every signed-in user, with your callsign. Advisory Notices also appear on public summit pages.</li>
    <li><strong>Links you share</strong> can be opened by anyone who has the link: activation invites (date, times, callsigns, your message and any tracking link), shared Multi-Activate routes (your starting address is hidden) and public summit pages. Invitation links are long random links that cannot be guessed, but anyone you forward one to can open it, so share them with care.</li>
  </ul>
</section>

<section class="legal-section" id="services">
  <h2>4. Outside services</h2>
  <p>We use a small number of services to run the site. We share only what each one needs:</p>
  <ul>
    <li><strong>DreamHost</strong> (USA) hosts the website and its database.</li>
    <li><strong>SOTA</strong> runs the sign-in.</li>
    <li><strong>Google Maps Platform</strong> receives the addresses you enter and the places you ask about, to find coordinates and travel times. On the Search by Area tab and the About page your browser also loads a Google map directly. See the <a href="https://policies.google.com/privacy" target="_blank" rel="noopener">Google Privacy Policy</a>.</li>
    <li><strong>Our trail routing server</strong> (run by us on Amazon Web Services) receives map coordinates only, never names or callsigns.</li>
  </ul>
  <p>When you look at a map or a forecast, <strong>your browser</strong> loads map pictures and weather directly from these providers, which then see your IP address and the area you are looking at, as with any website that shows their content: OpenStreetMap, OpenTopoMap, Esri (satellite and cell coverage layers), Waymarked Trails and Open-Meteo. The Beta Features page shows a YouTube video in privacy-enhanced mode, which loads only on that page.</p>
  <p>Fonts and code libraries are served from our own server, so your browser does not contact Google Fonts or code hosting sites. Radio interference data from Summit RFI by KM6AM is fetched by our server, so your browser does not contact his.</p>
  <p>We do not sell or rent personal information, and we do not share it for advertising. We would only disclose it if the law required us to, or to protect someone's safety.</p>
</section>

<section class="legal-section" id="cookies">
  <h2>5. Cookies and browser storage</h2>
  <p>SOTAplanner uses only what the site needs to work and to remember choices you make. There are no advertising, analytics or tracking cookies, so we do not show a cookie banner.</p>
  <div class="legal-table-wrap">
  <table class="legal-table">
    <thead><tr><th>Name</th><th>What it does</th><th>How long</th></tr></thead>
    <tbody>
      <tr><td><code>PHPSESSID</code></td><td>Keeps you signed in and protects forms.</td><td>24 hours, or until you sign out</td></tr>
      <tr><td><code>sota_default_group</code></td><td>Remembers which dashboard to open.</td><td>1 year</td></tr>
      <tr><td><code>sota_default_address_&lt;number&gt;</code></td><td>Remembers the starting address you picked for a dashboard.</td><td>1 year</td></tr>
      <tr><td>Browser storage (<code>sota_dash_view</code>, <code>sota_dash_base</code>, <code>sota_share_act_min</code>, <code>sota_tour_pending</code>, <code>ge_info_min</code> and similar)</td><td>Display choices such as list or map view, folded panels, the welcome tour, and the beta test checklist. Stays in your browser and is not sent to us.</td><td>Until you clear it</td></tr>
    </tbody>
  </table>
  </div>
  <p>Google Maps (Search by Area tab and About page) and YouTube (Beta Features page) may store their own data in your browser when their content loads. You can clear cookies and browser storage at any time in your browser settings; you will then need to sign in again.</p>
</section>

<section class="legal-section" id="why">
  <h2>6. Why we use it (legal bases)</h2>
  <p>For visitors in the European Union, the United Kingdom and similar places, we rely on these legal bases:</p>
  <ul>
    <li><strong>Providing the service you asked for:</strong> your account, dashboards, plans, tracks and shared links.</li>
    <li><strong>Legitimate interests:</strong> keeping the site secure and working, preventing misuse, understanding how much it is used, and showing community safety notices to other activators. We have weighed these against your privacy and keep the data to a minimum.</li>
    <li><strong>Consent:</strong> a beta tester's email address. You can withdraw consent at any time by emailing us.</li>
  </ul>
</section>

<section class="legal-section" id="keep">
  <h2>7. How long we keep it</h2>
  <ul>
    <li>Your dashboards and what you add: until you delete them or ask us to.</li>
    <li>IP addresses in the activity log: 90 days.</li>
    <li>Planned activations: after the date passes they become the summit's activation history on that dashboard.</li>
    <li>Database backups: 14 days, then replaced.</li>
    <li>Community contributions others rely on: see section 4 of the <a href="terms.php#content">Terms of Use</a>; we remove them on request.</li>
  </ul>
</section>

<section class="legal-section" id="rights">
  <h2>8. Your choices and rights</h2>
  <p>Wherever you live, you can ask us to:</p>
  <ul>
    <li>tell you what we hold about you and send you a copy;</li>
    <li>correct it;</li>
    <li>delete it, including your account and contributions;</li>
    <li>stop using it for a particular purpose.</li>
  </ul>
  <p>Email <?= legal_mail_link() ?> from any address and include your callsign. Because sign-in is through SOTA, we may ask you to confirm the request by signing in or from the email address on your QRZ page, so nobody can ask about someone else. We answer within 30 days. Much of your data you can also change or delete yourself on the site.</p>
  <p>If you are in the EU, UK or Switzerland, you can also complain to your local data protection authority. California residents: we do not sell or share personal information as California law defines those terms.</p>
</section>

<section class="legal-section" id="where">
  <h2>9. Where it is stored</h2>
  <p>SOTAplanner is run from the United States and its data is stored there. If you use it from another country, your information is handled in the United States as described on this page.</p>
</section>

<section class="legal-section" id="children">
  <h2>10. Children</h2>
  <p>SOTAplanner is meant for licensed radio amateurs and their hiking partners. It is not aimed at children under 13 (or under 16 where local law sets that age). Young operators should use it with a parent or guardian. If you think a child has given us personal information without that, email us and we will delete it.</p>
</section>

<section class="legal-section" id="security">
  <h2>11. Security</h2>
  <p>The site uses encrypted connections, keeps dashboards private to their members, and is checked for security problems. No website is perfectly secure. If a security problem affects your information, we will tell you and the authorities where the law requires it.</p>
</section>

<section class="legal-section" id="changes">
  <h2>12. Changes and contact</h2>
  <p>We will update this page when the site changes how it uses information. The date at the top shows the latest version, and important changes will be announced on the site.</p>
  <p>Questions or requests: <?= legal_mail_link() ?>. Also see our <a href="terms.php">Terms of Use</a> and <a href="accessibility.php">Accessibility statement</a>.</p>
</section>

<?php legal_page_end();
