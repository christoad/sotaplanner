# Builds the site logo files (logo idea D, chosen by Chris 2026-12-08): a bold, slightly rough
# peak with the red signal dot and two full rings around it, as in the original logo.
#   sota-planner-logo.svg       mark only (top bars, browser tab)
#   sota-planner-logo-font.svg  mark plus "SOTAplanner" in DM Sans 600, the text turned into outlines
#                               so the file looks the same anywhere (an SVG file cannot load page fonts)
# Needs fonttools, brotli and uharfbuzz in a venv:
#   python3 -m venv venv && venv/bin/pip install fonttools brotli uharfbuzz
#   venv/bin/python research/icons/build_logo.py
import io, os
from fontTools.ttLib import TTFont
from fontTools.varLib import instancer
from fontTools.pens.svgPathPen import SVGPathPen
import uharfbuzz as hb

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
INK, RED = '#1C1B19', '#b3363d'

PENCIL = ('<filter id="pencil" filterUnits="userSpaceOnUse" x="0" y="0" width="200" height="200">'
          '<feTurbulence type="fractalNoise" baseFrequency="0.05" numOctaves="2" seed="11" result="wob"/>'
          '<feDisplacementMap in="SourceGraphic" in2="wob" scale="1.6" xChannelSelector="R" yChannelSelector="G"/>'
          '</filter>')
DOT = (112, 52)
MARK = ('<g filter="url(#pencil)" fill="none" stroke="%s" stroke-linecap="round" stroke-linejoin="round">'
        '<path d="M52,132 L82,80 L94,95 L112,63 L150,132" stroke-width="7"/></g>'
        '<g filter="url(#pencil)" fill="none" stroke="%s">'
        '<circle cx="%d" cy="%d" r="6.5" fill="%s" stroke="none"/>'
        '<circle cx="%d" cy="%d" r="15" stroke-width="3" opacity=".6"/>'
        '<circle cx="%d" cy="%d" r="25" stroke-width="2.2" opacity=".35"/></g>') % (
        INK, RED, DOT[0], DOT[1], RED, DOT[0], DOT[1], DOT[0], DOT[1])

def wordmark(text='SOTAplanner', size=22.0, spacing=-0.3, cx=100.0, baseline=172.0, wght=600):
    src = os.path.join(ROOT, 'assets/fonts/DMSans-normal-latin-b9df62.woff2')
    tt = TTFont(src)
    tt.flavor = None
    tt = instancer.instantiateVariableFont(tt, {'wght': wght, 'opsz': None} if 'opsz' in [a.axisTag for a in tt['fvar'].axes] else {'wght': wght})
    buf = io.BytesIO(); tt.save(buf)
    face = hb.Face(hb.Blob(buf.getvalue())); font = hb.Font(face)
    hbuf = hb.Buffer(); hbuf.add_str(text); hbuf.guess_segment_properties()
    hb.shape(font, hbuf, {'kern': True, 'liga': True})
    upm = tt['head'].unitsPerEm; s = size / upm
    order = tt.getGlyphOrder(); gs = tt.getGlyphSet()
    x = 0.0; parts = []
    for info, pos in zip(hbuf.glyph_infos, hbuf.glyph_positions):
        pen = SVGPathPen(gs); gs[order[info.codepoint]].draw(pen)
        parts.append((x + pos.x_offset * s, pen.getCommands()))
        x += pos.x_advance * s + spacing
    width = x - spacing
    x0 = cx - width / 2
    paths = ''.join('<path transform="translate(%.2f %.2f) scale(%.5f -%.5f)" d="%s"/>' % (x0 + gx, baseline, s, s, d)
                    for gx, d in parts if d)
    return '<g fill="%s">%s</g>' % (INK, paths)

def svg(viewbox, body, title):
    return ('<svg xmlns="http://www.w3.org/2000/svg" viewBox="%s" role="img" aria-label="%s">'
            '<defs>%s</defs>%s</svg>\n') % (viewbox, title, PENCIL, body)

open(os.path.join(ROOT, 'sota-planner-logo.svg'), 'w').write(svg('40 17 122 122', MARK, 'SOTAplanner'))
open(os.path.join(ROOT, 'sota-planner-logo-font.svg'), 'w').write(svg('0 0 200 200', MARK + wordmark(), 'SOTAplanner'))
print('wrote sota-planner-logo.svg and sota-planner-logo-font.svg')
