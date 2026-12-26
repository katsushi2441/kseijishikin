<?php
// デモのトップ：Kurage 政治資金台帳 の説明。台帳の画面は kseijishikin.php
$base = is_file(__DIR__ . '/kseijishikin_seido.php') ? __DIR__ : dirname((string)$_SERVER['SCRIPT_FILENAME']);
require $base . '/kseijishikin_seido.php';
$url = 'https://proto.exbridge.jp/kseijishikin/';
$title = '政治資金収支報告書の点検システム｜記載もれ・上限・領収書・二重計上を出す前に確かめる（Kurage 政治資金台帳）';
$desc = '政治団体の会計帳簿（収入・支出・政治資金パーティー）を入れると、収支報告書を出す前に、寄附者の記載もれ、繰越しの食い違い、寄附の上限、領収書等の確認もれ、二重の計上、団体どうしの寄附の食い違いを点検するシステムのデモです。決まりは政治資金規正法の条文で確かめています。';
$share = '【Kurage 政治資金台帳】政治資金収支報告書を出す前に、帳簿を点検するシステムのデモ。寄附者の記載もれ、繰越しの食い違い、上限、領収書等、二重の計上、団体どうしの寄附の食い違いを、条文の出どころつきで一覧にします。';
$faq = array(
    array('収支報告書の不備は、どんなものを見つけられますか？', '年間5万円を超える寄附で住所・職業が入っていない、前年からの繰越額が前年の報告書と合わない、明細を書く支出で支出先の住所や目的が入っていない、領収書等が確かめられていない、同じ日・同じ相手・同じ金額の行が2つある、団体どうしの寄附が出した側と受けた側で合わない、などです。点検の一覧は「決まりと出どころ」に載せています。'),
    array('国会議員関係政治団体と、ほかの政治団体で、点検は変わりますか？', '変わります。国会議員関係政治団体は、人件費を除く1件1万円を超える支出に明細が要り、すべての支出で領収書等を徴します（政治資金規正法 第19条の9・第19条の10）。その他の政治団体は、経常経費を除く1件5万円以上の支出が対象です（同法 第12条第1項第2号）。帳簿ごとに団体の種類を選ぶと、決まりが切り替わります。'),
    array('政治資金パーティーの公開の基準（20万円超・5万円超）は、どう扱いますか？', '開催日で切り替えます。2027年1月1日以後に開催されるパーティーは5万円超、それより前に開催されたパーティーは20万円超で、支払をした者の氏名・住所・職業が入っているかを見ます（同法 第12条第1項第1号ト・令和7年法律第2号 附則第2条）。'),
    array('この点検を通れば、報告書に問題は無いと言えますか？', '言えません。この点検は、入力された帳簿の中で分かる範囲を機械的に確かめるものです。帳簿に入っていない収入・支出は見つけられませんし、寄附をした者が寄附のできない者に当たるかも確かめられません。法令に違反しているかどうかは判定せず、登録政治資金監査人の監査の代わりにもなりません。'),
    array('収支報告書の様式で出せますか？', '出せます。帳簿の中身を、政治資金規正法施行規則の別記第14号様式（その1〜その20）の順に並べ、年間5万円を超える寄附の内訳、明細を書く支出の内訳、「その他の寄附」「その他の支出」の合計まで作ります。印刷と CSV にできます。下書きとして使うもので、提出の方法と、印刷をそのまま出せるかは、提出先（総務省か都道府県の選挙管理委員会）に確かめてください。寄附・対価のあつせんの内訳（その8・その12）と、不動産の利用の現況（その19）は入りません。'),
    array('領収書を AI で読んで、帳簿と突き合わせられますか？', 'できます。領収書の写し（画像）を入れると、AI が年月日・金額・発行した者・ただし書きを読み、帳簿の支出の行と比べて、金額・年月日・相手の食い違い、どの行のものか決まっていない領収書、同じ領収書の二重、写しのまだ付いていない支出を知らせます。AI は読んだ値を書くだけで、帳簿は書き換えません。AI は読みまちがえることがあるので、1枚ずつ画像と見比べて確かめた印を付けます。AI の送り先は設定で選べ、事務所の中で動かす AI も使えます。'),
    array('総務省の収支報告書作成ソフトに取り込めますか？', '取り込むための XML を出せます。「収支報告書」の画面から、総務省の収支報告書作成ソフトが読む形（XML）で、表紙・総括表・寄附や支出の内訳・資産等を書き出します。作成ソフトで読み込み、宣誓の日付や添付書類の有無などを埋めて、項目チェックをしてから提出用のデータを作ります。形は作成ソフトが書き出す XML に合わせていますが、実物の作成ソフトに取り込む確かめはまだできていません。このシステムから直接は提出できません。'),
    array('銀行の口座の明細を取り込めますか？', '取り込めます。インターネットバンキングから書き出した入出金明細の CSV を入れると、金額が同じで日付の近い行を帳簿の収入・支出と組にし、口座から出ているのに帳簿に無い支出、口座に入っているのに帳簿に無い収入、帳簿では振込みで受けたのに明細に無い収入、残高のつながらない所を知らせます。帳簿は自動では書き換えません。同じ明細をもう一度入れても、行は2重に入りません。現金でのやりとりは、ここでは分かりません。銀行によって CSV の見出しの言葉が違うので、読めないときは見出しを書き換えて入れます。'),
    array('会計ソフトのデータを使えますか？', '収入と支出を CSV で取り込めます（UTF-8・Shift_JIS）。1行でも読めない行があれば、何も入れずに、どの行かを知らせます。'),
    array('AI から使えますか？', 'Claude などから読む MCP の窓口があります。帳簿の一覧・集計・点検の結果を読めます。読むだけで、帳簿を書き換える操作はありません。寄附をした者の住所・職業は、窓口から出しません。'),
);
$ld = array('@context' => 'https://schema.org', '@graph' => array(
    array('@type' => 'WebPage', 'name' => $title, 'url' => $url, 'description' => $desc, 'inLanguage' => 'ja'),
    array('@type' => 'SoftwareApplication', 'name' => 'Kurage 政治資金台帳', 'applicationCategory' => 'BusinessApplication', 'operatingSystem' => 'Web（PHP）', 'url' => $url, 'image' => $url . 'kseijishikin-ogp.png', 'description' => $desc, 'publisher' => array('@type' => 'Organization', 'name' => '株式会社エクスブリッジ', 'url' => 'https://exbridge.jp/')),
    array('@type' => 'FAQPage', 'mainEntity' => array_map(fn($q) => array('@type' => 'Question', 'name' => $q[0], 'acceptedAnswer' => array('@type' => 'Answer', 'text' => $q[1])), $faq)),
    array('@type' => 'BreadcrumbList', 'itemListElement' => array(array('@type' => 'ListItem', 'position' => 1, 'name' => 'デモ一覧', 'item' => 'https://proto.exbridge.jp/'), array('@type' => 'ListItem', 'position' => 2, 'name' => 'Kurage 政治資金台帳', 'item' => $url))),
));
function e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
?><!doctype html>
<html lang="ja"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= e($title) ?></title>
<meta name="description" content="<?= e($desc) ?>">
<link rel="canonical" href="<?= e($url) ?>">
<meta name="robots" content="index,follow,max-image-preview:large">
<meta name="color-scheme" content="light only">
<meta property="og:type" content="website"><meta property="og:site_name" content="株式会社エクスブリッジ">
<meta property="og:title" content="<?= e($title) ?>"><meta property="og:description" content="<?= e($desc) ?>">
<meta property="og:url" content="<?= e($url) ?>"><meta property="og:image" content="<?= e($url) ?>kseijishikin-ogp.png"><meta property="og:image:width" content="1200"><meta property="og:image:height" content="630"><meta property="og:locale" content="ja_JP">
<meta name="twitter:card" content="summary_large_image"><meta name="twitter:image" content="<?= e($url) ?>kseijishikin-ogp.png">
<script type="application/ld+json"><?= json_encode($ld, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?></script>
<style>
:root{--b:#2f5f8a;--bd:#1f3f5c;--ink:#1b2329;--mut:#55626c;--line:#d7e0e8;--paper:#f5f8fb}
*{box-sizing:border-box}html,body{overflow-x:hidden;max-width:100%}
body{margin:0;background:var(--paper);color:var(--ink);font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","Hiragino Sans","Noto Sans JP",sans-serif;line-height:1.8}
img{max-width:100%;height:auto}a{color:var(--bd)}
.wrap{width:min(1060px,calc(100% - 32px));margin:0 auto}
header{background:#fff;border-bottom:1px solid var(--line)}
header .wrap{display:flex;align-items:center;gap:10px;padding:12px 0}
header a.brand{display:flex;align-items:center;gap:9px;color:var(--ink);text-decoration:none;font-weight:900}
.brand-mark{width:32px;height:32px;object-fit:contain}
.hero{display:grid;grid-template-columns:minmax(0,1.4fr) minmax(0,.8fr);gap:28px;align-items:center;padding:36px 0 18px}
.hero>*{min-width:0}
.eyebrow{display:inline-block;background:#e3edf5;color:var(--bd);border-radius:99px;padding:4px 12px;font-size:12.5px;font-weight:900}
h1{font-size:clamp(25px,5.4vw,40px);line-height:1.35;margin:12px 0}
.lead{color:var(--mut);font-size:16.5px;margin:0 0 14px}
.mascot{width:240px;height:auto;object-fit:contain;justify-self:center}
.btns{display:flex;gap:10px;flex-wrap:wrap}
.btn{display:inline-flex;align-items:center;gap:6px;background:var(--b);color:#fff;font-weight:900;text-decoration:none;padding:13px 24px;border-radius:999px;border:0;font-size:16px;font-family:inherit;cursor:pointer}
.btn.ghost{background:#fff;color:var(--bd);border:1.5px solid var(--b)}
.pshare{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin:0 0 18px}
.pshare .btn{padding:7px 15px;font-size:13.5px;background:#fff;color:var(--ink);border:1.5px solid #b9c9d8}
.pshare .btn.xb{background:#1b2329;color:#fff;border-color:#1b2329}.pshare .ok{font-size:13px;color:var(--bd);font-weight:800}
.hint{font-size:13px;color:var(--mut);margin-top:8px}
section{padding:22px 0}
h2{font-size:23px;margin:0 0 12px}
h3{font-size:17px;margin:0 0 6px}
.grid3{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}
.grid2{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}
.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:18px 20px;box-shadow:0 1px 2px rgba(20,40,25,.04);min-width:0}
.card p{margin:0;font-size:15px;color:#2c373f}
.tag{display:inline-block;font-size:12px;font-weight:900;color:var(--bd);background:#e3edf5;border-radius:99px;padding:2px 10px;margin-bottom:8px}
.rule{border-left:6px solid var(--b)}
.scroll-x{overflow-x:auto;-webkit-overflow-scrolling:touch}
table{border-collapse:collapse;width:100%;font-size:14.5px;background:#fff}th,td{border:1px solid var(--line);padding:8px 10px;text-align:left;vertical-align:top}th{background:#e6eef5}
.steps{counter-reset:s;display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}
.steps .card::before{counter-increment:s;content:counter(s);display:inline-flex;width:30px;height:30px;border-radius:50%;background:var(--b);color:#fff;font-weight:900;align-items:center;justify-content:center;margin-bottom:8px}
details{background:#fff;border:1px solid var(--line);border-radius:12px;padding:12px 16px;margin:0 0 10px}
summary{font-weight:800;cursor:pointer}details p{margin:8px 0 0;color:#2c373f}
footer{padding:26px 0 36px;text-align:center;font-size:13px;color:var(--mut)}footer a{color:var(--mut)}
@media(max-width:820px){.hero,.grid3,.grid2,.steps{grid-template-columns:minmax(0,1fr)}.mascot{width:150px}}</style><?php if (($_SERVER['HTTP_HOST'] ?? '') === 'proto.exbridge.jp'): ?><script>(function(){var s=document.createElement("script");s.src="https://kurage.exbridge.jp/simpletrack.php?url="+encodeURIComponent(location.href)+"&ref="+encodeURIComponent(document.referrer);s.async=true;document.head.appendChild(s)})();</script><?php endif; ?></head><body>
<header><div class="wrap"><a class="brand" href="./"><img class="brand-mark" src="https://exbridge.jp/images/logo-mark-128.png" width="32" height="32" alt="株式会社エクスブリッジ">Kurage 政治資金台帳</a></div></header>
<main class="wrap">
<div class="hero">
  <div>
    <span class="eyebrow">政治団体の会計責任者・事務所の方へ</span>
    <h1>政治資金収支報告書を、出す前に点検する。</h1>
    <p class="lead">団体と年ごとに、収入と支出の帳簿を入れます（CSV で取り込めます）。寄附者の記載もれ、繰越しの食い違い、寄附やパーティーの上限、領収書等の確認もれ、二重の計上、団体どうしの寄附の食い違いを、条文の出どころつきで一覧にします。</p>
    <div class="pshare">
      <a class="btn xb" target="_blank" rel="noopener" href="https://x.com/intent/post?<?= e(http_build_query(array('text' => $share, 'url' => $url . '#ref=x-share-kseijishikin'))) ?>">𝕏 Xで共有</a>
      <button class="btn cp" type="button" data-copy="<?= e($share . "\n" . $url . '#ref=copy-kseijishikin') ?>">紹介文とURLをコピー</button>
      <span class="ok" hidden>コピーしました</span>
    </div>
    <div class="btns"><a class="btn" href="kseijishikin.php">デモを開く</a> <a class="btn ghost" href="https://kappstore.exbridge.jp/app.php?id=70507e7a18ad2e58#ref=kseijishikin-demo">導入版を見る</a></div>
    <p class="hint">架空の後援会と政党の支部の帳簿が入っています。わざと不備を入れてあるので、点検の結果をそのまま見られます。あなた専用で、2日で消えます。</p>
  </div>
  <img class="mascot" src="kseijishikin-mascot.png" width="240" height="240" alt="Kurage のマスコット">
</div>
<section><h2>点検すること</h2><div class="grid3">
  <div class="card"><span class="tag">記載</span><h3>寄附をした者の記載もれ</h3><p>同じ人からの寄附を1年分合算し、5万円を超えるのに住所・職業が入っていない行を出します。同じ名前で住所が違う行も知らせます。</p></div>
  <div class="card"><span class="tag">計算</span><h3>繰越しと残高の食い違い</h3><p>前年の報告書の「翌年への繰越し」と、ことしの前年からの繰越額を比べます。年末の現金・預金を入れると、帳簿の残高との差も出ます。</p></div>
  <div class="card"><span class="tag">支出</span><h3>明細と領収書等</h3><p>団体の種類に合わせて、明細を書く支出（5万円以上・1万円超）を選び出し、支出先の住所・目的・領収書等がそろっているかを見ます。</p></div>
  <div class="card"><span class="tag">上限</span><h3>寄附とパーティーの上限</h3><p>個人から年間150万円、パーティーの対価は1回150万円、会社からの寄附を受けられない団体、などにかかる行を「確かめる」に並べます。</p></div>
  <div class="card"><span class="tag">二重</span><h3>二重の計上</h3><p>同じ日・同じ相手・同じ金額の行が2つ以上あると知らせます。CSV を2回取り込んだときにも気づけます。</p></div>
  <div class="card"><span class="tag">照合</span><h3>団体どうしの食い違い</h3><p>後援会と政党の支部など、同じ台帳に入れた団体の間の寄附・交付金を、出した側と受けた側で突き合わせます。</p></div>
</div></section>
<section><h2>使い方</h2><div class="steps">
  <div class="card"><h3>帳簿を作る</h3><p>団体の名前・種類・年と、前年からの繰越額を入れます。</p></div>
  <div class="card"><h3>収入と支出を入れる</h3><p>画面から1行ずつ入れるか、会計ソフトや表計算の CSV を取り込みます。</p></div>
  <div class="card"><h3>点検の結果を見る</h3><p>「直す」と「確かめる」に分けて並びます。行を開いて直すと、すぐに結果が変わります。印刷と CSV にも出せます。</p></div>
  <div class="card"><h3>領収書と突き合わせる</h3><p>領収書の写しを入れると、AI が金額・年月日・発行した者を読み、帳簿の行と比べます。食い違いと、行の決まっていない領収書が並びます。</p></div>
  <div class="card"><h3>口座の明細と突き合わせる</h3><p>銀行の入出金明細の CSV を入れると、帳簿の収入・支出と比べます。帳簿に入れ忘れた入出金と、明細に無い振込みの収入が並びます。</p></div>
  <div class="card"><h3>収支報告書の様式で見る</h3><p>帳簿を、第14号様式（その1〜その20）の順に並べます。寄附と支出の内訳、小計と合計、資産等の有無まで。出す前に埋めることも知らせます。総務省の収支報告書作成ソフトに取り込む XML も出せます。</p></div>
</div></section>
<section><h2>決まりと出どころ</h2><div class="scroll-x"><table><tr><th>決まり</th><th>中身</th><th>出どころ</th></tr><?php foreach (sk_sources() as $r): ?><tr><td><b><?= e($r[0]) ?></b></td><td><?= e($r[1]) ?></td><td><?= e($r[2]) ?></td></tr><?php endforeach; ?></table></div>
<p class="hint">条文は、e-Gov 法令検索の政治資金規正法（2026年1月1日施行の版と、2027年1月1日施行の版）で確かめました。<?= e(sk_disclaimer()) ?></p></section>
<section><h2>この台帳で確かめられないこと</h2><div class="card rule"><ul style="margin:0;padding-left:20px"><?php foreach (sk_not_checked() as $x): ?><li><?= e($x) ?></li><?php endforeach; ?></ul></div></section>
<section><h2>よくある質問</h2><?php foreach ($faq as $q): ?><details><summary><?= e($q[0]) ?></summary><p><?= e($q[1]) ?></p></details><?php endforeach; ?></section>
</main>
<footer>株式会社エクスブリッジ　<a href="https://exbridge.jp/">exbridge.jp</a></footer>
<script>document.querySelectorAll('.cp').forEach(function(b){b.addEventListener('click',function(){navigator.clipboard.writeText(b.dataset.copy).then(function(){var o=b.parentNode.querySelector('.ok');o.hidden=false;setTimeout(function(){o.hidden=true},2000)})})})</script>
</body></html>
