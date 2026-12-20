#!/usr/bin/env python3
"""同梱の一覧（public/kkagaku_list.php）を、一次情報（e-Gov 法令API）から作り直す。

  /usr/bin/python3 scripts/build_list.py [--fetch] [--check]
  --check は書かずに、同梱の一覧と一致するかだけを確かめる（tests/verify_egov.py が使う）。

一覧 = 労働安全衛生法でラベル表示・SDS 交付（通知）の義務の対象になる物（リスクアセスメント対象物）
  1. 労働安全衛生法施行令（347CO0000000318）別表第三 第一号 1〜7（製造許可物質。令第十八条第四号・第十八条の二第四号）
  2. 同 別表第九（令第十八条第一号・第十八条の二第一号）
  3. 労働安全衛生規則（347M50002000032）別表第二（則第三十条・第三十四条の二 ＝ 令第十八条第二号・第十八条の二第二号）
     … 未施行の版（令和9年4月1日・令和10年4月1日）も取り、いつから一覧に入るかを付ける

材料（--fetch で取り直す。ふだんは outputs/egov/ に取ってあるものを使う）:
  e-Gov 法令API v2 https://laws.e-gov.go.jp/api/2/law_data/<法令ID または版ID>
法令の本文は著作権の目的とならない（著作権法第十三条）。

CAS 登録番号は入れない（data/NOTICE.md）。CAS は利用者が厚生労働省の一覧（Excel）を台帳に取り込んで持つ。
厚生労働省の一覧（outputs/src/001708896.xlsx があれば）と名称を突き合わせ、違いを出す。
"""
import base64
import json
import pathlib
import re
import sys
import unicodedata
import urllib.request
import xml.etree.ElementTree as ET

ROOT = pathlib.Path(__file__).resolve().parent.parent
sys.path.insert(0, str(ROOT / "scripts"))
EGOV = ROOT / "outputs" / "egov"
EGOV.mkdir(parents=True, exist_ok=True)
OUT = ROOT / "public" / "kkagaku_list.php"
UA = "Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36"
REI = "347CO0000000318"
SOKU = "347M50002000032"
# 則 別表第二 の版（施行日ごと）。今の版・令和9年4月1日の版・令和10年4月1日の版
SOKU_REVS = [("", SOKU), ("2027-04-01", "347M50002000032_20270401_508M60000100112"), ("2028-04-01", "347M50002000032_20280401_508M60000100068")]
KANNUM = {"〇": 0, "一": 1, "二": 2, "三": 3, "四": 4, "五": 5, "六": 6, "七": 7, "八": 8, "九": 9}


def get(lid):
    p = EGOV / f"{lid}.json"
    if "--fetch" in sys.argv or not p.exists():
        req = urllib.request.Request(f"https://laws.e-gov.go.jp/api/2/law_data/{lid}?law_full_text_format=xml&response_format=json", headers={"User-Agent": UA})
        with urllib.request.urlopen(req, timeout=180) as r:
            p.write_bytes(r.read())
    d = json.loads(p.read_text(encoding="utf-8"))
    return d, ET.fromstring(base64.b64decode(d["law_full_text"]))


def txt(e):
    """要素の文字（ルビの読み Rt は除く）。"""
    out = []

    def walk(x, top):
        if x.tag == "Rt":
            if x.tail: out.append(x.tail)
            return
        if x.text: out.append(x.text)
        for c in x: walk(c, False)
        if x.tail and not top: out.append(x.tail)
    walk(e, True)
    return re.sub(r"\s+", "", "".join(out))


def kan2int(s):
    total, cur = 0, 0
    for ch in s:
        if ch in KANNUM: cur = KANNUM[ch]
        elif ch == "十": total += (cur or 1) * 10; cur = 0
        elif ch == "百": total += (cur or 1) * 100; cur = 0
    return total + cur


def table(root, title):
    for t in root.iter("AppdxTable"):
        if txt(t.find("AppdxTableTitle")).startswith(title):
            return t
    raise SystemExit(f"{title} が見つからない")


def soku_rows(root):
    t = table(root, "別表第２")
    rows = [[txt(c) for c in r.findall("TableColumn")] for r in t.iter("TableRow")]
    assert rows[0][:2] == ["項", "物"], rows[0]
    out = {}
    for r in rows[1:]:
        no = unicodedata.normalize("NFKC", r[0])
        if r[1] == "削除":
            continue
        out[no] = (r[1], r[2] if len(r) > 2 else "")
    return out


def main():
    items = []
    # 1. 令 別表第三 第一号 1〜7
    d_rei, rei = get(REI)
    t3 = table(rei, "別表第三")
    first = t3.find(".//Item")   # 第一号（第一類物質）
    n = 0
    for sub in first.iter("Subitem1"):
        no = unicodedata.normalize("NFKC", txt(sub.find("Subitem1Title")))
        name = txt(sub.find("Subitem1Sentence"))
        if no.isdigit() and 1 <= int(no) <= 7:
            items.append(["R3-" + no, "R3", no, name, "", "", "", ""]); n += 1
    assert n == 7, f"別表第三第一号 1〜7 が {n}"
    # 2. 令 別表第九
    t9 = table(rei, "別表第九")
    n = 0
    for it in t9.iter("Item"):
        no = str(kan2int(txt(it.find("ItemTitle"))))
        items.append(["R9-" + no, "R9", no, txt(it.find("ItemSentence")), "", "", "", ""]); n += 1
    assert n == 33, f"別表第九が {n}"
    # 3. 則 別表第二（版ごと）
    revs = {}
    for date, lid in SOKU_REVS:
        d, root = get(lid)
        revs[date] = (d["revision_info"]["law_revision_id"], soku_rows(root))
    last = revs[SOKU_REVS[-1][0]][1]
    gone = [no for no in revs[""][1] if no not in last]
    if gone:
        print(f"！ 今の版にあって令和10年の版に無い番号: {gone[:10]}", file=sys.stderr)
    renamed = 0
    for no, (name, note) in last.items():
        seen = [(date, revs[date][1][no][0]) for date, _ in SOKU_REVS if no in revs[date][1]]
        frm, first = seen[0]
        prev, until = "", ""
        if first != name:   # 範囲が広がって名前が変わる（例「オルト―アニシジン」→「…及びその塩酸塩」）
            renamed += 1
            prev = first
            until = next(d for d, n in seen if n == name)
        items.append(["S2-" + no, "S2", no, name, frm, note, prev, until])
    ver = {"rei": d_rei["revision_info"]["law_revision_id"], "soku": [revs[k][0] for k, _ in SOKU_REVS]}
    counts = {"R3": 7, "R9": 33, "S2": len(last), "S2_now": sum(1 for x in items if x[1] == "S2" and x[4] == ""),
              "S2_2027": sum(1 for x in items if x[4] == "2027-04-01"), "S2_2028": sum(1 for x in items if x[4] == "2028-04-01")}
    print(f"一覧: 令別表第三第一号 7・令別表第九 33・則別表第二 {counts['S2']}（今 {counts['S2_now']}・令和9年4月から {counts['S2_2027']}・令和10年4月から {counts['S2_2028']}）"
          + (f"・名前が版で変わる {renamed}" if renamed else ""))
    xcheck(items)
    php = render(items, ver, counts)
    if "--check" in sys.argv:
        same = OUT.exists() and OUT.read_text(encoding="utf-8") == php
        print("同梱の一覧と一致" if same else "！ 同梱の一覧と違う（scripts/build_list.py で作り直す）")
        return 0 if same else 1
    OUT.write_text(php, encoding="utf-8")
    print(f"書いた: {OUT}（{len(items)} 件）")
    return 0


def norm(s):
    s = unicodedata.normalize("NFKC", s or "")
    s = re.sub(r"[‐‑‒–—―−－ー\-]", "-", s)
    s = re.sub(r"[’′‘`]", "'", s)
    s = s.translate(str.maketrans("ァィゥェォャュョッヮ", "アイウエオヤユヨツワ"))   # 法令の古い書き方（フエニル）と揃える
    return re.sub(r"\s+", "", s)


def xcheck(items):
    """厚生労働省の一覧（Excel）と名称を突き合わせる（あれば）。"""
    x = ROOT / "outputs" / "src" / "001708896.xlsx"
    if not x.exists():
        print("（厚生労働省の一覧 outputs/src/001708896.xlsx が無いので突き合わせは省く）")
        return
    from xlsx_rows import rows
    sh = rows(str(x))["未施行分含む全対象全物質及び裾切値一覧"]
    sec, mh = None, {}
    for r in sh:
        a = str(r[0] or "") if r else ""
        if "施行令別表第３第１号" in a: sec = "R3"
        elif "施行令別表第９" in a: sec = "R9"
        elif "規則別表第２" in a: sec = "S2"
        elif sec and len(r) > 2 and r[1] and r[2] and str(r[0] or "").strip().isdigit():
            mh[f"{sec}-{unicodedata.normalize('NFKC', str(r[1])).strip()}"] = str(r[2])
    ours = {i[0]: i[3] for i in items}
    withnote = {i[0]: i[3] + ("（" + i[5] + "）" if i[5] else "") for i in items}
    only_m = sorted(set(mh) - set(ours)); only_o = sorted(set(ours) - set(mh))
    diff = [(k, ours[k], mh[k]) for k in ours if k in mh and norm(ours[k]) != norm(mh[k]) and norm(withnote[k]) != norm(mh[k])]
    print(f"厚生労働省の一覧（令和8年6月5日更新）と突き合わせ: 番号 {len(mh)}・こちら {len(ours)}・厚労省だけ {len(only_m)}・こちらだけ {len(only_o)}・名称の違い {len(diff)}")
    for k in only_m[:10]: print("   厚労省だけ", k, mh[k])
    for k in only_o[:10]: print("   こちらだけ", k, ours[k])
    for k, a, b in diff[:20]: print("   違い", k, "| e-Gov:", a, "| 厚労省:", b)


def render(items, ver, counts):
    def q(s): return "'" + s.replace("\\", "\\\\").replace("'", "\\'") + "'"
    lines = [
        "<?php",
        "/**",
        " * Kurage 化学物質管理台帳 — 同梱の一覧（scripts/build_list.py が e-Gov 法令API から作る。手で直さない）。",
        " * 労働安全衛生法でラベル表示・SDS 交付（通知）の義務の対象になる物（リスクアセスメント対象物）の番号と名称。",
        " *   R3 = 労働安全衛生法施行令 別表第三 第一号 1〜7 ／ R9 = 同 別表第九 ／ S2 = 労働安全衛生規則 別表第二",
        " * 各行: array(キー, 区分, 番号, 名称（いちばん新しい版）, いつから一覧に入るか（空＝施行済み）, 法令の備考, 今の名称（変わる前）, 名称が変わる日)",
        " * CAS 登録番号は入れていない（data/NOTICE.md）。CAS は利用者が厚生労働省の一覧（Excel）を取り込んで持つ。",
        " * MIT License / (c) 株式会社エクスブリッジ（法令の本文は著作権の目的とならない・著作権法第十三条）",
        " */",
        "declare(strict_types=1);",
        f"const KK_LIST_EGOV_REI = {q(ver['rei'])};",
        f"const KK_LIST_EGOV_SOKU = {q(' / '.join(ver['soku']))};",
        f"const KK_LIST_COUNTS = array('R3' => {counts['R3']}, 'R9' => {counts['R9']}, 'S2' => {counts['S2']}, 'S2_now' => {counts['S2_now']}, 'S2_2027' => {counts['S2_2027']}, 'S2_2028' => {counts['S2_2028']});",
        "function kk_bundled_list(): array",
        "{",
        "    return array(",
    ]
    for i in items:
        lines.append("        array(" + ", ".join(q(str(v)) for v in i) + "),")
    lines += ["    );", "}", ""]
    return "\n".join(lines)


if __name__ == "__main__":
    sys.exit(main())
