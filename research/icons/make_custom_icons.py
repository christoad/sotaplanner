# Writes NAME-line.svg and NAME-fill.svg (mask layers) for the hand-drawn custom icons.
import sys, os, re
out = sys.argv[1]
FILTER = ('<defs><filter id="w" filterUnits="userSpaceOnUse" x="-5" y="-5" width="110" height="110">'
          '<feTurbulence type="fractalNoise" baseFrequency="0.022" numOctaves="1" seed="{seed}"/>'
          '<feDisplacementMap in="SourceGraphic" scale="1.5" xChannelSelector="R" yChannelSelector="G"/>'
          '</filter></defs>')
HEAD = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100">'
LINE = '<g filter="url(#w)" fill="none" stroke="#000" stroke-width="{sw}" stroke-linecap="round" stroke-linejoin="round"><g transform="{tf}">{body}</g></g>'
FILL = '<g filter="url(#w)" fill="#000" stroke="none" fill-rule="evenodd"><g transform="{tf}">{body}</g></g>'

# Today's login summit (24 grid: M3 20L12 4L21 20H3Z, M9 20L12 13L15 17), scaled to 100 and drawn by hand
TRI = 'M11 84 Q31 50 50 15.5 Q69 50 89 84.5 Q50 85.5 11 84 Z'
RIDGE = 'M37 84 Q43 68 50.5 54 Q56.5 63 63 71.5'
SNOW = 'M35.5 42 Q39 47.5 43 44 Q47 49.5 51 45 Q55.5 50 59 45 Q61.5 46.5 64.5 42'
ICONS = {
  'x-summit': dict(seed=4, k=1.17, cy=50, line=[TRI, RIDGE], fill=[TRI]),
  'x-summit-snow': dict(seed=4, k=1.17, cy=50, line=[TRI, RIDGE, SNOW],
      fill=['M35.5 42 Q39 47.5 43 44 Q47 49.5 51 45 Q55.5 50 59 45 Q61.5 46.5 64.5 42 Q76 62 89 84.5 Q50 85.5 11 84 Q23 63 35.5 42 Z']),
  # Side-view wagon with a roof rack (the activator's car)
  'x-wagon': dict(seed=7, k=1.06, cx=51.5, cy=52,
      line=['M8 72 L8 38 Q8 29 17 29 L60 29 Q66 29 70 34 L79 46 L89 48.5 Q95 50 95 56.5 L95 68 Q95 72 91 72 L86.5 72 A11.5 11.5 0 0 0 63.5 72 L42.5 72 A11.5 11.5 0 0 0 19.5 72 L8 72',
            'M15 35 L37 35 L37 46 L15 46 Z', 'M43 35 L60 35 Q63 35 65 38 L70 46 L43 46 Z',
            'M17 23 L61 23', 'M22 23 L22 29', 'M56 23 L56 29',
            'M48 54 L54 54', 'M89 55.5 L92.5 55.5',
            'M31 72 m-8.5 0 a8.5 8.5 0 1 0 17 0 a8.5 8.5 0 1 0 -17 0', 'M75 72 m-8.5 0 a8.5 8.5 0 1 0 17 0 a8.5 8.5 0 1 0 -17 0'],
      fill=['M8 72 L8 38 Q8 29 17 29 L60 29 Q66 29 70 34 L79 46 L89 48.5 Q95 50 95 56.5 L95 68 Q95 72 91 72 L86.5 72 A11.5 11.5 0 0 0 63.5 72 L42.5 72 A11.5 11.5 0 0 0 19.5 72 L8 72 Z',
            'M15 35 L37 35 L37 46 L15 46 Z', 'M43 35 L60 35 Q63 35 65 38 L70 46 L43 46 Z']),
  # Trail Info: tri-fold map with a wavy dotted trail ending at a small x
  'x-map': dict(seed=12, k=1.06, cy=50,
      line=['M8 22 L36 14 L64 22 L92 14 L92 78 L64 86 L36 78 L8 86 Z', 'M36 14 L36 78', 'M64 22 L64 86'],
      fill=['M36 14 L64 22 L64 86 L36 78 Z'],
      groups=[('stroke-width="4.2" stroke-dasharray="0.1 7.6"', ['M15 73 C19 62 23 54 28.5 56 C34 58 36 69 42 67 C48 65 48.5 50 54 47.5 C59.5 45 61 56 66.5 54 C71 52 72 45 74 41']),
              ('stroke-width="3.6"', ['M75.5 22 L87.5 34', 'M87.5 22 L75.5 34'])]),
  # Activation time: a real handheld (modeled on the Yaesu FT5D): squared body, stubby antenna,
  # top knob, big screen, button row, speaker grille, PTT on the side
  'x-radio': dict(seed=14, k=1.0, cy=49,
      line=['M36 28 L64 28 Q70 28 70 34 L70 88 Q70 94 64 94 L36 94 Q30 94 30 88 L30 34 Q30 28 36 28 Z',
            'M55 28 L55.5 10 Q55.5 5 60 5 Q64.5 5 64.5 10 L65 28',
            'M36 28 L36 22 Q36 20 38 20 L44 20 Q46 20 46 22 L46 28', 'M39.5 20.5 L39.5 27.5', 'M42.5 20.5 L42.5 27.5',
            'M30 42 L27.5 42 Q26 42 26 44 L26 56 Q26 58 27.5 58 L30 58',
            'M37 35 L63 35 Q65 35 65 37 L65 56 Q65 58 63 58 L37 58 Q35 58 35 56 L35 37 Q35 35 37 35 Z',
            'M40 43 L55 43', 'M40 50 L48 50',
            'M37.5 65 L43 65', 'M47.5 65 L52.5 65', 'M57 65 L62.5 65',
            'M39 74 L61 74', 'M39 79 L61 79', 'M39 84 L61 84'],
      fill=['M36 28 L64 28 Q70 28 70 34 L70 88 Q70 94 64 94 L36 94 Q30 94 30 88 L30 34 Q30 28 36 28 Z',
            'M37 35 L63 35 Q65 35 65 37 L65 56 Q65 58 63 58 L37 58 Q35 58 35 56 L35 37 Q35 35 37 35 Z',
            'M55 28 L55.5 10 Q55.5 5 60 5 Q64.5 5 64.5 10 L65 28 Z']),
  # RFI 1: a radio tower whose body carries a big exclamation point
  'x-tower-alert': dict(seed=9, k=1.05, cy=49.5,
      line=['M45 30 Q38 62 29 93', 'M55 30 Q62 62 71 93', 'M24 93 L76 93',
            'M50 22 m-5 0 a5 5 0 1 0 10 0 a5 5 0 1 0 -10 0',
            'M35 12 Q29 22 35 32', 'M27 6 Q17 22 27 38', 'M65 12 Q71 22 65 32', 'M73 6 Q83 22 73 38'],
      fill=['M45 30 L55 30 Q62 62 71 93 L29 93 Q38 62 45 30 Z', 'M50 22 m-5 0 a5 5 0 1 0 10 0 a5 5 0 1 0 -10 0']),
  'x-tower-alert-mark': dict(seed=9, line=[], fill=[], ink=['M50 45 L50 70', 'M50 81.5 L50 81.6']),
  # RFI 2: a round "!" badge for the lower right corner of the Icons8 tower
  'x-badge': dict(seed=5,
      line=['M77 77 m-19 0 a19 19 0 1 0 38 0 a19 19 0 1 0 -38 0'],
      fill=['M77 77 m-19 0 a19 19 0 1 0 38 0 a19 19 0 1 0 -38 0'], ink=['M77 66 L77 79', 'M77 86.5 L77 86.6']),
}
def paths(ps): return ''.join('<path d="%s"/>' % p for p in ps)
for name, d in ICONS.items():
    if name.endswith('-mark'): continue
    f = FILTER.format(seed=d['seed'])
    k = d.get('k', 1.0); tf = 'translate(50 50) scale(%s) translate(-%s -%s)' % (k, d.get('cx', 50), d.get('cy', 50))
    sw = round(2.1 / k, 2)
    line = LINE.format(sw=sw, tf=tf, body=paths(d['line']))
    # a heavy ink mark (the exclamation point) is part of the line layer, drawn thicker
    ink = d.get('ink') or ICONS.get(name + '-mark', {}).get('ink')
    if ink:
        line += '<g filter="url(#w)" fill="none" stroke="#000" stroke-width="%s" stroke-linecap="round"><g transform="%s">%s</g></g>' % (
            round((6.5 if name == 'x-tower-alert' else 5) / k, 2), tf, paths(ink))
    for attrs, ps in d.get('groups', []):
        line += '<g filter="url(#w)" fill="none" stroke="#000" stroke-linecap="round" stroke-linejoin="round" %s><g transform="%s">%s</g></g>' % (
            re.sub(r'stroke-width="([0-9.]+)"', lambda m: 'stroke-width="%s"' % round(float(m.group(1)) / k, 2), attrs), tf, paths(ps))
    open(os.path.join(out, name + '-line.svg'), 'w').write(HEAD + f + line + '</svg>')
    open(os.path.join(out, name + '-fill.svg'), 'w').write(HEAD + f + FILL.format(tf=tf, body=paths(d['fill'])) + '</svg>')
    print('wrote', name)
