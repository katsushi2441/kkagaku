#!/usr/bin/env python3
"""厚生労働省「労働安全衛生法に基づくラベル表示・ＳＤＳ交付等の義務対象物質」の Excel を、
台帳の「CSV で取り込む」の形（区分,番号,名称,CAS,いつから,備考）に直す（画面から Excel をそのまま取り込めないときの予備）。
  python3 scripts/mhlw_list_to_csv.py 001708896.xlsx > list.csv

・出典: 厚生労働省ホームページ（公共データ利用規約 第1.0版 PDL1.0）。この CSV はそれを加工して作ったもの。
・CAS 番号は CAS（米国化学会）の知的財産です。作った CSV は自社の台帳の取り込みだけに使い、配らないでください。
・厚生労働省の注のとおり、CAS 番号は法令では規定されない参考で、当否の判断は物質名で行います。
"""
import csv
import re
import sys
import unicodedata
import pathlib

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
from xlsx_rows import rows  # noqa: E402

SHEET = "未施行分含む全対象全物質及び裾切値一覧"


def main():
    if len(sys.argv) < 2:
        sys.exit(__doc__)
    sh = rows(sys.argv[1]).get(SHEET)
    if sh is None:
        sys.exit(f"シート「{SHEET}」が見つかりません（版が変わったときは画面の取り込みか、CSV を手で作ってください）")
    w = csv.writer(sys.stdout)
    w.writerow(["区分", "番号", "名称", "CAS", "いつから", "備考"])
    sec, last, sub = None, "", 0
    for r in sh:
        r = list(r) + [""] * 8
        a = str(r[0] or "").strip()
        if "施行令別表第３第１号" in a: sec, last = "R3", ""; continue
        if "施行令別表第９" in a: sec, last = "R9", ""; continue
        if "規則別表第２" in a: sec, last = "S2", ""; continue
        if a.startswith("備考"): sec = None; continue
        name = str(r[2] or "").strip()
        no = unicodedata.normalize("NFKC", str(r[1] or "")).strip()
        if not sec or not name or "番号" in no:
            continue
        if no and re.fullmatch(r"\d+(の\d+)*", no):
            last, sub = no, 0
        elif not no and not a and last:
            sub += 1
            no = f"{last}.{sub}"   # 番号の無い内訳の行は「親の番号.連番」にする
        else:
            continue
        cas = unicodedata.normalize("NFKC", str(r[4] or "")).replace("\n", " ").strip()
        flat = lambda x: " ".join(str(x or "").split())
        w.writerow([sec, no, flat(name), cas, "", flat(r[7])])

if __name__ == "__main__":
    main()
