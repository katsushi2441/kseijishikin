<?php
/**
 * Kurage 政治資金台帳（kseijishikin）
 *
 * 政治団体の会計帳簿（収入・支出・政治資金パーティー）を団体と年ごとに入れ、収支報告書を出す前に、記載もれ・計算の食い違い・上限・
 * 領収書等の確認もれ・二重の計上・団体どうしの寄附の食い違いを点検する。
 * 点検は、入力された帳簿の中で分かる範囲を機械的に確かめる。法令に違反しているかどうかは判定しない。監査の代わりにもならない。
 *
 *   ?p=            帳簿の一覧          ?p=book&b=   帳簿（集計と点検のまとめ）   ?p=check&b=  点検の結果
 *   ?p=ins&b=      収入                ?p=exs&b=    支出                         ?p=parties&b= パーティー
 *   ?p=report&b=   収支報告書の様式   ?p=cover&b=  表紙の事項                   ?p=assets&b= 資産等
 *   ?p=receipts&b= 領収書（AI で読んで、支出と突き合わせる）
 *   ?p=import&b=   CSV の取り込み      ?p=csv&b=&t= CSV の書き出し               ?p=rules     決まりと出どころ
 *
 * 置くもの: kseijishikin.php / kseijishikin_seido.php / kseijishikin_houkoku.php / kseijishikin_ryoshu.php / kseijishikin_koza.php / kseijishikin_soumu.php / kseijishikin-mascot.png / kseijishikin_config.php
 * データ : kseijishikin_data/（SQLite。初回に .htaccess で外から読めないようにする）
 * 必要  : PHP 8.1 以上・PDO SQLite・mbstring
 *
 * MIT License / (c) 株式会社エクスブリッジ
 */
declare(strict_types=1);
date_default_timezone_set('Asia/Tokyo');
require __DIR__ . '/kseijishikin_seido.php';
require __DIR__ . '/kseijishikin_houkoku.php';
require __DIR__ . '/kseijishikin_ryoshu.php';
require __DIR__ . '/kseijishikin_koza.php';
require __DIR__ . '/kseijishikin_soumu.php';
define('SK_HOME', PHP_SAPI === 'cli' && !getenv('SK_WEB_TEST') ? __DIR__ : dirname((string)($_SERVER['SCRIPT_FILENAME'] ?? __FILE__)));
if (is_file(SK_HOME . '/kseijishikin_config.php')) require SK_HOME . '/kseijishikin_config.php';
function sk_def(string $k, $v): void { if (!defined($k)) define($k, $v); }
sk_def('SK_OFFICE_NAME', '見本事務所');               // 画面の上に出す事務所の名前
sk_def('SK_PASS', '');                               // 合言葉（空のままでは入れない。デモを除く）
sk_def('SK_DATA_DIR', SK_HOME . '/kseijishikin_data');
sk_def('SK_DEMO', false);                            // デモ（訪問者ごとに別のデータを作り、2日で消す）
sk_def('SK_API_TOKEN', '');                          // AI（MCP）の窓口の合言葉（空なら窓口は閉じている）
sk_def('SK_BRAND_COLOR', '#2f5f8a');
sk_def('SK_AI_BASE', '');                            // 領収書を読む AI の送り先（OpenAI 互換。例 http://127.0.0.1:11434/v1）。空なら AI では読まない
sk_def('SK_AI_KEY', '');                             // その合言葉（要らなければ空）
sk_def('SK_AI_MODEL', 'gemma4:12b-it-qat');          // 画像を読めるモデル
sk_def('SK_AI_IMG_MAX', 1600);                        // AI に送る画像の長い辺（px）。大きい画像は縮めて送る（もとのファイルは変えない）
sk_def('SK_AI_PER_DAY', 500);                        // 1日に AI で読む枚数の上限
const SK_NAME = 'Kurage 政治資金台帳';
const SK_RC_MAX_BYTES = 8388608;                      // 領収書の画像1枚の大きさ（8MB）
const SK_RC_TYPES = array('image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp');
const SK_IMPORT_MAX = 5000;                          // 1回の取り込みの行数

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function sk_self(): string { return (string)strtok((string)($_SERVER['REQUEST_URI'] ?? '/kseijishikin.php'), '?'); }
function sk_u(string $p = '', array $q = array()): string { $q = ($p !== '' ? array('p' => $p) : array()) + $q; return sk_self() . ($q ? '?' . http_build_query($q) : ''); }
function sk_https(): bool { return (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' && $_SERVER['HTTPS'] !== '') || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'; }
function sk_path(): string { return rtrim(str_replace('\\', '/', dirname(sk_self())), '/') . '/'; }
function sk_now(): string { return date('Y-m-d H:i:s'); }
/** 日付の入力を Y-m-d にする（2026-04-01・2026/4/1・2026年4月1日・令和8年4月1日・20260401）。読めない・暦に無い日付は ''。 */
function sk_date(string $s): string
{
    $s = trim(mb_convert_kana($s, 'as', 'UTF-8'));
    $era = array('令和' => 2018, 'R' => 2018, '平成' => 1988, 'H' => 1988);
    $rng = array(2018 => array('2019-05-01', '9999-12-31'), 1988 => array('1989-01-08', '2019-04-30'));
    if (preg_match('/^(令和|平成|R|H)\s*(\d{1,2}|元)\s*[年.\/-]\s*(\d{1,2})\s*[月.\/-]\s*(\d{1,2})\s*日?$/u', $s, $m)) {
        $b = $era[$m[1]]; $y = ($m[2] === '元' ? 1 : (int)$m[2]) + $b; $mo = (int)$m[3]; $d = (int)$m[4];
        if (!checkdate($mo, $d, $y)) return '';
        $r = sprintf('%04d-%02d-%02d', $y, $mo, $d); return $r >= $rng[$b][0] && $r <= $rng[$b][1] ? $r : '';
    }
    if (preg_match('/^(\d{4})\s*[年.\/-]\s*(\d{1,2})\s*[月.\/-]\s*(\d{1,2})\s*日?$/u', $s, $m) || preg_match('/^(\d{4})(\d{2})(\d{2})$/', $s, $m)) { $y = (int)$m[1]; $mo = (int)$m[2]; $d = (int)$m[3]; }
    else return '';
    return $y >= 1990 && checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : '';
}
/** 金額の入力を整数にする（1,234,000・１２３４円・¥5000）。読めなければ null。マイナスは $neg のときだけ。 */
function sk_amount(string $s, bool $neg = false): ?int
{
    $s = str_replace(array(',', '円', '¥', '\\', ' ', '　'), '', trim(mb_convert_kana($s, 'as', 'UTF-8')));
    if (!preg_match($neg ? '/^-?\d{1,12}$/' : '/^\d{1,12}$/', $s)) return null;
    return (int)$s;
}

/* ================= 入力欄の決まり ================= */
/** k=列 l=見出し t=text|date|select|textarea|yen（金額・必ず数）|yeno（金額・空でもよい）|year o=選ぶ欄 ph=例 w=幅 req=必須 help=説明 g=見出し */
function sk_spec(string $t, int $book = 0): array
{
    $no = array('' => '（未確認）'); $pick = array('' => '（選ぶ）');
    $kinds = $pick; foreach (sk_org_kinds() as $k => $d) $kinds[$k] = $d[0];
    $ik = $pick; foreach (sk_in_kinds() as $k => $d) $ik[$k] = $d[0];
    $ek = $pick; foreach (sk_ex_kinds() as $k => $d) $ek[$k] = $d[0];
    $ps = array('0' => '（パーティーの対価ではない）'); if ($t === 'income') foreach (sk_parties($book) as $p) $ps[(string)$p['id']] = $p['name'] . ($p['held_on'] !== '' ? '（' . $p['held_on'] . '）' : '');
    $S = array(
        'book' => array(
            array('k' => 'org_name', 'l' => '団体の名前', 'req' => 1, 'ph' => '例：見本太郎後援会', 'w' => 2), array('k' => 'org_kind', 'l' => '団体の種類', 't' => 'select', 'o' => $kinds, 'req' => 1, 'w' => 2, 'help' => '種類で、明細を書く支出の金額・領収書等の決まり・寄附の上限が変わります'),
            array('k' => 'year', 'l' => '年（1月1日〜12月31日）', 't' => 'year', 'req' => 1, 'ph' => '2026', 'w' => 3), array('k' => 'carry_in', 'l' => '前年からの繰越額', 't' => 'yen', 'req' => 1, 'ph' => '0', 'w' => 3), array('k' => 'prev_carry_out', 'l' => '前年の報告書の「翌年への繰越し」', 't' => 'yeno', 'w' => 3, 'help' => '入れると、前年からの繰越額と合うかを確かめます'),
            array('g' => '年末（12月31日）の残高', 'k' => 'cash_end', 'l' => '現金', 't' => 'yeno', 'w' => 3), array('k' => 'bank_end', 'l' => '預金・貯金の合計', 't' => 'yeno', 'w' => 3, 'help' => '両方を入れると、帳簿の残高（繰越＋収入−支出）と合うかを確かめます'),
            array('k' => 'note', 'l' => 'メモ', 't' => 'textarea', 'w' => 1),
        ),
        'income' => array(
            array('k' => 'date', 'l' => '年月日', 't' => 'date', 'req' => 1, 'w' => 3), array('k' => 'kind', 'l' => '項目', 't' => 'select', 'o' => $ik, 'req' => 1, 'w' => 3), array('k' => 'amount', 'l' => '金額', 't' => 'yen', 'req' => 1, 'w' => 3),
            array('k' => 'name', 'l' => '名前（寄附をした者・支払をした者・借入先など）', 'w' => 2, 'ph' => '例：見本 花子／株式会社見本商事'), array('k' => 'address', 'l' => '住所（団体は主たる事務所の所在地）', 'w' => 2),
            array('k' => 'job', 'l' => '職業（団体は代表者の氏名）', 'w' => 3), array('k' => 'method', 'l' => '受け方', 't' => 'select', 'o' => $no + sk_methods(), 'w' => 3), array('k' => 'special', 'l' => '特例', 't' => 'select', 'o' => array('' => '（なし）') + sk_specials(), 'w' => 3),
            array('k' => 'party_id', 'l' => 'パーティー（対価のとき）', 't' => 'select', 'o' => $ps, 'w' => 2), array('k' => 'ptype', 'l' => '支払をした者の区分（対価のとき）', 't' => 'select', 'o' => $no + sk_ptypes(), 'w' => 2, 'help' => '収支報告書では、個人・法人その他の団体・政治団体に分けて書きます'),
            array('k' => 'summary', 'l' => '摘要（事業の種類・もとになった事実・匿名の寄附を受けた場所）', 'w' => 1),
            array('k' => 'memo', 'l' => 'メモ', 'w' => 1),
        ),
        'expense' => array(
            array('k' => 'date', 'l' => '年月日', 't' => 'date', 'req' => 1, 'w' => 3), array('k' => 'kind', 'l' => '項目', 't' => 'select', 'o' => $ek, 'req' => 1, 'w' => 3), array('k' => 'amount', 'l' => '金額', 't' => 'yen', 'req' => 1, 'w' => 3),
            array('k' => 'payee', 'l' => '支出を受けた者', 'w' => 2, 'ph' => '例：株式会社見本印刷'), array('k' => 'payee_address', 'l' => '住所', 'w' => 2),
            array('k' => 'purpose', 'l' => '目的', 'w' => 2, 'ph' => '例：会報の印刷'), array('k' => 'receipt', 'l' => '領収書等', 't' => 'select', 'o' => $no + sk_receipts(), 'w' => 2),
            array('g' => '収支報告書の区分', 'k' => 'sub', 'l' => '費目（政治活動費の小分類）', 'w' => 3, 'ph' => '例：大会費／印刷費／支部交付金', 'help' => '様式の「項目別区分」に「組織活動費（大会費）」のように出ます'),
            array('k' => 'jsub', 'l' => '事業費の区分（項目が事業費のとき）', 't' => 'select', 'o' => array('' => '（選ぶ）') + sk_jsubs(), 'w' => 3), array('k' => 'kofu', 'l' => '本部・支部への交付金', 't' => 'select', 'o' => array('' => '（ちがう）', '1' => '本部・支部への交付金'), 'w' => 3),
            array('k' => 'memo', 'l' => 'メモ（徴し難かった事情など）', 'w' => 1),
        ),
        'party' => array(
            array('k' => 'name', 'l' => 'パーティーの名称', 'req' => 1, 'ph' => '例：見本太郎君を励ます会', 'w' => 2), array('k' => 'held_on', 'l' => '開催日', 't' => 'date', 'w' => 3, 'help' => '開催日で、公開の基準（20万円超／5万円超）と口座への振込みの決まりが変わります'), array('k' => 'place', 'l' => '開催場所', 'w' => 3),
            array('k' => 'payers', 'l' => '対価の支払をした者の数', 't' => 'yeno', 'w' => 3, 'help' => '対価の収入が1,000万円以上のパーティー（特定パーティー）で、収支報告書に書きます'), array('k' => 'joint', 'l' => '共同で開催した政治団体の名称', 'w' => 2),
        ),
        'cover' => array(
            array('k' => 'kana', 'l' => '団体の名前のふりがな', 'w' => 2), array('k' => 'office', 'l' => '主たる事務所の所在地', 'w' => 2),
            array('k' => 'rep', 'l' => '代表者の氏名', 'w' => 3), array('k' => 'kaikei', 'l' => '会計責任者の氏名', 'w' => 3), array('k' => 'kaihi_count', 'l' => '党費・会費を納めた人の数（員数）', 't' => 'yeno', 'w' => 3),
            array('k' => 'tanto', 'l' => '事務担当者の氏名と電話（1行に1人。3人まで）', 't' => 'textarea', 'w' => 1),
            array('g' => '政治団体の区分', 'k' => 'c_kubun', 'l' => '政治団体の区分', 't' => 'select', 'o' => $no + sk_cover_kubun(), 'w' => 2), array('k' => 'c_area', 'l' => '活動区域の区分', 't' => 'select', 'o' => $no + sk_cover_area(), 'w' => 2),
            array('g' => '資金管理団体（12月31日現在）', 'k' => 'c_kanri', 'l' => '資金管理団体の指定の有無', 't' => 'select', 'o' => $no + array('ari' => '有', 'nashi' => '無'), 'w' => 3), array('k' => 'c_kanri_shoku', 'l' => '公職の種類', 'w' => 3, 'ph' => '例：衆議院議員見本県第1区選挙区（現職）'), array('k' => 'c_kanri_name', 'l' => '資金管理団体の届出をした者の氏名', 'w' => 3),
            array('k' => 'c_kanri_from', 'l' => '指定の期間（年の一部だけのとき）から', 't' => 'date', 'w' => 3), array('k' => 'c_kanri_to', 'l' => 'まで', 't' => 'date', 'w' => 3),
            array('g' => '国会議員関係政治団体（12月31日現在）', 'k' => 'c_kokkai', 'l' => '国会議員関係政治団体の区分', 't' => 'select', 'o' => array('' => '（当たらない・未確認）') + sk_cover_kokkai(), 'w' => 1),
            array('k' => 'c_kokkai_name', 'l' => '公職の候補者の氏名等', 'w' => 3), array('k' => 'c_kokkai_shoku', 'l' => '公職の種類等', 'w' => 3, 'ph' => '例：衆議院議員（現職）'),
            array('k' => 'c_kokkai_from', 'l' => '特例の適用期間（年の一部だけのとき）から', 't' => 'date', 'w' => 3), array('k' => 'c_kokkai_to', 'l' => 'まで', 't' => 'date', 'w' => 3),
        ),
        'receipt' => array(
            array('k' => 'r_date', 'l' => '年月日', 't' => 'date', 'w' => 3), array('k' => 'r_amount', 'l' => '金額', 't' => 'yeno', 'w' => 3), array('k' => 'r_to', 'l' => '宛名', 'w' => 3),
            array('k' => 'r_payee', 'l' => '領収書を出した者（店・会社）', 'w' => 2), array('k' => 'r_address', 'l' => 'その住所', 'w' => 2), array('k' => 'r_purpose', 'l' => '但し書き・品名', 'w' => 1),
        ),
        'asset' => array(
            array('k' => 'kind', 'l' => '資産等の項目', 't' => 'select', 'o' => $pick + array_map(fn($d) => $d[0] . '　' . $d[1], sk_asset_kinds()), 'req' => 1, 'w' => 1),
            array('k' => 'summary', 'l' => '摘要', 'w' => 2, 'req' => 1, 'help' => '土地・建物は所在、動産は品目、預金は「残高」、有価証券は種類、貸付金・借入金・敷金・出資は相手の名前'), array('k' => 'amount', 'l' => '金額（取得の価額・残高）', 't' => 'yen', 'req' => 1, 'w' => 3), array('k' => 'date', 'l' => '年月日（取得・設定・支払）', 't' => 'date', 'w' => 3),
            array('k' => 'note', 'l' => '備考（面積・数量・銘柄・施設の名称など）', 'w' => 1),
        ),
    );
    return $S[$t];
}

/* ================= データの置き場 ================= */
function sk_sandbox(): string
{
    static $id = null;
    if ($id !== null) return $id;
    $id = '';
    if (!SK_DEMO) return $id;
    $c = (string)($_COOKIE['sk_d'] ?? '');
    if (preg_match('/^[a-f0-9]{16}$/', $c) && is_dir(SK_DATA_DIR . '/demo/' . $c)) $id = $c;
    elseif (preg_match('/bot|crawl|spider|slurp|preview|fetch|curl|python|http|monitor/i', (string)($_SERVER['HTTP_USER_AGENT'] ?? 'bot'))) return $id = '0000000000000000';
    else $id = bin2hex(random_bytes(8));
    if ($id !== $c && PHP_SAPI !== 'cli') setcookie('sk_d', $id, array('expires' => time() + 86400 * 2, 'path' => sk_path(), 'secure' => sk_https(), 'httponly' => true, 'samesite' => 'Lax'));
    return $id;
}
function sk_dir(): string
{
    $d = SK_DATA_DIR . (SK_DEMO ? '/demo/' . sk_sandbox() : '');
    if (!is_dir($d)) { mkdir($d, 0700, true); if (SK_DEMO) sk_demo_sweep(); }
    if (!is_file(SK_DATA_DIR . '/.htaccess')) @file_put_contents(SK_DATA_DIR . '/.htaccess', "Require all denied\n");
    return $d;
}
function sk_rmtree(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: array() as $f) is_dir($f) ? sk_rmtree($f) : @unlink($f); @rmdir($d); }
function sk_demo_sweep(): void { foreach (glob(SK_DATA_DIR . '/demo/*', GLOB_ONLYDIR) ?: array() as $d) if (filemtime($d) < time() - 86400 * 2) sk_rmtree($d); }
function sk_ensure_table(PDO $db, string $table, array $spec, string $extra): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS ' . $table . ' (id INTEGER PRIMARY KEY AUTOINCREMENT, created_at TEXT, updated_at TEXT' . ($extra !== '' ? ', ' . $extra : '') . ')');
    $have = array_column($db->query('PRAGMA table_info(' . $table . ')')->fetchAll(), 'name');
    foreach ($spec as $f) if (!in_array($f['k'], $have, true)) $db->exec('ALTER TABLE ' . $table . ' ADD COLUMN ' . $f['k'] . ' ' . (in_array($f['t'] ?? 'text', array('yen'), true) || $f['k'] === 'party_id' ? 'INTEGER NOT NULL DEFAULT 0' : "TEXT NOT NULL DEFAULT ''"));
}
function sk_db(): PDO
{
    static $db = null;
    if ($db) return $db;
    $path = sk_dir() . '/kseijishikin.sqlite'; $new = !is_file($path);
    $db = new PDO('sqlite:' . $path, null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
    $db->exec('PRAGMA busy_timeout=5000; PRAGMA journal_mode=' . (SK_DEMO ? 'DELETE' : 'WAL') . '; PRAGMA foreign_keys=ON;');
    $db->exec("CREATE TABLE IF NOT EXISTS parties (id INTEGER PRIMARY KEY AUTOINCREMENT, created_at TEXT, updated_at TEXT, book_id INTEGER NOT NULL, name TEXT NOT NULL DEFAULT '', held_on TEXT NOT NULL DEFAULT '', place TEXT NOT NULL DEFAULT '')");
    sk_ensure_table($db, 'books', sk_spec('book'), ''); sk_ensure_table($db, 'books', sk_spec('cover'), ''); sk_ensure_table($db, 'parties', sk_spec('party'), 'book_id INTEGER NOT NULL');
    sk_ensure_table($db, 'assets', sk_spec('asset'), 'book_id INTEGER NOT NULL REFERENCES books(id)');
    sk_ensure_table($db, 'receipts', sk_spec('receipt'), "book_id INTEGER NOT NULL REFERENCES books(id), expense_id INTEGER NOT NULL DEFAULT 0, file TEXT NOT NULL DEFAULT '', mime TEXT NOT NULL DEFAULT '', sha TEXT NOT NULL DEFAULT '', size INTEGER NOT NULL DEFAULT 0, orig TEXT NOT NULL DEFAULT '', state TEXT NOT NULL DEFAULT 'new', checked TEXT NOT NULL DEFAULT '', ai_raw TEXT NOT NULL DEFAULT '', ai_err TEXT NOT NULL DEFAULT '', ai_at TEXT NOT NULL DEFAULT ''");
    $db->exec('CREATE TABLE IF NOT EXISTS ai_log (id INTEGER PRIMARY KEY AUTOINCREMENT, at TEXT NOT NULL, receipt_id INTEGER NOT NULL DEFAULT 0, ok INTEGER NOT NULL DEFAULT 0, ms INTEGER NOT NULL DEFAULT 0); CREATE INDEX IF NOT EXISTS r_b ON receipts(book_id, expense_id)');
    $db->exec("CREATE TABLE IF NOT EXISTS bank_lines (id INTEGER PRIMARY KEY AUTOINCREMENT, created_at TEXT, updated_at TEXT, book_id INTEGER NOT NULL REFERENCES books(id), account TEXT NOT NULL DEFAULT '', date TEXT NOT NULL DEFAULT '', out_amt INTEGER NOT NULL DEFAULT 0, in_amt INTEGER NOT NULL DEFAULT 0, balance TEXT NOT NULL DEFAULT '', summary TEXT NOT NULL DEFAULT '', k TEXT NOT NULL DEFAULT '', side TEXT NOT NULL DEFAULT '', row_id INTEGER NOT NULL DEFAULT 0, skip TEXT NOT NULL DEFAULT '', note TEXT NOT NULL DEFAULT ''); CREATE INDEX IF NOT EXISTS bl_b ON bank_lines(book_id, account, date)");
    sk_ensure_table($db, 'incomes', sk_spec_cols('income'), 'book_id INTEGER NOT NULL REFERENCES books(id)');
    sk_ensure_table($db, 'expenses', sk_spec_cols('expense'), 'book_id INTEGER NOT NULL REFERENCES books(id)');
    $db->exec('CREATE INDEX IF NOT EXISTS i_b ON incomes(book_id, date); CREATE INDEX IF NOT EXISTS e_b ON expenses(book_id, date); CREATE INDEX IF NOT EXISTS p_b ON parties(book_id); CREATE INDEX IF NOT EXISTS a_b ON assets(book_id)');
    if ($new && SK_DEMO) sk_demo_seed($db);
    if (SK_DEMO) @touch(sk_dir());
    return $db;
}
/** 表を作るための列の決まり（パーティーの一覧を引かない形）。 */
function sk_spec_cols(string $t): array
{
    $cols = array('income' => array('date' => '', 'kind' => '', 'amount' => 'yen', 'name' => '', 'address' => '', 'job' => '', 'method' => '', 'special' => '', 'party_id' => '', 'ptype' => '', 'summary' => '', 'memo' => ''),
        'expense' => array('date' => '', 'kind' => '', 'amount' => 'yen', 'payee' => '', 'payee_address' => '', 'purpose' => '', 'receipt' => '', 'sub' => '', 'jsub' => '', 'kofu' => '', 'memo' => ''));
    $o = array(); foreach ($cols[$t] as $k => $ty) $o[] = array('k' => $k, 't' => $ty === '' ? 'text' : $ty); return $o;
}
function sk_one(string $sql, array $a = array()): ?array { $s = sk_db()->prepare($sql); $s->execute($a); return $s->fetch() ?: null; }
function sk_all(string $sql, array $a = array()): array { $s = sk_db()->prepare($sql); $s->execute($a); return $s->fetchAll(); }
function sk_exec(string $sql, array $a = array()): void { sk_db()->prepare($sql)->execute($a); }
function sk_insert(string $table, array $v): int
{
    $v += array('created_at' => sk_now(), 'updated_at' => sk_now());
    sk_exec('INSERT INTO ' . $table . ' (' . implode(', ', array_keys($v)) . ') VALUES (' . implode(', ', array_fill(0, count($v), '?')) . ')', array_values($v));
    return (int)sk_db()->lastInsertId();
}
function sk_update(string $table, int $id, array $v): void
{
    $v['updated_at'] = sk_now();
    sk_exec('UPDATE ' . $table . ' SET ' . implode(', ', array_map(fn($k) => $k . ' = ?', array_keys($v))) . ' WHERE id = ?', array_merge(array_values($v), array($id)));
}
function sk_book(int $id): ?array { return $id ? sk_one('SELECT * FROM books WHERE id = ?', array($id)) : null; }
function sk_books(): array { return sk_all('SELECT * FROM books ORDER BY year DESC, org_name, id'); }
function sk_ins(int $b): array { return sk_all('SELECT * FROM incomes WHERE book_id = ? ORDER BY date, id', array($b)); }
function sk_exs(int $b): array { return sk_all('SELECT * FROM expenses WHERE book_id = ? ORDER BY date, id', array($b)); }
function sk_parties(int $b): array { return $b ? sk_all('SELECT * FROM parties WHERE book_id = ? ORDER BY held_on, id', array($b)) : array(); }
function sk_assets(int $b): array { return sk_all('SELECT * FROM assets WHERE book_id = ? ORDER BY kind, date, id', array($b)); }
function sk_rcs(int $b): array { return sk_all('SELECT * FROM receipts WHERE book_id = ? ORDER BY id', array($b)); }
function sk_row(string $table, int $id, int $b): ?array { return $id ? sk_one('SELECT * FROM ' . $table . ' WHERE id = ? AND book_id = ?', array($id, $b)) : null; }
/** その帳簿の点検の結果（同じ年のほかの団体の帳簿も読んで、団体どうしを突き合わせる）。 */
function sk_findings(array $book): array
{
    $others = array();
    foreach (sk_all('SELECT * FROM books WHERE year = ? AND id <> ?', array($book['year'], $book['id'])) as $o) $others[] = array('book' => $o, 'ins' => sk_ins((int)$o['id']), 'exs' => sk_exs((int)$o['id']));
    return sk_check($book, sk_ins((int)$book['id']), sk_exs((int)$book['id']), sk_parties((int)$book['id']), $others);
}
function sk_count_lv(array $F): array { $c = array('fix' => 0, 'chk' => 0); foreach ($F as $f) $c[$f['lv']]++; return $c; }

/* ================= ログイン ================= */
function sk_fp(): string { return hash('sha256', SK_HOME . "\0" . (string)SK_PASS); }
function sk_csrf(): string { if (empty($_SESSION['sk_csrf'])) $_SESSION['sk_csrf'] = bin2hex(random_bytes(16)); return '<input type="hidden" name="csrf" value="' . h($_SESSION['sk_csrf']) . '">'; }
function sk_csrf_ok(): bool { return isset($_SESSION['sk_csrf'], $_POST['csrf']) && is_string($_POST['csrf']) && hash_equals((string)$_SESSION['sk_csrf'], $_POST['csrf']); }
function sk_session_start(): void
{
    session_name('kseijishikin_' . substr(hash('sha256', SK_HOME . "\0" . SK_PASS), 0, 12));
    ini_set('session.use_strict_mode', '1'); ini_set('session.use_only_cookies', '1');
    session_set_cookie_params(array('lifetime' => 0, 'path' => sk_path(), 'secure' => sk_https(), 'httponly' => true, 'samesite' => 'Lax'));
    session_start();
}
function sk_in(): bool { return SK_DEMO || ((string)SK_PASS !== '' && isset($_SESSION['sk_in']) && hash_equals(sk_fp(), (string)$_SESSION['sk_in'])); }
function sk_post(): bool { return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'; }
function sk_go(string $url): void { header('Location: ' . $url); }
/** 合言葉を試す回数（同じ接続元から10分で10回まちがえるまで）。確かめる前に1回と数え、合っていたら消す。 */
function sk_gate(string $file): bool
{
    $h = @fopen(sk_dir() . '/' . $file, 'c+'); if (!$h) return false;
    flock($h, LOCK_EX); $now = time(); $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $a = json_decode((string)stream_get_contents($h), true) ?: array();
    foreach ($a as $k => $ts) { $a[$k] = array_values(array_filter((array)$ts, fn($t) => $t > $now - 600)); if (!$a[$k]) unset($a[$k]); }
    $ok = count($a[$ip] ?? array()) < 10; if ($ok) $a[$ip][] = $now;
    ftruncate($h, 0); rewind($h); fwrite($h, (string)json_encode($a)); fflush($h); flock($h, LOCK_UN); fclose($h);
    return $ok;
}
function sk_gate_ok(string $file): void
{
    $h = @fopen(sk_dir() . '/' . $file, 'c+'); if (!$h) return;
    flock($h, LOCK_EX); $ip = (string)($_SERVER['REMOTE_ADDR'] ?? ''); $a = json_decode((string)stream_get_contents($h), true) ?: array();
    if (!empty($a[$ip])) { array_pop($a[$ip]); if (!$a[$ip]) unset($a[$ip]); }
    ftruncate($h, 0); rewind($h); fwrite($h, (string)json_encode($a)); fflush($h); flock($h, LOCK_UN); fclose($h);
}

/* ================= 画面の共通部品 ================= */
function sk_head(string $title): void
{
    header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store'); header('X-Content-Type-Options: nosniff'); header('Referrer-Policy: same-origin'); header('X-Frame-Options: SAMEORIGIN');
    $robots = !SK_DEMO;   // 事務所の中に置く前提なので、デモ以外は検索に出さない
    if ($robots) header('X-Robots-Tag: noindex');
    $c = h(SK_BRAND_COLOR);
    echo '<!doctype html><html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">'
       . ($robots ? '<meta name="robots" content="noindex">' : '') . '<meta name="color-scheme" content="light only"><meta name="theme-color" content="' . $c . '"><title>' . h($title) . '</title><style>'
       . ':root{--b:' . $c . ';--bd:#1f3f5c;--ink:#1b2329;--mut:#55626c;--line:#d7e0e8;--paper:#f5f8fb;--soft:#e3edf5}'
       . '*{box-sizing:border-box}html,body{overflow-x:hidden;max-width:100%}'
       . 'body{margin:0;background:var(--paper);color:var(--ink);font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","Hiragino Sans","Noto Sans JP",Meiryo,sans-serif;line-height:1.7;-webkit-text-size-adjust:100%}'
       . 'img{max-width:100%}.wrap{max-width:1140px;margin:0 auto;padding:14px}a{color:var(--bd)}'
       . 'header.top{background:#fff;border-bottom:3px solid var(--b)}header.top .wrap{display:flex;align-items:center;gap:10px;padding:9px 14px;flex-wrap:wrap}'
       . 'a.brand{display:flex;align-items:center;gap:8px;color:var(--ink);text-decoration:none;font-weight:900;font-size:16.5px;min-width:0}a.brand img{width:32px;height:36px;object-fit:contain;flex:0 0 auto}a.brand small{display:block;font-size:11px;font-weight:400;color:var(--mut);line-height:1.2}'
       . 'nav.tabs{display:flex;gap:6px;flex-wrap:wrap;margin-left:auto;align-items:center}nav.tabs a{font-size:13px;padding:5px 11px;border:1px solid var(--line);border-radius:99px;text-decoration:none;color:var(--mut);background:#fff;white-space:nowrap}nav.tabs a.on{border-color:var(--b);color:var(--bd);font-weight:800}'
       . '.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:16px;margin:12px 0;min-width:0}'
       . 'h1{font-size:21px;margin:2px 0 8px;line-height:1.4;word-break:break-word}h2{font-size:16.5px;margin:0 0 8px}h3{font-size:15px;margin:12px 0 6px}p{margin:0 0 8px}.mut{color:var(--mut);font-size:13.5px}'
       . '.btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;background:var(--b);color:#fff;border:0;border-radius:12px;padding:11px 18px;font-size:15px;font-weight:800;cursor:pointer;text-decoration:none;font-family:inherit;-webkit-appearance:none}'
       . '.btn.ghost{background:#fff;color:var(--bd);border:2px solid var(--b)}.btn.gray{background:#fff;color:var(--mut);border:2px solid #ccd7de}.btn.sm{font-size:13px;padding:6px 12px;border-radius:9px;white-space:nowrap}'
       . '.lv{display:inline-block;border-radius:7px;padding:1px 9px;font-size:12.5px;font-weight:900;white-space:nowrap}.lv.fix{background:#fdeaea;color:#a11d1d;border:1px solid #eab6b6}.lv.chk{background:#fff4d6;color:#7a5200;border:1px solid #ecd08a}.lv.ok{background:#e7f5ea;color:#1c5e2c;border:1px solid #addcb7}.lv.gray{background:#eef0f2;color:#4b5563;border:1px solid #d1d5db}'
       . 'input[type=text],input[type=password],input[type=search],input[type=file],select,textarea{width:100%;font-size:16px;font-family:inherit;border:2px solid var(--line);border-radius:11px;padding:9px 12px;background:#fff;color:var(--ink)}textarea{min-height:80px;line-height:1.7}'
       . 'label.f{display:block;font-size:13px;font-weight:800;margin:10px 0 4px}.req{color:#b42318}'
       . '.fg{display:grid;grid-template-columns:repeat(6,minmax(0,1fr));gap:0 12px}.fg>*{min-width:0}.w1{grid-column:span 6}.w2{grid-column:span 3}.w3{grid-column:span 2}.fg h3.g{grid-column:span 6;border-top:1px dashed var(--line);padding-top:10px;margin:14px 0 0;color:var(--bd)}'
       . '.grid2{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:12px}.grid2>*{min-width:0}.grid4{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px}.grid4>*{min-width:0}'
       . '.scroll-x{overflow-x:auto;-webkit-overflow-scrolling:touch;max-width:100%}table{border-collapse:collapse;width:100%;font-size:13.5px}th,td{border-bottom:1px solid var(--line);padding:7px 9px;text-align:left;vertical-align:top;word-break:break-word}th{background:#e6eef5;white-space:nowrap;font-size:12.5px}td.n,th.n{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}td.d{white-space:nowrap}tr.sum td{font-weight:900;background:#f3f7fa}'
       . '.stat{background:#fff;border:1px solid var(--line);border-radius:14px;padding:12px 14px;min-width:0;display:block}.stat b{display:block;font-size:22px;line-height:1.3;word-break:break-all}.stat span{font-size:12.5px;color:var(--mut)}a.stat{text-decoration:none;color:var(--ink)}.stat b.ng{color:#a11d1d}.stat b.wn{color:#7a5200}'
       . '.note{background:#fff8e6;border:1px solid #e9c46a;color:#5e4500;border-radius:10px;padding:8px 12px;font-size:13px;margin:10px 0}.info{background:#eaf2f8;border:1px solid #b5cbdc;color:#1f3f5c;border-radius:10px;padding:8px 12px;font-size:13px;margin:10px 0}'
       . '.demo{background:#fff8e6;border:1px solid #e3b440;color:#6b4d00;border-radius:10px;padding:8px 12px;font-size:13px;margin:10px 0}.err{background:#fdeaea;border:1px solid #eab6b6;color:#8a2f2f;border-radius:10px;padding:8px 12px;font-size:14px;margin:10px 0}.ok-msg{background:#e7f5ea;border:1px solid #addcb7;color:#1c5e2c;border-radius:10px;padding:8px 12px;font-size:14px;margin:10px 0}'
       . '.bar{display:flex;gap:8px;align-items:center;flex-wrap:wrap}.bar select{width:auto;max-width:100%}li{overflow-wrap:anywhere}'
       . '.find{border:1px solid var(--line);border-radius:12px;padding:10px 14px;margin:10px 0;background:#fff}.find h3{margin:0 0 2px;font-size:15px}.find ul{margin:6px 0 0;padding-left:20px}.find li{margin:4px 0}.find .src{font-size:12.5px;color:var(--mut)}'
       . '.sheet{background:#fff;border:1px solid var(--line,#c9d3dc);border-radius:6px;padding:22px 24px;margin:14px 0;color:#000}.sheet h2{font-size:16px;margin:4px 0 8px}.sheet h2.big{text-align:center;font-size:22px;margin:18px 0}.sheet .sno{font-size:12px;margin:0}.sheet .sgrp{text-align:right;font-weight:700;margin:0 0 6px}.sheet table{width:100%;border-collapse:collapse}.sheet th,.sheet td{border:1px solid #333;padding:5px 7px;font-size:13px;vertical-align:top;background:#fff;color:#000}.sheet th{background:#eef2f6;text-align:left;font-weight:700}.sheet th{white-space:normal}.sheet th.n,.sheet td.n{text-align:right;white-space:nowrap}.sheet td.d{white-space:nowrap}.sheet.join{margin-bottom:0;border-bottom:0;border-radius:6px 6px 0 0}.sheet.join+.sheet{margin-top:0;border-top:0;border-radius:0 0 6px 6px}.sheet.join+.sheet .sno{display:none}.sheet tr.sum td{font-weight:700;background:#f6f8fa}.sheet table.kv th{width:30%}.sheet .bx{display:inline-block;margin:0 14px 2px 0}.warnlist li{margin:3px 0}.rcimg{max-width:100%;height:auto;border:1px solid var(--line);border-radius:8px;background:#fff}.rcth{width:84px;height:60px;object-fit:cover;border:1px solid var(--line);border-radius:6px;background:#fff;display:block}'
       . '.printhead{display:none}[hidden]{display:none!important}footer{text-align:center;font-size:12px;color:var(--mut);padding:14px 0 calc(26px + env(safe-area-inset-bottom))}footer a{color:var(--mut)}'
       . '@media(max-width:760px){.grid2{grid-template-columns:minmax(0,1fr)}.grid4{grid-template-columns:repeat(2,minmax(0,1fr))}.w2,.w3{grid-column:span 6}nav.tabs{margin-left:0;width:100%}.scroll-x>table{min-width:680px}}'
       . '@media print{header.top,.noprint,footer,.demo{display:none!important}.sheet{border:0;border-radius:0;padding:0;margin:0;break-after:page}.sheet:last-of-type,.sheet.join{break-after:auto}.sheet.join{margin-bottom:14pt}.sheet .scroll-x{overflow:visible}.sheet table{min-width:0!important;width:calc(100% - 1px)}.sheet th,.sheet td{font-size:9.5pt}.printhead{display:block}body{background:#fff;font-size:10.5pt}.card,.find{border:0;padding:0;margin:0 0 10px}.find{break-inside:avoid}.wrap{max-width:none;padding:0}th{background:#eee!important;-webkit-print-color-adjust:exact;print-color-adjust:exact}.scroll-x{overflow:visible}a{color:#000;text-decoration:none}}'
       . '</style></head><body>';
}
function sk_top(string $on = '', ?array $book = null): void
{
    echo '<header class="top"><div class="wrap"><a class="brand" href="' . h(sk_u()) . '"><img src="kseijishikin-mascot.png" width="32" height="36" alt="Kurage"><span>' . SK_NAME . '<small>' . h(SK_OFFICE_NAME) . '</small></span></a>';
    if ($on !== 'login') {
        echo '<nav class="tabs"><a class="' . ($on === '' ? 'on' : '') . '" href="' . h(sk_u()) . '">帳簿の一覧</a>';
        if ($book) foreach (array('book' => '集計', 'check' => '点検', 'ins' => '収入', 'exs' => '支出', 'receipts' => '領収書', 'bank' => '口座明細', 'parties' => 'パーティー', 'assets' => '資産等', 'report' => '収支報告書', 'import' => '取り込み') as $p => $t) echo '<a class="' . ($p === $on ? 'on' : '') . '" href="' . h(sk_u($p, array('b' => $book['id']))) . '">' . h($t) . '</a>';
        echo '</nav>';
    }
    echo '</div></header><div class="wrap">';
    if (SK_DEMO) echo '<div class="demo">これはデモです。入っているのは架空の団体と人の見本で、あなた専用です（ほかの人には見えません）。2日たつと消えます。本物の名前や住所は入れないでください。</div>';
    if ($book && $on !== '') echo '<p class="mut noprint" style="margin:8px 0 0">' . h($book['org_name']) . '｜' . h($book['year']) . '年分｜' . h(sk_org_kinds()[$book['org_kind']][0] ?? '') . '</p>';
}
/** 画面と印刷の下に必ず出す断り。 */
function sk_disclaimer(): string { return 'この点検は、入力された帳簿の中で分かる範囲を機械的に確かめるものです。法令に違反しているかどうかを判定するものではなく、登録政治資金監査人の監査や、選挙管理委員会・総務省の確認の代わりにはなりません。'; }
function sk_foot(): void
{
    echo '<p class="mut" style="margin-top:16px">' . h(sk_disclaimer()) . '</p></div><footer>' . SK_NAME;
    if (sk_in()) echo '　<a href="' . h(sk_u('rules')) . '">決まりと出どころ</a>';
    if (!SK_DEMO && sk_in()) echo '　<a href="' . h(sk_u('logout')) . '">ログアウト</a>';
    if (SK_DEMO) echo '<p style="margin:6px 0">これはデモです。<a href="./#ref=kseijishikin-demo-foot">製品の説明を見る</a></p>';
    echo '</footer></body></html>';
}
function sk_404(string $why = '見つかりません', int $code = 404): void { http_response_code($code); sk_head($why . '｜' . SK_NAME); sk_top('x'); echo '<div class="card"><h1>' . h($why) . '</h1><a class="btn" href="' . h(sk_u()) . '">帳簿の一覧へ</a></div>'; sk_foot(); }
function sk_msgs(string $msg, string $err): string { return ($msg !== '' ? '<div class="ok-msg">' . h($msg) . '</div>' : '') . ($err !== '' ? '<div class="err">' . nl2br(h($err)) . '</div>' : ''); }
function sk_tag(string $cls, string $text): string { return '<span class="lv ' . h($cls) . '">' . h($text) . '</span>'; }
function sk_flash(?string $s = null): string { if ($s !== null) { $_SESSION['sk_flash'] = $s; return ''; } $m = (string)($_SESSION['sk_flash'] ?? ''); unset($_SESSION['sk_flash']); return $m; }
function sk_fields(array $spec, array $v): string
{
    $o = '<div class="fg">';
    foreach ($spec as $f) {
        $k = $f['k']; $t = $f['t'] ?? 'text'; $val = (string)($v[$k] ?? ''); $w = 'w' . ($f['w'] ?? 2);
        if (!empty($f['g'])) $o .= '<h3 class="g">' . h($f['g']) . '</h3>';
        $lab = h($f['l']) . (!empty($f['req']) ? ' <span class="req">*</span>' : ''); $help = !empty($f['help']) ? '<p class="mut" style="margin:2px 0 0">' . h($f['help']) . '</p>' : '';
        $o .= '<div class="' . $w . '" data-f="' . h($k) . '"><label class="f" for="f_' . h($k) . '">' . $lab . '</label>';
        if ($t === 'select') { $o .= '<select id="f_' . h($k) . '" name="' . h($k) . '">'; foreach ($f['o'] as $ok => $ot) $o .= '<option value="' . h($ok) . '"' . ((string)$ok === $val ? ' selected' : '') . '>' . h($ot) . '</option>'; $o .= '</select>'; }
        elseif ($t === 'textarea') $o .= '<textarea id="f_' . h($k) . '" name="' . h($k) . '">' . h($val) . '</textarea>';
        else $o .= '<input type="text" id="f_' . h($k) . '" name="' . h($k) . '" value="' . h($val) . '" placeholder="' . h($f['ph'] ?? ($t === 'date' ? '2026-04-01' : '')) . '"' . (in_array($t, array('yen', 'yeno', 'year'), true) ? ' inputmode="numeric"' : '') . ' autocomplete="off">';
        $o .= $help . '</div>';
    }
    return $o . '</div>';
}
/** 送られた値を欄の決まりで読む。戻り値は [値, エラー]。読めない値は、黙って空にしない。 */
function sk_read(array $spec, array $src): array
{
    $v = array(); $err = '';
    foreach ($spec as $f) {
        $k = $f['k']; $t = $f['t'] ?? 'text'; $in = $src[$k] ?? ''; $in = is_scalar($in) ? (string)$in : '';
        $raw = trim(mb_scrub($in, 'UTF-8')); $e = ''; $cut = mb_substr($raw, 0, 30);
        if (!empty($f['req']) && $raw === '') $e = $f['l'] . ($t === 'select' ? 'を選んでください。' : 'を入れてください。');
        if ($t === 'date' && $raw !== '') { $d = sk_date($raw); if ($d === '') $e = $f['l'] . '「' . $cut . '」は、暦に無いか読めない日付です。2026-04-01 のように入れてください。'; $raw = $d ?: $raw; }
        if (($t === 'yen' || $t === 'yeno') && $raw !== '') { $x = sk_amount($raw); if ($x === null) $e = $f['l'] . '「' . $cut . '」は、0以上の整数で入れてください。'; else $raw = (string)$x; }
        if ($t === 'year' && $raw !== '') { $raw = mb_convert_kana($raw, 'as', 'UTF-8'); if (!preg_match('/^(19[9]\d|20\d\d)$/', $raw)) $e = $f['l'] . '「' . $cut . '」は、2026 のように西暦4桁で入れてください。'; }
        if ($t === 'select' && !array_key_exists($raw, $f['o'])) { $e = $f['l'] . 'の値が選ぶ欄にありません。'; $raw = ''; }
        if ($e !== '' && $err === '') $err = $e;
        $v[$k] = $t === 'yen' || $k === 'party_id' ? (int)$raw : mb_substr($raw, 0, $t === 'textarea' ? 4000 : 300);
    }
    return array($v, $err);
}
/** 項目とほかの欄の組み合わせの決まり（保存の前に確かめる）。 */
function sk_check_income(array $v, array $book): string
{
    if ($v['amount'] <= 0) return '金額は1円以上で入れてください。';
    if ($v['kind'] === 'party' && !$v['party_id']) return 'パーティーの対価は、どのパーティーかを選んでください（無ければ、先に「パーティー」で登録します）。';
    if ($v['kind'] !== 'party' && $v['party_id']) return 'パーティーを選べるのは、項目が「政治資金パーティーの対価」のときだけです。';
    if ($v['special'] !== '' && !sk_is_kifu($v['kind'])) return '特例を選べるのは、項目が寄附のときだけです。';
    return '';
}
function sk_h1(string $t, string $btn = ''): string { return '<div class="bar" style="justify-content:space-between"><h1>' . h($t) . '</h1><div class="bar noprint">' . $btn . '</div></div>'; }
function sk_a(string $label, string $p, array $q = array(), string $cls = 'btn ghost sm'): string { return '<a class="' . $cls . '" href="' . h(sk_u($p, $q)) . '">' . h($label) . '</a>'; }
function sk_table(array $head, array $rows, string $empty, array $num = array(), array $sum = array()): string
{
    if (!$rows) return '<p class="mut">' . h($empty) . '</p>';
    $o = '<div class="scroll-x"><table><tr>'; foreach ($head as $i => $x) $o .= '<th' . (in_array($i, $num, true) ? ' class="n"' : '') . '>' . h($x) . '</th>'; $o .= '</tr>';
    foreach ($rows as $ri => $r) { $o .= '<tr' . (in_array($ri, $sum, true) ? ' class="sum"' : '') . '>'; foreach (array_values($r) as $i => $c) $o .= '<td' . (in_array($i, $num, true) ? ' class="n"' : '') . '>' . $c . '</td>'; $o .= '</tr>'; }
    return $o . '</table></div>';
}

/* ================= 入口 ================= */
if (PHP_SAPI !== 'cli' || getenv('SK_WEB_TEST')) {
    if (($_GET['api'] ?? '') === 'mcp') { sk_api_mcp(); exit; }
    sk_session_start();
    $p = is_string($_GET['p'] ?? '') ? (string)($_GET['p'] ?? '') : ''; $id = is_scalar($_GET['id'] ?? 0) ? (int)($_GET['id'] ?? 0) : 0; $b = is_scalar($_GET['b'] ?? 0) ? (int)($_GET['b'] ?? 0) : 0;
    if ($p === 'logout') { $_SESSION = array(); session_regenerate_id(true); sk_go(sk_u()); exit; }
    if ($p === 'login' || !sk_in()) { sk_page_login(); exit; }
    if (sk_post() && !$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) { sk_404('送ったファイルが大きすぎて、受け取れませんでした。行を分けて、もう一度送ってください（何も保存されていません）', 413); exit; }
    if (sk_post() && !sk_csrf_ok()) { sk_404('画面が古くなっています。前の画面を開き直して、もう一度送ってください', 400); exit; }
    $free = array('' => 'home', 'book_edit' => 'book_edit', 'rules' => 'rules');   // 帳簿を選ばずに開ける画面
    $need = array('book' => 'book', 'check' => 'check', 'ins' => 'ins', 'in_edit' => 'in_edit', 'exs' => 'exs', 'ex_edit' => 'ex_edit', 'parties' => 'parties', 'party_edit' => 'party_edit', 'import' => 'import', 'csv' => 'csv', 'report' => 'report', 'cover' => 'cover', 'assets' => 'assets', 'asset_edit' => 'asset_edit', 'receipts' => 'receipts', 'rc_edit' => 'rc_edit', 'rc_file' => 'rc_file', 'bank' => 'bank', 'bank_edit' => 'bank_edit', 'soumu' => 'soumu');
    if (isset($free[$p])) ('sk_page_' . $free[$p])($id);
    elseif (isset($need[$p])) { $book = sk_book($b); if (!$book) sk_404('帳簿が見つかりません'); else ('sk_page_' . $need[$p])($book, $id); }
    else sk_404();
    exit;
}

function sk_page_login(): void
{
    $err = '';
    if (sk_post()) {
        if (!sk_gate('login_fail.json')) { http_response_code(429); $err = '合言葉の間違いが続いたため、しばらく止めています。10分ほどたってから入ってください。'; }
        elseif (is_string($_POST['pass'] ?? null) && (string)SK_PASS !== '' && hash_equals((string)SK_PASS, $_POST['pass'])) { sk_gate_ok('login_fail.json'); session_regenerate_id(true); $_SESSION = array('sk_in' => sk_fp()); sk_go(sk_u()); return; }
        else { $err = SK_PASS === '' ? '合言葉（SK_PASS）が設定されていません。kseijishikin_config.php に書いてください。' : '合言葉が違います。'; usleep(400000); }
    }
    sk_head('ログイン｜' . SK_NAME); sk_top('login');
    echo '<div class="card" style="max-width:440px;margin:30px auto"><h1>ログイン</h1>' . sk_msgs('', $err) . '<form method="post" action="' . h(sk_u('login')) . '"><label class="f" for="pass">合言葉</label><input type="password" id="pass" name="pass" autocomplete="current-password"><p style="margin-top:12px"><button class="btn">入る</button></p></form></div>';
    sk_foot();
}
function sk_lv_cells(array $c): string { return ($c['fix'] ? sk_tag('fix', '直す ' . $c['fix']) : '') . ' ' . ($c['chk'] ? sk_tag('chk', '確かめる ' . $c['chk']) : '') . (!$c['fix'] && !$c['chk'] ? sk_tag('ok', '見つかりません') : ''); }
function sk_page_home(): void
{
    sk_head(SK_NAME); sk_top('');
    echo '<div class="card">' . sk_h1('帳簿の一覧', sk_a('帳簿を足す', 'book_edit', array(), 'btn sm')) . sk_msgs(sk_flash(), '') . '<p class="mut">団体と年ごとに帳簿を作り、収入と支出を入れる（CSV で取り込む）と、収支報告書を出す前の点検ができます。</p>';
    $rows = array();
    foreach (sk_books() as $bk) { $t = sk_totals($bk, sk_ins((int)$bk['id']), sk_exs((int)$bk['id'])); $rows[] = array('<a href="' . h(sk_u('book', array('b' => $bk['id']))) . '"><b>' . h($bk['org_name']) . '</b></a>', h($bk['year']) . '年', h(sk_org_kinds()[$bk['org_kind']][0] ?? ''), h(sk_yen($t['in_year'])), h(sk_yen($t['ex_total'])), h(sk_yen($t['carry_out'])), '<a href="' . h(sk_u('check', array('b' => $bk['id']))) . '" style="text-decoration:none">' . sk_lv_cells(sk_count_lv(sk_findings($bk))) . '</a>'); }
    echo sk_table(array('団体', '年', '種類', '本年の収入', '支出', '翌年への繰越し', '点検'), $rows, 'まだ帳簿がありません。「帳簿を足す」から始めます。', array(3, 4, 5)) . '</div>';
    sk_foot();
}
function sk_page_book_edit(int $id): void
{
    $bk = sk_book($id); $spec = sk_spec('book'); $v = $bk ?: array('year' => date('Y', strtotime('-3 months')), 'carry_in' => '0'); $err = '';
    if ($id && !$bk) { sk_404('帳簿が見つかりません'); return; }
    if (sk_post() && isset($_POST['del']) && $bk) {
        sk_db()->beginTransaction(); foreach (sk_rcs($id) as $r) sk_rc_unlink($r); foreach (array('incomes', 'expenses', 'parties', 'assets', 'receipts', 'bank_lines') as $t) sk_exec('DELETE FROM ' . $t . ' WHERE book_id = ?', array($id)); sk_exec('DELETE FROM books WHERE id = ?', array($id)); sk_db()->commit();
        sk_flash('「' . $bk['org_name'] . '」' . $bk['year'] . '年分の帳簿を消しました。'); sk_go(sk_u()); return;
    }
    if (sk_post()) {
        [$v, $err] = sk_read($spec, $_POST);
        if ($err === '' && sk_one('SELECT id FROM books WHERE org_name = ? AND year = ? AND id <> ?', array($v['org_name'], $v['year'], $id))) $err = '同じ団体・同じ年の帳簿が、もうあります。';
        if ($err === '') { if ($bk) sk_update('books', $id, $v); else $id = sk_insert('books', $v); sk_go(sk_u('book', array('b' => $id))); return; }
    }
    sk_head(($bk ? '帳簿を直す' : '帳簿を足す') . '｜' . SK_NAME); sk_top('x', $bk);
    echo '<div class="card"><h1>' . ($bk ? '帳簿を直す' : '帳簿を足す') . '</h1>' . sk_msgs('', $err) . '<form method="post">' . sk_csrf() . sk_fields($spec, $v) . '<p style="margin-top:14px"><button class="btn" name="save" value="1">保存する</button></p></form>'
       . ($bk ? '<form method="post" onsubmit="return confirm(\'この帳簿と、入っている収入・支出・パーティーを全部消します。元に戻せません。よろしいですか？\')">' . sk_csrf() . '<button class="btn gray sm" name="del" value="1">この帳簿を消す</button></form>' : '') . '</div>';
    sk_foot();
}
function sk_page_book(array $bk): void
{
    $b = (int)$bk['id']; $ins = sk_ins($b); $exs = sk_exs($b); $t = sk_totals($bk, $ins, $exs); $c = sk_count_lv(sk_findings($bk)); $L = sk_limits((string)$bk['org_kind']);
    sk_head($bk['org_name'] . ' ' . $bk['year'] . '年分｜' . SK_NAME); sk_top('book', $bk);
    echo '<div class="card">' . sk_h1($bk['org_name'] . '　' . $bk['year'] . '年分', sk_a('帳簿を直す', 'book_edit', array('id' => $b)) . sk_a('収支報告書の様式で見る', 'report', array('b' => $b)) . sk_a('点検の結果を見る', 'check', array('b' => $b), 'btn sm')) . sk_msgs(sk_flash(), '')
       . '<div class="grid4"><a class="stat" href="' . h(sk_u('check', array('b' => $b))) . '"><b class="' . ($c['fix'] ? 'ng' : '') . '">' . $c['fix'] . '件</b><span>直す（記載もれ・計算の食い違い）</span></a><a class="stat" href="' . h(sk_u('check', array('b' => $b))) . '"><b class="' . ($c['chk'] ? 'wn' : '') . '">' . $c['chk'] . '件</b><span>確かめる（上限・受け方・二重の計上など）</span></a>'
       . '<a class="stat" href="' . h(sk_u('ins', array('b' => $b))) . '"><b>' . count($ins) . '行</b><span>収入</span></a><a class="stat" href="' . h(sk_u('exs', array('b' => $b))) . '"><b>' . count($exs) . '行</b><span>支出</span></a></div>'
       . '<p class="mut" style="margin-top:10px">この団体の決まり：明細を書く支出は、' . ($L['detail_all_but_jinken'] ? '人件費以外' : '経常経費（人件費・光熱水費・備品・消耗品費・事務所費）以外') . 'で1件' . number_format($L['detail_min']) . '円' . ($L['detail_over'] ? 'を超えるもの' : '以上のもの') . '。領収書等を徴するのは、' . ($L['receipt_all'] ? 'すべての支出' : '1件5万円以上の支出') . '。</p></div>';
    $ri = array(); foreach (sk_in_kinds() as $k => $d) $ri[] = array(h($d[0]), h(sk_yen($t['in'][$k])));
    $ri[] = array('本年の収入の計', h(sk_yen($t['in_year']))); $ri[] = array('前年からの繰越額', h(sk_yen($t['carry_in']))); $ri[] = array('収入の総額', h(sk_yen($t['in_total'])));
    $re = array(); foreach (sk_ex_kinds() as $k => $d) $re[] = array(h(($d[1] ? '経常経費｜' : '政治活動費｜') . $d[0]), h(sk_yen($t['ex'][$k])));
    $re[] = array('支出の総額', h(sk_yen($t['ex_total']))); $re[] = array('翌年への繰越し（収入の総額 − 支出の総額）', h(sk_yen($t['carry_out'])));
    $n = count(sk_in_kinds()); $m = count(sk_ex_kinds());
    echo '<div class="grid2"><div class="card"><h2>収入</h2>' . sk_table(array('項目', '金額'), $ri, '', array(1), array($n, $n + 2)) . '</div><div class="card"><h2>支出と繰越し</h2>' . sk_table(array('項目', '金額'), $re, '', array(1), array($m, $m + 1)) . '</div></div>';
    sk_foot();
}
function sk_row_link(array $f, int $b): string
{
    $map = array('in' => array('in_edit', '収入の行'), 'ex' => array('ex_edit', '支出の行'), 'party' => array('party_edit', 'パーティー'));
    if ($f['side'] === 'book') return ' <a class="noprint" href="' . h(sk_u('book_edit', array('id' => $b))) . '">帳簿を開く</a>';
    $o = ''; foreach (array_slice($f['ids'], 0, 8) as $i => $id) $o .= ' <a class="noprint" href="' . h(sk_u($map[$f['side']][0], array('b' => $b, 'id' => $id, 'back' => 'check'))) . '">' . h($map[$f['side']][1] . (count($f['ids']) > 1 ? $i + 1 : '')) . 'を開く</a>';
    return $o . (count($f['ids']) > 8 ? ' <span class="mut noprint">ほか' . (count($f['ids']) - 8) . '行</span>' : '');
}
function sk_page_check(array $bk): void
{
    $b = (int)$bk['id']; $F = sk_findings($bk); $c = sk_count_lv($F); $R = sk_rule_list(); $g = array(); foreach ($F as $f) $g[$f['code']][] = $f;
    sk_head('点検｜' . $bk['org_name'] . ' ' . $bk['year'] . '年分｜' . SK_NAME); sk_top('check', $bk);
    echo '<div class="card"><div class="printhead"><b>' . h($bk['org_name']) . '　' . h($bk['year']) . '年分　点検の結果</b>（' . h(date('Y年n月j日')) . ' 出力・' . SK_NAME . '）</div>'
       . sk_h1('点検の結果', '<button class="btn ghost sm" onclick="window.print()">印刷する</button>' . sk_a('CSV', 'csv', array('b' => $b, 't' => 'findings')))
       . '<p>' . sk_lv_cells($c) . '　<span class="mut">収入 ' . count(sk_ins($b)) . '行・支出 ' . count(sk_exs($b)) . '行を見ました。</span></p>'
       . '<p class="mut">「直す」は、報告書に書くことが足りない・計算が合わないもの。「確かめる」は、上限や受け方の決まりにかかるかどうかを、人が確かめるものです。</p>';
    if (!$F) echo '<div class="ok-msg">この台帳で確かめられる範囲では、見つかりませんでした。下の「この台帳で確かめられないこと」も見てください。</div>';
    foreach ($g as $code => $fs) {
        echo '<div class="find" data-code="' . h($code) . '"><h3>' . sk_tag($R[$code][1], sk_lv_names()[$R[$code][1]]) . ' ' . h($R[$code][0]) . '（' . count($fs) . '件）</h3><div class="src">' . h($R[$code][2]) . '</div><ul>';
        foreach ($fs as $f) echo '<li>' . ($f['who'] !== '' ? '<b>' . h($f['who']) . '</b>　' : '') . h($f['text']) . sk_row_link($f, $b) . '</li>';
        echo '</ul></div>';
    }
    echo '</div><div class="card"><h2>この台帳で確かめられないこと</h2><ul>'; foreach (sk_not_checked() as $x) echo '<li>' . h($x) . '</li>'; echo '</ul></div>';
    sk_foot();
}
/** 点検にかかっている行の id => [区分...]。 */
function sk_marks(array $F, string $side): array { $m = array(); foreach ($F as $f) if ($f['side'] === $side) foreach ($f['ids'] as $id) $m[$id][$f['lv']] = 1; return $m; }
function sk_mark_cell(array $m, int $id): string { return isset($m[$id]['fix']) ? sk_tag('fix', '直す') : (isset($m[$id]['chk']) ? sk_tag('chk', '確かめる') : ''); }
function sk_filter_bar(string $p, int $b, array $kinds, string $cur): string
{
    $o = '<form class="bar noprint" method="get" style="margin:6px 0"><input type="hidden" name="p" value="' . h($p) . '"><input type="hidden" name="b" value="' . $b . '"><select name="k" onchange="this.form.submit()"><option value="">すべての項目</option>';
    foreach ($kinds as $k => $d) $o .= '<option value="' . h($k) . '"' . ($k === $cur ? ' selected' : '') . '>' . h($d[0]) . '</option>';
    return $o . '</select><noscript><button class="btn gray sm">絞る</button></noscript></form>';
}
function sk_page_ins(array $bk): void
{
    $b = (int)$bk['id']; $k = is_string($_GET['k'] ?? '') ? (string)($_GET['k'] ?? '') : ''; $ik = sk_in_kinds(); $pt = array(); foreach (sk_parties($b) as $p) $pt[(int)$p['id']] = $p['name'];
    $m = sk_marks(sk_findings($bk), 'in'); $rows = array(); $sum = 0;
    foreach (sk_ins($b) as $r) { if ($k !== '' && $r['kind'] !== $k) continue; $sum += (int)$r['amount']; $rows[] = array('<span style="white-space:nowrap">' . h($r['date']) . '</span>', h($ik[$r['kind']][0] ?? '') . ($r['party_id'] ? '<br><span class="mut">' . h($pt[(int)$r['party_id']] ?? '') . '</span>' : ''), h($r['name']) . ($r['address'] !== '' ? '<br><span class="mut">' . h($r['address']) . '</span>' : ''), h($r['job']), h($r['summary']), h(sk_yen((int)$r['amount'])), sk_mark_cell($m, (int)$r['id']), sk_a('開く', 'in_edit', array('b' => $b, 'id' => $r['id']))); }
    sk_head('収入｜' . $bk['org_name'] . '｜' . SK_NAME); sk_top('ins', $bk);
    echo '<div class="card">' . sk_h1('収入', sk_a('収入を足す', 'in_edit', array('b' => $b), 'btn sm') . sk_a('CSV', 'csv', array('b' => $b, 't' => 'ins'))) . sk_msgs(sk_flash(), '') . sk_filter_bar('ins', $b, $ik, $k)
       . sk_table(array('年月日', '項目', '名前・住所', '職業／代表者', '摘要', '金額', '点検', ''), $rows, 'まだ収入がありません。「収入を足す」か「取り込み」から入れます。', array(5)) . ($rows ? '<p class="mut" style="margin-top:8px">' . count($rows) . '行・計 ' . h(sk_yen($sum)) . '</p>' : '') . '</div>';
    sk_foot();
}
function sk_page_exs(array $bk): void
{
    $b = (int)$bk['id']; $k = is_string($_GET['k'] ?? '') ? (string)($_GET['k'] ?? '') : ''; $ek = sk_ex_kinds(); $rc = sk_receipts(); $m = sk_marks(sk_findings($bk), 'ex'); $rows = array(); $sum = 0;
    foreach (sk_exs($b) as $r) { if ($k !== '' && $r['kind'] !== $k) continue; $sum += (int)$r['amount']; $rows[] = array('<span style="white-space:nowrap">' . h($r['date']) . '</span>', h($ek[$r['kind']][0] ?? ''), h($r['payee']) . ($r['payee_address'] !== '' ? '<br><span class="mut">' . h($r['payee_address']) . '</span>' : ''), h($r['purpose']), h($rc[$r['receipt']] ?? '未確認') . (sk_needs_detail($r, (string)$bk['org_kind']) ? '<br><span class="mut">明細を書く支出</span>' : ''), h(sk_yen((int)$r['amount'])), sk_mark_cell($m, (int)$r['id']), sk_a('開く', 'ex_edit', array('b' => $b, 'id' => $r['id']))); }
    sk_head('支出｜' . $bk['org_name'] . '｜' . SK_NAME); sk_top('exs', $bk);
    echo '<div class="card">' . sk_h1('支出', sk_a('支出を足す', 'ex_edit', array('b' => $b), 'btn sm') . sk_a('CSV', 'csv', array('b' => $b, 't' => 'exs'))) . sk_msgs(sk_flash(), '') . sk_filter_bar('exs', $b, $ek, $k)
       . sk_table(array('年月日', '項目', '支出を受けた者・住所', '目的', '領収書等', '金額', '点検', ''), $rows, 'まだ支出がありません。「支出を足す」か「取り込み」から入れます。', array(5)) . ($rows ? '<p class="mut" style="margin-top:8px">' . count($rows) . '行・計 ' . h(sk_yen($sum)) . '</p>' : '') . '</div>';
    sk_foot();
}
/** 収入・支出・パーティーの1行を足す・直す・消す共通の形。 */
function sk_row_form(array $bk, int $id, string $table, string $specName, string $title, string $list, ?callable $check): void
{
    $b = (int)$bk['id']; $row = sk_row($table, $id, $b); $spec = sk_spec($specName, $b); $v = $row ?: array(); $err = '';
    if ($id && !$row) { sk_404('行が見つかりません'); return; }
    $back = ($_GET['back'] ?? '') === 'check' ? 'check' : $list;
    if (sk_post() && isset($_POST['del']) && $row) {
        if ($table === 'parties' && sk_one('SELECT id FROM incomes WHERE book_id = ? AND party_id = ?', array($b, $id))) $err = 'このパーティーの対価の行が収入に入っています。先に、その行を直すか消してください。';
        else { if ($table === 'expenses') sk_exec('UPDATE receipts SET expense_id = 0 WHERE book_id = ? AND expense_id = ?', array($b, $id)); if ($table === 'expenses' || $table === 'incomes') sk_exec("UPDATE bank_lines SET side = '', row_id = 0 WHERE book_id = ? AND side = ? AND row_id = ?", array($b, $table === 'expenses' ? 'ex' : 'in', $id)); sk_exec('DELETE FROM ' . $table . ' WHERE id = ? AND book_id = ?', array($id, $b)); sk_flash('消しました。'); sk_go(sk_u($back, array('b' => $b))); return; }
    } elseif (sk_post()) {
        [$v, $err] = sk_read($spec, $_POST);
        if ($err === '' && $check) $err = $check($v, $bk);
        if ($err === '') { if ($row) sk_update($table, $id, $v); else sk_insert($table, $v + array('book_id' => $b)); sk_flash('保存しました。'); sk_go(sk_u($back, array('b' => $b))); return; }
    }
    sk_head($title . '｜' . SK_NAME); sk_top($list, $bk);
    echo '<div class="card"><h1>' . h($title . ($row ? 'を直す' : 'を足す')) . '</h1>' . sk_msgs(sk_flash(), $err) . '<form method="post">' . sk_csrf() . sk_fields($spec, $v) . '<p style="margin-top:14px" class="bar"><button class="btn" name="save" value="1">保存する</button>' . sk_a('やめる', $back, array('b' => $b), 'btn gray sm') . '</p></form>'
       . ($row ? '<form method="post" onsubmit="return confirm(\'消します。元に戻せません。よろしいですか？\')">' . sk_csrf() . '<button class="btn gray sm" name="del" value="1">この行を消す</button></form>' : '') . '</div>';
    sk_foot();
}
function sk_page_in_edit(array $bk, int $id): void { sk_row_form($bk, $id, 'incomes', 'income', '収入', 'ins', 'sk_check_income'); }
function sk_page_ex_edit(array $bk, int $id): void { sk_row_form($bk, $id, 'expenses', 'expense', '支出', 'exs', fn($v, $bk) => $v['amount'] <= 0 ? '金額は1円以上で入れてください。' : ''); }
function sk_page_party_edit(array $bk, int $id): void { sk_row_form($bk, $id, 'parties', 'party', 'パーティー', 'parties', fn($v, $bk) => sk_one('SELECT id FROM parties WHERE book_id = ? AND name = ? AND id <> ?', array($bk['id'], $v['name'], (int)($_GET['id'] ?? 0))) ? '同じ名称のパーティーが、もうあります。' : ''); }
function sk_page_parties(array $bk): void
{
    $b = (int)$bk['id']; $L = sk_limits((string)$bk['org_kind']); $rows = array();
    foreach (sk_parties($b) as $p) { $s = sk_one("SELECT COALESCE(SUM(amount),0) s, COUNT(*) c, COUNT(DISTINCT name) n FROM incomes WHERE book_id = ? AND party_id = ?", array($b, $p['id'])); $new = $p['held_on'] >= $L['party_new_from'];
        $rows[] = array('<b>' . h($p['name']) . '</b>', h($p['held_on'] ?: '未確認'), h($p['place'] ?: '未確認'), h(sk_yen((int)$s['s'])) . ((int)$s['s'] >= $L['party_special'] ? '<br>' . sk_tag('gray', '特定パーティー') : ''), (int)$s['c'] . '行', $p['held_on'] === '' ? '未確認' : ($new ? '5万円超' : '20万円超'), sk_a('開く', 'party_edit', array('b' => $b, 'id' => $p['id']))); }
    sk_head('パーティー｜' . $bk['org_name'] . '｜' . SK_NAME); sk_top('parties', $bk);
    echo '<div class="card">' . sk_h1('政治資金パーティー', sk_a('パーティーを足す', 'party_edit', array('b' => $b), 'btn sm')) . sk_msgs(sk_flash(), '') . '<p class="mut">対価の収入は、「収入」で項目を「政治資金パーティーの対価」にして、ここのパーティーを選んで入れます。</p>'
       . sk_table(array('名称', '開催日', '開催場所', '対価の収入', '行', '氏名などを書く基準', ''), $rows, 'まだパーティーがありません。', array(3)) . '</div>';
    sk_foot();
}
function sk_page_rules(): void
{
    sk_head('決まりと出どころ｜' . SK_NAME); sk_top('x');
    echo '<div class="card"><h1>決まりと出どころ</h1><p class="mut">点検に使っている決まりです。条文は、e-Gov 法令検索の政治資金規正法（2026年1月1日施行の版と、2027年1月1日施行の版）で確かめました。法令は改正されるので、出す前に今の条文と、選挙管理委員会・総務省の手引きで確かめてください。</p>';
    $rows = array(); foreach (sk_sources() as $s) $rows[] = array('<b>' . h($s[0]) . '</b>', h($s[1]), h($s[2])); echo sk_table(array('決まり', '中身', '出どころ'), $rows, '') . '</div>';
    echo '<div class="card"><h2>点検の一覧</h2>'; $rows = array(); foreach (sk_rule_list() as $code => $r) $rows[] = array(h($code), sk_tag($r[1], sk_lv_names()[$r[1]]), h($r[0]), h($r[2])); echo sk_table(array('記号', '区分', '見ること', '出どころ'), $rows, '') . '</div>';
    echo '<div class="card"><h2>この台帳で確かめられないこと</h2><ul>'; foreach (sk_not_checked() as $x) echo '<li>' . h($x) . '</li>'; echo '</ul></div>';
    echo '<div class="card"><h2>確かめる先</h2>'; $rows = array(); foreach (sk_contacts() as $c) $rows[] = array('<b>' . h($c[0]) . '</b>', h($c[1])); echo sk_table(array('先', '確かめること'), $rows, '') . '</div>';
    sk_foot();
}

/* ================= CSV ================= */
/* ================= 収支報告書の様式 ================= */
function sk_page_cover(array $bk): void
{
    $b = (int)$bk['id']; $spec = sk_spec('cover'); $v = $bk; $err = '';
    if (sk_post()) { [$v, $err] = sk_read($spec, $_POST); if ($err === '') { sk_update('books', $b, $v); sk_flash('表紙の事項を保存しました。'); sk_go(sk_u('report', array('b' => $b))); return; } }
    sk_head('表紙の事項｜' . $bk['org_name'] . '｜' . SK_NAME); sk_top('report', $bk);
    echo '<div class="card"><h1>表紙の事項（様式 その1）</h1>' . sk_msgs('', $err) . '<p class="mut">収支報告書の1枚目に書くことです。団体の名前・年・団体の種類は「帳簿を直す」で直します。ここの「政治団体の区分」は様式の印（レ）のためのもので、点検の決まりは「団体の種類」で決まります。</p><form method="post">' . sk_csrf() . sk_fields($spec, $v)
       . '<p style="margin-top:14px" class="bar"><button class="btn" name="save" value="1">保存する</button>' . sk_a('やめる', 'report', array('b' => $b), 'btn gray sm') . '</p></form></div>';
    sk_foot();
}
function sk_page_assets(array $bk): void
{
    $b = (int)$bk['id']; $K = sk_asset_kinds(); $rows = array();
    foreach (sk_assets($b) as $a) $rows[] = array(h(($K[$a['kind']][0] ?? '') . '　' . ($K[$a['kind']][1] ?? '')), h($a['summary']), h(sk_yen((int)$a['amount'])), h($a['date']), h($a['note']), sk_a('開く', 'asset_edit', array('b' => $b, 'id' => $a['id'])));
    sk_head('資産等｜' . $bk['org_name'] . '｜' . SK_NAME); sk_top('assets', $bk);
    echo '<div class="card">' . sk_h1('資産等（12月31日現在）', sk_a('資産等を足す', 'asset_edit', array('b' => $b), 'btn sm')) . sk_msgs(sk_flash(), '') . '<p class="mut">収支報告書の「資産等の状況」に書くものです。土地・建物・100万円を超える動産・定期預金・有価証券・100万円を超える貸付金や借入金などを、1件ずつ入れます。普通預金と当座預金は、ここには入れません。</p>'
       . sk_table(array('項目', '摘要', '金額', '年月日', '備考', ''), $rows, 'まだ資産等が入っていません。入れていない項目は、収支報告書に「無」と出ます。', array(2)) . '</div>';
    sk_foot();
}
function sk_page_asset_edit(array $bk, int $id): void { sk_row_form($bk, $id, 'assets', 'asset', '資産等', 'assets', null); }
function sk_report_of(array $bk): array { $b = (int)$bk['id']; return sk_report($bk, sk_ins($b), sk_exs($b), sk_parties($b), sk_assets($b)); }
/** 様式の1枚。$rows は、その頁に出す行。 */
function sk_sheet_html(array $s, array $rows, int $page, int $pages, ?int $sub, bool $last, bool $join = false): string
{
    $col = $s['num'][0] ?? -1; $n = count($s['head']);
    $cell = fn($c, int $i) => '<td' . (in_array($i, $s['num'], true) ? ' class="n"' : '') . '>' . (is_int($c) ? number_format($c) : h($c)) . '</td>';
    $cell = fn($c, int $i) => is_string($c) && preg_match('/^(令和|平成)(元|\d+)年\d+月\d+日$/u', $c) ? '<td class="d">' . h($c) . '</td>' : $cell($c, $i);
    $o = '<section class="sheet' . ($join ? ' join' : '') . '"><p class="sno">第14号様式（第8条関係）　（' . h($s['no']) . '）' . ($pages > 1 ? '　' . $page . '／' . $pages : '') . '</p><h2>' . h($s['title']) . '</h2>' . ($s['group'] !== '' ? '<p class="sgrp">' . h($s['group']) . '</p>' : '')
       . '<div class="scroll-x"><table><tr>'; foreach ($s['head'] as $i => $x) $o .= '<th' . (in_array($i, $s['num'], true) ? ' class="n"' : '') . '>' . h($x) . '</th>'; $o .= '</tr>';
    foreach ($rows as $r) { $o .= '<tr>'; foreach (array_values($r) as $i => $c) $o .= $cell($c, $i); $o .= '</tr>'; }
    if (!$rows && $s['foot']) $o .= '<tr><td colspan="' . $n . '">該当なし</td></tr>';
    $line = function (string $label, int $amt) use ($n, $col): string { $x = '<tr class="sum">'; for ($i = 0; $i < $n; $i++) $x .= $i === 0 ? '<td>' . h($label) . '</td>' : ($i === $col ? '<td class="n">' . number_format($amt) . '</td>' : '<td></td>'); return $x . '</tr>'; };
    if ($sub !== null) $o .= $line('この頁の小計', $sub);
    if ($last) foreach ($s['foot'] as $f) $o .= $line((string)$f[0], (int)$f[1]);
    return $o . '</table></div>' . ($s['note'] !== '' ? '<p class="mut noprint">' . h($s['note']) . '</p>' : '') . '</section>';
}
function sk_page_report(array $bk): void
{
    $b = (int)$bk['id']; $R = sk_report_of($bk); $c = $R['cover']; $fix = sk_count_lv(sk_findings($bk))['fix']; $per = 20;
    $box = fn(bool $on, string $l) => '<span class="bx">' . ($on ? '☑' : '□') . ' ' . h($l) . '</span>';
    $span = fn(string $a, string $z) => $a !== '' || $z !== '' ? h(($a !== '' ? sk_wareki($a) : '　　') . 'から　' . ($z !== '' ? sk_wareki($z) : '　　') . 'まで') : '（通年のときは書きません）';
    sk_head('収支報告書｜' . $bk['org_name'] . ' ' . $bk['year'] . '年分｜' . SK_NAME); sk_top('report', $bk);
    echo '<div class="card noprint">' . sk_h1('収支報告書の様式（第14号様式）', sk_a('表紙の事項を直す', 'cover', array('b' => $b)) . sk_a('CSV', 'csv', array('b' => $b, 't' => 'report')) . sk_a('作成ソフト用の XML', 'soumu', array('b' => $b)) . '<button class="btn sm" type="button" onclick="window.print()">印刷する</button>') . sk_msgs(sk_flash(), '')
       . '<p>帳簿の中身を、政治資金規正法施行規則の別記第14号様式（その1〜その20）の順に並べたものです。様式と記載要領は、2026年1月1日に施行された版で確かめました。<b>この画面は下書きです。</b>総務省の収支報告書作成ソフトに取り込める形（XML）は、右上の「作成ソフト用の XML」から出せます。提出の方法（オンラインでの提出など）と、この印刷をそのまま出せるかは、提出先（総務省か都道府県の選挙管理委員会）に確かめてください。</p>';
    if ($fix) echo '<div class="err">点検の「直す」が ' . $fix . ' 件残っています。先に ' . '<a href="' . h(sk_u('check', array('b' => $b))) . '">点検の結果</a>を見て直してください。</div>';
    if ($R['warn']) { echo '<h2>出す前に埋めること</h2><ul class="warnlist">'; foreach ($R['warn'] as $x) echo '<li>' . h($x) . '</li>'; echo '</ul>'; }
    echo '<h2>この出力に入らないもの</h2><ul>'; foreach ($R['skipped'] as $x) echo '<li>' . h($x) . '</li>'; echo '</ul><p class="mut">金額は、帳簿の1行を1件として見ています。数回に分けて払った1件は、帳簿で1行にまとめてください。</p></div>';
    // その1
    $tanto = array_slice(array_values(array_filter(array_map('trim', explode("\n", $c['tanto'])), 'strlen')), 0, 3);
    echo '<section class="sheet"><p class="sno">第14号様式（第8条関係）　（その1）</p><h2 class="big">収 支 報 告 書</h2><p class="sgrp">' . h($R['year']) . '分</p><div class="scroll-x"><table class="kv">'
       . '<tr><th>（ふりがな）<br>1 政治団体の名称</th><td>' . ($c['kana'] !== '' ? '<small>' . h($c['kana']) . '</small><br>' : '') . h($R['name']) . '</td></tr><tr><th>2 主たる事務所の所在地</th><td>' . h($c['office']) . '</td></tr><tr><th>3 代表者の氏名</th><td>' . h($c['rep']) . '</td></tr><tr><th>4 会計責任者の氏名</th><td>' . h($c['kaikei']) . '</td></tr>'
       . '<tr><th>事務担当者の氏名（電話）</th><td>' . implode('<br>', array_map('h', $tanto)) . '</td></tr><tr><th>政治団体の区分</th><td>'; foreach (sk_cover_kubun() as $k => $l) echo $box($c['c_kubun'] === $k, $l); echo '</td></tr><tr><th>活動区域の区分</th><td>'; foreach (sk_cover_area() as $k => $l) echo $box($c['c_area'] === $k, $l);
    echo '</td></tr><tr><th>資金管理団体の指定の有無</th><td>' . $box($c['c_kanri'] === 'ari', '有') . $box($c['c_kanri'] === 'nashi', '無') . '<br>公職の種類：' . h($c['c_kanri_shoku']) . '<br>資金管理団体の届出をした者の氏名：' . h($c['c_kanri_name']) . '</td></tr><tr><th>資金管理団体の指定の期間</th><td>' . $span($c['c_kanri_from'], $c['c_kanri_to']) . '</td></tr><tr><th>国会議員関係政治団体の区分</th><td>';
    foreach (sk_cover_kokkai() as $k => $l) echo $box($c['c_kokkai'] === $k, $l); echo '<br>公職の候補者の氏名等：' . h($c['c_kokkai_name']) . '<br>公職の種類等：' . h($c['c_kokkai_shoku']) . '</td></tr><tr><th>国会議員関係政治団体に関する特例の適用期間</th><td>' . $span($c['c_kokkai_from'], $c['c_kokkai_to']) . '</td></tr></table></div></section>';
    // その2〜その18
    foreach ($R['sheets'] as $si => $s) {
        $join = $s['no'] === 'その2' && ($R['sheets'][$si + 1]['no'] ?? '') === 'その2';
        $paged = (bool)$s['foot']; $chunks = $paged && count($s['rows']) > $per ? array_chunk($s['rows'], $per) : array($s['rows']); $col = $s['num'][0] ?? 1;
        foreach ($chunks as $i => $rows) echo sk_sheet_html($s, $rows, $i + 1, count($chunks), $paged && $rows ? (int)array_sum(array_map(fn($r) => is_int($r[$col]) ? $r[$col] : 0, $rows)) : null, $i === count($chunks) - 1, $join);
    }
    // その20
    echo '<section class="sheet"><p class="sno">第14号様式（第8条関係）　（その20）</p><h2 class="big">宣 誓 書</h2><p>添付書類（別添のとおり）</p><ol><li>領収書等の写し</li><li>監査意見書（政党及び政治資金団体に限る。）</li><li>政治資金監査報告書（国会議員関係政治団体に限る。）</li><li>確認書（国会議員関係政治団体に限る。）</li></ol>'
       . '<p style="margin-top:18px">この報告書は、政治資金規正法に従つて作成したものであつて、真実に相違ありません。</p><p style="margin-top:18px">令和　　年　　月　　日</p><p style="margin-top:14px">政治団体の名称　　' . h($R['name']) . '</p><p>会計責任者の氏名　' . h($c['kaikei']) . '</p></section>';
    sk_foot();
}
/* ================= 領収書（AI で読んで、支出と突き合わせる） ================= */
function sk_rc_dir(int $b): string { $d = sk_dir() . '/receipts/' . $b; if (!is_dir($d)) mkdir($d, 0700, true); return $d; }
function sk_rc_path(array $r): string { return sk_dir() . '/receipts/' . (int)$r['book_id'] . '/' . basename((string)$r['file']); }
function sk_rc_unlink(array $r): void { if ((string)$r['file'] !== '') @unlink(sk_rc_path($r)); }
/** 画像のファイルを1枚しまう。戻り値は [id, エラー]。中身を見て、画像でなければ受け取らない。 */
function sk_rc_store(int $b, string $tmp, string $orig): array
{
    if (SK_DEMO && (int)sk_db()->query('SELECT COUNT(*) FROM receipts')->fetchColumn() >= 12) return array(0, 'デモでは、領収書は12枚までです。');
    $size = (int)@filesize($tmp); if ($size <= 0) return array(0, '空のファイルです。'); if ($size > SK_RC_MAX_BYTES) return array(0, '大きすぎます（1枚 8MB まで）。'); if (SK_DEMO && $size > 2 * 1024 * 1024) return array(0, 'デモでは、1枚 2MB までです。');
    $info = @getimagesize($tmp); $mime = is_array($info) ? (string)($info['mime'] ?? '') : '';
    if (!isset(SK_RC_TYPES[$mime])) return array(0, '画像（JPEG・PNG・WebP）ではありません。PDF は、画像にしてから入れてください。');
    $name = bin2hex(random_bytes(12)) . '.' . SK_RC_TYPES[$mime]; $sha = (string)hash_file('sha256', $tmp);
    if (!@copy($tmp, sk_rc_dir($b) . '/' . $name)) return array(0, '保存できませんでした（データの置き場に書けません）。');
    @chmod(sk_rc_dir($b) . '/' . $name, 0600);
    return array(sk_insert('receipts', array('book_id' => $b, 'file' => $name, 'mime' => $mime, 'sha' => $sha, 'size' => $size, 'orig' => mb_substr(basename($orig), 0, 120))), '');
}
/** AI に送る画像。大きいものは、GD があれば長い辺 1,600px に縮める（もとのファイルは変えない）。 */
function sk_rc_image_b64(string $path, string $mime): array
{
    $raw = (string)@file_get_contents($path); if ($raw === '') return array('', '');
    if (function_exists('imagecreatefromstring') && ($im = @imagecreatefromstring($raw))) {
        $w = imagesx($im); $h = imagesy($im); $k = (int)SK_AI_IMG_MAX / max($w, $h);
        if ($k < 1) { $n = imagescale($im, (int)round($w * $k), (int)round($h * $k)); if ($n) $im = $n; }
        if ($k < 1 || $mime === 'image/webp') { ob_start(); imagejpeg($im, null, (int)SK_AI_IMG_MAX < 1200 ? 68 : 85); $raw = (string)ob_get_clean(); $mime = 'image/jpeg'; }
    }
    return array(base64_encode($raw), $mime);
}
function sk_ai_on(): bool { return (string)SK_AI_BASE !== '' && function_exists('curl_init'); }
function sk_ai_left(): int { $n = (int)sk_db()->query("SELECT COUNT(*) FROM ai_log WHERE at >= '" . date('Y-m-d') . "'")->fetchColumn(); return max(0, (SK_DEMO ? 20 : (int)SK_AI_PER_DAY) - $n); }
/** 領収書1枚を AI で読んで、読み取りを保存する。帳簿の行は変えない。戻り値はエラー（無ければ空）。 */
function sk_rc_read(array $r): string
{
    if (!sk_ai_on()) return 'AI の送り先（SK_AI_BASE）が設定されていません。';
    if (sk_ai_left() <= 0) return '今日 AI で読める枚数を使い切りました。';
    [$b64, $mime] = sk_rc_image_b64(sk_rc_path($r), (string)$r['mime']); if ($b64 === '') return '画像のファイルが見つかりません。';
    $body = array('model' => SK_AI_MODEL, 'temperature' => 0, 'max_tokens' => 500, 'stream' => false, 'reasoning_effort' => 'none',
        'messages' => array(array('role' => 'user', 'content' => array(array('type' => 'text', 'text' => sk_rc_prompt()), array('type' => 'image_url', 'image_url' => array('url' => 'data:' . $mime . ';base64,' . $b64))))));
    $hd = array('Content-Type: application/json'); if ((string)SK_AI_KEY !== '') $hd[] = 'Authorization: Bearer ' . SK_AI_KEY;
    $ch = curl_init(rtrim((string)SK_AI_BASE, '/') . '/chat/completions'); $t0 = microtime(true);
    curl_setopt_array($ch, array(CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_HTTPHEADER => $hd, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 120));
    $res = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $cerr = curl_error($ch); curl_close($ch);
    $txt = ''; $err = '';
    if ($res === false) $err = 'AI につながりませんでした（' . $cerr . '）。';
    elseif ($code === 413) $err = '画像が大きすぎて、AI に送れませんでした。小さく撮り直すか、手で入れてください。';
    elseif ($code === 429) $err = 'AI が混んでいます。少し待って、もう一度押してください。';
    elseif ($code !== 200 || !is_array($j = json_decode((string)$res, true))) $err = 'AI がエラーを返しました（HTTP ' . $code . '）。';
    else { $txt = (string)($j['choices'][0]['message']['content'] ?? ''); if ($txt === '') $err = 'AI の答えが空でした。'; }
    $v = array(); if ($err === '') [$v, $err] = sk_rc_parse($txt);
    sk_exec('INSERT INTO ai_log (at, receipt_id, ok, ms) VALUES (?,?,?,?)', array(sk_now(), (int)$r['id'], $err === '' ? 1 : 0, (int)round((microtime(true) - $t0) * 1000)));
    sk_update('receipts', (int)$r['id'], $v + array('state' => $err === '' ? 'read' : 'failed', 'checked' => '', 'ai_raw' => mb_substr($txt, 0, 2000), 'ai_err' => $err, 'ai_at' => sk_now()));
    return $err;
}
function sk_rc_findings(array $bk): array { $b = (int)$bk['id']; return sk_rc_review($bk, sk_exs($b), sk_rcs($b)); }
function sk_rc_state(array $r): string { return (string)$r['checked'] === '1' ? sk_tag('ok', '確かめた') : ((string)$r['state'] === 'read' ? sk_tag('chk', 'AI が読んだ') : ((string)$r['state'] === 'failed' ? sk_tag('fix', '読めなかった') : sk_tag('gray', 'まだ読んでいない'))); }
function sk_page_rc_file(array $bk, int $id): void
{
    $r = sk_row('receipts', $id, (int)$bk['id']); $f = $r ? sk_rc_path($r) : '';
    if (!$r || !is_file($f) || !isset(SK_RC_TYPES[(string)$r['mime']])) { sk_404('画像が見つかりません'); return; }
    header('Content-Type: ' . $r['mime']); header('X-Content-Type-Options: nosniff'); header('Cache-Control: private, max-age=600'); header('Content-Length: ' . filesize($f)); header("Content-Security-Policy: default-src 'none'"); readfile($f);
}
function sk_page_receipts(array $bk): void
{
    $b = (int)$bk['id']; $err = ''; $msg = '';
    if (sk_post() && isset($_POST['up'])) {
        $fs = $_FILES['files'] ?? null; $n = 0; $errs = array(); $names = is_array($fs['tmp_name'] ?? null) ? $fs['tmp_name'] : array();
        if (count($names) > 30) $errs[] = '1回に30枚までです。'; else foreach ($names as $i => $tmp) { if (!is_string($tmp) || $tmp === '' || !is_uploaded_file($tmp)) { if (($fs['error'][$i] ?? 4) !== 4) $errs[] = (string)($fs['name'][$i] ?? '') . '：受け取れませんでした（大きすぎるか、途中で切れました）。'; continue; }
            [$rid, $e] = sk_rc_store($b, $tmp, (string)($fs['name'][$i] ?? '')); if ($e !== '') $errs[] = (string)($fs['name'][$i] ?? '') . '：' . $e; else $n++; }
        if ($n) sk_flash($n . '枚を入れました。' . (sk_ai_on() ? '「AI で読む」を押すと、日付・金額・発行した者を読み取ります。' : ''));
        if (!$errs) { sk_go(sk_u('receipts', array('b' => $b))); return; } $err = implode("\n", $errs);
    } elseif (sk_post() && isset($_POST['read'])) {
        $todo = sk_all("SELECT * FROM receipts WHERE book_id = ? AND state = 'new' ORDER BY id LIMIT 5", array($b)); $ok = 0; $ng = array();
        foreach ($todo as $r) { $e = sk_rc_read($r); if ($e === '') $ok++; else { $ng[] = $e; if (str_contains($e, '使い切り') || str_contains($e, '混んで') || str_contains($e, 'つながりません') || str_contains($e, '設定されていません')) break; } }
        $left = (int)sk_one("SELECT COUNT(*) c FROM receipts WHERE book_id = ? AND state = 'new'", array($b))['c'];
        sk_flash($ok . '枚を読みました。' . ($left ? 'まだ ' . $left . ' 枚あります。もう一度押してください。' : '') . ($ng ? '（' . implode(' ', array_unique($ng)) . '）' : '')); sk_go(sk_u('receipts', array('b' => $b))); return;
    }
    $rcs = sk_rcs($b); $E = array(); foreach (sk_exs($b) as $e) $E[(int)$e['id']] = $e; $F = sk_rc_review($bk, array_values($E), $rcs); $c = sk_count_lv($F); $R = sk_rc_rules(); $new = count(array_filter($rcs, fn($r) => (string)$r['state'] === 'new'));
    sk_head('領収書｜' . $bk['org_name'] . '｜' . SK_NAME); sk_top('receipts', $bk);
    echo '<div class="card"><h1>領収書の読み取りと突き合わせ</h1>' . sk_msgs(sk_flash(), $err)
       . '<p class="mut">領収書・レシート・振込明細書の写真を入れると、AI が日付・金額・発行した者を読み取り、帳簿の支出と比べます。AI の読み取りは、人が画像と見比べて確かめます。帳簿の行は、AI では書き換えません。' . (sk_ai_on() ? '画像は、設定した AI の送り先に送られます。' : '<b>AI の送り先が設定されていないので、読み取りは手で入れます。</b>') . '</p>'
       . '<form method="post" enctype="multipart/form-data" class="bar">' . sk_csrf() . '<input type="file" name="files[]" accept="image/jpeg,image/png,image/webp" multiple aria-label="領収書の画像" style="max-width:100%"><button class="btn sm" name="up" value="1">画像を入れる</button></form>'
       . ($new && sk_ai_on() ? '<form method="post" style="margin-top:10px" class="bar">' . sk_csrf() . '<button class="btn" name="read" value="1">まだ読んでいない ' . $new . ' 枚を AI で読む</button><span class="mut">1回に5枚ずつ読みます（今日はあと ' . sk_ai_left() . ' 枚）。</span></form>' : '') . '</div>';
    echo '<div class="card"><h2>突き合わせの結果　' . sk_lv_cells($c) . '</h2>';
    if (!$rcs) echo '<p class="mut">まだ領収書が入っていません。</p>'; elseif (!$F) echo '<p class="ok-msg">食い違いは見つかりませんでした（入れた領収書の範囲で）。</p>';
    foreach ($F as $f) { $links = array(); foreach ($f['rc'] as $rid) $links[] = '<a href="' . h(sk_u('rc_edit', array('b' => $b, 'id' => $rid))) . '">領収書を開く</a>'; if ($f['code'] !== 'R04' && $f['code'] !== 'R09') foreach ($f['ex'] as $eid) $links[] = '<a href="' . h(sk_u('ex_edit', array('b' => $b, 'id' => $eid))) . '">支出の行を開く</a>';
        if ($f['code'] === 'R09') $links[] = '<a href="' . h(sk_u('exs', array('b' => $b))) . '">支出を開く</a>';
        echo '<div class="find" data-code="' . h($f['code']) . '">' . sk_tag($f['lv'], sk_lv_names()[$f['lv']]) . ' <b>' . h($R[$f['code']][0]) . '</b><ul><li>' . ($f['who'] !== '' ? '<b>' . h($f['who']) . '</b>　' : '') . h($f['text']) . ' ' . implode(' ', $links) . '</li></ul></div>'; }
    echo '</div>';
    $rows = array();
    foreach ($rcs as $r) { $e = $E[(int)$r['expense_id']] ?? null;
        $rows[] = array('<a href="' . h(sk_u('rc_edit', array('b' => $b, 'id' => $r['id']))) . '"><img class="rcth" loading="lazy" src="' . h(sk_u('rc_file', array('b' => $b, 'id' => $r['id']))) . '" alt="領収書の画像"></a>', sk_rc_state($r), h($r['r_date']), (string)$r['r_amount'] !== '' ? h(sk_yen((int)$r['r_amount'])) : '', h($r['r_payee']),
            $e ? h($e['date'] . ' ' . $e['payee'] . ' ' . sk_yen((int)$e['amount'])) : '<span class="mut">未定</span>', sk_a('開く', 'rc_edit', array('b' => $b, 'id' => $r['id']))); }
    echo '<div class="card"><h2>入れた領収書</h2>' . sk_table(array('画像', '状態', '年月日', '金額', '出した者', '帳簿の行', ''), $rows, 'まだありません。', array(3)) . '</div>';
    sk_foot();
}
function sk_page_rc_edit(array $bk, int $id): void
{
    $b = (int)$bk['id']; $r = sk_row('receipts', $id, $b); if (!$r) { sk_404('行が見つかりません'); return; } $spec = sk_spec('receipt'); $v = $r; $err = ''; $here = sk_u('rc_edit', array('b' => $b, 'id' => $id));
    if (sk_post() && isset($_POST['del'])) { sk_rc_unlink($r); sk_exec('DELETE FROM receipts WHERE id = ? AND book_id = ?', array($id, $b)); sk_flash('領収書を消しました。'); sk_go(sk_u('receipts', array('b' => $b))); return; }
    if (sk_post() && isset($_POST['reread'])) { $e = sk_rc_read($r); sk_flash($e === '' ? 'AI で読み直しました。画像と見比べて確かめてください。' : $e); sk_go($here); return; }
    if (sk_post() && isset($_POST['detach'])) { sk_update('receipts', $id, array('expense_id' => 0)); sk_flash('帳簿の行から外しました。'); sk_go($here); return; }
    if (sk_post() && isset($_POST['attach'])) { $e = sk_row('expenses', is_scalar($_POST['attach']) ? (int)$_POST['attach'] : 0, $b);
        if (!$e) $err = '支出の行が見つかりません。'; else { sk_update('receipts', $id, array('expense_id' => (int)$e['id'])); if ((string)$e['receipt'] === '') sk_update('expenses', (int)$e['id'], array('receipt' => 'ari')); sk_flash('帳簿の行に付けました。'); sk_go($here); return; } }
    if (sk_post() && isset($_POST['mkrow'])) { $kind = is_string($_POST['kind'] ?? null) ? $_POST['kind'] : '';
        if (!isset(sk_ex_kinds()[$kind])) $err = '支出の項目を選んでください。'; elseif ((string)$r['r_date'] === '' || (int)$r['r_amount'] <= 0) $err = '年月日と金額を入れて保存してから、行を足してください。';
        else { $eid = sk_insert('expenses', array('book_id' => $b, 'date' => $r['r_date'], 'kind' => $kind, 'amount' => (int)$r['r_amount'], 'payee' => $r['r_payee'], 'payee_address' => $r['r_address'], 'purpose' => $r['r_purpose'], 'receipt' => 'ari', 'memo' => '領収書の読み取りから足した行'));
            sk_update('receipts', $id, array('expense_id' => $eid)); sk_flash('支出の行を足しました。項目・目的・費目を確かめて保存してください。'); sk_go(sk_u('ex_edit', array('b' => $b, 'id' => $eid))); return; } }
    if (sk_post() && isset($_POST['save'])) { [$v, $err] = sk_read($spec, $_POST); if ($err === '') { sk_update('receipts', $id, $v + array('checked' => !empty($_POST['checked']) ? '1' : '')); sk_flash('保存しました。'); sk_go($here); return; } $v += $r; }
    $exs = sk_exs($b); $E = array(); foreach ($exs as $e) $E[(int)$e['id']] = $e; $cur = $E[(int)$r['expense_id']] ?? null; $taken = array(); foreach (sk_rcs($b) as $x) if ((int)$x['expense_id'] > 0 && (int)$x['id'] !== $id) $taken[(int)$x['expense_id']] = 1;
    sk_head('領収書｜' . $bk['org_name'] . '｜' . SK_NAME); sk_top('receipts', $bk);
    echo '<div class="grid2"><div class="card"><h2>画像</h2><a href="' . h(sk_u('rc_file', array('b' => $b, 'id' => $id))) . '" target="_blank" rel="noopener"><img class="rcimg" src="' . h(sk_u('rc_file', array('b' => $b, 'id' => $id))) . '" alt="領収書の画像"></a><p class="mut">' . h($r['orig']) . '　' . number_format((int)$r['size'] / 1024) . 'KB</p></div>'
       . '<div class="card">' . sk_h1('読み取り', sk_rc_state($r)) . sk_msgs(sk_flash(), $err) . ((string)$r['ai_err'] !== '' ? '<div class="err">' . h($r['ai_err']) . '</div>' : '') . '<p class="mut">' . ((string)$r['ai_at'] !== '' ? 'AI が読んだ値です（' . h($r['ai_at']) . '）。' : '') . '画像と見比べて、違う所を直してから「確かめた」に印を付けます。</p>'
       . '<form method="post">' . sk_csrf() . sk_fields($spec, $v) . '<p style="margin-top:10px"><label><input type="checkbox" name="checked" value="1"' . ((string)$r['checked'] === '1' ? ' checked' : '') . '> 画像と見比べて確かめた</label></p><p class="bar"><button class="btn" name="save" value="1">保存する</button>' . sk_a('一覧へ', 'receipts', array('b' => $b), 'btn gray sm') . '</p></form>'
       . '<div class="bar" style="margin-top:8px">' . (sk_ai_on() ? '<form method="post">' . sk_csrf() . '<button class="btn ghost sm" name="reread" value="1">AI で読み直す</button></form>' : '') . '<form method="post" onsubmit="return confirm(\'この領収書の画像と読み取りを消します。よろしいですか？\')">' . sk_csrf() . '<button class="btn gray sm" name="del" value="1">この領収書を消す</button></form></div></div></div>';
    echo '<div class="card"><h2>帳簿の行</h2>';
    if ($cur) { $d = sk_rc_diff($r, $cur); echo '<p><b>' . h($cur['date'] . '　' . $cur['payee'] . '　' . sk_yen((int)$cur['amount'])) . '</b>　' . h(sk_ex_kinds()[$cur['kind']][0] ?? '') . '　' . h($cur['purpose']) . '　' . sk_a('支出の行を開く', 'ex_edit', array('b' => $b, 'id' => $cur['id'])) . '</p>';
        if ($d) { echo '<ul>'; foreach ($d as $x) echo '<li>' . sk_tag($x[3], sk_lv_names()[$x[3]]) . ' ' . h($x[0]) . '：領収書は「' . h($x[1]) . '」、帳簿は「' . h($x[2]) . '」</li>'; echo '</ul>'; } else echo '<p class="ok-msg">読み取れた範囲で、帳簿の行と合っています。</p>';
        echo '<form method="post">' . sk_csrf() . '<button class="btn gray sm" name="detach" value="1">この行から外す</button></form>';
    } else {
        $c = sk_rc_candidates($r, $exs, $taken); $rows = array();
        foreach ($c as $x) { $e = $x['ex']; $rows[] = array(h($e['date']), h($e['payee']), h(sk_yen((int)$e['amount'])), h(sk_ex_kinds()[$e['kind']][0] ?? ''), h($x['why']), '<form method="post">' . sk_csrf() . '<button class="btn sm" name="attach" value="' . (int)$e['id'] . '">この行に付ける</button></form>'); }
        echo sk_table(array('年月日', '支出を受けた者', '金額', '項目', '合っている所', ''), $rows, '帳簿に、金額の同じ行も、名前が同じで日付の近い行もありません。', array(2));
        $o = '<option value="">（項目を選ぶ）</option>'; foreach (sk_ex_kinds() as $k => $d) $o .= '<option value="' . h($k) . '">' . h($d[0]) . '</option>';
        echo '<h3 class="g">帳簿に無い支出のとき</h3><form method="post" class="bar">' . sk_csrf() . '<select name="kind" aria-label="支出の項目" style="max-width:260px">' . $o . '</select><button class="btn ghost sm" name="mkrow" value="1">この読み取りで支出の行を足す</button></form><p class="mut">足した行は、そのあと開いて、項目・目的・費目を人が確かめます。</p>';
    }
    echo '</div>';
    sk_foot();
}
/* ================= 口座の明細 ================= */
function sk_kzs(int $b): array { return sk_all('SELECT * FROM bank_lines WHERE book_id = ? ORDER BY account, date, id', array($b)); }
function sk_kz_findings(array $bk): array { $b = (int)$bk['id']; return sk_kz_review($bk, sk_ins($b), sk_exs($b), sk_kzs($b)); }
/** 明細の CSV を入れる。戻り値は [知らせ, エラー]。1行でも読めなければ、何も入れない。前に入れた行は、もう一度入れない。 */
function sk_kz_import(array $bk, string $account, string $csv): array
{
    $b = (int)$bk['id']; $account = mb_substr(trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $account)), 0, 60);
    if (trim($csv) === '') return array('', 'CSV がありません。ファイルを選ぶか、貼ってください。');
    [$ls, $errs, $info] = sk_kz_read(sk_csv_parse($csv), (string)$bk['year'], SK_IMPORT_MAX);
    if ($errs) return array('', "取り込めませんでした（何も入れていません）。\n" . implode("\n", $errs));
    $have = array(); foreach (sk_all('SELECT k, COUNT(*) c FROM bank_lines WHERE book_id = ? GROUP BY k', array($b)) as $r) $have[(string)$r['k']] = (int)$r['c'];
    $new = sk_kz_fresh($account, $ls, $have);
    if (SK_DEMO && array_sum($have) + count($new) > 600) return array('', 'デモでは、明細は600行までです。');
    sk_db()->beginTransaction(); foreach ($new as $l) sk_insert('bank_lines', $l + array('book_id' => $b, 'account' => $account)); sk_db()->commit();
    $x = array(); if (count($ls) - count($new)) $x[] = 'すでに入っていた ' . (count($ls) - count($new)) . ' 行'; if ($info['other_year']) $x[] = $bk['year'] . '年でない ' . $info['other_year'] . ' 行'; if ($info['skipped']) $x[] = '金額の無い ' . $info['skipped'] . ' 行';
    return array(count($new) . '行を取り込みました。' . ($x ? implode('・', $x) . 'は入れていません。' : ''), '');
}
function sk_kz_row_text(array $r, string $side): string { return $r['date'] . '　' . ($side === 'ex' ? $r['payee'] : $r['name']) . '　' . sk_yen((int)$r['amount']); }
function sk_kz_state(array $l, array $M): string { $m = $M[(int)$l['id']] ?? null; return $m ? sk_tag('ok', $m['how'] === 'manual' ? '付けた' : '合った') : ((string)$l['skip'] !== '' ? sk_tag('gray', '帳簿に入れない') : sk_tag('chk', '未定')); }
function sk_page_bank(array $bk): void
{
    $b = (int)$bk['id']; $err = ''; $acc = ''; $text = '';
    if (sk_post() && isset($_POST['imp'])) {
        $acc = is_string($_POST['account'] ?? null) ? $_POST['account'] : ''; $text = is_string($_POST['csv'] ?? null) ? $_POST['csv'] : '';
        if (!empty($_FILES['file']['tmp_name']) && is_uploaded_file($_FILES['file']['tmp_name'])) $text = (string)file_get_contents($_FILES['file']['tmp_name']);
        [$msg, $err] = sk_kz_import($bk, $acc, $text); if ($err === '') { sk_flash($msg); sk_go(sk_u('bank', array('b' => $b))); return; }
    } elseif (sk_post() && isset($_POST['delacc'])) {
        sk_exec('DELETE FROM bank_lines WHERE book_id = ? AND account = ?', array($b, is_string($_POST['acc'] ?? null) ? $_POST['acc'] : '')); sk_flash('その口座の明細を消しました。'); sk_go(sk_u('bank', array('b' => $b))); return;
    }
    $ls = sk_kzs($b); $ins = sk_ins($b); $exs = sk_exs($b); $M = sk_kz_match($ls, $ins, $exs); $F = sk_kz_review($bk, $ins, $exs, $ls); $c = sk_count_lv($F); $R = sk_kz_rules();
    $L = array('in' => array(), 'ex' => array()); foreach ($ins as $r) $L['in'][(int)$r['id']] = $r; foreach ($exs as $r) $L['ex'][(int)$r['id']] = $r;
    $n = array('auto' => 0, 'manual' => 0, 'skip' => 0, 'open' => 0); $by = array();
    foreach ($ls as $l) { $m = $M[(int)$l['id']] ?? null; $n[$m ? $m['how'] : ((string)$l['skip'] !== '' ? 'skip' : 'open')]++; $by[(string)$l['account']][] = $l; }
    $all = ($_GET['f'] ?? '') === 'all';
    sk_head('口座明細｜' . $bk['org_name'] . '｜' . SK_NAME); sk_top('bank', $bk);
    echo '<div class="card"><h1>口座の明細の取り込みと突き合わせ</h1>' . sk_msgs(sk_flash(), $err)
       . '<p class="mut">銀行のインターネットバンキングから書き出した入出金明細の CSV を入れると、帳簿の収入・支出と比べます。金額が同じで日付の差が3日までの行を組にし、明細にあって帳簿に無いもの、帳簿では振込みで受けたのに明細に無いものを知らせます。帳簿の行は書き換えません。同じ明細をもう一度入れても、行は2重に入りません。' . $bk['year'] . '年でない行は入れません。</p>'
       . '<form method="post" enctype="multipart/form-data">' . sk_csrf() . '<label class="f" for="account">口座の名前（口座が2つ以上あるときに分けます）</label><input type="text" id="account" name="account" maxlength="60" value="' . h($acc) . '" placeholder="例：見本銀行 本店 普通" style="max-width:420px">'
       . '<label class="f" for="file">CSV のファイル（UTF-8 か Shift_JIS）</label><input type="file" id="file" name="file" accept=".csv,text/csv"><label class="f" for="csv">または、ここに貼る</label><textarea id="csv" name="csv" style="min-height:120px;font-family:monospace;font-size:13px">' . h($text) . '</textarea><p style="margin-top:12px"><button class="btn" name="imp" value="1">明細を取り込む</button></p></form></div>';
    echo '<div class="card"><h2>突き合わせの結果　' . sk_lv_cells($c) . '</h2>';
    if (!$ls) echo '<p class="mut">まだ明細が入っていません。</p>';
    else { echo '<p>明細 ' . count($ls) . ' 行：帳簿と合った ' . $n['auto'] . '・人が付けた ' . $n['manual'] . '・帳簿に入れない ' . $n['skip'] . '・未定 ' . $n['open'] . '</p>'; if (!$F) echo '<p class="ok-msg">食い違いは見つかりませんでした（入れた明細の範囲で。現金でのやりとりは、ここでは分かりません）。</p>'; }
    foreach ($F as $f) { $links = array(); foreach ($f['ln'] as $x) $links[] = '<a href="' . h(sk_u('bank_edit', array('b' => $b, 'id' => $x))) . '">明細の行を開く</a>'; foreach ($f['in'] as $x) $links[] = '<a href="' . h(sk_u('in_edit', array('b' => $b, 'id' => $x))) . '">収入の行を開く</a>'; foreach ($f['ex'] as $x) $links[] = '<a href="' . h(sk_u('ex_edit', array('b' => $b, 'id' => $x))) . '">支出の行を開く</a>';
        if ($f['code'] === 'B06') $links[] = '<a href="' . h(sk_u('book_edit', array('id' => $b))) . '">帳簿を直す</a>';
        echo '<div class="find" data-code="' . h($f['code']) . '">' . sk_tag($f['lv'], sk_lv_names()[$f['lv']]) . ' <b>' . h($R[$f['code']][0]) . '</b><ul><li>' . ($f['who'] !== '' ? '<b>' . h($f['who']) . '</b>　' : '') . h($f['text']) . ' ' . implode(' ', $links) . '</li></ul></div>'; }
    echo '</div>';
    if ($ls) {
        $rows = array();
        foreach ($ls as $l) { $m = $M[(int)$l['id']] ?? null; if (!$all && ($m || (string)$l['skip'] !== '')) continue;
            $rows[] = array(h($l['date']), h($l['account']), h($l['summary']), (int)$l['out_amt'] ? h(sk_yen((int)$l['out_amt'])) : '', (int)$l['in_amt'] ? h(sk_yen((int)$l['in_amt'])) : '', (string)$l['balance'] !== '' ? h(sk_yen((int)$l['balance'])) : '',
                sk_kz_state($l, $M) . ($m ? ' ' . h(sk_kz_row_text($L[$m['side']][$m['id']], $m['side'])) : ((string)$l['skip'] !== '' ? ' ' . h(sk_kz_skips()[$l['skip']] ?? '') : '')), sk_a('開く', 'bank_edit', array('b' => $b, 'id' => $l['id']))); }
        echo '<div class="card">' . sk_h1($all ? '入れた明細（全部）' : '入れた明細（未定の行）', $all ? sk_a('未定の行だけ', 'bank', array('b' => $b)) : sk_a('全部を見る', 'bank', array('b' => $b, 'f' => 'all'))) . sk_table(array('日付', '口座', '摘要', '出金', '入金', '残高', '帳簿の行', ''), $rows, '未定の行はありません。', array(3, 4, 5)) . '</div>';
        $rows = array(); foreach ($by as $a => $x) { $last = $x[count($x) - 1];
            $rows[] = array(h($a !== '' ? $a : '（名前なし）'), count($x), h($x[0]['date'] . ' 〜 ' . $last['date']), (string)$last['balance'] !== '' ? h(sk_yen((int)$last['balance'])) : '', '<form method="post" onsubmit="return confirm(\'この口座の明細を全部消します。帳簿の行は消えません。よろしいですか？\')">' . sk_csrf() . '<input type="hidden" name="acc" value="' . h($a) . '"><button class="btn gray sm" name="delacc" value="1">この口座の明細を消す</button></form>'); }
        echo '<div class="card"><h2>口座</h2>' . sk_table(array('口座', '行', '期間', '最後の残高', ''), $rows, '', array(1, 3)) . '</div>';
    }
    $w = array(); foreach (array('date' => '日付', 'out' => '出金', 'in' => '入金', 'amount' => '入出金（1列で、出金がマイナスのもの）', 'balance' => '残高', 'summary' => '摘要') as $k => $t) $w[] = '<li><b>' . $t . '</b>：' . h(implode('／', sk_kz_heads()[$k])) . '</li>';
    echo '<div class="card"><h2>読める見出しの言葉</h2><p class="mut">見出しの行は、CSV のはじめの40行の中から探します（上に口座の番号などの行があってもかまいません）。「お」「（円）」と送りがなは、無いものとして読みます（「お支払金額」「支払い金額（円）」は「支払金額」）。読めないときは、CSV の見出しを下の言葉に書き換えてから入れてください。</p><ul>' . implode('', $w) . '</ul></div>';
    sk_foot();
}
function sk_page_bank_edit(array $bk, int $id): void
{
    $b = (int)$bk['id']; $l = sk_row('bank_lines', $id, $b); if (!$l) { sk_404('行が見つかりません'); return; } $err = ''; $here = sk_u('bank_edit', array('b' => $b, 'id' => $id));
    $out = (int)$l['out_amt'] > 0; $side = $out ? 'ex' : 'in'; $table = $out ? 'expenses' : 'incomes'; $amt = $out ? (int)$l['out_amt'] : (int)$l['in_amt']; $kinds = $out ? sk_ex_kinds() : sk_in_kinds(); $name = $out ? '支出' : '収入';
    if (sk_post() && isset($_POST['del'])) { sk_exec('DELETE FROM bank_lines WHERE id = ? AND book_id = ?', array($id, $b)); sk_flash('明細の行を消しました。'); sk_go(sk_u('bank', array('b' => $b))); return; }
    if (sk_post() && isset($_POST['attach'])) { $r = sk_row($table, is_scalar($_POST['attach']) ? (int)$_POST['attach'] : 0, $b);
        if (!$r) $err = '帳簿の行が見つかりません。'; else { sk_update('bank_lines', $id, array('side' => $side, 'row_id' => (int)$r['id'], 'skip' => '', 'note' => '')); sk_flash('帳簿の行に付けました。'); sk_go($here); return; } }
    if (sk_post() && (isset($_POST['detach']) || isset($_POST['unskip']))) { sk_update('bank_lines', $id, array('side' => '', 'row_id' => 0, 'skip' => '', 'note' => '')); sk_flash(isset($_POST['detach']) ? '帳簿の行から外しました。' : '帳簿と比べる行に戻しました。'); sk_go($here); return; }
    if (sk_post() && isset($_POST['skip'])) { $why = is_string($_POST['why'] ?? null) ? $_POST['why'] : '';
        if (!isset(sk_kz_skips()[$why])) $err = 'わけを選んでください。'; else { sk_update('bank_lines', $id, array('side' => '', 'row_id' => 0, 'skip' => $why, 'note' => mb_substr(trim(is_string($_POST['note'] ?? null) ? $_POST['note'] : ''), 0, 100))); sk_flash('帳簿に入れない行にしました。'); sk_go($here); return; } }
    if (sk_post() && isset($_POST['mkrow'])) { $kind = is_string($_POST['kind'] ?? null) ? $_POST['kind'] : '';
        if (!isset($kinds[$kind])) $err = $name . 'の項目を選んでください。';
        else { $v = array('book_id' => $b, 'date' => $l['date'], 'kind' => $kind, 'amount' => $amt, 'memo' => '口座の明細から足した行') + ($out ? array('payee' => $l['summary']) : array('name' => $l['summary'], 'method' => 'furikomi', 'party_id' => 0));
            $rid = sk_insert($table, $v); sk_update('bank_lines', $id, array('side' => $side, 'row_id' => $rid, 'skip' => '', 'note' => '')); sk_flash($name . 'の行を足しました。明細の摘要をそのまま名前に入れてあります。名前・住所・項目を確かめて保存してください。'); sk_go(sk_u($out ? 'ex_edit' : 'in_edit', array('b' => $b, 'id' => $rid))); return; } }
    $ls = sk_kzs($b); $ins = sk_ins($b); $exs = sk_exs($b); $M = sk_kz_match($ls, $ins, $exs); $m = $M[$id] ?? null; $rows = $out ? $exs : $ins; $used = array(); foreach ($M as $lid => $x) if ($lid !== $id && $x['side'] === $side) $used[$x['id']] = 1;
    $cur = null; if ($m) foreach ($rows as $r) if ((int)$r['id'] === $m['id']) $cur = $r;
    sk_head('口座明細｜' . $bk['org_name'] . '｜' . SK_NAME); sk_top('bank', $bk);
    echo '<div class="card">' . sk_h1('明細の行', sk_kz_state($l, $M)) . sk_msgs(sk_flash(), $err) . '<p><b>' . h($l['date']) . '　' . ($out ? '出金' : '入金') . ' ' . h(sk_yen($amt)) . '</b>　' . h($l['summary']) . '</p><p class="mut">' . ((string)$l['account'] !== '' ? '口座：' . h($l['account']) . '　' : '') . ((string)$l['balance'] !== '' ? 'この行のあとの残高：' . h(sk_yen((int)$l['balance'])) : '') . '</p>'
       . '<div class="bar" style="margin-top:10px">' . sk_a('一覧へ', 'bank', array('b' => $b), 'btn gray sm') . '<form method="post" onsubmit="return confirm(\'この明細の行を消します。帳簿の行は消えません。よろしいですか？\')">' . sk_csrf() . '<button class="btn gray sm" name="del" value="1">この明細の行を消す</button></form></div></div>';
    echo '<div class="card"><h2>帳簿の行</h2>';
    if ($cur) { echo '<p><b>' . h(sk_kz_row_text($cur, $side)) . '</b>　' . h($kinds[$cur['kind']][0] ?? '') . '　' . sk_a($name . 'の行を開く', $out ? 'ex_edit' : 'in_edit', array('b' => $b, 'id' => $cur['id'])) . '</p>';
        if ((int)$cur['amount'] !== $amt) echo '<ul><li>' . sk_tag('chk', '確かめる') . ' 金額：明細は「' . h(sk_yen($amt)) . '」、帳簿は「' . h(sk_yen((int)$cur['amount'])) . '」</li></ul>';
        if ($m['how'] === 'manual') echo '<form method="post">' . sk_csrf() . '<button class="btn gray sm" name="detach" value="1">この行から外す</button></form>';
        else echo '<p class="mut">金額が同じで、日付の差が ' . (int)$m['days'] . ' 日の行なので、組にしています。違うときは、下の候補から付け直すか、帳簿に入れない行にします。</p>';
    } elseif ((string)$l['skip'] !== '') echo '<p>帳簿に入れない行です：<b>' . h(sk_kz_skips()[$l['skip']] ?? '') . '</b>　' . h($l['note']) . '</p><form method="post">' . sk_csrf() . '<button class="btn gray sm" name="unskip" value="1">帳簿と比べる行に戻す</button></form>';
    if (!$m || $m['how'] === 'auto') {
        if ((string)$l['skip'] === '') { $t = array();
            foreach (sk_kz_candidates($l, $rows, $used) as $x) { $r = $x['row']; if ($cur && (int)$r['id'] === (int)$cur['id']) continue; $t[] = array(h($r['date']), h($out ? $r['payee'] : $r['name']), h(sk_yen((int)$r['amount'])), h($kinds[$r['kind']][0] ?? ''), h($x['why']), '<form method="post">' . sk_csrf() . '<button class="btn sm" name="attach" value="' . (int)$r['id'] . '">この行に付ける</button></form>'); }
            echo '<h3 class="g">' . ($cur ? 'ほかの候補' : '候補') . '</h3>' . sk_table(array('年月日', $out ? '支出を受けた者' : '名前', '金額', '項目', '合っている所', ''), $t, $cur ? 'ほかに、金額の同じ行はありません。' : '帳簿に、金額の同じ行も、金額と日付の近い行もありません。', array(2)); }
        if (!$cur && (string)$l['skip'] === '') { $o = '<option value="">（項目を選ぶ）</option>'; foreach ($kinds as $k => $d) $o .= '<option value="' . h($k) . '">' . h($d[0]) . '</option>';
            echo '<h3 class="g">帳簿に無い' . $name . 'のとき</h3><form method="post" class="bar">' . sk_csrf() . '<select name="kind" aria-label="' . $name . 'の項目" style="max-width:300px">' . $o . '</select><button class="btn ghost sm" name="mkrow" value="1">この明細で' . $name . 'の行を足す</button></form><p class="mut">足した行は、そのあと開いて、名前・住所・項目を人が確かめます。</p>'; }
        if ((string)$l['skip'] === '') { $o = '<option value="">（わけを選ぶ）</option>'; foreach (sk_kz_skips() as $k => $d) $o .= '<option value="' . h($k) . '">' . h($d) . '</option>';
            echo '<h3 class="g">帳簿に入れない行のとき</h3><form method="post" class="bar">' . sk_csrf() . '<select name="why" aria-label="帳簿に入れないわけ" style="max-width:300px">' . $o . '</select><input type="text" name="note" maxlength="100" aria-label="メモ" placeholder="メモ（例：定期預金へ）" style="max-width:260px"><button class="btn ghost sm" name="skip" value="1">帳簿に入れない行にする</button></form>'; }
    }
    echo '</div>';
    sk_foot();
}

function sk_csv_out(string $name) { header('Content-Type: text/csv; charset=utf-8'); header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($name . '_' . date('Ymd') . '.csv')); $o = fopen('php://output', 'w'); fwrite($o, "\xEF\xBB\xBF"); return $o; }
/** 総務省の収支報告書作成ソフトが取り込める形（XML）で出す。 */
function sk_soumu_of(array $bk): array { $b = (int)$bk['id']; return sk_soumu_xml($bk, sk_ins($b), sk_exs($b), sk_parties($b), sk_assets($b)); }
function sk_page_soumu(array $bk): void
{
    $b = (int)$bk['id']; $X = sk_soumu_of($bk); $fix = sk_count_lv(sk_findings($bk))['fix'];
    sk_head('作成ソフト用の XML｜' . $bk['org_name'] . ' ' . $bk['year'] . '年分｜' . SK_NAME); sk_top('report', $bk);
    echo '<div class="card">' . sk_h1('収支報告書作成ソフト用の XML', sk_a('様式の画面へ戻る', 'report', array('b' => $b)) . sk_a('XML を保存する', 'csv', array('b' => $b, 't' => 'soumu'), 'btn sm'))
       . '<p>帳簿の中身を、総務省の「収支報告書作成ソフト」が取り込める形（XML・Shift_JIS）で書き出します。作成ソフトの「XMLデータ取込」で読み込み、足りない所を埋め、作成ソフトの項目チェックをしてから、提出用のデータを作ります。<b>ここから直接は提出できません。</b></p>'
       . '<p>形は、作成ソフト（Excel 版）が書き出す XML（版の番号 ' . h(SK_SM_VERSION) . '）の並びに合わせています。<b>実物の作成ソフトに取り込んで確かめることは、まだできていません。</b>取り込めない・中身がずれるときは、様式の画面を見ながら作成ソフトに入れてください。金額と行の選び方は、様式の画面と同じ決まりです。</p>';
    if ($fix) echo '<div class="err">点検の「直す」が ' . $fix . ' 件残っています。先に ' . '<a href="' . h(sk_u('check', array('b' => $b))) . '">点検の結果</a>を見て直してください。</div>';
    echo '<table class="kv"><tr><th>明細の行</th><td>' . (int)$X['rows'] . ' 行</td></tr><tr><th>大きさ</th><td>' . number_format(strlen($X['xml'])) . ' バイト</td></tr><tr><th>中身のある様式</th><td>' . h(implode('・', sk_soumu_forms($X['umu']))) . '</td></tr></table>'
       . '<h2>作成ソフトで入れること・直すこと</h2><ul class="warnlist">'; foreach ($X['warn'] as $x) echo '<li>' . h($x) . '</li>';
    echo '</ul><p class="mut">氏名は、はじめの空白で姓と名に分けます。日付は和暦（R8/5/14 の形）で入ります。同じ人からの寄附・対価が2行以上あるときは、作成ソフトと同じように（小計）の行を足します。</p></div>'; sk_foot();
}
/** 表計算で式として動く頭の文字（前に空白や改行があっても、全角でも）には ' を付ける。数だけの値はそのまま。 */
function sk_csv_cell($x): string { $x = (string)$x; return preg_match('/^[\s\x{3000}\x00-\x1F]*[=+\-@＝＋－＠|%]/u', $x) && !preg_match('/^-?\d+(\.\d+)?$/D', $x) || preg_match('/^[\t\r\n]/', $x) ? "'" . $x : $x; }
function sk_put($o, array $row): void { fputcsv($o, array_map('sk_csv_cell', $row), ',', '"', ''); }
/** 取り込み・書き出しの列。[列 => 見出し] */
function sk_csv_cols(string $t): array
{
    return $t === 'ins' ? array('date' => '年月日', 'kind' => '項目', 'amount' => '金額', 'name' => '名前', 'address' => '住所', 'job' => '職業', 'party_id' => 'パーティー', 'ptype' => '支払者の区分', 'method' => '受け方', 'special' => '特例', 'summary' => '摘要', 'memo' => 'メモ')
        : array('date' => '年月日', 'kind' => '項目', 'amount' => '金額', 'payee' => '支出を受けた者', 'payee_address' => '住所', 'purpose' => '目的', 'receipt' => '領収書等', 'sub' => '費目', 'jsub' => '事業費の区分', 'kofu' => '本部・支部への交付金', 'memo' => 'メモ');
}
/** 選ぶ欄の、見出し => 値（CSV は見出しの文字で書く）。 */
function sk_csv_maps(string $t, int $b): array
{
    $flip = fn(array $a) => array_flip(array_map(fn($x) => is_array($x) ? $x[0] : $x, $a));
    if ($t === 'ins') { $p = array(); foreach (sk_parties($b) as $x) $p[$x['name']] = (int)$x['id']; return array('kind' => $flip(sk_in_kinds()), 'method' => $flip(sk_methods()), 'special' => $flip(sk_specials()), 'party_id' => $p, 'ptype' => $flip(sk_ptypes())); }
    return array('kind' => $flip(sk_ex_kinds()), 'receipt' => $flip(sk_receipts()), 'jsub' => $flip(sk_jsubs()), 'kofu' => array('はい' => '1'));
}
function sk_page_csv(array $bk): void
{
    $b = (int)$bk['id']; $t = (string)($_GET['t'] ?? '');
    if ($t === 'soumu') { $X = sk_soumu_of($bk); header('Content-Type: application/xml; charset=Shift_JIS'); header('X-Content-Type-Options: nosniff'); header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode('収支報告書_' . preg_replace('~[\\\\/:*?"<>|\s]+~u', '_', (string)$bk['org_name']) . '_' . $bk['year'] . '.xml')); header('Content-Length: ' . strlen($X['xml'])); echo $X['xml']; return; }
    if ($t === 'findings') {
        $o = sk_csv_out('点検_' . $bk['org_name'] . '_' . $bk['year']); $R = sk_rule_list(); sk_put($o, array('区分', '記号', '見ること', '相手', '中身', '出どころ', '行の数'));
        foreach (sk_findings($bk) as $f) sk_put($o, array(sk_lv_names()[$f['lv']], $f['code'], $R[$f['code']][0], $f['who'], $f['text'], $R[$f['code']][2], count($f['ids']))); return;
    }
    if ($t === 'report') {
        $R = sk_report_of($bk); $o = sk_csv_out('収支報告書_' . $bk['org_name'] . '_' . $bk['year']); sk_put($o, array('様式', '題', '区分', '1', '2', '3', '4', '5', '6'));
        foreach ($R['sheets'] as $s) { $pre = array($s['no'], $s['title'], $s['group']); sk_put($o, array_merge($pre, $s['head'])); foreach ($s['rows'] as $r) sk_put($o, array_merge($pre, array_values($r)));
            $col = $s['num'][0] ?? 1; foreach ($s['foot'] as $f) { $line = array_fill(0, count($s['head']), ''); $line[0] = $f[0]; $line[$col] = $f[1]; sk_put($o, array_merge($pre, $line)); } }
        return;
    }
    if ($t !== 'ins' && $t !== 'exs') { sk_404(); return; }
    $cols = sk_csv_cols($t); $maps = array_map('array_flip', sk_csv_maps($t, $b)); $o = sk_csv_out(($t === 'ins' ? '収入_' : '支出_') . $bk['org_name'] . '_' . $bk['year']); sk_put($o, array_values($cols));
    foreach ($t === 'ins' ? sk_ins($b) : sk_exs($b) as $r) { $line = array(); foreach ($cols as $k => $l) $line[] = isset($maps[$k]) ? ($maps[$k][$r[$k]] ?? '') : $r[$k]; sk_put($o, $line); }
}
/** CSV の文字を行に読む（UTF-8・Shift_JIS）。 */
function sk_csv_parse(string $csv): array
{
    if (strncmp($csv, "\xEF\xBB\xBF", 3) === 0) $csv = substr($csv, 3);
    if (!mb_check_encoding($csv, 'UTF-8')) $csv = mb_convert_encoding($csv, 'UTF-8', 'SJIS-win');
    $h = fopen('php://temp', 'r+'); fwrite($h, $csv); rewind($h); $rows = array();
    while (($r = fgetcsv($h, null, ',', '"', '')) !== false) { if ($r === array(null) || !array_filter($r, fn($x) => trim((string)$x) !== '')) continue; $rows[] = array_map(fn($x) => trim((string)$x), $r); }
    fclose($h); return $rows;
}
/** 取り込む。戻り値は [入れた行数, エラーの一覧]。1行でもエラーがあれば、何も入れない。 */
function sk_import(array $bk, string $t, string $csv): array
{
    $b = (int)$bk['id']; $rows = sk_csv_parse($csv); $cols = sk_csv_cols($t); $maps = sk_csv_maps($t, $b); $errs = array();
    if (!$rows) return array(0, array('行がありません。'));
    $head = array_shift($rows); $idx = array(); foreach ($cols as $k => $l) { $i = array_search($l, $head, true); if ($i !== false) $idx[$k] = $i; }
    foreach (array('date', 'kind', 'amount') as $k) if (!isset($idx[$k])) $errs[] = '1行目（見出し）に「' . $cols[$k] . '」の列がありません。';
    if (count($rows) > SK_IMPORT_MAX) $errs[] = '行が多すぎます（' . count($rows) . '行）。1回に' . SK_IMPORT_MAX . '行までです。';
    if ($errs) return array(0, $errs);
    $spec = array(); foreach (sk_spec($t === 'ins' ? 'income' : 'expense', $b) as $f) $spec[$f['k']] = $f; $out = array();
    foreach ($rows as $n => $r) {
        $src = array(); $e = '';
        foreach ($cols as $k => $l) {
            $x = isset($idx[$k]) ? (string)($r[$idx[$k]] ?? '') : '';
            if (isset($maps[$k]) && $x !== '') { if (!array_key_exists($x, $maps[$k])) { $e = $e ?: '「' . $l . '」の「' . mb_substr($x, 0, 30) . '」は、決まった書き方にありません' . ($k === 'party_id' ? '（先に「パーティー」で同じ名称を登録します）' : '') . '。'; $x = ''; } else $x = (string)$maps[$k][$x]; }
            $src[$k] = $x;
        }
        if ($t === 'ins' && $src['party_id'] === '') $src['party_id'] = '0';
        [$v, $e2] = sk_read(array_values($spec), $src); $e = $e ?: $e2;
        if ($e === '') $e = $t === 'ins' ? sk_check_income($v, $bk) : ($v['amount'] <= 0 ? '金額は1円以上で入れてください。' : '');
        if ($e !== '') { if (count($errs) < 30) $errs[] = ($n + 2) . '行目：' . $e; else { $errs[] = 'ほかにもエラーがあります。'; break; } }
        $out[] = $v;
    }
    if ($errs) return array(0, $errs);
    sk_db()->beginTransaction(); foreach ($out as $v) sk_insert($t === 'ins' ? 'incomes' : 'expenses', $v + array('book_id' => $b)); sk_db()->commit();
    return array(count($out), array());
}
function sk_page_import(array $bk): void
{
    $b = (int)$bk['id']; $err = ''; $t = ($_POST['t'] ?? '') === 'exs' ? 'exs' : 'ins'; $text = '';
    if (sk_post()) {
        $text = is_string($_POST['csv'] ?? null) ? $_POST['csv'] : '';
        if (!empty($_FILES['file']['tmp_name']) && is_uploaded_file($_FILES['file']['tmp_name'])) $text = (string)file_get_contents($_FILES['file']['tmp_name']);
        [$n, $errs] = sk_import($bk, $t, $text);
        if (!$errs) { sk_flash($n . '行を取り込みました。'); sk_go(sk_u($t, array('b' => $b))); return; }
        $err = "取り込めませんでした（何も入れていません）。\n" . implode("\n", $errs);
    }
    sk_head('取り込み｜' . $bk['org_name'] . '｜' . SK_NAME); sk_top('import', $bk);
    echo '<div class="card"><h1>CSV の取り込み</h1>' . sk_msgs('', $err) . '<p class="mut">会計ソフトや表計算から書き出した CSV を取り込みます。1行目は見出しです。1行でも読めない行があれば、何も入れずに、どの行かを知らせます。同じ CSV を2回取り込むと、行が2重に入ります（点検で「同じ日・同じ相手・同じ金額」として出ます）。</p>'
       . '<form method="post" enctype="multipart/form-data">' . sk_csrf() . '<label class="f" for="t">どちらを取り込むか</label><select id="t" name="t"><option value="ins"' . ($t === 'ins' ? ' selected' : '') . '>収入</option><option value="exs"' . ($t === 'exs' ? ' selected' : '') . '>支出</option></select>'
       . '<label class="f" for="file">CSV のファイル（UTF-8 か Shift_JIS）</label><input type="file" id="file" name="file" accept=".csv,text/csv"><label class="f" for="csv">または、ここに貼る</label><textarea id="csv" name="csv" style="min-height:160px;font-family:monospace;font-size:13px">' . h($text) . '</textarea><p style="margin-top:12px"><button class="btn">取り込む</button></p></form></div>';
    foreach (array('ins' => '収入', 'exs' => '支出') as $tt => $name) {
        $maps = sk_csv_maps($tt, $b); echo '<div class="card"><h2>' . $name . 'の列</h2><p><code>' . h(implode(',', sk_csv_cols($tt))) . '</code></p><p class="mut">「年月日」「項目」「金額」は必ず入れます。ほかの列は、無くても取り込めます。</p><ul>';
        foreach ($maps as $k => $m) echo '<li><b>' . h(sk_csv_cols($tt)[$k]) . '</b>：' . ($m ? h(implode('／', array_keys($m))) : '（まだパーティーの登録がありません）') . '</li>';
        echo '</ul></div>';
    }
    sk_foot();
}

/* ================= AI（MCP）の窓口 ================= */
// 読むだけ。住所・職業・メモは、ここから出さない。
function sk_api_mcp(): void
{
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store'); header('X-Robots-Tag: noindex');
    $out = function (int $c, array $a): void { http_response_code($c); echo json_encode($a, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); }; $tok = (string)SK_API_TOKEN;
    if ($tok === '' || SK_DEMO) { $out(404, array('ok' => false, 'error' => 'AI の窓口は閉じています（SK_API_TOKEN が空）')); return; }
    if (!sk_post()) { $out(405, array('ok' => false, 'error' => 'POST で呼んでください')); return; }
    if (!sk_gate('mcp_fail.json')) { $out(429, array('ok' => false, 'error' => '合言葉の間違いが続いたため、しばらく止めています')); return; }
    if (!hash_equals($tok, (string)($_SERVER['HTTP_X_KSEIJISHIKIN_TOKEN'] ?? ''))) { usleep(300000); $out(401, array('ok' => false, 'error' => '合言葉（トークン）が違います')); return; }
    sk_gate_ok('mcp_fail.json'); $in = json_decode((string)file_get_contents('php://input'), true); if (!is_array($in)) { $out(400, array('ok' => false, 'error' => '本文は JSON で送ってください')); return; }
    $res = sk_mcp_cmd(is_string($in['cmd'] ?? null) ? $in['cmd'] : '', is_array($in['args'] ?? null) ? $in['args'] : array());
    if (isset($res['_error'])) { $out($res['_code'], array('ok' => false, 'error' => $res['_error'])); return; } $out(200, array('ok' => true, 'result' => $res));
}
function sk_mcp_cmd(string $cmd, array $a): array
{
    $note = sk_disclaimer(); $bk = null;
    if (in_array($cmd, array('summary', 'findings', 'report', 'receipts', 'bank'), true)) { $bk = sk_book(is_scalar($a['book_id'] ?? 0) ? (int)$a['book_id'] : 0); if (!$bk) return array('_error' => 'book_id の帳簿が見つかりません（books で一覧を読めます）', '_code' => 404); }
    $head = fn(array $b) => array('book_id' => (int)$b['id'], 'org_name' => $b['org_name'], 'year' => (int)$b['year'], 'org_kind' => sk_org_kinds()[$b['org_kind']][0] ?? '');
    if ($cmd === 'books') { $o = array(); foreach (sk_books() as $b) $o[] = $head($b) + array('findings' => sk_count_lv(sk_findings($b))); return array('books' => $o, 'note' => $note); }
    if ($cmd === 'summary') {
        $t = sk_totals($bk, sk_ins((int)$bk['id']), sk_exs((int)$bk['id'])); $in = array(); foreach (sk_in_kinds() as $k => $d) $in[$d[0]] = $t['in'][$k]; $ex = array(); foreach (sk_ex_kinds() as $k => $d) $ex[$d[0]] = $t['ex'][$k];
        return $head($bk) + array('income_by_item' => $in, 'income_year' => $t['in_year'], 'carry_in' => $t['carry_in'], 'income_total' => $t['in_total'], 'expense_by_item' => $ex, 'expense_total' => $t['ex_total'], 'carry_out' => $t['carry_out'], 'note' => $note);
    }
    if ($cmd === 'findings') {
        $R = sk_rule_list(); $o = array(); foreach (sk_findings($bk) as $f) $o[] = array('level' => sk_lv_names()[$f['lv']], 'code' => $f['code'], 'title' => $R[$f['code']][0], 'who' => $f['who'], 'text' => $f['text'], 'source' => $R[$f['code']][2], 'rows' => count($f['ids']));
        return $head($bk) + array('findings' => $o, 'not_checked' => sk_not_checked(), 'note' => $note);
    }
    if ($cmd === 'report') {
        $R = sk_report_of($bk); $o = array(); foreach ($R['sheets'] as $s) if (in_array($s['no'], array('その2', 'その13', 'その17'), true)) $o[] = array('form' => $s['no'], 'title' => $s['title'], 'head' => $s['head'], 'rows' => $s['rows']);
        $n = array(); foreach ($R['sheets'] as $s) $n[$s['no']] = ($n[$s['no']] ?? 0) + count($s['rows']);
        return $head($bk) + array('year' => $R['year'], 'totals_sheets' => $o, 'detail_rows_by_form' => $n, 'to_fill' => $R['warn'], 'fix_findings' => sk_count_lv(sk_findings($bk))['fix'], 'not_in_output' => $R['skipped'], 'note' => '様式（施行規則 別記第14号様式）の順に並べた下書きです。名前・住所・職業の入る内訳は、ここからは出しません。' . $note);
    }
    if ($cmd === 'receipts') {
        $R = sk_rc_rules(); $rcs = sk_rcs((int)$bk['id']); $o = array(); foreach (sk_rc_findings($bk) as $f) $o[] = array('level' => sk_lv_names()[$f['lv']], 'code' => $f['code'], 'title' => $R[$f['code']][0], 'who' => $f['who'], 'text' => $f['text']);
        $st = array('images' => count($rcs), 'not_read' => 0, 'read_by_ai' => 0, 'checked_by_person' => 0, 'attached_to_expense' => 0); foreach ($rcs as $r) { if ((string)$r['checked'] === '1') $st['checked_by_person']++; elseif ((string)$r['state'] === 'read') $st['read_by_ai']++; else $st['not_read']++; if ((int)$r['expense_id'] > 0) $st['attached_to_expense']++; }
        return $head($bk) + array('receipts' => $st, 'findings' => $o, 'note' => '領収書の画像と、発行した者の住所は、ここからは出しません。AI の読み取りは、人が画像と見比べて確かめるものです。' . $note);
    }
    if ($cmd === 'bank') {
        $b = (int)$bk['id']; $R = sk_kz_rules(); $ls = sk_kzs($b); $M = sk_kz_match($ls, sk_ins($b), sk_exs($b)); $o = array(); foreach (sk_kz_findings($bk) as $f) $o[] = array('level' => sk_lv_names()[$f['lv']], 'code' => $f['code'], 'title' => $R[$f['code']][0], 'who' => $f['who'], 'text' => $f['text']);
        $st = array('lines' => count($ls), 'accounts' => count(array_unique(array_column($ls, 'account'))), 'from' => $ls ? min(array_column($ls, 'date')) : '', 'to' => $ls ? max(array_column($ls, 'date')) : '', 'matched_by_amount_and_date' => 0, 'attached_by_person' => 0, 'not_for_ledger' => 0, 'open' => 0);
        foreach ($ls as $l) { $m = $M[(int)$l['id']] ?? null; $st[$m ? ($m['how'] === 'manual' ? 'attached_by_person' : 'matched_by_amount_and_date') : ((string)$l['skip'] !== '' ? 'not_for_ledger' : 'open')]++; }
        return $head($bk) + array('bank' => $st, 'findings' => $o, 'note' => '口座の明細と帳簿を、金額と日付で比べた結果です。明細の摘要（振り込んだ人の名前など）が入ります。現金でのやりとりは分かりません。' . $note);
    }
    if ($cmd === 'rules') { $o = array(); foreach (sk_sources() as $s) $o[] = array('title' => $s[0], 'text' => $s[1], 'source' => $s[2]); return array('rules' => $o, 'not_checked' => sk_not_checked(), 'note' => $note); }
    return array('_error' => '知らない cmd です（books / summary / findings / report / receipts / bank / rules）', '_code' => 400);
}

/* ================= デモの見本 ================= */
function sk_demo_seed(PDO $db): void { $f = SK_HOME . '/demo_seed/seed.php'; if (is_file($f)) { require $f; sk_demo_seed_run($db); } }
