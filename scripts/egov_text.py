#!/usr/bin/env python3
"""e-Gov 法令API v2 の JSON（law_full_text は XML）から、条文を読みやすい文字にする（試験と一覧づくりで使う）。
  python3 scripts/egov_text.py outputs/egov/<法令ID>.json 条番号（例 12_5 / 34_2_8）"""
import base64, json, re, sys
import xml.etree.ElementTree as ET


def load(path):
    d = json.load(open(path, encoding="utf-8"))
    ft = d["law_full_text"]
    root = ET.fromstring(base64.b64decode(ft)) if isinstance(ft, str) else None
    return d, root


def clean(e):
    return "".join(t for x in e.iter() if x.tag != "Rt" for t in [x.text or ""] + ([x.tail or ""] if x is not e and False else []))


def txt(e):
    out = []
    def walk(x):
        if x.tag == "Rt":
            return
        if x.text: out.append(x.text)
        for c in x: walk(c); 
        if x.tail and x is not e: out.append(x.tail)
    walk(e)
    return re.sub(r"[ \t\r]+", "", "".join(out))


def article(root, num):
    for a in root.find(".//MainProvision").iter("Article"):
        if a.get("Num") == num:
            return a
    return None


if __name__ == "__main__":
    d, root = load(sys.argv[1])
    print(d["revision_info"]["law_revision_id"])
    for num in sys.argv[2:]:
        a = article(root, num)
        print("====", num)
        print(txt(a) if a is not None else "（無い）")
