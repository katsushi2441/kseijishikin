#!/usr/bin/env python3
"""画面の試験（Playwright）。先に tests/serve_local.sh でサーバーを立てる。

  tests/serve_local.sh 18306 demo &   →  /usr/bin/python3 tests/e2e.py http://127.0.0.1:18306 demo
  tests/serve_local.sh 18307 &        →  /usr/bin/python3 tests/e2e.py http://127.0.0.1:18307

demo は、見本の帳簿で画面・幅・足す・直す・取り込み・消すを確かめ、outputs/shots/ に画面の写しを置く。
普通のほうは、合言葉・2つ置いたときの分かれ方・AI の窓口を確かめる。
"""
import json, pathlib, sys, urllib.request, urllib.error
from playwright.sync_api import sync_playwright

BASE = sys.argv[1].rstrip("/"); DEMO = len(sys.argv) > 2 and sys.argv[2] == "demo"; AI = "noai" not in sys.argv   # 領収書を本物の AI で読む（デモの設定の送り先）。noai を付けると飛ばす
SHOTS = pathlib.Path(__file__).resolve().parent.parent / "outputs" / "shots"; SHOTS.mkdir(parents=True, exist_ok=True)
n = 0; bad = []


def t(what, got, want=True):
    global n; n += 1
    if got != want: bad.append(what); print("  NG ", what, repr(got), "（答え", repr(want), "）")


def has(what, text, word, inside=True): t(what, word in text, inside)


def wide(pg, what): t("横にはみ出さない " + what, pg.evaluate("document.documentElement.scrollWidth <= window.innerWidth + 1"))


def clean(pg, what):
    body = pg.inner_text("body")
    for w in ("Warning:", "Fatal error", "Notice:", "Deprecated:", "Uncaught"): has(what + " にエラーの字が無い", body, w, False)
    return body


def demo(p):
    b = p.chromium.launch(); U = BASE + "/kseijishikin.php"
    for name, size in (("", {"width": 1280, "height": 900}), ("mobile_", {"width": 390, "height": 844})):
        cx = b.new_context(viewport=size, user_agent="Mozilla/5.0 e2e"); pg = cx.new_page()
        pg.goto(BASE + "/"); has("トップの題", pg.title(), "政治資金"); wide(pg, name + "lp"); pg.screenshot(path=str(SHOTS / f"{name}lp.png"), full_page=True)
        t("noindex を出さない（デモ）", pg.locator('meta[name=robots]').get_attribute("content").startswith("index"))
        pg.goto(U); body = clean(pg, "一覧"); has("見本の帳簿", body, "見本太郎後援会"); has("デモの断り", body, "これはデモです"); wide(pg, name + "home"); pg.screenshot(path=str(SHOTS / f"{name}home.png"), full_page=True)
        t("デモの画面も noindex を出さない", pg.locator('meta[name=robots]').count(), 0)
        for page, word in (("book", "翌年への繰越し"), ("check", "点検の結果"), ("ins", "収入"), ("exs", "支出"), ("parties", "励ます会"), ("receipts", "突き合わせの結果"), ("bank", "読める見出しの言葉"), ("assets", "資産等"), ("report", "宣 誓 書"), ("cover", "表紙の事項"), ("import", "取り込み")):
            pg.goto(f"{U}?p={page}&b=1"); body = clean(pg, page); has(page + " の中身", body, word); wide(pg, name + page); pg.screenshot(path=str(SHOTS / f"{name}{page}.png"), full_page=True)
        pg.goto(f"{U}?p=rules"); clean(pg, "rules"); wide(pg, name + "rules"); pg.screenshot(path=str(SHOTS / f"{name}rules.png"), full_page=True)
        pg.goto(f"{U}?p=in_edit&b=1&id=7"); clean(pg, "in_edit"); wide(pg, name + "in_edit"); pg.screenshot(path=str(SHOTS / f"{name}in_edit.png"), full_page=True)
        cx.close()
    cx = b.new_context(viewport={"width": 1280, "height": 900}, user_agent="Mozilla/5.0 e2e"); pg = cx.new_page()
    # 点検の結果：見本に出るもの
    pg.goto(f"{U}?p=check&b=1"); body = pg.inner_text("body")
    for w in ("年間5万円を超える寄附で", "前年からの繰越額が", "同一の者から年間150万円", "会社・労働組合などの団体からの寄附", "領収書等の写しが確かめられていない", "団体どうしの寄附・交付金", "この台帳で確かめられないこと", "監査"): has("点検に出る「" + w + "」", body, w)
    k01 = pg.locator('.find[data-code=K01] li').count(); t("K01 は1件", k01, 1)
    # 行を開いて直すと、結果から消える
    pg.locator('.find[data-code=K01] li a').first.click(); pg.fill("#f_job", "会社員"); pg.click("button[name=save]"); pg.wait_for_url("**p=check**")
    pg.locator('.find[data-code=K01] li a').first.click(); pg.fill("#f_job", "会社員"); pg.click("button[name=save]"); pg.wait_for_url("**p=check**")
    t("職業を入れると K01 が消える", pg.locator('.find[data-code=K01]').count(), 0)
    # 読めない値は保存しない
    pg.goto(f"{U}?p=ex_edit&b=1"); pg.fill("#f_date", "2026-02-30"); pg.select_option("#f_kind", "bihin"); pg.fill("#f_amount", "1000"); pg.click("button[name=save]"); has("無い日付を断る", pg.inner_text("body"), "暦に無い")
    pg.fill("#f_date", "2026-02-03"); pg.fill("#f_amount", "千円"); pg.click("button[name=save]"); has("読めない金額を断る", pg.inner_text("body"), "整数で")
    pg.fill("#f_amount", "1,000"); pg.click("button[name=save]"); pg.wait_for_url("**p=exs**"); has("保存できた", pg.inner_text("body"), "保存しました")
    pg.goto(f"{U}?p=in_edit&b=1"); pg.fill("#f_date", "2026-02-03"); pg.select_option("#f_kind", "party"); pg.fill("#f_amount", "1000"); pg.click("button[name=save]"); has("パーティーを選ばない対価を断る", pg.inner_text("body"), "どのパーティーか")
    # 帳簿を足す → 取り込む → 点検 → 消す
    pg.goto(f"{U}?p=book_edit"); pg.fill("#f_org_name", "試験の会"); pg.select_option("#f_org_kind", "other"); pg.fill("#f_year", "2026"); pg.fill("#f_carry_in", "100,000"); pg.click("button[name=save]"); pg.wait_for_url("**p=book**")
    bid = pg.url.split("b=")[1]; has("新しい帳簿", pg.inner_text("body"), "試験の会")
    pg.goto(f"{U}?p=book_edit"); pg.fill("#f_org_name", "試験の会"); pg.select_option("#f_org_kind", "other"); pg.fill("#f_year", "2026"); pg.fill("#f_carry_in", "0"); pg.click("button[name=save]"); has("同じ団体・同じ年は作れない", pg.inner_text("body"), "もうあります")
    pg.goto(f"{U}?p=import&b={bid}"); pg.select_option("#t", "exs"); pg.fill("#csv", "年月日,項目,金額,支出を受けた者,住所,目的,領収書等,メモ\n2026-05-01,組織活動費,50000,見本会館,,,,\n2026-05-01,組織活動費,49999,見本会館,,,,\n2026-13-01,人件費,1,,,,,\n"); pg.click("form[enctype] button"); body = pg.inner_text("body"); has("取り込みのエラーの行", body, "4行目"); has("何も入れていない", body, "何も入れていません")
    pg.fill("#csv", "年月日,項目,金額,支出を受けた者,住所,目的,領収書等,メモ\n2026-05-01,組織活動費,50000,見本会館,,,,\n2026-05-01,組織活動費,49999,見本会館,,,,\n"); pg.click("form[enctype] button"); pg.wait_for_url("**p=exs**"); has("2行を取り込んだ", pg.inner_text("body"), "2行を取り込みました")
    pg.goto(f"{U}?p=check&b={bid}"); t("5万円の行だけ E01", pg.locator('.find[data-code=E01] li').count(), 1); t("5万円の行だけ E02", pg.locator('.find[data-code=E02] li').count(), 1)
    with pg.expect_download() as d: pg.goto(f"{U}?p=csv&b={bid}&t=findings") if False else pg.evaluate(f"location.href='{U}?p=csv&b={bid}&t=findings'")
    csv = pathlib.Path(d.value.path()).read_text(encoding="utf-8-sig"); has("点検の CSV", csv, "E01"); has("CSV に出どころ", csv, "第12条")
    with pg.expect_download() as d: pg.evaluate(f"location.href='{U}?p=csv&b={bid}&t=exs'")
    csv = pathlib.Path(d.value.path()).read_text(encoding="utf-8-sig"); has("支出の CSV は取り込みと同じ見出し", csv.splitlines()[0], "年月日,項目,金額,支出を受けた者"); has("支出の CSV は項目を言葉で", csv, "組織活動費")
    pg.goto(f"{U}?p=book_edit&id={bid}"); pg.once("dialog", lambda x: x.accept()); pg.click("button[name=del]"); pg.wait_for_url(U); has("帳簿を消した", pg.inner_text("body"), "消しました"); has("一覧から消えた", pg.inner_text("table"), "試験の会", False)
    pg.goto(f"{U}?p=ex_edit&b={bid}"); has("消した帳簿は開けない", pg.inner_text("body"), "帳簿が見つかりません")
    pg.goto(f"{U}?p=in_edit&b=2&id=1"); has("ほかの帳簿の行は開けない", pg.inner_text("body"), "行が見つかりません")
    # 収支報告書の様式：埋めると知らせが消える・資産等が「有」になる・CSV・印刷
    pg.goto(f"{U}?p=report&b=1"); body = pg.inner_text("body")
    for w in ("第14号様式（第8条関係）　（その1）", "（その20）", "見本 次郎", "事務所の家賃", "項目別区分：政治資金パーティー開催事業費（見本太郎君を励ます会開催事業費）", "☑ 有", "出す前に埋めること", "この出力に入らないもの", "下書きです"): has("様式に出る " + w, body, w)
    has("員数が無い知らせ", body, "員数"); t("様式の枚数", pg.locator("section.sheet").count() >= 20, True)
    pg.goto(f"{U}?p=cover&b=1"); pg.fill("#f_kaihi_count", "96"); pg.fill("#f_c_kanri_from", "2026-13-01"); pg.click("button[name=save]"); has("表紙：無い日付を断る", pg.inner_text("body"), "暦に無い")
    pg.fill("#f_c_kanri_from", ""); pg.click("button[name=save]"); pg.wait_for_url("**p=report**"); body = pg.inner_text("body"); has("表紙を保存した", body, "保存しました"); has("員数の知らせが消える", body, "員数）が入っていません", False)
    pg.goto(f"{U}?p=asset_edit&b=1"); pg.select_option("#f_kind", "tochi"); pg.fill("#f_summary", "見本県見本市本町3-3"); pg.fill("#f_amount", "5,000,000"); pg.fill("#f_date", "2020-04-01"); pg.fill("#f_note", "100m2"); pg.click("button[name=save]"); pg.wait_for_url("**p=assets**"); has("資産等を足した", pg.inner_text("body"), "5,000,000円")
    pg.goto(f"{U}?p=report&b=1"); has("様式に資産等", pg.inner_text("body"), "項目別区分：土地"); has("取得の日は和暦", pg.inner_text("body"), "令和2年4月1日")
    with pg.expect_download() as d: pg.evaluate(f"location.href='{U}?p=csv&b=1&t=report'")
    csv = pathlib.Path(d.value.path()).read_text(encoding="utf-8-sig"); has("様式の CSV", csv, "その7"); has("様式の CSV に合計", csv, "翌年への繰越額,1853162")
    pg.goto(f"{U}?p=report&b=1"); pg.click("text=作成ソフト用の XML"); pg.wait_for_url("**p=soumu**"); body = pg.inner_text("body"); has("XML の画面", body, "収支報告書作成ソフト用の XML"); has("XML：まだ確かめていないと書いている", body, "実物の作成ソフトに取り込んで確かめることは、まだできていません"); has("XML：作成ソフトで入れること", body, "宣誓書（その20）の日付"); has("XML：中身のある様式", body, "その1・その2・その3"); wide(pg, "XML の画面"); clean(pg, "XML の画面"); pg.screenshot(path=str(SHOTS / "soumu.png"), full_page=True)
    with pg.expect_download() as d: pg.click("text=XML を保存する")
    raw = pathlib.Path(d.value.path()).read_bytes(); xml = raw.decode("cp932"); t("XML の名前", d.value.suggested_filename, "収支報告書_見本太郎後援会_2026.xml"); t("XML の頭", xml.startswith('<?xml version="1.0" encoding="Shift_JIS"?>\n<BOOK>'), True); has("XML：団体の名前", xml, "<DANTAI_NM>見本太郎後援会</DANTAI_NM>"); has("XML：繰越額は様式と同じ", xml, "<YOKUNEN_KKS_GK>1853162</YOKUNEN_KKS_GK>"); has("XML：小計の行", xml, "<KIFUSYA_NM>（小計）</KIFUSYA_NM>"); has("XML：和暦の日付", xml, "<DT>R8/"); has("XML：資産等", xml, "<TOCHI_UMU>1</TOCHI_UMU>")
    import xml.etree.ElementTree as ET; root = ET.fromstring(xml.replace('encoding="Shift_JIS"', 'encoding="UTF-8"').encode("utf-8")); t("XML は読める・様式は全部ある", [c.tag for c in root], ["HEAD", "SYUUSHI_UMU_FLG"] + ["SYUUSHI07_%02d" % i for i in range(1, 21)] + ["SYUUSHI08", "SYUUSHI08_02", "SYUUSHI_KIFUKOUJYO"])
    pg.goto(f"{U}?p=soumu&b=999"); has("XML：無い帳簿", pg.inner_text("body"), "帳簿が見つかりません")
    pdf = SHOTS / "report.pdf"; pg.emulate_media(media="print"); pg.pdf(path=str(pdf), format="A4", margin={"top": "14mm", "bottom": "14mm", "left": "12mm", "right": "12mm"}); pg.emulate_media(media="screen"); t("印刷の PDF ができる", pdf.stat().st_size > 20000, True)
    pg.goto(f"{U}?p=asset_edit&b=2&id=1"); has("ほかの帳簿の資産等は開けない", pg.inner_text("body"), "行が見つかりません")
    # 領収書：見本を AI で読む → 食い違いが出る → 行に付ける → 直す
    R = f"{U}?p=receipts&b=1"; pg.goto(R); body = pg.inner_text("body"); has("見本の領収書：金額の食い違い", body, "領収書が「35,800円」、帳簿が「38,500円」"); has("まだ読んでいない3枚", body, "まだ読んでいない 3 枚を AI で読む"); t("画像が出る", pg.evaluate("fetch(document.querySelector('img.rcth').src).then(r => r.headers.get('content-type'))"), "image/jpeg")
    if AI:
        pg.click("button[name=read]"); pg.wait_for_url("**p=receipts**", timeout=180000); body = pg.inner_text("body"); has("AI で3枚を読んだ", body, "3枚を読みました"); has("書店の領収書を読めた", body, "12,100円"); has("タクシーは帳簿に無い", body, "入れていない支出かを確かめます"); has("書店は候補が出る", body, "候補：2026-05-14 見本書店 12,100円")
        pg.locator('.find[data-code=R04]', has_text="見本書店").locator("a", has_text="領収書を開く").click(); body = pg.inner_text("body"); has("読み取りの画面", body, "AI が読んだ値です"); t("読んだ日付", pg.input_value("#f_r_date"), "2026-05-15"); t("読んだ金額", pg.input_value("#f_r_amount"), "12100")
        pg.click("button[name=attach]"); body = pg.inner_text("body"); has("行に付けた", body, "帳簿の行に付けました"); has("日付の食い違いを知らせる", body, "年月日：領収書は「2026-05-15」、帳簿は「2026-05-14」")
        pg.check("input[name=checked]"); pg.click("button[name=save]"); has("確かめた印", pg.inner_text("body"), "確かめた")
        pg.goto(R); pg.locator('.find[data-code=R04]', has_text="見本タクシー").locator("a", has_text="領収書を開く").click(); pg.select_option("select[name=kind]", "soshiki"); pg.click("button[name=mkrow]"); pg.wait_for_url("**p=ex_edit**"); has("読み取りから行を足した", pg.inner_text("body"), "支出の行を足しました"); t("足した行の金額", pg.input_value("#f_amount"), "4200"); t("足した行の相手", pg.input_value("#f_payee"), "見本タクシー株式会社")
    pg.goto(R); pg.locator('.find[data-code=R01] a', has_text="支出の行を開く").click(); pg.fill("#f_amount", "35800"); pg.click("button[name=save]"); pg.goto(R); t("帳簿を直すと金額の食い違いが消える", pg.locator('.find[data-code=R01]').count(), 0)
    # 入れる：画像でないものは断る・画像は入る・読めない日付は保存しない・消せる
    bad_f = SHOTS / "not_image.jpg"; bad_f.write_text("<?php echo 1;"); pg.set_input_files("input[name='files[]']", str(bad_f)); pg.click("button[name=up]"); has("画像でないものを断る", pg.inner_text("body"), "画像（JPEG・PNG・WebP）ではありません")
    pg.set_input_files("input[name='files[]']", str(SHOTS / "home.png")); pg.click("button[name=up]"); pg.wait_for_url("**p=receipts**"); has("画像を入れた", pg.inner_text("body"), "1枚を入れました")
    pg.locator("table a", has_text="開く").last.click(); rid = pg.url.split("id=")[1]; pg.fill("#f_r_date", "2026-02-30"); pg.click("button[name=save]"); has("読み取り：無い日付を断る", pg.inner_text("body"), "暦に無い")
    pg.once("dialog", lambda x: x.accept()); pg.click("button[name=del]"); pg.wait_for_url("**p=receipts**"); has("領収書を消した", pg.inner_text("body"), "領収書を消しました"); t("消した画像は開けない", pg.request.get(f"{U}?p=rc_file&b=1&id={rid}").status, 404)
    t("ほかの帳簿の領収書は開けない", pg.request.get(f"{U}?p=rc_file&b=2&id=1").status, 404); t("データの置き場は外から開けない", pg.request.get(BASE + "/kseijishikin_data/").status in (403, 404), True)
    # 口座の明細：見本の結果 → 7月分を入れる（新しい順の CSV）→ 2重に入らない → 行を足す・帳簿に入れない行にする
    K = f"{U}?p=bank&b=1"; pg.goto(K); body = pg.inner_text("body"); has("見本の明細の数", body, "明細 26 行：帳簿と合った 22・人が付けた 0・帳簿に入れない 1・未定 3"); has("帳簿に無い出金", body, "振込 カ）ミホンコウコク"); has("明細に無い振込みの収入", body, "株式会社見本商事"); t("見本は残高がつながる", pg.locator('.find[data-code=B04]').count(), 0)
    JUL = "見本銀行,本店,普通\n日付,摘要,摘要内容,支払い金額,預かり金額,差引残高\n2026/7/30,振込,ミホンカンバン,\"22,000\",,\"1,729,960\"\n2026/7/27,振込,ミホンフドウサン（カ,\"55,000\",,\"1,751,960\"\n2026/7/25,振込,ミホン ジムイン,\"80,000\",,\"1,806,960\"\n2026/7/20,振込,ミホントウ ソウシブ,\"100,000\",,\"1,886,960\"\n2026/7/1,振込,ミホントウ ソウシブ,,\"500,000\",\"1,986,960\"\n2027/1/4,振込,ライネン,1,,1\n"
    def imp(csv, acc="見本銀行 本店 普通"): pg.goto(K); pg.fill("#account", acc); pg.fill("#csv", csv); pg.click("button[name=imp]")
    imp(JUL); body = pg.inner_text("body"); has("7月分を入れた", body, "5行を取り込みました。2026年でない 1 行は入れていません。"); has("入れたあとの数", body, "明細 31 行：帳簿と合った 26・人が付けた 0・帳簿に入れない 1・未定 4"); t("前の月と残高がつながる", pg.locator('.find[data-code=B04]').count(), 0); t("帳簿に無い出金が3つ", pg.locator('.find[data-code=B01]').count(), 3)
    imp(JUL); has("同じ明細は2重に入らない", pg.inner_text("body"), "0行を取り込みました。すでに入っていた 5 行・2026年でない 1 行は入れていません。")
    imp("日付,出金\nあした,100\n"); has("読めない明細は入れない", pg.inner_text("body"), "2行目：日付「あした」を読めません"); imp("なまえ,きんがく\na,1\n"); has("見出しの無い CSV", pg.inner_text("body"), "見出しの行が見つかりません")
    pg.goto(K); pg.locator('.find[data-code=B01]', has_text="ミホンカンバン").locator("a", has_text="明細の行を開く").click(); body = pg.inner_text("body"); has("明細の行の画面", body, "帳簿に、金額の同じ行も、金額と日付の近い行もありません")
    pg.select_option("select[name=kind]", "jigyo"); pg.click("button[name=mkrow]"); pg.wait_for_url("**p=ex_edit**"); has("明細から支出の行を足した", pg.inner_text("body"), "支出の行を足しました"); t("足した行の金額", pg.input_value("#f_amount"), "22000"); t("足した行の日付", pg.input_value("#f_date"), "2026-07-30"); t("足した行の相手は摘要", pg.input_value("#f_payee"), "振込 ミホンカンバン")
    pg.goto(K); pg.locator('.find[data-code=B01]', has_text="振込手数料").locator("a", has_text="明細の行を開く").click(); pg.click("button[name=skip]"); has("わけを選ばないと断る", pg.inner_text("body"), "わけを選んでください"); pg.select_option("select[name=why]", "matome"); pg.fill("input[name=note]", "事務所費に入れた"); pg.click("button[name=skip]"); body = pg.inner_text("body"); has("帳簿に入れない行にした", body, "帳簿に入れない行にしました"); has("わけが出る", body, "事務所費に入れた")
    pg.goto(K); t("帳簿に無い出金が1つに減る", pg.locator('.find[data-code=B01]').count(), 1); pg.locator('.find[data-code=B02] a', has_text="明細の行を開く").click(); pg.select_option("select[name=kind]", "kifu_kojin"); pg.click("button[name=mkrow]"); pg.wait_for_url("**p=in_edit**"); has("明細から収入の行を足した", pg.inner_text("body"), "収入の行を足しました"); t("足した収入の金額", pg.input_value("#f_amount"), "50000"); t("足した収入の受け方", pg.input_value("#f_method"), "furikomi")
    pg.goto(K); t("帳簿に無い入金が消える", pg.locator('.find[data-code=B02]').count(), 0); pg.locator('.find[data-code=B03] a', has_text="収入の行を開く").click(); has("明細に無い収入の行が開く", pg.input_value("#f_name"), "株式会社見本商事")
    pg.goto(K + "&f=all"); body = pg.inner_text("body"); has("全部の一覧", body, "入れた明細（全部）"); has("組になった行が出る", body, "2026-07-01　見本党 見本県第1区総支部　500,000円"); pg.locator("tr", has_text="2026-07-20").locator("a", has_text="開く").click(); body = pg.inner_text("body"); has("自動の組の説明", body, "日付の差が 0 日の行なので、組にしています")
    pg.goto(K); pg.locator('.find[data-code=B01] a', has_text="明細の行を開く").click(); lid = pg.url.split("id=")[1]; pg.once("dialog", lambda x: x.accept()); pg.click("button[name=del]"); pg.wait_for_url("**p=bank**"); has("明細の行を消した", pg.inner_text("body"), "明細の行を消しました"); t("消した明細は開けない", pg.request.get(f"{U}?p=bank_edit&b=1&id={lid}").status, 404); t("ほかの帳簿の明細は開けない", pg.request.get(f"{U}?p=bank_edit&b=2&id=1").status, 404)
    # 送信の印（CSRF）が無い POST は断る
    r = pg.request.post(f"{U}?p=book_edit", form={"org_name": "x", "org_kind": "other", "year": "2026", "carry_in": "0"}); t("印の無い POST は 400", r.status, 400)
    # ほかの訪問者には見えない
    cx2 = b.new_context(user_agent="Mozilla/5.0 e2e-2"); p2 = cx2.new_page(); p2.goto(f"{U}?p=check&b=1"); t("別の訪問者は見本のまま（K01 がある）", p2.locator('.find[data-code=K01]').count(), 1)
    r = p2.request.post(f"{U}?api=mcp", data="{}"); t("デモでは AI の窓口は閉じている", r.status, 404)
    b.close()


def post(url, body, tok=None):
    req = urllib.request.Request(url, data=json.dumps(body).encode(), headers={"Content-Type": "application/json", **({"X-Kseijishikin-Token": tok} if tok else {})})
    try:
        with urllib.request.urlopen(req) as r: return r.status, json.loads(r.read())
    except urllib.error.HTTPError as e: return e.code, json.loads(e.read() or b"{}")


def normal(p):
    b = p.chromium.launch(); cx = b.new_context(viewport={"width": 1280, "height": 900}); pg = cx.new_page(); A = BASE + "/a/kseijishikin.php"; B = BASE + "/b/kseijishikin.php"
    pg.goto(A); has("入る前はログイン", pg.inner_text("body"), "合言葉"); t("noindex", pg.locator('meta[name=robots]').get_attribute("content"), "noindex")
    pg.goto(A + "?p=check&b=1"); has("入る前は中が見えない", pg.inner_text("body"), "点検の結果", False)
    r = cx.request.get(A + "?p=csv&b=1&t=soumu"); has("入る前は XML が出ない", r.text(), "<BOOK>", False)
    pg.fill("#pass", "localtest-b"); pg.click("form button"); has("ほかの置き場の合言葉では入れない", pg.inner_text("body"), "合言葉が違います")
    pg.fill("#pass", "localtest-a"); pg.click("form button"); pg.wait_for_selector("nav.tabs"); has("入れた", pg.inner_text("body"), "帳簿の一覧")
    pg.goto(B); has("a で入っても b には入っていない", pg.inner_text("body"), "ログイン")
    pg.goto(A + "?p=book_edit"); pg.fill("#f_org_name", "試験の会"); pg.select_option("#f_org_kind", "kokkai"); pg.fill("#f_year", "2026"); pg.fill("#f_carry_in", "0"); pg.click("button[name=save]"); pg.wait_for_url("**p=book**")
    pg.goto(A + "?p=in_edit&b=1"); pg.fill("#f_date", "2026-03-01"); pg.select_option("#f_kind", "kifu_kojin"); pg.fill("#f_amount", "60000"); pg.fill("#f_name", "見本 花子"); pg.fill("#f_address", "見本市ひみつ町1"); pg.click("button[name=save]"); pg.wait_for_url("**p=ins**")
    r = pg.request.get(BASE + "/a/kseijishikin_config.php"); t("設定は php として動くだけ（中身は出ない）", "localtest" in r.text(), False)
    t("窓口：合言葉なしは 401", post(A + "?api=mcp", {"cmd": "books"})[0], 401); t("窓口：b の合言葉は 401", post(A + "?api=mcp", {"cmd": "books"}, "testtoken-b")[0], 401)
    s, j = post(A + "?api=mcp", {"cmd": "books"}, "testtoken-a"); t("窓口：帳簿の一覧", (s, j["result"]["books"][0]["org_name"]), (200, "試験の会"))
    s, j = post(A + "?api=mcp", {"cmd": "findings", "args": {"book_id": 1}}, "testtoken-a"); txt = json.dumps(j, ensure_ascii=False); has("窓口：点検", txt, "K01"); has("窓口：名前は出る", txt, "見本 花子"); has("窓口：住所は出ない", txt, "ひみつ町", False)
    s, j = post(A + "?api=mcp", {"cmd": "summary", "args": {"book_id": 1}}, "testtoken-a"); t("窓口：集計", j["result"]["income_year"], 60000)
    s, j = post(A + "?api=mcp", {"cmd": "report", "args": {"book_id": 1}}, "testtoken-a"); txt = json.dumps(j, ensure_ascii=False); has("窓口：様式の総括表", txt, "翌年への繰越額"); has("窓口：様式は名前を出さない", txt, "見本 花子", False); has("窓口：様式は住所を出さない", txt, "ひみつ町", False)
    pg.goto(A + "?p=receipts&b=1"); has("AI の送り先が無いときの断り", pg.inner_text("body"), "AI の送り先が設定されていないので、読み取りは手で入れます"); pg.set_input_files("input[name='files[]']", str(SHOTS / "home.png")); pg.click("button[name=up]"); pg.wait_for_url("**p=receipts**"); t("AI が無ければ読むボタンは出ない", pg.locator("button[name=read]").count(), 0)
    t("入る前の人は画像を開けない", urllib.request.urlopen(A + "?p=rc_file&b=1&id=1").headers.get_content_type(), "text/html"); t("入っていれば画像が開く", pg.request.get(A + "?p=rc_file&b=1&id=1").headers["content-type"], "image/png")
    sj = SHOTS / "meisai_sjis.csv"; sj.write_bytes("お取引日,お引出し,お預入れ,お取り扱い内容,残高\n2026/5/1,,\"10,000\",振込 ｹﾝﾎﾝ,\"10,000\"\n2026/5/2,\"3,000\",,ｶ-ﾄﾞ,\"7,000\"\n".encode("cp932"))
    pg.goto(A + "?p=bank&b=1"); pg.set_input_files("#file", str(sj)); pg.click("button[name=imp]"); pg.wait_for_url("**p=bank**"); body = pg.inner_text("body"); has("Shift_JIS のファイルを入れる", body, "2行を取り込みました"); has("半角カナの摘要が読める", body, "振込 ｹﾝﾎﾝ"); t("入る前の人は明細を開けない", "口座の明細の取り込み" in urllib.request.urlopen(A + "?p=bank&b=1").read().decode(), False)
    s, j = post(A + "?api=mcp", {"cmd": "bank", "args": {"book_id": 1}}, "testtoken-a"); t("窓口：明細の数", (s, j["result"]["bank"]["lines"]), (200, 2))
    s, j = post(A + "?api=mcp", {"cmd": "receipts", "args": {"book_id": 1}}, "testtoken-a"); t("窓口：領収書の数", (s, j["result"]["receipts"]["images"]), (200, 1))
    t("窓口：知らない cmd は 400", post(A + "?api=mcp", {"cmd": "drop"}, "testtoken-a")[0], 400)
    req = urllib.request.Request(A + "?api=mcp", headers={"X-Kseijishikin-Token": "testtoken-a"})
    try: urllib.request.urlopen(req); code = 200
    except urllib.error.HTTPError as e: code = e.code
    t("窓口：GET は 405", code, 405)
    pg.goto(A + "?p=logout"); pg.goto(A + "?p=ins&b=1"); has("出たあとは見えない", pg.inner_text("body"), "見本 花子", False)
    for i in range(10): pg.goto(A + "?p=login"); pg.fill("#pass", "x"); pg.click("form button")
    pg.goto(A + "?p=login"); pg.fill("#pass", "localtest-a"); pg.click("form button"); has("まちがいが続くと止める", pg.inner_text("body"), "しばらく止めています")
    b.close()


with sync_playwright() as p: (demo if DEMO else normal)(p)
print(("\n%d 件 NG / " % len(bad) if bad else "\nすべて通過 ") + "%d 件" % n)
sys.exit(1 if bad else 0)
