#!/usr/bin/env python3
"""一次情報との突き合わせ：点検に使っている金額と決まりを、e-Gov 法令API v2 の条文で確かめる。
  /usr/bin/python3 tests/verify_egov.py          （取り直して outputs/egov/ に置く）
  /usr/bin/python3 tests/verify_egov.py --cache  （手元に取ってあるものを使う）
条文にその言葉が無くなっていれば NG にする（条文を読み直して、kseijishikin_seido.php と data/NOTICE.md を直す）。"""
import json, pathlib, subprocess, sys

ROOT = pathlib.Path(__file__).resolve().parent.parent
sys.path.insert(0, str(ROOT / "scripts"))
from egov_fetch import LAWS, fetch  # noqa: E402
from egov_text import article, load, txt  # noqa: E402

EG = ROOT / "outputs" / "egov"
if "--cache" not in sys.argv:
    for k in LAWS: fetch(k)
HO = "323AC1000000194"; NEW = "323AC1000000194_20270101_507AC1000000002"; KISOKU = "350M50000008017"
# [法令, 条, 条文にあるはずの言葉, 何の決まりか]
CHECKS = [
    (HO, "12", "同一の者からの寄附で、その金額の合計額が年間五万円を超えるもの", "寄附をした者の記載（5万円超）"),
    (HO, "12", "同一の者からの政治資金パーティーの対価の支払で、その金額の合計額が二十万円を超えるもの", "パーティーの公開の基準（2026年の版は20万円超）"),
    (NEW, "12", "同一の者からの政治資金パーティーの対価の支払で、その金額の合計額が五万円を超えるもの", "パーティーの公開の基準（2027-01-01 の版は5万円超）"),
    (HO, "12", "対価に係る収入の金額が千万円以上であるもの", "特定パーティー（1,000万円以上）"),
    (HO, "12", "十万円以上のものに限る", "その他の収入（1件10万円以上）"),
    (HO, "12", "五万円以上のものに限る", "支出の明細（1件5万円以上）"),
    (HO, "12", "翌年への繰越しの金額", "翌年への繰越し"),
    (KISOKU, "8", "別記第十四号様式", "収支報告書の様式（第14号様式）"),
    (KISOKU, "7", "機関紙誌の発行その他の事業費、調査研究費、寄附・交付金及びその他の経費", "支出の項目"),
    (HO, "12", "領収書等の写し", "領収書等の写しの提出"),
    (HO, "12", "借入金については、借入先及び当該借入先ごとの金額", "借入金"),
    (HO, "9", "その名称、主たる事務所の所在地及び代表者の氏名", "団体の寄附者の記載"),
    (HO, "11", "一件五万円以上のすべての支出について", "領収書等を徴する支出"),
    (HO, "16", "公表された日から三年を経過する日まで保存", "帳簿・領収書等の保存"),
    (HO, "19_5_2", "人件費以外の経費", "資金管理団体の明細"),
    (HO, "19_9", "「一件五万円以上のすべての支出」とあるのは「すべての支出」", "国会議員関係政治団体の領収書等"),
    (HO, "19_10", "「五万円以上の」とあるのは「一万円を超える」", "国会議員関係政治団体の明細（1万円超）"),
    (HO, "19_13", "登録政治資金監査人", "政治資金監査"),
    (HO, "21", "政党及び政治資金団体以外の者に対しては、政治活動に関する寄附をしてはならない", "会社等の寄附の制限"),
    (HO, "21_3", "二千万円", "個人から政党・政治資金団体への総額"),
    (HO, "22", "五千万円を超えることができない", "政治団体間の寄附の上限"),
    (HO, "22", "百五十万円を超えることができない", "個人の寄附の上限"),
    (HO, "22", "遺贈によつてする寄附については、適用しない", "特定寄附・遺贈の除外"),
    (HO, "22_6", "本人の名義以外の名義又は匿名で、政治活動に関する寄附をしてはならない", "匿名の寄附"),
    (HO, "22_6", "その金額が千円以下のものについては、適用しない", "街頭などの千円以下の寄附"),
    (HO, "22_6_2", "口座への振込みによることなく、政治資金団体に対して寄附をしてはならない", "政治資金団体への寄附の方法"),
    (HO, "22_8", "同一の者から、百五十万円を超えて", "パーティーの対価の上限"),
    (HO, "22_8_2", "口座への振込み以外の方法によつてされる政治資金パーティーの対価の支払を受けることができない", "パーティーの対価の受け方"),
    (KISOKU, "7", "人件費、光熱水費、備品・消耗品費及び事務所費とする", "経常経費の4項目"),
    (KISOKU, "7", "組織活動費、選挙関係費、機関紙誌の発行その他の事業費、調査研究費、寄附・交付金及びその他の経費", "支出の項目"),
]
n = 0; bad = []
roots = {}
for law, art, word, what in CHECKS:
    if law not in roots: roots[law] = load(str(EG / f"{law}.json"))
    d, root = roots[law]; a = article(root, art); body = txt(a).replace("\n", "") if a is not None else ""
    n += 1
    if word not in body: bad.append(what); print("  NG ", what, "：", LAWS[law], "第" + art.replace("_", "条の", 1).replace("_", "の") + ("条" if "_" not in art else ""), "に「" + word + "」が無い")
# 附則：パーティーの基準と口座への振込みが、いつからか
d, root = roots[NEW]; sup = "".join(txt(s) for s in root.iter("SupplProvision")).replace("\n", "")
for word, what in (("以後に開催される政治資金パーティー", "5万円超は 2027-01-01 以後に開催されるパーティーから"), ("この法律は、令和九年一月一日から施行する", "令和7年法律第2号の施行日"), ("施行日以後に開催される政治資金パーティーに係る対価の支払で施行日以後にされるものについて適用する", "口座への振込みは 2026-01-01 以後に開催されるパーティーから")):
    n += 1
    if word not in sup: bad.append(what); print("  NG ", what)
# seido の金額が、上で確かめた数と同じか
L = json.loads(subprocess.run(["php", "-r", "require '" + str(ROOT / "public" / "kseijishikin_seido.php") + "'; echo json_encode(array('o' => sk_limits('other'), 'k' => sk_limits('kokkai'), 'a' => sk_limits('kanri')));"], capture_output=True, text=True, check=True).stdout)
want = {"kifu_open": 50000, "party_open_old": 200000, "party_open_new": 50000, "party_new_from": "2027-01-01", "party_max": 1500000, "party_special": 10000000, "party_bank_from": "2026-01-01", "sonota_open": 100000, "kojin_max": 1500000, "seiji_max": 50000000, "kojin_party_max": 20000000, "receipt_min": 50000}
for k, v in want.items():
    n += 1
    if L["o"][k] != v: bad.append(k); print("  NG  seido の", k, L["o"][k], "（条文は", v, "）")
for what, got, w in (("その他：5万円以上・経常経費以外", (L["o"]["detail_min"], L["o"]["detail_over"], L["o"]["detail_all_but_jinken"], L["o"]["receipt_all"]), (50000, False, False, False)), ("資金管理団体：5万円以上・人件費以外", (L["a"]["detail_min"], L["a"]["detail_over"], L["a"]["detail_all_but_jinken"], L["a"]["receipt_all"]), (50000, False, True, False)), ("国会議員関係：1万円超・人件費以外・全部の領収書等", (L["k"]["detail_min"], L["k"]["detail_over"], L["k"]["detail_all_but_jinken"], L["k"]["receipt_all"]), (10000, True, True, True))):
    n += 1
    if tuple(got) != w: bad.append(what); print("  NG ", what, got)
# 収支報告書の様式（別記第14号様式）：様式の PDF を取り、並べ方に使っている記載要領の言葉があるかを見る（pdftotext が要る）
import shutil, urllib.request  # noqa: E402
rev = roots[KISOKU][0]["revision_info"]["law_revision_id"]; src = None
for st in roots[KISOKU][1].iter("AppdxStyle"):
    if "第１４号様式" in txt(st): src = st.find(".//Fig").get("src")
n += 1
if not src: bad.append("様式の図"); print("  NG  施行規則に第14号様式の図が無い")
elif not shutil.which("pdftotext"): print("  （pdftotext が無いので、様式の記載要領は確かめていません）")
else:
    pdf = EG / "form14.pdf"
    if "--cache" not in sys.argv or not pdf.exists(): pdf.write_bytes(urllib.request.urlopen(urllib.request.Request(f"https://laws.e-gov.go.jp/api/2/attachment/{rev}?src={src}", headers={"User-Agent": "kseijishikin-verify/1.0"}), timeout=120).read())
    form = "".join(subprocess.run(["pdftotext", "-layout", str(pdf), "-"], capture_output=True, text=True, check=True).stdout.split())
    for word, what in (("(その20)", "様式は その20 まで"), ("その金額の合計額が、年間5万円を超えるものについては、その寄附をした者ごとに", "その7：年間5万円超"), ("が10万円以上のものについて、その基因となつた事実", "その6：1件10万円以上"), ("なお、1件当りの金額が10万円未満のものにあつては、一括", "その6：10万円未満はまとめる"),
                       ("その金額の合計額が20万円を超えるものについては、政治資金パーティーごとに", "その11：20万円超（2026年の版）"), ("対価に係る収入の金額が千万円以上であ", "その10：特定パーティー"), ("国会議員関係政治団体に関する特例規定が適用されていた期間に行つた支出にあつては1万円を超える支出について", "その14・その15：国会議員関係政治団体は1万円超"),
                       ("資金管理団体として指定されていた期間に行つた支出にあつては5万円以上の支出について", "その14：資金管理団体は5万円以上"), ("国会議員関係政治団体に関する特例規定が適用されていなかつた期間に行つた支出にあつては5万円以上の支出について", "その15：ほかは5万円以上"), ("「特甲野太郎」というように記載", "その7：特定寄附は「特」"), ("「備考」欄に「遺贈」", "その7：遺贈"), ("「上場・外資50％超」", "その7：上場・外資50％超"),
                       ("同一の日に同一の場所で受けた寄附ごとに", "その9：政党匿名寄附"), ("本部又は支部から供与された交付金に係る収入は、寄附には該当しないため", "交付金は寄附に入れない"), ("「組織活動費(大会費)」というように小分類した費目まで記載", "その15：費目まで書く"), ("これらの項目ごとにその額を「備考」欄に併せて記載", "その13：交付金は備考に"), ("預金(普通預金及び当座預金を除く。", "その17：預金は普通・当座を除く"), ("それぞれ別葉とすること", "区分ごとに別葉")):
        n += 1
        if word not in form: bad.append(what); print("  NG  様式の記載要領に「" + word + "」が無い（" + what + "）")
print("版:", ", ".join(roots[k][0]["revision_info"]["law_revision_id"] for k in roots))
print(("\n%d 件 NG / " % len(bad) if bad else "\nすべて通過 ") + "%d 件" % n)
sys.exit(1 if bad else 0)
