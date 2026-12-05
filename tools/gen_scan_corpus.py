"""Write the decoder corpus of tests/scan_decoder_js.cjs: tests/scan_corpus/*.png and cases.json.

The symbols are the ones on the printable label sheet,
docs/testbed/camera-scan-test-labels.html, drawn by the zxing-wasm writer.
Each is rendered (PyMuPDF) and placed in a grayscale scene (OpenCV): a
clean label, a rotated cryovial cap, a tube label, a medicine box seen at an
angle, a photo-like QR code (perspective, blur, noise, low contrast), a QR
code too small to read in the whole frame, a picture with no code, and a
rack of 12 QR codes read together (multiple mode).
The scenes are seeded, so a rerun writes the same files.

Usage: python tools/gen_scan_corpus.py
Needs: pymupdf, opencv-python, numpy. The test itself needs none of them.
"""
import io
import json
import os
import re

import cv2
import fitz
import numpy as np

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
SHEET = os.path.join(ROOT, 'docs', 'testbed', 'camera-scan-test-labels.html')
OUT = os.path.join(ROOT, 'tests', 'scan_corpus')
rng = np.random.default_rng(20261204)
# The rack scene's IDs in reading order (row by row, left to right).
RACK = ['RK1-06012', 'RK1-0602Z', 'RK1-0603X', 'RK1-0604V', 'RK1-0605T', 'RK1-0606R',
        'RK1-0607P', 'RK1-0608N', 'RK1-0609L', 'RK1-0610X', 'RK1-0611V', 'RK1-0612T']


def symbols():
    html = io.open(SHEET, encoding='utf-8').read()
    return re.findall(r'<svg.*?</svg>', html, re.S)


def render(svg, width):
    """One symbol as a grayscale image `width` pixels wide, with a white quiet zone."""
    doc = fitz.open(stream=svg.encode('utf-8'), filetype='svg')
    page = doc[0]
    zoom = width / page.rect.width
    pix = page.get_pixmap(matrix=fitz.Matrix(zoom, zoom), colorspace=fitz.csGRAY, alpha=False)
    img = np.frombuffer(pix.samples, dtype=np.uint8).reshape(pix.height, pix.width).copy()
    pad = max(8, width // 10)
    return cv2.copyMakeBorder(img, pad, pad, pad, pad, cv2.BORDER_CONSTANT, value=255)


def scene(w, h, level=225, noise=0.0):
    base = np.full((h, w), level, np.float32)
    if noise:
        base += rng.normal(0, noise, (h, w)).astype(np.float32)
    return base


def place(bg, img, cx, cy):
    h, w = img.shape
    y0, x0 = int(cy - h / 2), int(cx - w / 2)
    bg[y0:y0 + h, x0:x0 + w] = img
    return bg


def finish(img):
    return np.clip(img, 0, 255).astype(np.uint8)


def rotate(img, deg, fill=255):
    h, w = img.shape
    m = cv2.getRotationMatrix2D((w / 2, h / 2), deg, 1.0)
    cos, sin = abs(m[0, 0]), abs(m[0, 1])
    nw, nh = int(h * sin + w * cos), int(h * cos + w * sin)
    m[0, 2] += nw / 2 - w / 2
    m[1, 2] += nh / 2 - h / 2
    return cv2.warpAffine(img, m, (nw, nh), borderValue=fill)


def tilt(img, amount):
    """The symbol seen at an angle: the top edge narrower than the bottom."""
    h, w = img.shape
    src = np.float32([[0, 0], [w, 0], [w, h], [0, h]])
    d = w * amount
    dst = np.float32([[d, 0], [w - d, d / 2], [w, h], [0, h - d / 3]])
    m = cv2.getPerspectiveTransform(src, dst)
    return cv2.warpPerspective(img, m, (w, h), borderValue=255)


def main():
    s = symbols()
    assert len(s) == 17, len(s)
    os.makedirs(OUT, exist_ok=True)
    cases = []

    def save(name, img, expect, note, view=1, all_codes=None):
        cv2.imwrite(os.path.join(OUT, name + '.png'), img, [cv2.IMWRITE_PNG_COMPRESSION, 9])
        case = {'name': name, 'expect': expect, 'view': view, 'note': note}
        if all_codes:
            case['all'] = all_codes
        cases.append(case)

    bg = scene(640, 480)
    save('qr_label', finish(place(bg, render(s[0], 220), 320, 240)),
         {'text': 'FC1-0589C', 'format': 'QRCode'}, 'an ID-minter QR label, straight on')

    dm = rotate(render(s[4], 150), 20)
    save('dm_cryovial', finish(place(scene(640, 480, 200), dm, 320, 240)),
         {'text': 'FC3-0179J', 'format': 'DataMatrix'}, 'a Data Matrix cryovial cap, turned 20 degrees')

    c128 = cv2.GaussianBlur(render(s[6], 440), (3, 3), 0.8)
    save('code128_tube', finish(place(scene(640, 480), c128, 320, 240)),
         {'text': 'FC3-0179J', 'format': 'Code128'}, 'a Code 128 tube label, slightly soft')

    c39 = render(s[7], 520)
    save('code39_label', finish(place(scene(640, 480), c39, 320, 240)),
         {'text': 'FC1-0589C', 'format': 'Code39'}, 'a Code 39 label')

    ean = tilt(render(s[8], 400), 0.06)
    save('ean13_box', finish(place(scene(640, 480, 215), ean, 320, 240)),
         {'text': '4006381333931', 'format': 'EAN13'}, 'an EAN-13 medicine box, seen at a slight angle')

    qr = tilt(rotate(render(s[1], 210), -12), 0.08).astype(np.float32)
    qr = 70 + qr * (120 / 255.0)                       # low contrast: ink 70, paper 190
    photo = scene(640, 480, 150, 6)
    photo = place(photo, qr, 330, 250)
    photo = cv2.GaussianBlur(photo, (5, 5), 1.2)
    photo += rng.normal(0, 6, photo.shape).astype(np.float32)
    save('qr_photo', finish(photo), {'text': 'FC3-0179J', 'format': 'QRCode'},
         'a photo-like QR code: angle, blur, noise, low contrast')

    far = scene(1280, 720)
    far = place(far, render(s[2], 46), 640, 360)
    far = cv2.GaussianBlur(far, (3, 3), 0.6)
    save('qr_far', finish(far), {'text': 'FC1-0589C', 'format': 'QRCode'},
         'a small QR code far away: read in the centre enlarged twice (the scanner\'s second look)', view=2)

    save('blank', finish(scene(320, 240, 180, 25)), None, 'no code at all')

    # A rack of 12 tubes seen from above: 3 rows of 4 QR codes, each a little
    # off its row and turned, read all at once in multiple mode. The IDs carry
    # the check character of iso7064_mod37_36 (minted with js/engine.js).
    enc = cv2.QRCodeEncoder.create()
    rack = scene(960, 600, 205)
    for k, text in enumerate(RACK):
        row, col = divmod(k, 4)
        sym = enc.encode(text)
        sym = cv2.resize(sym, (118, 118), interpolation=cv2.INTER_NEAREST)
        sym = cv2.copyMakeBorder(sym, 12, 12, 12, 12, cv2.BORDER_CONSTANT, value=255)
        sym = rotate(sym, float(rng.uniform(-6, 6))).astype(np.float32)
        cx = 150 + col * 220 + int(rng.integers(-10, 11))
        cy = 120 + row * 180 + int(rng.integers(-14, 15))
        place(rack, sym, cx, cy)
    rack = cv2.GaussianBlur(rack, (3, 3), 0.7)
    save('rack_grid', finish(rack), None, 'a rack of 12 QR codes in 3 rows, read together in reading order',
         all_codes=[{'text': t, 'format': 'QRCode'} for t in RACK])

    with io.open(os.path.join(OUT, 'cases.json'), 'w', encoding='utf-8', newline='\n') as f:
        json.dump({'_comment': 'Written by tools/gen_scan_corpus.py from docs/testbed/camera-scan-test-labels.html; '
                               'read by tests/scan_decoder_js.cjs. view 2: read the centre half enlarged twice.',
                   'cases': cases}, f, indent=2)
        f.write('\n')
    print('wrote', len(cases), 'cases to', OUT)


if __name__ == '__main__':
    main()
