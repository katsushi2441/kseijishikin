<?php
/**
 * Kurage 政治資金台帳：口座の明細（銀行の CSV）の読み方と、帳簿の収入・支出との突き合わせ。
 * ここは決まりだけ（画面も DB も通信も使わない。試験は tests/logic_cli.php）。
 * 明細は帳簿と別に持ち、帳簿の行は書き換えない。明細にあって帳簿に無いもの・帳簿にあって明細に無いものを人に知らせる。
 */
declare(strict_types=1);

/** 見出しの言葉をならす（全角半角・空白・「（円）」・ひらがなを落とす。「お支払金額」「支払い金額」→「支払金額」）。 */
function sk_kz_head_norm(string $s): string
{
    $s = mb_convert_kana($s, 'asKV', 'UTF-8'); $s = (string)preg_replace('/\s+/u', '', $s); $s = (string)preg_replace('/[\(\[]円[\)\]]/u', '', $s);
    return (string)preg_replace('/[\x{3041}-\x{3096}]/u', '', $s);
}
/** 列の見出しとして読める言葉（ならした形）。銀行ごとに言葉が違うので、ここに足せば読める銀行が増える。 */
function sk_kz_heads(): array
{
    return array(
        'date' => array('日付', '年月日', '取引日', '取引年月日', '取扱日', '勘定日', '操作日', '入出金日'),
        'out' => array('出金', '出金金額', '出金額', '支払金額', '支払額', '支払', '引出', '引出金額', '引出額', '払出金額', '払戻金額'),
        'in' => array('入金', '入金金額', '入金額', '預金額', '預入', '預入金額', '預入額', '受入金額'),
        'amount' => array('入出金', '入出金額', '入出金金額', '金額', '取引金額'),
        'balance' => array('残高', '差引残高', '取引後残高', '現在高', '現在(貸付)高', '預金残高'),
        'summary' => array('摘要', '摘要内容', '取扱内容', '取引内容', '内容', '入出金内容', '詳細1', '詳細2', '明細', '備考'),
    );
}
/** 1行が見出しなら、[列の役目 => 列の番号の並び] を返す。日付と、金額（出金・入金か、入出金）の列が無ければ null。 */
function sk_kz_find_head(array $row): ?array
{
    $H = sk_kz_heads(); $idx = array();
    foreach ($row as $i => $cell) { $w = sk_kz_head_norm((string)$cell); if ($w === '') continue; foreach ($H as $role => $words) if (in_array($w, $words, true)) { $idx[$role][] = $i; break; } }
    if (!isset($idx['date']) || !(isset($idx['out']) || isset($idx['in']) || isset($idx['amount']))) return null;
    return $idx;
}
/** 残高のつながらない所。$lines は古い順。戻り値は [['i' => 何番目, 'want' => 計算の残高, 'got' => 明細の残高], ...]。残高の無い行は飛ばす。 */
function sk_kz_chain(array $lines): array
{
    $o = array(); $prev = null;
    foreach (array_values($lines) as $i => $l) {
        if ((string)$l['balance'] === '') { $prev = null; continue; }
        $bal = (int)$l['balance'];
        if ($prev !== null && $prev + (int)$l['in_amt'] - (int)$l['out_amt'] !== $bal) $o[] = array('i' => $i, 'want' => $prev + (int)$l['in_amt'] - (int)$l['out_amt'], 'got' => $bal);
        $prev = $bal;
    }
    return $o;
}
/**
 * CSV の行（sk_csv_parse の結果）から、明細の行を取り出す。
 * 戻り値: [行の並び（古い順）, エラーの並び, ['skipped' => 金額の無い行, 'other_year' => 年の違う行, 'head' => 見出しの行の番号]]
 * 行: date, out_amt, in_amt, balance（'' か数）, summary。1行でも読めなければ、エラーを返して何も渡さない。
 */
function sk_kz_read(array $rows, string $year, int $max = 5000): array
{
    $info = array('skipped' => 0, 'other_year' => 0, 'head' => 0); $idx = null; $at = 0;
    foreach (array_slice($rows, 0, 40) as $i => $r) { $idx = sk_kz_find_head($r); if ($idx) { $at = $i; break; } }
    if (!$idx) return array(array(), array('見出しの行が見つかりません。「日付」と、「出金」「入金」（または「入出金」）に当たる列が要ります。読める見出しの言葉は、この画面の下に載せています。'), $info);
    $info['head'] = $at + 1; $rows = array_slice($rows, $at + 1, null, true);
    if (count($rows) > $max) return array(array(), array('行が多すぎます（' . count($rows) . '行）。1回に' . $max . '行までです。月ごとなどに分けてください。'), $info);
    $cell = fn(array $r, string $role) => implode(' ', array_filter(array_map(fn($i) => trim((string)($r[$i] ?? '')), $idx[$role] ?? array()), fn($x) => $x !== ''));
    $num = function (string $s): ?int { $s = trim($s); if ($s === '' || $s === '-' || $s === '－' || $s === '―') return 0; return sk_amount($s, true); };
    $out = array(); $errs = array();
    foreach ($rows as $n => $r) {
        $ds = $cell($r, 'date'); $o = $num($cell($r, 'out')); $i = $num($cell($r, 'in')); $a = isset($idx['amount']) ? $num($cell($r, 'amount')) : 0; $bs = trim($cell($r, 'balance')); $e = '';
        if ($ds === '' && !$o && !$i && !$a) { $info['skipped']++; continue; }
        $d = sk_date($ds);
        if ($d === '') $e = '日付「' . mb_substr($ds, 0, 20) . '」を読めません。';
        elseif ($o === null || $i === null || $a === null) $e = '金額を読めません。';
        else {
            $o = abs($o); $i = abs($i); if ($a > 0) $i += $a; elseif ($a < 0) $o += -$a;
            if ($o > 0 && $i > 0) $e = '出金と入金の両方に金額があります。';
        }
        $bal = ''; if ($e === '' && $bs !== '') { $x = sk_amount($bs, true); if ($x === null) $e = '残高「' . mb_substr($bs, 0, 20) . '」を読めません。'; else $bal = (string)$x; }
        if ($e !== '') { if (count($errs) < 30) $errs[] = ($n + 1) . '行目：' . $e; else { $errs[] = 'ほかにもエラーがあります。'; break; } continue; }
        if (!$o && !$i) { $info['skipped']++; continue; }
        $out[] = array('date' => $d, 'out_amt' => $o, 'in_amt' => $i, 'balance' => $bal, 'summary' => mb_substr((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $cell($r, 'summary')), 0, 200));
    }
    if ($errs) return array(array(), $errs, $info);
    // 新しい順の CSV は、古い順に直す（日付で決まらなければ、残高のつながるほう）
    if (count($out) > 1) { $rev = array_reverse($out); $f = $out[0]['date']; $l = $out[count($out) - 1]['date'];
        if ($f > $l || ($f === $l && count(sk_kz_chain($rev)) < count(sk_kz_chain($out)))) $out = $rev; }
    $keep = array(); foreach ($out as $l) { if (substr($l['date'], 0, 4) !== $year) $info['other_year']++; else $keep[] = $l; }
    return array($keep, array(), $info);
}
/** 同じ明細の行かを見る鍵（2回取り込んでも、行が2重に入らないようにする）。 */
function sk_kz_key(string $account, array $l): string { return hash('sha256', implode("\x1f", array($account, $l['date'], (int)$l['out_amt'], (int)$l['in_amt'], (string)$l['balance'], (string)$l['summary']))); }
/** これから入れる行のうち、まだ入っていないものだけを返す。$have は [鍵 => すでに入っている数]。同じ鍵の行が1つの CSV に2つあれば、2つとも入る。 */
function sk_kz_fresh(string $account, array $lines, array $have): array
{
    $seen = array(); $o = array();
    foreach ($lines as $l) { $k = sk_kz_key($account, $l); $seen[$k] = ($seen[$k] ?? 0) + 1; if ($seen[$k] > (int)($have[$k] ?? 0)) $o[] = $l + array('k' => $k); }
    return $o;
}
/** 帳簿に入れない行のわけ。 */
function sk_kz_skips(): array { return array('furikae' => '口座の間の振替', 'genkin' => '現金の引き出し・預け入れ', 'matome' => '帳簿では、ほかの行とまとめて入れている', 'other' => 'そのほか'); }
function sk_kz_days(string $a, string $b): int { return (int)abs(round((strtotime($a) - strtotime($b)) / 86400)); }

/**
 * 明細の行と、帳簿の行を組にする。
 * 人が付けた組（side・row_id）を先に取り、残りは「金額が同じ・日付の差が3日まで」の行を、日付の近い順に1対1で組にする。
 * 戻り値: [明細の id => ['side' => in|ex, 'id' => 帳簿の行の id, 'how' => manual|auto, 'days' => 日付の差]]
 */
function sk_kz_match(array $lines, array $ins, array $exs, int $days = 3): array
{
    $L = array('in' => array(), 'ex' => array()); foreach ($ins as $r) $L['in'][(int)$r['id']] = $r; foreach ($exs as $r) $L['ex'][(int)$r['id']] = $r;
    $M = array(); $used = array('in' => array(), 'ex' => array()); $free = array();
    foreach ($lines as $l) {
        $side = (string)($l['side'] ?? ''); $rid = (int)($l['row_id'] ?? 0);
        if (($side === 'in' || $side === 'ex') && isset($L[$side][$rid])) { $M[(int)$l['id']] = array('side' => $side, 'id' => $rid, 'how' => 'manual', 'days' => sk_kz_days((string)$l['date'], (string)$L[$side][$rid]['date'])); $used[$side][$rid] = 1; }
        elseif ((string)($l['skip'] ?? '') === '') $free[] = $l;
    }
    $pairs = array();
    foreach ($free as $n => $l) { $side = (int)$l['out_amt'] > 0 ? 'ex' : 'in'; $amt = (int)$l['out_amt'] ?: (int)$l['in_amt'];
        foreach ($L[$side] as $rid => $r) { if (isset($used[$side][$rid]) || (int)$r['amount'] !== $amt || (string)$r['date'] === '') continue; $d = sk_kz_days((string)$l['date'], (string)$r['date']); if ($d <= $days) $pairs[] = array($d, $n, $rid, $side, (int)$l['id']); } }
    sort($pairs);
    foreach ($pairs as [$d, $n, $rid, $side, $lid]) { if (isset($M[$lid]) || isset($used[$side][$rid])) continue; $M[$lid] = array('side' => $side, 'id' => $rid, 'how' => 'auto', 'days' => $d); $used[$side][$rid] = 1; }
    return $M;
}
/** まだ組になっていない明細の行に、帳簿の行の候補を出す（金額が同じ行と、金額の近い行で日付の近いもの。5つまで）。$used は、ほかの明細と組になった行。 */
function sk_kz_candidates(array $l, array $rows, array $used = array()): array
{
    $amt = (int)$l['out_amt'] ?: (int)$l['in_amt']; $o = array();
    foreach ($rows as $r) {
        if ((string)$r['date'] === '') continue; $d = sk_kz_days((string)$l['date'], (string)$r['date']); $diff = $amt - (int)$r['amount'];
        if ($diff !== 0 && !($d <= 7 && $diff > 0 && $diff <= 1000)) continue;
        $why = array($diff === 0 ? '金額が同じ' : '明細のほうが ' . sk_yen($diff) . ' 多い（振込手数料かもしれません）', $d === 0 ? '同じ日' : $d . '日ちがい'); if (isset($used[(int)$r['id']])) $why[] = 'ほかの明細と組になっている';
        $o[] = array('row' => $r, 'score' => ($diff === 0 ? 60 : 0) - min($d, 60) - (isset($used[(int)$r['id']]) ? 100 : 0), 'why' => implode('・', $why));
    }
    usort($o, fn($a, $b) => array($b['score'], $a['row']['id']) <=> array($a['score'], $b['row']['id']));
    return array_slice($o, 0, 5);
}

/** 突き合わせで見ること。[記号 => [見ること, 重さ]] */
function sk_kz_rules(): array
{
    return array(
        'B01' => array('口座から出ているのに、帳簿に支出の行が見当たらない', 'chk'), 'B02' => array('口座に入っているのに、帳簿に収入の行が見当たらない', 'chk'),
        'B03' => array('帳簿では「口座への振込み」で受けた収入が、明細に見当たらない', 'chk'), 'B04' => array('明細の残高がつながらない（行の抜けか、重なり）', 'chk'),
        'B05' => array('明細と、付けた帳簿の行の金額が違う', 'chk'), 'B06' => array('明細の年末の残高と、帳簿の「年末の預金」が違う', 'chk'),
    );
}
/**
 * 帳簿の収入・支出と、口座の明細を突き合わせる。
 * $lines の1件: id, account, date, out_amt, in_amt, balance, summary, side（in|ex|''）, row_id, skip（帳簿に入れないわけ。'' = 入れる）
 * 戻り値: [['code', 'lv', 'ln' => 明細の id の並び, 'in' => 収入の id の並び, 'ex' => 支出の id の並び, 'who', 'text'], ...]
 */
function sk_kz_review(array $book, array $ins, array $exs, array $lines): array
{
    $R = sk_kz_rules(); $F = array(); if (!$lines) return $F;
    $add = function (string $code, array $ln, array $in, array $ex, string $who, string $text) use (&$F, $R): void { $F[] = array('code' => $code, 'lv' => $R[$code][1], 'ln' => array_values(array_map('intval', $ln)), 'in' => array_values(array_map('intval', $in)), 'ex' => array_values(array_map('intval', $ex)), 'who' => $who, 'text' => $text); };
    $M = sk_kz_match($lines, $ins, $exs); $I = array(); foreach ($ins as $r) $I[(int)$r['id']] = $r; $E = array(); foreach ($exs as $r) $E[(int)$r['id']] = $r;
    $by = array(); $min = null; $max = null; $usedIn = array();
    foreach ($lines as $l) { $by[(string)$l['account']][] = $l; $d = (string)$l['date']; if ($min === null || $d < $min) $min = $d; if ($max === null || $d > $max) $max = $d; }
    foreach ($M as $m) if ($m['side'] === 'in') $usedIn[$m['id']] = 1;
    foreach ($lines as $l) {
        $lid = (int)$l['id']; $out = (int)$l['out_amt'] > 0; $amt = $out ? (int)$l['out_amt'] : (int)$l['in_amt']; $what = $l['date'] . ' ' . ($out ? '出金 ' : '入金 ') . sk_yen($amt) . ((string)$l['account'] !== '' ? '（' . $l['account'] . '）' : '');
        if (isset($M[$lid])) { $m = $M[$lid]; $r = $m['side'] === 'in' ? $I[$m['id']] : $E[$m['id']];
            if ((int)$r['amount'] !== $amt) $add('B05', array($lid), $m['side'] === 'in' ? array($m['id']) : array(), $m['side'] === 'ex' ? array($m['id']) : array(), (string)$l['summary'], $what . '。付けた帳簿の行は ' . $r['date'] . ' ' . sk_yen((int)$r['amount']) . '（差 ' . sk_yen(abs($amt - (int)$r['amount'])) . '）。振込手数料なら、手数料の行が帳簿にあるかを確かめます。');
            continue; }
        if ((string)($l['skip'] ?? '') !== '') continue;
        $add($out ? 'B01' : 'B02', array($lid), array(), array(), (string)$l['summary'], $what . '。' . ($out ? '帳簿に入れていない支出か、金額・日付の違う行かを確かめます。' : '帳簿に入れていない収入か、金額・日付の違う行かを確かめます。'));
    }
    foreach ($ins as $r) { if ((string)$r['method'] !== 'furikomi' || isset($usedIn[(int)$r['id']]) || (string)$r['date'] < $min || (string)$r['date'] > $max) continue;
        $add('B03', array(), array($r['id']), array(), (string)$r['name'], $r['date'] . ' ' . sk_yen((int)$r['amount']) . '。入れた明細（' . $min . ' 〜 ' . $max . '）に、同じ金額で日付の近い入金がありません。受け方・金額・日付か、ほかの口座に入っていないかを確かめます。'); }
    $end = 0; $endOk = true;
    foreach ($by as $acc => $ls) { $name = $acc !== '' ? $acc : '口座';
        foreach (sk_kz_chain($ls) as $c) { $l = array_values($ls)[$c['i']]; $add('B04', array($l['id']), array(), array(), $name, $l['date'] . ' の行。前の行からの計算では ' . sk_yen($c['want']) . '、明細の残高は ' . sk_yen($c['got']) . '（差 ' . sk_yen(abs($c['want'] - $c['got'])) . '）。この前に、入れていない明細がないかを確かめます。'); }
        $last = $ls[count($ls) - 1]; if ((string)$last['balance'] === '' || substr((string)$last['date'], 5, 2) !== '12') $endOk = false; else $end += (int)$last['balance']; }
    if ($endOk && (string)($book['bank_end'] ?? '') !== '' && $end !== (int)$book['bank_end'])
        $add('B06', array(), array(), array(), '', '入れた明細（' . count($by) . ' 口座）の12月の最後の残高の合計は ' . sk_yen($end) . '、帳簿の「年末の預金」は ' . sk_yen((int)$book['bank_end']) . '（差 ' . sk_yen(abs($end - (int)$book['bank_end'])) . '）。入れていない口座・定期預金がないか、12月の末日までの明細かを確かめます。');
    return $F;
}
