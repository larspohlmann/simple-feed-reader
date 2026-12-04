#!/usr/bin/env python3
"""Builds the classic theme's Literata faces: a 0.5em x-height, seated against the icons like graphite's text."""

import re
import shutil
import sys
from pathlib import Path

from fontTools.ttLib import TTFont
from fontTools.varLib.instancer import instantiateVariableFont

X_HEIGHT_TARGET = 0.5
WEIGHTS = (400, 700)
ASCENT = 0.974
DESCENT = 0.23

FRONTEND = Path(__file__).resolve().parents[2]
PACKAGE = FRONTEND / 'node_modules' / '@fontsource-variable' / 'literata'
OUTPUT = FRONTEND / 'public' / 'fonts'
FACES = {
    ('latin', 'normal'): 'literata-classic-latin-roman.woff2',
    ('latin', 'italic'): 'literata-classic-latin-italic.woff2',
    ('latin-ext', 'normal'): 'literata-classic-latin-ext-roman.woff2',
    ('latin-ext', 'italic'): 'literata-classic-latin-ext-italic.woff2',
    ('vietnamese', 'normal'): 'literata-classic-vietnamese-roman.woff2',
    ('vietnamese', 'italic'): 'literata-classic-vietnamese-italic.woff2',
}
LINE_METRIC_TAGS = {'hasc', 'hdsc', 'hlgp', 'hcla', 'hcld'}
USE_TYPO_METRICS = 1 << 7


def read_reserved_font_names(licence: str) -> list[str]:
    header = licence.split('This Font Software is licensed', 1)[0]
    return re.findall(r'Reserved Font Name[s]?\s+"?([^",.\n]+)', header)


def scale_em(font: TTFont) -> int:
    head = font['head']
    head.unitsPerEm = round(font['OS/2'].sxHeight / X_HEIGHT_TARGET)
    return head.unitsPerEm


def seat_line(font: TTFont, units_per_em: int) -> None:
    ascent = round(ASCENT * units_per_em)
    descent = round(DESCENT * units_per_em)
    hhea = font['hhea']
    hhea.ascent, hhea.descent, hhea.lineGap = ascent, -descent, 0
    os2 = font['OS/2']
    os2.sTypoAscender, os2.sTypoDescender, os2.sTypoLineGap = ascent, -descent, 0
    os2.usWinAscent, os2.usWinDescent = ascent, descent
    os2.fsSelection |= USE_TYPO_METRICS


def drop_line_metric_variations(font: TTFont) -> None:
    if 'MVAR' not in font:
        return
    table = font['MVAR'].table
    table.ValueRecord = [record for record in table.ValueRecord if record.ValueTag not in LINE_METRIC_TAGS]
    table.ValueCount = len(table.ValueRecord)
    if not table.ValueRecord:
        del font['MVAR']


def build_face(source: Path, target: Path) -> None:
    font = instantiateVariableFont(TTFont(source, recalcTimestamp=False), {'wght': WEIGHTS})
    seat_line(font, scale_em(font))
    drop_line_metric_variations(font)
    font.flavor = 'woff2'
    font.save(target)


def main() -> int:
    licence = (PACKAGE / 'LICENSE').read_text(encoding='utf-8')
    reserved = read_reserved_font_names(licence)
    if reserved:
        print(
            f'The licence declares Reserved Font Names {reserved}: the faces must be renamed inside the files.',
            file=sys.stderr,
        )
        return 1
    OUTPUT.mkdir(parents=True, exist_ok=True)
    for (subset, style), name in FACES.items():
        source = PACKAGE / 'files' / f'literata-{subset}-opsz-{style}.woff2'
        build_face(source, OUTPUT / name)
        print(f'{name} <- {source.name}')
    shutil.copyfile(PACKAGE / 'LICENSE', OUTPUT / 'OFL.txt')
    return 0


if __name__ == '__main__':
    sys.exit(main())
