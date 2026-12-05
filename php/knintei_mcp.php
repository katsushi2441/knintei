<?php
/**
 * Kurage 要介護認定ナビ（knintei）— MCP サーバー（stdio・1ファイル・依存なし・2026-12-05）。
 *
 * Claude Code / Claude Desktop / Codex などの AI から、画面と同じ認定調査の項目と区分の境目を読む。
 *   - nintei_items … 認定調査の設問55問（群・選択肢）と特別な医療12項目。言葉で探せる（項目名・定義・選択基準から）
 *   - nintei_item  … 設問1つの、選択肢・調査項目の定義・選択肢の選択基準（厚生労働省 認定調査員テキストの原文のまま）
 *   - nintei_kubun … 区分（要支援1〜要介護5）ごとの要介護認定等基準時間の境目と、根拠の省令の条文。申請から認定までの期限（介護保険法27条）
 * 中身は同じフォルダの knintei.php と knintei_data/knintei.sqlite をそのまま読む（2か所に書かない）。
 * **要介護度は判定しない。** 基準時間の推計方法（一次判定ソフトの係数）は公開されていないので、調査の答えから区分は計算できない。
 * データベースは読むだけ。ネットワークにも出ない。入力はどこにも保存しない。
 *
 * 登録（Claude Code）:
 *   claude mcp add knintei -- php /path/to/knintei_mcp.php
 * プロトコル: MCP stdio transport（JSON-RPC 2.0・1行1メッセージ）。
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('KNINTEI_AS_LIBRARY', true);
$_SERVER['PATH_INFO'] = '';
ob_start();
require __DIR__ . '/knintei.php';
ob_end_clean();
if (!isset($db) || !($db instanceof PDO)) { fwrite(STDERR, "knintei_data/knintei.sqlite を開けません\n"); exit(1); }
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

const KN_NOTE = '文言は厚生労働省 認定調査員テキストの原文のまま。要介護度は判定しない（基準時間の推計方法は公開されていない）。認定は市区町村の介護認定審査会が行う。';

function kn_law(PDO $db, string $law, string $article): ?array
{
    $st = $db->prepare('SELECT * FROM law_articles WHERE law = ? AND article = ?'); $st->execute([$law, $article]); $a = $st->fetch();
    if (!$a) { return null; }
    $st = $db->prepare('SELECT url, enforcement FROM laws WHERE name = ?'); $st->execute([$law]); $l = $st->fetch();
    return ['law' => $law, 'article' => $a['title'], 'text' => preg_replace('/\s+/u', ' ', $a['text']), 'egov' => $l['url'] ?? null, 'enforcement' => $l['enforcement'] ?? null];
}
function kn_items(array $a): array
{
    global $db, $META;
    $q = trim((string)($a['q'] ?? '')); $grp = trim((string)($a['group'] ?? ''));
    $g = []; foreach ($db->query('SELECT id, name FROM groups ORDER BY sort') as $r) { $g[$r['id']] = $r['name']; }
    if ($grp !== '' && !isset($g[$grp])) { throw new InvalidArgumentException('group は 1〜5 です（' . implode('・', array_map(fn($k, $v) => "$k=$v", array_keys($g), $g)) . '）'); }
    $rows = [];
    foreach ($db->query('SELECT * FROM items ORDER BY sort') as $i) {
        if ($grp !== '' && $i['grp'] !== $grp) { continue; }
        if ($q !== '' && mb_strpos($i['name'] . $i['definition'] . $i['criteria'], $q) === false) { continue; }
        $rows[] = ['id' => $i['id'], 'group' => $i['grp'] . ' ' . $g[$i['grp']], 'name' => $i['name'], 'multi' => (bool)$i['multi'],
            'options' => array_map(fn($o) => $o['no'] . '.' . $o['label'], jd($i['options'])), 'page' => $GLOBALS['BASE'] . '/item/' . rawurlencode($i['id'])];
    }
    $med = $q === '' && $grp === '' ? array_column($db->query('SELECT label FROM medical ORDER BY no')->fetchAll(), 'label') : null;
    return ['count' => count($rows), 'items' => $rows, 'special_medical' => $med, 'count_note' => $META['count_note'], 'source' => $META['items_source'], 'source_url' => $META['items_source_url'], 'note' => KN_NOTE];
}
function kn_item(array $a): array
{
    global $db, $META, $BASE;
    $st = $db->prepare('SELECT * FROM items WHERE id = ?'); $st->execute([(string)($a['id'] ?? '')]); $i = $st->fetch();
    if (!$i) { throw new InvalidArgumentException('その設問はありません（nintei_items の id。例 1-1・2-4）'); }
    $st = $db->prepare('SELECT name FROM groups WHERE id = ?'); $st->execute([$i['grp']]);
    return ['id' => $i['id'], 'group' => $i['grp'] . ' ' . $st->fetchColumn(), 'name' => $i['name'], 'multi' => (bool)$i['multi'], 'options' => jd($i['options']),
        'definition' => $i['definition'], $i['criteria_label'] ?: 'criteria' => $i['criteria'], 'page' => $BASE . '/item/' . rawurlencode($i['id']),
        'source' => $META['items_source'], 'note' => KN_NOTE];
}
function kn_kubun(array $a): array
{
    global $db, $BASE;
    $rows = [];
    foreach ($db->query('SELECT * FROM kubun ORDER BY sort') as $k) {
        $rows[] = ['kubun' => $k['name'], 'minutes' => $k['hi'] ? $k['lo'] . '分以上' . $k['hi'] . '分未満' : $k['lo'] . '分以上', 'note' => $k['text'] ?: null];
    }
    $laws = array_values(array_filter([kn_law($db, '要介護認定等に係る介護認定審査会による審査及び判定の基準等に関する省令', '1'),
        kn_law($db, '要介護認定等に係る介護認定審査会による審査及び判定の基準等に関する省令', '2'), kn_law($db, '要介護認定等に係る介護認定審査会による審査及び判定の基準等に関する省令', '3'),
        kn_law($db, '介護保険法', '27')]));
    return ['kubun' => $rows, 'law' => $laws, 'page' => $BASE . '/kubun',
        'note' => '要介護認定等基準時間は「厚生労働大臣の定める方法により推計される時間」（省令3条）で、実際に家庭で介護にかけている時間ではない。推計方法の係数は公開されていないので、調査の答えから区分は計算できない。申請から認定までは原則30日以内（介護保険法27条11項）。'];
}

$TOOLS = [
    ['name' => 'nintei_items', 'description' => '要介護認定の認定調査（基本調査）の設問55問を、群（身体機能・起居動作／生活機能／認知機能／精神・行動障害／社会生活への適応）と選択肢つきで。q で言葉を探せる（項目名・定義・選択基準から。例「徘徊」「薬」「金銭」）。条件なしなら特別な医療12項目も。',
        'inputSchema' => ['type' => 'object', 'properties' => ['q' => ['type' => 'string', 'description' => '探す言葉'], 'group' => ['type' => 'string', 'enum' => ['1', '2', '3', '4', '5'], 'description' => '群（1〜5）']]]],
    ['name' => 'nintei_item', 'description' => '認定調査の設問1つの、選択肢・調査項目の定義・選択肢の選択基準（厚生労働省 認定調査員テキストの原文のまま。言い換えていない）。',
        'inputSchema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string', 'description' => 'nintei_items の id（例 1-1・3-6）']], 'required' => ['id']]],
    ['name' => 'nintei_kubun', 'description' => '区分（要支援1・2、要介護1〜5）ごとの要介護認定等基準時間の境目と、根拠の省令の条文、申請から認定までの期限（介護保険法27条）。要介護度の判定はしない。',
        'inputSchema' => ['type' => 'object', 'properties' => new stdClass()]],
];
$FN = ['nintei_items' => 'kn_items', 'nintei_item' => 'kn_item', 'nintei_kubun' => 'kn_kubun'];

function kn_send(array $o): void { fwrite(STDOUT, json_encode($o, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"); fflush(STDOUT); }

while (($line = fgets(STDIN)) !== false) {
    $line = trim($line);
    if ($line === '') { continue; }
    $m = json_decode($line, true);
    if (!is_array($m)) { kn_send(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error']]); continue; }
    $id = $m['id'] ?? null; $method = (string)($m['method'] ?? '');
    if ($id === null) { continue; }
    if ($method === 'initialize') {
        kn_send(['jsonrpc' => '2.0', 'id' => $id, 'result' => ['protocolVersion' => (string)($m['params']['protocolVersion'] ?? '2025-06-18'), 'capabilities' => ['tools' => new stdClass()],
            'serverInfo' => ['name' => 'knintei', 'version' => '1.0.0'],
            'instructions' => 'Kurage 要介護認定ナビ（要介護認定の認定調査で何を聞かれるかを、厚生労働省の認定調査票のまま見る）の中身を読む窓口です。ご家族への認定調査の前の説明、調査に立ち会う前の準備、新しい職員への説明の下書きを作る、といった使い方をします。設問・選択肢・定義・選択基準は返ってきた原文のまま使い、言い換えて意味を変えないでください。要介護度を予想したり判定したりしないでください（推計方法は公開されていない）。認定は市区町村の介護認定審査会が行うことを添えてください。何も書き換えず、入力も保存しません。']]);
    } elseif ($method === 'ping') {
        kn_send(['jsonrpc' => '2.0', 'id' => $id, 'result' => new stdClass()]);
    } elseif ($method === 'tools/list') {
        kn_send(['jsonrpc' => '2.0', 'id' => $id, 'result' => ['tools' => $TOOLS]]);
    } elseif ($method === 'tools/call') {
        $name = (string)($m['params']['name'] ?? ''); $args = (array)($m['params']['arguments'] ?? []);
        if (!isset($FN[$name])) { kn_send(['jsonrpc' => '2.0', 'id' => $id, 'result' => ['content' => [['type' => 'text', 'text' => 'この道具は使えません: ' . $name]], 'isError' => true]]); continue; }
        try { $text = json_encode(($FN[$name])($args), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT); $err = false; }
        catch (InvalidArgumentException | TypeError | PDOException $e) { $text = $e->getMessage(); $err = true; }
        kn_send(['jsonrpc' => '2.0', 'id' => $id, 'result' => ['content' => [['type' => 'text', 'text' => $text]], 'isError' => $err]]);
    } else {
        kn_send(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32601, 'message' => 'Method not found: ' . $method]]);
    }
}
