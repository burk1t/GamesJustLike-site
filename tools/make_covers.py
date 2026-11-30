#!/usr/bin/env python3
"""
Готовит собственные обложки (лицензионно чистые: рисуются скриптом) для всех товаров
и файл соответствий data-api/import/mapping.csv (product_id, filename, file_size, sha256).

Каталог берётся из API (products.php) либо из CSV (--csv, столбцы id,name,genre_text).

  set GJL_API_TOKEN=...                       (Windows: set; Linux/macOS: export)
  python tools/make_covers.py
  python tools/make_covers.py --csv products.csv
"""
import argparse, csv, hashlib, json, os, sys, textwrap, urllib.request
from PIL import Image, ImageDraw, ImageFont

W, H = 460, 215                       # пропорции карточки каталога
MAX_BYTES = 1_048_576
FONTS = [
    "C:/Windows/Fonts/segoeuib.ttf", "C:/Windows/Fonts/arialbd.ttf",
    "/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf",
    "/Library/Fonts/Arial Bold.ttf",
]
FONTS_REG = [
    "C:/Windows/Fonts/segoeui.ttf", "C:/Windows/Fonts/arial.ttf",
    "/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf",
    "/Library/Fonts/Arial.ttf",
]

def font(paths, size):
    for p in paths:
        if os.path.exists(p):
            return ImageFont.truetype(p, size)
    sys.exit("Не найден TTF-шрифт с кириллицей. Укажите путь в списке FONTS.")

def load_catalog(args):
    if args.csv:
        with open(args.csv, encoding="utf-8-sig", newline="") as f:
            return [{"id": int(r["id"]), "name": r["name"], "genre": r.get("genre_text", "")}
                    for r in csv.DictReader(f)]
    token = os.environ.get("GJL_API_TOKEN")
    if not token:
        sys.exit("Задайте переменную окружения GJL_API_TOKEN или используйте --csv.")
    req = urllib.request.Request(args.api.rstrip("/") + "/products.php",
                                 headers={"Authorization": "Bearer " + token})
    with urllib.request.urlopen(req, timeout=15) as r:
        data = json.load(r)["data"]["products"]
    return [{"id": int(p["id"]), "name": p["name"], "genre": p.get("genre_text") or ""} for p in data]

def colors(pid):
    h = hashlib.sha256(str(pid).encode()).digest()
    hue = h[0] / 255
    def hsv(hh, s, v):
        import colorsys
        r, g, b = colorsys.hsv_to_rgb(hh % 1, s, v)
        return int(r * 255), int(g * 255), int(b * 255)
    return hsv(hue, .65, .55), hsv(hue + .12, .75, .16)

def make(item, path):
    top, bottom = colors(item["id"])
    img = Image.new("RGB", (W, H))
    px = ImageDraw.Draw(img)
    for y in range(H):                                   # вертикальный градиент
        t = y / (H - 1)
        px.line([(0, y), (W, y)], fill=tuple(int(top[i] + (bottom[i] - top[i]) * t) for i in range(3)))
    px.rectangle([0, 0, 7, H], fill=(102, 192, 244))     # акцентная полоса
    title_f, small_f = font(FONTS, 30), font(FONTS_REG, 15)
    lines = textwrap.wrap(item["name"], 20)[:3]
    if len(textwrap.wrap(item["name"], 20)) > 3:
        lines[-1] = lines[-1][:17] + "…"
    y = (H - len(lines) * 38) // 2 - 8
    for ln in lines:
        px.text((28, y), ln, font=title_f, fill=(255, 255, 255)); y += 38
    px.text((28, H - 34), (item["genre"] or "GamesJustLike")[:48], font=small_f, fill=(200, 215, 230))
    px.text((W - 28, 16), f"#{item['id']}", font=small_f, fill=(200, 215, 230), anchor="ra")
    img.save(path, "JPEG", quality=85, optimize=True)

def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--api", default="http://127.0.0.1:8081/v1/")
    ap.add_argument("--csv")
    ap.add_argument("--out", default="data-api/import")
    args = ap.parse_args()

    items = sorted(load_catalog(args), key=lambda x: x["id"])
    img_dir = os.path.join(args.out, "images")
    os.makedirs(img_dir, exist_ok=True)

    rows = []
    for it in items:
        fn = f"cover_{it['id']:04d}.jpg"        # имя файла не является ключом товара
        path = os.path.join(img_dir, fn)
        make(it, path)
        data = open(path, "rb").read()
        assert 0 < len(data) <= MAX_BYTES, fn
        rows.append((it["id"], fn, len(data), hashlib.sha256(data).hexdigest()))

    with open(os.path.join(args.out, "mapping.csv"), "w", encoding="utf-8", newline="") as f:
        w = csv.writer(f)
        w.writerow(["product_id", "filename", "file_size", "sha256"])
        w.writerows(rows)
    print(f"Готово: {len(rows)} обложек, средний размер {sum(r[2] for r in rows)//len(rows)} байт")

if __name__ == "__main__":
    main()
