#!/usr/bin/env python3
"""画面を通しで確かめる。
デモの置き場（tests/serve_local.sh 18345 demo）:
  説明のページ → ホーム（見本）→ 製品を SDS の文から作る・PDF を添付 → 照合 → RA の記録・印刷 → 期限の一覧 → CSV → 選任 → スマホ幅
普通の置き場（tests/serve_local.sh 18401・合言葉 localtest・AI の窓口の合言葉 testtoken123）も --plain で:
  ログイン → 厚生労働省の Excel を取り込む → CAS で照合 → AI の窓口（?api=mcp）を合言葉あり・なしで
  /usr/bin/python3 tests/e2e.py [デモの URL] [--plain 普通の URL]
公開したデモにも使える: /usr/bin/python3 tests/e2e.py https://proto.exbridge.jp/kkagaku/kkagaku.php --ai（--ai で AI の下書きも試す）
撮影は outputs/shots/e2e_*.png。
"""
import json
import pathlib
import re
import sys
import urllib.request

from playwright.sync_api import sync_playwright

ROOT = pathlib.Path(__file__).resolve().parent.parent
argv = sys.argv[1:]
AI = "--ai" in argv   # AI の下書きも試す（デモの AI につながっているとき）
argv = [a for a in argv if a != "--ai"]
PLAIN = None
if "--plain" in argv:
    i = argv.index("--plain"); PLAIN = argv[i + 1]; del argv[i:i + 2]
URL = argv[0] if argv else "http://127.0.0.1:18345/kkagaku.php"
LP = URL.rsplit("/", 1)[0] + "/"
SHOTS = ROOT / "outputs" / "shots"
SHOTS.mkdir(parents=True, exist_ok=True)
PDF = ROOT / "demo" / "demo_seed" / "sample_sds.pdf"
XLSX = ROOT / "outputs" / "src" / "001708896.xlsx"
errors, n = [], [0]
SDS = """安全データシート（試験）
製品名：試験用洗浄剤Ｚ（e2e）
会社名：見本化学株式会社
作成日：2017年5月1日
3. 組成及び成分情報
ジクロロメタン　75-09-2　60〜70%
1-ブタノール　71-36-3　<5%"""


def check(what, got, want):
    n[0] += 1
    ok = got == want
    print(f"  {'OK' if ok else 'NG'}  {what}: {got!r}" + ("" if ok else f"（答え {want!r}）"))
    if not ok:
        errors.append(what)


def open_details(page):
    page.evaluate("document.querySelectorAll('details').forEach(d => d.open = true)")


def no_overflow(page):
    return page.evaluate("document.scrollingElement.scrollWidth <= window.innerWidth + 1")


def mcp(url, token, cmd, args=None):
    req = urllib.request.Request(url + "?api=mcp", data=json.dumps({"cmd": cmd, "args": args or {}}).encode(), method="POST",
                                 headers={"Content-Type": "application/json", **({"X-KKAGAKU-Token": token} if token else {})})
    try:
        with urllib.request.urlopen(req, timeout=30) as r:
            return r.status, json.loads(r.read())
    except urllib.error.HTTPError as e:
        return e.code, json.loads(e.read() or b"{}")


with sync_playwright() as p:
    b = p.chromium.launch()
    ctx = b.new_context(viewport={"width": 1280, "height": 900}, locale="ja-JP", accept_downloads=True)
    page = ctx.new_page()
    page.on("pageerror", lambda e: errors.append(f"JS: {e}"))

    def dl(url):
        with page.expect_download() as d:
            page.evaluate("u => { const a = document.createElement('a'); a.href = u; document.body.appendChild(a); a.click(); a.remove(); }", url)
        return pathlib.Path(d.value.path()).read_text(encoding="utf-8-sig")

    print("■ 説明のページ")
    page.goto(LP)
    check("題名に 化学物質管理者・SDS・リスクアセスメント", all(k in page.title() for k in ("化学物質管理者", "SDS", "リスクアセスメント")), True)
    check("noindex が無い", page.locator("meta[name=robots][content*=noindex]").count(), 0)
    check("説明のページに「無料」と書いていない", "無料" in ctx.request.get(LP).text(), False)
    check("説明のページに「最終判断は化学物質管理者」", "最終判断は化学物質管理者" in page.inner_text("body"), True)
    page.screenshot(path=str(SHOTS / "e2e_lp.png"), full_page=True)
    page.click("a.btn:has-text('デモを開く')")
    page.wait_for_url(re.compile(r"kkagaku\.php"))

    print("■ ホーム（見本のデータ）")
    body = page.inner_text("body")
    check("見直しの過ぎた記録が出る", "過ぎ" in body, True)
    check("選任の記録がない事業場が出る", "選任の記録がない" in body, True)
    check("足もとに「目安…最終判断は化学物質管理者」", "最終判断は化学物質管理者" in body, True)
    page.screenshot(path=str(SHOTS / "e2e_home.png"), full_page=True)

    if AI:
        print("■ AI の下書き（SDS を貼る）")
        page.goto(URL + "?p=product_edit")
        open_details(page)
        page.fill("textarea[name=sds_text]", SDS)
        page.click("button[name=act][value=ai]")
        page.wait_for_load_state(timeout=180000)
        check("AI：製品名", page.locator("input[name=name]").input_value(), "試験用洗浄剤Ｚ（e2e）")
        cas = page.locator("input[name='c_cas[]']").evaluate_all("els => els.map(e => e.value)")
        check("AI：ジクロロメタンの CAS が入る", "75-09-2" in cas, True)
        page.screenshot(path=str(SHOTS / "e2e_ai.png"), full_page=True)

    print("■ 製品を足す（SDS の文から読み取り・PDF を添付）")
    page.goto(URL + "?p=product_edit")
    open_details(page)
    page.fill("textarea[name=sds_text]", SDS)
    page.click("button[name=act][value=rules]")
    page.wait_for_load_state()
    check("製品名（全角の括弧のまま）", page.locator("input[name=name]").input_value(), "試験用洗浄剤Ｚ（e2e）")
    check("作成日", page.locator("input[name=sds_issued]").input_value(), "2017-05-01")
    check("1行目の成分", [page.locator("input[name='c_name[]']").nth(0).input_value(), page.locator("input[name='c_cas[]']").nth(0).input_value()], ["ジクロロメタン", "75-09-2"])
    check("含有率は書いてあるとおり", page.locator("input[name='c_pct[]']").nth(0).input_value(), "60〜70%")
    page.set_input_files("input[name=sds]", str(PDF))
    page.screenshot(path=str(SHOTS / "e2e_product_edit.png"), full_page=True)
    page.click("button[name=act][value=save]")
    page.wait_for_url(re.compile(r"p=product&id="))
    pid = re.search(r"id=(\d+)", page.url).group(1)
    body = page.inner_text("body")
    check("ジクロロメタンは一覧に載っている（見本の CAS）", "一覧に載っている" in body, True)
    check("SDS の PDF が付いた", "sample_sds.pdf" in body, True)
    check("SDS が古い（2017年）", "年以上前" in body, True)
    r = ctx.request.get(URL + f"?p=sds&id={pid}")
    check("SDS の PDF を開ける", (r.status, r.body()[:5]), (200, b"%PDF-"))
    page.screenshot(path=str(SHOTS / "e2e_product.png"), full_page=True)

    print("■ 照合の結果")
    page.goto(URL + "?p=check&only=listed")
    body = page.inner_text("body")
    check("試験用洗浄剤Ｚが載っている成分の一覧に出る", "試験用洗浄剤Ｚ" in body, True)
    check("可塑剤は「令和9年4月1日から一覧に入る」", "令和9年4月1日から一覧に入る" in body, True)
    check("出どころ（法令の版）が出る", "安衛則" in body or "労働安全衛生規則" in body, True)
    csv = dl(URL + "?p=csv&t=check")
    check("照合の CSV にジクロロメタン", "ジクロロメタン" in csv, True)

    print("■ リスクアセスメントの記録")
    page.goto(URL + "?p=ra_edit")
    page.fill("input[name=title]", "e2e 洗浄槽での脱脂")
    page.fill("textarea[name=work]", "1日1時間、開放の洗浄槽（試験）")
    open_details(page)
    page.check(f"input[name='products[]'][value='{pid}']")
    page.click("button[name=act][value=subst]")
    page.wait_for_load_state()
    check("選んだ製品の成分から対象物の名称が入る", "ジクロロメタン" in page.locator("textarea[name=substances]").input_value(), True)
    page.fill("input[name=done_on]", "2026-12-01")
    page.fill("input[name=done_by]", "化学 太郎")
    page.select_option("select[name=trig]", "1")
    page.fill("input[name=method]", "自社の手順（試験）")
    page.fill("textarea[name=result]", "試験の結果のメモ")
    page.fill("input[name='a_what[]'] >> nth=0", "局所排気装置の点検")
    page.fill("input[name='a_owner[]'] >> nth=0", "設備課")
    page.fill("input[name='a_due[]'] >> nth=0", "2026-12-25")
    if page.locator("input[name=next_review]").count():
        page.fill("input[name=next_review]", "2027-01-10")
    page.select_option("select[name=notice_method]", "1")
    page.click("button[name=act][value=save]")
    page.wait_for_url(re.compile(r"p=ra_view&id="))
    rid = re.search(r"id=(\d+)", page.url).group(1)
    body = page.inner_text("body")
    check("記録に作業・実施者・措置", all(k in body for k in ("e2e 洗浄槽での脱脂", "化学 太郎", "局所排気装置の点検")), True)
    page.goto(URL + f"?p=ra_print&id={rid}")
    body = page.inner_text("body")
    check("印刷に記録の4事項の見出しと対象物", all(k in body for k in ("リスクアセスメント対象物の名称", "業務の内容", "ジクロロメタン")), True)
    check("印刷に化学物質管理者の確認欄", "化学物質管理者" in body, True)
    page.screenshot(path=str(SHOTS / "e2e_ra_print.png"), full_page=True)

    print("■ 期限と一覧")
    page.goto(URL + "?p=due")
    body = page.inner_text("body")
    check("見直しが近い記録に e2e の記録", "e2e 洗浄槽での脱脂" in body, True)
    check("期限が近い措置に点検", "局所排気装置の点検" in body, True)
    check("SDS が古い製品に試験用洗浄剤Ｚ", "試験用洗浄剤Ｚ" in body, True)
    page.screenshot(path=str(SHOTS / "e2e_due.png"), full_page=True)
    for t in ("due_ra", "due_act", "due_sds", "due_listed", "ra", "products"):
        c = dl(URL + f"?p=csv&t={t}")
        check(f"CSV {t} が読める（見出し＋行）", len(c.strip().splitlines()) >= 2, True)

    print("■ 選任の記録")
    page.goto(URL + "?p=person")
    page.select_option("select[name=site_id]", index=1)
    page.select_option("select[name=role]", "kanri")
    page.fill("input[name=name]", "e2e 管理者")
    page.fill("input[name=appointed_on]", "2026-12-01")
    page.locator("button.btn:has-text('保存')").click()
    page.wait_for_url(re.compile(r"p=people"))
    check("選任の一覧に出る", "e2e 管理者" in page.inner_text("body"), True)
    check("保存期間の目安に則第34条の2の8", "第34条の2の8" in page.inner_text("body"), True)
    page.screenshot(path=str(SHOTS / "e2e_people.png"), full_page=True)

    print("■ 一覧の検索")
    page.goto(URL + "?p=lists")
    page.locator("a[href*='p=list&id=']").first.click()
    page.wait_for_load_state()
    if page.locator("input[name=q]").count():
        page.fill("input[name=q]", "トルエン")
        page.locator("input[name=q]").press("Enter")
        page.wait_for_load_state()
    check("名称でトルエン（S2-1437）", "1437" in page.inner_text("body"), True)

    print("■ スマホ幅（390px）")
    m = b.new_context(viewport={"width": 390, "height": 844}, locale="ja-JP", is_mobile=True, storage_state=ctx.storage_state())
    mp = m.new_page()
    for q, name in (("", "home"), ("?p=products", "products"), ("?p=product&id=" + pid, "product"), ("?p=check", "check"), ("?p=ra_view&id=" + rid, "ra"),
                    ("?p=ra_edit&id=" + rid, "ra_edit"), ("?p=due", "due"), ("?p=people", "people"), ("?p=lists", "lists"), ("?p=product_edit&id=" + pid, "product_edit")):
        mp.goto(URL + q)
        check(f"横にはみ出さない（{name}）", no_overflow(mp), True)
        mp.screenshot(path=str(SHOTS / f"e2e_m_{name}.png"), full_page=True)
    mp.goto(LP)
    check("横にはみ出さない（説明のページ）", no_overflow(mp), True)
    mp.screenshot(path=str(SHOTS / "e2e_m_lp.png"), full_page=True)

    if PLAIN:
        print("■ 普通の置き場: ログイン → 厚生労働省の Excel を取り込む")
        c2 = b.new_context(viewport={"width": 1280, "height": 900}, locale="ja-JP")
        q = c2.new_page()
        q.goto(PLAIN)
        q.fill("input[name=pass]", "localtest")
        q.locator("button.btn").click()
        q.wait_for_load_state()
        check("ログインできた", "ログアウト" in q.inner_text("body"), True)
        q.goto(PLAIN + "?p=lists")
        q.set_input_files("input[name=xlsx]", str(XLSX))
        q.click("button[name=act][value=mhlw_file]")
        q.wait_for_load_state(timeout=120000)
        body = q.inner_text("body")
        check("取り込めた（令和８年６月５日更新）", "令和８年６月５日" in body or "令和8年6月5日" in body, True)
        q.screenshot(path=str(SHOTS / "e2e_plain_lists.png"), full_page=True)
        q.goto(PLAIN + "?p=product_edit")
        open_details(q)
        q.fill("textarea[name=csv_text]", "トルエン,108-88-3,30%,\n水,7732-18-5,70%,")
        q.click("button[name=act][value=csv]")
        q.wait_for_load_state()
        q.fill("input[name=name]", "e2e 塗料")
        q.click("button[name=act][value=save]")
        q.wait_for_url(re.compile(r"p=product&id="))
        body = q.inner_text("body")
        check("トルエンは CAS で一覧に載っている（1437）", "1437" in body and "一覧に載っている" in body, True)
        check("水は一致なし", "一致なし" in body, True)
        print("■ AI の窓口（?api=mcp）")
        check("合言葉なしは 401/403", mcp(PLAIN, "", "products")[0] in (401, 403), True)
        check("違う合言葉は 401/403", mcp(PLAIN, "wrong", "products")[0] in (401, 403), True)
        st, j = mcp(PLAIN, "testtoken123", "products")
        check("products に e2e 塗料", st == 200 and "e2e 塗料" in json.dumps(j, ensure_ascii=False), True)
        st, j = mcp(PLAIN, "testtoken123", "list_search", {"q": "108-88-3"})
        check("list_search で CAS からトルエン", st == 200 and "トルエン" in json.dumps(j, ensure_ascii=False), True)
        for cmd in ("check", "ra_list", "due", "people"):
            st, j = mcp(PLAIN, "testtoken123", cmd)
            check(f"{cmd} が返る", st == 200 and j.get("ok") is True, True)
        st, j = mcp(PLAIN, "testtoken123", "delete_all")
        check("知らない命令は断る", j.get("ok") is True, False)
    b.close()
print(f"\n確かめた数: {n[0]}  エラー: {errors or 'なし'}")
sys.exit(1 if errors else 0)
