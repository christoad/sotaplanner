<?php
/**
 * Shared page footer (legal review, 2026-12-01). Loaded by config.php, so every page has it.
 *
 *   site_footer()                       footer with the safety note, legal links and contact address
 *   site_footer(['safety' => false])    same without the safety note (login page, which shows it in full above)
 *   safety_disclaimer_text()            the safety wording, also used in PDFs and the GPX editor's side column
 *
 * The footer also loads the site-wide accessibility helpers once per page: visible keyboard focus,
 * keyboard access for clickable boxes and rows that are not real buttons, Escape closes the user
 * menu, and reduced motion for people who ask their device for it.
 *
 * Keep all text here free of spaced dashes (Chris's writing rule).
 */

if (!defined('SITE_CONTACT_EMAIL')) define('SITE_CONTACT_EMAIL', 'contact@sotaplanner.com');

/** The safety wording, word for word as on the login page. */
function safety_disclaimer_text() {
    return 'Mountaineering and hiking are inherently dangerous. Only hike within your physical abilities. '
         . 'Verify every route with multiple sources before you go, and check current conditions, weather and closures. '
         . 'Always tell someone you trust where you are headed and when you expect to be back.';
}

function site_footer($opts = []) {
    $safety  = $opts['safety']  ?? true;
    $ver = defined('APP_VERSION') ? APP_VERSION : '';
    $mail = SITE_CONTACT_EMAIL;
    site_a11y_assets();
    static $css_done = false;
    if (!$css_done) {
        $css_done = true;
        ?>
<style>
.sp-footer { font-family: 'DM Sans', system-ui, sans-serif; text-align: center; padding: 2rem 1rem 1.75rem; margin-top: 2.5rem;
  border-top: 1px solid #E5E2DA; color: #6B6964; font-size: 0.8rem; line-height: 1.55; clear: both; }
.sp-footer a { color: #4A4844; text-decoration: underline; text-decoration-color: #D4D0C8; text-underline-offset: 2px; }
.sp-footer a:hover { color: #1C1B19; text-decoration-color: currentColor; }
.sp-footer-safety { max-width: 46rem; margin: 0 auto 0.9rem; color: #4A4844; }
.sp-footer-safety strong { color: #1C1B19; font-weight: 600; }
.sp-footer-links { display: flex; flex-wrap: wrap; justify-content: center; gap: 0.25rem 0.9rem; }
</style>
        <?php
    }
    ?>
<footer class="sp-footer">
  <?php if ($safety): ?>
  <p class="sp-footer-safety"><strong>Safety first.</strong> <?= htmlspecialchars(safety_disclaimer_text()) ?></p>
  <?php endif; ?>
  <nav class="sp-footer-links" aria-label="Site information">
    <span>SOTAplanner<?= $ver ? ' <a href="changelog.php">v' . htmlspecialchars($ver) . '</a>' : '' ?></span>
    <a href="about.php">About</a>
    <a href="terms.php">Terms of Use</a>
    <a href="privacy.php">Privacy</a>
    <a href="accessibility.php">Accessibility</a>
    <a href="about.php#credits">Credits</a>
    <a href="mailto:<?= htmlspecialchars($mail) ?>"><?= htmlspecialchars($mail) ?></a>
  </nav>
</footer>
    <?php
}

/** Site-wide accessibility helpers, printed once per page. */
function site_a11y_assets() {
    static $done = false;
    if ($done) return;
    $done = true;
    ?>
<style>
/* Visible keyboard focus everywhere (several pages turn outlines off for mouse users) */
a:focus-visible, button:focus-visible, summary:focus-visible, select:focus-visible,
input[type="checkbox"]:focus-visible, input[type="radio"]:focus-visible, input[type="range"]:focus-visible,
[role="button"]:focus-visible, [tabindex]:focus-visible {
  outline: 2px solid oklch(52% 0.13 50) !important; outline-offset: 2px !important;
}
/* Respect "reduce motion" on the visitor's device */
@media (prefers-reduced-motion: reduce) {
  *, *::before, *::after { animation-duration: 0.01ms !important; animation-iteration-count: 1 !important;
    transition-duration: 0.01ms !important; scroll-behavior: auto !important; }
}
</style>
<script>
/* Keyboard access for boxes and rows that act like buttons (onclick on a div, span, li or table row):
   they get Tab focus, a button role where that does not break table structure, and Enter or Space clicks them. */
(function () {
  var NATIVE = /^(A|BUTTON|INPUT|SELECT|TEXTAREA|SUMMARY|LABEL|OPTION|IFRAME|VIDEO|AUDIO)$/;
  var TABLE  = /^(TR|TD|TH)$/;
  var ONLY_STOP = /^\s*(event\.(stopPropagation|preventDefault)\(\)\s*;?\s*)+$/;
  var SKIP_TYPES = /^(hidden|submit|button|reset|image)$/;
  var seq = 0;
  function fix(root) {
    if (!root || !root.querySelectorAll) return;
    // .user-chip: the account menu, which some pages open with a script listener instead of onclick
    var els = root.querySelectorAll('[onclick], .user-chip');
    for (var i = 0; i < els.length; i++) {
      var el = els[i];
      if (NATIVE.test(el.tagName) || el.hasAttribute('tabindex') || el.closest('a,button')) continue;
      if (ONLY_STOP.test(el.getAttribute('onclick') || '')) continue;   // just stops a click reaching the row
      if (TABLE.test(el.tagName) && el.querySelector('a[href]')) continue;  // row already has a link to Tab to
      el.setAttribute('tabindex', '0');
      if (!TABLE.test(el.tagName) && !el.hasAttribute('role')) el.setAttribute('role', 'button');
      if (el.classList.contains('user-chip')) {
        // Name it by the callsign only (the chip also holds the dropdown, a BETA tag and sometimes a <style>)
        var c = el.cloneNode(true);
        var junk = c.querySelectorAll('style, script, .user-dropdown, .chip-beta-tag, svg');
        for (var k = 0; k < junk.length; k++) junk[k].remove();
        el.setAttribute('aria-haspopup', 'menu');
        el.setAttribute('aria-label', 'Account menu, ' + c.textContent.replace(/\s+/g, ' ').trim());
      }
      el.setAttribute('data-a11y-click', '1');
    }
    nameFields(root);
  }
  /* Form fields: tie a visible <label> just above the field to it (most forms put the label
     before the field without for=), otherwise use the placeholder or tooltip as the name. */
  function prevLabel(start, stopAtField) {
    for (var n = start; n; n = n.previousElementSibling) {
      if (n.tagName === 'LABEL') return n;
      if (stopAtField && n.querySelector && n.querySelector('input,select,textarea')) return null;
    }
    return null;
  }
  function nameFields(root) {
    var fields = root.querySelectorAll('input,select,textarea');
    for (var i = 0; i < fields.length; i++) {
      var el = fields[i];
      if (el.tagName === 'INPUT' && SKIP_TYPES.test((el.type || '').toLowerCase())) continue;
      if (el.hasAttribute('aria-label') || el.hasAttribute('aria-labelledby')) continue;
      if (el.labels && el.labels.length) continue;
      var lab = prevLabel(el.previousElementSibling, true) ||
                (el.parentElement ? prevLabel(el.parentElement.previousElementSibling, true) : null);
      if (lab && !lab.htmlFor && !lab.querySelector('input,select,textarea')) {
        if (!el.id) el.id = 'a11y-field-' + (++seq);
        lab.htmlFor = el.id;
        continue;
      }
      var name = el.getAttribute('placeholder') || el.getAttribute('title');
      if (name) el.setAttribute('aria-label', name);
    }
  }
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') {
      var open = document.querySelectorAll('.user-chip.open');
      for (var j = 0; j < open.length; j++) open[j].classList.remove('open');
      return;
    }
    if (e.key !== 'Enter' && e.key !== ' ') return;
    var el = e.target;
    if (!el || !el.getAttribute || el.getAttribute('data-a11y-click') !== '1') return;
    e.preventDefault();
    el.click();
  });
  function start() {
    fix(document);
    var pending = false;
    new MutationObserver(function () {
      if (pending) return;
      pending = true;
      setTimeout(function () { pending = false; fix(document); }, 200);
    }).observe(document.body, { childList: true, subtree: true });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
</script>
    <?php
}
