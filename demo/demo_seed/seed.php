<?php
/**
 * デモの見本（訪問者ごとの置き場を作るときに1回だけ入れる）。
 * 架空の会社「くらげ金属加工（架空）」。製品名は一般名と「見本」で、実在の会社・商品のデータではない。含有率・使用量も見本の値。
 * 一覧の CAS は、見本の製品に出てくる物質の分だけを入れてある（CAS の一覧は同梱しない。利用者は厚生労働省の一覧を取り込む）。
 * 日付は見本を開いた日から数える（見直し日が近い・過ぎた記録が、いつ開いても出るように）。
 */
function kk_demo_seed_run(PDO $db): void
{
    $now = kk_now(); $d = fn(string $rel) => date('Y-m-d', strtotime($rel));
    $site = function (string $name, int $makes, string $note) use ($db, $now): int { $db->prepare('INSERT INTO sites (name, address, makes, note, created_at) VALUES (?,?,?,?,?)')->execute(array($name, '○○県○○市くらげ町（見本）', $makes, $note, $now)); return (int)$db->lastInsertId(); };
    $s1 = $site('本社工場（架空）', 0, '見本の事業場');
    $s2 = $site('第二工場（架空）', 0, '見本の事業場');
    $prod = function (int $site, string $name, string $use, string $loc, string $dept, ?float $qty, string $unit, string $issued, string $revised, string $received, bool $pdf, array $comps) use ($db, $now): int {
        $db->prepare('INSERT INTO products (site_id, name, maker, use, location, dept, annual_qty, qty_unit, sds_issued, sds_revised, sds_received, note, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
           ->execute(array($site, $name, '見本化学（架空）', $use, $loc, $dept, $qty, $unit, $issued, $revised, $received, '見本の製品。成分と含有率は見本の値', $now, $now));
        $id = (int)$db->lastInsertId();
        foreach ($comps as $i => $c) { [$mn, $mx] = kk_pct_range($c[2]); $db->prepare('INSERT INTO components (product_id, name, cas, pct_text, pct_min, pct_max, list_key, sort) VALUES (?,?,?,?,?,?,?,?)')->execute(array($id, $c[0], $c[1], $c[2], $mn, $mx, $c[3] ?? '', $i)); }
        if ($pdf && is_file(__DIR__ . '/sample_sds.pdf')) {
            $dir = kk_dir() . '/sds'; if (!is_dir($dir)) mkdir($dir, 0700, true);
            copy(__DIR__ . '/sample_sds.pdf', $dir . '/' . $id . '.pdf');
            $db->prepare('UPDATE products SET sds_name = ? WHERE id = ?')->execute(array('見本SDS_' . preg_replace('/（見本）$/u', '', $name) . '.pdf', $id));
        }
        return $id;
    };
    $p1 = $prod($s1, '脱脂洗浄剤（見本）', '部品の脱脂', '第1倉庫 危険物庫', '製造部 洗浄工程', 1200, 'kg', '2018-04-01', '', '2018-05-10', true,
        array(array('ジクロロメタン', '75-09-2', '60〜70%'), array('安定剤', '', '1%未満')));
    $p2 = $prod($s1, '塗料用シンナー（見本）', '塗装の希釈・洗浄', '塗装場 溶剤庫', '製造部 塗装課', 900, 'L', '2022-07-01', '2024-10-01', '2024-11-05', true,
        array(array('トルエン', '108-88-3', '30〜40%'), array('キシレン', '1330-20-7', '20〜30%'), array('エチルベンゼン', '100-41-4', '5〜10%'), array('酢酸エチル', '141-78-6', '20〜30%')));
    $p3 = $prod($s1, '錆止め塗料（見本）', '鋼材の下塗り', '塗装場 塗料庫', '製造部 塗装課', 400, 'kg', '2020-01-15', '2021-03-01', '2021-04-02', false,
        array(array('キシレン', '1330-20-7', '10〜20%'), array('亜鉛', '7440-66-6', '30〜40%'), array('酸化鉄', '1309-37-1', '5〜10%'), array('樹脂', '', '20〜30%')));
    $p4 = $prod($s2, 'ニッケルめっき液（見本）', '電気ニッケルめっき', 'めっき場 薬品庫', 'めっき課', 3000, 'L', '2023-06-01', '', '2023-06-20', true,
        array(array('硫酸ニッケル六水和物', '10101-97-0', '10〜20%', 'R9-24'), array('水', '7732-18-5', '残部')));
    $p5 = $prod($s2, '切削油（見本）', '旋盤・フライスの切削', '第二工場 油庫', '機械加工課', 600, 'L', '2024-02-01', '', '2024-02-15', true,
        array(array('鉱油', '', '80〜90%'), array('添加剤', '', '10%以下')));
    $p6 = $prod($s1, '樹脂用可塑剤（見本）', '樹脂部品の成形', '第1倉庫', '成形課', 200, 'kg', '2025-05-01', '', '2025-05-20', true,
        array(array('アジピン酸ジ－２－エチルヘキシル', '103-23-1', '90%以上')));
    $prod($s1, '中性洗剤（見本）', '床の清掃', '清掃用具庫', '総務課', 60, 'L', '2025-09-01', '', '2025-09-10', false,
        array(array('水', '7732-18-5', '70〜80%'), array('界面活性剤', '', '10〜20%')));
    // 一覧の CAS（見本の製品に出てくる物質の分だけ。名称で一覧の行を探して入れる）
    $l = $db->query("SELECT id FROM lists WHERE code = 'ra'")->fetch(); $lid = (int)$l['id'];
    $items = $db->prepare('SELECT id, name, cas FROM list_items WHERE list_id = ?'); $items->execute(array($lid)); $byname = array();
    foreach ($items->fetchAll() as $it) foreach (kk_item_names($it + array('prev_name' => '')) as $n) $byname[$n] = (int)$it['id'];
    foreach (array('ジクロロメタン' => '75-09-2', 'トルエン' => '108-88-3', 'キシレン' => '1330-20-7', 'エチルベンゼン' => '100-41-4', '酢酸エチル' => '141-78-6', '亜鉛' => '7440-66-6', '酸化鉄' => '1309-37-1', 'アジピン酸ジ－２－エチルヘキシル' => '103-23-1') as $n => $cas)
        if (isset($byname[kk_norm($n)])) $db->prepare('UPDATE list_items SET cas = ? WHERE id = ?')->execute(array($cas, $byname[kk_norm($n)]));
    $db->prepare('UPDATE lists SET cas_source = ?, cas_version = ?, imported_at = ? WHERE id = ?')->execute(array('デモの見本', '見本の製品に出てくる物質の分だけ', $now, $lid));
    // リスクアセスメントの記録
    $ra = function (int $site, string $title, string $work, array $pids, string $trig, string $done, string $by, string $method, string $result, string $next, string $nm, string $non, array $acts) use ($db, $now): int {
        $db->prepare('INSERT INTO ra (site_id, title, work, substances, trig, done_on, done_by, method, result, next_review, notice_method, notice_on, note, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
           ->execute(array($site, $title, $work, kk_ra_substances_from($pids), $trig, $done, $by, $method, $result, $next, $nm, $non, '見本の記録', $now, $now));
        $id = (int)$db->lastInsertId();
        foreach ($pids as $p) $db->prepare('INSERT INTO ra_products (ra_id, product_id) VALUES (?,?)')->execute(array($id, $p));
        foreach ($acts as $i => $a) $db->prepare('INSERT INTO ra_actions (ra_id, what, owner, due, done_on, sort) VALUES (?,?,?,?,?,?)')->execute(array($id, $a[0], $a[1], $a[2], $a[3], $i));
        return $id;
    };
    $ra($s1, '洗浄槽での部品の脱脂', '開放の洗浄槽に部品を入れたかごを出し入れする。1日2時間・作業者2名（見本）。', array($p1), '9', $d('-11 months'), '化学物質管理者 見本 太郎',
        '（見本）使った手法・ツールの名前と版をここに書く', '（見本）使った手法で出た結果をそのまま書く。このシステムは計算しない。', $d('+20 days'), '1', $d('-11 months +5 days'),
        array(array('洗浄槽にふたを付け、使わないときは閉める', '設備課 見本', $d('+30 days'), ''), array('局所排気装置の点検を月1回にする', '設備課 見本', $d('-10 months'), $d('-10 months')), array('保護具の選び方を保護具着用管理責任者が決めて周知する', '見本 花子', $d('-9 months'), $d('-9 months +3 days'))));
    $ra($s1, '吹付け塗装（色替えのときの洗浄を含む）', '塗装ブースで吹付け塗装。色替えのたびにシンナーでガンを洗う（見本）。', array($p2, $p3), '1', $d('-14 months'), '化学物質管理者 見本 太郎',
        '（見本）使った手法・ツールの名前と版をここに書く', '（見本）結果のメモ。', $d('-15 days'), '2', $d('-14 months +7 days'),
        array(array('ガンの洗浄を密閉式の洗浄機に替える', '塗装課 見本', $d('-20 days'), ''), array('ブースのフィルターの交換の記録をつける', '塗装課 見本', $d('-12 months'), $d('-12 months'))));
    $ra($s2, 'めっき槽の液の補給', 'めっき槽に液を補給する。月2回・作業者1名（見本）。', array($p4), '2', $d('-2 months'), '化学物質管理者 見本 次郎（第二工場の前任）',
        '（見本）使った手法・ツールの名前と版をここに書く', '（見本）結果のメモ。', $d('+10 months'), '3', $d('-2 months +2 days'),
        array(array('補給のときに使うじょうごと受け皿を決めて置き場を表示する', 'めっき課 見本', $d('+40 days'), '')));
    // 選任の記録
    $pp = function (int $site, string $role, string $name, string $from, string $cause, string $noticed, string $how, string $qual, string $end) use ($db, $now): void {
        $db->prepare('INSERT INTO people (site_id, role, name, appointed_on, cause_on, noticed_on, notice_how, qual, ended_on, note, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')->execute(array($site, $role, $name, $from, $cause, $noticed, $how, $qual, $end, '見本の記録', $now));
    };
    $pp($s1, 'kanri', '見本 太郎', '2024-04-01', '2024-03-25', '2024-04-05', '事業場の掲示板に氏名を掲示（見本）', '（見本）講習の修了など', '');
    $pp($s1, 'hogogu', '見本 花子', '2024-04-10', '2024-04-01', '2024-04-12', '朝礼で周知し、掲示板に掲示（見本）', '（見本）', '');
    $pp($s2, 'kanri', '見本 次郎', '2023-04-01', '', '2023-04-03', '掲示（見本）', '（見本）', $d('-1 month'));
}
