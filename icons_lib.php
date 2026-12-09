<?php
// Site icons: the hand-drawn "Ink and wash" set Chris confirmed on 2026-12-08.
// Files: assets/icons/ink/NAME-line.png (ink lines) and NAME-fill.png (grey wash), white with
// transparency, built by research/icons/build_ink_icons.sh (Icons8 picks and ids are in icons8.json).
// Never link img.icons8.com from a page: the files are served from our own server.
//
// Two ways to draw one:
//   site_icon_svg()  inside an inline <svg> on a dark background: white lines, faint white wash.
//   site_icon()      in normal HTML: lines follow the text color, the wash is the warm grey
//                    (or a faint white inside .si-dark). Print site_icon_css() once in the page's <style>.

const SITE_ICONS = ['summit', 'travel', 'hike', 'weather', 'trail', 'cell', 'radio', 'rfi'];

function site_icon_url(string $name, string $layer): string {
    $rel  = 'assets/icons/ink/' . $name . '-' . $layer . '.png';
    $file = __DIR__ . '/' . $rel;
    return $rel . (is_file($file) ? '?v=' . filemtime($file) : '');
}

// For an inline SVG diagram: icon centered on (cx, cy), $size units wide.
function site_icon_svg(string $name, float $cx, float $cy, float $size, float $wash = 0.16): string {
    if (!in_array($name, SITE_ICONS, true)) return '';
    $x = $cx - $size / 2; $y = $cy - $size / 2;
    $box = sprintf('x="%.1f" y="%.1f" width="%.1f" height="%.1f"', $x, $y, $size, $size);
    return '<image href="' . htmlspecialchars(site_icon_url($name, 'fill')) . '" ' . $box . ' opacity="' . $wash . '"/>'
         . '<image href="' . htmlspecialchars(site_icon_url($name, 'line')) . '" ' . $box . '/>';
}

// For HTML: a decorative icon unless $label is given (then screen readers read the label).
function site_icon(string $name, int $size = 48, string $label = ''): string {
    if (!in_array($name, SITE_ICONS, true)) return '';
    $a11y = $label === '' ? 'aria-hidden="true"' : 'role="img" aria-label="' . htmlspecialchars($label) . '"';
    return '<span class="si" style="--si-s:' . $size . 'px" ' . $a11y . '>'
         . '<span class="si-f" style="--si-u:url(' . htmlspecialchars(site_icon_url($name, 'fill')) . ')"></span>'
         . '<span class="si-l" style="--si-u:url(' . htmlspecialchars(site_icon_url($name, 'line')) . ')"></span></span>';
}

function site_icon_css(): string {
    return '.si{position:relative;display:inline-block;flex-shrink:0;width:var(--si-s,48px);height:var(--si-s,48px);vertical-align:middle;--si-wash:#DEDCD1}'
         . '.si>span{position:absolute;inset:0;-webkit-mask:var(--si-u) center/contain no-repeat;mask:var(--si-u) center/contain no-repeat}'
         . '.si-l{background:currentColor}.si-f{background:var(--si-wash)}'
         . '.si-dark .si{--si-wash:rgba(255,255,255,0.16)}';
}
