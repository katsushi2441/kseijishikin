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
 *   ?p=import&b=   CSV の取り込み      ?p=csv&b=&t= CSV の書き出し               ?p=rules     決まりと出どころ
 *
 * 置くもの: kseijishikin.php / kseijishikin_seido.php / kseijishikin-mascot.png / kseijishikin_config.php
 * データ : kseijishikin_data/（SQLite。初回に .htaccess で外から読めないようにする）
 * 必要  : PHP 8.1 以上・PDO SQLite・mbstring
 *
 * MIT License / (c) 株式会社エクスブリッジ
 */
declare(strict_types=1);
date_default_timezone_set('Asia/Tokyo');
require __DIR__ . '/kseijishikin_seido.php';
define('SK_HOME', PHP_SAPI === 'cli' && !getenv('SK_WEB_TEST') ? __DIR__ : dirname((string)($_SERVER['SCRIPT_FILENAME'] ?? __FILE__)));
if (is_file(SK_HOME . '/kseijishikin_config.php')) require SK_HOME . '/kseijishikin_config.php';
function sk_def(string $k, $v): void { if (!defined($k)) define($k, $v); }
sk_def('SK_OFFICE_NAME', '見本事務所');               // 画面の上に出す事務所の名前
sk_def('SK_PASS', '');                               // 合言葉（空のままでは入れない。デモを除く）
sk_def('SK_DATA_DIR', SK_HOME . '/kseijishikin_data');
sk_def('SK_DEMO', false);                            // デモ（訪問者ごとに別のデータを作り、2日で消す）
sk_def('SK_API_TOKEN', '');                          // AI（MCP）の窓口の合言葉（空なら窓口は閉じている）
sk_def('SK_BRAND_COLOR', '#2f5f8a');
const SK_NAME = 'Kurage 政治資金台帳';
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
            array('k' => 'party_id', 'l' => 'パーティー（対価のとき）', 't' => 'select', 'o' => $ps, 'w' => 2), array('k' => 'summary', 'l' => '摘要（事業の種類・もとになった事実）', 'w' => 2),
            array('k' => 'memo', 'l' => 'メモ', 'w' => 1),
        ),
        'expense' => array(
            array('k' => 'date', 'l' => '年月日', 't' => 'date', 'req' => 1, 'w' => 3), array('k' => 'kind', 'l' => '項目', 't' => 'select', 'o' => $ek, 'req' => 1, 'w' => 3), array('k' => 'amount', 'l' => '金額', 't' => 'yen', 'req' => 1, 'w' => 3),
            array('k' => 'payee', 'l' => '支出を受けた者', 'w' => 2, 'ph' => '例：株式会社見本印刷'), array('k' => 'payee_address', 'l' => '住所', 'w' => 2),
            array('k' => 'purpose', 'l' => '目的', 'w' => 2, 'ph' => '例：会報の印刷'), array('k' => 'receipt', 'l' => '領収書等', 't' => 'select', 'o' => $no + sk_receipts(), 'w' => 2),
            array('k' => 'memo', 'l' => 'メモ（徴し難かった事情など）', 'w' => 1),
        ),
        'party' => array(
            array('k' => 'name', 'l' => 'パーティーの名称', 'req' => 1, 'ph' => '例：見本太郎君を励ます会', 'w' => 2), array('k' => 'held_on', 'l' => '開催日', 't' => 'date', 'w' => 3, 'help' => '開催日で、公開の基準（20万円超／5万円超）と口座への振込みの決まりが変わります'), array('k' => 'place', 'l' => '開催場所', 'w' => 3),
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
    sk_ensure_table($db, 'books', sk_spec('book'), '');
    sk_ensure_table($db, 'incomes', sk_spec_cols('income'), 'book_id INTEGER NOT NULL REFERENCES books(id)');
    sk_ensure_table($db, 'expenses', sk_spec_cols('expense'), 'book_id INTEGER NOT NULL REFERENCES books(id)');
    $db->exec('CREATE INDEX IF NOT EXISTS i_b ON incomes(book_id, date); CREATE INDEX IF NOT EXISTS e_b ON expenses(book_id, date); CREATE INDEX IF NOT EXISTS p_b ON parties(book_id)');
    if ($new && SK_DEMO) sk_demo_seed($db);
    if (SK_DEMO) @touch(sk_dir());
    return $db;
}
/** 表を作るための列の決まり（パーティーの一覧を引かない形）。 */
function sk_spec_cols(string $t): array
{
    $cols = array('income' => array('date' => '', 'kind' => '', 'amount' => 'yen', 'name' => '', 'address' => '', 'job' => '', 'method' => '', 'special' => '', 'party_id' => '', 'summary' => '', 'memo' => ''),
        'expense' => array('date' => '', 'kind' => '', 'amount' => 'yen', 'payee' => '', 'payee_address' => '', 'purpose' => '', 'receipt' => '', 'memo' => ''));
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
       . '.printhead{display:none}[hidden]{display:none!important}footer{text-align:center;font-size:12px;color:var(--mut);padding:14px 0 calc(26px + env(safe-area-inset-bottom))}footer a{color:var(--mut)}'
       . '@media(max-width:760px){.grid2{grid-template-columns:minmax(0,1fr)}.grid4{grid-template-columns:repeat(2,minmax(0,1fr))}.w2,.w3{grid-column:span 6}nav.tabs{margin-left:0;width:100%}.scroll-x>table{min-width:680px}}'
       . '@media print{header.top,.noprint,footer,.demo{display:none!important}.printhead{display:block}body{background:#fff;font-size:10.5pt}.card,.find{border:0;padding:0;margin:0 0 10px}.find{break-inside:avoid}.wrap{max-width:none;padding:0}th{background:#eee!important;-webkit-print-color-adjust:exact;print-color-adjust:exact}.scroll-x{overflow:visible}a{color:#000;text-decoration:none}}'
       . '</style></head><body>';
}
function sk_top(string $on = '', ?array $book = null): void
{
    echo '<header class="top"><div class="wrap"><a class="brand" href="' . h(sk_u()) . '"><img src="kseijishikin-mascot.png" width="32" height="36" alt="Kurage"><span>' . SK_NAME . '<small>' . h(SK_OFFICE_NAME) . '</small></span></a>';
    if ($on !== 'login') {
        echo '<nav class="tabs"><a class="' . ($on === '' ? 'on' : '') . '" href="' . h(sk_u()) . '">帳簿の一覧</a>';
        if ($book) foreach (array('book' => '集計', 'check' => '点検', 'ins' => '収入', 'exs' => '支出', 'parties' => 'パーティー', 'import' => '取り込み') as $p => $t) echo '<a class="' . ($p === $on ? 'on' : '') . '" href="' . h(sk_u($p, array('b' => $book['id']))) . '">' . h($t) . '</a>';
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
    $need = array('book' => 'book', 'check' => 'check', 'ins' => 'ins', 'in_edit' => 'in_edit', 'exs' => 'exs', 'ex_edit' => 'ex_edit', 'parties' => 'parties', 'party_edit' => 'party_edit', 'import' => 'import', 'csv' => 'csv');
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
        sk_db()->beginTransaction(); foreach (array('incomes', 'expenses', 'parties') as $t) sk_exec('DELETE FROM ' . $t . ' WHERE book_id = ?', array($id)); sk_exec('DELETE FROM books WHERE id = ?', array($id)); sk_db()->commit();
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
    echo '<div class="card">' . sk_h1($bk['org_name'] . '　' . $bk['year'] . '年分', sk_a('帳簿を直す', 'book_edit', array('id' => $b)) . sk_a('点検の結果を見る', 'check', array('b' => $b), 'btn sm')) . sk_msgs(sk_flash(), '')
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
        else { sk_exec('DELETE FROM ' . $table . ' WHERE id = ? AND book_id = ?', array($id, $b)); sk_flash('消しました。'); sk_go(sk_u($back, array('b' => $b))); return; }
    } elseif (sk_post()) {
        [$v, $err] = sk_read($spec, $_POST);
        if ($err === '' && $check) $err = $check($v, $bk);
        if ($err === '') { if ($row) sk_update($table, $id, $v); else sk_insert($table, $v + array('book_id' => $b)); sk_flash('保存しました。'); sk_go(sk_u($back, array('b' => $b))); return; }
    }
    sk_head($title . '｜' . SK_NAME); sk_top($list, $bk);
    echo '<div class="card"><h1>' . h($title . ($row ? 'を直す' : 'を足す')) . '</h1>' . sk_msgs('', $err) . '<form method="post">' . sk_csrf() . sk_fields($spec, $v) . '<p style="margin-top:14px" class="bar"><button class="btn" name="save" value="1">保存する</button>' . sk_a('やめる', $back, array('b' => $b), 'btn gray sm') . '</p></form>'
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
function sk_csv_out(string $name) { header('Content-Type: text/csv; charset=utf-8'); header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($name . '_' . date('Ymd') . '.csv')); $o = fopen('php://output', 'w'); fwrite($o, "\xEF\xBB\xBF"); return $o; }
/** 表計算で式として動く頭の文字（前に空白や改行があっても、全角でも）には ' を付ける。数だけの値はそのまま。 */
function sk_csv_cell($x): string { $x = (string)$x; return preg_match('/^[\s\x{3000}\x00-\x1F]*[=+\-@＝＋－＠|%]/u', $x) && !preg_match('/^-?\d+(\.\d+)?$/D', $x) || preg_match('/^[\t\r\n]/', $x) ? "'" . $x : $x; }
function sk_put($o, array $row): void { fputcsv($o, array_map('sk_csv_cell', $row), ',', '"', ''); }
/** 取り込み・書き出しの列。[列 => 見出し] */
function sk_csv_cols(string $t): array
{
    return $t === 'ins' ? array('date' => '年月日', 'kind' => '項目', 'amount' => '金額', 'name' => '名前', 'address' => '住所', 'job' => '職業', 'party_id' => 'パーティー', 'method' => '受け方', 'special' => '特例', 'summary' => '摘要', 'memo' => 'メモ')
        : array('date' => '年月日', 'kind' => '項目', 'amount' => '金額', 'payee' => '支出を受けた者', 'payee_address' => '住所', 'purpose' => '目的', 'receipt' => '領収書等', 'memo' => 'メモ');
}
/** 選ぶ欄の、見出し => 値（CSV は見出しの文字で書く）。 */
function sk_csv_maps(string $t, int $b): array
{
    $flip = fn(array $a) => array_flip(array_map(fn($x) => is_array($x) ? $x[0] : $x, $a));
    if ($t === 'ins') { $p = array(); foreach (sk_parties($b) as $x) $p[$x['name']] = (int)$x['id']; return array('kind' => $flip(sk_in_kinds()), 'method' => $flip(sk_methods()), 'special' => $flip(sk_specials()), 'party_id' => $p); }
    return array('kind' => $flip(sk_ex_kinds()), 'receipt' => $flip(sk_receipts()));
}
function sk_page_csv(array $bk): void
{
    $b = (int)$bk['id']; $t = (string)($_GET['t'] ?? '');
    if ($t === 'findings') {
        $o = sk_csv_out('点検_' . $bk['org_name'] . '_' . $bk['year']); $R = sk_rule_list(); sk_put($o, array('区分', '記号', '見ること', '相手', '中身', '出どころ', '行の数'));
        foreach (sk_findings($bk) as $f) sk_put($o, array(sk_lv_names()[$f['lv']], $f['code'], $R[$f['code']][0], $f['who'], $f['text'], $R[$f['code']][2], count($f['ids']))); return;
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
    if (in_array($cmd, array('summary', 'findings'), true)) { $bk = sk_book(is_scalar($a['book_id'] ?? 0) ? (int)$a['book_id'] : 0); if (!$bk) return array('_error' => 'book_id の帳簿が見つかりません（books で一覧を読めます）', '_code' => 404); }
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
    if ($cmd === 'rules') { $o = array(); foreach (sk_sources() as $s) $o[] = array('title' => $s[0], 'text' => $s[1], 'source' => $s[2]); return array('rules' => $o, 'not_checked' => sk_not_checked(), 'note' => $note); }
    return array('_error' => '知らない cmd です（books / summary / findings / rules）', '_code' => 400);
}

/* ================= デモの見本 ================= */
function sk_demo_seed(PDO $db): void { $f = SK_HOME . '/demo_seed/seed.php'; if (is_file($f)) { require $f; sk_demo_seed_run($db); } }
