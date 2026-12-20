#!/usr/bin/env python3
"""デモの見本の SDS（PDF・架空）を作る。demo/demo_seed/sample_sds.pdf
実在の会社・製品のものではない。中身は「見本」と分かる短い文だけ（物質の性質・有害性の説明は書かない）。
  /usr/bin/python3 scripts/make_demo_sds.py"""
import pathlib
from reportlab.lib.pagesizes import A4
from reportlab.pdfbase import pdfmetrics
from reportlab.pdfbase.cidfonts import UnicodeCIDFont
from reportlab.pdfgen import canvas

out = pathlib.Path(__file__).resolve().parent.parent / "demo" / "demo_seed" / "sample_sds.pdf"
pdfmetrics.registerFont(UnicodeCIDFont("HeiseiKakuGo-W5"))
c = canvas.Canvas(str(out), pagesize=A4)
w, h = A4
c.setFont("HeiseiKakuGo-W5", 18)
c.drawString(60, h - 80, "安全データシート（デモの見本・架空）")
c.setFont("HeiseiKakuGo-W5", 11)
lines = [
    "これは Kurage 化学物質管理台帳のデモのために作った架空の見本です。",
    "実在の会社・製品の SDS ではありません。",
    "",
    "1. 化学品及び会社情報",
    "   製品名：見本の製品（架空）",
    "   会社名：見本化学株式会社（架空）",
    "",
    "3. 組成及び成分情報",
    "   （見本のため省略。台帳の画面に入っている成分も見本の値です）",
    "",
    "実際の製品の成分と含有率は、その製品の SDS で確かめてください。",
]
y = h - 120
for s in lines:
    c.drawString(60, y, s)
    y -= 20
c.showPage()
c.save()
print(out)
