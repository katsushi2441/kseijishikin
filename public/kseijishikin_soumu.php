<?php
/**
 * Kurage 政治資金台帳：総務省の「収支報告書作成ソフト」が取り込める形（XML・Shift_JIS）で、帳簿を書き出す。
 * ここは決まりだけ（画面も DB も通信も使わない。試験は tests/logic_cli.php）。
 * 形は、作成ソフト（Excel 版・VERSION 20251001）が「XMLデータ作成」で書き出すファイルと同じ並び（BOOK / HEAD / SYUUSHI_UMU_FLG / SYUUSHI07_01〜20 …）。
 * 中身の選び方（年間5万円を超える寄附・明細を書く支出など）は、様式の画面（kseijishikin_houkoku.php）と同じ決まりを使う。
 * 作成ソフトに取り込んで、項目チェックをして、提出用のデータを作るのは、作成ソフトの側。ここから直接は提出できない。
 */
declare(strict_types=1);

const SK_SM_VERSION = '20251001';   // 作成ソフトの版（HEAD/VERSION）。作成ソフトは 20070301 以下を取り込まない
const SK_SM_CHOUBO = '20081001';   // 作成ソフトが書き出す XML に入っている、会計帳簿の側の版の番号（そのまま書く）
const SK_SM_APP = '収支報告書作成ソフト〔Kurage 政治資金台帳〕';   // 作成ソフトは「収支報告書」を含む名前だけを取り込む。〔〕の中が、取り込むときの確かめの画面に出る

/** 2026-05-14 → R8/5/14（作成ソフトの和暦の書き方 ge/m/d）。空・読めない日付は空。 */
function sk_sm_date(string $s): string
{
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m)) return '';
    $y = (int)$m[1]; $md = $m[2] . $m[3];
    if ($y > 2019 || ($y === 2019 && $md >= '0501')) return 'R' . ($y - 2018) . '/' . (int)$m[2] . '/' . (int)$m[3];
    if ($y > 1989 || ($y === 1989 && $md >= '0108')) return 'H' . ($y - 1988) . '/' . (int)$m[2] . '/' . (int)$m[3];
    return '';
}
/** 氏名を、姓と名に分ける（はじめの空白で分ける）。空白が無ければ、全部を姓に入れる。 */
function sk_sm_name(string $s): array
{
    $s = trim((string)preg_replace('/[\s\x{3000}]+/u', ' ', $s)); if ($s === '') return array('', '');
    $p = explode(' ', $s, 2); return array($p[0], isset($p[1]) ? str_replace(' ', '', $p[1]) : '');
}
/** 「衆議院議員見本県第1区選挙区（現職）」→ [名称, 区分]。区分は 1 = 現職・4 = 候補者等。かっこ書きが無ければ区分は空。 */
function sk_sm_shoku(string $s): array
{
    $s = trim($s); if (!preg_match('/^(.*?)\s*[（(]\s*(現職|候補者等|候補者となろうとする者|候補者)\s*[）)]\s*$/u', $s, $m)) return array($s, '');
    return array(trim($m[1]), $m[2] === '現職' ? '1' : '4');
}
/** 事務担当者の欄（1行に1人。氏名と電話）→ [[姓, 名, 電話], ...]（3人まで）。 */
function sk_sm_tanto(string $s): array
{
    $o = array();
    foreach (preg_split('/\R/u', $s) ?: array() as $line) { $line = trim(mb_convert_kana($line, 'as', 'UTF-8')); if ($line === '') continue; $tel = '';
        if (preg_match('/^(.*?)[\s:：(]*((?:0|\+)[\d\-]{8,})\)?$/u', $line, $m)) { $line = $m[1]; $tel = $m[2]; }
        [$a, $b] = sk_sm_name($line); $o[] = array($a, $b, $tel); }
    return array_slice($o, 0, 3);
}
/** XML に書く文字にする（改行・制御文字を落とし、& < > を書き換える）。 */
function sk_sm_text($v): string { return htmlspecialchars(trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)$v)), ENT_XML1 | ENT_NOQUOTES, 'UTF-8'); }
/** 同一の者ごとにまとめた行を、作成ソフトの行（明細・小計）にする。2行以上の者には（小計）の行を付ける。 */
function sk_sm_grouped(array $groups, callable $row, string $nameTag, array $tags): array
{
    $o = array(); $seq = 0;
    foreach ($groups as $rs) { $seq++; $sum = 0;
        foreach ($rs as $r) { $sum += (int)$r['amount']; $o[] = $row($r) + array('SEQ_NO' => $seq, 'ROWKBN' => 0); }
        if (count($rs) > 1) { $x = array_fill_keys($tags, ''); $x[$nameTag] = '（小計）'; $x['KINGAKU'] = $sum; $x['SEQ_NO'] = $seq; $x['ROWKBN'] = 1; if (in_array('ZEIGAKUKOUJYO', $tags, true)) $x['ZEIGAKUKOUJYO'] = 0; $o[] = $x; } }
    return $o;
}

/** 様式の有無の印（51桁）→ 中身のある様式の名前。 */
function sk_soumu_forms(string $umu): array
{
    $m = array(1 => 'その1', 2 => 'その2', 3 => 'その3', 4 => 'その4', 5 => 'その5', 6 => 'その6', 7 => 'その7', 8 => 'その7', 9 => 'その7', 10 => 'その8', 11 => 'その8', 12 => 'その8', 13 => 'その9', 14 => 'その10', 15 => 'その11', 16 => 'その11', 17 => 'その11', 18 => 'その12', 19 => 'その12', 20 => 'その12', 21 => 'その13', 22 => 'その14', 23 => 'その14', 24 => 'その14', 34 => 'その16', 35 => 'その17', 48 => 'その19', 49 => 'その20');
    for ($i = 25; $i <= 33; $i++) $m[$i] = 'その15'; for ($i = 36; $i <= 47; $i++) $m[$i] = 'その18'; ksort($m); $o = array();
    foreach ($m as $i => $n) if (($umu[$i - 1] ?? '0') === '1') $o[$n] = 1;
    return array_keys($o);
}

/**
 * 作成ソフト用の XML を作る。
 * 戻り値: ['xml' => Shift_JIS の XML, 'warn' => 作成ソフトで直すこと・入っていないこと, 'umu' => 様式の有無の印（51桁）, 'rows' => 明細の行の数]
 */
function sk_soumu_xml(array $book, array $ins, array $exs, array $parties, array $assets): array
{
    $kind = (string)$book['org_kind']; $L = sk_limits($kind); $t = sk_totals($book, $ins, $exs); $ek = sk_ex_kinds(); $warn = array(); $nrows = 0;
    $isParty = $kind === 'party' || $kind === 'shikin'; $sum = fn(array $rows) => array_sum(array_map(fn($r) => (int)$r['amount'], $rows));
    $c = fn(string $k) => trim((string)($book[$k] ?? '')); $U = array_fill(1, 51, '0'); $out = array();
    // ---- 書き方の道具
    $put = function (int $lv, string $s) use (&$out): void { $out[] = str_repeat("\t", $lv) . $s; };
    $el = function (int $lv, string $tag, $v) use ($put): void { $put($lv, '<' . $tag . '>' . sk_sm_text($v) . '</' . $tag . '>'); };
    $rowsOut = function (int $lv, array $rows, array $tags) use ($put, $el, &$nrows): void { $n = 0; foreach ($rows as $r) { $n++; $nrows++; $put($lv, '<ROW>'); $el($lv + 1, 'ICHIREN_NO', $n); foreach ($tags as $tg) $el($lv + 1, $tg, $r[$tg] ?? ''); $put($lv, '</ROW>'); } };
    /** 1枚だけの様式: <NAME><SHEET> 合計など + 行 </SHEET></NAME> */
    $simple = function (string $name, array $top, array $rows, array $tags) use ($put, $el, $rowsOut): void { $put(1, "<$name>"); $put(2, '<SHEET>'); foreach ($top as $k => $v) $el(3, $k, $v); $rowsOut(3, $rows, $tags); $put(2, '</SHEET>'); $put(1, "</$name>"); };
    /** 区分のある様式: <NAME><KUBUNn><SHEET>…</SHEET>（費目・パーティーごとに何枚でも）</KUBUNn></NAME>。$kubuns = [n => [[top, rows], ...]] */
    $multi = function (string $name, array $kubuns, array $tags) use ($put, $el, $rowsOut): void { $put(1, "<$name>");
        foreach ($kubuns as $n => $sheets) { $put(2, "<KUBUN$n>"); foreach ($sheets as [$top, $rows]) { $put(3, '<SHEET>'); foreach ($top as $k => $v) $el(4, $k, $v); $rowsOut(4, $rows, $tags); $put(3, '</SHEET>'); } $put(2, "</KUBUN$n>"); }
        $put(1, "</$name>"); };

    // ---- その1（表紙）
    [$dai1, $dai2] = sk_sm_name($c('rep')); [$kai1, $kai2] = sk_sm_name($c('kaikei')); $tn = sk_sm_tanto($c('tanto')) + array(array('', '', ''), array('', '', ''), array('', '', ''));
    foreach (array('代表者' => array($c('rep'), $dai2), '会計責任者' => array($c('kaikei'), $kai2)) as $l => [$full, $mei]) if ($full !== '' && $mei === '') $warn[] = $l . 'の氏名に、姓と名の間の空白がありません（作成ソフトは姓と名を分けて持ちます。いまは全部を姓に入れています）。';
    foreach (array('rep' => '代表者の氏名', 'kaikei' => '会計責任者の氏名', 'office' => '主たる事務所の所在地', 'kana' => '団体の名前のふりがな') as $k => $l) if ($c($k) === '') $warn[] = '表紙の「' . $l . '」が入っていません（「表紙の事項」で入れるか、作成ソフトで入れます）。';
    $kbn = array('seito' => '01', 'shibu' => '02', 'shikin' => '03', 'p18' => '04', 'other' => '05', 'other_shibu' => '06')[$c('c_kubun')] ?? ''; if ($kbn === '') $warn[] = '表紙の「政治団体の区分」が入っていません。';
    if ($kbn === '04') $warn[] = '政治資金規正法第18条の2第1項の政治団体（特定パーティー開催団体）の報告書は、この書き出しに入りません（パーティーの開催日などは作成ソフトで入れます）。';
    $area = array('wide' => '1', 'pref' => '2')[$c('c_area')] ?? ''; if ($area === '') $warn[] = '表紙の「活動区域の区分」が入っていません。';
    $kanri = $c('c_kanri') === 'ari'; [$ksNm, $ksKb] = $kanri ? sk_sm_shoku($c('c_kanri_shoku')) : array('', ''); [$kt1, $kt2] = $kanri ? sk_sm_name($c('c_kanri_name')) : array('', '');
    if ($kanri && $ksKb === '') $warn[] = '資金管理団体の「公職の種類」に、（現職）か（候補者等）のかっこ書きがありません（作成ソフトで「現職・候補者等の別」を選びます）。';
    $gk = array('k1' => '1', 'k2' => '2', 'k3' => '4')[$c('c_kokkai')] ?? '0'; $giin = $gk !== '0';
    if ($c('c_kokkai') === 'k4') $warn[] = '「国会議員関係政治団体とみなされる政治団体」（法 第19条の16の3）の区分は、作成ソフトの区分に当てはめていません（作成ソフトで選びます）。';
    [$g1, $g2] = $giin ? sk_sm_name($c('c_kokkai_name')) : array('', ''); $gs = $giin ? $c('c_kokkai_shoku') : ''; [, $gKb] = sk_sm_shoku($gs);
    $gNm = str_contains($gs, '衆議院') ? '1' : (str_contains($gs, '参議院') ? '2' : '');
    if ($giin && ($gNm === '' || $gKb === '')) $warn[] = '国会議員関係政治団体の「公職の種類等」から、衆議院議員・参議院議員の別か、（現職）・（候補者等）の別を読み取れません（作成ソフトで選びます）。';
    $s1 = array('HOUKOKU_NEN' => (string)$book['year'], 'KAISAI_DT' => '', 'DANTAI_NM' => (string)$book['org_name'], 'DANTAI_KANA' => $c('kana'), 'JIM_ADR' => $c('office'), 'JIM_APA_ADR' => '',
        'DAI_NM1' => $dai1, 'DAI_NM2' => $dai2, 'KAI_NM1' => $kai1, 'KAI_NM2' => $kai2);
    foreach (array(1, 2, 3) as $i) { $s1["TANTOU{$i}_NM1"] = $tn[$i - 1][0]; $s1["TANTOU{$i}_NM2"] = $tn[$i - 1][1]; $s1["TANTOU{$i}_TEL"] = $tn[$i - 1][2]; }
    $s1 += array('DANTAI_KBN' => $kbn, 'KATU_KUKI' => $area, 'SIKIN_UMU' => $kanri ? '1' : '0', 'KOSYOKU_NM' => $ksNm, 'KOSYOKU_KBN' => $ksKb, 'SIKIN_TODOKE_NM1' => $kt1, 'SIKIN_TODOKE_NM2' => $kt2,
        'SIKIN_KIKAN1' => $kanri ? sk_sm_date($c('c_kanri_from')) : '', 'SIKIN_KIKAN2' => $kanri ? sk_sm_date($c('c_kanri_to')) : '', 'SIKIN_KIKAN_FUKUSU' => '', 'GIIN_DANTAI_KBN' => $gk,
        'GIIN1_KOSYOKU_NM_1' => $g1, 'GIIN1_KOSYOKU_NM_2' => $g2, 'GIIN1_KOSYOKU_NM' => $gNm, 'GIIN1_KOSYOKU_KBN' => $giin ? $gKb : '', 'GIIN_KIKAN1' => $giin ? sk_sm_date($c('c_kokkai_from')) : '', 'GIIN_KIKAN2' => $giin ? sk_sm_date($c('c_kokkai_to')) : '', 'GIIN_KIKAN_FUKUSU' => '');
    foreach (array(2, 3) as $i) $s1 += array("GIIN{$i}_KOSYOKU_NM_1" => '', "GIIN{$i}_KOSYOKU_NM_2" => '', "GIIN{$i}_KOSYOKU_NM" => '', "GIIN{$i}_KOSYOKU_KBN" => '');
    $U[1] = '1';

    // ---- その2（総括表）・その7（寄附の内訳）・その9（政党匿名寄附）
    $tokumei = array_values(array_filter($ins, fn($r) => sk_is_kifu((string)$r['kind']) && (string)$r['special'] === 'gaito' && $isParty)); $tid = array_flip(array_column($tokumei, 'id'));
    $kifu = array('kifu_kojin' => array(), 'kifu_hojin' => array(), 'kifu_seiji' => array()); foreach ($ins as $r) if (isset($kifu[$r['kind']]) && !isset($tid[$r['id']])) $kifu[$r['kind']][] = $r;
    $kTok = $sum(array_filter($kifu['kifu_kojin'], fn($r) => (string)$r['special'] === 'self')); $kSub = $sum($kifu['kifu_kojin']) + $sum($kifu['kifu_hojin']) + $sum($kifu['kifu_seiji']); $kAnon = $sum($tokumei);
    $cnt = $c('kaihi_count'); if ($t['in']['kaihi'] > 0 && $cnt === '') $warn[] = '党費・会費を納めた人の数（員数）が入っていません。';
    $s2 = array('SYUNYU_SGK' => $t['in_total'], 'ZENNEN_KKS_GK' => $t['carry_in'], 'HONNEN_SYUNYU_GK' => $t['in_year'], 'SISYUTU_SGK' => $t['ex_total'], 'YOKUNEN_KKS_GK' => $t['carry_out'], 'KOJIN_FUTAN_KGK' => $t['in']['kaihi'], 'KOJIN_FUTAN_SU' => $cnt === '' ? '' : (int)$cnt,
        'KOJIN_KIFU_GK' => $sum($kifu['kifu_kojin']), 'KOJIN_KIFU_BIKOU' => '', 'TOKUTEI_KIFU_GK' => $kTok, 'TOKUTEI_KIFU_BIKOU' => '', 'HOJIN_KIFU_GK' => $sum($kifu['kifu_hojin']), 'HOJIN_KIFU_BIKOU' => '', 'SEIJI_KIFU_GK' => $sum($kifu['kifu_seiji']), 'SEIJI_KIFU_BIKOU' => '',
        'KIFU_SKEI_GK' => $kSub, 'KIFU_SKEI_BIKOU' => '', 'ATUSEN_GK' => 0, 'ATUSEN_BIKOU' => '', 'TOKUMEI_KIFU_GK' => $kAnon, 'TOKUMEI_KIFU_BIKOU' => '', 'KIFU_GKEI_GK' => $kSub + $kAnon, 'KIFU_GKEI_BIKOU' => '');
    $U[2] = '1';
    $t7 = array('KIFUSYA_NM', 'KINGAKU', 'DT', 'ADR', 'SYOKUGYO', 'BIKOU', 'SEQ_NO', 'ZEIGAKUKOUJYO', 'ROWKBN'); $k7 = array(); $i = 0;
    foreach ($kifu as $k => $all) { $i++; $by = array(); foreach ($all as $r) $by[sk_norm((string)$r['name'])][] = $r; $open = array(); $other = 0;
        foreach ($by as $n => $rs) { if ($n === '' || $sum($rs) <= $L['kifu_open']) $other += $sum($rs); else $open[] = $rs; }
        $rows = sk_sm_grouped($open, function (array $r) use ($kind): array { $sp = (string)$r['special'];
            return array('KIFUSYA_NM' => ($sp === 'self' ? '(特)' : '') . $r['name'], 'KINGAKU' => (int)$r['amount'], 'DT' => sk_sm_date((string)$r['date']), 'ADR' => $r['address'], 'SYOKUGYO' => $r['job'],
                'BIKOU' => $sp === 'izou' ? '遺贈' : ($sp === 'jojo' ? '上場・外資50％超' : ($sp === 'kokkai' && !in_array($kind, array('kokkai', 'party', 'shikin'), true) ? '国会議員関係政治団体' : '')), 'ZEIGAKUKOUJYO' => 0); }, 'KIFUSYA_NM', $t7);
        $k7[$i] = array(array(array('KINGAKU_GK' => $sum($all), 'SONOTA_GK' => $all ? $other : ''), $rows)); if ($all) $U[6 + $i] = '1'; }
    if ($kSub > 0) $warn[] = '寄附金控除のための書類（寄附金（税額）控除のための書類）の要・不要は、全部「不要」で書き出しています。要るものは、作成ソフトで「必要」にします。';
    $g = array(); foreach ($tokumei as $r) { $key = $r['date'] . "\0" . trim((string)$r['summary']); $g[$key] = ($g[$key] ?? 0) + (int)$r['amount']; }
    $r9 = array(); foreach ($g as $key => $a) { [$d, $place] = explode("\0", $key); $r9[] = array('BASYO' => $place, 'KINGAKU' => $a, 'DT' => sk_sm_date($d), 'BIKOU' => ''); if ($place === '') $warn['tokumei'] = '政党匿名寄附で、受けた場所（摘要の欄）が入っていない行があります。'; }
    if ($r9) $U[13] = '1';

    // ---- その3〜その6
    $pt = array(); foreach ($parties as $p) $pt[(int)$p['id']] = $p; $psum = array(); $prow = array(); $r3 = array();
    foreach ($ins as $r) if ((string)$r['kind'] === 'party') { $pid = (int)$r['party_id']; $psum[$pid] = ($psum[$pid] ?? 0) + (int)$r['amount']; $prow[$pid][] = $r; }
    foreach ($psum as $pid => $a) { $p = $pt[$pid] ?? null; if (!$p) { $warn['noparty'] = 'パーティーが選ばれていない対価の行があります（「事業による収入」には入れていますが、名称がありません）。'; $p = array('name' => '', 'held_on' => '', 'place' => '', 'joint' => ''); }
        $r3[] = array('GIGYOU_SYURUI' => $p['name'] . ' 開催事業', 'KINGAKU' => $a, 'BIKOU' => trim(((string)$p['held_on'] !== '' ? sk_wareki((string)$p['held_on']) . '開催　' : '') . $p['place'] . (trim((string)($p['joint'] ?? '')) !== '' ? '　' . $p['joint'] . 'と共同で開催' : ''))); }
    $j = array(); foreach ($ins as $r) if ((string)$r['kind'] === 'jigyo') { $k = trim((string)$r['summary']); if ($k === '') $warn['jigyo'] = '事業による収入で、事業の種類（摘要の欄）が入っていない行があります。'; $j[$k] = ($j[$k] ?? 0) + (int)$r['amount']; }
    foreach ($j as $k => $a) $r3[] = array('GIGYOU_SYURUI' => $k, 'KINGAKU' => $a, 'BIKOU' => ''); if ($r3) $U[3] = '1';
    $g = array(); foreach ($ins as $r) if ((string)$r['kind'] === 'kariire') { $k = trim((string)$r['name']); if ($k === '') $warn['kariire'] = '借入金で、借入先が入っていない行があります。'; $g[$k] = ($g[$k] ?? 0) + (int)$r['amount']; }
    $r4 = array(); foreach ($g as $k => $a) $r4[] = array('KARIIRESAKI' => $k, 'KINGAKU' => $a, 'BIKOU' => ''); if ($r4) $U[4] = '1';
    $r5 = array(); foreach ($ins as $r) if ((string)$r['kind'] === 'kofukin') $r5[] = array('HONSIBU_NM' => $r['name'], 'KINGAKU' => (int)$r['amount'], 'DT' => sk_sm_date((string)$r['date']), 'JIMU_ADR' => $r['address'], 'BIKOU' => ''); if ($r5) $U[5] = '1';
    $r6 = array(); $small = 0; foreach ($ins as $r) if ((string)$r['kind'] === 'sonota') { if ((int)$r['amount'] >= $L['sonota_open']) $r6[] = array('TEKIYOU' => $r['summary'], 'KINGAKU' => (int)$r['amount'], 'BIKOU' => sk_wareki((string)$r['date'])); else $small += (int)$r['amount']; }
    if ($t['in']['sonota'] > 0) $U[6] = '1';

    // ---- その10・その11（パーティー）
    $r10 = array(); foreach ($psum as $pid => $a) if ($a >= $L['party_special'] && isset($pt[$pid])) { $p = $pt[$pid]; $n = trim((string)($p['payers'] ?? '')); if ($n === '') $warn[] = '特定パーティー「' . $p['name'] . '」の、対価の支払をした者の数が入っていません。';
        $r10[] = array('PATYI_NM' => $p['name'], 'KINGAKU' => $a, 'SHIHARAI_SU' => $n === '' ? '' : (int)$n, 'KAISAI_DT' => sk_sm_date((string)$p['held_on']), 'KAISAI_BASYO' => $p['place'], 'BIKOU' => trim((string)($p['joint'] ?? '')) !== '' ? $p['joint'] . 'と共同で開催' : ''); }
    if ($r10) $U[14] = '1';
    $t11 = array('NM', 'KINGAKU', 'DT', 'ADR', 'SYOKUGYO', 'BIKOU', 'SEQ_NO', 'ROWKBN'); $k11 = array(1 => array(), 2 => array(), 3 => array()); $noType = 0; $tyNo = array('kojin' => 1, 'hojin' => 2, 'seiji' => 3);
    foreach ($prow as $pid => $prs) { if (!isset($pt[$pid])) continue; $p = $pt[$pid]; $open = (string)$p['held_on'] >= $L['party_new_from'] ? $L['party_open_new'] : $L['party_open_old'];
        $by = array(); foreach ($prs as $r) $by[sk_norm((string)$r['name'])][] = $r; $per = array();
        foreach ($by as $n => $rs) if ($n !== '' && $sum($rs) > $open) { $ty = (string)($rs[0]['ptype'] ?? ''); if (!isset($tyNo[$ty])) { $noType += count($rs); continue; } $per[$tyNo[$ty]][] = $rs; }
        foreach ($per as $no => $groups) { $rows = sk_sm_grouped($groups, fn(array $r) => array('NM' => $r['name'], 'KINGAKU' => (int)$r['amount'], 'DT' => sk_sm_date((string)$r['date']), 'ADR' => $r['address'], 'SYOKUGYO' => $r['job'], 'BIKOU' => ''), 'NM', $t11);
            $k11[$no][] = array(array('PATYI_NM' => $p['name'], 'SORT_NO' => '', 'KINGAKU_GK' => array_sum(array_map(fn($x) => (int)$x['ROWKBN'] === 0 ? (int)$x['KINGAKU'] : 0, $rows))), $rows); $U[14 + $no] = '1'; } }
    if ($noType) $warn[] = '氏名などを書くパーティーの対価で、支払をした者の区分（個人・法人その他の団体・政治団体）が入っていない行が ' . $noType . ' 行あります。この行は XML に入れていません。';
    foreach ($k11 as $no => $x) if (!$x) $k11[$no] = array(array(array('PATYI_NM' => '', 'SORT_NO' => '', 'KINGAKU_GK' => 0), array()));

    // ---- その13（支出の総括表）
    $kofu = array(); $js = array_fill_keys(array_keys(sk_jsubs()), 0); $jsK = $js; $noJ = 0; $jOf = fn(array $r) => isset($js[(string)($r['jsub'] ?? '')]) ? (string)$r['jsub'] : 'other';
    foreach ($exs as $r) { $isK = (string)($r['kofu'] ?? '') === '1'; if ($isK) $kofu[$r['kind']] = ($kofu[$r['kind']] ?? 0) + (int)$r['amount'];
        if ((string)$r['kind'] === 'jigyo') { if (!isset($js[(string)($r['jsub'] ?? '')])) $noJ++; $js[$jOf($r)] += (int)$r['amount']; if ($isK) $jsK[$jOf($r)] += (int)$r['amount']; } }
    if ($noJ) $warn[] = '機関紙誌の発行その他の事業費で、区分が入っていない行が ' . $noJ . ' 行あります（「その他の事業費」に入れています）。';
    $kf = fn(string $k) => isset($kofu[$k]) ? $kofu[$k] : ''; $s13 = array();
    foreach (array('JINKENHI' => 'jinken', 'KOUNETU' => 'kounetsu', 'BIHIN' => 'bihin', 'JIMUSYO' => 'jimusho') as $tg => $k) $s13 += array($tg . '_GK' => $t['ex'][$k], $tg . '_KOUFU' => $kf($k), $tg . '_BIKOU' => '');
    $kk = 0; foreach (array('jinken', 'kounetsu', 'bihin', 'jimusho') as $k) $kk += (int)($kofu[$k] ?? 0); $ks = 0; foreach (array('soshiki', 'senkyo', 'jigyo', 'chosa', 'kifu', 'sonota') as $k) $ks += (int)($kofu[$k] ?? 0);
    $s13 += array('KEIHI_SKEI_GK' => $t['keijo'], 'KEIHI_SKEI_KOUFU' => $kk, 'KEIHI_SKEI_BIKOU' => '', 'SOSIKI_GK' => $t['ex']['soshiki'], 'SOSIKI_KOUFU' => $kf('soshiki'), 'SOSIKI_BIKOU' => '', 'SENKYO_GK' => $t['ex']['senkyo'], 'SENKYO_KOUFU' => $kf('senkyo'), 'SENKYO_BIKOU' => '',
        'SONOTA_JIGYO_GK' => $t['ex']['jigyo'], 'SONOTA_JIGYO_KOUFU' => (int)($kofu['jigyo'] ?? 0), 'SONOTA_JIGYO_BIKOU' => '');   // SONOTA_JIGYO は「機関紙誌の発行その他の事業費」の計（ア〜エの合計）
    foreach (array('HAKKOU_JIGYO' => 'kikanshi', 'SENDEN' => 'senden', 'KAISAI' => 'party', 'SONOTA' => 'other') as $tg => $x) $s13 += array($tg . '_GK' => $js[$x], $tg . '_KOUFU' => $jsK[$x] ?: '', $tg . '_BIKOU' => '');
    foreach (array('CYOUSA' => 'chosa', 'KIFU' => 'kifu', 'SONOTA_KEIHI' => 'sonota') as $tg => $k) $s13 += array($tg . '_GK' => $t['ex'][$k], $tg . '_KOUFU' => $kf($k), $tg . '_BIKOU' => '');
    $s13 += array('KATUDOU_SKEI_GK' => $t['seiji'], 'KATUDOU_SKEI_KOUFU' => $ks, 'KATUDOU_SKEI_BIKOU' => '', 'GKEI_GK' => $t['ex_total']); $U[21] = '1';

    // ---- その14・その15・その16（支出の内訳）
    $tEx = array('MOKUTEKI', 'KINGAKU', 'DT', 'NM', 'ADR', 'BIKOU', 'RYOUSYU', 'KOUFUKIN');
    $exRow = fn(array $r) => array('MOKUTEKI' => $r['purpose'], 'KINGAKU' => (int)$r['amount'], 'DT' => sk_sm_date((string)$r['date']), 'NM' => $r['payee'], 'ADR' => $r['payee_address'], 'BIKOU' => '',
        'RYOUSYU' => (string)$r['receipt'] === 'nanshi' ? 1 : ((string)$r['receipt'] === 'furikomi' ? 2 : 0), 'KOUFUKIN' => (string)($r['kofu'] ?? '') === '1' ? 1 : 0);
    $split = function (array $rs) use ($exRow, $kind): array { $rows = array(); $other = 0; foreach ($rs as $r) { if (sk_needs_detail($r, $kind)) $rows[] = $exRow($r); else $other += (int)$r['amount']; } return array($rows, $other); };
    $k14 = array(); $i = 0; $nanshi = 0;
    foreach (array('kounetsu', 'bihin', 'jimusho') as $k) { $i++; $rs = $L['detail_all_but_jinken'] ? array_values(array_filter($exs, fn($r) => (string)$r['kind'] === $k)) : array(); [$rows, $other] = $split($rs);
        $k14[$i] = array(array(array('KINGAKU_GK' => $sum($rs), 'SONOTA_GK' => $rs ? $other : ''), $rows)); if ($rs) $U[21 + $i] = '1'; foreach ($rows as $x) if ($x['RYOUSYU'] === 1) $nanshi++; }
    $kNo = array('soshiki' => 1, 'senkyo' => 2, 'kikanshi' => 3, 'senden' => 4, 'party' => 5, 'other' => 6, 'chosa' => 7, 'kifu' => 8, 'sonota' => 9); $grp = array_fill(1, 9, array()); $noSub = 0;
    foreach ($exs as $r) { $k = (string)$r['kind']; if (!isset($ek[$k]) || $ek[$k][1]) continue; $no = $kNo[$k === 'jigyo' ? $jOf($r) : $k]; $sub = trim((string)($r['sub'] ?? '')); if ($sub === '' && sk_needs_detail($r, $kind)) $noSub++; $grp[$no][$sub][] = $r; }
    if ($noSub) $warn[] = '明細を書く政治活動費で、費目が入っていない行が ' . $noSub . ' 行あります（XML では費目が空の1枚にまとめています）。';
    $k15 = array(); foreach ($grp as $no => $subs) { $k15[$no] = array(); ksort($subs);
        foreach ($subs as $sub => $rs) { [$rows, $other] = $split($rs); $k15[$no][] = array(array('HIMOKU' => $sub, 'KINGAKU_GK' => $sum($rs), 'SONOTA_GK' => $other), $rows); foreach ($rows as $x) if ($x['RYOUSYU'] === 1) $nanshi++; }
        if ($k15[$no]) $U[24 + $no] = '1'; else $k15[$no][] = array(array('HIMOKU' => '', 'KINGAKU_GK' => 0, 'SONOTA_GK' => ''), array()); }
    if ($nanshi) $warn[] = '領収書等を徴し難かった支出が ' . $nanshi . ' 行あります。「領収書等を徴し難かった支出の明細書」は、作成ソフトで作ります（事情は、帳簿のメモを見て入れます）。';
    $r16 = array(); foreach ($exs as $r) if ((string)($r['kofu'] ?? '') === '1') $r16[] = array('SHISYUTU_KMK' => $ek[$r['kind']][0] ?? '', 'KINGAKU' => (int)$r['amount'], 'DT' => sk_sm_date((string)$r['date']), 'HONSIBU_NM' => $r['payee'], 'JIMU_ADR' => $r['payee_address'], 'BIKOU' => ''); if ($r16) $U[34] = '1';

    // ---- その17・その18（資産等）
    $have = array(); foreach ($assets as $a) $have[(string)$a['kind']][] = $a; $s17 = array(); $k18 = array(); $i = 0;
    foreach (array('tochi' => 'TOCHI', 'tatemono' => 'TATEMONO', 'chijoken' => 'SYAKUCHI', 'dosan' => 'DOUSAN', 'yokin' => 'YOKIN', 'shintaku' => 'SINTAKU', 'yuka' => 'SYOUKEN', 'shusshi' => 'SYUSSI', 'kashitsuke' => 'KASITUKE', 'shikikin' => 'SIKIKIN', 'shisetsu' => 'SISETURIYOU', 'kariire' => 'KARIIRE') as $k => $tg) { $i++;
        $s17 += array($tg . '_UMU' => isset($have[$k]) ? '1' : '0', $tg . '_BIKOU' => ''); $rows = array(); foreach ($have[$k] ?? array() as $a) $rows[] = array('TEKIYOU' => $a['summary'], 'KINGAKU' => (int)$a['amount'], 'DT' => sk_sm_date((string)$a['date']), 'BIKOU' => $a['note']);
        $k18[$i] = array(array(array(), $rows)); if ($rows) $U[35 + $i] = '1'; }
    $U[35] = '1'; $U[49] = '1';
    if ($kanri && (isset($have['tochi']) || isset($have['tatemono']) || isset($have['chijoken']))) $warn[] = '不動産の利用の現況（その19）は、この書き出しに入りません（作成ソフトで入れます）。';

    // ---- 書く（並びは、作成ソフトが書き出す順）
    $put(0, '<?xml version="1.0" encoding="Shift_JIS"?>'); $put(0, '<BOOK>');
    $put(1, '<HEAD>'); $el(2, 'VERSION', SK_SM_VERSION); $el(2, 'APP', SK_SM_APP); $el(2, 'FILE_FORMAT_NO', '1'); $el(2, 'KOKUJI_APP_FLG', '0'); $el(2, 'CHOUBO_APP_VER', SK_SM_CHOUBO); $put(1, '</HEAD>');
    $put(1, '<SYUUSHI_UMU_FLG>'); $el(2, 'SYUUSHI_UMU', implode('', $U)); $put(1, '</SYUUSHI_UMU_FLG>');
    $simple('SYUUSHI07_01', $s1, array(), array()); $simple('SYUUSHI07_02', $s2, array(), array());
    $simple('SYUUSHI07_03', array('KINGAKU_GK' => $t['in']['party'] + $t['in']['jigyo']), $r3, array('GIGYOU_SYURUI', 'KINGAKU', 'BIKOU'));
    $simple('SYUUSHI07_04', array('KINGAKU_GK' => $t['in']['kariire']), $r4, array('KARIIRESAKI', 'KINGAKU', 'BIKOU'));
    $simple('SYUUSHI07_05', array('KINGAKU_GK' => $t['in']['kofukin']), $r5, array('HONSIBU_NM', 'KINGAKU', 'DT', 'JIMU_ADR', 'BIKOU'));
    $simple('SYUUSHI07_06', array('KINGAKU_GK' => $t['in']['sonota'], 'MIMAN_GK' => $t['in']['sonota'] > 0 ? $small : ''), $r6, array('TEKIYOU', 'KINGAKU', 'BIKOU'));
    $multi('SYUUSHI07_07', $k7, $t7);
    $empty3 = fn(array $top) => array(1 => array(array($top, array())), 2 => array(array($top, array())), 3 => array(array($top, array())));
    $multi('SYUUSHI07_08', $empty3(array('KINGAKU_GK' => 0, 'SONOTA_GK' => '')), array());
    $simple('SYUUSHI07_09', array('KINGAKU_GK' => $kAnon), $r9, array('BASYO', 'KINGAKU', 'DT', 'BIKOU'));
    $simple('SYUUSHI07_10', array('KINGAKU_GK' => array_sum(array_column($r10, 'KINGAKU'))), $r10, array('PATYI_NM', 'KINGAKU', 'SHIHARAI_SU', 'KAISAI_DT', 'KAISAI_BASYO', 'BIKOU'));
    $multi('SYUUSHI07_11', $k11, $t11); $multi('SYUUSHI07_12', $empty3(array('PATYI_NM' => '', 'SORT_NO' => '', 'KINGAKU_GK' => 0)), array());
    $simple('SYUUSHI07_13', $s13, array(), array()); $multi('SYUUSHI07_14', $k14, $tEx); $multi('SYUUSHI07_15', $k15, $tEx);
    $simple('SYUUSHI07_16', array('KINGAKU_GK' => array_sum(array_column($r16, 'KINGAKU'))), $r16, array('SHISYUTU_KMK', 'KINGAKU', 'DT', 'HONSIBU_NM', 'JIMU_ADR', 'BIKOU'));
    $simple('SYUUSHI07_17', $s17, array(), array()); $multi('SYUUSHI07_18', $k18, array('TEKIYOU', 'KINGAKU', 'DT', 'BIKOU'));
    $simple('SYUUSHI07_19', array('KUBUN' => '0'), array(), array());
    $simple('SYUUSHI07_20', array('RYOUSYU_UMU' => '0', 'KANSA_IKEN_UMU' => '0', 'KANSA_HOUKOKU_UMU' => '0', 'SENSEI_DT' => '', 'DANTAI_NM' => (string)$book['org_name'], 'KAI_NM1' => $kai1, 'KAI_NM2' => $kai2, 'DAI_NM1' => '', 'DAI_NM2' => ''), array(), array());
    $simple('SYUUSHI08', array(), array(), array()); $put(1, '<SYUUSHI08_02>'); $put(1, '</SYUUSHI08_02>');
    $put(1, '<SYUUSHI_KIFUKOUJYO>'); $put(2, '<SHEET>'); $el(3, 'KUBUN', '0'); $put(3, '<ZEI411713>'); $el(4, 'GIIN_NM', ''); $put(3, '</ZEI411713>'); $put(3, '<ZEI411714>'); $el(4, 'NM', ''); $el(4, 'SENKYO', ''); $el(4, 'DT', ''); $put(3, '</ZEI411714>'); $put(2, '</SHEET>'); $put(1, '</SYUUSHI_KIFUKOUJYO>');
    $put(0, '</BOOK>');
    $warn[] = '宣誓書（その20）の日付と、領収書等の写し・監査意見書・政治資金監査報告書の添付の有無は、作成ソフトで入れます。';
    $warn[] = '寄附・対価の支払のあつせんの内訳（その8・その12）、訂正の届出（第15号様式）、解散の届出（第16号様式）、寄附金控除のための団体の情報は、空で書き出しています。';
    $utf = implode("\n", $out) . "\n"; $sjis = mb_convert_encoding($utf, 'SJIS-win', 'UTF-8');
    if (mb_convert_encoding($sjis, 'UTF-8', 'SJIS-win') !== $utf) { $bad = array(); foreach (preg_split('//u', $utf, -1, PREG_SPLIT_NO_EMPTY) as $ch) if (strlen($ch) > 1 && mb_convert_encoding(mb_convert_encoding($ch, 'SJIS-win', 'UTF-8'), 'UTF-8', 'SJIS-win') !== $ch) $bad[$ch] = 1;
        $warn[] = 'Shift_JIS に無い文字があります：' . implode(' ', array_slice(array_keys($bad), 0, 20)) . '（XML では「?」になります。帳簿の字を直すか、作成ソフトで直します）。'; }
    return array('xml' => $sjis, 'warn' => array_values($warn), 'umu' => implode('', $U), 'rows' => $nrows);
}
