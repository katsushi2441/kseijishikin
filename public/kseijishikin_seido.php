<?php
/**
 * Kurage 政治資金台帳：項目の一覧・点検の決まり・出どころ。
 * 金額の決まりは、政治資金規正法（e-Gov 法令データ 323AC1000000194・2026-01-01 施行の版と 2027-01-01 施行の版）で確かめたものだけを置く。
 * 点検は、入力された帳簿の中で分かる範囲を機械的に確かめる。法令に違反しているかどうかは判定しない。
 */
declare(strict_types=1);

/** 団体の種類。[呼び名, 説明] */
function sk_org_kinds(): array
{
    return array(
        'kokkai' => array('国会議員関係政治団体', '人件費を除く1件1万円を超える支出の明細・すべての支出の領収書等・登録政治資金監査人の監査'),
        'kanri' => array('資金管理団体（国会議員関係政治団体を除く）', '人件費を除く1件5万円以上の支出の明細'),
        'other' => array('その他の政治団体', '経常経費を除く1件5万円以上の支出の明細'),
        'party' => array('政党（本部・支部）', '会社・労働組合などの団体からの寄附を受けられる'),
        'shikin' => array('政治資金団体', '寄附は口座への振込みで受ける'),
    );
}
/** 収入の項目。[呼び名, 報告書の項目（施行規則 第7条第1項）] */
function sk_in_kinds(): array
{
    return array(
        'kaihi' => array('党費・会費（個人が負担するもの）', '個人が負担する党費又は会費'),
        'kifu_kojin' => array('寄附（個人から）', '寄附'),
        'kifu_hojin' => array('寄附（会社・労働組合などの団体から）', '寄附'),
        'kifu_seiji' => array('寄附（政治団体から）', '寄附'),
        'party' => array('政治資金パーティーの対価', '機関紙誌の発行その他の事業による収入'),
        'jigyo' => array('機関紙誌の発行その他の事業（パーティー以外）', '機関紙誌の発行その他の事業による収入'),
        'kariire' => array('借入金', '借入金'),
        'kofukin' => array('本部・支部からの交付金', '本部又は支部から供与された交付金に係る収入'),
        'sonota' => array('その他の収入', 'その他の収入'),
    );
}
function sk_is_kifu(string $k): bool { return in_array($k, array('kifu_kojin', 'kifu_hojin', 'kifu_seiji'), true); }
/** 支出の項目。[呼び名, 経常経費か]（施行規則 第7条第2項・第3項） */
function sk_ex_kinds(): array
{
    return array(
        'jinken' => array('人件費', true), 'kounetsu' => array('光熱水費', true), 'bihin' => array('備品・消耗品費', true), 'jimusho' => array('事務所費', true),
        'soshiki' => array('組織活動費', false), 'senkyo' => array('選挙関係費', false), 'jigyo' => array('機関紙誌の発行その他の事業費', false), 'chosa' => array('調査研究費', false), 'kifu' => array('寄附・交付金', false), 'sonota' => array('その他の経費', false),
    );
}
function sk_methods(): array { return array('furikomi' => '口座への振込み', 'genkin' => '現金', 'other' => 'そのほか'); }
function sk_specials(): array
{
    return array('self' => '特定寄附（資金管理団体の届出をした候補者本人から）', 'izou' => '遺贈による寄附', 'gaito' => '街頭・演説会などでの千円以下の寄附（政党・政治資金団体）', 'jojo' => '上場・外資50％超の会社からの寄附', 'kokkai' => '国会議員関係政治団体からの寄附');
}
function sk_receipts(): array
{
    return array('ari' => '領収書等がある', 'furikomi' => '振込明細書と、目的を書いた書面がある', 'nanshi' => '徴し難かった（明細書を作る）', 'none' => '無い');
}

/** 同一の者かを見るための名前の形（空白・全角半角・「株式会社」の書き方の違いをならす）。 */
function sk_norm(string $s): string
{
    $s = mb_convert_kana(trim($s), 'KVas', 'UTF-8');
    $s = str_replace(array('㈱', '(株)', '㈲', '(有)', '（株）', '（有）'), array('株式会社', '株式会社', '有限会社', '有限会社', '株式会社', '有限会社'), $s);
    return mb_strtolower((string)preg_replace('/[\s\x{3000}]+/u', '', $s));
}
function sk_yen(int $n): string { return number_format($n) . '円'; }

/** その団体・その年にかかる金額の決まり。 */
function sk_limits(string $kind): array
{
    $kokkai = $kind === 'kokkai';
    return array(
        'kifu_open' => 50000,                               // 同一の者からの寄附で、年間の合計がこれを超えると氏名などを書く（法 第12条第1項第1号ロ）
        'party_open_old' => 200000, 'party_open_new' => 50000, 'party_new_from' => '2027-01-01',   // 一のパーティーにつき同一の者からの対価（同号ト・令和7年法律第2号 附則第2条）
        'party_max' => 1500000,                             // 一のパーティーにつき同一の者から（法 第22条の8第1項）
        'party_special' => 10000000,                        // 特定パーティー（法 第12条第1項第1号ヘ）
        'party_bank_from' => '2026-01-01',                  // 口座への振込み（法 第22条の8の2・令和6年法律第64号 附則第7条）
        'sonota_open' => 100000,                            // その他の収入で1件これ以上（法 第12条第1項第1号ヌ）
        'kojin_max' => 1500000,                             // 個人から、政党・政治資金団体以外の同一の者へ（法 第22条第2項）
        'seiji_max' => 50000000,                            // 政治団体から、政党・政治資金団体以外の同一の政治団体へ（法 第22条第1項）
        'kojin_party_max' => 20000000,                      // 個人から政党・政治資金団体への年間の総額（法 第21条の3第1項第1号）
        'detail_over' => $kokkai,                           // true: 「超える」／false: 「以上」
        'detail_min' => $kokkai ? 10000 : 50000,            // 明細を書く支出（法 第12条第1項第2号・第19条の10）
        'detail_all_but_jinken' => $kokkai || $kind === 'kanri',   // 人件費以外が対象（法 第19条の10・第19条の5の2）
        'receipt_all' => $kokkai,                           // すべての支出で領収書等を徴する（法 第19条の9）
        'receipt_min' => 50000,                             // 1件これ以上の支出で領収書等を徴する（法 第11条第1項）
    );
}
/** その支出が、報告書に明細（支出を受けた者・目的・金額・年月日）を書くものか。 */
function sk_needs_detail(array $e, string $kind): bool
{
    $L = sk_limits($kind); $a = (int)$e['amount']; $keijo = sk_ex_kinds()[$e['kind']][1] ?? false;
    if ($L['detail_all_but_jinken'] ? $e['kind'] === 'jinken' : $keijo) return false;
    return $L['detail_over'] ? $a > $L['detail_min'] : $a >= $L['detail_min'];
}
/** その支出が、領収書等を徴するものか。 */
function sk_needs_receipt(array $e, string $kind): bool { $L = sk_limits($kind); return $L['receipt_all'] || (int)$e['amount'] >= $L['receipt_min']; }

/** 点検の一覧。code => [見出し, 区分（fix=直す・chk=確かめる）, 出どころ] */
function sk_rule_list(): array
{
    return array(
        'D01' => array('日付が、この帳簿の年のものではない', 'fix', '法 第12条第1項（その年における収入・支出）'),
        'D02' => array('金額が0円以下になっている', 'fix', '法 第9条第1項'),
        'C01' => array('前年からの繰越額が、前年の報告書の「翌年への繰越し」と合わない', 'fix', '法 第12条第1項第2号の2'),
        'C02' => array('帳簿の残高と、年末の現金・預金の合計が合わない', 'chk', '法 第12条第1項第2号の2・第3号ホ'),
        'C03' => array('翌年への繰越額がマイナスになる', 'chk', '法 第12条第1項第2号の2'),
        'K01' => array('年間5万円を超える寄附で、寄附をした者の記載が足りない', 'fix', '法 第12条第1項第1号ロ'),
        'K02' => array('寄附をした者の名前が無い', 'chk', '法 第22条の6第1項・第3項（匿名の寄附）・第9条第1項第1号ロ'),
        'K03' => array('個人からの寄附が、同一の者から年間150万円を超えている', 'chk', '法 第22条第2項・第3項'),
        'K04' => array('政治団体からの寄附が、同一の団体から年間5,000万円を超えている', 'chk', '法 第22条第1項'),
        'K05' => array('会社・労働組合などの団体からの寄附を受けている', 'chk', '法 第21条第1項'),
        'K06' => array('政治資金団体への寄附が、口座への振込みになっていない', 'chk', '法 第22条の6の2第1項'),
        'K07' => array('個人からの寄附が、同一の者から年間2,000万円を超えている', 'chk', '法 第21条の3第1項第1号'),
        'K08' => array('年間5万円以下の寄附で、帳簿の記載（住所・職業など）が足りない', 'chk', '法 第9条第1項第1号ロ'),
        'N01' => array('同じ名前で、住所の違う行がある', 'chk', '法 第12条第1項第1号ロ（同一の者）'),
        'P01' => array('パーティーの対価が、同一の者から150万円を超えている', 'chk', '法 第22条の8第1項'),
        'P02' => array('公開の基準を超えるパーティーの対価で、支払をした者の記載が足りない', 'fix', '法 第12条第1項第1号ト'),
        'P03' => array('収入が1,000万円以上のパーティーで、名称・開催日・場所の記載が足りない', 'fix', '法 第12条第1項第1号ヘ'),
        'P04' => array('パーティーの対価を、口座への振込み以外で受けている', 'chk', '法 第22条の8の2'),
        'P05' => array('パーティーの対価の行に、どのパーティーかが入っていない', 'fix', '法 第9条第1項第1号・第12条第1項第1号ト'),
        'P06' => array('パーティーの対価の支払をした者の名前が無い', 'chk', '法 第22条の8第4項（第22条の6の準用）・第9条第1項第1号'),
        'S01' => array('1件10万円以上の「その他の収入」で、もとになった事実が書かれていない', 'fix', '法 第12条第1項第1号ヌ'),
        'S02' => array('借入金で、借入先が書かれていない', 'fix', '法 第12条第1項第1号リ'),
        'S03' => array('事業による収入で、事業の種類が書かれていない', 'fix', '法 第12条第1項第1号ホ'),
        'E01' => array('明細を書く支出で、支出を受けた者・住所・目的の記載が足りない', 'fix', '法 第12条第1項第2号（国会議員関係政治団体は第19条の10、資金管理団体は第19条の5の2）'),
        'E02' => array('明細を書く支出で、領収書等の写しが確かめられていない', 'fix', '法 第12条第2項'),
        'E03' => array('領収書等を徴する支出で、領収書等が確かめられていない', 'chk', '法 第11条第1項（国会議員関係政治団体は第19条の9）'),
        'E04' => array('領収書等を徴し難かった支出で、事情が書かれていない', 'chk', '法 第12条第2項（国会議員関係政治団体は第19条の11）'),
        'X01' => array('同じ日・同じ相手・同じ金額の行が2つ以上ある（二重の計上かどうか）', 'chk', '法 第9条第1項'),
        'X02' => array('団体どうしの寄附・交付金が、出した側と受けた側で合わない', 'chk', '法 第12条第1項（双方の報告書の記載）'),
    );
}
function sk_lv_names(): array { return array('fix' => '直す', 'chk' => '確かめる'); }

/** 帳簿の集計。 */
function sk_totals(array $book, array $ins, array $exs): array
{
    $in = array_fill_keys(array_keys(sk_in_kinds()), 0); $ex = array_fill_keys(array_keys(sk_ex_kinds()), 0);
    foreach ($ins as $r) if (isset($in[$r['kind']])) $in[$r['kind']] += (int)$r['amount'];
    foreach ($exs as $r) if (isset($ex[$r['kind']])) $ex[$r['kind']] += (int)$r['amount'];
    $ti = array_sum($in); $te = array_sum($ex); $carry = (int)$book['carry_in'];
    $keijo = 0; foreach (sk_ex_kinds() as $k => $d) if ($d[1]) $keijo += $ex[$k];
    return array('in' => $in, 'ex' => $ex, 'in_year' => $ti, 'carry_in' => $carry, 'in_total' => $carry + $ti, 'ex_total' => $te, 'keijo' => $keijo, 'seiji' => $te - $keijo, 'carry_out' => $carry + $ti - $te);
}

/**
 * 点検する。$others は、同じ年のほかの団体の帳簿 [['book'=>, 'ins'=>, 'exs'=>], ...]（団体どうしの突き合わせに使う）。
 * 戻り値は [['code','lv','side'(in|ex|book|party),'ids'=>[行の id],'who','text'], ...]
 */
function sk_check(array $book, array $ins, array $exs, array $parties, array $others = array()): array
{
    $R = sk_rule_list(); $L = sk_limits((string)$book['org_kind']); $kind = (string)$book['org_kind']; $year = (string)$book['year'];
    $F = array(); $add = function (string $code, string $side, array $ids, string $who, string $text) use (&$F, $R): void { $F[] = array('code' => $code, 'lv' => $R[$code][1], 'side' => $side, 'ids' => array_values(array_map('intval', $ids)), 'who' => $who, 'text' => $text); };
    $isParty = $kind === 'party' || $kind === 'shikin'; $ik = sk_in_kinds(); $ek = sk_ex_kinds(); $pt = array(); foreach ($parties as $p) $pt[(int)$p['id']] = $p;
    $t = sk_totals($book, $ins, $exs);

    // 日付・金額
    foreach (array('in' => $ins, 'ex' => $exs) as $side => $rows) foreach ($rows as $r) {
        $who = $side === 'in' ? (string)$r['name'] : (string)$r['payee'];
        if (substr((string)$r['date'], 0, 4) !== $year) $add('D01', $side, array($r['id']), $who, $r['date'] . ' は ' . $year . '年のものではありません。');
        if ((int)$r['amount'] <= 0) $add('D02', $side, array($r['id']), $who, '金額が ' . sk_yen((int)$r['amount']) . ' です。');
    }
    // 繰越・残高
    if ((string)$book['prev_carry_out'] !== '' && (int)$book['prev_carry_out'] !== (int)$book['carry_in'])
        $add('C01', 'book', array(), '', '前年からの繰越額 ' . sk_yen((int)$book['carry_in']) . ' に対し、前年の報告書の翌年への繰越しは ' . sk_yen((int)$book['prev_carry_out']) . '（差 ' . sk_yen((int)$book['carry_in'] - (int)$book['prev_carry_out']) . '）。');
    if ((string)$book['cash_end'] !== '' && (string)$book['bank_end'] !== '') {
        $have = (int)$book['cash_end'] + (int)$book['bank_end'];
        if ($have !== $t['carry_out']) $add('C02', 'book', array(), '', '帳簿の残高（繰越＋収入−支出）は ' . sk_yen($t['carry_out']) . '、年末の現金と預金の合計は ' . sk_yen($have) . '（差 ' . sk_yen($t['carry_out'] - $have) . '）。入れていない収入・支出、預金以外の資産が無いかを確かめます。');
    }
    if ($t['carry_out'] < 0) $add('C03', 'book', array(), '', '翌年への繰越しが ' . sk_yen($t['carry_out']) . ' になります。入れていない収入か、前年からの繰越額を確かめます。');

    // 寄附：同一の者ごと
    $by = array();
    foreach ($ins as $r) {
        if (!sk_is_kifu((string)$r['kind'])) continue;
        $n = sk_norm((string)$r['name']);
        if ($n === '') {
            $gaito = (string)$r['special'] === 'gaito' && $isParty && (int)$r['amount'] <= 1000;
            if (!$gaito) $add('K02', 'in', array($r['id']), '', $r['date'] . ' ' . sk_yen((int)$r['amount']) . '。本人の名義でない寄附・匿名の寄附は受けられません。名前を確かめて入れます' . ((string)$r['special'] === 'gaito' ? '（街頭などでの匿名の寄附の例外は、政党・政治資金団体が受ける千円以下のものだけです）' : '') . '。');
            continue;
        }
        $by[$r['kind'] . "\0" . $n][] = $r;
    }
    foreach ($by as $key => $rows) {
        $k = explode("\0", $key)[0]; $name = (string)$rows[0]['name']; $ids = array_column($rows, 'id'); $sum = array_sum(array_map(fn($r) => (int)$r['amount'], $rows)); $dantai = $k !== 'kifu_kojin';
        $adr = array_unique(array_filter(array_map(fn($r) => sk_norm((string)$r['address']), $rows)));
        if (count($adr) > 1) $add('N01', 'in', $ids, $name, '同じ名前を同一の者として合算しています（年間 ' . sk_yen($sum) . '）。別の人なら、名前で見分けがつくようにします。');
        $miss = array(); $mids = array();   // 開く行は、足りない行だけ
        foreach ($rows as $r) { $m0 = count($miss); if (trim((string)$r['address']) === '') $miss[$dantai ? '主たる事務所の所在地' : '住所'] = 1; if (trim((string)$r['job']) === '') $miss[$dantai ? '代表者の氏名' : '職業'] = 1; if (trim((string)$r['address']) === '' || trim((string)$r['job']) === '') $mids[] = $r['id']; }
        if ($miss) $add($sum > $L['kifu_open'] ? 'K01' : 'K08', 'in', $mids, $name, '年間の合計 ' . sk_yen($sum) . '（' . count($rows) . '件）。' . implode('・', array_keys($miss)) . 'が入っていない行があります。');
        if ($k === 'kifu_kojin') {
            $lim = array_sum(array_map(fn($r) => in_array((string)$r['special'], array('self', 'izou'), true) ? 0 : (int)$r['amount'], $rows));
            if (!$isParty && $lim > $L['kojin_max']) $add('K03', 'in', $ids, $name, '年間の合計 ' . sk_yen($lim) . '（特定寄附・遺贈を除く）。上限は150万円です。');
            if ($isParty && $lim > $L['kojin_party_max']) $add('K07', 'in', $ids, $name, '年間の合計 ' . sk_yen($lim) . '。個人から政党・政治資金団体への寄附は、ほかの政党・政治資金団体への分も合わせて年間2,000万円までです。');
        }
        if ($k === 'kifu_seiji' && !$isParty && $sum > $L['seiji_max']) $add('K04', 'in', $ids, $name, '年間の合計 ' . sk_yen($sum) . '。上限は5,000万円です（政党・政治資金団体からの寄附には、この上限はかかりません）。');
        if ($k === 'kifu_hojin' && !$isParty) $add('K05', 'in', $ids, $name, '年間の合計 ' . sk_yen($sum) . '。会社・労働組合などの団体は、政党・政治資金団体以外には寄附できません（政治団体からの寄附なら、項目を「寄附（政治団体から）」にします）。');
    }
    if ($kind === 'shikin') foreach ($ins as $r) if (sk_is_kifu((string)$r['kind']) && (int)$r['amount'] > 1000 && (string)$r['method'] !== 'furikomi')
        $add('K06', 'in', array($r['id']), (string)$r['name'], $r['date'] . ' ' . sk_yen((int)$r['amount']) . '。受け方が「' . (sk_methods()[$r['method']] ?? '未確認') . '」です（千円以下の寄附と、不動産の譲渡・貸付けによる寄附は除かれます）。');

    // パーティー
    $pb = array(); $psum = array(); $pall = array();
    foreach ($ins as $r) {
        if ((string)$r['kind'] !== 'party') continue;
        $pid = (int)$r['party_id'];
        if (!isset($pt[$pid])) { $add('P05', 'in', array($r['id']), (string)$r['name'], $r['date'] . ' ' . sk_yen((int)$r['amount']) . '。'); continue; }
        $psum[$pid] = ($psum[$pid] ?? 0) + (int)$r['amount']; $pall[$pid][] = $r;
        $n = sk_norm((string)$r['name']);
        if ($n === '') { $add('P06', 'in', array($r['id']), '', '「' . $pt[$pid]['name'] . '」 ' . $r['date'] . ' ' . sk_yen((int)$r['amount']) . '。'); continue; }
        $pb[$pid . "\0" . $n][] = $r;
        if ((string)$pt[$pid]['held_on'] >= $L['party_bank_from'] && (string)$r['method'] !== 'furikomi')
            $add('P04', 'in', array($r['id']), (string)$r['name'], '「' . $pt[$pid]['name'] . '」 ' . $r['date'] . ' ' . sk_yen((int)$r['amount']) . '。受け方が「' . (sk_methods()[$r['method']] ?? '未確認') . '」です。開催日に会場で受けたものなど、やむを得ないものは口座に預け入れているかを確かめます。');
    }
    foreach ($pb as $key => $rows) {
        $pid = (int)explode("\0", $key)[0]; $p = $pt[$pid]; $name = (string)$rows[0]['name']; $ids = array_column($rows, 'id'); $sum = array_sum(array_map(fn($r) => (int)$r['amount'], $rows));
        if ($sum > $L['party_max']) $add('P01', 'in', $ids, $name, '「' . $p['name'] . '」に ' . sk_yen($sum) . '。一のパーティーにつき、同一の者からは150万円までです。');
        // 2027-01-01 以後に開催され、同日以後に受けた対価は5万円超。それより前は20万円超（令和7年法律第2号 附則第2条）
        $new = (string)$p['held_on'] >= $L['party_new_from']; $open = $new ? $L['party_open_new'] : $L['party_open_old'];
        if ($sum > $open) {
            $miss = array(); $mids = array(); foreach ($rows as $r) { if (trim((string)$r['address']) === '') $miss['住所'] = 1; if (trim((string)$r['job']) === '') $miss['職業（団体は代表者の氏名）'] = 1; if (trim((string)$r['address']) === '' || trim((string)$r['job']) === '') $mids[] = $r['id']; }
            if ($miss) $add('P02', 'in', $mids, $name, '「' . $p['name'] . '」に ' . sk_yen($sum) . '（公開の基準は' . ($new ? '5万円' : '20万円') . '超）。' . implode('・', array_keys($miss)) . 'が入っていない行があります。');
        }
    }
    foreach ($psum as $pid => $sum) if ($sum >= $L['party_special']) {
        $p = $pt[$pid]; $miss = array(); foreach (array('name' => '名称', 'held_on' => '開催日', 'place' => '開催場所') as $c => $l) if (trim((string)$p[$c]) === '') $miss[] = $l;
        if ($miss) $add('P03', 'party', array($pid), (string)$p['name'], '対価の収入 ' . sk_yen($sum) . '。' . implode('・', $miss) . 'が入っていません。');
    }
    // その他の収入・借入金・事業
    foreach ($ins as $r) {
        $a = (int)$r['amount'];
        if ((string)$r['kind'] === 'sonota' && $a >= $L['sonota_open'] && trim((string)$r['summary']) === '') $add('S01', 'in', array($r['id']), (string)$r['name'], $r['date'] . ' ' . sk_yen($a) . '。摘要に、もとになった事実を入れます。');
        if ((string)$r['kind'] === 'kariire' && trim((string)$r['name']) === '') $add('S02', 'in', array($r['id']), '', $r['date'] . ' ' . sk_yen($a) . '。');
        if ((string)$r['kind'] === 'jigyo' && trim((string)$r['summary']) === '') $add('S03', 'in', array($r['id']), (string)$r['name'], $r['date'] . ' ' . sk_yen($a) . '。摘要に、事業の種類を入れます。');
    }
    // 支出
    foreach ($exs as $r) {
        $a = (int)$r['amount']; $who = (string)$r['payee']; $head = $r['date'] . ' ' . ($ek[$r['kind']][0] ?? '') . ' ' . sk_yen($a) . '。'; $rc = (string)$r['receipt']; $detail = sk_needs_detail($r, $kind);
        if ($detail) {
            $miss = array(); foreach (array('payee' => '支出を受けた者の氏名', 'payee_address' => '住所', 'purpose' => '目的') as $c => $l) if (trim((string)$r[$c]) === '') $miss[] = $l;
            if ($miss) $add('E01', 'ex', array($r['id']), $who, $head . implode('・', $miss) . 'が入っていません。');
            if ($rc === '' || $rc === 'none') $add('E02', 'ex', array($r['id']), $who, $head . '領収書等は「' . (sk_receipts()[$rc] ?? '未確認') . '」です。徴し難い事情があったときは、その明細書か、目的を書いた書面と振込明細書の写しを付けます。');
        } elseif (sk_needs_receipt($r, $kind) && ($rc === '' || $rc === 'none')) $add('E03', 'ex', array($r['id']), $who, $head . '領収書等は「' . (sk_receipts()[$rc] ?? '未確認') . '」です。');
        if ($rc === 'nanshi' && trim((string)$r['memo']) === '') $add('E04', 'ex', array($r['id']), $who, $head . 'メモに、徴し難かった事情を入れます。');
    }
    // 二重の計上
    foreach (array('in' => $ins, 'ex' => $exs) as $side => $rows) {
        $g = array();
        foreach ($rows as $r) { $n = sk_norm((string)($side === 'in' ? $r['name'] : $r['payee'])); if ($n === '' || (int)$r['amount'] <= 0 || ($side === 'in' && (string)$r['kind'] === 'kaihi')) continue; $g[$r['date'] . "\0" . $r['kind'] . "\0" . $n . "\0" . (int)$r['amount'] . "\0" . ($side === 'in' ? (int)$r['party_id'] : '')][] = $r; }
        foreach ($g as $rows2) if (count($rows2) > 1) { $r = $rows2[0]; $add('X01', $side, array_column($rows2, 'id'), (string)($side === 'in' ? $r['name'] : $r['payee']), $r['date'] . ' ' . sk_yen((int)$r['amount']) . ' が ' . count($rows2) . '行あります。別々の取引なら、摘要・目的で見分けがつくようにします。'); }
    }
    // 団体どうしの突き合わせ（同じ年・この台帳に入っている団体の間だけ）
    $me = sk_norm((string)$book['org_name']);
    foreach ($others as $o) {
        $on = sk_norm((string)$o['book']['org_name']); if ($on === '' || $on === $me) continue;
        $sent = 0; $sids = array(); foreach ($exs as $r) if ((string)$r['kind'] === 'kifu' && sk_norm((string)$r['payee']) === $on) { $sent += (int)$r['amount']; $sids[] = $r['id']; }
        $got = 0; foreach ($o['ins'] as $r) if (in_array((string)$r['kind'], array('kifu_seiji', 'kofukin'), true) && sk_norm((string)$r['name']) === $me) $got += (int)$r['amount'];
        if (($sent || $got) && $sent !== $got) $add('X02', 'ex', $sids, (string)$o['book']['org_name'], 'こちらの支出（寄附・交付金）は ' . sk_yen($sent) . '、「' . $o['book']['org_name'] . '」の収入は ' . sk_yen($got) . ' です。');
        $recv = 0; $rids = array(); foreach ($ins as $r) if (in_array((string)$r['kind'], array('kifu_seiji', 'kofukin'), true) && sk_norm((string)$r['name']) === $on) { $recv += (int)$r['amount']; $rids[] = $r['id']; }
        $gave = 0; foreach ($o['exs'] as $r) if ((string)$r['kind'] === 'kifu' && sk_norm((string)$r['payee']) === $me) $gave += (int)$r['amount'];
        if (($recv || $gave) && $recv !== $gave) $add('X02', 'in', $rids, (string)$o['book']['org_name'], 'こちらの収入（寄附・交付金）は ' . sk_yen($recv) . '、「' . $o['book']['org_name'] . '」の支出は ' . sk_yen($gave) . ' です。');
    }
    usort($F, fn($a, $b) => array($a['lv'] === 'fix' ? 0 : 1, $a['code']) <=> array($b['lv'] === 'fix' ? 0 : 1, $b['code']));
    return $F;
}

/** この台帳で確かめられないこと（画面と文書に出す）。 */
function sk_not_checked(): array
{
    return array(
        '帳簿にも口座の明細にも入っていない収入・支出（口座の明細を入れると、口座を通ったものは帳簿と比べます。現金でのやりとりは見つけられません。年末の現金・預金の残高を入れると、帳簿の残高との差は出ます）',
        '寄附をした者が、寄附のできない者に当たるか（国・地方公共団体から補助金などを受けた会社、3事業年度以上の欠損のある会社、外国人・外国法人など。法 第22条の3・第22条の4・第22条の5）',
        '同じ個人・会社が、ほかの団体にした寄附も合わせた年間の総額（法 第21条の3）',
        '写しを入れていない領収書等の中身（写しを入れたものは、読み取りと帳簿を比べます。読み取りが合っているかは、人が画像と見比べて確かめます）と、領収書等そのものが本物か',
        '支出の項目の分け方が正しいか・政治活動の支出として適切か',
        '資産等（土地・建物・預金・有価証券・貸付金・借入金など）の記載（法 第12条第1項第3号）',
        '同じ名前の別の人（同じ名前は同一の者として合算し、住所が違えば知らせます）',
    );
}
/** 決まりの出どころ。[題, 中身, 条] */
function sk_sources(): array
{
    return array(
        array('寄附をした者の記載', '同一の者からの寄附で、年間の合計が5万円を超えるものは、氏名・住所・職業（団体は名称・主たる事務所の所在地・代表者の氏名）と、金額・年月日を報告書に書く。', '政治資金規正法 第12条第1項第1号ロ・第9条第1項第1号ロ'),
        array('パーティーの対価の記載', '一のパーティーにつき、同一の者からの対価の合計が20万円を超えるものは、氏名・住所・職業と金額・年月日を書く。2027年1月1日以後に開催されるパーティーで、同日以後に受けた対価は、5万円を超えるもの。', '同法 第12条第1項第1号ト・令和7年法律第2号 附則第2条'),
        array('特定パーティー', '対価の収入が1,000万円以上のパーティーは、名称・開催年月日・開催場所・収入の金額・対価の支払をした者の数を書く。', '同法 第12条第1項第1号ヘ'),
        array('パーティーの対価の上限と受け方', '一のパーティーにつき、同一の者からは150万円まで。2026年1月1日以後に開催されるパーティーの対価は、口座への振込みで受ける（開催日に会場で受けるものなど、やむを得ないものは、遅滞なく口座に預け入れる）。', '同法 第22条の8第1項・第22条の8の2・令和6年法律第64号 附則第7条'),
        array('その他の収入・借入金', '寄附・党費会費・事業収入・借入金以外の収入で、1件10万円以上のものは、もとになった事実・金額・年月日を書く。借入金は、借入先と借入先ごとの金額を書く。', '同法 第12条第1項第1号リ・ヌ'),
        array('支出の明細', '経常経費（人件費・光熱水費・備品・消耗品費・事務所費）以外の支出で、1件5万円以上のものは、支出を受けた者の氏名・住所、目的・金額・年月日を書く。資金管理団体は人件費以外の支出が対象。国会議員関係政治団体は、人件費以外の支出で1件1万円を超えるものが対象。', '同法 第12条第1項第2号・第19条の5の2・第19条の10、施行規則 第7条第3項'),
        array('領収書等', '1件5万円以上の支出は、領収書等を徴する（国会議員関係政治団体は、すべての支出）。報告書には、明細を書く支出の領収書等の写しを付ける。徴し難い事情があったときは、その明細書か、目的を書いた書面と振込明細書の写し。', '同法 第11条第1項・第12条第2項・第19条の9・第19条の11'),
        array('寄附の上限', '個人から、政党・政治資金団体以外の同一の者へは年間150万円まで（資金管理団体の届出をした候補者本人からの特定寄附と、遺贈は除く）。政治団体から、政党・政治資金団体以外の同一の政治団体へは年間5,000万円まで。個人から政党・政治資金団体へは、合わせて年間2,000万円まで。', '同法 第22条第1項・第2項・第3項、第21条の3第1項第1号'),
        array('寄附のできない者・受け方', '会社・労働組合などの団体は、政党・政治資金団体以外には寄附できない。本人の名義以外の名義・匿名の寄附はできない（街頭・演説会などで政党・政治資金団体にする千円以下の寄附は除く）。政治資金団体への寄附は、口座への振込みによる（千円以下などは除く）。', '同法 第21条第1項・第22条の6第1項・第2項・第22条の6の2第1項'),
        array('繰越し・保存', '報告書には、翌年への繰越しの金額を書く。会計帳簿・明細書・領収書等・振込明細書は、報告書が公表された日から3年を経過する日まで保存する。', '同法 第12条第1項第2号の2・第16条第1項'),
        array('監査', '国会議員関係政治団体は、報告書を出す前に、登録政治資金監査人の政治資金監査を受ける。この台帳の点検は、監査の代わりになりません。', '同法 第19条の13第1項'),
    );
}
/** 確かめる先。 */
function sk_contacts(): array
{
    return array(
        array('都道府県の選挙管理委員会', '報告書の出し先・記載のしかた・個別の取扱い（1つの都道府県で活動する団体）'),
        array('総務省 自治行政局 選挙部 政治資金課', '報告書の出し先・記載のしかた（2つ以上の都道府県で活動する団体・政党・政治資金団体）、収支報告書の様式と記載要領'),
        array('登録政治資金監査人（弁護士・公認会計士・税理士）', '国会議員関係政治団体の政治資金監査'),
        array('e-Gov 法令検索', '政治資金規正法・施行令・施行規則の今の条文'),
    );
}

/** 点検の限界の断り書き（デモの説明のページ demo/index.php からも使うので、ここに置く・2026-12-28） */
function sk_disclaimer(): string { return 'この点検は、入力された帳簿の中で分かる範囲を機械的に確かめるものです。法令に違反しているかどうかを判定するものではなく、登録政治資金監査人の監査や、選挙管理委員会・総務省の確認の代わりにはなりません。'; }
