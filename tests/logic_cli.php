<?php
/**
 * 照合・取り込み・読み取りの試験（画面を開かずに関数を呼ぶ）。
 *   php tests/logic_cli.php [厚生労働省の一覧の xlsx]
 * xlsx を渡すと（無ければ outputs/src/001708896.xlsx）、取り込んで CAS で照合できることまで確かめる。データは outputs/test_logic/（毎回作り直す）。
 */
declare(strict_types=1);
$root = dirname(__DIR__);
$dir = $root . '/outputs/test_logic';
if (is_dir($dir)) { exec('rm -rf ' . escapeshellarg($dir)); }
mkdir($dir, 0700, true);
define('KK_DATA_DIR', $dir);
define('KK_PASS', 'x');
require $root . '/public/kkagaku.php';

$n = 0; $bad = array();
function ok(string $what, $got, $want): void
{
    global $n, $bad; $n++;
    $g = $got === $want;
    echo ($g ? '  OK  ' : '  NG  ') . $what . ': ' . json_encode($got, JSON_UNESCAPED_UNICODE) . ($g ? '' : '（答え ' . json_encode($want, JSON_UNESCAPED_UNICODE) . '）') . "\n";
    if (!$g) $bad[] = $what;
}
$key = function (array $c): string { foreach (kk_match($c) as $m) if ($m['item']) return $m['item']['key'] . '/' . $m['how'] . ($m['future'] ? '/' . $m['future'] : ''); return ''; };

echo "■ 小さな部品\n";
ok('CAS のチェックディジット（正）', kk_cas('108-88-3'), '108-88-3');
ok('CAS のチェックディジット（誤）', kk_cas('108-88-4'), '');
ok('全角の CAS', kk_cas('１０８－８８－３'), '108-88-3');
ok('含有率 30%', kk_pct_range('30%'), array(30.0, 30.0));
ok('含有率 10〜20%', kk_pct_range('10〜20%'), array(10.0, 20.0));
ok('含有率 1%未満', kk_pct_range('1%未満'), array(0.0, 1.0));
ok('含有率 ≧90%', kk_pct_range('≧90%'), array(90.0, 100.0));
ok('日付 令和8年4月1日', kk_date('令和8年4月1日'), '2026-04-01');
ok('日付 2024/4/1', kk_date('2024/4/1'), '2024-04-01');
ok('日付 2025年2月30日（無い日）', kk_date('2025年2月30日'), '');
ok('和暦 2027-04-01', kk_wareki('2027-04-01'), '令和9年4月1日');
ok('番号 1128 → S2-1128', kk_parse_key('1128'), 'S2-1128');
ok('番号 ２の２ → S2-2の2', kk_parse_key('２の２'), 'S2-2の2');
ok('番号 令9-24 → R9-24', kk_parse_key('令9-24'), 'R9-24');

echo "■ 同梱の一覧（CAS なし・名称で照合）\n";
kk_db();
ok('主の一覧の行の数（同梱 2501）', (int)kk_one("SELECT COUNT(*) n FROM list_items")['n'], 2501);
ok('トルエンは名称で S2-1437', $key(array('name' => 'トルエン', 'cas' => '108-88-3')), 'S2-1437/name');
ok('別名の前の部分（ジクロロメタン）で S2-858', $key(array('name' => 'ジクロロメタン', 'cas' => '')), 'S2-858/name');
ok('別名（二塩化メチレン）で S2-858', $key(array('name' => '二塩化メチレン', 'cas' => '')), 'S2-858/name');
ok('ハイフンとカンマの揺れ（2,4-ジクロロフェノール）', $key(array('name' => '2,4-ジクロロフェノール', 'cas' => '')), 'S2-831/name');
ok('令和9年4月から入る物（アジピン酸ジ-2-エチルヘキシル）', $key(array('name' => 'アジピン酸ジ-2-エチルヘキシル', 'cas' => '')), 'S2-26の2/name/2027-04-01');
ok('今の名称（オルト-アニシジン）でも当たる', $key(array('name' => 'オルト-アニシジン', 'cas' => '')), 'S2-372/name');
ok('水は一致なし', $key(array('name' => '水', 'cas' => '7732-18-5')), '');
ok('人が選んだ番号（硫酸ニッケル → 令9-24）', $key(array('name' => '硫酸ニッケル六水和物', 'cas' => '10101-97-0', 'list_key' => 'R9-24')), 'R9-24/manual');

$x = $argv[1] ?? $root . '/outputs/src/001708896.xlsx';
if (is_file($x)) {
    echo "■ 厚生労働省の一覧を取り込む（" . basename($x) . "）\n";
    $pr = kk_parse_mhlw_xlsx((string)file_get_contents($x));
    ok('版の表示', $pr['version'], '令和８年６月５日更新');
    ok('シート', $pr['sheet'], '未施行分含む全対象全物質及び裾切値一覧');
    $r = kk_merge_main($pr['items'], 'test', $pr['version']);
    echo '  ' . json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
    ok('同梱に無い番号は無い（同梱と同じ版）', $r['added'], 0);
    ok('内訳の行（令別表第9 のニッケル・ニッケル化合物など）がある', $r['sub'] > 10, true);
    ok('トルエン 108-88-3 は CAS で S2-1437', $key(array('name' => 'メチルベンゼン', 'cas' => '108-88-3')), 'S2-1437/cas');
    ok('ニッケル 7440-02-0 は令別表第9 第24号の内訳', $key(array('name' => 'Ni', 'cas' => '7440-02-0')), 'R9-24.1/cas');
    ok('ニッケル化合物（名称）', $key(array('name' => 'ニッケル化合物', 'cas' => '')), 'R9-24.2/name');
    ok('アジピン酸ジ-2-エチルヘキシル 103-23-1 は令和9年4月から', $key(array('name' => 'DEHA', 'cas' => '103-23-1')), 'S2-26の2/cas/2027-04-01');
    ok('ジクロロメタン 75-09-2', $key(array('name' => 'DCM', 'cas' => '75-09-2')), 'S2-858/cas');
    ok('複数 CAS の行（イソブチルアルコール及び１－ブタノール 71-36-3）', (bool)$key(array('name' => 'n-ブタノール', 'cas' => '71-36-3')), true);
    ok('取り込み後も名称は法令のまま', kk_item_by_key('S2-152の2')['name'], 'アンモニウム＝トリデカフルオロヘキサン―１―スルホナート');
    ok('もう一度取り込んでも行は増えない', (function () use ($pr) { $a = (int)kk_one('SELECT COUNT(*) n FROM list_items')['n']; kk_merge_main($pr['items'], 'test', 'x'); return (int)kk_one('SELECT COUNT(*) n FROM list_items')['n'] === $a; })(), true);
    echo "■ CSV で一覧を足す形\n";
    $csv = "区分,番号,名称,CAS,いつから,備考\n,A-1,自社の管理物質X,64-17-5,,\n";
    $it = kk_parse_list_csv($csv);
    ok('CSV の行', array_values($it)[0]['cas'], array('64-17-5'));
    ok('引用符の中の改行は1つの欄', count(kk_parse_list_csv("区分,番号,名称,CAS,いつから,備考\nS2,1,\"名称\n2行目\",64-17-5,,\"注\n続き\"\nS2,2,次,,,\n")), 2);
    $mcsv = $root . '/outputs/test_logic/mhlw_conv.csv';
    exec('python3 ' . escapeshellarg($root . '/scripts/mhlw_list_to_csv.py') . ' ' . escapeshellarg($x) . ' > ' . escapeshellarg($mcsv));
    $ci = kk_parse_list_csv((string)file_get_contents($mcsv));
    ok('scripts/mhlw_list_to_csv.py の CSV は Excel と同じ行数（2560）', count($ci), count($pr['items']));
    ok('CSV の内訳の行（R9-24.1 ニッケル）', array($ci['R9-24.1']['name'] ?? '', $ci['R9-24.1']['parent'] ?? ''), array('ニッケル', 'R9-24'));
} else echo "（厚生労働省の一覧の xlsx が無いので取り込みの試験は省く）\n";

echo "■ SDS の文から読み取る（AI なし）\n";
$d = kk_sds_rules("安全データシート\n製品名：洗浄剤A（試験）\n会社名：見本化学株式会社\n作成日：2019年4月1日\n改訂日：令和3年6月1日\n3. 組成及び成分情報\nジクロロメタン　75-09-2　60〜70%\n1-ブタノール　71-36-3　<5%\n安定剤　―　1%未満\nにせもの　108-88-4　3%");
ok('製品名', $d['name'], '洗浄剤A（試験）');
ok('会社名', $d['maker'], '見本化学株式会社');
ok('作成日', $d['issued'], '2019-04-01');
ok('改訂日', $d['revised'], '2021-06-01');
ok('成分の数（CAS が合うものだけ）', count($d['comps']), 2);
ok('1行目', array($d['comps'][0]['name'], $d['comps'][0]['cas'], $d['comps'][0]['pct_text']), array('ジクロロメタン', '75-09-2', '60〜70%'));
ok('2行目の含有率', $d['comps'][1]['pct_text'], '<5%');
ok('チェックディジットの合わない CAS を注に出す', (bool)array_filter($d['notes'], fn($s) => str_contains($s, '108-88-4')), true);

echo "\n確かめた数: $n  違い: " . ($bad ? implode('・', $bad) : 'なし') . "\n";
exit($bad ? 1 : 0);
