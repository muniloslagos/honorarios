import datetime
import json
import os
import re
import subprocess
import sys
import unicodedata

import pymupdf


def parse_boleta(text):
    text = ''.join(c for c in unicodedata.normalize('NFD', text.lower())
                   if unicodedata.category(c) != 'Mn')
    if not re.search(r'boleta\s+de\s+honorarios', text):
        return {}
    result = {}
    number = re.search(r'^\s*n\s*[°ºo.\-]+\s*:?\s*(\d+)\s*$', text, re.M)
    if number:
        result['boleta_number'] = number[1]
    date = re.search(r'^\s*fecha\s*:\s*(\d{1,2})(?:\s+de\s+|[/.-])([a-z]+|\d{1,2})(?:\s+de\s+|[/.-])(\d{4})\b', text, re.M)
    if date:
        months = 'enero febrero marzo abril mayo junio julio agosto septiembre octubre noviembre diciembre'.split()
        try:
            month = int(date[2]) if date[2].isdigit() else months.index(date[2]) + 1
            result['boleta_date'] = datetime.date(int(date[3]), month, int(date[1])).isoformat()
        except ValueError:
            pass
    # Use the net payable total, not the separate "Total Honorarios" (gross) line.
    amount = re.search(r'^[ \t]*total(?:[ \t]+liquido)?[ \t]*:[ \t$]*(?:\r?\n[ \t$]*)?(\d{1,3}(?:[., ]\d{3})+|\d+)[ \t]*(?:\.-)?[ \t]*$', text, re.M)
    if amount:
        result['boleta_amount'] = int(re.sub(r'\D', '', amount[1]))
    return result


if __name__ == '__main__':
    fields = {}
    with pymupdf.open(sys.argv[1], filetype='pdf') as document:
        if not document.is_pdf or not document.page_count or document.needs_pass:
            sys.exit(1)
        page = document[0]
        fields = parse_boleta(page.get_text())
        if len(fields) < 3 and 0 < max(page.rect.width, page.rect.height):
            zoom = min(3, 2400 / max(page.rect.width, page.rect.height))
            try:
                scanned = subprocess.run(
                    [sys.argv[2] if len(sys.argv) > 2 else 'tesseract', 'stdin', 'stdout', '-l', 'spa', '--psm', '6'],
                    input=page.get_pixmap(matrix=pymupdf.Matrix(zoom, zoom), alpha=False).tobytes('png'),
                    capture_output=True, timeout=12, check=True,
                )
                fields = parse_boleta(scanned.stdout.decode('utf-8', errors='replace')) | fields
            except (OSError, subprocess.SubprocessError):
                pass
    print(json.dumps(fields, ensure_ascii=True))
