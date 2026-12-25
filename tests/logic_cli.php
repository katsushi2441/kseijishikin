<?php
// 決まりの試験: php tests/logic_cli.php（サーバーも通信も要らない）
declare(strict_types=1);
$dir = sys_get_temp_dir() . '/kseijishikin_test_' . getmypid();
define('SK_DATA_DIR', $dir); define('SK_OFFICE_NAME', '試験事務所'); define('SK_PASS', 'office-pass');
$_SERVER['REQUEST_URI'] = '/f/kseijishikin.php'; $_SESSION = array();
require __DIR__ . '/../public/kseijishikin.php';
register_shutdown_function(fn() => sk_rmtree($dir));
$n = 0; $bad = array();
function t(string $w, $got, $want): void { global $n, $bad; $n++; if ($got !== $want) { $bad[] = $w; echo '  NG  ' . $w . ': ' . json_encode($got, JSON_UNESCAPED_UNICODE) . '（答え ' . json_encode($want, JSON_UNESCAPED_UNICODE) . "）\n"; } }
function has(string $w, string $s, string $x, bool $in = true): void { t($w, str_contains($s, $x), $in); }
/** 帳簿・行を、試験用に作る（DB を通さない）。 */
function bk(string $kind = 'other', array $v = array()): array { return $v + array('id' => 1, 'org_name' => '試験の会', 'org_kind' => $kind, 'year' => '2026', 'carry_in' => 0, 'prev_carry_out' => '', 'cash_end' => '', 'bank_end' => ''); }
function in(string $kind, int $amt, string $name = '', array $v = array()): array { static $i = 0; $i++; return $v + array('id' => $i, 'date' => '2026-05-01', 'kind' => $kind, 'amount' => $amt, 'name' => $name, 'address' => '見本市1-1', 'job' => '会社員', 'party_id' => 0, 'method' => 'furikomi', 'special' => '', 'summary' => '', 'memo' => ''); }
function ex(string $kind, int $amt, array $v = array()): array { static $i = 0; $i++; return $v + array('id' => $i, 'date' => '2026-05-01', 'kind' => $kind, 'amount' => $amt, 'payee' => '見本商店', 'payee_address' => '見本市2-2', 'purpose' => '試験', 'receipt' => 'ari', 'memo' => ''); }
/** 点検して、出た記号の一覧（並べ替え済み）。 */
function codes(array $b, array $ins = array(), array $exs = array(), array $ps = array(), array $others = array()): array { $c = array_values(array_unique(array_column(sk_check($b, $ins, $exs, $ps, $others), 'code'))); sort($c); return $c; }
function hasc(string $w, array $codes, string $c, bool $in = true): void { t($w, in_array($c, $codes, true), $in); }

echo "■ 日付・金額\n";
foreach (array('2026-04-01' => '2026-04-01', '2026/4/1' => '2026-04-01', '２０２６年４月１日' => '2026-04-01', '令和8年4月1日' => '2026-04-01', 'R8.4.1' => '2026-04-01', '20260401' => '2026-04-01', '2024-02-29' => '2024-02-29', '2026-02-29' => '', '2026-04-31' => '', '2026-13-01' => '', 'あした' => '') as $k => $w) t('日付 ' . $k, sk_date((string)$k), $w);
foreach (array('1,234,000' => 1234000, '１２３４円' => 1234, '¥5000' => 5000, '0' => 0, '-1' => null, '1.5' => null, '12万' => null, '' => null, '1e5' => null, '1234567890123' => null) as $k => $w) t('金額 ' . $k, sk_amount((string)$k), $w);
[, $e] = sk_read(sk_spec('expense'), array('date' => '2026-02-30', 'kind' => 'jinken', 'amount' => '100')); has('無い日付を黙って空にしない', $e, '暦に無い');
[, $e] = sk_read(sk_spec('expense'), array('date' => '2026-02-03', 'kind' => 'zz', 'amount' => '100')); has('選ぶ欄に無い値を断る', $e, '選ぶ欄にありません');
[, $e] = sk_read(sk_spec('expense'), array('date' => '2026-02-03', 'kind' => 'jinken', 'amount' => '十万')); has('読めない金額を0にしない', $e, '整数で');
[, $e] = sk_read(sk_spec('book'), array('org_name' => 'x', 'org_kind' => 'other', 'year' => '26', 'carry_in' => '0')); has('年は西暦4桁', $e, '西暦4桁');
t('名前のならし：空白と全角', sk_norm('見本　花子 '), sk_norm('見本花子')); t('名前のならし：(株)', sk_norm('（株）見本商事'), sk_norm('株式会社見本商事')); t('名前のならし：㈱と全角英字', sk_norm('㈱ＡＢＣ'), sk_norm('株式会社abc'));

echo "■ 集計と繰越し\n";
$b = bk('other', array('carry_in' => 1000)); $t = sk_totals($b, array(in('kaihi', 500), in('kifu_kojin', 300, '甲')), array(ex('jinken', 200), ex('soshiki', 100)));
t('集計', array($t['in_year'], $t['in_total'], $t['ex_total'], $t['keijo'], $t['seiji'], $t['carry_out']), array(800, 1800, 300, 200, 100, 1500));
hasc('前年の繰越しが合えば出ない', codes(bk('other', array('carry_in' => 1000, 'prev_carry_out' => '1000'))), 'C01', false); hasc('前年の繰越しが違う', codes(bk('other', array('carry_in' => 1000, 'prev_carry_out' => '900'))), 'C01'); hasc('前年の欄が空なら見ない', codes(bk('other', array('carry_in' => 1000))), 'C01', false);
hasc('前年の繰越し0円と空は別', codes(bk('other', array('carry_in' => 1000, 'prev_carry_out' => '0'))), 'C01');
hasc('残高が合う', codes(bk('other', array('carry_in' => 1000, 'cash_end' => '100', 'bank_end' => '900'))), 'C02', false); hasc('残高が合わない', codes(bk('other', array('carry_in' => 1000, 'cash_end' => '100', 'bank_end' => '800'))), 'C02'); hasc('片方だけでは見ない', codes(bk('other', array('carry_in' => 1000, 'cash_end' => '100'))), 'C02', false);
hasc('繰越しがマイナス', codes(bk(), array(), array(ex('jinken', 10))), 'C03'); hasc('年が違う日付', codes(bk(), array(in('kaihi', 10, '', array('date' => '2027-01-01')))), 'D01'); hasc('0円', codes(bk(), array(in('kaihi', 0))), 'D02');

echo "■ 寄附：5万円を超える記載・上限・受けられない相手\n";
$no = array('address' => '', 'job' => '');
hasc('合計5万円ちょうどは K08', codes(bk(), array(in('kifu_kojin', 20000, '甲', $no), in('kifu_kojin', 30000, '甲', $no))), 'K01', false); hasc('合計5万円ちょうどは K08（帳簿）', codes(bk(), array(in('kifu_kojin', 50000, '甲', $no))), 'K08');
hasc('合計50,001円は K01', codes(bk(), array(in('kifu_kojin', 20000, '甲', $no), in('kifu_kojin', 30001, '甲 ', $no))), 'K01'); hasc('記載がそろっていれば出ない', codes(bk(), array(in('kifu_kojin', 60000, '甲'))), 'K01', false);
hasc('職業だけ無い', codes(bk(), array(in('kifu_kojin', 60000, '甲', array('job' => '')))), 'K01'); $f = sk_check(bk(), array(in('kifu_seiji', 60000, '乙の会', array('job' => ''))), array(), array()); has('団体は代表者の氏名と言う', $f[0]['text'], '代表者の氏名');
hasc('別の人は合算しない', codes(bk(), array(in('kifu_kojin', 30000, '甲', $no), in('kifu_kojin', 30000, '乙', $no))), 'K01', false);
hasc('名前の無い寄附', codes(bk(), array(in('kifu_kojin', 5000, ''))), 'K02'); hasc('政党の街頭の千円以下は出ない', codes(bk('party'), array(in('kifu_kojin', 1000, '', array('special' => 'gaito')))), 'K02', false); hasc('政党でも1,001円は出る', codes(bk('party'), array(in('kifu_kojin', 1001, '', array('special' => 'gaito')))), 'K02'); hasc('政党でない団体の街頭は出る', codes(bk('other'), array(in('kifu_kojin', 500, '', array('special' => 'gaito')))), 'K02');
hasc('個人150万円ちょうどは出ない', codes(bk(), array(in('kifu_kojin', 1500000, '甲'))), 'K03', false); hasc('個人150万1円', codes(bk(), array(in('kifu_kojin', 1000000, '甲'), in('kifu_kojin', 500001, '甲'))), 'K03');
hasc('特定寄附は上限から除く', codes(bk('kanri'), array(in('kifu_kojin', 3000000, '甲', array('special' => 'self')))), 'K03', false); hasc('遺贈は上限から除く', codes(bk(), array(in('kifu_kojin', 3000000, '甲', array('special' => 'izou')))), 'K03', false);
hasc('政党への個人の寄附に150万円はかからない', codes(bk('party'), array(in('kifu_kojin', 3000000, '甲'))), 'K03', false); hasc('政党への個人の寄附 2,000万円超', codes(bk('party'), array(in('kifu_kojin', 20000001, '甲'))), 'K07'); hasc('2,000万円ちょうどは出ない', codes(bk('party'), array(in('kifu_kojin', 20000000, '甲'))), 'K07', false);
hasc('政治団体から5,000万円超', codes(bk(), array(in('kifu_seiji', 50000001, '乙の会'))), 'K04'); hasc('5,000万円ちょうどは出ない', codes(bk(), array(in('kifu_seiji', 50000000, '乙の会'))), 'K04', false); hasc('政党にはかからない', codes(bk('party'), array(in('kifu_seiji', 60000000, '乙の会'))), 'K04', false);
foreach (array('other' => true, 'kokkai' => true, 'kanri' => true, 'party' => false, 'shikin' => false) as $k => $w) hasc('会社からの寄附 ' . $k, codes(bk($k), array(in('kifu_hojin', 10000, '見本商事'))), 'K05', $w);
hasc('政治資金団体：現金の寄附', codes(bk('shikin'), array(in('kifu_kojin', 5000, '甲', array('method' => 'genkin')))), 'K06'); hasc('政治資金団体：受け方が未確認', codes(bk('shikin'), array(in('kifu_kojin', 5000, '甲', array('method' => '')))), 'K06'); hasc('政治資金団体：千円以下', codes(bk('shikin'), array(in('kifu_kojin', 1000, '甲', array('method' => 'genkin')))), 'K06', false); hasc('ほかの団体の現金の寄附は出ない', codes(bk('other'), array(in('kifu_kojin', 5000, '甲', array('method' => 'genkin')))), 'K06', false);
hasc('同じ名前で住所が違う', codes(bk(), array(in('kifu_kojin', 1000, '甲', array('address' => 'A町')), in('kifu_kojin', 1000, '甲', array('address' => 'B町')))), 'N01'); hasc('住所が同じなら出ない', codes(bk(), array(in('kifu_kojin', 1000, '甲'), in('kifu_kojin', 1000, '甲'))), 'N01', false);

echo "■ パーティー\n";
$old = array(array('id' => 7, 'name' => '励ます会', 'held_on' => '2026-10-15', 'place' => '見本ホテル')); $new = array(array('id' => 7, 'name' => '励ます会', 'held_on' => '2027-01-01', 'place' => '見本ホテル')); $pa = array('party_id' => 7); $pn = $pa + $no;
hasc('2026年開催：20万円ちょうどは出ない', codes(bk(), array(in('party', 200000, '甲', $pn)), array(), $old), 'P02', false); hasc('2026年開催：20万1円', codes(bk(), array(in('party', 100000, '甲', $pn), in('party', 100001, '甲', $pn)), array(), $old), 'P02');
hasc('2027年開催：5万円ちょうどは出ない', codes(bk('other', array('year' => '2027')), array(in('party', 50000, '甲', $pn + array('date' => '2027-02-01'))), array(), $new), 'P02', false);
hasc('2027年開催：5万1円', codes(bk('other', array('year' => '2027')), array(in('party', 50001, '甲', $pn + array('date' => '2027-02-01'))), array(), $new), 'P02'); hasc('2026年開催の5万1円は出ない', codes(bk(), array(in('party', 50001, '甲', $pn)), array(), $old), 'P02', false);
hasc('記載がそろっていれば出ない', codes(bk(), array(in('party', 300000, '甲', $pa)), array(), $old), 'P02', false);
hasc('150万円ちょうどは出ない', codes(bk(), array(in('party', 1500000, '甲', $pa)), array(), $old), 'P01', false); hasc('150万1円', codes(bk(), array(in('party', 1500000, '甲', $pa), in('party', 1, '甲', $pa)), array(), $old), 'P01');
$two = array_merge($old, array(array('id' => 8, 'name' => '別の会', 'held_on' => '2026-11-01', 'place' => 'x'))); hasc('別のパーティーは合算しない', codes(bk(), array(in('party', 1000000, '甲', $pa), in('party', 1000000, '甲', array('party_id' => 8))), array(), $two), 'P01', false);
hasc('2026年開催：現金', codes(bk(), array(in('party', 20000, '甲', $pa + array('method' => 'genkin'))), array(), $old), 'P04'); hasc('2026年開催：振込み', codes(bk(), array(in('party', 20000, '甲', $pa)), array(), $old), 'P04', false);
hasc('2025年開催の現金は出ない', codes(bk('other', array('year' => '2025')), array(in('party', 20000, '甲', $pa + array('method' => 'genkin', 'date' => '2025-10-01'))), array(), array(array('id' => 7, 'name' => '励ます会', 'held_on' => '2025-10-15', 'place' => 'x'))), 'P04', false);
hasc('パーティーが選ばれていない', codes(bk(), array(in('party', 20000, '甲')), array(), $old), 'P05'); hasc('名前が無い', codes(bk(), array(in('party', 20000, '', $pa)), array(), $old), 'P06');
$many = array(); for ($i = 0; $i < 10; $i++) $many[] = in('party', 1000000, '人' . $i, $pa);
hasc('1,000万円以上で場所が無い', codes(bk(), $many, array(), array(array('id' => 7, 'name' => '励ます会', 'held_on' => '2026-10-15', 'place' => ''))), 'P03'); hasc('1,000万円以上でそろっている', codes(bk(), $many, array(), $old), 'P03', false); array_pop($many); hasc('900万円は出ない', codes(bk(), $many, array(), array(array('id' => 7, 'name' => '励ます会', 'held_on' => '', 'place' => ''))), 'P03', false);

echo "■ その他の収入・借入金・事業\n";
hasc('その他10万円以上で摘要なし', codes(bk(), array(in('sonota', 100000, '甲'))), 'S01'); hasc('99,999円は出ない', codes(bk(), array(in('sonota', 99999, '甲'))), 'S01', false); hasc('摘要があれば出ない', codes(bk(), array(in('sonota', 100000, '甲', array('summary' => '保険の返戻金')))), 'S01', false);
hasc('借入先なし', codes(bk(), array(in('kariire', 100000, ''))), 'S02'); hasc('事業の種類なし', codes(bk(), array(in('jigyo', 1000, '甲'))), 'S03');

echo "■ 支出：明細と領収書等\n";
$bare = array('payee' => '', 'payee_address' => '', 'purpose' => '');
foreach (array(
    array('other', 'soshiki', 49999, false), array('other', 'soshiki', 50000, true), array('other', 'jimusho', 500000, false), array('other', 'jinken', 500000, false),
    array('kanri', 'jimusho', 50000, true), array('kanri', 'jimusho', 49999, false), array('kanri', 'jinken', 500000, false),
    array('kokkai', 'jimusho', 10000, false), array('kokkai', 'jimusho', 10001, true), array('kokkai', 'soshiki', 10001, true), array('kokkai', 'jinken', 500000, false), array('party', 'soshiki', 50000, true), array('party', 'bihin', 50000, false),
) as $c) t('明細を書く支出 ' . $c[0] . ' ' . $c[1] . ' ' . $c[2], sk_needs_detail(ex($c[1], $c[2]), $c[0]), $c[3]);
hasc('明細の記載が足りない', codes(bk(), array(in('kaihi', 900000)), array(ex('soshiki', 50000, $bare))), 'E01'); hasc('明細がそろっている', codes(bk(), array(in('kaihi', 900000)), array(ex('soshiki', 50000))), 'E01', false);
hasc('明細の要らない支出は見ない', codes(bk(), array(in('kaihi', 900000)), array(ex('soshiki', 49999, $bare))), 'E01', false);
foreach (array('' => true, 'none' => true, 'ari' => false, 'furikomi' => false, 'nanshi' => false) as $rc => $w) hasc('明細を書く支出の領収書等 「' . $rc . '」', codes(bk(), array(in('kaihi', 900000)), array(ex('soshiki', 50000, array('receipt' => (string)$rc, 'memo' => 'x')))), 'E02', $w);
hasc('経常経費5万円以上で領収書等なしは E03', codes(bk(), array(in('kaihi', 900000)), array(ex('jimusho', 50000, array('receipt' => '')))), 'E03'); hasc('経常経費5万円未満は見ない', codes(bk(), array(in('kaihi', 900000)), array(ex('jimusho', 49999, array('receipt' => '')))), 'E03', false);
hasc('国会議員関係は少額も見る', codes(bk('kokkai'), array(in('kaihi', 900000)), array(ex('bihin', 300, array('receipt' => '')))), 'E03'); hasc('国会議員関係の人件費も見る', codes(bk('kokkai'), array(in('kaihi', 900000)), array(ex('jinken', 300, array('receipt' => 'none')))), 'E03');
$c = codes(bk(), array(in('kaihi', 900000)), array(ex('soshiki', 50000, array('receipt' => '')))); t('E02 と E03 を二重に出さない', array(in_array('E02', $c, true), in_array('E03', $c, true)), array(true, false));
hasc('徴し難かった事情が無い', codes(bk(), array(in('kaihi', 900000)), array(ex('soshiki', 50000, array('receipt' => 'nanshi')))), 'E04'); hasc('事情があれば出ない', codes(bk(), array(in('kaihi', 900000)), array(ex('soshiki', 50000, array('receipt' => 'nanshi', 'memo' => '自動販売機')))), 'E04', false);

echo "■ 二重の計上・団体どうし\n";
hasc('同じ日・相手・金額', codes(bk(), array(in('kifu_kojin', 1000, '甲'), in('kifu_kojin', 1000, '甲　'))), 'X01'); hasc('金額が違えば出ない', codes(bk(), array(in('kifu_kojin', 1000, '甲'), in('kifu_kojin', 2000, '甲'))), 'X01', false); hasc('会費は見ない', codes(bk(), array(in('kaihi', 1000, '甲'), in('kaihi', 1000, '甲'))), 'X01', false);
hasc('支出の二重', codes(bk(), array(in('kaihi', 900000)), array(ex('bihin', 1000), ex('bihin', 1000))), 'X01'); hasc('項目が違えば出ない', codes(bk(), array(in('kaihi', 900000)), array(ex('bihin', 1000), ex('chosa', 1000))), 'X01', false);
$me = bk('other', array('org_name' => '甲の会')); $ot = fn(array $ins, array $exs) => array(array('book' => bk('party', array('id' => 2, 'org_name' => '乙党支部')), 'ins' => $ins, 'exs' => $exs));
hasc('出した額と受けた額が合う', codes($me, array(in('kaihi', 900000)), array(ex('kifu', 100000, array('payee' => '乙党支部'))), array(), $ot(array(in('kifu_seiji', 100000, '甲の会')), array())), 'X02', false);
hasc('受けた側が少ない', codes($me, array(in('kaihi', 900000)), array(ex('kifu', 100000, array('payee' => '乙党支部'))), array(), $ot(array(in('kifu_seiji', 60000, '甲の会')), array())), 'X02'); hasc('受けた側に無い', codes($me, array(in('kaihi', 900000)), array(ex('kifu', 100000, array('payee' => '乙党支部'))), array(), $ot(array(), array())), 'X02');
hasc('こちらが受けた額と、相手の支出が違う', codes($me, array(in('kofukin', 500000, '乙党支部')), array(), array(), $ot(array(), array(ex('kifu', 300000, array('payee' => '甲の会'))))), 'X02'); hasc('相手の支出に無い', codes($me, array(in('kifu_seiji', 500000, '乙党支部')), array(), array(), $ot(array(), array())), 'X02');
hasc('やりとりが無ければ出ない', codes($me, array(in('kaihi', 1000)), array(), array(), $ot(array(in('kaihi', 5)), array(ex('bihin', 5)))), 'X02', false);
$f = sk_check(bk(), array(in('kifu_kojin', 60000, '甲', $no), in('kifu_kojin', 2000000, '丙')), array(), array()); t('「直す」が先に並ぶ', array_column($f, 'lv'), array('fix', 'chk'));
t('不備の無い帳簿は0件', sk_check(bk('kokkai', array('carry_in' => 100, 'prev_carry_out' => '100', 'cash_end' => '0', 'bank_end' => '70200')), array(in('kifu_kojin', 60000, '甲'), in('kaihi', 30000)), array(ex('soshiki', 19900)), array()), array());
foreach (sk_rule_list() as $code => $r) t('点検の一覧の区分 ' . $code, in_array($r[1], array('fix', 'chk'), true) && $r[2] !== '', true);

echo "■ 画面と同じ道すじ（DB・取り込み・書き出し・AI の窓口）\n";
$id = sk_insert('books', array('org_name' => '試験太郎後援会', 'org_kind' => 'kokkai', 'year' => '2026', 'carry_in' => 0, 'prev_carry_out' => '', 'cash_end' => '', 'bank_end' => '', 'note' => '')); $B = sk_book($id);
$pid = sk_insert('parties', array('book_id' => $id, 'name' => '励ます会', 'held_on' => '2026-10-15', 'place' => '見本ホテル'));
[$k, $errs] = sk_import($B, 'ins', "年月日,項目,金額,名前,住所,職業,パーティー,受け方,特例,摘要,メモ\n2026/4/1,寄附（個人から）,\"60,000\",見本 花子,見本市1-1,,,口座への振込み,,,\n令和8年10月1日,政治資金パーティーの対価,20000,見本 三郎,見本市2,会社員,励ます会,現金,,,\n"); t('収入の取り込み', array($k, $errs), array(2, array()));
$r = sk_ins($id); t('取り込んだ値', array($r[0]['date'], $r[0]['kind'], $r[0]['amount'], $r[0]['method'], $r[1]['date'], (int)$r[1]['party_id']), array('2026-04-01', 'kifu_kojin', 60000, 'furikomi', '2026-10-01', $pid));
[$k, $errs] = sk_import($B, 'ins', "年月日,項目,金額\n2026-04-01,寄附（個人から）,1000\n2026-02-30,寄附（個人から）,1000\n2026-04-02,きふ,1000\n"); t('1行でも読めなければ入れない', array($k, count($errs), count(sk_ins($id))), array(0, 2, 2)); has('どの行かを知らせる', implode("\n", $errs), '3行目'); has('項目の書き方を知らせる', implode("\n", $errs), '4行目');
[$k, $errs] = sk_import($B, 'ins', "年月日,項目,金額,パーティー\n2026-04-01,政治資金パーティーの対価,1000,無い会\n"); has('無いパーティーの名前', implode("\n", $errs), '先に「パーティー」'); [$k, $errs] = sk_import($B, 'ins', "年月日,項目,金額\n2026-04-01,政治資金パーティーの対価,1000\n"); has('パーティーの無い対価', implode("\n", $errs), 'どのパーティーか');
[$k, $errs] = sk_import($B, 'ins', "日付,項目\n2026-04-01,x\n"); has('見出しが足りない', implode("\n", $errs), '「年月日」の列がありません'); [$k, $errs] = sk_import($B, 'exs', ''); t('空の CSV', $k, 0);
[$k, $errs] = sk_import($B, 'exs', mb_convert_encoding("年月日,項目,金額,支出を受けた者,住所,目的,領収書等,メモ\n2026-05-01,組織活動費,38500,見本印刷,,案内状,,\n2026-05-02,人件費,80000,,,給与,領収書等がある,\n", 'SJIS-win', 'UTF-8')); t('支出の取り込み（Shift_JIS）', array($k, $errs), array(2, array()));
$c = array_column(sk_findings(sk_book($id)), 'code'); foreach (array('K01', 'P04', 'E01', 'E02', 'C03') as $x) hasc('DB からの点検 ' . $x, $c, $x); t('直す・確かめるの数', sk_count_lv(sk_findings(sk_book($id))), array('fix' => 3, 'chk' => 2));
t('式になる文字に \' を付ける', array(sk_csv_cell('=1+1'), sk_csv_cell(' ＠x'), sk_csv_cell('-500'), sk_csv_cell('見本')), array("'=1+1", "' ＠x", '-500', '見本'));
$m = sk_mcp_cmd('books', array()); t('窓口：帳簿の一覧', array($m['books'][0]['org_name'], $m['books'][0]['findings']), array('試験太郎後援会', array('fix' => 3, 'chk' => 2)));
$m = sk_mcp_cmd('summary', array('book_id' => $id)); t('窓口：集計', array($m['income_year'], $m['expense_total'], $m['carry_out']), array(80000, 118500, -38500 + 0));
$m = sk_mcp_cmd('findings', array('book_id' => $id)); $j = json_encode($m, JSON_UNESCAPED_UNICODE); has('窓口：点検の中身', $j, 'K01'); has('窓口は住所を出さない', $j, '見本市1-1', false); has('窓口は断りを付ける', $j, '監査');
t('窓口：無い帳簿', sk_mcp_cmd('findings', array('book_id' => 999))['_code'], 404); t('窓口：知らない cmd', sk_mcp_cmd('delete', array())['_code'], 400); t('窓口：書き込む cmd は無い', sk_mcp_cmd('import', array())['_code'], 400);
t('対価でないのにパーティーを選ぶ', sk_check_income(array('amount' => 1, 'kind' => 'kaihi', 'party_id' => 3, 'special' => ''), $B) !== '', true); t('寄附でないのに特例', sk_check_income(array('amount' => 1, 'kind' => 'kaihi', 'party_id' => 0, 'special' => 'izou'), $B) !== '', true);

if (is_file(__DIR__ . '/../demo/demo_seed/seed.php')) {   // 配布の zip には demo/ が無い
echo "■ デモの見本\n";
require __DIR__ . '/../demo/demo_seed/seed.php'; sk_exec('DELETE FROM incomes'); sk_exec('DELETE FROM expenses'); sk_exec('DELETE FROM parties'); sk_exec('DELETE FROM books'); sk_demo_seed_run(sk_db());
$bs = sk_books(); t('見本の帳簿は2つ', count($bs), 2); $all = array(); foreach ($bs as $x) $all[$x['org_name']] = array_values(array_unique(array_column(sk_findings($x), 'code')));
foreach (array('C01', 'C02', 'D01', 'K01', 'K02', 'K03', 'K05', 'K08', 'P02', 'P04', 'S01', 'E01', 'E02', 'E03', 'E04', 'X01', 'X02') as $x) hasc('見本に出る ' . $x, $all['見本太郎後援会'], $x);
hasc('見本：政党の支部は会社の寄附で出ない', $all['見本党 見本県第1区総支部'], 'K05', false); hasc('見本：支部の側にも食い違いが出る', $all['見本党 見本県第1区総支部'], 'X02');
foreach (array('incomes' => array('name', 'address'), 'expenses' => array('payee', 'payee_address')) as $tb => $cols) foreach (sk_all('SELECT * FROM ' . $tb) as $r) foreach ($cols as $cc) if ($r[$cc] !== '') t('見本の名前・住所は「見本」入り ' . $r[$cc], str_contains($r[$cc], '見本'), true);
}

echo ($bad ? "\n" . count($bad) . ' 件 NG / ' : "\nすべて通過 ") . $n . " 件\n";
exit($bad ? 1 : 0);
