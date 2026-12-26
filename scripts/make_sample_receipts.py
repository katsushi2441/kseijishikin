#!/usr/bin/env python3
"""デモと試験に使う、見本の領収書の画像を作る（店も人も架空）: /usr/bin/python3 scripts/make_sample_receipts.py
→ demo/demo_seed/receipts/*.jpg。帳簿の見本（demo_seed/seed.php）と、わざと食い違わせてあるものがある。"""
import pathlib, random
from PIL import Image, ImageDraw, ImageFont, ImageFilter
OUT = pathlib.Path(__file__).resolve().parent.parent / "demo" / "demo_seed" / "receipts"
F = "/usr/share/fonts/opentype/noto/NotoSansCJK-Regular.ttc"; FB = "/usr/share/fonts/opentype/noto/NotoSansCJK-Bold.ttc"
# [ファイル, 店, 住所, 日付の書き方, 金額, 但し書き, 宛名, 傾き]
R = [
    ("hotel", "見本ホテル", "見本県見本市駅前1-1", "2026年10月16日", 880000, "励ます会 会場費・飲食費として", "見本太郎後援会 様", 0.0),      # 帳簿と同じ
    ("insatsu", "株式会社見本印刷", "見本県見本市工場町9-1", "令和8年9月1日", 35800, "案内状 印刷代として", "見本太郎後援会 様", 1.2),      # 帳簿は 38,500円（数字の入れ違い）
    ("shoten", "見本書店", "見本県見本市駅前2-2", "2026/05/15", 12100, "書籍代として", "見本太郎後援会 様", -0.8),                           # 帳簿は 5月14日
    ("bungu", "見本文具店", "見本県見本市本町5-5", "2026年4月3日", 8800, "コピー用紙代として", "見本太郎後援会 様", 0.5),                  # 帳簿と同じ
    ("taxi", "見本タクシー株式会社", "見本県見本市南町7-7", "2026年8月3日", 4200, "乗車料金として", "上 様", -1.5),                          # 帳簿に無い
]
random.seed(7); OUT.mkdir(parents=True, exist_ok=True)
for name, shop, adr, date, amt, tadashi, to, rot in R:
    W, H = 900, 620; im = Image.new("RGB", (W, H), "#fbfaf5"); d = ImageDraw.Draw(im)
    d.rectangle([14, 14, W - 15, H - 15], outline="#333", width=3)
    d.text((W // 2 - 110, 36), "領 収 書", font=ImageFont.truetype(FB, 56), fill="#111")
    d.text((560, 120), date, font=ImageFont.truetype(F, 30), fill="#111")
    d.text((60, 170), to, font=ImageFont.truetype(F, 38), fill="#111"); d.line([60, 222, 520, 222], fill="#333", width=2)
    d.rectangle([150, 258, 750, 348], outline="#333", width=2, fill="#f0efe6")
    d.text((190, 270), "金額", font=ImageFont.truetype(F, 30), fill="#111"); d.text((330, 262), "￥{:,}－".format(amt), font=ImageFont.truetype(FB, 54), fill="#111")
    d.text((60, 380), "但し " + tadashi, font=ImageFont.truetype(F, 30), fill="#111"); d.text((60, 425), "上記正に領収いたしました", font=ImageFont.truetype(F, 26), fill="#111")
    d.text((470, 480), shop, font=ImageFont.truetype(FB, 34), fill="#111"); d.text((470, 530), adr, font=ImageFont.truetype(F, 24), fill="#111")
    d.ellipse([770, 470, 850, 550], outline="#c0392b", width=4); d.text((786, 492), "見本", font=ImageFont.truetype(FB, 24), fill="#c0392b")
    im = im.rotate(rot, expand=True, fillcolor="#d9d6cc", resample=Image.BICUBIC).filter(ImageFilter.GaussianBlur(0.6))
    px = im.load()
    for _ in range(2500): x, y = random.randrange(im.width), random.randrange(im.height); c = random.randrange(150, 230); px[x, y] = (c, c, c - 8)
    im.save(OUT / f"{name}.jpg", quality=72); print(OUT / f"{name}.jpg", (OUT / f"{name}.jpg").stat().st_size)
