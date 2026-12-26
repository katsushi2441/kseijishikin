<?php
// デモの見本。団体・人・会社は、すべて架空です。点検のいろいろな結果が出るように、わざと不備を入れてあります。
function sk_demo_seed_run(PDO $db): void
{
    $now = date('Y-m-d H:i:s');
    $ins = function (string $t, array $v) use ($db, $now): int { $v += array('created_at' => $now, 'updated_at' => $now); $db->prepare('INSERT INTO ' . $t . ' (' . implode(', ', array_keys($v)) . ') VALUES (' . implode(', ', array_fill(0, count($v), '?')) . ')')->execute(array_values($v)); return (int)$db->lastInsertId(); };
    $db->beginTransaction();
    // 1. 国会議員関係政治団体
    $a = $ins('books', array('org_name' => '見本太郎後援会', 'org_kind' => 'kokkai', 'year' => '2026', 'carry_in' => 1250000, 'prev_carry_out' => '1205000', 'cash_end' => '30000', 'bank_end' => '2400000', 'note' => '見本のデータです'));
    $p = $ins('parties', array('book_id' => $a, 'name' => '見本太郎君を励ます会', 'held_on' => '2026-10-15', 'place' => '見本市 見本ホテル'));
    $I = fn(string $d, string $k, int $amt, string $name = '', string $adr = '', string $job = '', array $x = array()) => $ins('incomes', array('book_id' => $a, 'date' => $d, 'kind' => $k, 'amount' => $amt, 'name' => $name, 'address' => $adr, 'job' => $job) + $x);
    for ($m = 1; $m <= 6; $m++) $I(sprintf('2026-%02d-10', $m), 'kaihi', 3000 * (10 + $m), '', '', '', array('summary' => '会費（' . (10 + $m) . '人）', 'method' => 'furikomi'));
    $I('2026-03-05', 'kifu_kojin', 30000, '見本 花子', '見本県見本市見本町1-2-3', '', array('method' => 'furikomi'));
    $I('2026-09-18', 'kifu_kojin', 30000, '見本 花子', '見本県見本市見本町1-2-3', '', array('method' => 'furikomi'));
    $I('2026-02-20', 'kifu_kojin', 1000000, '見本 次郎', '見本県見本市中央4-5', '会社役員', array('method' => 'furikomi'));
    $I('2026-11-02', 'kifu_kojin', 600000, '見本 次郎', '見本県見本市中央4-5', '会社役員', array('method' => 'furikomi'));
    $I('2026-04-12', 'kifu_kojin', 20000, '見本 五郎', '', '', array('method' => 'genkin'));
    $I('2026-05-30', 'kifu_kojin', 10000, '', '', '', array('method' => 'genkin', 'memo' => '集会の受付で受けた'));
    $I('2026-06-25', 'kifu_hojin', 100000, '株式会社見本商事', '見本県見本市港6-7', '見本 六郎', array('method' => 'furikomi'));
    $I('2026-07-01', 'kifu_seiji', 500000, '見本党 見本県第1区総支部', '見本県見本市本町8-9', '見本 太郎', array('method' => 'furikomi'));
    $I('2026-09-20', 'party', 200000, '見本建設株式会社', '', '', array('party_id' => $p, 'method' => 'furikomi'));
    $I('2026-10-05', 'party', 100000, '見本建設株式会社', '', '', array('party_id' => $p, 'method' => 'furikomi'));
    $I('2026-10-15', 'party', 20000, '見本 三郎', '見本県見本市東1-1', '自営業', array('party_id' => $p, 'method' => 'genkin'));
    $I('2026-10-01', 'party', 20000, '見本 四郎', '見本県見本市西2-2', '会社員', array('party_id' => $p, 'method' => 'furikomi'));
    $I('2026-10-01', 'party', 20000, '見本 四郎', '見本県見本市西2-2', '会社員', array('party_id' => $p, 'method' => 'furikomi'));
    foreach (array('見本 七海', '見本 八重', '見本 九十九', '見本工業株式会社', '見本 十和') as $i => $n) $I('2026-09-2' . ($i + 1), 'party', 20000 * ($i + 1), $n, '見本県見本市南' . ($i + 1) . '-3', $i === 3 ? '見本 工' : '会社員', array('party_id' => $p, 'method' => 'furikomi'));
    $I('2026-08-08', 'sonota', 150000, '見本保険株式会社', '', '', array('method' => 'furikomi'));
    $I('2026-12-20', 'sonota', 312, '見本銀行', '', '', array('summary' => '預金の利子', 'method' => 'furikomi'));
    $E = fn(string $d, string $k, int $amt, string $payee = '', string $adr = '', string $purpose = '', string $rc = '', string $memo = '') => $ins('expenses', array('book_id' => $a, 'date' => $d, 'kind' => $k, 'amount' => $amt, 'payee' => $payee, 'payee_address' => $adr, 'purpose' => $purpose, 'receipt' => $rc, 'memo' => $memo));
    for ($m = 1; $m <= 12; $m++) $E(sprintf('2026-%02d-25', $m), 'jinken', 80000, '', '', '事務員の給与', 'ari');
    for ($m = 1; $m <= 12; $m++) $E(sprintf('2026-%02d-27', $m), 'jimusho', 55000, '見本不動産株式会社', '見本県見本市本町3-3', '事務所の家賃', 'furikomi');
    $E('2026-10-16', 'jigyo', 880000, '見本ホテル', '見本県見本市駅前1-1', '励ます会の会場費・飲食費', 'ari');
    $E('2026-09-01', 'jigyo', 38500, '株式会社見本印刷', '', '励ます会の案内状の印刷', '');
    $E('2026-04-03', 'bihin', 8800, '見本文具店', '見本県見本市本町5-5', 'コピー用紙', '');
    $E('2026-05-14', 'chosa', 12100, '見本書店', '見本県見本市駅前2-2', '資料の書籍', 'nanshi');
    $E('2026-06-18', 'soshiki', 66000, '見本会館', '見本県見本市北7-7', '', 'ari');
    $E('2026-07-20', 'kifu', 100000, '見本党 見本県第1区総支部', '見本県見本市本町8-9', '寄附', 'ari');
    $E('2026-03-15', 'kounetsu', 6600, '見本電力株式会社', '', '電気代', 'ari');
    $E('2027-01-05', 'kounetsu', 7150, '見本電力株式会社', '', '電気代（12月分）', 'ari');
    // 2. 政党の支部（上の団体との、寄附の食い違いを見る）
    $b = $ins('books', array('org_name' => '見本党 見本県第1区総支部', 'org_kind' => 'party', 'year' => '2026', 'carry_in' => 800000, 'prev_carry_out' => '800000', 'cash_end' => '', 'bank_end' => '', 'note' => '見本のデータです'));
    $I2 = fn(string $d, string $k, int $amt, string $name, string $adr, string $job, array $x = array()) => $ins('incomes', array('book_id' => $b, 'date' => $d, 'kind' => $k, 'amount' => $amt, 'name' => $name, 'address' => $adr, 'job' => $job) + $x);
    $I2('2026-04-20', 'kofukin', 2000000, '見本党本部', '見本都見本区1-1', '見本 党首', array('method' => 'furikomi'));
    $I2('2026-06-10', 'kifu_hojin', 300000, '株式会社見本商事', '見本県見本市港6-7', '見本 六郎', array('method' => 'furikomi'));
    $I2('2026-07-20', 'kifu_seiji', 100000, '見本太郎後援会', '見本県見本市本町3-3', '見本 太郎', array('method' => 'furikomi'));
    $E2 = fn(string $d, string $k, int $amt, string $payee, string $adr, string $purpose, string $rc) => $ins('expenses', array('book_id' => $b, 'date' => $d, 'kind' => $k, 'amount' => $amt, 'payee' => $payee, 'payee_address' => $adr, 'purpose' => $purpose, 'receipt' => $rc));
    $E2('2026-07-01', 'kifu', 300000, '見本太郎後援会', '見本県見本市本町3-3', '寄附', 'ari');
    $E2('2026-05-12', 'soshiki', 120000, '見本会館', '見本県見本市北7-7', '支部大会の会場費', 'ari');
    $E2('2026-08-22', 'jigyo', 250000, '株式会社見本印刷', '見本県見本市工場町9-1', '支部の会報の印刷', 'ari');
    // 収支報告書の様式のための事項（表紙・費目・資産等）。員数と、1行の事業費の区分は、わざと入れていない。
    $up = fn(string $sql, array $v) => $db->prepare($sql)->execute($v);
    $up("UPDATE books SET kana = ?, office = ?, rep = ?, kaikei = ?, tanto = ?, c_kubun = 'other', c_area = 'pref', c_kanri = 'ari', c_kanri_shoku = ?, c_kanri_name = ?, c_kokkai = 'k1', c_kokkai_name = ?, c_kokkai_shoku = ? WHERE id = ?",
        array('みほんたろうこうえんかい', '見本県見本市本町3-3', '見本 太郎', '見本 会計', '見本 事務', '衆議院議員見本県第1区選挙区（現職）', '見本 太郎', '見本 太郎', '衆議院議員（現職）', $a));
    $up("UPDATE books SET kana = ?, office = ?, rep = ?, kaikei = ?, c_kubun = 'shibu', c_area = 'pref', c_kanri = 'nashi' WHERE id = ?", array('みほんとう みほんけんだい1くそうしぶ', '見本県見本市本町8-9', '見本 太郎', '見本 経理', $b));
    $up("UPDATE expenses SET jsub = 'party', sub = ? WHERE book_id = ? AND payee = ?", array('見本太郎君を励ます会開催事業費', $a, '見本ホテル'));
    foreach (array('soshiki' => '行事費', 'kifu' => '寄附金', 'chosa' => '資料費') as $k => $sub) $up("UPDATE expenses SET sub = ? WHERE book_id = ? AND kind = ?", array($sub, $a, $k));
    $up("UPDATE incomes SET ptype = 'hojin' WHERE book_id = ? AND kind = 'party' AND name LIKE ?", array($a, '%株式会社'));
    $up("UPDATE incomes SET ptype = 'kojin' WHERE book_id = ? AND kind = 'party' AND ptype = ''", array($a));
    $ins('assets', array('book_id' => $a, 'kind' => 'yokin', 'summary' => '残高', 'amount' => 1000000, 'date' => '', 'note' => '見本銀行 定期預金'));
    $up("UPDATE expenses SET jsub = 'kikanshi', sub = ? WHERE book_id = ? AND kind = 'jigyo'", array('印刷費', $b));
    foreach (array('soshiki' => '大会費', 'kifu' => '寄附金') as $k => $sub) $up("UPDATE expenses SET sub = ? WHERE book_id = ? AND kind = ?", array($sub, $b, $k));
    // 見本の領収書（画像は demo_seed/receipts/）。2枚は読み取りと行が入っていて、3枚は「まだ読んでいない」。
    $src = __DIR__ . '/receipts'; $dst = sk_dir() . '/receipts/' . $a; if (is_dir($src) && (is_dir($dst) || @mkdir($dst, 0700, true))) {
        $eid = fn(string $payee, int $amt) => (int)$db->query("SELECT id FROM expenses WHERE book_id = " . (int)$a . " AND amount = " . $amt . " AND payee = " . $db->quote($payee))->fetchColumn();
        $rc = function (string $f, array $v = array()) use ($ins, $src, $dst, $a): void { if (!is_file("$src/$f.jpg") || !@copy("$src/$f.jpg", "$dst/$f.jpg")) return;
            $ins('receipts', $v + array('book_id' => $a, 'file' => "$f.jpg", 'mime' => 'image/jpeg', 'sha' => (string)hash_file('sha256', "$src/$f.jpg"), 'size' => (int)filesize("$src/$f.jpg"), 'orig' => "見本_$f.jpg")); };
        $rc('hotel', array('state' => 'read', 'checked' => '1', 'expense_id' => $eid('見本ホテル', 880000), 'r_date' => '2026-10-16', 'r_amount' => '880000', 'r_payee' => '見本ホテル', 'r_address' => '見本県見本市駅前1-1', 'r_purpose' => '励ます会 会場費・飲食費として', 'r_to' => '見本太郎後援会 様'));
        $rc('insatsu', array('state' => 'read', 'expense_id' => $eid('株式会社見本印刷', 38500), 'r_date' => '2026-09-01', 'r_amount' => '35800', 'r_payee' => '株式会社見本印刷', 'r_address' => '見本県見本市工場町9-1', 'r_purpose' => '案内状 印刷代として', 'r_to' => '見本太郎後援会 様'));
        foreach (array('shoten', 'bungu', 'taxi') as $f) $rc($f);
    }
    // 見本の口座の明細（1月〜6月）。帳簿に無い出金2行・入金1行と、現金の引き出し1行を入れてある。帳簿の 6/25 の振込みの寄附は、明細に無い。
    $bal = 1180000; $bl = function (string $d, int $out, int $in, string $sum, array $x = array()) use ($ins, $a, &$bal): void { $bal += $in - $out; $l = array('date' => $d, 'out_amt' => $out, 'in_amt' => $in, 'balance' => (string)$bal, 'summary' => $sum);
        $ins('bank_lines', $l + $x + array('book_id' => $a, 'account' => '見本銀行 本店 普通', 'k' => sk_kz_key('見本銀行 本店 普通', $l))); };
    $B = array(); for ($m = 1; $m <= 6; $m++) { $B[] = array(sprintf('2026-%02d-10', $m), 0, 3000 * (10 + $m), '振込 ミホンコウエンカイ カイヒ'); $B[] = array(sprintf('2026-%02d-25', $m), 80000, 0, '振込 ミホン ジムイン'); $B[] = array(sprintf('2026-%02d-27', $m), 55000, 0, '振込 ミホンフドウサン（カ'); }
    $B[] = array('2026-02-20', 0, 1000000, '振込 ミホン ジロウ'); $B[] = array('2026-03-05', 0, 30000, '振込 ミホン ハナコ'); $B[] = array('2026-03-16', 6600, 0, '口座振替 ミホンデンリヨク');
    $B[] = array('2026-04-01', 100000, 0, 'カード 現金', array('skip' => 'genkin', 'note' => '小口の現金')); $B[] = array('2026-04-28', 440, 0, '振込手数料'); $B[] = array('2026-05-20', 33000, 0, '振込 カ）ミホンコウコク'); $B[] = array('2026-06-05', 0, 50000, '振込 ミホン イチロウ'); $B[] = array('2026-06-18', 66000, 0, '振込 ミホンカイカン');
    usort($B, fn($x, $y) => array($x[0], $x[1]) <=> array($y[0], $y[1])); foreach ($B as $x) $bl($x[0], $x[1], $x[2], $x[3], $x[4] ?? array());
    $db->commit();
}
