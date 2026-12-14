"""Create a visual print copy without changing the original PDF."""

import sys

import pymupdf


def main(path):
    with pymupdf.open(path, filetype='pdf') as source:
        if source.needs_pass or not source.permissions & pymupdf.PDF_PERM_PRINT:
            return 3
        if not 1 <= source.page_count <= 120:
            return 4
        with pymupdf.open() as copy:
            for page in source:
                rect = page.rect
                high_quality = bool(source.permissions & pymupdf.PDF_PERM_PRINT_HQ)
                zoom = min((160 if high_quality else 120) / 72, 2600 / max(rect.width, rect.height))
                image = page.get_pixmap(matrix=pymupdf.Matrix(zoom, zoom), alpha=False, annots=True)
                target = copy.new_page(width=rect.width, height=rect.height)
                target.insert_image(target.rect, stream=image.tobytes('jpeg', jpg_quality=86))
            data = copy.tobytes(garbage=3, deflate=True)
            if len(data) > 64 * 1024 * 1024:
                return 4
            sys.stdout.buffer.write(data)
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv[1]))
