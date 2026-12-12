<?php
/**
 * Accessibility statement (public). Written 2026-12-01 with the first accessibility pass.
 * Update "Known limitations" when one is fixed or a new one appears.
 * Shared layout: legal_page_lib.php. No spaced dashes in the wording (Chris's writing rule).
 */
require_once 'config.php';
session_start();
session_write_close();
require_once 'legal_page_lib.php';

legal_page_start('Accessibility', 'December 1, 2026',
    'SOTAplanner should be usable by every activator and hiking partner, including people who use a keyboard instead of a mouse, a screen reader, zoom, or high contrast settings.');
?>

<section class="legal-section" id="goal">
  <h2>Our goal</h2>
  <p>We aim to meet the <a href="https://www.w3.org/TR/WCAG21/" target="_blank" rel="noopener">Web Content Accessibility Guidelines (WCAG) 2.1, level AA</a>, the standard most accessibility laws refer to. SOTAplanner is a one-person hobby project, so we work on this step by step and fix reported problems first.</p>
</section>

<section class="legal-section" id="done">
  <h2>What we have done</h2>
  <ul>
    <li>Text colors meet the AA contrast ratio against the site's backgrounds.</li>
    <li>Buttons, menus and clickable rows can be reached with the Tab key and used with Enter or Space, and the item you are on is clearly outlined.</li>
    <li>The Escape key closes the account menu.</li>
    <li>Pages can be zoomed, and the layout adapts to small screens.</li>
    <li>Animations are switched off when your device is set to reduce motion.</li>
    <li>Images and icon buttons have text descriptions, and form fields have labels.</li>
    <li>Every page states its language so screen readers pronounce it correctly.</li>
  </ul>
</section>

<section class="legal-section" id="limits">
  <h2>Known limitations</h2>
  <ul>
    <li><strong>Maps.</strong> The interactive maps, and drawing or moving points in the GPX editor, need a mouse or touch screen. The key facts a map shows (distance, climb, hike and travel times, starting point coordinates and directions links) are also given as text, and GPX files can be downloaded for use in other apps.</li>
    <li><strong>Charts.</strong> Elevation profiles and the community growth chart are pictures. Their main numbers are shown as text next to them, and the growth chart has a table view.</li>
    <li><strong>PDF downloads.</strong> Multi-Activate PDFs are made for printing and are not yet tagged for screen readers. The same information is on the Multi-Activate page.</li>
    <li><strong>Small text.</strong> Some labels and notes use small type. Your browser's zoom (Command and plus on a Mac) enlarges everything.</li>
    <li><strong>Content from others.</strong> Map pictures, Google maps, SOTA articles in Community Notes and similar content come from other services, and we cannot fully control how accessible they are.</li>
  </ul>
</section>

<section class="legal-section" id="feedback">
  <h2>Tell us about a problem</h2>
  <p>If something on SOTAplanner is hard or impossible for you to use, please email <?= legal_mail_link() ?>. Tell us the page, what you were trying to do and what assistive technology you use, if any. We usually reply within a few days, and we will help you get the information you need in another way while we work on a fix.</p>
</section>

<section class="legal-section" id="how">
  <h2>How we checked</h2>
  <p>This statement is based on our own review of the site's pages and code in December 2026 (color contrast, keyboard use, focus, labels, text alternatives and motion). It has not been audited by an outside organization.</p>
</section>

<?php legal_page_end();
