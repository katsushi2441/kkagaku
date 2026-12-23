<?php
/**
 * Kurage 化学物質管理台帳（kkagaku）
 *
 * 労働安全衛生法の化学物質管理者の事務の台帳。会社が持つ化学品（製品）と SDS の PDF を台帳にし、成分の CAS 番号・名称が
 * 法令の一覧（ラベル表示・SDS 交付等の義務対象物質＝リスクアセスメント対象物）に載っているかを照合し、
 * リスクアセスメントを「いつ・だれが・何に・どんな措置を決めたか」の記録として残す。期限の一覧・印刷・CSV・選任の記録・AI（MCP）の窓口。
 * 物質の性質・有害性の説明、分類の判定、リスクの数値の計算はしない（判断は化学物質管理者）。
 *
 *   ?p=               ホーム                 ?p=products  製品と成分     ?p=product&id=  製品（成分・照合）
 *   ?p=check          照合の結果（成分ごと）   ?p=ra        リスクアセスメントの記録   ?p=ra_view&id=  記録  ?p=ra_print&id=
 *   ?p=due            期限と一覧（印刷・CSV）  ?p=people    選任の記録と保存期間の目安
 *   ?p=lists          法令の一覧（版・取り込み） ?p=list&id=  一覧の中を探す
 *
 * 置くもの: kkagaku.php / kkagaku_list.php / kkagaku_seido.php / kkagaku_xlsx.php / kkagaku-mascot.png / kkagaku_config.php
 * データ : kkagaku_data/（SQLite と SDS の PDF。.htaccess で外から読めないようにする）
 * 必要  : PHP 8.1 以上・PDO SQLite・mbstring・zlib（AI と一覧の取得には curl）
 *
 * MIT License / (c) 株式会社エクスブリッジ
 */
declare(strict_types=1);
date_default_timezone_set('Asia/Tokyo');
require __DIR__ . '/kkagaku_list.php';
require __DIR__ . '/kkagaku_seido.php';
require __DIR__ . '/kkagaku_xlsx.php';
define('KK_HOME', PHP_SAPI === 'cli' && !getenv('KK_WEB_TEST') ? __DIR__ : dirname((string)($_SERVER['SCRIPT_FILENAME'] ?? __FILE__)));
if (is_file(KK_HOME . '/kkagaku_config.php')) require KK_HOME . '/kkagaku_config.php';
function kk_def(string $k, $v): void { if (!defined($k)) define($k, $v); }
kk_def('KK_ORG_NAME', 'サンプル工業株式会社');   // 画面と印刷に出す会社の名前
kk_def('KK_PASS', '');                            // 入る合言葉（空のままでは入れない。デモを除く）
kk_def('KK_DATA_DIR', KK_HOME . '/kkagaku_data');
kk_def('KK_DEMO', false);                         // デモ（訪問者ごとに別のデータを作り、2日で消す）
kk_def('KK_MAX_MB', 20);                          // SDS の PDF の上限（MB）
kk_def('KK_AI_URL', '');                          // SDS の下書きに使う AI（OpenAI 互換の /v1/chat/completions）。空なら AI のボタンを出さない
kk_def('KK_AI_KEY', '');
kk_def('KK_AI_MODEL', '');
kk_def('KK_API_TOKEN', '');                       // AI（MCP）の窓口の合言葉（空なら窓口は閉じている）
kk_def('KK_MHLW_LIST_URL', KK_MHLW_LIST_URL_DEFAULT);   // 「厚生労働省のサイトから取り込む」で取る一覧の Excel
kk_def('KK_BRAND_COLOR', '#0f766e');

/* ================= 共通 ================= */
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function kk_self(): string { return strtok((string)($_SERVER['REQUEST_URI'] ?? '/kkagaku.php'), '?'); }
function kk_u(string $p = '', array $q = array()): string { $q = ($p !== '' ? array('p' => $p) : array()) + $q; return kk_self() . ($q ? '?' . http_build_query($q) : ''); }
function kk_https(): bool { return isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'; }
function kk_now(): string { return date('Y-m-d H:i:s'); }
function kk_today(): string { return date('Y-m-d'); }
function kk_num($s): ?float
{
    $s = trim(mb_convert_kana((string)$s, 'as', 'UTF-8')); $s = str_replace(array(',', '−', '－', '‐'), array('', '-', '-', '-'), $s);
    return $s === '' || !is_numeric($s) ? null : (float)$s;
}
function kk_q($v, int $dec = 3): string { if ($v === null || $v === '') return ''; $s = number_format((float)$v, $dec, '.', ','); return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s; }
/** 日付の入力を Y-m-d にする（2026-04-01・2026/4/1・2026年4月1日・令和8年4月1日）。読めなければ ''。 */
function kk_date(string $s): string
{
    $s = trim(mb_convert_kana($s, 'as', 'UTF-8'));
    if ($s === '') return '';
    if (preg_match('/^(?:令和|R)\s*(\d{1,2}|元)\s*[年.\/-]\s*(\d{1,2})\s*[月.\/-]\s*(\d{1,2})/u', $s, $m)) { $y = ($m[1] === '元' ? 1 : (int)$m[1]) + 2018; $mo = (int)$m[2]; $d = (int)$m[3]; }
    elseif (preg_match('/^(?:平成|H)\s*(\d{1,2}|元)\s*[年.\/-]\s*(\d{1,2})\s*[月.\/-]\s*(\d{1,2})/u', $s, $m)) { $y = ($m[1] === '元' ? 1 : (int)$m[1]) + 1988; $mo = (int)$m[2]; $d = (int)$m[3]; }
    elseif (preg_match('/^(\d{4})\s*[年.\/-]\s*(\d{1,2})\s*[月.\/-]\s*(\d{1,2})/u', $s, $m)) { $y = (int)$m[1]; $mo = (int)$m[2]; $d = (int)$m[3]; }
    else return '';
    return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : '';
}
/** 令和の書き方（2027-04-01 → 令和9年4月1日）。 */
function kk_wareki(string $ymd): string
{
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $ymd, $m)) return $ymd;
    $y = (int)$m[1];
    return ($y >= 2019 ? '令和' . ($y - 2018 === 1 ? '元' : $y - 2018) : '平成' . ($y - 1988)) . '年' . (int)$m[2] . '月' . (int)$m[3] . '日';
}
function kk_days(string $from, string $to): int { return (int)round((strtotime($to) - strtotime($from)) / 86400); }
/** 文字の揺れを揃える（全角英数→半角・ハイフンとダッシュ・プライム・小さいかな・空白）。物質名の照合に使う。 */
function kk_norm(string $s): string
{
    $s = mb_convert_kana($s, 'asKV', 'UTF-8');
    $s = strtr($s, array('－' => '-', '―' => '-', '‐' => '-', '−' => '-', '–' => '-', '—' => '-', 'ー' => '-', '’' => "'", '′' => "'", '‘' => "'", '，' => ',', '＝' => '=', '（' => '(', '）' => ')', '［' => '[', '］' => ']', '｛' => '{', '｝' => '}',
        'ァ' => 'ア', 'ィ' => 'イ', 'ゥ' => 'ウ', 'ェ' => 'エ', 'ォ' => 'オ', 'ャ' => 'ヤ', 'ュ' => 'ユ', 'ョ' => 'ヨ', 'ッ' => 'ツ'));
    return mb_strtolower(preg_replace('/\s+/u', '', $s), 'UTF-8');
}
/** CAS 登録番号の形とチェックディジットを確かめる。正しければ整えた形、違えば ''。 */
function kk_cas(string $s): string
{
    $s = trim(mb_convert_kana($s, 'as', 'UTF-8')); $s = strtr($s, array('－' => '-', '‐' => '-', '−' => '-', '―' => '-'));
    if (!preg_match('/^(\d{2,7})-(\d{2})-(\d)$/', $s, $m)) return '';
    $d = $m[1] . $m[2]; $sum = 0; $n = strlen($d);
    for ($i = 0; $i < $n; $i++) $sum += (int)$d[$n - 1 - $i] * ($i + 1);
    return $sum % 10 === (int)$m[3] ? ltrim($m[1], '0') . '-' . $m[2] . '-' . $m[3] : '';
}
/** 文の中の CAS 番号を全部（チェックディジットが合うものだけ）。 */
function kk_cas_all(string $s): array
{
    $s = strtr(mb_convert_kana($s, 'as', 'UTF-8'), array('－' => '-', '‐' => '-', '−' => '-', '―' => '-'));
    preg_match_all('/(?<![\d-])(\d{2,7}-\d{2}-\d)(?![\d-])/', $s, $m);
    return array_values(array_unique(array_filter(array_map('kk_cas', $m[1]))));
}
/** 含有率の書き方から下限・上限（%）。30% → 30〜30、10〜20% → 10〜20、1%未満 → 0〜1。読めなければ null。 */
function kk_pct_range(string $t): array
{
    $t = strtr(mb_convert_kana($t, 'as', 'UTF-8'), array('～' => '~', '〜' => '~', '－' => '-', '％' => '%', '≦' => '<=', '≧' => '>=', '＜' => '<', '＞' => '>'));
    $t = str_replace(array('wt%', '質量%', '重量%', 'mass%'), '%', $t);
    if (preg_match('/(\d+(?:\.\d+)?)\s*%?\s*(?:~|-|から)\s*(\d+(?:\.\d+)?)/u', $t, $m)) return array(min((float)$m[1], (float)$m[2]), max((float)$m[1], (float)$m[2]));
    if (preg_match('/(?:<|<=|未満|以下)\s*(\d+(?:\.\d+)?)|(\d+(?:\.\d+)?)\s*%?\s*(?:未満|以下)/u', $t, $m)) return array(0.0, (float)($m[1] !== '' ? $m[1] : $m[2]));
    if (preg_match('/(?:>|>=|以上)\s*(\d+(?:\.\d+)?)|(\d+(?:\.\d+)?)\s*%?\s*以上/u', $t, $m)) return array((float)($m[1] !== '' ? $m[1] : $m[2]), 100.0);
    if (preg_match('/^\s*(\d+(?:\.\d+)?)\s*%?\s*$/u', $t, $m)) return array((float)$m[1], (float)$m[1]);
    return array(null, null);
}

/* ================= データの置き場 ================= */
function kk_sandbox(): string
{
    static $id = null;
    if ($id !== null) return $id;
    $id = '';
    if (!KK_DEMO) return $id;
    $c = (string)($_COOKIE['kk_d'] ?? '');
    if (preg_match('/^[a-f0-9]{16}$/', $c) && is_dir(KK_DATA_DIR . '/demo/' . $c)) $id = $c;
    elseif (preg_match('/bot|crawl|spider|slurp|preview|fetch|curl|python|http|monitor/i', (string)($_SERVER['HTTP_USER_AGENT'] ?? 'bot'))) return $id = '0000000000000000';
    else $id = bin2hex(random_bytes(8));
    if ($id !== $c && PHP_SAPI !== 'cli') setcookie('kk_d', $id, array('expires' => time() + 86400 * 2, 'path' => rtrim(str_replace('\\', '/', dirname(kk_self())), '/') . '/', 'secure' => kk_https(), 'httponly' => true, 'samesite' => 'Lax'));
    return $id;
}
function kk_dir(): string
{
    $d = KK_DATA_DIR . (KK_DEMO ? '/demo/' . kk_sandbox() : '');
    if (!is_dir($d)) {
        mkdir($d, 0700, true);
        if (!is_file(KK_DATA_DIR . '/.htaccess')) file_put_contents(KK_DATA_DIR . '/.htaccess', "Require all denied\n");
        if (KK_DEMO) kk_demo_sweep();
    }
    return $d;
}
function kk_rmtree(string $d): void
{
    foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: array() as $f) is_dir($f) ? kk_rmtree($f) : @unlink($f);
    @rmdir($d);
}
function kk_demo_sweep(): void
{
    foreach (glob(KK_DATA_DIR . '/demo/*', GLOB_ONLYDIR) ?: array() as $d) if (filemtime($d) < time() - 86400 * 2) kk_rmtree($d);
}
function kk_db(): PDO
{
    static $db = null;
    if ($db) return $db;
    $path = kk_dir() . '/kkagaku.sqlite'; $new = !is_file($path);
    $db = new PDO('sqlite:' . $path, null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
    $db->exec('PRAGMA journal_mode=' . (KK_DEMO ? 'DELETE' : 'WAL') . '; PRAGMA busy_timeout=5000; PRAGMA foreign_keys=ON;');
    $db->exec('CREATE TABLE IF NOT EXISTS settings (k TEXT PRIMARY KEY, v TEXT)');
    $db->exec('CREATE TABLE IF NOT EXISTS sites (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, address TEXT, makes INTEGER NOT NULL DEFAULT 0, note TEXT, created_at TEXT NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS products (id INTEGER PRIMARY KEY AUTOINCREMENT, site_id INTEGER REFERENCES sites(id) ON DELETE SET NULL, name TEXT NOT NULL, maker TEXT, use TEXT, location TEXT, dept TEXT, annual_qty REAL, qty_unit TEXT, sds_name TEXT, sds_issued TEXT, sds_revised TEXT, sds_received TEXT, note TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS components (id INTEGER PRIMARY KEY AUTOINCREMENT, product_id INTEGER NOT NULL REFERENCES products(id) ON DELETE CASCADE, name TEXT NOT NULL, cas TEXT, pct_text TEXT, pct_min REAL, pct_max REAL, list_key TEXT, sort INTEGER NOT NULL DEFAULT 0)');
    $db->exec('CREATE TABLE IF NOT EXISTS lists (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT NOT NULL UNIQUE, name TEXT NOT NULL, basis TEXT, source TEXT, version TEXT, cas_source TEXT, cas_version TEXT, imported_at TEXT, active INTEGER NOT NULL DEFAULT 1, created_at TEXT NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS list_items (id INTEGER PRIMARY KEY AUTOINCREMENT, list_id INTEGER NOT NULL REFERENCES lists(id) ON DELETE CASCADE, key TEXT NOT NULL, sec TEXT, no TEXT, name TEXT NOT NULL, prev_name TEXT, until TEXT, from_date TEXT, note TEXT, cas TEXT, parent_key TEXT, origin TEXT NOT NULL DEFAULT \'law\', sort INTEGER NOT NULL DEFAULT 0, UNIQUE(list_id, key))');
    $db->exec('CREATE TABLE IF NOT EXISTS ra (id INTEGER PRIMARY KEY AUTOINCREMENT, site_id INTEGER REFERENCES sites(id) ON DELETE SET NULL, title TEXT NOT NULL, work TEXT, substances TEXT, trig TEXT, done_on TEXT, done_by TEXT, method TEXT, result TEXT, next_review TEXT, notice_method TEXT, notice_on TEXT, note TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS ra_products (ra_id INTEGER NOT NULL REFERENCES ra(id) ON DELETE CASCADE, product_id INTEGER NOT NULL REFERENCES products(id) ON DELETE CASCADE, PRIMARY KEY (ra_id, product_id))');
    $db->exec('CREATE TABLE IF NOT EXISTS ra_actions (id INTEGER PRIMARY KEY AUTOINCREMENT, ra_id INTEGER NOT NULL REFERENCES ra(id) ON DELETE CASCADE, what TEXT NOT NULL, owner TEXT, due TEXT, done_on TEXT, sort INTEGER NOT NULL DEFAULT 0)');
    $db->exec('CREATE TABLE IF NOT EXISTS people (id INTEGER PRIMARY KEY AUTOINCREMENT, site_id INTEGER NOT NULL REFERENCES sites(id) ON DELETE CASCADE, role TEXT NOT NULL, name TEXT NOT NULL, appointed_on TEXT, cause_on TEXT, noticed_on TEXT, notice_how TEXT, qual TEXT, ended_on TEXT, note TEXT, created_at TEXT NOT NULL)');
    $db->exec('CREATE INDEX IF NOT EXISTS comp_prod ON components(product_id); CREATE INDEX IF NOT EXISTS li_list ON list_items(list_id); CREATE INDEX IF NOT EXISTS ra_next ON ra(next_review); CREATE INDEX IF NOT EXISTS rap_p ON ra_products(product_id)');
    kk_list_init($db);
    if ($new && KK_DEMO) kk_demo_seed($db);
    if (KK_DEMO) @touch(kk_dir());
    return $db;
}
function kk_one(string $sql, array $a = array()): ?array { $s = kk_db()->prepare($sql); $s->execute($a); return $s->fetch() ?: null; }
function kk_all(string $sql, array $a = array()): array { $s = kk_db()->prepare($sql); $s->execute($a); return $s->fetchAll(); }
function kk_set(string $k, ?string $v = null): string
{
    if ($v !== null) { kk_db()->prepare('INSERT INTO settings (k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v')->execute(array($k, $v)); return $v; }
    return (string)(kk_one('SELECT v FROM settings WHERE k = ?', array($k))['v'] ?? '');
}
function kk_sds_years(): int { $v = (int)kk_set('sds_years'); return $v > 0 ? $v : KK_SDS_REVIEW_YEARS_LAW; }
function kk_soon_days(): int { $v = (int)kk_set('soon_days'); return $v > 0 ? $v : 60; }
function kk_site(int $id): ?array { return kk_one('SELECT * FROM sites WHERE id = ?', array($id)); }
function kk_sites(): array { return kk_all('SELECT * FROM sites ORDER BY id'); }
function kk_product(int $id): ?array { return kk_one('SELECT * FROM products WHERE id = ?', array($id)); }
function kk_comps(int $pid): array { return kk_all('SELECT * FROM components WHERE product_id = ? ORDER BY sort, id', array($pid)); }

/* ================= 法令の一覧 ================= */
/**
 * 同梱の一覧（法令の番号と名称・CAS なし）を台帳の中の一覧「ra」にする。同梱の版が変わったら名称と日付を直す（取り込んだ CAS は残す）。
 */
function kk_list_init(PDO $db): void
{
    $ver = 'e-Gov 法令API：' . KK_LIST_EGOV_SOKU . '／' . KK_LIST_EGOV_REI;
    $l = $db->query("SELECT * FROM lists WHERE code = 'ra'")->fetch();
    if ($l && $l['version'] === $ver) return;
    $db->beginTransaction();
    if (!$l) {
        $db->prepare('INSERT INTO lists (code, name, basis, source, version, active, created_at) VALUES (?,?,?,?,?,1,?)')->execute(array('ra', 'ラベル表示・SDS 交付等の義務対象物質（リスクアセスメント対象物）',
            '労働安全衛生法 第57条・第57条の2・第57条の3、安衛令 第18条・第18条の2（別表第3 第1号・別表第9）、安衛則 第30条・第34条の2（別表第2）', '同梱（法令の番号と名称）', $ver, kk_now()));
        $lid = (int)$db->lastInsertId();
    } else { $lid = (int)$l['id']; $db->prepare('UPDATE lists SET version = ? WHERE id = ?')->execute(array($ver, $lid)); }
    $up = $db->prepare("INSERT INTO list_items (list_id, key, sec, no, name, prev_name, until, from_date, note, cas, origin, sort) VALUES (?,?,?,?,?,?,?,?,?,'','law',?)
        ON CONFLICT(list_id, key) DO UPDATE SET sec=excluded.sec, no=excluded.no, name=excluded.name, prev_name=excluded.prev_name, until=excluded.until, from_date=excluded.from_date, note=excluded.note, origin='law', sort=excluded.sort");
    foreach (kk_bundled_list() as $i => $r) $up->execute(array($lid, $r[0], $r[1], $r[2], $r[3], $r[6], $r[7], $r[4], $r[5], $i * 10));
    $db->commit();
}
/** 一覧の索引（1回の表示の中で使い回す）。 */
function kk_lx(bool $reset = false): array
{
    static $x = null;
    if ($reset) { $x = null; return array(); }
    if ($x !== null) return $x;
    $x = array('lists' => array(), 'items' => array(), 'key' => array(), 'cas' => array(), 'name' => array());
    foreach (kk_all('SELECT * FROM lists ORDER BY id') as $l) $x['lists'][(int)$l['id']] = $l;
    foreach (kk_all('SELECT li.* FROM list_items li JOIN lists l ON l.id = li.list_id WHERE l.active = 1 ORDER BY li.list_id, li.sort, li.id') as $it) {
        $id = (int)$it['id']; $lid = (int)$it['list_id']; $x['items'][$id] = $it; $x['key'][$lid][$it['key']] = $id;
        foreach (array_filter(explode(',', (string)$it['cas'])) as $c) if (!isset($x['cas'][$lid][$c])) $x['cas'][$lid][$c] = $id;
        foreach (kk_item_names($it) as $n) if ($n !== '' && !isset($x['name'][$lid][$n])) $x['name'][$lid][$n] = $id;
    }
    return $x;
}
/** 名前で照合するときの書き方（名称・別名の前の部分・別名・変わる前の名称）。 */
function kk_item_names(array $it): array
{
    $out = array();
    foreach (array((string)$it['name'], (string)$it['prev_name']) as $n) {
        if ($n === '') continue;
        $out[] = kk_norm($n);
        if (preg_match('/^(.+?)（別名(.+)）$/u', $n, $m)) { $out[] = kk_norm($m[1]); foreach (preg_split('/又は|、/u', $m[2]) as $a) $out[] = kk_norm($a); }
    }
    return array_values(array_unique($out));
}
function kk_list_main(): ?array { foreach (kk_lx()['lists'] as $l) if ($l['code'] === 'ra') return $l; return null; }
function kk_item_by_key(string $key, ?int $lid = null): ?array
{
    $x = kk_lx(); $lid = $lid ?? (int)(kk_list_main()['id'] ?? 0);
    $id = $x['key'][$lid][$key] ?? null; return $id ? $x['items'][$id] : null;
}
/** 一覧の行の見出し（安衛則 別表第2 第1128号「スチレン」）。 */
function kk_item_label(array $it, bool $withname = true): string
{
    if ($it['sec'] !== '' && $it['sec'] !== null) {
        $base = explode('.', (string)$it['key'])[0]; $no = (string)$it['no'];
        if ($it['parent_key']) { $p = kk_item_by_key((string)$it['parent_key'], (int)$it['list_id']); $no = $p ? (string)$p['no'] : $no; }
        $s = kk_sec_name((string)$it['sec']) . ' ' . ($it['sec'] === 'R3' ? $no : '第' . $no . '号');
        if ($it['parent_key'] && ($p ?? null)) $s .= '「' . $p['name'] . '」のうち';
    } else $s = $it['no'] !== '' && $it['no'] !== null ? '番号 ' . $it['no'] : '';
    return trim($s . ($withname ? '「' . $it['name'] . '」' : ''));
}
/** 一覧の行がまだ施行されていない（いつから一覧に入るか）。 */
function kk_item_future(array $it): string { return ($it['from_date'] ?? '') !== '' && $it['from_date'] > kk_today() ? (string)$it['from_date'] : ''; }
/** 人が入れた一覧の番号（1128・2の2・令9-24・令3-1・S2-1128）をキーにする。 */
function kk_parse_key(string $s): string
{
    $s = trim(mb_convert_kana($s, 'as', 'UTF-8'));
    if ($s === '') return '';
    if (preg_match('/^(S2|R9|R3)-([\dの.]+)$/u', $s, $m)) return $m[1] . '-' . $m[2];
    if (preg_match('/^令\s*(9|3)\s*-\s*([\dの.]+)$/u', $s, $m)) return 'R' . $m[1] . '-' . $m[2];
    if (preg_match('/^(?:則\s*)?(\d+(?:の\d+)*)$/u', $s, $m)) return 'S2-' . $m[1];
    return '';
}
/**
 * 成分を、有効な一覧ごとに照合する（CAS 番号・名称が一覧に載っているかだけを見る）。
 * 順に：人が選んだ一覧の番号（主の一覧だけ）→ CAS 番号 → 名称が一覧の名称・別名と同じ。
 * 戻り値: 一覧ごとに array('list' => 一覧, 'item' => 行 or null, 'how' => 'manual'|'cas'|'name'|'', 'future' => いつから)
 */
function kk_match(array $c): array
{
    $x = kk_lx(); $out = array(); $cas = kk_cas((string)($c['cas'] ?? '')); $n = kk_norm((string)($c['name'] ?? ''));
    foreach ($x['lists'] as $lid => $l) {
        if (!(int)$l['active']) continue;
        $id = null; $how = '';
        if ($l['code'] === 'ra' && !empty($c['list_key']) && isset($x['key'][$lid][$c['list_key']])) { $id = $x['key'][$lid][$c['list_key']]; $how = 'manual'; }
        elseif ($cas !== '' && isset($x['cas'][$lid][$cas])) { $id = $x['cas'][$lid][$cas]; $how = 'cas'; }
        elseif ($n !== '' && isset($x['name'][$lid][$n])) { $id = $x['name'][$lid][$n]; $how = 'name'; }
        $it = $id ? $x['items'][$id] : null;
        $out[] = array('list' => $l, 'item' => $it, 'how' => $how, 'future' => $it ? kk_item_future($it) : '');
    }
    return $out;
}
/** 成分が、どれかの一覧に載っているか（'now' 施行済み / 'future' これから / ''）。 */
function kk_listed(array $c): string
{
    $r = ''; foreach (kk_match($c) as $m) if ($m['item']) { if ($m['future'] === '') return 'now'; $r = 'future'; }
    return $r;
}
function kk_how_name(string $how): string { return array('manual' => '人が選んだ番号', 'cas' => 'CAS 番号', 'name' => '名称')[$how] ?? ''; }
function kk_list_has_cas(array $l): bool { return (string)$l['cas_version'] !== ''; }
function kk_list_ver(array $l): string { return trim((string)$l['version'] . (kk_list_has_cas($l) ? '・CAS：' . $l['cas_source'] . '（' . $l['cas_version'] . '）' : '')); }

/* ----- 一覧の取り込み ----- */
/**
 * 厚生労働省「ラベル表示・ＳＤＳ交付等の義務対象物質」の Excel を読む（未施行分を含むシートを選ぶ）。
 * 戻り値: array('items' => array(キー => array(sec, no, name, cas[], from, parent)), 'version' => '令和８年６月５日更新', 'sheet' => シート名)
 */
function kk_parse_mhlw_xlsx(string $bytes): array
{
    $books = kk_xlsx_read($bytes);
    $sheet = null;
    foreach ($books as $name => $rows) if (str_contains($name, '未施行')) { $sheet = $name; break; }
    if ($sheet === null) foreach ($books as $name => $rows) foreach (array_slice($rows, 0, 120) as $r) if (str_contains((string)($r[0] ?? ''), '規則別表第２')) { $sheet = $name; break 2; }
    if ($sheet === null) throw new RuntimeException('厚生労働省の一覧の形（「労働安全衛生規則別表第２」の見出し）が見つかりません。');
    $rows = $books[$sheet]; $sec = null; $items = array(); $marks = array(); $ver = ''; $parent = null; $sub = 0;
    foreach ($rows as $r) {
        $a = trim((string)($r[0] ?? '')); $no = trim(mb_convert_kana((string)($r[1] ?? ''), 'as', 'UTF-8')); $name = trim((string)($r[2] ?? ''));
        foreach ($r as $v) if (preg_match('/(令和.{1,3}年.{1,3}月.{1,3}日)更新/u', (string)$v, $m)) $ver = $m[1] . '更新';
        if (preg_match('/^＊\s*([0-9０-９]+)\s*(令和.{1,3}年.{1,3}月.{1,3}日)から.*追加/u', $a, $m)) { $marks[mb_convert_kana($m[1], 'n', 'UTF-8')] = kk_date(str_replace(array('年', '月'), array('年', '月'), mb_convert_kana($m[2], 'n', 'UTF-8'))); continue; }
        if (str_contains($a, '施行令別表第３第１号') || str_contains($a, '施行令別表第3第1号')) { $sec = 'R3'; $parent = null; continue; }
        if (str_contains($a, '施行令別表第９') || str_contains($a, '施行令別表第9')) { $sec = 'R9'; $parent = null; continue; }
        if (str_contains($a, '規則別表第２') || str_contains($a, '規則別表第2')) { $sec = 'S2'; $parent = null; continue; }
        if (str_starts_with($a, '備考')) { $sec = null; continue; }
        if ($sec === null || $name === '' || str_contains($no, '番号')) continue;
        $mark = preg_match('/＊\s*([0-9０-９])/u', (string)($r[7] ?? ''), $mm) ? mb_convert_kana($mm[1], 'n', 'UTF-8') : '';
        if ($no !== '' && preg_match('/^\d+(の\d+)*$/u', $no)) {
            $key = $sec . '-' . $no; $parent = $key; $sub = 0;
            $items[$key] = array('sec' => $sec, 'no' => $no, 'name' => $name, 'cas' => kk_cas_all((string)($r[4] ?? '')), 'mark' => $mark, 'parent' => '');
        } elseif ($no === '' && $a === '' && $parent !== null) {
            $sub++; $key = $parent . '.' . $sub;
            $items[$key] = array('sec' => $sec, 'no' => $items[$parent]['no'], 'name' => $name, 'cas' => kk_cas_all((string)($r[4] ?? '')), 'mark' => $items[$parent]['mark'], 'parent' => $parent);
        }
    }
    foreach ($items as &$it) { $d = $marks[$it['mark']] ?? ''; $it['from'] = $d !== '' && $d > kk_today() ? $d : ''; }
    unset($it);
    $n2 = count(array_filter($items, fn($i) => $i['sec'] === 'S2' && $i['parent'] === ''));
    if ($n2 < 1000) throw new RuntimeException('厚生労働省の一覧から読めた則別表第2の物が ' . $n2 . ' しかありません。一覧の形が変わったかもしれません（docs/03_seido.md の CSV での取り込みを使ってください）。');
    return array('items' => $items, 'version' => $ver, 'sheet' => $sheet);
}
/**
 * 読んだ厚生労働省の一覧を主の一覧「ra」に重ねる。法令の名称（同梱）はそのまま、CAS と内訳の行（ニッケル／ニッケル化合物 など）を足す。
 * 同梱に無い番号（一覧が新しい）は厚生労働省の名称で足す。前に取り込んだ CAS は入れ替える。
 */
function kk_merge_main(array $parsed, string $source, string $ver): array
{
    $db = kk_db(); $l = kk_list_main(); $lid = (int)$l['id'];
    $have = array(); foreach (kk_all('SELECT key, origin FROM list_items WHERE list_id = ?', array($lid)) as $r) $have[$r['key']] = $r['origin'];
    $db->beginTransaction();
    $db->prepare("UPDATE list_items SET cas = '' WHERE list_id = ?")->execute(array($lid));
    $db->prepare("DELETE FROM list_items WHERE list_id = ? AND origin <> 'law'")->execute(array($lid));
    $upd = $db->prepare('UPDATE list_items SET cas = ? WHERE list_id = ? AND key = ?');
    $ins = $db->prepare('INSERT INTO list_items (list_id, key, sec, no, name, from_date, note, cas, parent_key, origin, sort) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
    $n = array('items' => 0, 'cas' => 0, 'added' => 0, 'sub' => 0); $sort = 900000;
    foreach ($parsed as $key => $it) {
        $n['items']++; $cas = implode(',', $it['cas']); if ($cas !== '') $n['cas']++;
        if (($have[$key] ?? '') === 'law') { $upd->execute(array($cas, $lid, $key)); continue; }
        $psort = (int)(kk_one('SELECT sort FROM list_items WHERE list_id = ? AND key = ?', array($lid, $it['parent'] ?: $key))['sort'] ?? ($sort += 10));
        $ins->execute(array($lid, $key, $it['sec'] ?? '', $it['no'] ?? '', $it['name'], $it['from'] ?? '', $it['note'] ?? '', $cas, $it['parent'] ?? '', $it['parent'] ? 'mhlw_sub' : 'mhlw', $psort + ($it['parent'] ? (int)substr(strrchr($key, '.') ?: '.1', 1) : 5)));
        $it['parent'] ? $n['sub']++ : $n['added']++;
    }
    $db->prepare('UPDATE lists SET cas_source = ?, cas_version = ?, imported_at = ? WHERE id = ?')->execute(array($source, $ver, kk_now(), $lid));
    $db->commit(); kk_lx(true);
    return $n;
}
/** CSV の行（引用符の中の改行も1つの欄として読む・空の行は飛ばす）。 */
function kk_csv_rows(string $text): array
{
    $fh = fopen('php://temp', 'r+'); fwrite($fh, trim($text)); rewind($fh); $rows = array();
    while (($c = fgetcsv($fh, 0, ',', '"', '')) !== false) { if ($c === array(null) || implode('', $c) === '') continue; $rows[] = $c; }
    fclose($fh);
    return $rows;
}
/** 取り込みの CSV（区分, 番号, 名称, CAS, いつから, 備考）を読む。区分は S2・R9・R3 か空。 */
function kk_parse_list_csv(string $text): array
{
    $text = preg_replace('/^\xEF\xBB\xBF/', '', $text); $items = array(); $i = 0;
    foreach (kk_csv_rows($text) as $c) {
        $c = array_map(fn($x) => trim((string)$x), $c + array('', '', '', '', '', ''));
        if ($i === 0 && preg_match('/区分|番号|名称|name/iu', $c[0] . $c[1] . $c[2]) && !kk_cas_all($c[3])) { $i++; continue; }
        $i++;
        $sec = in_array(strtoupper($c[0]), array('S2', 'R9', 'R3'), true) ? strtoupper($c[0]) : '';
        $no = mb_convert_kana($c[1], 'as', 'UTF-8'); $name = mb_substr($c[2], 0, 300);
        if ($name === '') continue;
        $key = $sec !== '' ? $sec . '-' . $no : ($no !== '' ? $no : 'r' . $i);
        if (isset($items[$key])) $key .= '.' . $i;
        $parent = $sec !== '' && str_contains($no, '.') ? $sec . '-' . explode('.', $no)[0] : '';
        $items[$key] = array('sec' => $sec, 'no' => $parent ? explode('.', $no)[0] : $no, 'name' => $name, 'cas' => kk_cas_all($c[3]), 'from' => kk_date($c[4]), 'note' => mb_substr($c[5], 0, 200), 'parent' => $parent);
    }
    return $items;
}
/** 取り込みの Excel を取る（厚生労働省のサイトから）。 */
function kk_fetch_mhlw(): string
{
    $url = (string)KK_MHLW_LIST_URL;
    if (!preg_match('#^https://#', $url)) throw new RuntimeException('取り込む一覧の URL（KK_MHLW_LIST_URL）は https で書いてください。');
    if (!function_exists('curl_init')) throw new RuntimeException('このサーバーでは curl が使えないので、Excel を手元に保存して「ファイルを選んで取り込む」を使ってください。');
    $ch = curl_init($url);
    curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; kkagaku/1.0)'));
    $b = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
    if ($b === false || $code !== 200) throw new RuntimeException('厚生労働省のサイトから取れませんでした（' . ($b === false ? $err : 'HTTP ' . $code) . '）。新しい版が出て URL が変わったときは、設定で URL を直すか、ファイルを選んで取り込んでください。');
    if (strlen((string)$b) > 30 * 1048576) throw new RuntimeException('ファイルが大きすぎます。');
    return (string)$b;
}

/* ================= SDS から成分の下書き ================= */
/**
 * SDS の本文から、製品名・会社名・日付と、成分（物質名・CAS・含有率）を決まった書き方で読む（AI なし）。
 * 含有率は書いてあるとおりを残す（範囲・未満もそのまま）。決めるのは人。
 */
function kk_sds_rules(string $text): array
{
    $t = mb_convert_kana($text, 'asKV', 'UTF-8');
    $t = strtr($t, array('－' => '-', '―' => '-', '‐' => '-', '−' => '-', '–' => '-', '～' => '~', '〜' => '~', '％' => '%'));
    $out = array('comps' => array(), 'notes' => array(), 'name' => '', 'maker' => '', 'issued' => '', 'revised' => '');
    if (preg_match('/(?:製品名|製品の名称|商品名|化学品の名称)\s*[:：]?\s*([^\n]{1,60})/u', $text, $m)) $out['name'] = trim(preg_split('/\s{2,}|　/u', trim($m[1]))[0]);
    if (preg_match('/(?:会社名|供給者|製造者|販売者)(?:の名称)?\s*[:：]?\s*([^\n]{1,60})/u', $text, $m)) $out['maker'] = trim(preg_split('/\s{2,}|　/u', trim($m[1]))[0]);
    $dre = '((?:令和|平成)\s*(?:\d{1,2}|元)\s*年\s*\d{1,2}\s*月\s*\d{1,2}\s*日|\d{4}\s*[年.\/-]\s*\d{1,2}\s*[月.\/-]\s*\d{1,2}\s*日?)';
    if (preg_match('/(?:作成日|発行日|作成年月日|発行年月日)\s*[:：]?\s*' . $dre . '/u', $t, $m)) $out['issued'] = kk_date($m[1]);
    if (preg_match('/(?:改訂日|改定日|改訂年月日|最終改訂)\s*[:：]?\s*' . $dre . '/u', $t, $m)) $out['revised'] = kk_date($m[1]);
    $seen = array();
    foreach (preg_split('/\R/u', $t) as $line) {
        if (!preg_match('/(?<![\d-])(\d{2,7}-\d{2}-\d)(?![\d-])/u', $line, $cm)) continue;
        $cas = kk_cas($cm[1]);
        if ($cas === '') { $out['notes'][] = 'CAS 番号らしい「' . $cm[1] . '」はチェックディジットが合わないので読みませんでした'; continue; }
        if (isset($seen[$cas])) continue; $seen[$cas] = 1;
        $ptxt = '';
        if (preg_match('/(\d+(?:\.\d+)?)\s*%?\s*(?:~|-|から)\s*(\d+(?:\.\d+)?)\s*%/u', $line, $pm)) $ptxt = $pm[1] . '〜' . $pm[2] . '%';
        elseif (preg_match('/(?:<|未満|≦|以下)\s*(\d+(?:\.\d+)?)\s*%|(\d+(?:\.\d+)?)\s*%\s*(?:未満|以下)/u', $line, $pm)) $ptxt = trim($pm[0]);
        elseif (preg_match('/(?:>|≧|以上)\s*(\d+(?:\.\d+)?)\s*%|(\d+(?:\.\d+)?)\s*%\s*以上/u', $line, $pm)) $ptxt = trim($pm[0]);
        elseif (preg_match('/(\d+(?:\.\d+)?)\s*%/u', $line, $pm)) $ptxt = $pm[1] . '%';
        $name = trim(preg_replace('/\s+/u', ' ', str_replace($cm[1], ' ', $line)));
        $name = trim(preg_replace('/((?:<|>|≦|≧)?\s*\d+(?:\.\d+)?\s*%?\s*(?:~|-)?\s*(?:\d+(?:\.\d+)?)?\s*%.*$)|(化管法.*$)|(安衛法.*$)|(政令番号.*$)|(官報公示.*$)/u', '', $name));
        $name = preg_replace('/^[\s:：・\-|]+|[\s:：・\-|]+$/u', '', preg_split('/\s{2,}|\t|\|/u', $name)[0] ?? $name);
        $out['comps'][] = array('name' => mb_substr((string)$name, 0, 160), 'cas' => $cas, 'pct_text' => $ptxt, 'list_key' => '');
    }
    if (!$out['comps']) $out['notes'][] = 'CAS 番号のある成分の行が見つかりませんでした（SDS の「組成及び成分情報」の欄を確かめてください）';
    return $out;
}
/** AI に SDS の本文を読ませて、成分の下書きを作る（JSON で返させ、CAS のチェックディジットが合うものだけを通す）。 */
function kk_ai_sds(string $text): array
{
    if (KK_AI_URL === '') throw new RuntimeException('AI の設定（KK_AI_URL）がありません。');
    $text = mb_substr($text, 0, 12000);
    $sys = "あなたは化学品の安全データシート（SDS）を読み、台帳に写す手伝いをします。渡された SDS の本文だけを根拠にします。\n"
         . "決まり:\n- SDS に書いてあることだけを使う。書いていない値は null にする。推測で埋めない。物質の性質や有害性の説明は書かない。\n"
         . "- components には「組成及び成分情報」の成分を全部入れる。name は SDS の物質名、cas は CAS 番号、pct_text は含有率を書いてあるとおり（範囲・未満もそのまま）。\n"
         . "- issued は SDS の作成日（発行日）、revised は改訂日を YYYY-MM-DD で。無ければ null。\n"
         . "- evidence には根拠にした SDS の文を短く写す（3つまで）。\n"
         . '- 出力は次の形の JSON だけ: {"product":"製品名","maker":"会社名","issued":"2024-04-01","revised":null,"components":[{"name":"トルエン","cas":"108-88-3","pct_text":"30%"}],"evidence":["…"]}';
    $body = array('model' => KK_AI_MODEL, 'temperature' => 0, 'max_tokens' => 1500, 'messages' => array(array('role' => 'system', 'content' => $sys), array('role' => 'user', 'content' => "SDS の本文:\n" . $text)));
    if (str_starts_with((string)KK_AI_MODEL, 'gemma4')) $body['think'] = false;
    $ch = curl_init(KK_AI_URL);
    curl_setopt_array($ch, array(CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 150, CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HTTPHEADER => array_values(array_filter(array('Content-Type: application/json', KK_AI_KEY !== '' ? 'Authorization: Bearer ' . KK_AI_KEY : '')))));
    $res = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
    if ($res === false) throw new RuntimeException('AI につながりません：' . $err);
    $txt = trim((string)(json_decode((string)$res, true)['choices'][0]['message']['content'] ?? ''));
    if ($code >= 400 || $txt === '') throw new RuntimeException('AI から下書きが返りませんでした（HTTP ' . $code . '）。');
    if (!preg_match('/\{.*\}/su', $txt, $m) || !is_array($j = json_decode($m[0], true))) throw new RuntimeException('AI の答えを読めませんでした。もう一度押すか、「SDS の文から読み取る」か手で入れてください。');
    $out = array('name' => mb_substr((string)($j['product'] ?? ''), 0, 160), 'maker' => mb_substr((string)($j['maker'] ?? ''), 0, 160), 'issued' => kk_date((string)($j['issued'] ?? '')), 'revised' => kk_date((string)($j['revised'] ?? '')), 'comps' => array(), 'notes' => array(),
        'evidence' => array_slice(array_map(fn($s) => mb_substr((string)$s, 0, 120), (array)($j['evidence'] ?? array())), 0, 3));
    foreach ((array)($j['components'] ?? array()) as $c) {
        if (!is_array($c)) continue;
        $cas = kk_cas((string)($c['cas'] ?? '')); $name = mb_substr(trim((string)($c['name'] ?? '')), 0, 160);
        if ($name === '' && $cas === '') continue;
        if (($c['cas'] ?? '') !== '' && $c['cas'] !== null && $cas === '') $out['notes'][] = '「' . $name . '」の CAS 番号（' . $c['cas'] . '）はチェックディジットが合わないので外しました';
        $out['comps'][] = array('name' => $name, 'cas' => $cas, 'pct_text' => mb_substr((string)($c['pct_text'] ?? ''), 0, 40), 'list_key' => '');
    }
    return $out;
}
/** 成分の CSV（物質名, CAS, 含有率, 一覧の番号）を読む。 */
function kk_comp_csv(string $text): array
{
    $rows = array(); $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
    foreach (kk_csv_rows($text) as $i => $c) {
        $c = array_map(fn($x) => trim((string)$x), $c + array('', '', '', ''));
        if ($i === 0 && !kk_cas($c[1]) && preg_match('/物質|名|name/iu', $c[0])) continue;   // 見出し
        $rows[] = array('name' => mb_substr($c[0], 0, 160), 'cas' => kk_cas($c[1]) ?: mb_substr($c[1], 0, 20), 'pct_text' => mb_substr($c[2], 0, 40), 'list_key' => kk_parse_key($c[3]));
    }
    return $rows;
}

/* ================= 期限と一覧 ================= */
/** 見直し日が近い・過ぎたリスクアセスメントの記録。 */
function kk_due_ra(): array
{
    $lim = date('Y-m-d', strtotime('+' . kk_soon_days() . ' days'));
    return kk_all("SELECT r.*, s.name sname FROM ra r LEFT JOIN sites s ON s.id = r.site_id WHERE r.next_review <> '' AND r.next_review IS NOT NULL AND r.next_review <= ?
        AND NOT EXISTS (SELECT 1 FROM ra r2 JOIN ra_products a2 ON a2.ra_id = r2.id JOIN ra_products a1 ON a1.product_id = a2.product_id WHERE a1.ra_id = r.id AND r2.id <> r.id AND r2.done_on > r.done_on AND r2.title = r.title)
        ORDER BY r.next_review", array($lim));
}
/** 期限が近い・過ぎた措置（済んでいないもの）。 */
function kk_due_actions(): array
{
    $lim = date('Y-m-d', strtotime('+' . kk_soon_days() . ' days'));
    return kk_all("SELECT a.*, r.title, r.id rid, s.name sname FROM ra_actions a JOIN ra r ON r.id = a.ra_id LEFT JOIN sites s ON s.id = r.site_id WHERE (a.done_on IS NULL OR a.done_on = '') AND a.due <> '' AND a.due IS NOT NULL AND a.due <= ? ORDER BY a.due", array($lim));
}
/** SDS が古い製品（改訂日・無ければ作成日から設定の年数以上）と、SDS の日付・PDF が無い製品。 */
function kk_due_sds(): array
{
    $lim = date('Y-m-d', strtotime('-' . kk_sds_years() . ' years')); $old = array(); $none = array();
    foreach (kk_all('SELECT p.*, s.name sname FROM products p LEFT JOIN sites s ON s.id = p.site_id ORDER BY p.name') as $p) {
        $d = (string)($p['sds_revised'] ?: $p['sds_issued']);
        if ($d !== '' && $d <= $lim) $old[] = $p + array('base' => $d, 'years' => round(kk_days($d, kk_today()) / 365.25, 1));
        if ($d === '' || !$p['sds_name']) $none[] = $p + array('why' => $d === '' ? ($p['sds_name'] ? 'SDS の日付が無い' : 'SDS の PDF と日付が無い') : 'SDS の PDF が無い');
    }
    return array($old, $none);
}
/** 一覧に載っている成分を含む製品（成分ごとの照合と、その製品のいちばん新しいリスクアセスメントの記録）。 */
function kk_listed_products(): array
{
    $out = array();
    foreach (kk_all('SELECT p.*, s.name sname FROM products p LEFT JOIN sites s ON s.id = p.site_id ORDER BY p.name') as $p) {
        $hits = array();
        foreach (kk_comps((int)$p['id']) as $c) foreach (kk_match($c) as $m) if ($m['item']) $hits[] = array('comp' => $c, 'm' => $m);
        if (!$hits) continue;
        $ra = kk_one('SELECT r.id, r.done_on, r.next_review, r.title FROM ra r JOIN ra_products a ON a.ra_id = r.id WHERE a.product_id = ? ORDER BY r.done_on DESC, r.id DESC LIMIT 1', array((int)$p['id']));
        $out[] = array('p' => $p, 'hits' => $hits, 'ra' => $ra, 'now' => (bool)array_filter($hits, fn($x) => $x['m']['future'] === ''));
    }
    return $out;
}
/** いま選任の記録がない事業場（役割ごと）。 */
function kk_unappointed(string $role = 'kanri'): array
{
    return kk_all("SELECT * FROM sites s WHERE NOT EXISTS (SELECT 1 FROM people p WHERE p.site_id = s.id AND p.role = ? AND (p.ended_on IS NULL OR p.ended_on = '' OR p.ended_on > ?)) ORDER BY id", array($role, kk_today()));
}

/* ================= 画面の共通部品 ================= */
function kk_head(string $title): void
{
    header('Content-Type: text/html; charset=utf-8'); header('X-Robots-Tag: noindex'); header('Cache-Control: no-store'); header('X-Content-Type-Options: nosniff'); header('Referrer-Policy: same-origin');
    $c = h(KK_BRAND_COLOR);
    echo '<!doctype html><html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">'
       . '<meta name="robots" content="noindex"><meta name="color-scheme" content="light only"><meta name="theme-color" content="' . $c . '"><title>' . h($title) . '</title><style>'
       . ':root{--b:' . $c . ';--bd:#0b524c;--ink:#16201f;--mut:#5d6866;--line:#dde6e4;--paper:#f5f9f8;--ng:#c62828;--ok:#0a7a4e;--soft:#e3f3f0}'
       . '*{box-sizing:border-box}html,body{overflow-x:hidden;max-width:100%}'
       . 'body{margin:0;background:var(--paper);color:var(--ink);font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","Hiragino Sans","Noto Sans JP",Meiryo,sans-serif;line-height:1.7;-webkit-text-size-adjust:100%}'
       . 'img{max-width:100%}.wrap{max-width:1100px;margin:0 auto;padding:14px}a{color:var(--bd)}'
       . 'header.top{background:#fff;border-bottom:3px solid var(--b)}header.top .wrap{display:flex;align-items:center;gap:10px;padding:9px 14px;flex-wrap:wrap}'
       . 'a.brand{display:flex;align-items:center;gap:8px;color:var(--ink);text-decoration:none;font-weight:900;font-size:17px;min-width:0}a.brand img{width:32px;height:36px;object-fit:contain;flex:0 0 auto}a.brand small{display:block;font-size:11px;font-weight:400;color:var(--mut);line-height:1.2}'
       . 'nav.tabs{display:flex;gap:6px;flex-wrap:wrap;margin-left:auto;align-items:center}nav.tabs a{font-size:13px;padding:5px 11px;border:1px solid var(--line);border-radius:99px;text-decoration:none;color:var(--mut);background:#fff;white-space:nowrap}nav.tabs a.on{border-color:var(--b);color:var(--bd);font-weight:800}'
       . '.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:16px;margin:12px 0;min-width:0}'
       . 'h1{font-size:21px;margin:2px 0 8px;line-height:1.4;word-break:break-word}h2{font-size:16.5px;margin:0 0 8px}h3{font-size:15px;margin:12px 0 6px}p{margin:0 0 8px}.mut{color:var(--mut);font-size:13.5px}'
       . '.btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;background:var(--b);color:#fff;border:0;border-radius:12px;padding:11px 18px;font-size:15px;font-weight:800;cursor:pointer;text-decoration:none;font-family:inherit;-webkit-appearance:none}'
       . '.btn.ghost{background:#fff;color:var(--bd);border:2px solid var(--b)}.btn.gray{background:#fff;color:var(--mut);border:2px solid #c5d1ce}.btn.sm{font-size:13px;padding:6px 12px;border-radius:9px}.btn[disabled]{opacity:.5}'
       . '.tag{display:inline-block;border-radius:99px;padding:0 9px;font-size:11.5px;font-weight:800;white-space:nowrap}.tag.in{background:#fdeaea;color:#8f1d1d;border:1px solid #eab6b6}.tag.fu{background:#fff4d6;color:#7a5200;border:1px solid #ecd08a}.tag.out{background:#eef0f2;color:#4b5563;border:1px solid #d1d5db}.tag.ok{background:#e7f6ee;color:#0a5c3b;border:1px solid #a9d9bf}'
       . '.lv{display:inline-block;border-radius:7px;padding:1px 9px;font-size:12.5px;font-weight:900;white-space:nowrap}.lv.over{background:#fdeaea;color:#a11d1d;border:1px solid #eab6b6}.lv.near{background:#fff4d6;color:#7a5200;border:1px solid #ecd08a}.lv.ok{background:#e7f6ee;color:#0a5c3b;border:1px solid #a9d9bf}'
       . 'input[type=text],input[type=password],input[type=date],input[type=search],input[type=number],input[type=url],select,textarea{width:100%;font-size:16px;font-family:inherit;border:2px solid var(--line);border-radius:11px;padding:9px 12px;background:#fff;color:var(--ink)}textarea{min-height:90px;line-height:1.7}'
       . 'label.f{display:block;font-size:13.5px;font-weight:800;margin:10px 0 4px}label.c{display:inline-flex;gap:5px;align-items:center;margin:2px 12px 2px 0;font-size:14px}'
       . '.grid2{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:12px}.grid2>*{min-width:0}.grid3{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px}.grid3>*{min-width:0}.grid4{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px}.grid4>*{min-width:0}'
       . '.scroll-x{overflow-x:auto;-webkit-overflow-scrolling:touch;max-width:100%}table{border-collapse:collapse;width:100%;font-size:13.5px}th,td{border-bottom:1px solid var(--line);padding:7px 9px;text-align:left;vertical-align:top;word-break:break-word}th{background:#eef5f3;white-space:nowrap;font-size:12.5px}td.n,th.n{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}'
       . 'table.inp td{padding:4px}table.inp input,table.inp select{padding:6px 8px;font-size:15px;border-radius:8px}'
       . 'dl.meta{display:grid;grid-template-columns:max-content minmax(0,1fr);gap:3px 14px;margin:0;font-size:13.5px}dl.meta dt{color:var(--mut)}dl.meta dd{margin:0;word-break:break-word}'
       . '.stat{background:#fff;border:1px solid var(--line);border-radius:14px;padding:12px 14px;min-width:0}.stat b{display:block;font-size:24px;line-height:1.2}.stat span{font-size:12.5px;color:var(--mut)}a.stat{text-decoration:none;color:var(--ink)}'
       . '.note{background:#fff8e6;border:1px solid #e9c46a;color:#5e4500;border-radius:10px;padding:8px 12px;font-size:13px;margin:10px 0}.info{background:#eef7f5;border:1px solid #b9ddd6;color:#0b4a44;border-radius:10px;padding:8px 12px;font-size:13px;margin:10px 0}'
       . '.demo{background:#fff8e6;border:1px solid #e3b440;color:#6b4d00;border-radius:10px;padding:8px 12px;font-size:13px;margin:10px 0}.err{background:#fdeaea;border:1px solid #eab6b6;color:#8a2f2f;border-radius:10px;padding:8px 12px;font-size:14px;margin:10px 0}.ok-msg{background:#e7f6ee;border:1px solid #9ed3b6;color:#0a5c3b;border-radius:10px;padding:8px 12px;font-size:14px;margin:10px 0}'
       . '.warn{color:#a11d1d;font-size:12.5px;font-weight:700}.bar{display:flex;gap:8px;align-items:center;flex-wrap:wrap}.bar select{width:auto}.bar input[type=search]{max-width:340px}'
       . 'details.box{background:#f6faf9;border:1px solid var(--line);border-radius:12px;padding:10px 14px;margin:8px 0}'
       . '[hidden]{display:none!important}footer{text-align:center;font-size:12px;color:var(--mut);padding:14px 0 calc(26px + env(safe-area-inset-bottom))}footer a{color:var(--mut)}'
       . '@media(max-width:700px){.grid2,.grid3{grid-template-columns:minmax(0,1fr)}.grid4{grid-template-columns:repeat(2,minmax(0,1fr))}nav.tabs{margin-left:0;width:100%}}'
       . '@media print{header.top,.noprint,footer,.demo{display:none!important}body{background:#fff;font-size:10.5pt}.card{border:0;padding:0;margin:0 0 10px}.wrap{max-width:none;padding:0}.blk{break-inside:avoid}th{background:#eee!important;-webkit-print-color-adjust:exact;print-color-adjust:exact}.scroll-x{overflow:visible}}'
       . 'table.form{border:1.5px solid #333}table.form th,table.form td{border:1px solid #555;padding:6px 8px;font-size:12.5px}table.form th{background:#f1f1f1;white-space:normal;width:13em}'
       . '</style></head><body>';
}
function kk_top(string $on = ''): void
{
    $tabs = array('' => 'ホーム', 'products' => '製品と成分', 'check' => '照合', 'ra' => 'リスクアセスメント', 'due' => '期限と一覧', 'people' => '選任', 'lists' => '法令の一覧');
    echo '<header class="top"><div class="wrap"><a class="brand" href="' . h(kk_u()) . '"><img src="kkagaku-mascot.png" width="32" height="36" alt="Kurage"><span>Kurage 化学物質管理台帳<small>' . h(KK_ORG_NAME) . '</small></span></a><nav class="tabs">';
    foreach ($tabs as $p => $t) echo '<a class="' . ($p === $on ? 'on' : '') . '" href="' . h(kk_u($p)) . '">' . h($t) . '</a>';
    echo '</nav></div></header><div class="wrap">';
    if (KK_DEMO) echo '<div class="demo">これはデモです。入っているのは架空の会社の見本のデータで、あなた専用です（ほかの人には見えません）。2日たつと消えます。製品を足したり、リスクアセスメントの記録を作ったりして試せます。</div>';
}
function kk_foot(): void
{
    echo '<p class="mut noprint" style="margin-top:16px">照合は、成分の CAS 番号・名称が法令の一覧に載っているかを見るだけの<b>目安</b>です。最終判断は化学物質管理者が行います（厚生労働省の一覧の注：対象かどうかの判断は物質名で行う）。'
       . 'このシステムは物質の性質・有害性の説明やリスクの計算をしません。一覧の出どころと版は<a href="' . h(kk_u('lists')) . '">法令の一覧</a>に出ています。</p>';
    echo '</div><footer>Kurage 化学物質管理台帳';
    if (!KK_DEMO && kk_in()) echo '　<a href="' . h(kk_u('settings')) . '">設定</a>　<a href="' . h(kk_u('logout')) . '">ログアウト</a>';
    if (KK_DEMO) echo '<p style="margin:6px 0">これはデモです。<a href="./#ref=kkagaku-demo-foot">製品の説明を見る</a></p><script src="https://kurage.exbridge.jp/partner-bar.js" defer></script>';
    echo '</footer></body></html>';
}
function kk_csrf(): string { if (empty($_SESSION['kk_csrf'])) $_SESSION['kk_csrf'] = bin2hex(random_bytes(16)); return '<input type="hidden" name="csrf" value="' . h($_SESSION['kk_csrf']) . '">'; }
function kk_csrf_ok(): bool { return isset($_SESSION['kk_csrf'], $_POST['csrf']) && hash_equals((string)$_SESSION['kk_csrf'], (string)$_POST['csrf']); }
// ログインの印は、置いたフォルダと合言葉から作る（同じホストに複数置いても混ざらない・合言葉を変えると入り直し）
function kk_fp(): string { return hash('sha256', __DIR__ . "\0" . (string)KK_PASS); }
function kk_in(): bool { return KK_DEMO || (isset($_SESSION['kk_in']) && hash_equals(kk_fp(), (string)$_SESSION['kk_in'])); }
function kk_post(): bool { return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'; }
function kk_404(): void { http_response_code(404); kk_head('見つかりません｜Kurage 化学物質管理台帳'); kk_top(''); echo '<div class="card"><h1>見つかりません</h1><a class="btn" href="' . h(kk_u()) . '">ホームへ</a></div>'; kk_foot(); }
function kk_msgs(string $msg, string $err): string { return ($msg !== '' ? '<div class="ok-msg">' . h($msg) . '</div>' : '') . ($err !== '' ? '<div class="err">' . h($err) . '</div>' : ''); }
function kk_site_sel(string $name, $cur, bool $blank = true): string
{
    $o = '<select name="' . h($name) . '">' . ($blank ? '<option value="">（事業場を選ぶ）</option>' : '');
    foreach (kk_sites() as $s) $o .= '<option value="' . (int)$s['id'] . '"' . ((int)$cur === (int)$s['id'] ? ' selected' : '') . '>' . h($s['name']) . '</option>';
    return $o . '</select>';
}
/** 照合の結果の札。 */
function kk_tag(string $listed): string
{
    return array('now' => '<span class="tag in">一覧に載っている</span>', 'future' => '<span class="tag fu">これから一覧に入る</span>')[$listed] ?? '<span class="tag out">一致なし</span>';
}
/** 照合の結果（1つの成分・一覧ごと）を文にする。 */
function kk_match_html(array $ms): string
{
    $o = array();
    foreach ($ms as $m) {
        $l = $m['list']; $short = $l['code'] === 'ra' ? '' : '［' . h($l['name']) . '］';
        if ($m['item']) {
            $it = $m['item'];
            $s = $short . ($m['future'] !== '' ? '<span class="tag fu">' . h(kk_wareki($m['future'])) . 'から一覧に入る</span> ' : '<span class="tag in">一覧に載っている</span> ') . '<b>' . h(kk_item_label($it)) . '</b>'
               . '<br><span class="mut">' . h(kk_how_name($m['how'])) . 'で一致' . ($it['note'] ? '・法令の備考：' . h($it['note']) : '') . '</span>';
            if ($it['prev_name'] && $it['until'] > kk_today()) $s .= '<br><span class="mut">今の名称は「' . h($it['prev_name']) . '」。' . h(kk_wareki((string)$it['until'])) . 'から上の名称になる</span>';
        } else {
            $s = $short . '<span class="tag out">一致なし</span> <span class="mut">この一覧の CAS 番号・名称と一致しない' . ($l['code'] === 'ra' && !kk_list_has_cas($l) ? '（一覧に CAS が入っていないので名称だけで見た）' : '') . '。「〜及びその化合物」のようにまとめた名前の物は CAS では当たらないので、SDS と一覧で確かめる</span>';
        }
        $o[] = $s;
    }
    return implode('<br>', $o) ?: '<span class="mut">有効な一覧がありません</span>';
}

/* ================= 入口 ================= */
if (PHP_SAPI !== 'cli' || getenv('KK_WEB_TEST')) {
    session_name('kkagaku_' . substr(hash('sha256', __DIR__), 0, 12)); session_start();
    $p = (string)($_GET['p'] ?? '');
    if (($_GET['api'] ?? '') === 'mcp') { kk_api_mcp(); exit; }
    if ($p === 'login' || !kk_in()) { kk_page_login(); exit; }
    switch ($p) {
        case 'settings': kk_page_settings(); break;
        case 'site': kk_page_site((int)($_GET['id'] ?? 0)); break;
        case 'products': kk_page_products(); break;
        case 'product': kk_page_product((int)($_GET['id'] ?? 0)); break;
        case 'product_edit': kk_page_product_edit((int)($_GET['id'] ?? 0)); break;
        case 'sds': kk_page_sds(); break;
        case 'check': kk_page_check(); break;
        case 'ra': kk_page_ra_list(); break;
        case 'ra_edit': kk_page_ra_edit((int)($_GET['id'] ?? 0)); break;
        case 'ra_view': kk_page_ra_view((int)($_GET['id'] ?? 0)); break;
        case 'ra_print': kk_page_ra_print((int)($_GET['id'] ?? 0)); break;
        case 'due': kk_page_due(); break;
        case 'people': kk_page_people(); break;
        case 'person': kk_page_person((int)($_GET['id'] ?? 0)); break;
        case 'lists': kk_page_lists(); break;
        case 'list': kk_page_list((int)($_GET['id'] ?? 0)); break;
        case 'csv': kk_page_csv(); break;
        case 'logout': $_SESSION = array(); header('Location: ' . kk_u()); break;
        default: kk_page_home();
    }
}

/* ================= 画面 ================= */
function kk_page_login(): void
{
    $err = '';
    if (kk_post()) {
        if (KK_PASS !== '' && hash_equals((string)KK_PASS, (string)($_POST['pass'] ?? ''))) { session_regenerate_id(true); $_SESSION['kk_in'] = kk_fp(); header('Location: ' . kk_u()); return; }
        $err = KK_PASS === '' ? '合言葉（KK_PASS）が設定されていません。kkagaku_config.php に書いてください。' : '合言葉が違います。';
        usleep(600000);
    }
    kk_head('ログイン｜Kurage 化学物質管理台帳'); kk_top('login');
    echo '<div class="card" style="max-width:420px;margin:30px auto"><h1>ログイン</h1>' . ($err ? '<div class="err">' . h($err) . '</div>' : '')
       . '<form method="post"><label class="f">合言葉</label><input type="password" name="pass" autocomplete="current-password" autofocus><p style="margin-top:12px"><button class="btn">入る</button></p></form></div>';
    kk_foot();
}

function kk_page_home(): void
{
    $n_prod = (int)kk_db()->query('SELECT COUNT(*) FROM products')->fetchColumn();
    $lp = kk_listed_products(); $n_lp = count(array_filter($lp, fn($x) => $x['now'])); $n_lpf = count($lp) - $n_lp; $n_nora = count(array_filter($lp, fn($x) => $x['now'] && !$x['ra']));
    $dra = kk_due_ra(); $dac = kk_due_actions(); [$sold, $snone] = kk_due_sds(); $un = kk_unappointed('kanri'); $main = kk_list_main();
    $n_ra = (int)kk_db()->query('SELECT COUNT(*) FROM ra')->fetchColumn();
    kk_head('ホーム｜Kurage 化学物質管理台帳'); kk_top('');
    echo '<div class="card"><h1>化学物質管理者の台帳</h1><p class="mut">化学品と SDS を台帳にし、成分が法令の一覧（ラベル表示・SDS 交付等の義務対象物質＝リスクアセスメント対象物）に載っているかを照合して、リスクアセスメントの記録と期限を管理します。</p>';
    if (!kk_sites()) echo '<p>まず「＋ 事業場」で事業場を登録し、「製品と成分」で化学品と SDS を登録してください。</p>';
    echo '<div class="grid3" style="margin-top:8px">'
       . '<a class="stat" href="' . h(kk_u('products')) . '"><b>' . $n_prod . '</b><span>製品（化学品）</span></a>'
       . '<a class="stat" href="' . h(kk_u('due') . '#listed') . '"><b' . ($n_lp ? ' style="color:#a11d1d"' : '') . '>' . $n_lp . '</b><span>一覧に載っている成分を含む製品' . ($n_lpf ? '（ほかに、これから一覧に入る ' . $n_lpf . '）' : '') . '</span></a>'
       . '<a class="stat" href="' . h(kk_u('due') . '#listed') . '"><b' . ($n_nora ? ' style="color:#a11d1d"' : '') . '>' . $n_nora . '</b><span>そのうちリスクアセスメントの記録がまだ無い製品</span></a>'
       . '<a class="stat" href="' . h(kk_u('due') . '#ra') . '"><b' . ($dra ? ' style="color:#a11d1d"' : '') . '>' . count($dra) . '</b><span>見直し日が' . kk_soon_days() . '日以内・過ぎた記録（記録 ' . $n_ra . ' 件中）</span></a>'
       . '<a class="stat" href="' . h(kk_u('due') . '#act') . '"><b' . ($dac ? ' style="color:#a11d1d"' : '') . '>' . count($dac) . '</b><span>期限が' . kk_soon_days() . '日以内・過ぎた措置</span></a>'
       . '<a class="stat" href="' . h(kk_u('due') . '#sds') . '"><b' . ($sold ? ' style="color:#a11d1d"' : '') . '>' . count($sold) . '</b><span>SDS が古い製品（改訂から' . kk_sds_years() . '年以上）' . ($snone ? '・日付か PDF が無い ' . count($snone) : '') . '</span></a>'
       . '</div></div>';
    if ($main) {
        echo '<div class="card"><h2>照合に使う一覧</h2><p><b>' . h($main['name']) . '</b>（' . number_format((int)kk_one('SELECT COUNT(*) n FROM list_items WHERE list_id = ?', array((int)$main['id']))['n']) . ' 行）<br><span class="mut">' . h(kk_list_ver($main)) . '</span></p>';
        if (!kk_list_has_cas($main)) echo '<div class="note">いまは法令の番号と名称だけで照合しています（CAS 番号は同梱していません）。「法令の一覧」から厚生労働省の一覧（Excel）を取り込むと、CAS 番号でも照合できます。</div><p class="noprint"><a class="btn sm" href="' . h(kk_u('lists')) . '">厚生労働省の一覧を取り込む</a></p>';
        echo '</div>';
    }
    if ($un) { echo '<div class="card"><h2>化学物質管理者の選任の記録がない事業場</h2><ul>'; foreach ($un as $s) echo '<li>' . h($s['name']) . '</li>'; echo '</ul><p class="mut">リスクアセスメント対象物を製造し、又は取り扱う事業場ごとに選任します（則第12条の5）。<a href="' . h(kk_u('people')) . '">選任の記録</a></p></div>'; }
    if ($dra || $dac) {
        echo '<div class="card"><h2>近い期限</h2><div class="scroll-x"><table><tr><th>期限</th><th>内容</th><th>事業場</th></tr>';
        foreach ($dra as $r) echo '<tr><td>' . kk_due_badge((string)$r['next_review']) . '</td><td>見直し：<a href="' . h(kk_u('ra_view', array('id' => $r['id']))) . '">' . h($r['title']) . '</a></td><td>' . h($r['sname']) . '</td></tr>';
        foreach ($dac as $a) echo '<tr><td>' . kk_due_badge((string)$a['due']) . '</td><td>措置：' . h($a['what']) . '（' . h($a['owner']) . '）<br><span class="mut"><a href="' . h(kk_u('ra_view', array('id' => $a['rid']))) . '">' . h($a['title']) . '</a></span></td><td>' . h($a['sname']) . '</td></tr>';
        echo '</table></div></div>';
    }
    echo '<p class="noprint"><a class="btn ghost sm" href="' . h(kk_u('site')) . '">＋ 事業場</a> ';
    foreach (kk_sites() as $s) echo '<a class="btn gray sm" href="' . h(kk_u('site', array('id' => $s['id']))) . '">' . h($s['name']) . '</a> ';
    echo '<a class="btn gray sm" href="' . h(kk_u('settings')) . '">設定</a></p>';
    kk_foot();
}
function kk_due_badge(string $d): string
{
    $n = kk_days(kk_today(), $d);
    return '<b>' . h($d) . '</b><br>' . ($n < 0 ? '<span class="lv over">' . (-$n) . '日過ぎた</span>' : '<span class="lv near">あと' . $n . '日</span>');
}

function kk_page_settings(): void
{
    $msg = ''; $err = '';
    if (kk_post()) {
        if (!kk_csrf_ok()) $err = '画面を開き直してから、もう一度保存してください。';
        else {
            $y = (int)kk_num((string)($_POST['sds_years'] ?? '')); $d = (int)kk_num((string)($_POST['soon_days'] ?? ''));
            if ($y < 1 || $y > 30 || $d < 1 || $d > 365) $err = '年数は 1〜30、日数は 1〜365 で入れてください。';
            else { kk_set('sds_years', (string)$y); kk_set('soon_days', (string)$d); $msg = '保存しました。'; }
        }
    }
    kk_head('設定｜Kurage 化学物質管理台帳'); kk_top('');
    echo '<div class="card" style="max-width:760px"><h1>設定</h1>' . kk_msgs($msg, $err) . '<form method="post">' . kk_csrf()
       . '<label class="f">SDS が古いとみる年数（改訂日・無ければ作成日から）</label><input type="number" name="sds_years" min="1" max="30" value="' . kk_sds_years() . '" style="max-width:140px">'
       . '<p class="mut">初めは ' . KK_SDS_REVIEW_YEARS_LAW . ' 年。SDS を渡す側は、直近の確認から5年以内ごとに1回、記載の変更の必要性を確かめることになっています（則第34条の2の5第2項）。受け取る側の目安として使い、最新版をメーカーに確かめるきっかけにします。</p>'
       . '<label class="f">期限が近いとみる日数</label><input type="number" name="soon_days" min="1" max="365" value="' . kk_soon_days() . '" style="max-width:140px">'
       . '<p style="margin-top:14px"><button class="btn">保存</button> <a class="btn gray" href="' . h(kk_u()) . '">戻る</a></p></form>'
       . '<p class="mut" style="margin-top:10px">会社の名前・合言葉・AI・厚生労働省の一覧の URL は、サーバーの kkagaku_config.php に書きます（docs/01_setup.md）。</p></div>';
    kk_foot();
}

function kk_page_site(int $id): void
{
    $s = $id ? kk_site($id) : null; if ($id && !$s) { kk_404(); return; }
    $err = '';
    if (kk_post()) {
        $v = array('name' => trim((string)($_POST['name'] ?? '')), 'address' => trim((string)($_POST['address'] ?? '')), 'makes' => !empty($_POST['makes']) ? 1 : 0, 'note' => trim((string)($_POST['note'] ?? '')));
        if (!kk_csrf_ok()) $err = '画面を開き直してから、もう一度保存してください。';
        elseif (!empty($_POST['delete']) && $s) { kk_db()->prepare('DELETE FROM sites WHERE id = ?')->execute(array($id)); header('Location: ' . kk_u()); return; }
        elseif ($v['name'] === '') $err = '事業場の名前を入れてください。';
        else {
            $a = array(mb_substr($v['name'], 0, 120), mb_substr($v['address'], 0, 200), $v['makes'], $v['note']);
            if ($s) kk_db()->prepare('UPDATE sites SET name=?, address=?, makes=?, note=? WHERE id=?')->execute(array_merge($a, array($id)));
            else kk_db()->prepare('INSERT INTO sites (name, address, makes, note, created_at) VALUES (?,?,?,?,?)')->execute(array_merge($a, array(kk_now())));
            header('Location: ' . kk_u()); return;
        }
        $s = array_merge($s ?: array(), $v);
    }
    $s = $s ?: array('name' => '', 'address' => '', 'makes' => 0, 'note' => '');
    kk_head(($id ? '事業場を直す' : '事業場を登録') . '｜Kurage 化学物質管理台帳'); kk_top('');
    echo '<div class="card" style="max-width:780px"><h1>' . ($id ? '事業場を直す' : '事業場を登録') . '</h1>' . ($err ? '<div class="err">' . h($err) . '</div>' : '') . '<form method="post">' . kk_csrf()
       . '<label class="f">事業場の名前</label><input type="text" name="name" value="' . h($s['name']) . '" required placeholder="例：本社工場">'
       . '<label class="f">所在地</label><input type="text" name="address" value="' . h($s['address']) . '">'
       . '<label class="c" style="margin-top:12px"><input type="checkbox" name="makes" value="1"' . ((int)$s['makes'] ? ' checked' : '') . '> リスクアセスメント対象物を製造している事業場</label>'
       . '<p class="mut">製造している事業場の化学物質管理者は、厚生労働大臣が定める講習を修了した者などから選任します（則第12条の5第3項第2号イ）。選任の記録の画面に注意を出すために使います。</p>'
       . '<label class="f">メモ</label><textarea name="note">' . h($s['note']) . '</textarea>'
       . '<p style="margin-top:14px;display:flex;gap:8px;flex-wrap:wrap"><button class="btn">保存</button><a class="btn gray" href="' . h(kk_u()) . '">戻る</a>';
    if ($id) echo '<span style="flex:1"></span><button class="btn gray sm" name="delete" value="1" formnovalidate onclick="return confirm(\'この事業場と、その選任の記録を消します（製品と記録は残り、事業場が空になります）。よろしいですか？\')">事業場を消す</button>';
    echo '</p></form></div>';
    kk_foot();
}

/* ----- 製品と成分 ----- */
function kk_page_products(): void
{
    $q = trim((string)($_GET['q'] ?? '')); $only = (string)($_GET['only'] ?? ''); $site = (int)($_GET['site'] ?? 0);
    $w = array(); $a = array();
    if ($q !== '') { $w[] = '(p.name LIKE ? OR p.maker LIKE ? OR p.use LIKE ? OR p.location LIKE ? OR p.dept LIKE ? OR EXISTS (SELECT 1 FROM components c WHERE c.product_id = p.id AND (c.name LIKE ? OR c.cas LIKE ?)))'; array_push($a, "%$q%", "%$q%", "%$q%", "%$q%", "%$q%", "%$q%", "%$q%"); }
    if ($site) { $w[] = 'p.site_id = ?'; $a[] = $site; }
    $ps = kk_all('SELECT p.*, s.name sname FROM products p LEFT JOIN sites s ON s.id = p.site_id' . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY p.name', $a);
    kk_head('製品と成分｜Kurage 化学物質管理台帳'); kk_top('products');
    echo '<div class="card"><div class="bar"><h1 style="margin:0">製品（化学品）と成分</h1><span style="flex:1"></span><a class="btn sm" href="' . h(kk_u('product_edit')) . '">＋ 製品を足す</a><a class="btn gray sm" href="' . h(kk_u('csv', array('t' => 'products'))) . '">製品と成分の CSV</a></div>';
    echo '<form method="get" class="bar" style="margin-top:8px"><input type="hidden" name="p" value="products"><input type="search" name="q" value="' . h($q) . '" placeholder="製品名・メーカー・保管場所・成分名・CAS で探す">'
       . str_replace('<option value="">（事業場を選ぶ）</option>', '<option value="">すべての事業場</option>', kk_site_sel('site', $site))
       . '<select name="only"><option value="">すべて</option><option value="listed"' . ($only === 'listed' ? ' selected' : '') . '>一覧に載っている成分を含む</option><option value="nosds"' . ($only === 'nosds' ? ' selected' : '') . '>SDS の PDF が無い</option></select><button class="btn gray sm">探す</button></form>';
    echo '<div class="scroll-x" style="margin-top:8px"><table><tr><th>製品名</th><th>メーカー・用途</th><th>保管場所・使用部署</th><th>照合</th><th>SDS</th></tr>';
    $shown = 0;
    foreach ($ps as $p) {
        $cs = kk_comps((int)$p['id']); $now = 0; $fu = 0;
        foreach ($cs as $c) { $l = kk_listed($c); if ($l === 'now') $now++; elseif ($l === 'future') $fu++; }
        if ($only === 'listed' && !$now && !$fu) continue;
        if ($only === 'nosds' && $p['sds_name']) continue;
        $shown++;
        $sd = (string)($p['sds_revised'] ?: $p['sds_issued']);
        echo '<tr><td><a href="' . h(kk_u('product', array('id' => $p['id']))) . '"><b>' . h($p['name']) . '</b></a>' . ($p['sname'] ? '<br><span class="mut">' . h($p['sname']) . '</span>' : '') . '</td><td>' . h($p['maker']) . ($p['use'] ? '<br><span class="mut">' . h($p['use']) . '</span>' : '') . '</td>'
           . '<td>' . h($p['location']) . ($p['dept'] ? '<br><span class="mut">' . h($p['dept']) . '</span>' : '') . '</td>'
           . '<td>成分 ' . count($cs) . '<br>' . ($now ? '<span class="tag in">載っている ' . $now . '</span> ' : '') . ($fu ? '<span class="tag fu">これから ' . $fu . '</span>' : '') . (!$now && !$fu ? '<span class="tag out">一致なし</span>' : '') . '</td>'
           . '<td>' . ($p['sds_name'] ? 'PDF あり' : '<span class="warn">PDF なし</span>') . ($sd !== '' ? '<br><span class="mut">' . ($p['sds_revised'] ? '改訂 ' : '作成 ') . h($sd) . '</span>' : '') . '</td></tr>';
    }
    echo '</table></div>' . (!$shown ? '<p class="mut">ありません。「＋ 製品を足す」から、SDS を見ながら登録してください。</p>' : '') . '</div>';
    kk_foot();
}
function kk_comp_table(array $cs): string
{
    $o = '<div class="scroll-x"><table><tr><th>成分（SDS の物質名）</th><th>CAS</th><th>含有率</th><th>法令の一覧との照合</th></tr>';
    foreach ($cs as $c) {
        $o .= '<tr><td><b>' . h($c['name']) . '</b></td><td>' . h($c['cas']) . ((string)$c['cas'] !== '' && kk_cas((string)$c['cas']) === '' ? '<br><span class="warn">CAS の形が違う</span>' : '') . '</td>'
            . '<td>' . h($c['pct_text']) . '</td><td>' . kk_match_html(kk_match($c)) . '</td></tr>';
    }
    return $o . '</table></div>';
}
function kk_page_product(int $id): void
{
    $p = kk_product($id); if (!$p) { kk_404(); return; }
    $cs = kk_comps($id); $site = $p['site_id'] ? kk_site((int)$p['site_id']) : null;
    $ras = kk_all('SELECT r.* FROM ra r JOIN ra_products a ON a.ra_id = r.id WHERE a.product_id = ? ORDER BY r.done_on DESC', array($id));
    kk_head($p['name'] . '｜Kurage 化学物質管理台帳'); kk_top('products');
    echo '<p class="mut" style="margin:4px 0"><a href="' . h(kk_u('products')) . '">← 製品の一覧</a></p>';
    if (!empty($_GET['e'])) echo '<div class="err">' . h((string)$_GET['e']) . '</div>';
    $sdsfile = $p['sds_name'] && is_file(kk_dir() . '/sds/' . $id . '.pdf');
    $sd = (string)($p['sds_revised'] ?: $p['sds_issued']); $old = $sd !== '' && $sd <= date('Y-m-d', strtotime('-' . kk_sds_years() . ' years'));
    echo '<div class="card"><h1>' . h($p['name']) . '</h1><dl class="meta"><dt>メーカー</dt><dd>' . h($p['maker']) . '</dd><dt>用途</dt><dd>' . h($p['use']) . '</dd><dt>事業場</dt><dd>' . h($site['name'] ?? '') . '</dd><dt>保管場所</dt><dd>' . h($p['location']) . '</dd><dt>使用部署</dt><dd>' . h($p['dept']) . '</dd>'
       . '<dt>年間使用量</dt><dd>' . ($p['annual_qty'] !== null ? h(kk_q($p['annual_qty'])) . ' ' . h($p['qty_unit']) : '') . '</dd>'
       . '<dt>SDS</dt><dd>' . ($sdsfile ? '<a href="' . h(kk_u('sds', array('id' => $id))) . '" target="_blank">' . h($p['sds_name']) . '</a>' : '<span class="warn">PDF なし</span>') . '</dd>'
       . '<dt>SDS の日付</dt><dd>作成 ' . h($p['sds_issued'] ?: '—') . '・改訂 ' . h($p['sds_revised'] ?: '—') . '・受け取った日 ' . h($p['sds_received'] ?: '—') . ($old ? ' <span class="lv over">' . kk_sds_years() . '年以上前</span>' : '') . '</dd>'
       . ($p['note'] ? '<dt>メモ</dt><dd style="white-space:pre-wrap">' . h($p['note']) . '</dd>' : '') . '</dl>';
    echo '<p class="noprint" style="margin-top:10px;display:flex;gap:8px;flex-wrap:wrap"><a class="btn gray sm" href="' . h(kk_u('product_edit', array('id' => $id))) . '">製品と成分を直す</a><a class="btn ghost sm" href="' . h(kk_u('ra_edit', array('product' => $id))) . '">この製品のリスクアセスメントを記録する</a></p></div>';
    echo '<div class="card"><h2>成分と法令の一覧との照合（' . count($cs) . '件）</h2>' . ($cs ? kk_comp_table($cs) : '<p class="mut">成分がありません。</p>') . '</div>';
    echo '<div class="card"><h2>リスクアセスメントの記録（' . count($ras) . '件）</h2>';
    if ($ras) { echo '<ul>'; foreach ($ras as $r) echo '<li><a href="' . h(kk_u('ra_view', array('id' => $r['id']))) . '">' . h($r['done_on'] . '　' . $r['title']) . '</a>' . ($r['next_review'] ? '<span class="mut">（次回の見直し ' . h($r['next_review']) . '）</span>' : '') . '</li>'; echo '</ul>'; }
    else echo '<p class="mut">まだありません。</p>';
    echo '</div>';
    kk_foot();
}
function kk_sds_save(int $pid, ?array $f): string
{
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return '';
    if ($f['error'] !== UPLOAD_ERR_OK || $f['size'] > KK_MAX_MB * 1048576) return 'SDS の PDF が大きすぎるか、送れませんでした（' . KK_MAX_MB . 'MB まで）。';
    if ((string)file_get_contents($f['tmp_name'], false, null, 0, 5) !== '%PDF-') return 'SDS は PDF のファイルを選んでください。';
    $d = kk_dir() . '/sds'; if (!is_dir($d)) mkdir($d, 0700, true);
    if (!move_uploaded_file($f['tmp_name'], $d . '/' . $pid . '.pdf') && !copy($f['tmp_name'], $d . '/' . $pid . '.pdf')) return 'SDS を保存できませんでした。';
    kk_db()->prepare('UPDATE products SET sds_name = ? WHERE id = ?')->execute(array(mb_substr(basename((string)$f['name']), 0, 200), $pid));
    return '';
}
function kk_comps_from_post(): array
{
    $out = array(); $n = (array)($_POST['c_name'] ?? array());
    foreach ($n as $i => $name) {
        $name = trim((string)$name); $cas = trim((string)($_POST['c_cas'][$i] ?? '')); $ptxt = trim((string)($_POST['c_pct'][$i] ?? '')); $raw = trim((string)($_POST['c_key'][$i] ?? ''));
        if ($name === '' && $cas === '' && $ptxt === '') continue;
        $out[] = array('name' => mb_substr($name, 0, 160), 'cas' => kk_cas($cas) ?: mb_substr($cas, 0, 20), 'pct_text' => mb_substr($ptxt, 0, 40), 'list_key' => kk_parse_key($raw), 'raw_key' => $raw);
    }
    return $out;
}
function kk_page_product_edit(int $id): void
{
    $p = $id ? kk_product($id) : null; if ($id && !$p) { kk_404(); return; }
    $err = ''; $msg = ''; $draft = null; $sds_text = '';
    $keys = array('name', 'maker', 'use', 'location', 'dept', 'qty_unit', 'sds_issued', 'sds_revised', 'sds_received', 'note');
    $v = $p ?: array_fill_keys($keys, '') + array('site_id' => null, 'annual_qty' => null, 'sds_name' => null);
    $comps = $id ? kk_comps($id) : array();
    if (kk_post()) {
        $act = (string)($_POST['act'] ?? 'save'); $sds_text = (string)($_POST['sds_text'] ?? '');
        foreach ($keys as $k) $v[$k] = trim((string)($_POST[$k] ?? ''));
        foreach (array('sds_issued', 'sds_revised', 'sds_received') as $k) if ($v[$k] !== '') $v[$k] = kk_date($v[$k]) ?: $v[$k];
        $v['site_id'] = (int)($_POST['site_id'] ?? 0) ?: null; $v['annual_qty'] = kk_num((string)($_POST['annual_qty'] ?? ''));
        $comps = kk_comps_from_post();
        if (!kk_csrf_ok()) $err = '画面を開き直してから、もう一度やってください。';
        elseif (in_array($act, array('rules', 'ai', 'csv'), true)) {
            try {
                if ($act === 'csv') { $draft = array('comps' => kk_comp_csv((string)($_POST['csv_text'] ?? '')), 'notes' => array(), 'name' => '', 'maker' => '', 'issued' => '', 'revised' => ''); if (!$draft['comps']) throw new RuntimeException('CSV から成分を読めませんでした。'); }
                else {
                    if (trim($sds_text) === '') throw new RuntimeException('SDS の本文を貼ってください。');
                    if ($act === 'ai') {
                        $hits = array_values(array_filter($_SESSION['kk_ai'] ?? array(), fn($t) => $t > time() - 3600));
                        if (KK_DEMO && count($hits) >= 5) throw new RuntimeException('デモでは、AI の下書きは1時間に5回までです。');
                        $hits[] = time(); $_SESSION['kk_ai'] = $hits;
                        $draft = kk_ai_sds($sds_text);
                    } else $draft = kk_sds_rules($sds_text);
                }
                foreach (array('name' => 'name', 'maker' => 'maker', 'sds_issued' => 'issued', 'sds_revised' => 'revised') as $k => $dk) if ($v[$k] === '' && ($draft[$dk] ?? '') !== '') $v[$k] = $draft[$dk];
                $comps = $draft['comps'];
                $msg = array('rules' => 'SDS の文', 'ai' => 'AI', 'csv' => 'CSV')[$act] . 'から下書きを入れました。SDS と照らして確かめてから「保存」を押してください（押すまで保存されません）。';
            } catch (Throwable $e) { $err = $e->getMessage(); }
        } else {
            if (!empty($_POST['delete']) && $p) { kk_db()->prepare('DELETE FROM products WHERE id = ?')->execute(array($id)); @unlink(kk_dir() . '/sds/' . $id . '.pdf'); header('Location: ' . kk_u('products')); return; }
            if ($v['name'] === '') $err = '製品名を入れてください。';
            foreach (array('sds_issued' => 'SDS の作成日', 'sds_revised' => 'SDS の改訂日', 'sds_received' => 'SDS を受け取った日') as $k => $t) if (!$err && $v[$k] !== '' && kk_date($v[$k]) === '') $err = $t . 'は 2026-04-01 のように入れてください。';
            if (!$err && trim((string)($_POST['annual_qty'] ?? '')) !== '' && ($v['annual_qty'] === null || $v['annual_qty'] < 0)) $err = '年間使用量は 0 以上の数で入れてください。';
            foreach ($comps as $c) {
                if ($err) break;
                if ($c['name'] === '') $err = '成分の物質名を入れてください（CAS か含有率だけの行があります）。';
                elseif ($c['raw_key'] !== '' && ($c['list_key'] === '' || !kk_item_by_key($c['list_key']))) $err = '「' . $c['name'] . '」の一覧の番号（' . $c['raw_key'] . '）は一覧にありません。則別表第2は番号だけ（例 1128・2の2）、令別表第9は「令9-24」と入れます。';
            }
            if (!$err) {
                $db = kk_db(); $db->beginTransaction();
                $a = array($v['site_id'], mb_substr($v['name'], 0, 160), mb_substr($v['maker'], 0, 160), mb_substr($v['use'], 0, 200), mb_substr($v['location'], 0, 200), mb_substr($v['dept'], 0, 200), $v['annual_qty'], mb_substr($v['qty_unit'], 0, 20), $v['sds_issued'], $v['sds_revised'], $v['sds_received'], $v['note'], kk_now());
                if ($p) $db->prepare('UPDATE products SET site_id=?, name=?, maker=?, use=?, location=?, dept=?, annual_qty=?, qty_unit=?, sds_issued=?, sds_revised=?, sds_received=?, note=?, updated_at=? WHERE id=?')->execute(array_merge($a, array($id)));
                else { $db->prepare('INSERT INTO products (site_id, name, maker, use, location, dept, annual_qty, qty_unit, sds_issued, sds_revised, sds_received, note, updated_at, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute(array_merge($a, array(kk_now()))); $id = (int)$db->lastInsertId(); }
                $db->prepare('DELETE FROM components WHERE product_id = ?')->execute(array($id));
                $ins = $db->prepare('INSERT INTO components (product_id, name, cas, pct_text, pct_min, pct_max, list_key, sort) VALUES (?,?,?,?,?,?,?,?)');
                foreach (array_values($comps) as $i => $c) { [$mn, $mx] = kk_pct_range((string)$c['pct_text']); $ins->execute(array($id, $c['name'], $c['cas'], $c['pct_text'], $mn, $mx, $c['list_key'], $i)); }
                $db->commit();
                $e2 = kk_sds_save($id, $_FILES['sds'] ?? null);
                if (!empty($_POST['sds_del']) && $p) { @unlink(kk_dir() . '/sds/' . $id . '.pdf'); $db->prepare('UPDATE products SET sds_name = NULL WHERE id = ?')->execute(array($id)); }
                header('Location: ' . kk_u('product', array('id' => $id) + ($e2 !== '' ? array('e' => $e2) : array()))); return;
            }
        }
    }
    kk_head(($id ? '製品を直す' : '製品を足す') . '｜Kurage 化学物質管理台帳'); kk_top('products');
    echo '<div class="card" style="max-width:1000px"><h1>' . ($id ? '製品と成分を直す' : '製品を足す') . '</h1>' . kk_msgs($msg, $err);
    if ($draft && ($draft['notes'] || !empty($draft['evidence']))) echo '<div class="note">' . (!empty($draft['evidence']) ? '根拠にした文：' . h(implode('　／　', $draft['evidence'])) . '<br>' : '') . h(implode('。', $draft['notes'])) . ($draft['notes'] ? '。' : '') . '</div>';
    echo '<form method="post" enctype="multipart/form-data">' . kk_csrf();
    echo '<details class="box noprint"' . ($draft || $sds_text !== '' || !$id ? ' open' : '') . '><summary><b>SDS の本文を貼って下書きを作る</b></summary>'
       . '<p class="mut" style="margin-top:6px">SDS（安全データシート）の文字を全部コピーして貼り、ボタンを押すと、製品名・会社名・作成日／改訂日と、「組成及び成分情報」の物質名・CAS 番号・含有率を読み取って下の欄に入れます。入れた値は下書きです。SDS と照らして確かめてから保存してください。</p>'
       . '<textarea name="sds_text" style="min-height:120px" placeholder="例：製品名：洗浄剤A　作成日：2024年4月1日　3. 組成及び成分情報　トルエン　108-88-3　30%">' . h($sds_text) . '</textarea>'
       . '<p style="margin-top:8px;display:flex;gap:8px;flex-wrap:wrap"><button class="btn ghost sm" name="act" value="rules" formnovalidate>SDS の文から読み取る（AI なし）</button>' . (KK_AI_URL !== '' ? '<button class="btn ghost sm" name="act" value="ai" formnovalidate onclick="this.textContent=\'AI が読んでいます…（30秒ほど）\'">AI に下書きさせる</button>' : '') . '</p>'
       . '<p class="mut" style="margin-top:6px">CSV で入れるとき（1行に1成分：物質名, CAS, 含有率, 一覧の番号〔任意〕）</p><textarea name="csv_text" style="min-height:60px" placeholder="トルエン,108-88-3,30%,"></textarea><p style="margin-top:6px"><button class="btn ghost sm" name="act" value="csv" formnovalidate>CSV から入れる</button></p></details>';
    echo '<div class="grid2"><div><label class="f">製品名</label><input type="text" name="name" value="' . h($v['name']) . '" required placeholder="例：脱脂洗浄剤 A"></div><div><label class="f">メーカー</label><input type="text" name="maker" value="' . h($v['maker']) . '"></div></div>';
    echo '<div class="grid2"><div><label class="f">用途</label><input type="text" name="use" value="' . h($v['use']) . '" placeholder="例：部品の脱脂"></div><div><label class="f">事業場</label>' . kk_site_sel('site_id', $v['site_id']) . '</div></div>';
    echo '<div class="grid2"><div><label class="f">保管場所</label><input type="text" name="location" value="' . h($v['location']) . '" placeholder="例：第1倉庫 危険物庫"></div><div><label class="f">使用部署</label><input type="text" name="dept" value="' . h($v['dept']) . '" placeholder="例：製造部 洗浄工程"></div></div>';
    echo '<div class="grid2"><div><label class="f">年間使用量</label><div style="display:flex;gap:6px"><input type="text" inputmode="decimal" name="annual_qty" value="' . h($v['annual_qty'] !== null ? kk_q($v['annual_qty']) : '') . '" style="flex:2"><input type="text" name="qty_unit" value="' . h($v['qty_unit'] ?: 'kg') . '" style="flex:1" placeholder="kg・L・缶"></div></div><div></div></div>';
    echo '<h3>SDS</h3><div class="grid2"><div><label class="f">SDS（PDF・' . KK_MAX_MB . 'MB まで）</label><input type="file" name="sds" accept="application/pdf,.pdf">' . ($id && $v['sds_name'] ? '<p class="mut">いまの SDS：' . h($v['sds_name']) . '　<label><input type="checkbox" name="sds_del" value="1"> 外す</label></p>' : '') . '</div>'
       . '<div class="grid3"><div><label class="f">作成日</label><input type="text" name="sds_issued" value="' . h($v['sds_issued']) . '" placeholder="2024-04-01"></div><div><label class="f">改訂日</label><input type="text" name="sds_revised" value="' . h($v['sds_revised']) . '" placeholder="—"></div><div><label class="f">受け取った日</label><input type="text" name="sds_received" value="' . h($v['sds_received']) . '" placeholder="' . h(kk_today()) . '"></div></div></div>';
    echo '<h3>成分</h3><p class="mut">SDS の「組成及び成分情報」のとおりに入れます。含有率は範囲（10〜20%）や「1%未満」も書いてあるとおりに。「一覧の番号」は、CAS や名称では一致しないが一覧の物と確かめたときだけ入れます（則別表第2は番号だけ〔例 1128・2の2〕、令別表第9は「令9-24」、令別表第3は「令3-1」）。</p>';
    echo '<div class="scroll-x"><table class="inp" id="ct"><tr><th>物質名</th><th>CAS</th><th>含有率</th><th>一覧の番号（任意）</th></tr>';
    $rows = array_values($comps);
    for ($i = 0; $i < max(count($rows) + 3, 5); $i++) {
        $c = $rows[$i] ?? array('name' => '', 'cas' => '', 'pct_text' => '', 'list_key' => '');
        $kv = (string)($c['raw_key'] ?? kk_key_short((string)$c['list_key']));
        echo '<tr><td><input type="text" name="c_name[]" value="' . h($c['name']) . '" style="min-width:13em"></td><td><input type="text" name="c_cas[]" value="' . h($c['cas']) . '" style="width:8.5em"></td><td><input type="text" name="c_pct[]" value="' . h($c['pct_text']) . '" style="width:8em"></td><td><input type="text" name="c_key[]" value="' . h($kv) . '" style="width:7em" placeholder="1128"></td></tr>';
    }
    echo '</table></div><p class="noprint" style="margin-top:6px"><button type="button" class="btn gray sm" onclick="var t=document.getElementById(\'ct\'),r=t.rows[t.rows.length-1].cloneNode(true);r.querySelectorAll(\'input\').forEach(function(x){x.value=\'\'});t.tBodies[0].appendChild(r)">＋ 行を足す</button></p>';
    if ($comps) echo '<h3>照合の結果（保存前の下書き）</h3>' . kk_comp_table(array_map(fn($c) => $c + array('list_key' => ''), $comps));
    echo '<label class="f">メモ</label><textarea name="note" style="min-height:60px">' . h($v['note']) . '</textarea>';
    echo '<p style="margin-top:14px;display:flex;gap:8px;flex-wrap:wrap"><button class="btn" name="act" value="save">保存</button><a class="btn gray" href="' . h($id ? kk_u('product', array('id' => $id)) : kk_u('products')) . '">戻る</a>';
    if ($id) echo '<span style="flex:1"></span><button class="btn gray sm" name="delete" value="1" formnovalidate onclick="return confirm(\'この製品と成分・SDS を消します（リスクアセスメントの記録は残り、対象の製品から外れます）。よろしいですか？\')">製品を消す</button>';
    echo '</p></form></div>';
    kk_foot();
}
/** キーを人が入れる書き方に戻す（S2-1128 → 1128、R9-24 → 令9-24）。 */
function kk_key_short(string $k): string
{
    if ($k === '') return '';
    if (str_starts_with($k, 'S2-')) return substr($k, 3);
    if (preg_match('/^R(9|3)-(.+)$/', $k, $m)) return '令' . $m[1] . '-' . $m[2];
    return $k;
}
function kk_page_sds(): void
{
    $p = kk_product((int)($_GET['id'] ?? 0)); $f = $p ? kk_dir() . '/sds/' . (int)$p['id'] . '.pdf' : '';
    if (!$p || !is_file($f)) { http_response_code(404); return; }
    header('Content-Type: application/pdf'); header('X-Content-Type-Options: nosniff'); header("Content-Disposition: inline; filename*=UTF-8''" . rawurlencode((string)$p['sds_name'])); header('Cache-Control: private, no-store');
    readfile($f);
}

/* ----- 照合の結果（成分ごと） ----- */
function kk_page_check(): void
{
    $only = (string)($_GET['only'] ?? 'listed');
    $rows = kk_all('SELECT c.*, p.name pname, p.id pid FROM components c JOIN products p ON p.id = c.product_id ORDER BY p.name, c.sort');
    kk_head('照合の結果｜Kurage 化学物質管理台帳'); kk_top('check');
    $main = kk_list_main();
    echo '<div class="card"><div class="bar"><h1 style="margin:0">照合の結果（成分ごと）</h1><span style="flex:1"></span><a class="btn gray sm" href="' . h(kk_u('csv', array('t' => 'check'))) . '">照合の CSV</a><button class="btn gray sm noprint" onclick="print()">印刷</button></div>';
    echo '<p class="mut" style="margin-top:6px">成分の CAS 番号・名称が、法令の一覧に載っているかだけを見ています。一覧：' . h($main['name'] ?? '') . '（' . h($main ? kk_list_ver($main) : '') . '）。'
       . ($main && !kk_list_has_cas($main) ? '<b>CAS 番号はまだ取り込んでいないので、名称だけで照合しています。</b>' : '') . '</p>';
    echo '<form method="get" class="bar noprint"><input type="hidden" name="p" value="check"><select name="only" onchange="this.form.submit()">';
    foreach (array('listed' => '一覧に載っている・これから入る成分', 'none' => '一致しない成分', 'all' => 'すべての成分') as $k => $t) echo '<option value="' . $k . '"' . ($only === $k ? ' selected' : '') . '>' . h($t) . '</option>';
    echo '</select><noscript><button class="btn gray sm">表示</button></noscript></form>';
    echo '<div class="scroll-x" style="margin-top:8px"><table><tr><th>製品</th><th>成分</th><th>CAS</th><th>含有率</th><th>照合</th></tr>'; $n = 0;
    foreach ($rows as $c) {
        $l = kk_listed($c);
        if (($only === 'listed' && $l === '') || ($only === 'none' && $l !== '')) continue;
        $n++;
        echo '<tr class="blk"><td><a href="' . h(kk_u('product', array('id' => $c['pid']))) . '">' . h($c['pname']) . '</a></td><td><b>' . h($c['name']) . '</b></td><td>' . h($c['cas']) . '</td><td>' . h($c['pct_text']) . '</td><td>' . kk_match_html(kk_match($c)) . '</td></tr>';
    }
    echo '</table></div>' . (!$n ? '<p class="mut">ありません。</p>' : '<p class="mut">' . $n . ' 件</p>') . '</div>';
    kk_foot();
}

/* ----- リスクアセスメントの記録 ----- */
function kk_ra(int $id): ?array { return kk_one('SELECT r.*, s.name sname FROM ra r LEFT JOIN sites s ON s.id = r.site_id WHERE r.id = ?', array($id)); }
function kk_ra_products(int $id): array { return kk_all('SELECT p.* FROM products p JOIN ra_products a ON a.product_id = p.id WHERE a.ra_id = ? ORDER BY p.name', array($id)); }
function kk_ra_actions(int $id): array { return kk_all('SELECT * FROM ra_actions WHERE ra_id = ? ORDER BY sort, id', array($id)); }
/** 製品の成分のうち一覧に載っている物の名前（記録の「対象物の名称」の下書き）。 */
function kk_ra_substances_from(array $pids): string
{
    $out = array();
    foreach ($pids as $pid) foreach (kk_comps((int)$pid) as $c) foreach (kk_match($c) as $m) if ($m['item']) { $out[$c['name']] = $c['name'] . (kk_cas((string)$c['cas']) !== '' ? '（CAS ' . $c['cas'] . '）' : '') . '：' . kk_item_label($m['item'], false) . ($m['future'] ? '・' . kk_wareki($m['future']) . 'から' : ''); break; }
    return implode("\n", array_values($out));
}
function kk_page_ra_list(): void
{
    $site = (int)($_GET['site'] ?? 0); $q = trim((string)($_GET['q'] ?? ''));
    $w = array(); $a = array();
    if ($site) { $w[] = 'r.site_id = ?'; $a[] = $site; }
    if ($q !== '') { $w[] = '(r.title LIKE ? OR r.work LIKE ? OR r.substances LIKE ? OR r.done_by LIKE ? OR r.method LIKE ?)'; array_push($a, "%$q%", "%$q%", "%$q%", "%$q%", "%$q%"); }
    $rs = kk_all('SELECT r.*, s.name sname, (SELECT COUNT(*) FROM ra_actions x WHERE x.ra_id = r.id AND (x.done_on IS NULL OR x.done_on = \'\')) open FROM ra r LEFT JOIN sites s ON s.id = r.site_id' . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY r.done_on DESC, r.id DESC', $a);
    kk_head('リスクアセスメントの記録｜Kurage 化学物質管理台帳'); kk_top('ra');
    echo '<div class="card"><div class="bar"><h1 style="margin:0">リスクアセスメントの記録</h1><span style="flex:1"></span><a class="btn sm" href="' . h(kk_u('ra_edit')) . '">＋ 記録を作る</a><a class="btn gray sm" href="' . h(kk_u('csv', array('t' => 'ra'))) . '">記録の CSV</a></div>';
    echo '<p class="mut" style="margin-top:6px">いつ・だれが・何に（作業と製品）・どんな方法で行い、どんな措置を決めたかの記録です。リスクの見積もりや判定はこのシステムでは計算しません（方法と結果は化学物質管理者が書きます）。記録する事項：対象物の名称・業務の内容・結果・措置の内容（則第34条の2の8第1項）。</p>';
    echo '<form method="get" class="bar noprint"><input type="hidden" name="p" value="ra"><input type="search" name="q" value="' . h($q) . '" placeholder="作業・物質・実施者・方法で探す">' . str_replace('<option value="">（事業場を選ぶ）</option>', '<option value="">すべての事業場</option>', kk_site_sel('site', $site)) . '<button class="btn gray sm">探す</button></form>';
    echo '<div class="scroll-x" style="margin-top:8px"><table><tr><th>実施日</th><th>対象の作業</th><th>事業場</th><th>実施者</th><th>措置</th><th>次回の見直し</th></tr>';
    foreach ($rs as $r) {
        $nr = (string)$r['next_review']; $dn = $nr !== '' ? kk_days(kk_today(), $nr) : null;
        echo '<tr><td>' . h($r['done_on']) . '</td><td><a href="' . h(kk_u('ra_view', array('id' => $r['id']))) . '"><b>' . h($r['title']) . '</b></a></td><td>' . h($r['sname']) . '</td><td>' . h($r['done_by']) . '</td><td>' . ((int)$r['open'] ? '<span class="warn">済んでいない ' . (int)$r['open'] . '</span>' : '<span class="mut">—</span>') . '</td>'
           . '<td>' . h($nr) . ($dn !== null && $dn < 0 ? ' <span class="lv over">過ぎた</span>' : ($dn !== null && $dn <= kk_soon_days() ? ' <span class="lv near">あと' . $dn . '日</span>' : '')) . '</td></tr>';
    }
    echo '</table></div>' . (!$rs ? '<p class="mut">まだありません。「＋ 記録を作る」から入れてください。</p>' : '') . '</div>';
    kk_foot();
}
function kk_page_ra_edit(int $id): void
{
    $r = $id ? kk_ra($id) : null; if ($id && !$r) { kk_404(); return; }
    $err = ''; $keys = array('title', 'work', 'substances', 'trig', 'done_on', 'done_by', 'method', 'result', 'next_review', 'notice_method', 'notice_on', 'note');
    $v = $r ?: array_fill_keys($keys, '') + array('site_id' => null);
    $pids = $id ? array_map('intval', array_column(kk_ra_products($id), 'id')) : (($pp = (int)($_GET['product'] ?? 0)) && kk_product($pp) ? array($pp) : array());
    if (!$id && $pids && !$v['site_id']) $v['site_id'] = kk_product($pids[0])['site_id'];
    $acts = $id ? kk_ra_actions($id) : array();
    if (!$id && !kk_post()) { $v['done_on'] = kk_today(); if ($pids) $v['substances'] = kk_ra_substances_from($pids); }
    if (kk_post()) {
        foreach ($keys as $k) $v[$k] = trim((string)($_POST[$k] ?? ''));
        foreach (array('done_on', 'next_review', 'notice_on') as $k) if ($v[$k] !== '') $v[$k] = kk_date($v[$k]) ?: $v[$k];
        $v['site_id'] = (int)($_POST['site_id'] ?? 0) ?: null;
        $pids = array_values(array_filter(array_map('intval', (array)($_POST['products'] ?? array())), fn($x) => (bool)kk_product($x)));
        $acts = array(); foreach ((array)($_POST['a_what'] ?? array()) as $i => $w) { $w = trim((string)$w); $o = trim((string)($_POST['a_owner'][$i] ?? '')); $d = trim((string)($_POST['a_due'][$i] ?? '')); $dn = trim((string)($_POST['a_done'][$i] ?? ''));
            if ($w === '' && $o === '' && $d === '') continue; $acts[] = array('what' => mb_substr($w, 0, 500), 'owner' => mb_substr($o, 0, 100), 'due' => $d !== '' ? (kk_date($d) ?: $d) : '', 'done_on' => $dn !== '' ? (kk_date($dn) ?: $dn) : ''); }
        $act = (string)($_POST['act'] ?? 'save');
        if (!kk_csrf_ok()) $err = '画面を開き直してから、もう一度やってください。';
        elseif ($act === 'subst') { $v['substances'] = kk_ra_substances_from($pids); if ($v['substances'] === '') $err = '選んだ製品に、一覧に載っている成分がありません（製品の成分と照合を確かめてください）。'; }
        elseif (!empty($_POST['delete']) && $r) { kk_db()->prepare('DELETE FROM ra WHERE id = ?')->execute(array($id)); header('Location: ' . kk_u('ra')); return; }
        else {
            if ($v['title'] === '') $err = '対象の作業（業務）の名前を入れてください。';
            elseif ($v['done_on'] === '' || kk_date($v['done_on']) === '') $err = '実施日を 2026-04-01 のように入れてください。';
            elseif ($v['done_by'] === '') $err = '実施者を入れてください。';
            foreach (array('next_review' => '次回の見直し日', 'notice_on' => '周知した日') as $k => $t) if (!$err && $v[$k] !== '' && kk_date($v[$k]) === '') $err = $t . 'は 2026-04-01 のように入れてください。';
            foreach ($acts as $a) { if ($err) break; if ($a['what'] === '') $err = '措置の内容を入れてください（担当や期限だけの行があります）。'; elseif (($a['due'] !== '' && kk_date($a['due']) === '') || ($a['done_on'] !== '' && kk_date($a['done_on']) === '')) $err = '措置の期限・済んだ日は 2026-04-01 のように入れてください。'; }
            if (!$err && !array_key_exists($v['trig'], kk_ra_triggers())) $v['trig'] = '';
            if (!$err && !array_key_exists($v['notice_method'], kk_ra_notice_methods())) $v['notice_method'] = '';
            if (!$err) {
                if ($v['substances'] === '' && $pids) $v['substances'] = kk_ra_substances_from($pids);
                $db = kk_db(); $db->beginTransaction();
                $a = array($v['site_id'], mb_substr($v['title'], 0, 200), $v['work'], $v['substances'], $v['trig'], $v['done_on'], mb_substr($v['done_by'], 0, 200), mb_substr($v['method'], 0, 500), $v['result'], $v['next_review'], $v['notice_method'], $v['notice_on'], $v['note'], kk_now());
                if ($r) $db->prepare('UPDATE ra SET site_id=?, title=?, work=?, substances=?, trig=?, done_on=?, done_by=?, method=?, result=?, next_review=?, notice_method=?, notice_on=?, note=?, updated_at=? WHERE id=?')->execute(array_merge($a, array($id)));
                else { $db->prepare('INSERT INTO ra (site_id, title, work, substances, trig, done_on, done_by, method, result, next_review, notice_method, notice_on, note, updated_at, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute(array_merge($a, array(kk_now()))); $id = (int)$db->lastInsertId(); }
                $db->prepare('DELETE FROM ra_products WHERE ra_id = ?')->execute(array($id));
                foreach ($pids as $pid) $db->prepare('INSERT OR IGNORE INTO ra_products (ra_id, product_id) VALUES (?,?)')->execute(array($id, $pid));
                $db->prepare('DELETE FROM ra_actions WHERE ra_id = ?')->execute(array($id));
                foreach ($acts as $i => $x) $db->prepare('INSERT INTO ra_actions (ra_id, what, owner, due, done_on, sort) VALUES (?,?,?,?,?,?)')->execute(array($id, $x['what'], $x['owner'], $x['due'], $x['done_on'], $i));
                $db->commit();
                header('Location: ' . kk_u('ra_view', array('id' => $id))); return;
            }
        }
    }
    $methods = array_column(kk_all("SELECT DISTINCT method FROM ra WHERE method <> '' ORDER BY method LIMIT 30"), 'method');
    kk_head(($id ? '記録を直す' : '記録を作る') . '｜Kurage 化学物質管理台帳'); kk_top('ra');
    echo '<div class="card" style="max-width:1000px"><h1>リスクアセスメントの記録を' . ($id ? '直す' : '作る') . '</h1>' . ($err ? '<div class="err">' . h($err) . '</div>' : '');
    echo '<form method="post">' . kk_csrf();
    echo '<div class="grid2"><div><label class="f">対象の作業（業務）</label><input type="text" name="title" value="' . h($v['title']) . '" required placeholder="例：洗浄槽での部品の脱脂"></div><div><label class="f">事業場</label>' . kk_site_sel('site_id', $v['site_id']) . '</div></div>';
    echo '<label class="f">業務の内容</label><textarea name="work" style="min-height:70px" placeholder="例：1日2時間、洗浄槽（開放）にかごを出し入れする。作業者2名。">' . h($v['work']) . '</textarea>';
    echo '<label class="f">対象の製品</label><div style="max-height:220px;overflow:auto;border:2px solid var(--line);border-radius:11px;padding:6px 10px;background:#fff">';
    foreach (kk_all('SELECT p.*, s.name sname FROM products p LEFT JOIN sites s ON s.id = p.site_id ORDER BY p.name') as $p) {
        $lt = ''; foreach (kk_comps((int)$p['id']) as $c) { $l = kk_listed($c); if ($l === 'now') { $lt = 'now'; break; } if ($l === 'future') $lt = 'future'; }
        echo '<label class="c" style="display:flex"><input type="checkbox" name="products[]" value="' . (int)$p['id'] . '"' . (in_array((int)$p['id'], $pids, true) ? ' checked' : '') . '> ' . h($p['name']) . ($p['sname'] ? '<span class="mut">（' . h($p['sname']) . '）</span>' : '') . ' ' . ($lt ? kk_tag($lt) : '') . '</label>';
    }
    echo '</div>';
    echo '<label class="f">リスクアセスメント対象物の名称</label><textarea name="substances" style="min-height:70px" placeholder="製品の成分のうち、一覧に載っている物">' . h($v['substances']) . '</textarea>'
       . '<p class="noprint" style="margin-top:4px"><button class="btn gray sm" name="act" value="subst" formnovalidate>選んだ製品の成分から入れる</button> <span class="mut">台帳が変わっても記録が残るように、保存したときの名前を写します。</span></p>';
    echo '<div class="grid3"><div><label class="f">実施日</label><input type="text" name="done_on" value="' . h($v['done_on']) . '" required placeholder="2026-04-01"></div><div><label class="f">実施者</label><input type="text" name="done_by" value="' . h($v['done_by']) . '" required placeholder="例：化学物質管理者 山田"></div><div><label class="f">次回の見直し日</label><input type="text" name="next_review" value="' . h($v['next_review']) . '" placeholder="2027-04-01"></div></div>';
    echo '<label class="f">きっかけ（実施の時期）</label><select name="trig"><option value="">（選ぶ）</option>'; foreach (kk_ra_triggers() as $k => $t) echo '<option value="' . h($k) . '"' . ((string)$v['trig'] === (string)$k ? ' selected' : '') . '>' . h($t) . '</option>'; echo '</select>';
    echo '<label class="f">方法（使った手法の名前などを書く）</label><input type="text" name="method" value="' . h($v['method']) . '" list="kk-methods" placeholder="使った手法・ツールの名前と版、測定の有無など">';
    if ($methods) { echo '<datalist id="kk-methods">'; foreach ($methods as $m) echo '<option value="' . h($m) . '">'; echo '</datalist>'; }
    echo '<p class="mut">このシステムはリスクの見積もり・判定を計算しません。方法と結果は化学物質管理者が書きます。</p>';
    echo '<label class="f">結果のメモ</label><textarea name="result" placeholder="見積もり・判定の結果（使った手法で出た結果をそのまま書く）">' . h($v['result']) . '</textarea>';
    echo '<h3>決めた措置</h3><div class="scroll-x"><table class="inp" id="at"><tr><th>措置の内容</th><th>担当</th><th>期限</th><th>済んだ日</th></tr>';
    for ($i = 0; $i < max(count($acts) + 2, 3); $i++) { $a = $acts[$i] ?? array('what' => '', 'owner' => '', 'due' => '', 'done_on' => '');
        echo '<tr><td><input type="text" name="a_what[]" value="' . h($a['what']) . '" style="min-width:16em"></td><td><input type="text" name="a_owner[]" value="' . h($a['owner']) . '" style="width:8em"></td><td><input type="text" name="a_due[]" value="' . h($a['due']) . '" style="width:8em" placeholder="2026-06-30"></td><td><input type="text" name="a_done[]" value="' . h($a['done_on']) . '" style="width:8em"></td></tr>'; }
    echo '</table></div><p class="noprint" style="margin-top:6px"><button type="button" class="btn gray sm" onclick="var t=document.getElementById(\'at\'),r=t.rows[t.rows.length-1].cloneNode(true);r.querySelectorAll(\'input\').forEach(function(x){x.value=\'\'});t.tBodies[0].appendChild(r)">＋ 行を足す</button></p>';
    echo '<div class="grid2"><div><label class="f">周知の方法（則第34条の2の8第2項）</label><select name="notice_method"><option value="">（選ぶ）</option>'; foreach (kk_ra_notice_methods() as $k => $t) echo '<option value="' . h($k) . '"' . ((string)$v['notice_method'] === (string)$k ? ' selected' : '') . '>' . h($t) . '</option>'; echo '</select></div>'
       . '<div><label class="f">周知した日</label><input type="text" name="notice_on" value="' . h($v['notice_on']) . '" placeholder="2026-04-10"></div></div>';
    echo '<label class="f">メモ</label><textarea name="note" style="min-height:60px">' . h($v['note']) . '</textarea>';
    echo '<p style="margin-top:14px;display:flex;gap:8px;flex-wrap:wrap"><button class="btn" name="act" value="save">保存</button><a class="btn gray" href="' . h($id ? kk_u('ra_view', array('id' => $id)) : kk_u('ra')) . '">戻る</a>';
    if ($id) echo '<span style="flex:1"></span><button class="btn gray sm" name="delete" value="1" formnovalidate onclick="return confirm(\'この記録を消します。記録には保存の期間があります（則第34条の2の8）。本当に消しますか？\')">記録を消す</button>';
    echo '</p></form></div>';
    kk_foot();
}
/** 記録の保存の目安（則第34条の2の8第1項：次のリスクアセスメントまで。3年以内に次を行ったときは3年間）。 */
function kk_ra_keep(array $r): string
{
    if (!$r['done_on']) return '';
    $three = date('Y-m-d', strtotime($r['done_on'] . ' +3 years'));
    return '実施日から3年（' . $three . '）までは保存し、それより後に次のリスクアセスメントを行うときは、その日まで保存する（則第34条の2の8第1項・目安）';
}
function kk_ra_body(array $r, bool $print): string
{
    $ps = kk_ra_products((int)$r['id']); $acts = kk_ra_actions((int)$r['id']);
    $o = '<table class="form"><tr><th>事業場</th><td>' . h($r['sname']) . '</td></tr><tr><th>対象の作業（業務）</th><td><b>' . h($r['title']) . '</b></td></tr>'
       . '<tr><th>実施日・実施者</th><td>' . h($r['done_on']) . '　' . h($r['done_by']) . '</td></tr><tr><th>きっかけ</th><td>' . h(kk_ra_triggers()[$r['trig']] ?? '') . '</td></tr>'
       . '<tr><th>方法</th><td>' . h($r['method']) . '</td></tr>'
       . '<tr><th>対象の製品</th><td>' . ($ps ? implode('<br>', array_map(fn($p) => $print ? h($p['name']) . ($p['maker'] ? '（' . h($p['maker']) . '）' : '') : '<a href="' . h(kk_u('product', array('id' => $p['id']))) . '">' . h($p['name']) . '</a>', $ps)) : '') . '</td></tr>'
       . '<tr><th>' . h(kk_ra_record_items()[0]) . '</th><td style="white-space:pre-wrap">' . h($r['substances']) . '</td></tr>'
       . '<tr><th>' . h(kk_ra_record_items()[1]) . '</th><td style="white-space:pre-wrap">' . h($r['work']) . '</td></tr>'
       . '<tr><th>' . h(kk_ra_record_items()[2]) . '</th><td style="white-space:pre-wrap">' . h($r['result']) . '</td></tr>'
       . '<tr><th>' . h(kk_ra_record_items()[3]) . '</th><td>';
    if ($acts) { $o .= '<table style="width:100%"><tr><th>措置の内容</th><th>担当</th><th>期限</th><th>済んだ日</th></tr>'; foreach ($acts as $a) $o .= '<tr><td>' . h($a['what']) . '</td><td>' . h($a['owner']) . '</td><td>' . h($a['due']) . '</td><td>' . h($a['done_on']) . '</td></tr>'; $o .= '</table>'; }
    $o .= '</td></tr><tr><th>周知</th><td>' . h(kk_ra_notice_methods()[$r['notice_method']] ?? '') . ($r['notice_on'] ? '　' . h($r['notice_on']) : '') . '</td></tr>'
       . '<tr><th>次回の見直し日</th><td>' . h($r['next_review']) . '</td></tr>' . ($r['note'] ? '<tr><th>メモ</th><td style="white-space:pre-wrap">' . h($r['note']) . '</td></tr>' : '')
       . '<tr><th>保存の目安</th><td class="mut">' . h(kk_ra_keep($r)) . '</td></tr></table>';
    return $o;
}
function kk_page_ra_view(int $id): void
{
    $r = kk_ra($id); if (!$r) { kk_404(); return; }
    kk_head($r['title'] . '｜リスクアセスメントの記録'); kk_top('ra');
    echo '<p class="mut" style="margin:4px 0"><a href="' . h(kk_u('ra')) . '">← 記録の一覧</a></p><div class="card"><div class="bar"><h1 style="margin:0">リスクアセスメントの記録</h1><span style="flex:1"></span><a class="btn gray sm" href="' . h(kk_u('ra_edit', array('id' => $id))) . '">直す</a><a class="btn sm" href="' . h(kk_u('ra_print', array('id' => $id))) . '" target="_blank">印刷する</a></div>'
       . '<div class="scroll-x" style="margin-top:10px">' . kk_ra_body($r, false) . '</div><p class="mut" style="margin-top:8px">記録：' . h($r['created_at']) . '・最後に直した日時 ' . h($r['updated_at']) . '</p></div>';
    kk_foot();
}
function kk_page_ra_print(int $id): void
{
    $r = kk_ra($id); if (!$r) { kk_404(); return; }
    kk_head('リスクアセスメントの記録_' . $r['done_on'] . '_' . $r['title']);
    echo '<div class="wrap"><p class="noprint"><button class="btn" onclick="print()">印刷する</button> <a class="btn gray" href="' . h(kk_u('ra_view', array('id' => $id))) . '">戻る</a></p>';
    echo '<h1 style="text-align:center">リスクアセスメントの結果の記録</h1><p style="text-align:right">' . h(KK_ORG_NAME) . '</p>' . kk_ra_body($r, true);
    echo '<table class="form" style="margin-top:10px;width:auto;margin-left:auto"><tr><th style="width:9em">化学物質管理者 確認</th><td style="width:12em;height:3.2em"></td><th style="width:5em">日付</th><td style="width:9em"></td></tr></table>';
    echo '<p class="mut" style="margin-top:8px;font-size:9pt">この書式は、則第34条の2の8第1項の記録する事項（対象物の名称・業務の内容・結果・措置の内容）を載せた Kurage 化学物質管理台帳の書式です。リスクの見積もり・判定は化学物質管理者が行い、このシステムは計算していません。保存の期間は目安です。印刷 ' . h(kk_now()) . '</p></div></body></html>';
}

/* ----- 期限と一覧 ----- */
function kk_page_due(): void
{
    $dra = kk_due_ra(); $dac = kk_due_actions(); [$sold, $snone] = kk_due_sds(); $lp = kk_listed_products();
    kk_head('期限と一覧｜Kurage 化学物質管理台帳'); kk_top('due');
    echo '<div class="card"><div class="bar"><h1 style="margin:0">期限と一覧</h1><span style="flex:1"></span><button class="btn gray sm noprint" onclick="print()">印刷</button></div><p class="mut" style="margin-top:6px">' . h(KK_ORG_NAME) . '・' . h(kk_today()) . ' 現在。近いとみる日数 ' . kk_soon_days() . '日・SDS が古いとみる年数 ' . kk_sds_years() . '年（設定）。</p></div>';
    echo '<div class="card blk" id="ra"><div class="bar"><h2 style="margin:0">見直し日が近い・過ぎたリスクアセスメント（' . count($dra) . '）</h2><span style="flex:1"></span><a class="btn gray sm noprint" href="' . h(kk_u('csv', array('t' => 'due_ra'))) . '">CSV</a></div>';
    if ($dra) { echo '<div class="scroll-x"><table><tr><th>次回の見直し日</th><th>対象の作業</th><th>事業場</th><th>前回の実施日・実施者</th></tr>'; foreach ($dra as $r) echo '<tr><td>' . kk_due_badge((string)$r['next_review']) . '</td><td><a href="' . h(kk_u('ra_view', array('id' => $r['id']))) . '">' . h($r['title']) . '</a></td><td>' . h($r['sname']) . '</td><td>' . h($r['done_on'] . '　' . $r['done_by']) . '</td></tr>'; echo '</table></div>'; }
    else echo '<p class="mut">ありません。</p>';
    echo '</div><div class="card blk" id="act"><div class="bar"><h2 style="margin:0">期限が近い・過ぎた措置（' . count($dac) . '）</h2><span style="flex:1"></span><a class="btn gray sm noprint" href="' . h(kk_u('csv', array('t' => 'due_act'))) . '">CSV</a></div>';
    if ($dac) { echo '<div class="scroll-x"><table><tr><th>期限</th><th>措置の内容</th><th>担当</th><th>記録</th></tr>'; foreach ($dac as $a) echo '<tr><td>' . kk_due_badge((string)$a['due']) . '</td><td>' . h($a['what']) . '</td><td>' . h($a['owner']) . '</td><td><a href="' . h(kk_u('ra_view', array('id' => $a['rid']))) . '">' . h($a['title']) . '</a><br><span class="mut">' . h($a['sname']) . '</span></td></tr>'; echo '</table></div>'; }
    else echo '<p class="mut">ありません。</p>';
    echo '</div><div class="card blk" id="sds"><div class="bar"><h2 style="margin:0">SDS が古い製品（' . count($sold) . '）</h2><span style="flex:1"></span><a class="btn gray sm noprint" href="' . h(kk_u('csv', array('t' => 'due_sds'))) . '">CSV</a></div>'
       . '<p class="mut">改訂日（無ければ作成日）から ' . kk_sds_years() . ' 年以上たった SDS。メーカーに最新版を確かめるきっかけにします（SDS を渡す側の見直しは5年以内ごと：則第34条の2の5第2項）。</p>';
    if ($sold) { echo '<div class="scroll-x"><table><tr><th>製品</th><th>メーカー</th><th>SDS の日付</th><th class="n">たった年数</th><th>受け取った日</th></tr>'; foreach ($sold as $p) echo '<tr><td><a href="' . h(kk_u('product', array('id' => $p['id']))) . '">' . h($p['name']) . '</a></td><td>' . h($p['maker']) . '</td><td>' . ($p['sds_revised'] ? '改訂 ' : '作成 ') . h($p['base']) . '</td><td class="n">' . h(kk_q($p['years'], 1)) . '年</td><td>' . h($p['sds_received']) . '</td></tr>'; echo '</table></div>'; }
    else echo '<p class="mut">ありません。</p>';
    if ($snone) { echo '<h3>SDS の日付か PDF が無い製品（' . count($snone) . '）</h3><ul>'; foreach ($snone as $p) echo '<li><a href="' . h(kk_u('product', array('id' => $p['id']))) . '">' . h($p['name']) . '</a> <span class="mut">' . h($p['why']) . '</span></li>'; echo '</ul>'; }
    echo '</div><div class="card blk" id="listed"><div class="bar"><h2 style="margin:0">一覧に載っている成分を含む製品（' . count($lp) . '）</h2><span style="flex:1"></span><a class="btn gray sm noprint" href="' . h(kk_u('csv', array('t' => 'due_listed'))) . '">CSV</a></div>';
    if ($lp) {
        echo '<div class="scroll-x"><table><tr><th>製品</th><th>一覧に載っている成分</th><th>いちばん新しいリスクアセスメント</th></tr>';
        foreach ($lp as $x) {
            $p = $x['p']; $hs = array(); foreach ($x['hits'] as $hh) $hs[] = h($hh['comp']['name']) . ' ' . h($hh['comp']['pct_text']) . '<br><span class="mut">' . h(kk_item_label($hh['m']['item'], false)) . ($hh['m']['future'] ? '・' . h(kk_wareki($hh['m']['future'])) . 'から' : '') . '</span>';
            echo '<tr><td><a href="' . h(kk_u('product', array('id' => $p['id']))) . '"><b>' . h($p['name']) . '</b></a>' . ($p['sname'] ? '<br><span class="mut">' . h($p['sname']) . '・' . h($p['dept']) . '</span>' : '') . '</td><td>' . implode('<br>', $hs) . '</td>'
               . '<td>' . ($x['ra'] ? '<a href="' . h(kk_u('ra_view', array('id' => $x['ra']['id']))) . '">' . h($x['ra']['done_on']) . '</a>' . ($x['ra']['next_review'] ? '<br><span class="mut">次回 ' . h($x['ra']['next_review']) . '</span>' : '') : '<span class="warn">記録が無い</span><br><a class="noprint" href="' . h(kk_u('ra_edit', array('product' => $p['id']))) . '">記録を作る</a>') . '</td></tr>';
        }
        echo '</table></div>';
    } else echo '<p class="mut">ありません。</p>';
    echo '</div>';
    kk_foot();
}

/* ----- 選任の記録 ----- */
function kk_page_people(): void
{
    kk_head('選任の記録｜Kurage 化学物質管理台帳'); kk_top('people');
    $rules = kk_role_rules();
    echo '<div class="card"><div class="bar"><h1 style="margin:0">化学物質管理者・保護具着用管理責任者の選任の記録</h1><span style="flex:1"></span><a class="btn sm" href="' . h(kk_u('person')) . '">＋ 選任を記録する</a><a class="btn gray sm" href="' . h(kk_u('csv', array('t' => 'people'))) . '">CSV</a><button class="btn gray sm noprint" onclick="print()">印刷</button></div>';
    foreach (kk_sites() as $s) {
        echo '<h3>' . h($s['name']) . ((int)$s['makes'] ? ' <span class="tag in">リスクアセスメント対象物を製造</span>' : '') . '</h3><div class="scroll-x"><table><tr><th>役割</th><th>氏名</th><th>選任日</th><th>周知</th><th>講習の修了など</th><th>状態</th></tr>';
        $ps = kk_all('SELECT * FROM people WHERE site_id = ? ORDER BY role, (ended_on IS NULL OR ended_on = \'\') DESC, appointed_on DESC', array((int)$s['id']));
        foreach ($ps as $p) {
            $cur = !$p['ended_on'] || $p['ended_on'] > kk_today(); $lag = $p['cause_on'] && $p['appointed_on'] ? kk_days((string)$p['cause_on'], (string)$p['appointed_on']) : null;
            echo '<tr><td>' . h(kk_roles()[$p['role']] ?? $p['role']) . '</td><td><a href="' . h(kk_u('person', array('id' => $p['id']))) . '"><b>' . h($p['name']) . '</b></a></td><td>' . h($p['appointed_on']) . ($lag !== null ? '<br><span class="' . ($lag > $rules[$p['role']]['days'] ? 'warn' : 'mut') . '">事由の日から ' . $lag . '日</span>' : '') . '</td>'
               . '<td>' . h($p['noticed_on']) . ($p['notice_how'] ? '<br><span class="mut">' . h($p['notice_how']) . '</span>' : '') . '</td><td>' . h($p['qual']) . '</td><td>' . ($cur ? '<span class="tag ok">いま</span>' : '<span class="mut">' . h($p['ended_on']) . ' まで</span>') . '</td></tr>';
        }
        if (!$ps) echo '<tr><td colspan="6" class="mut">記録がありません</td></tr>';
        echo '</table></div>';
    }
    if (!kk_sites()) echo '<p>先にホームの「＋ 事業場」で事業場を登録してください。</p>';
    echo '</div><div class="card blk"><h2>選任の決まり（条文で確かめたこと）</h2><div class="scroll-x"><table><tr><th>役割</th><th>選任する場合</th><th>期限</th><th>周知</th><th>選ぶ人</th></tr>';
    foreach ($rules as $k => $r) echo '<tr><td><b>' . h(kk_roles()[$k]) . '</b><br><span class="mut">' . h($r['basis']) . '</span></td><td>' . h($r['who']) . '</td><td>' . h($r['days_basis']) . '</td><td>' . h($r['notice']) . '</td><td>' . h($r['qual']) . '</td></tr>';
    echo '</table></div></div>';
    echo '<div class="card blk" id="keep"><h2>記録の保存期間の目安</h2><p class="mut">労働安全衛生規則の条文で確かめた年数だけを載せています。目安です。最終判断は化学物質管理者が行い、条文（<a href="' . h(KK_EGOV_SOKU_URL) . '" target="_blank" rel="noopener">e-Gov 法令検索</a>）で確かめてください。</p><div class="scroll-x"><table><tr><th>記録</th><th>保存の期間</th><th>根拠</th><th>この台帳</th></tr>';
    foreach (kk_retention() as $x) echo '<tr><td>' . h($x['what']) . '</td><td>' . h($x['term']) . '</td><td>' . h($x['basis']) . '</td><td>' . ($x['here'] ? '記録する' : '<span class="mut">扱わない</span>') . '</td></tr>';
    echo '</table></div></div>';
    kk_foot();
}
function kk_page_person(int $id): void
{
    $p = $id ? kk_one('SELECT * FROM people WHERE id = ?', array($id)) : null; if ($id && !$p) { kk_404(); return; }
    $err = ''; $keys = array('role', 'name', 'appointed_on', 'cause_on', 'noticed_on', 'notice_how', 'qual', 'ended_on', 'note');
    $v = $p ?: array_fill_keys($keys, '') + array('site_id' => null, 'role' => 'kanri');
    if (kk_post()) {
        foreach ($keys as $k) $v[$k] = trim((string)($_POST[$k] ?? ''));
        foreach (array('appointed_on', 'cause_on', 'noticed_on', 'ended_on') as $k) if ($v[$k] !== '') $v[$k] = kk_date($v[$k]) ?: $v[$k];
        $v['site_id'] = (int)($_POST['site_id'] ?? 0) ?: null;
        if (!kk_csrf_ok()) $err = '画面を開き直してから、もう一度保存してください。';
        elseif (!empty($_POST['delete']) && $p) { kk_db()->prepare('DELETE FROM people WHERE id = ?')->execute(array($id)); header('Location: ' . kk_u('people')); return; }
        elseif (!$v['site_id'] || !kk_site((int)$v['site_id'])) $err = '事業場を選んでください。';
        elseif (!isset(kk_roles()[$v['role']])) $err = '役割を選んでください。';
        elseif ($v['name'] === '') $err = '氏名を入れてください。';
        elseif ($v['appointed_on'] === '' || kk_date($v['appointed_on']) === '') $err = '選任日を 2026-04-01 のように入れてください。';
        foreach (array('cause_on' => '選任すべき事由が発生した日', 'noticed_on' => '周知した日', 'ended_on' => '終わった日') as $k => $t) if (!$err && $v[$k] !== '' && kk_date($v[$k]) === '') $err = $t . 'は 2026-04-01 のように入れてください。';
        if (!$err) {
            $a = array($v['site_id'], $v['role'], mb_substr($v['name'], 0, 100), $v['appointed_on'], $v['cause_on'], $v['noticed_on'], mb_substr($v['notice_how'], 0, 200), mb_substr($v['qual'], 0, 300), $v['ended_on'], $v['note']);
            if ($p) kk_db()->prepare('UPDATE people SET site_id=?, role=?, name=?, appointed_on=?, cause_on=?, noticed_on=?, notice_how=?, qual=?, ended_on=?, note=? WHERE id=?')->execute(array_merge($a, array($id)));
            else kk_db()->prepare('INSERT INTO people (site_id, role, name, appointed_on, cause_on, noticed_on, notice_how, qual, ended_on, note, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')->execute(array_merge($a, array(kk_now())));
            header('Location: ' . kk_u('people')); return;
        }
    }
    kk_head(($id ? '選任の記録を直す' : '選任を記録する') . '｜Kurage 化学物質管理台帳'); kk_top('people');
    echo '<div class="card" style="max-width:820px"><h1>' . ($id ? '選任の記録を直す' : '選任を記録する') . '</h1>' . ($err ? '<div class="err">' . h($err) . '</div>' : '') . '<form method="post">' . kk_csrf();
    echo '<div class="grid2"><div><label class="f">事業場</label>' . kk_site_sel('site_id', $v['site_id']) . '</div><div><label class="f">役割</label><select name="role">'; foreach (kk_roles() as $k => $t) echo '<option value="' . h($k) . '"' . ($v['role'] === $k ? ' selected' : '') . '>' . h($t) . '</option>'; echo '</select></div></div>';
    echo '<div class="grid2"><div><label class="f">氏名</label><input type="text" name="name" value="' . h($v['name']) . '" required></div><div><label class="f">選任日</label><input type="text" name="appointed_on" value="' . h($v['appointed_on']) . '" required placeholder="2026-04-01"></div></div>';
    echo '<div class="grid2"><div><label class="f">選任すべき事由が発生した日（任意）</label><input type="text" name="cause_on" value="' . h($v['cause_on']) . '" placeholder="例：前任の異動の日"><p class="mut">入れると、選任日まで何日かを出します（14日以内に選任：則第12条の5第3項第1号・第12条の6第2項第1号）。</p></div>'
       . '<div><label class="f">周知した日</label><input type="text" name="noticed_on" value="' . h($v['noticed_on']) . '"><label class="f">周知の方法</label><input type="text" name="notice_how" value="' . h($v['notice_how']) . '" placeholder="例：事業場の掲示板に氏名を掲示"></div></div>';
    echo '<label class="f">講習の修了など（任意）</label><input type="text" name="qual" value="' . h($v['qual']) . '" placeholder="例：化学物質管理者講習 修了（2025-10-15・修了証の番号）">';
    echo '<div class="grid2"><div><label class="f">終わった日（交代・退任）</label><input type="text" name="ended_on" value="' . h($v['ended_on']) . '"></div><div></div></div>';
    echo '<label class="f">メモ</label><textarea name="note" style="min-height:60px">' . h($v['note']) . '</textarea>';
    echo '<p style="margin-top:14px;display:flex;gap:8px;flex-wrap:wrap"><button class="btn">保存</button><a class="btn gray" href="' . h(kk_u('people')) . '">戻る</a>';
    if ($id) echo '<span style="flex:1"></span><button class="btn gray sm" name="delete" value="1" formnovalidate onclick="return confirm(\'この選任の記録を消します。交代のときは消さずに「終わった日」を入れると履歴が残ります。消しますか？\')">消す</button>';
    echo '</p></form></div>';
    kk_foot();
}

/* ----- 法令の一覧 ----- */
function kk_page_lists(): void
{
    $msg = ''; $err = '';
    if (kk_post()) {
        $act = (string)($_POST['act'] ?? '');
        try {
            if (!kk_csrf_ok()) throw new RuntimeException('画面を開き直してから、もう一度やってください。');
            if ($act === 'mhlw_fetch' || $act === 'mhlw_file') {
                if ($act === 'mhlw_fetch') { if (KK_DEMO) throw new RuntimeException('デモでは、厚生労働省のサイトから取る代わりに、Excel を保存して「ファイルを選んで取り込む」を使ってください。'); $bytes = kk_fetch_mhlw(); $src = '厚生労働省の一覧 ' . KK_MHLW_LIST_URL; }
                else {
                    $f = $_FILES['xlsx'] ?? null;
                    if (!$f || $f['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('Excel のファイルを選んでください。');
                    if ($f['size'] > 30 * 1048576) throw new RuntimeException('ファイルが大きすぎます。');
                    $bytes = (string)file_get_contents($f['tmp_name']); $src = '厚生労働省の一覧（ファイル ' . mb_substr(basename((string)$f['name']), 0, 80) . '）';
                }
                $pr = kk_parse_mhlw_xlsx($bytes);
                $n = kk_merge_main($pr['items'], $src, ($pr['version'] ?: '版の表示なし') . '・取り込み ' . kk_today());
                $msg = '厚生労働省の一覧（' . ($pr['version'] ?: '版の表示なし') . '・シート「' . $pr['sheet'] . '」）を取り込みました。' . number_format($n['items']) . ' 行のうち CAS 番号のある行 ' . number_format($n['cas']) . '・内訳の行 ' . $n['sub'] . '・同梱に無かった番号 ' . $n['added'] . '。';
            } elseif ($act === 'csv') {
                $text = (string)($_POST['csv_text'] ?? ''); $f = $_FILES['csv'] ?? null;
                if ($f && $f['error'] === UPLOAD_ERR_OK) $text = (string)file_get_contents($f['tmp_name']);
                if (!mb_check_encoding($text, 'UTF-8')) $text = mb_convert_encoding($text, 'UTF-8', 'SJIS-win');
                $items = kk_parse_list_csv($text);
                if (!$items) throw new RuntimeException('CSV から行を読めませんでした（区分, 番号, 名称, CAS, いつから, 備考）。');
                $target = (string)($_POST['target'] ?? 'new');
                if ($target === 'ra') { $n = kk_merge_main($items, 'CSV（' . mb_substr(trim((string)($_POST['src'] ?? '')), 0, 120) . '）', mb_substr(trim((string)($_POST['ver'] ?? '')), 0, 80) . '・取り込み ' . kk_today()); $msg = 'CSV の ' . $n['items'] . ' 行（CAS のある行 ' . $n['cas'] . '）を主の一覧に重ねました。'; }
                else {
                    $name = trim((string)($_POST['name'] ?? '')); if ($name === '') throw new RuntimeException('一覧の名前を入れてください。');
                    $db = kk_db(); $db->beginTransaction();
                    $db->prepare('INSERT INTO lists (code, name, basis, source, version, cas_source, cas_version, imported_at, active, created_at) VALUES (?,?,?,?,?,?,?,?,1,?)')->execute(array('u' . bin2hex(random_bytes(4)), mb_substr($name, 0, 120), mb_substr(trim((string)($_POST['basis'] ?? '')), 0, 300), mb_substr(trim((string)($_POST['src'] ?? '')), 0, 300), mb_substr(trim((string)($_POST['ver'] ?? '')), 0, 120), 'CSV', kk_today(), kk_now(), kk_now()));
                    $lid = (int)$db->lastInsertId(); $ins = $db->prepare("INSERT INTO list_items (list_id, key, sec, no, name, from_date, note, cas, parent_key, origin, sort) VALUES (?,?,?,?,?,?,?,?,?,'csv',?)"); $i = 0;
                    foreach ($items as $k => $it) $ins->execute(array($lid, $k, $it['sec'], $it['no'], $it['name'], $it['from'], $it['note'], implode(',', $it['cas']), $it['parent'], ($i++) * 10));
                    $db->commit(); kk_lx(true); $msg = '一覧「' . $name . '」（' . count($items) . ' 行）を足しました。照合に使います。';
                }
            } elseif ($act === 'toggle' || $act === 'delete') {
                $l = kk_one('SELECT * FROM lists WHERE id = ?', array((int)($_POST['id'] ?? 0)));
                if (!$l || $l['code'] === 'ra') throw new RuntimeException('この一覧は変えられません。');
                if ($act === 'delete') kk_db()->prepare('DELETE FROM lists WHERE id = ?')->execute(array((int)$l['id'])); else kk_db()->prepare('UPDATE lists SET active = 1 - active WHERE id = ?')->execute(array((int)$l['id']));
                kk_lx(true); $msg = $act === 'delete' ? '一覧を消しました。' : '照合に使うかどうかを切り替えました。';
            }
        } catch (Throwable $e) { if (kk_db()->inTransaction()) kk_db()->rollBack(); $err = $e->getMessage(); }
    }
    $ls = kk_all('SELECT l.*, (SELECT COUNT(*) FROM list_items i WHERE i.list_id = l.id) n, (SELECT COUNT(*) FROM list_items i WHERE i.list_id = l.id AND i.cas <> \'\') nc FROM lists l ORDER BY l.id');
    kk_head('法令の一覧｜Kurage 化学物質管理台帳'); kk_top('lists');
    echo '<div class="card"><h1>法令の一覧（照合に使う一覧と版）</h1>' . kk_msgs($msg, $err);
    echo '<div class="scroll-x"><table><tr><th>一覧</th><th class="n">行</th><th class="n">CAS のある行</th><th>出どころ・版</th><th></th></tr>';
    foreach ($ls as $l) {
        echo '<tr><td><a href="' . h(kk_u('list', array('id' => $l['id']))) . '"><b>' . h($l['name']) . '</b></a>' . ($l['basis'] ? '<br><span class="mut">' . h($l['basis']) . '</span>' : '') . '</td><td class="n">' . number_format((int)$l['n']) . '</td><td class="n">' . number_format((int)$l['nc']) . '</td>'
           . '<td>' . h($l['source']) . '<br><span class="mut">' . h(kk_list_ver($l)) . ($l['imported_at'] ? '<br>取り込み ' . h($l['imported_at']) : '') . '</span></td><td>';
        if ($l['code'] === 'ra') echo '<span class="tag ok">主の一覧</span>';
        else echo '<form method="post" style="display:inline">' . kk_csrf() . '<input type="hidden" name="id" value="' . (int)$l['id'] . '"><button class="btn gray sm" name="act" value="toggle">' . ((int)$l['active'] ? '照合に使わない' : '照合に使う') . '</button> <button class="btn gray sm" name="act" value="delete" onclick="return confirm(\'この一覧を消しますか？\')">消す</button></form>';
        echo '</td></tr>';
    }
    echo '</table></div></div>';
    echo '<div class="card"><h2>厚生労働省の一覧（Excel）を取り込む</h2>'
       . '<p>同梱しているのは、法令（安衛令 別表第3 第1号・別表第9、安衛則 別表第2）の番号と名称だけです。CAS 番号で照合するには、厚生労働省が公開している「労働安全衛生法に基づくラベル表示・ＳＤＳ交付等の義務対象物質」の Excel を取り込みます。名称は法令のまま、CAS 番号と内訳の行（「ニッケル」「ニッケル化合物」など）が足されます。何度取り込んでも、前に取り込んだ CAS は入れ替わります。</p>'
       . '<p class="mut">置き場：<a href="' . h(KK_MHLW_PAGE) . '" target="_blank" rel="noopener">厚生労働省「化学物質による労働災害防止のための新たな規制について」</a>。厚生労働省の一覧の注：CAS 番号は法令では規定しないが参考として示すもの。構造異性体等で別の CAS 番号のことがあり、対象かどうかの判断は物質名で行う。取り込んだ一覧は自社の台帳で使い、配らないでください（docs/03_seido.md）。</p>'
       . '<form method="post" enctype="multipart/form-data" class="noprint">' . kk_csrf()
       . '<div class="grid2"><div><label class="f">ファイルを選んで取り込む（.xlsx）</label><input type="file" name="xlsx" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"><p style="margin-top:8px"><button class="btn sm" name="act" value="mhlw_file">ファイルを選んで取り込む</button></p></div>'
       . '<div><label class="f">厚生労働省のサイトから取り込む</label><p class="mut" style="word-break:break-all">' . h(KK_MHLW_LIST_URL) . '</p><button class="btn ghost sm" name="act" value="mhlw_fetch"' . (KK_DEMO ? ' disabled title="デモでは使えません"' : '') . '>サイトから取り込む</button><p class="mut">新しい版が出て URL が変わったら、設定ファイルの KK_MHLW_LIST_URL を直します。</p></div></div></form></div>';
    echo '<div class="card"><h2>CSV で一覧を足す・重ねる</h2><p class="mut">1行に1物質：区分（S2・R9・R3 か空）, 番号, 名称, CAS（複数は ; 区切り）, いつから（2027-04-01）, 備考。ほかの法令や自社の一覧を「照合に使う一覧」として足せます。主の一覧に重ねると、区分と番号が同じ行に CAS が入ります（scripts/mhlw_list_to_csv.py は厚生労働省の Excel からこの形を作ります）。</p>'
       . '<form method="post" enctype="multipart/form-data" class="noprint">' . kk_csrf()
       . '<div class="grid2"><div><label class="f">取り込む先</label><select name="target"><option value="new">新しい一覧として足す</option><option value="ra">主の一覧に重ねる（CAS を入れる）</option></select></div><div><label class="f">一覧の名前（新しい一覧のとき）</label><input type="text" name="name" placeholder="例：自社の管理対象物質"></div></div>'
       . '<div class="grid3"><div><label class="f">根拠（任意）</label><input type="text" name="basis"></div><div><label class="f">出どころ</label><input type="text" name="src" placeholder="例：○○の一覧（URL）"></div><div><label class="f">版</label><input type="text" name="ver" placeholder="例：2026年4月1日版"></div></div>'
       . '<label class="f">CSV ファイル（UTF-8 か Shift_JIS）</label><input type="file" name="csv" accept=".csv,text/csv"><label class="f">または貼る</label><textarea name="csv_text" style="min-height:70px" placeholder="区分,番号,名称,CAS,いつから,備考"></textarea>'
       . '<p style="margin-top:8px"><button class="btn ghost sm" name="act" value="csv">CSV を取り込む</button></p></form></div>';
    kk_foot();
}
function kk_page_list(int $id): void
{
    $l = kk_one('SELECT * FROM lists WHERE id = ?', array($id)); if (!$l) { kk_404(); return; }
    $q = trim((string)($_GET['q'] ?? '')); $sec = (string)($_GET['sec'] ?? ''); $rows = array();
    if ($q !== '' || $sec !== '') {
        $all = kk_all('SELECT * FROM list_items WHERE list_id = ?' . ($sec !== '' ? ' AND sec = ?' : '') . ' ORDER BY sort, id', $sec !== '' ? array($id, $sec) : array($id));
        $nq = kk_norm($q); $cq = kk_cas($q); $kq = kk_parse_key($q);
        foreach ($all as $it) {
            if ($q !== '' && !(($cq !== '' && in_array($cq, explode(',', (string)$it['cas']), true)) || ($kq !== '' && $it['key'] === $kq) || ($nq !== '' && str_contains(kk_norm($it['name'] . '|' . $it['prev_name']), $nq)))) continue;
            $rows[] = $it; if (count($rows) >= 300) break;
        }
    }
    kk_head($l['name'] . '｜Kurage 化学物質管理台帳'); kk_top('lists');
    echo '<p class="mut" style="margin:4px 0"><a href="' . h(kk_u('lists')) . '">← 法令の一覧</a></p><div class="card"><h1>' . h($l['name']) . '</h1><p class="mut">' . h($l['basis']) . '<br>出どころ・版：' . h($l['source']) . '・' . h(kk_list_ver($l)) . '</p>';
    echo '<form method="get" class="bar"><input type="hidden" name="p" value="list"><input type="hidden" name="id" value="' . $id . '"><input type="search" name="q" value="' . h($q) . '" placeholder="名称の一部・CAS 番号・番号（1128・令9-24）">';
    if ($l['code'] === 'ra') { echo '<select name="sec"><option value="">すべての区分</option>'; foreach (array('R3', 'R9', 'S2') as $s) echo '<option value="' . $s . '"' . ($sec === $s ? ' selected' : '') . '>' . h(kk_sec_name($s)) . '</option>'; echo '</select>'; }
    echo '<button class="btn gray sm">探す</button></form>';
    if ($q === '' && $sec === '') echo '<p class="mut" style="margin-top:8px">名称の一部・CAS 番号・番号で探してください（区分だけを選ぶと、その区分を全部出します）。</p>';
    else {
        echo '<div class="scroll-x" style="margin-top:8px"><table><tr><th>番号</th><th>名称</th><th>CAS（取り込んだもの）</th><th>いつから</th></tr>';
        foreach ($rows as $it) echo '<tr><td>' . h(kk_item_label($it, false)) . '</td><td><b>' . h($it['name']) . '</b>' . ($it['note'] ? '<br><span class="mut">法令の備考：' . h($it['note']) . '</span>' : '') . ($it['prev_name'] && $it['until'] > kk_today() ? '<br><span class="mut">今の名称「' . h($it['prev_name']) . '」・' . h(kk_wareki((string)$it['until'])) . 'から上の名称</span>' : '') . '</td><td>' . h(str_replace(',', ', ', (string)$it['cas'])) . '</td><td>' . (kk_item_future($it) ? '<span class="tag fu">' . h(kk_wareki((string)$it['from_date'])) . 'から</span>' : '<span class="mut">施行済み</span>') . '</td></tr>';
        echo '</table></div><p class="mut">' . count($rows) . ' 件' . (count($rows) >= 300 ? '（300 件まで出しています）' : '') . '</p>';
    }
    echo '</div>';
    kk_foot();
}

/* ----- CSV ----- */
function kk_page_csv(): void
{
    $t = (string)($_GET['t'] ?? '');
    $names = array('products' => '製品と成分', 'check' => '照合の結果', 'ra' => 'リスクアセスメントの記録', 'due_ra' => '見直し日が近い記録', 'due_act' => '期限が近い措置', 'due_sds' => 'SDSが古い製品', 'due_listed' => '一覧に載っている成分を含む製品', 'people' => '選任の記録');
    if (!isset($names[$t])) { kk_404(); return; }
    header('Content-Type: text/csv; charset=utf-8'); header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($names[$t] . '_' . date('Ymd') . '.csv'));
    $o = fopen('php://output', 'w'); fwrite($o, "\xEF\xBB\xBF");
    $lab = fn(array $ms) => implode(' / ', array_map(fn($m) => ($m['list']['code'] === 'ra' ? '' : '[' . $m['list']['name'] . '] ') . ($m['item'] ? ($m['future'] ? kk_wareki($m['future']) . 'から一覧に入る ' : '一覧に載っている ') . kk_item_label($m['item']) . '（' . kk_how_name($m['how']) . 'で一致）' : '一致なし'), $ms));
    if ($t === 'products' || $t === 'check') {
        fputcsv($o, array('製品名', 'メーカー', '用途', '事業場', '保管場所', '使用部署', '年間使用量', '単位', 'SDS作成日', 'SDS改訂日', 'SDSを受け取った日', 'SDSのPDF', '成分', 'CAS', '含有率', '照合', '照合の結果'));
        foreach (kk_all('SELECT p.*, s.name sname FROM products p LEFT JOIN sites s ON s.id = p.site_id ORDER BY p.name') as $p) {
            $cs = kk_comps((int)$p['id']); if (!$cs) $cs = array(null);
            foreach ($cs as $c) {
                if ($t === 'check' && !$c) continue;
                $base = array($p['name'], $p['maker'], $p['use'], $p['sname'], $p['location'], $p['dept'], $p['annual_qty'], $p['qty_unit'], $p['sds_issued'], $p['sds_revised'], $p['sds_received'], $p['sds_name'] ? 'あり' : 'なし');
                fputcsv($o, array_merge($base, $c ? array($c['name'], $c['cas'], $c['pct_text'], array('now' => '一覧に載っている', 'future' => 'これから一覧に入る')[kk_listed($c)] ?? '一致なし', $lab(kk_match($c))) : array('', '', '', '', '')));
            }
        }
    } elseif ($t === 'ra') {
        fputcsv($o, array('ID', '事業場', '対象の作業', '業務の内容', '対象の製品', '対象物の名称', 'きっかけ', '実施日', '実施者', '方法', '結果のメモ', '措置（内容／担当／期限／済んだ日）', '周知の方法', '周知した日', '次回の見直し日'));
        foreach (kk_all('SELECT r.*, s.name sname FROM ra r LEFT JOIN sites s ON s.id = r.site_id ORDER BY r.done_on DESC') as $r)
            fputcsv($o, array($r['id'], $r['sname'], $r['title'], $r['work'], implode('、', array_column(kk_ra_products((int)$r['id']), 'name')), $r['substances'], kk_ra_triggers()[$r['trig']] ?? '', $r['done_on'], $r['done_by'], $r['method'], $r['result'],
                implode("\n", array_map(fn($a) => $a['what'] . '／' . $a['owner'] . '／' . $a['due'] . '／' . $a['done_on'], kk_ra_actions((int)$r['id']))), kk_ra_notice_methods()[$r['notice_method']] ?? '', $r['notice_on'], $r['next_review']));
    } elseif ($t === 'due_ra') {
        fputcsv($o, array('次回の見直し日', '残りの日数', '対象の作業', '事業場', '前回の実施日', '実施者'));
        foreach (kk_due_ra() as $r) fputcsv($o, array($r['next_review'], kk_days(kk_today(), (string)$r['next_review']), $r['title'], $r['sname'], $r['done_on'], $r['done_by']));
    } elseif ($t === 'due_act') {
        fputcsv($o, array('期限', '残りの日数', '措置の内容', '担当', '記録（対象の作業）', '事業場'));
        foreach (kk_due_actions() as $a) fputcsv($o, array($a['due'], kk_days(kk_today(), (string)$a['due']), $a['what'], $a['owner'], $a['title'], $a['sname']));
    } elseif ($t === 'due_sds') {
        [$old, $none] = kk_due_sds();
        fputcsv($o, array('製品', 'メーカー', '区分', 'SDS作成日', 'SDS改訂日', 'たった年数', '受け取った日'));
        foreach ($old as $p) fputcsv($o, array($p['name'], $p['maker'], kk_sds_years() . '年以上前', $p['sds_issued'], $p['sds_revised'], $p['years'], $p['sds_received']));
        foreach ($none as $p) fputcsv($o, array($p['name'], $p['maker'], $p['why'], $p['sds_issued'], $p['sds_revised'], '', $p['sds_received']));
    } elseif ($t === 'due_listed') {
        fputcsv($o, array('製品', '事業場', '使用部署', '成分', 'CAS', '含有率', '照合の結果', 'いちばん新しいリスクアセスメントの実施日', '次回の見直し日'));
        foreach (kk_listed_products() as $x) foreach ($x['hits'] as $hh) fputcsv($o, array($x['p']['name'], $x['p']['sname'], $x['p']['dept'], $hh['comp']['name'], $hh['comp']['cas'], $hh['comp']['pct_text'], $lab(array($hh['m'])), $x['ra']['done_on'] ?? '記録が無い', $x['ra']['next_review'] ?? ''));
    } else {
        fputcsv($o, array('事業場', '役割', '氏名', '選任日', '選任すべき事由が発生した日', '周知した日', '周知の方法', '講習の修了など', '終わった日'));
        foreach (kk_all('SELECT p.*, s.name sname FROM people p JOIN sites s ON s.id = p.site_id ORDER BY s.id, p.role, p.appointed_on') as $p) fputcsv($o, array($p['sname'], kk_roles()[$p['role']] ?? $p['role'], $p['name'], $p['appointed_on'], $p['cause_on'], $p['noticed_on'], $p['notice_how'], $p['qual'], $p['ended_on']));
    }
    fclose($o);
}

/* ================= AI（MCP）の窓口：読むだけ ================= */
function kk_api_mcp(): void
{
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
    $out = function (int $c, array $a): void { http_response_code($c); echo json_encode($a, JSON_UNESCAPED_UNICODE); };
    $tok = (string)KK_API_TOKEN;
    if ($tok === '' || KK_DEMO) { $out(404, array('ok' => false, 'error' => 'AI の窓口は閉じています（KK_API_TOKEN が空）')); return; }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { $out(405, array('ok' => false, 'error' => 'POST で呼んでください')); return; }
    $ff = kk_dir() . '/mcp_fail.json'; $now = time(); $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $fails = is_file($ff) ? (json_decode((string)file_get_contents($ff), true) ?: array()) : array();
    $mine = array_values(array_filter($fails[$ip] ?? array(), fn($t) => $t > $now - 600));
    if (count($mine) >= 10) { $out(429, array('ok' => false, 'error' => '合言葉の間違いが続いたため、しばらく止めています')); return; }
    $sent = (string)($_SERVER['HTTP_X_KKAGAKU_TOKEN'] ?? '');
    if ($sent === '' || !hash_equals($tok, $sent)) { $mine[] = $now; $fails[$ip] = $mine; @file_put_contents($ff, json_encode($fails), LOCK_EX); $out(401, array('ok' => false, 'error' => '合言葉（トークン）が違います')); return; }
    $in = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($in)) { $out(400, array('ok' => false, 'error' => '本文は JSON で送ってください')); return; }
    $cmd = (string)($in['cmd'] ?? ''); $a = is_array($in['args'] ?? null) ? $in['args'] : array();
    $note = '照合は CAS 番号・名称が法令の一覧に載っているかを見た目安。最終判断は化学物質管理者。物質の性質・有害性の説明やリスクの計算はしない。';
    $mj = fn(array $ms) => array_map(fn($m) => array('list' => $m['list']['name'], 'list_version' => kk_list_ver($m['list']), 'listed' => (bool)$m['item'], 'item' => $m['item'] ? kk_item_label($m['item']) : null, 'matched_by' => $m['item'] ? $m['how'] : null, 'in_list_from' => $m['future'] ?: null), $ms);
    $comp = fn(array $c) => array('name' => $c['name'], 'cas' => $c['cas'] ?: null, 'content' => $c['pct_text'] ?: null, 'listed' => kk_listed($c) ?: 'no', 'match' => $mj(kk_match($c)));
    $prod = fn(array $p, bool $full) => array('id' => (int)$p['id'], 'name' => $p['name'], 'maker' => $p['maker'], 'use' => $p['use'], 'site' => $p['sname'] ?? null, 'location' => $p['location'], 'dept' => $p['dept'], 'annual_qty' => $p['annual_qty'] !== null ? (float)$p['annual_qty'] : null, 'qty_unit' => $p['qty_unit'],
        'sds' => array('pdf' => (bool)$p['sds_name'], 'issued' => $p['sds_issued'] ?: null, 'revised' => $p['sds_revised'] ?: null, 'received' => $p['sds_received'] ?: null)) + ($full ? array('components' => array_map($comp, kk_comps((int)$p['id']))) : array('listed_components' => count(array_filter(kk_comps((int)$p['id']), fn($c) => kk_listed($c) !== ''))));
    $ra = fn(array $r, bool $full) => array('id' => (int)$r['id'], 'site' => $r['sname'], 'work_title' => $r['title'], 'done_on' => $r['done_on'], 'done_by' => $r['done_by'], 'method' => $r['method'], 'next_review' => $r['next_review'] ?: null)
        + ($full ? array('work' => $r['work'], 'substances' => $r['substances'], 'trigger' => kk_ra_triggers()[$r['trig']] ?? null, 'result' => $r['result'], 'products' => array_column(kk_ra_products((int)$r['id']), 'name'),
            'actions' => array_map(fn($x) => array('what' => $x['what'], 'owner' => $x['owner'], 'due' => $x['due'] ?: null, 'done_on' => $x['done_on'] ?: null), kk_ra_actions((int)$r['id'])), 'notice' => kk_ra_notice_methods()[$r['notice_method']] ?? null, 'notice_on' => $r['notice_on'] ?: null, 'retention_guide' => kk_ra_keep($r)) : array());
    if ($cmd === 'products') {
        $q = '%' . trim((string)($a['q'] ?? '')) . '%';
        $res = array_map(fn($p) => $prod($p, false), kk_all('SELECT p.*, s.name sname FROM products p LEFT JOIN sites s ON s.id = p.site_id WHERE p.name LIKE ? OR p.maker LIKE ? OR p.use LIKE ? OR EXISTS (SELECT 1 FROM components c WHERE c.product_id = p.id AND (c.name LIKE ? OR c.cas LIKE ?)) ORDER BY p.name LIMIT 300', array($q, $q, $q, $q, $q)));
    } elseif ($cmd === 'product') {
        $p = kk_one('SELECT p.*, s.name sname FROM products p LEFT JOIN sites s ON s.id = p.site_id WHERE p.id = ?', array((int)($a['id'] ?? 0)));
        if (!$p) { $out(404, array('ok' => false, 'error' => '製品が見つかりません')); return; }
        $res = $prod($p, true) + array('risk_assessments' => array_map(fn($r) => $ra($r, false), kk_all('SELECT r.*, s.name sname FROM ra r LEFT JOIN sites s ON s.id = r.site_id JOIN ra_products x ON x.ra_id = r.id WHERE x.product_id = ? ORDER BY r.done_on DESC', array((int)$p['id']))), 'note' => $note);
    } elseif ($cmd === 'check') {
        $only = (string)($a['only'] ?? 'listed'); $res = array();
        foreach (kk_all('SELECT c.*, p.name pname, p.id pid FROM components c JOIN products p ON p.id = c.product_id ORDER BY p.name, c.sort') as $c) { $l = kk_listed($c); if (($only === 'listed' && $l === '') || ($only === 'none' && $l !== '')) continue; $res[] = array('product_id' => (int)$c['pid'], 'product' => $c['pname']) + $comp($c); }
        $res = array('components' => $res, 'note' => $note);
    } elseif ($cmd === 'ra_list') {
        $res = array_map(fn($r) => $ra($r, false), kk_all('SELECT r.*, s.name sname FROM ra r LEFT JOIN sites s ON s.id = r.site_id ORDER BY r.done_on DESC LIMIT 300'));
    } elseif ($cmd === 'ra') {
        $r = kk_ra((int)($a['id'] ?? 0)); if (!$r) { $out(404, array('ok' => false, 'error' => '記録が見つかりません')); return; }
        $res = $ra($r, true);
    } elseif ($cmd === 'due') {
        [$old, $none] = kk_due_sds();
        $res = array('today' => kk_today(), 'soon_days' => kk_soon_days(), 'sds_years' => kk_sds_years(),
            'reviews' => array_map(fn($r) => array('ra_id' => (int)$r['id'], 'work_title' => $r['title'], 'site' => $r['sname'], 'next_review' => $r['next_review'], 'days_left' => kk_days(kk_today(), (string)$r['next_review'])), kk_due_ra()),
            'actions' => array_map(fn($x) => array('ra_id' => (int)$x['rid'], 'what' => $x['what'], 'owner' => $x['owner'], 'due' => $x['due'], 'days_left' => kk_days(kk_today(), (string)$x['due'])), kk_due_actions()),
            'old_sds' => array_map(fn($p) => array('product_id' => (int)$p['id'], 'product' => $p['name'], 'maker' => $p['maker'], 'sds_date' => $p['base'], 'years' => $p['years']), $old),
            'missing_sds' => array_map(fn($p) => array('product_id' => (int)$p['id'], 'product' => $p['name'], 'why' => $p['why']), $none),
            'listed_products' => array_map(fn($x) => array('product_id' => (int)$x['p']['id'], 'product' => $x['p']['name'], 'components' => array_values(array_unique(array_map(fn($hh) => $hh['comp']['name'], $x['hits']))), 'latest_ra' => $x['ra']['done_on'] ?? null), kk_listed_products()), 'note' => $note);
    } elseif ($cmd === 'people') {
        $res = array('appointments' => array_map(fn($p) => array('site' => $p['sname'], 'role' => kk_roles()[$p['role']] ?? $p['role'], 'name' => $p['name'], 'appointed_on' => $p['appointed_on'], 'noticed_on' => $p['noticed_on'] ?: null, 'qualification' => $p['qual'] ?: null, 'ended_on' => $p['ended_on'] ?: null), kk_all('SELECT p.*, s.name sname FROM people p JOIN sites s ON s.id = p.site_id ORDER BY s.id, p.role, p.appointed_on DESC')),
            'sites_without_chemical_manager' => array_column(kk_unappointed('kanri'), 'name'), 'retention_guide' => kk_retention(), 'rules' => kk_role_rules());
    } elseif ($cmd === 'list_search') {
        $q = trim((string)($a['q'] ?? '')); $nq = kk_norm($q); $cq = kk_cas($q); $kq = kk_parse_key($q); $res = array();
        if ($q === '') { $out(400, array('ok' => false, 'error' => 'q（名称・CAS・番号）を入れてください')); return; }
        foreach (kk_lx()['items'] as $it) {
            if (!(($cq !== '' && in_array($cq, explode(',', (string)$it['cas']), true)) || ($kq !== '' && $it['key'] === $kq) || ($nq !== '' && str_contains(kk_norm($it['name'] . '|' . $it['prev_name']), $nq)))) continue;
            $l = kk_lx()['lists'][(int)$it['list_id']];
            $res[] = array('list' => $l['name'], 'item' => kk_item_label($it), 'name' => $it['name'], 'in_list_from' => kk_item_future($it) ?: null, 'law_note' => $it['note'] ?: null);
            if (count($res) >= 50) break;
        }
        $res = array('items' => $res, 'lists' => array_map(fn($l) => array('name' => $l['name'], 'version' => kk_list_ver($l), 'has_cas' => kk_list_has_cas($l), 'active' => (bool)(int)$l['active']), array_values(kk_lx()['lists'])), 'note' => $note);
    } else { $out(400, array('ok' => false, 'error' => '知らない cmd です: ' . $cmd)); return; }
    $out(200, array('ok' => true, 'result' => $res));
}

/* ================= デモの見本 ================= */
function kk_demo_seed(PDO $db): void
{
    $f = KK_HOME . '/demo_seed/seed.php';
    if (is_file($f)) { require $f; kk_demo_seed_run($db); }
}
