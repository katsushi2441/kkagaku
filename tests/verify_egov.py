#!/usr/bin/env python3
"""同梱の一覧と、制度の日数・年数を、一次情報（e-Gov 法令API）と突き合わせる。
  /usr/bin/python3 tests/verify_egov.py [--fetch]
1. scripts/build_list.py --check … 一覧（区分・番号・名称・いつから）を e-Gov から作り直して同梱のものと比べる
2. 則第12条の5・第12条の6（14日・周知）、第34条の2の5第2項（5年）、第34条の2の7（時期の3つ）、
   第34条の2の8（3年・周知の3つ）、第577条の2第5項・第11項（5年／3年／30年）を、kkagaku_seido.php の値と比べる
"""
import json
import pathlib
import subprocess
import sys

ROOT = pathlib.Path(__file__).resolve().parent.parent
sys.path.insert(0, str(ROOT / "scripts"))
from egov_text import article, load, txt  # noqa: E402

bad, n = [], [0]


def check(what, ok):
    n[0] += 1
    print(f"  {'OK' if ok else 'NG'}  {what}")
    if not ok:
        bad.append(what)


args = ["/usr/bin/python3", str(ROOT / "scripts" / "build_list.py"), "--check"] + (["--fetch"] if "--fetch" in sys.argv else [])
r = subprocess.run(args, capture_output=True, text=True)
print(r.stdout.strip()[-400:])
check("一覧が e-Gov の別表と一致", r.returncode == 0)

d, root = load(ROOT / "outputs" / "egov" / "347M50002000032.json")


def para(num, p):
    a = article(root, num)
    for x in a.iter("Paragraph"):
        if x.get("Num") == str(p):
            return txt(x)
    return ""


php = subprocess.run(["php", "-r", "require '" + str(ROOT / "public" / "kkagaku_seido.php") + "'; echo json_encode(array('rules' => kk_role_rules(), 'trig' => kk_ra_triggers(), 'notice' => kk_ra_notice_methods(), 'ret' => kk_retention(), 'sds' => KK_SDS_REVIEW_YEARS_LAW), JSON_UNESCAPED_UNICODE);"],
                     capture_output=True, text=True, check=True)
s = json.loads(php.stdout)
k, h = s["rules"]["kanri"], s["rules"]["hogogu"]
check("則12条の5第3項: 事由発生から14日以内（kanri days=14）", "十四日以内" in para("12_5", 3) and k["days"] == 14)
check("則12条の5第5項: 氏名を周知", "氏名" in para("12_5", 5) and "周知" in para("12_5", 5))
check("則12条の5第3項: 講習を修了した者（製造する事業場）", "講習を修了した者" in para("12_5", 3))
check("則12条の6第2項: 14日以内（hogogu days=14）", "十四日以内" in para("12_6", 2) and h["days"] == 14)
check("則12条の6第4項: 氏名を周知", "氏名" in para("12_6", 4) and "周知" in para("12_6", 4))
check("則34条の2の5第2項: 5年以内ごとに確認（KK_SDS_REVIEW_YEARS_LAW=5）", "五年以内ごとに一回" in para("34_2_5", 2) and s["sds"] == 5)
a7 = para("34_2_7", 1)
check("則34条の2の7第1項: 時期は3つ（原材料・作業の方法・危険性又は有害性等の変化）", all(w in a7 for w in ("原材料", "作業の方法又は手順", "危険性又は有害性等について変化")) and len([x for x in s["trig"] if x != "9"]) == 3)
a8 = para("34_2_8", 1)
check("則34条の2の8第1項: 次のリスクアセスメントまで・3年以内に次を行ったら3年間", "三年以内" in a8 and "三年間" in a8 and "3年" in s["ret"][0]["term"])
a82 = para("34_2_8", 2)
check("則34条の2の8第2項: 周知の方法は3つ（掲示・書面・ファイルと機器）", all(w in a82 for w in ("掲示", "書面", "機器")) and len(s["notice"]) == 3)
check("則577条の2第5項: 健康診断個人票 5年・がん原性物質 30年", "五年間" in para("577_2", 5) and "三十年間" in para("577_2", 5) and "5年" in s["ret"][2]["term"] and "30年" in s["ret"][2]["term"])
check("則577条の2第11項: 記録 3年・がん原性物質 30年", "三年間" in para("577_2", 11) and "三十年間" in para("577_2", 11) and "3年" in s["ret"][1]["term"] and "30年" in s["ret"][1]["term"])
print(f"\n確かめた数: {n[0]}  違い: {bad or 'なし'}  （e-Gov 版 {d['revision_info']['law_revision_id']}）")
sys.exit(1 if bad else 0)
