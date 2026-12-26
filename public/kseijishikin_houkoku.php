<?php
/**
 * Kurage 政治資金台帳：収支報告書の様式（政治資金規正法施行規則 別記第14号様式）の形に、帳簿を並べ直す。
 * 画面も DB も使わない（試験は tests/logic_cli.php）。並べ方は、様式の記載要領（2026年1月1日に施行された版）による。
 * 1件の金額は、帳簿の1行を1件として見る（数回に分けて払った1件は、帳簿で1行にまとめておく）。
 */
declare(strict_types=1);

/** 資産等の項目（様式 その17 のア〜シ）。[記号, 名前, 摘要に書くこと] */
function sk_asset_kinds(): array
{
    return array(
        'tochi' => array('ア', '土地', '所在（面積は備考に）'), 'tatemono' => array('イ', '建物', '所在（床面積は備考に）'),
        'chijoken' => array('ウ', '建物の所有を目的とする地上権又は土地の賃借権', '土地の所在と、地上権・賃借権の別（面積は備考に）'),
        'dosan' => array('エ', '取得の価額が100万円を超える動産', '品目（数量は備考に）'),
        'yokin' => array('オ', '預金（普通預金及び当座預金を除く。）又は貯金（普通貯金を除く。）', '「残高」と書く'),
        'shintaku' => array('カ', '金銭信託', '「金銭信託」と書く'), 'yuka' => array('キ', '有価証券', '種類（銘柄と数量は備考に）'),
        'shusshi' => array('ク', '出資による権利', '出資先'), 'kashitsuke' => array('ケ', '貸付先ごとの残高が100万円を超える貸付金', '貸付先'),
        'shikikin' => array('コ', '支払われた金額が100万円を超える敷金', '支払先'), 'shisetsu' => array('サ', '取得の価額が100万円を超える施設の利用に関する権利', '種類（施設の名称は備考に）'),
        'kariire' => array('シ', '借入先ごとの残高が100万円を超える借入金', '借入先'),
    );
}
/** 機関紙誌の発行その他の事業費の区分（様式 その13 のア〜エ）。 */
function sk_jsubs(): array { return array('kikanshi' => '機関紙誌の発行事業費', 'senden' => '宣伝事業費', 'party' => '政治資金パーティー開催事業費', 'other' => 'その他の事業費'); }
/** パーティーの対価の支払をした者の区分（様式 その11）。 */
function sk_ptypes(): array { return array('kojin' => '個人', 'hojin' => '法人その他の団体', 'seiji' => '政治団体'); }
/** 表紙（様式 その1）の選ぶ欄。 */
function sk_cover_kubun(): array { return array('seito' => '政党', 'shibu' => '政党の支部', 'shikin' => '政治資金団体', 'p18' => '政治資金規正法第18条の2第1項の規定による政治団体', 'other' => 'その他の政治団体', 'other_shibu' => 'その他の政治団体の支部'); }
function sk_cover_area(): array { return array('wide' => '2以上の都道府県の区域等', 'pref' => '同一の都道府県の区域内'); }
function sk_cover_kokkai(): array
{
    return array('k1' => '政治資金規正法第19条の7第1項第1号に係る国会議員関係政治団体', 'k2' => '政治資金規正法第19条の7第1項第2号に係る国会議員関係政治団体',
        'k3' => '政治資金規正法第19条の7第1項第3号に係る国会議員関係政治団体', 'k4' => '政治資金規正法第19条の16の3第1項の規定により国会議員関係政治団体とみなされる政治団体');
}
/** 2026-04-01 → 令和8年4月1日。年だけ（2026）なら 令和8年。読めなければそのまま返す。 */
function sk_wareki(string $s): string
{
    if (!preg_match('/^(\d{4})(?:-(\d{2})-(\d{2}))?$/', $s, $m)) return $s;
    $y = (int)$m[1]; $md = isset($m[2]) ? $m[2] . $m[3] : '1231';
    if ($y > 2019 || ($y === 2019 && $md >= '0501')) { $g = '令和'; $n = $y - 2018; } elseif ($y > 1989 || ($y === 1989 && $md >= '0108')) { $g = '平成'; $n = $y - 1988; } else return $s;
    return $g . ($n === 1 ? '元' : $n) . '年' . (isset($m[2]) ? (int)$m[2] . '月' . (int)$m[3] . '日' : '');
}

/**
 * 様式の形にした中身を返す。
 * 戻り値: cover（その1）・sheets（その2〜その18。1枚 = no, title, group, head, rows, foot, num, note）・warn（作る前に埋めること）・skipped（この出力に入らない様式）
 */
function sk_report(array $book, array $ins, array $exs, array $parties, array $assets): array
{
    $kind = (string)$book['org_kind']; $L = sk_limits($kind); $t = sk_totals($book, $ins, $exs); $ek = sk_ex_kinds(); $warn = array(); $S = array();
    $isParty = $kind === 'party' || $kind === 'shikin';
    $sum = fn(array $rows) => array_sum(array_map(fn($r) => (int)$r['amount'], $rows));
    $sheet = function (string $no, string $title, array $head, array $rows, array $foot, array $num, string $group = '', string $note = '') use (&$S): void { $S[] = compact('no', 'title', 'group', 'head', 'rows', 'foot', 'num', 'note'); };
    $w = fn(string $d) => sk_wareki($d);

    // ---- その2 収支の総括表・収入項目別金額の内訳
    $tokumei = array_values(array_filter($ins, fn($r) => sk_is_kifu((string)$r['kind']) && (string)$r['special'] === 'gaito' && $isParty));
    $tokumeiIds = array_flip(array_column($tokumei, 'id'));
    $kifu = array('kifu_kojin' => array(), 'kifu_hojin' => array(), 'kifu_seiji' => array());
    foreach ($ins as $r) if (isset($kifu[$r['kind']]) && !isset($tokumeiIds[$r['id']])) $kifu[$r['kind']][] = $r;
    $kTok = $sum(array_filter($kifu['kifu_kojin'], fn($r) => (string)$r['special'] === 'self'));
    $kSub = $sum($kifu['kifu_kojin']) + $sum($kifu['kifu_hojin']) + $sum($kifu['kifu_seiji']); $kAnon = $sum($tokumei);
    $sheet('その2', '収支の状況　1 収支の総括表', array('項目', '金額', '備考'), array(
        array('収入総額', $t['in_total'], ''), array('（前年からの繰越額）', $t['carry_in'], ''), array('（本年の収入額）', $t['in_year'], ''), array('支出総額', $t['ex_total'], ''), array('翌年への繰越額', $t['carry_out'], ''),
    ), array(), array(1));
    $cnt = trim((string)($book['kaihi_count'] ?? ''));
    $sheet('その2', '2 収入項目別金額の内訳　(1) 個人の負担する党費又は会費', array('項目', '金額・員数', '備考'), array(array('金額', $t['in']['kaihi'], ''), array('員数', $cnt === '' ? ($t['in']['kaihi'] > 0 ? '（未記入）' : 0) : (int)$cnt, '人')), array(), array(1));
    if ($t['in']['kaihi'] > 0 && $cnt === '') $warn[] = '党費・会費を納めた人の数（員数）が入っていません（「表紙の事項」で入れます）。';
    $sheet('その2', '(2) 寄附', array('区分', '金額', '備考'), array(
        array('ア (ア) 個人からの寄附', $sum($kifu['kifu_kojin']), ''), array('　（うち特定寄附）', $kTok, ''), array('ア (イ) 法人その他の団体からの寄附', $sum($kifu['kifu_hojin']), ''), array('ア (ウ) 政治団体からの寄附', $sum($kifu['kifu_seiji']), ''),
        array('小計 (ア)＋(イ)＋(ウ)', $kSub, ''), array('〔寄附のうち寄附のあつせんによるもの〕', '', 'この出力には入りません'), array('イ 政党匿名寄附', $kAnon, ''), array('合計（ア＋イ）', $kSub + $kAnon, ''),
    ), array(), array(1));

    // ---- その3 事業による収入
    $pt = array(); foreach ($parties as $p) $pt[(int)$p['id']] = $p; $psum = array(); $prow = array(); $rows = array();
    foreach ($ins as $r) if ((string)$r['kind'] === 'party') { $pid = (int)$r['party_id']; $psum[$pid] = ($psum[$pid] ?? 0) + (int)$r['amount']; $prow[$pid][] = $r; }
    foreach ($psum as $pid => $a) { $p = $pt[$pid] ?? array('name' => '（パーティーが選ばれていない）', 'held_on' => '', 'place' => '', 'joint' => '');
        $rows[] = array($p['name'] . ' 開催事業', $a, trim(($p['held_on'] !== '' ? $w((string)$p['held_on']) . '開催　' : '') . $p['place'] . (trim((string)($p['joint'] ?? '')) !== '' ? '　' . $p['joint'] . 'と共同で開催' : ''))); }
    $j = array(); foreach ($ins as $r) if ((string)$r['kind'] === 'jigyo') { $k = trim((string)$r['summary']) !== '' ? trim((string)$r['summary']) : '（事業の種類が入っていない）'; $j[$k] = ($j[$k] ?? 0) + (int)$r['amount']; }
    foreach ($j as $k => $a) $rows[] = array($k, $a, '');
    $sheet('その3', '(3) 機関紙誌の発行その他の事業による収入', array('事業の種類', '金額', '備考'), $rows, array(array('合計', $t['in']['party'] + $t['in']['jigyo'])), array(1));

    // ---- その4 借入金（借入先ごと）
    $g = array(); foreach ($ins as $r) if ((string)$r['kind'] === 'kariire') { $k = trim((string)$r['name']) !== '' ? trim((string)$r['name']) : '（借入先が入っていない）'; $g[$k] = ($g[$k] ?? 0) + (int)$r['amount']; }
    $rows = array(); foreach ($g as $k => $a) $rows[] = array($k, $a, '');
    $sheet('その4', '(4) 借入金', array('借入先', '金額', '備考'), $rows, array(array('合計', $t['in']['kariire'])), array(1));

    // ---- その5 本部又は支部から供与された交付金
    $rows = array(); $miss = 0; foreach ($ins as $r) if ((string)$r['kind'] === 'kofukin') { $rows[] = array($r['name'], (int)$r['amount'], $w((string)$r['date']), $r['address'], ''); if (trim((string)$r['name']) === '' || trim((string)$r['address']) === '') $miss++; }
    if ($miss) $warn[] = '本部・支部からの交付金で、名称か主たる事務所の所在地が入っていない行が ' . $miss . ' 行あります。';
    $sheet('その5', '(5) 本部又は支部から供与された交付金に係る収入', array('交付金を供与した本部又は支部の名称', '金額', '年月日', '主たる事務所の所在地', '備考'), $rows, array(array('合計', $t['in']['kofukin'])), array(1));

    // ---- その6 その他の収入（1件10万円以上を書き、10万円未満はまとめる）
    $rows = array(); $small = 0; foreach ($ins as $r) if ((string)$r['kind'] === 'sonota') { if ((int)$r['amount'] >= $L['sonota_open']) $rows[] = array(trim((string)$r['summary']) !== '' ? $r['summary'] : '（もとになった事実が入っていない）', (int)$r['amount'], $w((string)$r['date'])); else $small += (int)$r['amount']; }
    $sheet('その6', '(6) その他の収入', array('摘要', '金額', '備考（年月日）'), $rows, array(array('1件10万円未満のもの', $small), array('合計', $t['in']['sonota'])), array(1));

    // ---- その7 寄附の内訳（同一の者から年間5万円を超えるもの。区分ごとに別葉）
    foreach (array('kifu_kojin' => '個人からの寄附', 'kifu_hojin' => '法人その他の団体からの寄附', 'kifu_seiji' => '政治団体からの寄附') as $k => $label) {
        $by = array(); foreach ($kifu[$k] as $r) $by[sk_norm((string)$r['name'])][] = $r;
        $rows = array(); $other = 0;
        foreach ($by as $n => $rs) {
            if ($n === '' || $sum($rs) <= $L['kifu_open']) { $other += $sum($rs); continue; }
            foreach ($rs as $r) { $sp = (string)$r['special'];
                $rows[] = array(($sp === 'self' ? '特　' : '') . $r['name'], (int)$r['amount'], $w((string)$r['date']), $r['address'], $r['job'], $sp === 'izou' ? '遺贈' : ($sp === 'jojo' ? '上場・外資50％超' : ($sp === 'kokkai' && !in_array($kind, array('kokkai', 'party', 'shikin'), true) ? '国会議員関係政治団体' : ''))); }
        }
        if ($kifu[$k]) $sheet('その7', '(7) 寄附の内訳', array('寄附者の氏名（団体にあつては、その名称）', '金額', '年月日', '住所（団体にあつては、主たる事務所の所在地）', '職業（団体にあつては、代表者の氏名）', '備考'), $rows, array(array('その他の寄附', $other), array('合計', $sum($kifu[$k]))), array(1), '寄附者の区分：' . $label);
    }
    if (!$kifu['kifu_kojin'] && !$kifu['kifu_hojin'] && !$kifu['kifu_seiji']) $sheet('その7', '(7) 寄附の内訳', array('寄附者の氏名（団体にあつては、その名称）', '金額', '年月日', '住所', '職業', '備考'), array(), array(array('合計', 0)), array(1));

    // ---- その9 政党匿名寄附（同じ日・同じ場所ごと）
    if ($isParty) {
        $g = array(); foreach ($tokumei as $r) { $place = trim((string)$r['summary']) !== '' ? trim((string)$r['summary']) : '（受けた場所が入っていない）'; $key = $r['date'] . "\0" . $place; $g[$key] = ($g[$key] ?? 0) + (int)$r['amount']; }
        $rows = array(); foreach ($g as $key => $a) { [$d, $place] = explode("\0", $key); $rows[] = array($place, $a, $w($d), ''); if (str_starts_with($place, '（受けた場所が')) $warn['tokumei'] = '政党匿名寄附で、受けた場所（摘要の欄）が入っていない行があります。'; }
        $sheet('その9', '(9) 政党匿名寄附の内訳', array('政党匿名寄附を受けた場所', '金額', '年月日', '備考'), $rows, array(array('合計', $kAnon)), array(1));
    }

    // ---- その10 特定パーティー（対価の収入が1,000万円以上）
    $rows = array(); foreach ($psum as $pid => $a) if ($a >= $L['party_special'] && isset($pt[$pid])) { $p = $pt[$pid]; $n = trim((string)($p['payers'] ?? ''));
        $rows[] = array($p['name'], $a, $n === '' ? '（未記入）' : (int)$n, $w((string)$p['held_on']), $p['place'], trim((string)($p['joint'] ?? '')) !== '' ? $p['joint'] . 'と共同で開催' : '');
        if ($n === '') $warn[] = '特定パーティー「' . $p['name'] . '」の、対価の支払をした者の数が入っていません（「パーティー」で入れます）。'; }
    $sheet('その10', '(10) 機関紙誌の発行その他の事業による収入のうち特定パーティーの対価に係る収入の内訳', array('特定パーティーの名称', '対価に係る収入の金額', '対価の支払をした者の数', '開催年月日', '開催場所', '備考'), $rows, array(array('合計', array_sum(array_column($rows, 1)))), array(1, 2));

    // ---- その11 パーティーの対価の内訳（一のパーティーにつき同一の者から基準を超えるもの。パーティーごと・区分ごとに別葉）
    $any = false; $noType = 0;
    foreach ($prow as $pid => $prs) {
        if (!isset($pt[$pid])) continue; $p = $pt[$pid];
        $open = (string)$p['held_on'] >= $L['party_new_from'] ? $L['party_open_new'] : $L['party_open_old'];
        $by = array(); foreach ($prs as $r) $by[sk_norm((string)$r['name'])][] = $r; $per = array();
        foreach ($by as $n => $rs) if ($n !== '' && $sum($rs) > $open) foreach ($rs as $r) { $ty = (string)($r['ptype'] ?? ''); if (!isset(sk_ptypes()[$ty])) { $ty = ''; $noType++; } $per[$ty][] = array($r['name'], (int)$r['amount'], $w((string)$r['date']), $r['address'], $r['job'], ''); }
        foreach ($per as $ty => $rows) { $any = true;
            $sheet('その11', '(11) 政治資金パーティーの対価に係る収入の内訳', array('対価の支払をした者の氏名（団体にあつては、その名称）', '金額', '年月日', '住所（団体にあつては、主たる事務所の所在地）', '職業（団体にあつては、代表者の氏名）', '備考'), $rows, array(array('合計', array_sum(array_column($rows, 1)))), array(1),
                '政治資金パーティーの名称：' . $p['name'] . '　／　対価の支払をした者の区分：' . ($ty === '' ? '（区分が入っていない）' : sk_ptypes()[$ty] . 'からの対価の支払'), '同一の者からの合計が ' . number_format($open) . '円を超えるものを並べています（開催日 ' . ($p['held_on'] !== '' ? $w((string)$p['held_on']) : '未確認') . '）。'); }
    }
    if ($noType) $warn[] = '氏名などを書くパーティーの対価で、支払をした者の区分（個人・法人その他の団体・政治団体）が入っていない行が ' . $noType . ' 行あります。';
    if (!$any) $sheet('その11', '(11) 政治資金パーティーの対価に係る収入の内訳', array('対価の支払をした者の氏名', '金額', '年月日', '住所', '職業', '備考'), array(), array(array('合計', 0)), array(1));

    // ---- その13 支出の総括表
    $kofu = array(); $js = array_fill_keys(array_keys(sk_jsubs()), 0); $noJ = 0;
    foreach ($exs as $r) { if ((string)($r['kofu'] ?? '') === '1') $kofu[$r['kind']] = ($kofu[$r['kind']] ?? 0) + (int)$r['amount'];
        if ((string)$r['kind'] === 'jigyo') { $x = (string)($r['jsub'] ?? ''); if (!isset($js[$x])) { $x = 'other'; $noJ++; } $js[$x] += (int)$r['amount']; } }
    if ($noJ) $warn[] = '機関紙誌の発行その他の事業費で、区分（機関紙誌の発行・宣伝・政治資金パーティー開催・その他）が入っていない行が ' . $noJ . ' 行あります（いまは「その他の事業費」に入れています）。';
    $bk = fn(string $k) => isset($kofu[$k]) ? '本部又は支部に対して供与した交付金 ' . number_format($kofu[$k]) . '円' : '';
    $rows = array(array('1 経常経費', '', ''));
    foreach (array('jinken' => '(1) 人件費', 'kounetsu' => '(2) 光熱水費', 'bihin' => '(3) 備品・消耗品費', 'jimusho' => '(4) 事務所費') as $k => $l) $rows[] = array('　' . $l, $t['ex'][$k], $bk($k));
    $rows[] = array('　小計', $t['keijo'], ''); $rows[] = array('2 政治活動費', '', '');
    $rows[] = array('　(1) 組織活動費', $t['ex']['soshiki'], $bk('soshiki')); $rows[] = array('　(2) 選挙関係費', $t['ex']['senkyo'], $bk('senkyo')); $rows[] = array('　(3) 機関紙誌の発行その他の事業費', $t['ex']['jigyo'], $bk('jigyo'));
    foreach (array('kikanshi' => 'ア', 'senden' => 'イ', 'party' => 'ウ', 'other' => 'エ') as $x => $mark) $rows[] = array('　　' . $mark . ' ' . sk_jsubs()[$x], $js[$x], '');
    $rows[] = array('　(4) 調査研究費', $t['ex']['chosa'], $bk('chosa')); $rows[] = array('　(5) 寄附・交付金', $t['ex']['kifu'], $bk('kifu')); $rows[] = array('　(6) その他の経費', $t['ex']['sonota'], $bk('sonota'));
    $rows[] = array('　小計', $t['seiji'], ''); $rows[] = array('合計', $t['ex_total'], '');
    $sheet('その13', '3 支出項目別金額の内訳　(1) 支出の総括表', array('項目', '金額', '備考'), $rows, array(), array(1));

    // ---- その14 経常経費（人件費を除く。）の内訳：資金管理団体・国会議員関係政治団体だけ
    $exHead = array('支出の目的', '金額', '年月日', '支出を受けた者の氏名（団体にあつては、その名称）', '支出を受けた者の住所（団体にあつては、主たる事務所の所在地）', '備考');
    $exRow = fn(array $r) => array($r['purpose'], (int)$r['amount'], $w((string)$r['date']), $r['payee'], $r['payee_address'], '');
    $rule = '1件 ' . number_format($L['detail_min']) . '円' . ($L['detail_over'] ? 'を超える' : '以上の') . '支出を並べ、それ' . ($L['detail_over'] ? '以下' : '未満') . 'は「その他の支出」にまとめています。';
    if ($L['detail_all_but_jinken']) {
        foreach (array('kounetsu', 'bihin', 'jimusho') as $k) {
            $rs = array_values(array_filter($exs, fn($r) => (string)$r['kind'] === $k)); if (!$rs) continue; $rows = array(); $other = 0;
            foreach ($rs as $r) { if (sk_needs_detail($r, $kind)) $rows[] = $exRow($r); else $other += (int)$r['amount']; }
            $sheet('その14', '(2) 経常経費（人件費を除く。）の内訳', $exHead, $rows, array(array('その他の支出', $other), array('合計', $sum($rs))), array(1), '項目別区分：' . $ek[$k][0], $rule);
        }
    }

    // ---- その15 政治活動費の内訳（項目・費目ごとに別葉）
    $grp = array(); $noSub = 0; $ord = array();
    foreach ($exs as $r) { $k = (string)$r['kind']; if (!isset($ek[$k]) || $ek[$k][1]) continue;
        $base = $k === 'jigyo' ? sk_jsubs()[isset($js[(string)($r['jsub'] ?? '')]) ? (string)$r['jsub'] : 'other'] : $ek[$k][0]; $sub = trim((string)($r['sub'] ?? ''));
        if ($sub === '' && sk_needs_detail($r, $kind)) $noSub++;
        $label = $base . ($sub !== '' ? '（' . $sub . '）' : ''); $grp[$label][] = $r;
        $ord[$label] = array_search($k, array_keys($ek), true) * 10 + ($k === 'jigyo' ? (int)array_search($base, array_values(sk_jsubs()), true) : 0); }
    if ($noSub) $warn[] = '明細を書く政治活動費で、費目（「大会費」「印刷費」などの小分類）が入っていない行が ' . $noSub . ' 行あります。様式の「項目別区分」は、費目まで書きます。';
    uksort($grp, fn($a, $b) => array($ord[$a], $a) <=> array($ord[$b], $b));
    foreach ($grp as $label => $rs) { $rows = array(); $other = 0;
        foreach ($rs as $r) { if (sk_needs_detail($r, $kind)) $rows[] = $exRow($r); else $other += (int)$r['amount']; }
        $sheet('その15', '(3) 政治活動費の内訳', $exHead, $rows, array(array('その他の支出', $other), array('合計', $sum($rs))), array(1), '項目別区分：' . $label, $rule); }
    if (!$grp) $sheet('その15', '(3) 政治活動費の内訳', $exHead, array(), array(array('合計', 0)), array(1));

    // ---- その16 本部又は支部に対して供与した交付金
    $rows = array(); foreach ($exs as $r) if ((string)($r['kofu'] ?? '') === '1') $rows[] = array($ek[$r['kind']][0] ?? '', (int)$r['amount'], $w((string)$r['date']), $r['payee'], $r['payee_address'], '');
    $sheet('その16', '(4) 本部又は支部に対して供与した交付金に係る支出の内訳', array('支出項目', '金額', '年月日', '交付金の供与を受けた本部又は支部の名称', '主たる事務所の所在地', '備考'), $rows, array(array('合計', array_sum(array_column($rows, 1)))), array(1));

    // ---- その17・その18 資産等
    $have = array(); foreach ($assets as $a) $have[(string)$a['kind']][] = $a; $rows = array();
    foreach (sk_asset_kinds() as $k => $d) $rows[] = array($d[0] . '　' . $d[1], isset($have[$k]) ? '有' : '無', '');
    $sheet('その17', '資産等の状況　1 資産等の総括表', array('資産等の項目別区分', '資産等の有無', '備考'), $rows, array(), array(), '', '12月31日現在で持っているものを「資産等」に入れると「有」になります。入れていない項目は「無」と出ます。');
    foreach (sk_asset_kinds() as $k => $d) if (isset($have[$k])) { $rows = array(); foreach ($have[$k] as $a) $rows[] = array($a['summary'], (int)$a['amount'], $a['date'] !== '' ? $w((string)$a['date']) : '', $a['note']);
        $sheet('その18', '2 資産等の項目別内訳', array('摘要', '金額', '年月日', '備考'), $rows, array(), array(1), '項目別区分：' . $d[1]); }

    // ---- 表紙（その1）と宣誓書（その20）
    $c = array(); foreach (array('kana', 'office', 'rep', 'kaikei', 'tanto', 'c_kubun', 'c_area', 'c_kanri', 'c_kanri_shoku', 'c_kanri_name', 'c_kanri_from', 'c_kanri_to', 'c_kokkai', 'c_kokkai_name', 'c_kokkai_shoku', 'c_kokkai_from', 'c_kokkai_to') as $k) $c[$k] = trim((string)($book[$k] ?? ''));
    foreach (array('office' => '主たる事務所の所在地', 'rep' => '代表者の氏名', 'kaikei' => '会計責任者の氏名', 'c_kubun' => '政治団体の区分', 'c_area' => '活動区域の区分', 'c_kanri' => '資金管理団体の指定の有無') as $k => $l) if ($c[$k] === '') $warn[] = '表紙の「' . $l . '」が入っていません（「表紙の事項」で入れます）。';
    if ($kind === 'kokkai' && $c['c_kokkai'] === '') $warn[] = '表紙の「国会議員関係政治団体の区分」が入っていません（「表紙の事項」で入れます）。';
    if ($c['c_kanri'] === 'ari' && ($c['c_kanri_shoku'] === '' || $c['c_kanri_name'] === '')) $warn[] = '資金管理団体の「公職の種類」か「届出をした者の氏名」が入っていません。';
    if ($c['c_kokkai'] !== '' && ($c['c_kokkai_name'] === '' || $c['c_kokkai_shoku'] === '')) $warn[] = '国会議員関係政治団体の「公職の候補者の氏名等」か「公職の種類等」が入っていません。';
    $skipped = array(
        'その8・その12（寄附・対価の支払のあつせんによるものの内訳）。あつせんで受けた寄附や対価があるときは、様式に書き足します',
        'その19（不動産の利用の現況。12月31日現在で資金管理団体に指定されていて、不動産を持つ団体だけが書きます）',
        '政治資金規正法第18条の2第1項の政治団体（特定パーティー開催団体）の報告書、解散に伴う報告書',
        '添付書類（領収書等の写し、監査意見書、政治資金監査報告書、確認書、領収書等を徴し難かつた支出の明細書）',
    );
    if (!$L['detail_all_but_jinken']) array_unshift($skipped, 'その14（経常経費の内訳。資金管理団体と国会議員関係政治団体だけが書きます。この帳簿の団体の種類では書きません）');
    return array('year' => sk_wareki((string)$book['year']), 'name' => (string)$book['org_name'], 'cover' => $c, 'sheets' => $S, 'warn' => array_values($warn), 'skipped' => $skipped, 'totals' => $t);
}
