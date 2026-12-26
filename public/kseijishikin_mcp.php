<?php
/**
 * Kurage 政治資金台帳 — MCP サーバー（手元の PC に置くブリッジ・1ファイル・依存ライブラリなし）。
 *
 * サーバーに置いた kseijishikin.php の AI の窓口（?api=mcp）を、HTTPS 越しに Claude Code / Claude Desktop / Codex などの AI につなぐ。
 * AI ができるのは、読むこと（帳簿の一覧・集計・点検の結果・決まり）だけ。登録・変更・削除・取り込みはできない。
 * 寄附をした者・支出を受けた者の住所、職業、メモは、サーバーの側で出さない（名前と金額は、点検の結果に出る）。
 *
 * サーバー側の準備: kseijishikin_config.php に合言葉を入れる（未定義・空なら窓口は閉じている）
 *   define('SK_API_TOKEN', '（php -r "echo bin2hex(random_bytes(32));" で作った文字列）');
 *
 * 手元の PC での登録（Claude Code）:
 *   claude mcp add kseijishikin \
 *     -e KSEIJISHIKIN_URL=https://example.jp/seiji/kseijishikin.php \
 *     -e KSEIJISHIKIN_TOKEN=（サーバーに入れた合言葉） \
 *     -- php /path/to/kseijishikin_mcp.php
 *
 * プロトコル: MCP stdio transport（JSON-RPC 2.0・1行1メッセージ）。
 * MIT License / (c) 株式会社エクスブリッジ
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$URL = getenv('KSEIJISHIKIN_URL') ?: '';
$TOKEN = getenv('KSEIJISHIKIN_TOKEN') ?: '';

if ($URL === '' || $TOKEN === '') {
    fwrite(STDERR, "KSEIJISHIKIN_URL と KSEIJISHIKIN_TOKEN を環境変数で渡してください。\n例: claude mcp add kseijishikin -e KSEIJISHIKIN_URL=https://example.jp/seiji/kseijishikin.php -e KSEIJISHIKIN_TOKEN=xxxx -- php " . __FILE__ . "\n");
    exit(1);
}
if (stripos($URL, 'https://') !== 0 && stripos($URL, 'http://127.0.0.1') !== 0 && stripos($URL, 'http://localhost') !== 0) {
    fwrite(STDERR, "KSEIJISHIKIN_URL は https:// で指定してください（合言葉と帳簿の情報が平文で流れるため）。\n");
    exit(1);
}

function sk_api(string $cmd, array $args): array
{
    $ch = curl_init($GLOBALS['URL'] . (strpos($GLOBALS['URL'], '?') === false ? '?' : '&') . 'api=mcp');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['cmd' => $cmd, 'args' => $args], JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-KSEIJISHIKIN-Token: ' . $GLOBALS['TOKEN']],
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_FOLLOWLOCATION => false,
    ]);
    $body = curl_exec($ch); $err = curl_error($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($body === false) { return [false, 'サーバーにつながりません: ' . $err]; }
    $j = json_decode((string)$body, true);
    if (!is_array($j)) { return [false, 'API の応答が JSON ではありません（HTTP ' . $code . '）。KSEIJISHIKIN_URL が kseijishikin.php を指しているか確かめてください。']; }
    if (empty($j['ok'])) { return [false, (string)($j['error'] ?? 'エラー（HTTP ' . $code . '）')]; }
    return [true, json_encode($j['result'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)];
}

$S = fn(array $props, array $req = []) => ['type' => 'object', 'properties' => $props ?: new stdClass(), 'required' => $req];
$int = fn(string $d) => ['type' => 'integer', 'description' => $d];
$str = fn(string $d) => ['type' => 'string', 'description' => $d];
$en = fn(array $e, string $d) => ['type' => 'string', 'enum' => $e, 'description' => $d];
$TOOLS = [
    ['name' => 'sk_books', 'description' => '帳簿（団体と年）の一覧と、点検で「直す」「確かめる」に出ている件数。', 'inputSchema' => $S([])],
    ['name' => 'sk_summary', 'description' => '帳簿の集計：項目ごとの収入・支出、前年からの繰越額、翌年への繰越し。', 'inputSchema' => $S(['book_id' => $int('帳簿の id（sk_books で分かる）')], ['book_id'])],
    ['name' => 'sk_findings', 'description' => '帳簿の点検の結果（記載もれ・計算の食い違い・上限・領収書等・二重の計上・団体どうしの食い違い）と、この台帳で確かめられないこと。法令に違反しているかどうかの判定ではない。', 'inputSchema' => $S(['book_id' => $int('帳簿の id（sk_books で分かる）')], ['book_id'])],
    ['name' => 'sk_report', 'description' => '収支報告書の様式（施行規則 別記第14号様式）の順に並べた下書きの、総括表（収入・寄附・支出・資産等の有無）と、出す前に埋めること。名前・住所の入る内訳は出さない。', 'inputSchema' => $S(['book_id' => $int('帳簿の id（sk_books で分かる）')], ['book_id'])],
    ['name' => 'sk_receipts', 'description' => '入れた領収書の枚数（まだ読んでいない・AI が読んだ・人が確かめた・帳簿の行に付いた）と、帳簿の支出との突き合わせの結果（金額・年月日・相手の食い違い、行の決まっていない領収書、同じ領収書）。画像と住所は出さない。', 'inputSchema' => $S(['book_id' => $int('帳簿の id（sk_books で分かる）')], ['book_id'])],
    ['name' => 'sk_bank', 'description' => '入れた口座の明細の行数（帳簿と合った・人が付けた・帳簿に入れない・未定）と、帳簿の収入・支出との突き合わせの結果（明細にあって帳簿に無い入出金、帳簿では振込みなのに明細に無い収入、残高のつながらない所）。明細の摘要が入る。', 'inputSchema' => $S(['book_id' => $int('帳簿の id（sk_books で分かる）')], ['book_id'])],
    ['name' => 'sk_rules', 'description' => '点検に使っている決まりと、条文の出どころ。', 'inputSchema' => $S([])],
];
$MAP = ['sk_books' => 'books', 'sk_summary' => 'summary', 'sk_findings' => 'findings', 'sk_report' => 'report', 'sk_receipts' => 'receipts', 'sk_bank' => 'bank', 'sk_rules' => 'rules'];

function reply($id, array $result): void { fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result], JSON_UNESCAPED_UNICODE) . "\n"); fflush(STDOUT); }
function reply_err($id, int $code, string $msg): void { fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $msg]], JSON_UNESCAPED_UNICODE) . "\n"); fflush(STDOUT); }

while (($line = fgets(STDIN)) !== false) {
    $line = trim($line);
    if ($line === '') { continue; }
    $m = json_decode($line, true);
    if (!is_array($m)) { reply_err(null, -32700, 'Parse error'); continue; }
    $id = $m['id'] ?? null;
    $method = (string)($m['method'] ?? '');
    if ($id === null) { continue; }   // 通知（notifications/initialized など）には返事をしない
    switch ($method) {
        case 'initialize':
            reply($id, ['protocolVersion' => (string)($m['params']['protocolVersion'] ?? '2025-06-18'), 'capabilities' => ['tools' => new stdClass()],
                'serverInfo' => ['name' => 'kseijishikin', 'version' => '0.1.0'],
                'instructions' => 'Kurage 政治資金台帳（政治団体の会計帳簿を、収支報告書を出す前に点検する台帳）の窓口です。読むだけで、帳簿は書き換えられません。点検の結果は、入力された帳簿の中で分かる範囲を機械的に確かめたもので、法令に違反しているかどうかの判定ではなく、登録政治資金監査人の監査の代わりにもなりません。「直す」「確かめる」の区分と、条文の出どころを添えて伝えてください。帳簿に入っていない収入・支出は見つけられないことも伝えてください。']);
            break;
        case 'ping': reply($id, []); break;
        case 'tools/list': reply($id, ['tools' => $TOOLS]); break;
        case 'tools/call':
            $name = (string)($m['params']['name'] ?? '');
            $args = (array)($m['params']['arguments'] ?? []);
            if (!isset($MAP[$name])) {
                reply($id, ['content' => [['type' => 'text', 'text' => 'この機能は使えません: ' . $name]], 'isError' => true]); break;
            }
            [$ok, $text] = sk_api($MAP[$name], $args);
            reply($id, ['content' => [['type' => 'text', 'text' => $text]], 'isError' => !$ok]);
            break;
        default: reply_err($id, -32601, 'Method not found: ' . $method);
    }
}
