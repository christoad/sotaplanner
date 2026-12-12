<?php
/**
 * Shared layout for the public legal pages (terms.php, privacy.php, accessibility.php).
 * Public: no sign-in needed. Alpine Precision look, same as about.php.
 * Keep the wording free of spaced dashes (Chris's writing rule).
 */

function legal_page_start($title, $updated, $intro = '') {
    $signed_in = !empty($_SESSION['sota_callsign']);
    ?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= htmlspecialchars($title) ?> | SOTAplanner</title>
<link rel="icon" href="sota-planner-logo.svg?v=20261208" type="image/svg+xml">
<link href="assets/fonts/fonts.css" rel="stylesheet">
<style>
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
html { font-size: 16px; -webkit-font-smoothing: antialiased; }
:root {
  --bg: #F7F6F3; --bg-2: #EFEDE8; --bg-3: #E5E2DA;
  --ink: #1C1B19; --ink-2: #4A4844; --ink-3: #6B6964; --ink-4: #73706B;
  --accent: oklch(52% 0.13 50); --accent-2: oklch(44% 0.13 50);
  --accent-bg: oklch(96% 0.04 65); --accent-border: oklch(84% 0.08 65);
  --surface: #FFFFFF; --border: #E5E2DA; --border-2: #D4D0C8;
  --font-sans: 'DM Sans', system-ui, sans-serif; --font-mono: 'DM Mono', 'Courier New', monospace;
  --r-sm: 4px; --r-md: 8px; --r-lg: 12px;
  --sp-2: 0.5rem; --sp-3: 0.75rem; --sp-4: 1rem; --sp-8: 2rem;
  --shadow-sm: 0 1px 3px rgba(28,27,25,0.07), 0 1px 2px rgba(28,27,25,0.05);
}
body { font-family: var(--font-sans); background: var(--bg); color: var(--ink); line-height: 1.6; min-height: 100vh; }
.topbar { background: var(--surface); border-bottom: 1px solid var(--border); height: 56px; display: flex; align-items: center;
  padding: 0 var(--sp-8); gap: var(--sp-4); position: sticky; top: 0; z-index: 100; }
.topbar-logo { display: flex; align-items: center; gap: var(--sp-3); text-decoration: none; color: var(--ink);
  font-weight: 600; font-size: 0.95rem; letter-spacing: -0.01em; flex-shrink: 0; }
.topbar-divider { width: 1px; height: 20px; background: var(--border); flex-shrink: 0; }
.topbar-nav { display: flex; align-items: center; gap: var(--sp-2); }
.topbar-nav a { color: var(--ink-3); font-size: 0.875rem; font-weight: 500; padding: var(--sp-2) var(--sp-3);
  border-radius: var(--r-sm); text-decoration: none; white-space: nowrap; }
.topbar-nav a:hover { color: var(--ink); background: var(--bg-2); }
.page { max-width: 760px; margin: 0 auto; padding: var(--sp-8) var(--sp-8) 3rem; }
.legal-head { margin-bottom: 1.5rem; }
.legal-head h1 { font-size: 1.75rem; font-weight: 600; letter-spacing: -0.02em; line-height: 1.2; }
.legal-updated { color: var(--ink-3); font-size: 0.85rem; margin-top: 0.35rem; }
.legal-intro { color: var(--ink-2); margin-top: 0.9rem; font-size: 1rem; }
.legal-toc { background: var(--surface); border: 1px solid var(--border); border-radius: var(--r-lg); padding: 1rem 1.25rem; margin-bottom: 1rem; font-size: 0.875rem; }
.legal-toc strong { display: block; font-size: 0.72rem; text-transform: uppercase; letter-spacing: 0.07em; color: var(--ink-3); margin-bottom: 0.4rem; }
.legal-toc ol { padding-left: 1.2rem; columns: 2; column-gap: 2rem; }
.legal-toc a { color: var(--ink-2); }
.legal-section { background: var(--surface); border: 1px solid var(--border); border-radius: var(--r-lg); padding: 1.5rem; margin-bottom: 1rem; box-shadow: var(--shadow-sm); scroll-margin-top: 72px; }
.legal-section h2 { font-size: 1.1rem; font-weight: 600; margin-bottom: 0.6rem; }
.legal-section h3 { font-size: 0.95rem; font-weight: 600; margin: 1rem 0 0.35rem; }
.legal-section p, .legal-section li { font-size: 0.925rem; color: var(--ink-2); }
.legal-section p + p { margin-top: 0.6rem; }
.legal-section ul, .legal-section ol { padding-left: 1.25rem; margin: 0.5rem 0; }
.legal-section li + li { margin-top: 0.3rem; }
.legal-section strong { color: var(--ink); font-weight: 600; }
.legal-section a, .legal-intro a { color: var(--accent-2); }
.legal-callout { background: var(--accent-bg); border: 1px solid var(--accent-border); }
.legal-callout h2 { color: var(--accent-2); }
.legal-table { width: 100%; border-collapse: collapse; margin: 0.6rem 0; font-size: 0.85rem; }
.legal-table th, .legal-table td { text-align: left; padding: 0.5rem 0.6rem; border-bottom: 1px solid var(--border); vertical-align: top; color: var(--ink-2); }
.legal-table th { font-size: 0.72rem; text-transform: uppercase; letter-spacing: 0.06em; color: var(--ink-3); font-weight: 600; }
.legal-table code { font-family: var(--font-mono); font-size: 0.8rem; color: var(--ink); }
.legal-table-wrap { overflow-x: auto; }
@media (max-width: 600px) {
  .topbar { padding: 0 var(--sp-4); }
  .page { padding: 1.25rem 1rem 2rem; }
  .legal-toc ol { columns: 1; }
  .legal-section { padding: 1.1rem; }
}
@media print {
  .topbar, .sp-footer nav { display: none; }
  .legal-section { box-shadow: none; break-inside: avoid; }
}
</style>
</head>
<body>
<nav class="topbar" aria-label="Main">
  <a href="<?= $signed_in ? 'index.php' : 'login.php' ?>" class="topbar-logo">
    <span class="logo-mark"><img src="sota-planner-logo.svg?v=20261208" width="32" height="32" alt=""></span>
    <span>SOTAplanner</span>
  </a>
  <div class="topbar-divider"></div>
  <div class="topbar-nav">
    <?php if ($signed_in): ?><a href="index.php">&larr; Dashboard</a><?php else: ?><a href="login.php">Sign in</a><?php endif; ?>
    <a href="about.php">About</a>
  </div>
</nav>
<main class="page" id="main">
  <div class="legal-head">
    <h1><?= htmlspecialchars($title) ?></h1>
    <div class="legal-updated">Last updated <?= htmlspecialchars($updated) ?></div>
    <?php if ($intro !== ''): ?><p class="legal-intro"><?= $intro ?></p><?php endif; ?>
  </div>
<?php
}

/** Table of contents from [anchor => heading]. */
function legal_toc($items) {
    echo '<nav class="legal-toc" aria-label="On this page"><strong>On this page</strong><ol>';
    foreach ($items as $id => $label) {
        echo '<li><a href="#' . htmlspecialchars($id) . '">' . htmlspecialchars($label) . '</a></li>';
    }
    echo '</ol></nav>';
}

function legal_mail_link() {
    $m = htmlspecialchars(SITE_CONTACT_EMAIL);
    return '<a href="mailto:' . $m . '">' . $m . '</a>';
}

function legal_page_end() {
    echo "</main>\n";
    site_footer();
    echo "</body>\n</html>\n";
}
