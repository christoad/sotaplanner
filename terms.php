<?php
/**
 * Terms of Use (public). Drafted 2026-12-01 from the legal review; have a lawyer read it before a big launch.
 * Shared layout: legal_page_lib.php. No spaced dashes in the wording (Chris's writing rule).
 */
require_once 'config.php';
session_start();
session_write_close();
require_once 'legal_page_lib.php';

legal_page_start('Terms of Use', 'December 1, 2026',
    'These terms apply to everyone who uses SOTAplanner (sotaplanner.com), signed in or not. By using the site you agree to them. If you do not agree, please do not use the site.');

legal_toc([
    'safety'      => 'Safety and your own judgment',
    'who'         => 'Who runs SOTAplanner',
    'account'     => 'Your account',
    'content'     => 'What you add to the site',
    'conduct'     => 'Using the site fairly',
    'report'      => 'Reporting content and copyright',
    'third-party' => 'Data and services from others',
    'changes'     => 'Changes and availability',
    'warranty'    => 'No warranty',
    'liability'   => 'Limits on liability',
    'indemnity'   => 'Claims caused by your use',
    'law'         => 'Governing law',
    'contact'     => 'Changes to these terms and contact',
]);
?>

<section class="legal-section legal-callout" id="safety">
  <h2>1. Safety and your own judgment</h2>
  <p><strong><?= htmlspecialchars(safety_disclaimer_text()) ?></strong></p>
  <p>SOTAplanner is a planning aid, not a guide. Hike times, distances, climbs, routes, starting points, travel times, weather forecasts, activation zones, cell coverage, radio interference estimates and every other figure on the site are estimates. They come from community contributions, public data and automatic calculations, and they can be incomplete, out of date or simply wrong. Some routes and starting points are found automatically by software and have never been checked by a person.</p>
  <p>You are responsible for your own safety and for the people who go with you. That includes deciding whether a summit is within your abilities, checking current conditions, weather, closures, gates, permits and fire restrictions, carrying the right equipment and navigation, and making sure you have permission to be on the land you cross. Information on SOTAplanner never gives you a right of access to any land or road.</p>
  <p>Never rely on SOTAplanner as your only source. If what you see on the ground differs from the site, trust the ground and turn back when in doubt. By using SOTAplanner you accept the risks of hiking, climbing, driving to remote places and operating radio equipment outdoors.</p>
</section>

<section class="legal-section" id="who">
  <h2>2. Who runs SOTAplanner</h2>
  <p>SOTAplanner is a free, non-commercial hobby project run by Chris Reddick, KI6CR, an individual in California, USA ("we", "us"). It has no advertising and charges no fees.</p>
  <p>SOTAplanner is independent. It is not run by, affiliated with or endorsed by Summits on the Air (SOTA) or its management team. "Summits on the Air" and "SOTA" belong to their owners. SOTAplanner uses SOTA's sign-in service and some SOTA data with SOTA's permission.</p>
</section>

<section class="legal-section" id="account">
  <h2>3. Your account</h2>
  <p>You sign in with your SOTA account. We never see your SOTA password. You are responsible for what happens under your sign-in, so sign out on shared computers.</p>
  <p>Dashboards are private to their owner and the members the owner adds. The owner decides who is a member and can remove members. Anyone you add can see and change the dashboard's summits, notes, addresses and plans.</p>
  <p>We may limit or close access for anyone who breaks these terms, puts other people at risk or harms the site.</p>
</section>

<section class="legal-section" id="content">
  <h2>4. What you add to the site</h2>
  <p>You keep ownership of what you add: notes, addresses, plans, GPX tracks, Advisory Notices, community notes, route pins, feedback and anything else ("your content").</p>
  <p>So that the site can work, you give us a free, worldwide, non-exclusive license to store, copy, display, adapt (for example to simplify or convert a GPX track) and share your content in the ways the site's features describe. For example:</p>
  <ul>
    <li>Advisory Notices, community notes and alternate start pins are shown to every SOTAplanner user, with your callsign.</li>
    <li>An edited GPX track you choose to share can be viewed, downloaded and used by other users on their own dashboards.</li>
    <li>An activation invite, a shared Multi-Activate route or a public summit page can be opened by anyone who has the link.</li>
  </ul>
  <p>Community contributions that other people now rely on (notices, shared tracks, start pins) may stay visible after you stop using the site, unless you ask us to remove them. The license ends for everything else when your content is deleted, apart from copies kept for a short time in backups.</p>
  <p>You confirm that you have the right to share your content, that it is accurate to the best of your knowledge, and that sharing it does not break anyone else's rights or any law.</p>
</section>

<section class="legal-section" id="conduct">
  <h2>5. Using the site fairly</h2>
  <p>Please do not:</p>
  <ul>
    <li>post anything false, misleading, defamatory, harassing, hateful, unlawful or dangerous, including notices meant to keep people away from places they are allowed to go;</li>
    <li>post someone else's personal information (such as a home address or phone number) without their permission;</li>
    <li>encourage trespassing, ignoring closures, or breaking land, radio or traffic rules;</li>
    <li>copy the site's data in bulk, scrape it, overload it, or use automated tools against it;</li>
    <li>try to get into dashboards, accounts or parts of the site you have not been given access to, or test the site's security without our written permission;</li>
    <li>upload malware or files that are not what they claim to be;</li>
    <li>use the site to send spam or for any commercial purpose without our written permission.</li>
  </ul>
  <p>We may edit, hide or remove content that breaks these rules or that we believe puts people at risk, and we may do so without notice.</p>
</section>

<section class="legal-section" id="report">
  <h2>6. Reporting content and copyright</h2>
  <p>If something on SOTAplanner is wrong, unsafe, unlawful or infringes your rights, email <?= legal_mail_link() ?>. Tell us the page link, what the problem is and why. We will look at every report and tell you what we decided.</p>
  <p><strong>Copyright notices.</strong> If you believe content on the site infringes your copyright, email <?= legal_mail_link() ?> with: your name and contact details; the work you believe is infringed; the link to the content on SOTAplanner; a statement that you believe in good faith the use is not authorized by you, your agent or the law; a statement, under penalty of perjury, that your notice is accurate and that you own the right or may act for the owner; and your physical or electronic signature. If your content was removed by mistake, you may send a counter notice to the same address.</p>
</section>

<section class="legal-section" id="third-party">
  <h2>7. Data and services from others</h2>
  <p>SOTAplanner shows data and uses services from other people and organizations, listed on the <a href="about.php#credits">Credits</a> page. They include SOTA, the SOTA Mapping Project, SOTLAS, activation.zone, OpenStreetMap contributors, OpenTopoMap, Open-Meteo, Esri, Summit RFI by KM6AM and Google Maps Platform. Each keeps its own rights and terms, and we are not responsible for their accuracy or availability.</p>
  <p>Maps, address search and travel times use Google Maps. By using those features you also agree to the <a href="https://maps.google.com/help/terms_maps/" target="_blank" rel="noopener">Google Maps / Google Earth Additional Terms of Service</a> and the <a href="https://policies.google.com/privacy" target="_blank" rel="noopener">Google Privacy Policy</a>.</p>
  <p>Links to other websites are for convenience. We do not control those sites.</p>
</section>

<section class="legal-section" id="changes">
  <h2>8. Changes and availability</h2>
  <p>SOTAplanner is offered free of charge and as time allows. We may change, pause or stop any feature, or the whole site, at any time. We do not promise that the site will always be available or that data will never be lost, so keep your own copies of anything important (GPX files can be downloaded from each summit page).</p>
</section>

<section class="legal-section" id="warranty">
  <h2>9. No warranty</h2>
  <p>To the fullest extent the law allows, SOTAplanner is provided "as is" and "as available", without warranties of any kind, express or implied, including any warranty that information is accurate, complete, current, safe to rely on or fit for a particular purpose, or that the site will be free of errors or interruptions.</p>
</section>

<section class="legal-section" id="liability">
  <h2>10. Limits on liability</h2>
  <p>To the fullest extent the law allows, we are not liable for any injury, death, illness, rescue cost, vehicle damage, lost property, trespass claim, fine or other loss that results from using, or relying on, SOTAplanner or any information on it, or from content added by other users. We are also not liable for indirect, incidental, special or consequential losses, or for lost data.</p>
  <p>If we are found liable despite this, our total liability to you for all claims is limited to fifty US dollars (US$50).</p>
  <p>Nothing in these terms limits or excludes liability that cannot be limited or excluded under the law that applies to you, for example liability for fraud, or for death or personal injury caused by negligence where your country does not allow that to be limited. If you use SOTAplanner as a consumer, you keep any rights your local consumer law gives you that cannot be waived.</p>
</section>

<section class="legal-section" id="indemnity">
  <h2>11. Claims caused by your use</h2>
  <p>To the extent the law allows, you agree to cover our reasonable costs if someone makes a claim against us because of content you added or because you broke these terms.</p>
</section>

<section class="legal-section" id="law">
  <h2>12. Governing law</h2>
  <p>These terms are governed by the laws of the State of California, USA, without regard to its conflict of law rules. Any dispute will be heard in the state or federal courts located in California, unless the law of the country where you live gives you the right to bring it in your local courts.</p>
  <p>If any part of these terms cannot be enforced, the rest still applies.</p>
</section>

<section class="legal-section" id="contact">
  <h2>13. Changes to these terms and contact</h2>
  <p>We may update these terms as the site changes. The date at the top shows the latest version, and important changes will be announced on the site. Using the site after a change means you accept the new terms.</p>
  <p>Questions: <?= legal_mail_link() ?>. Also see our <a href="privacy.php">Privacy Policy</a> and <a href="accessibility.php">Accessibility statement</a>.</p>
</section>

<?php legal_page_end();
