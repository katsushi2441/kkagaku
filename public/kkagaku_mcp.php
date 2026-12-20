<?php
/**
 * Kurage 化学物質管理台帳 — MCP サーバー（手元の PC に置くブリッジ・1ファイル・依存ライブラリなし）。
 *
 * サーバーに置いた kkagaku.php の AI の窓口（?api=mcp）を、HTTPS 越しに Claude Code / Claude Desktop / Codex などの AI につなぐ。
 * AI は読むだけ：製品と成分（法令の一覧との照合つき）、照合の結果、リスクアセスメントの記録、期限の一覧、選任の記録、一覧の検索。
 * 製品・記録・選任の登録や変更はできない（決めるのは人）。
 *
 * サーバー側の準備: kkagaku_config.php に合言葉を入れる（未定義・空なら窓口は閉じている）
 *   define('KK_API_TOKEN', '（php -r "echo bin2hex(random_bytes(32));" で作った文字列）');
 *
 * 手元の PC での登録（Claude Code）:
 *   claude mcp add kkagaku \
 *     -e KKAGAKU_URL=https://example.co.jp/kagaku/kkagaku.php \
 *     -e KKAGAKU_TOKEN=（サーバーに入れた合言葉） \
 *     -- php /path/to/kkagaku_mcp.php
 *
 * プロトコル: MCP stdio transport（JSON-RPC 2.0・1行1メッセージ）。
 * MIT License / (c) 株式会社エクスブリッジ
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$URL = getenv('KKAGAKU_URL') ?: '';
$TOKEN = getenv('KKAGAKU_TOKEN') ?: '';

if ($URL === '' || $TOKEN === '') {
    fwrite(STDERR, "KKAGAKU_URL と KKAGAKU_TOKEN を環境変数で渡してください。\n例: claude mcp add kkagaku -e KKAGAKU_URL=https://example.co.jp/kagaku/kkagaku.php -e KKAGAKU_TOKEN=xxxx -- php " . __FILE__ . "\n");
    exit(1);
}
if (stripos($URL, 'https://') !== 0 && stripos($URL, 'http://127.0.0.1') !== 0 && stripos($URL, 'http://localhost') !== 0) {
    fwrite(STDERR, "KKAGAKU_URL は https:// で指定してください（合言葉が平文で流れるため）。\n");
    exit(1);
}

function kk_api(string $cmd, array $args): array
{
    $ch = curl_init($GLOBALS['URL'] . (strpos($GLOBALS['URL'], '?') === false ? '?' : '&') . 'api=mcp');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['cmd' => $cmd, 'args' => $args], JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-KKAGAKU-Token: ' . $GLOBALS['TOKEN']],
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_FOLLOWLOCATION => false,
    ]);
    $body = curl_exec($ch); $err = curl_error($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($body === false) { return [false, 'サーバーにつながりません: ' . $err]; }
    $j = json_decode((string)$body, true);
    if (!is_array($j)) { return [false, 'API の応答が JSON ではありません（HTTP ' . $code . '）。KKAGAKU_URL が kkagaku.php を指しているか確かめてください。']; }
    if (empty($j['ok'])) { return [false, (string)($j['error'] ?? 'エラー（HTTP ' . $code . '）')]; }
    return [true, json_encode($j['result'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)];
}

$S = fn(array $props, array $req = []) => ['type' => 'object', 'properties' => $props ?: new stdClass(), 'required' => $req];
$str = fn(string $d) => ['type' => 'string', 'description' => $d];
$int = fn(string $d) => ['type' => 'integer', 'description' => $d];
$TOOLS = [
    ['name' => 'kk_products', 'description' => '化学品（製品）の台帳。製品名・メーカー・用途・事業場・保管場所・使用部署・年間使用量・SDS の有無と日付、法令の一覧に載っている成分の数。q で製品名・メーカー・成分名・CAS を絞れる。', 'inputSchema' => $S(['q' => $str('製品名・メーカー・成分名・CAS の一部。省くと全部')])],
    ['name' => 'kk_product', 'description' => '製品1件の中身：成分（物質名・CAS・含有率）と、成分ごとの法令の一覧との照合（載っている／一致なし・一覧の番号・出どころと版・いつから）、その製品のリスクアセスメントの記録。', 'inputSchema' => $S(['id' => $int('製品の ID（kk_products で調べる）')], ['id'])],
    ['name' => 'kk_check', 'description' => '成分ごとの照合の結果。only=listed（一覧に載っている・これから入る成分・初め）／none（一致しない成分）／all。', 'inputSchema' => $S(['only' => $str('listed・none・all')])],
    ['name' => 'kk_ra_list', 'description' => 'リスクアセスメントの記録の一覧（対象の作業・事業場・実施日・実施者・方法・次回の見直し日）。', 'inputSchema' => $S([])],
    ['name' => 'kk_ra', 'description' => 'リスクアセスメントの記録1件：対象物の名称・業務の内容・きっかけ・方法・結果・措置（担当・期限・済んだ日）・周知・保存の目安。', 'inputSchema' => $S(['id' => $int('記録の ID（kk_ra_list で調べる）')], ['id'])],
    ['name' => 'kk_due', 'description' => '期限と一覧：見直し日が近い・過ぎた記録、期限が近い・過ぎた措置、SDS が古い製品・SDS の日付か PDF が無い製品、一覧に載っている成分を含む製品といちばん新しい記録。', 'inputSchema' => $S([])],
    ['name' => 'kk_people', 'description' => '化学物質管理者・保護具着用管理責任者の選任の記録、選任の記録がない事業場、選任の決まりと記録の保存期間の目安（条文で確かめたもの）。', 'inputSchema' => $S([])],
    ['name' => 'kk_list_search', 'description' => '法令の一覧（ラベル表示・SDS 交付等の義務対象物質など）を、名称の一部・CAS 番号・番号（1128・令9-24）で引く。CAS は利用者が厚生労働省の一覧を取り込んだときだけ引ける。', 'inputSchema' => $S(['q' => $str('名称・CAS 番号・番号')], ['q'])],
];
$MAP = ['kk_products' => 'products', 'kk_product' => 'product', 'kk_check' => 'check', 'kk_ra_list' => 'ra_list', 'kk_ra' => 'ra', 'kk_due' => 'due', 'kk_people' => 'people', 'kk_list_search' => 'list_search'];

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
                'serverInfo' => ['name' => 'kkagaku', 'version' => '1.0.0'],
                'instructions' => 'Kurage 化学物質管理台帳（化学物質管理者の事務の台帳：化学品と SDS、法令の一覧との照合、リスクアセスメントの記録、期限、選任の記録）を読むだけの窓口です。見直しが近い記録や期限が過ぎた措置を洗い出す、一覧に載っている成分を含むのに記録が無い製品を探す、古い SDS を探す、といった使い方をします。照合は CAS 番号・名称が一覧に載っているかを見た目安なので、断定せず、最終判断は化学物質管理者が行うと伝えてください。物質の性質・有害性の説明、分類の判定、リスクの計算はしません。登録・変更はできません。']);
            break;
        case 'ping': reply($id, []); break;
        case 'tools/list': reply($id, ['tools' => $TOOLS]); break;
        case 'tools/call':
            $name = (string)($m['params']['name'] ?? '');
            $args = (array)($m['params']['arguments'] ?? []);
            if (!isset($MAP[$name])) {
                reply($id, ['content' => [['type' => 'text', 'text' => 'この道具は使えません: ' . $name]], 'isError' => true]); break;
            }
            [$ok, $text] = kk_api($MAP[$name], $args);
            reply($id, ['content' => [['type' => 'text', 'text' => $text]], 'isError' => !$ok]);
            break;
        default: reply_err($id, -32601, 'Method not found: ' . $method);
    }
}
