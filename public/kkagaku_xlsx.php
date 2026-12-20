<?php
/**
 * Kurage 化学物質管理台帳 — Excel（.xlsx）を読む部分。外部ライブラリも ZipArchive も使わない。
 *
 * .xlsx は zip の中に XML が入った形。zip の目次（central directory）を読み、gzinflate で中身を取り出し、
 * 共有文字列（sharedStrings.xml）とシート（worksheets/sheetN.xml）を行の配列にする。
 * 官公庁が配る一覧（厚労省・NITE）を取り込むためのもの。数式は計算しない（保存されている値を使う）。
 *
 * MIT License / (c) 株式会社エクスブリッジ
 */
declare(strict_types=1);

/** zip の中のファイルを名前 => 中身 で返す（$want を渡したら、その名前に合うものだけ）。 */
function kk_zip_entries(string $zip, ?callable $want = null): array
{
    $eocd = strrpos($zip, "PK\x05\x06");
    if ($eocd === false) throw new RuntimeException('zip（.xlsx）の形になっていません。');
    $e = unpack('vdisk/vcd_disk/vn_here/vn/Vsize/Voffset', substr($zip, $eocd + 4, 16));
    $p = $e['offset']; $out = array();
    for ($i = 0; $i < $e['n']; $i++) {
        if (substr($zip, $p, 4) !== "PK\x01\x02") throw new RuntimeException('zip の目次が壊れています。');
        $c = unpack('vver/vneed/vflag/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vnlen/vxlen/vclen/vdisk/vint/Vext/Vlocal', substr($zip, $p + 4, 42));
        $name = substr($zip, $p + 46, $c['nlen']);
        $p += 46 + $c['nlen'] + $c['xlen'] + $c['clen'];
        if ($want && !$want($name)) continue;
        $l = unpack('vnlen/vxlen', substr($zip, $c['local'] + 26, 4));
        $raw = substr($zip, $c['local'] + 30 + $l['nlen'] + $l['xlen'], $c['csize']);
        if ($c['method'] === 0) $data = $raw;
        elseif ($c['method'] === 8) { $data = @gzinflate($raw); if ($data === false) throw new RuntimeException('zip の中身を展開できません: ' . $name); }
        else throw new RuntimeException('この圧縮の形式には対応していません: ' . $name);
        $out[$name] = $data;
    }
    return $out;
}

/** XML の文字列から、名前空間を気にせずに読める SimpleXML を作る。 */
function kk_xml(string $s): SimpleXMLElement
{
    $s = preg_replace('/\sxmlns(:\w+)?="[^"]*"/', '', $s);
    $s = preg_replace('/<(\/?)\w+:/', '<$1', (string)$s);
    $s = preg_replace('/\s\w+:(\w+)=/', ' $1=', (string)$s);
    $x = @simplexml_load_string((string)$s, 'SimpleXMLElement', LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE);
    if ($x === false) throw new RuntimeException('Excel の中の XML を読めません。');
    return $x;
}

/** 共有文字列の1つ（書式つきの文字の連なりも1つの文字列にする。ふりがなは除く）。 */
function kk_si_text(SimpleXMLElement $si): string
{
    if (isset($si->t)) return (string)$si->t;
    $t = ''; foreach ($si->r as $r) $t .= (string)$r->t; return $t;
}

/** 列の記号（A, B, …, AA）を 0 からの番号にする。 */
function kk_col(string $ref): int
{
    $l = preg_replace('/\d+/', '', $ref); $n = 0;
    for ($i = 0; $i < strlen($l); $i++) $n = $n * 26 + (ord($l[$i]) - 64);
    return $n - 1;
}

/**
 * .xlsx を読んで、シート名 => 行（0 からの番号の配列）の配列を返す。
 * $only を渡したら、その名前のシートだけ（前後の空白は無視）。
 */
function kk_xlsx_read(string $bytes, ?array $only = null): array
{
    $files = kk_zip_entries($bytes, fn($n) => $n === 'xl/workbook.xml' || $n === 'xl/sharedStrings.xml' || $n === 'xl/_rels/workbook.xml.rels' || str_starts_with($n, 'xl/worksheets/sheet'));
    if (!isset($files['xl/workbook.xml'])) throw new RuntimeException('Excel（.xlsx）のファイルではないようです。');
    $ss = array();
    if (isset($files['xl/sharedStrings.xml'])) foreach (kk_xml($files['xl/sharedStrings.xml'])->si as $si) $ss[] = kk_si_text($si);
    $rels = array();
    if (isset($files['xl/_rels/workbook.xml.rels'])) foreach (kk_xml($files['xl/_rels/workbook.xml.rels'])->Relationship as $r) $rels[(string)$r['Id']] = (string)$r['Target'];
    $out = array(); $i = 0;
    foreach (kk_xml($files['xl/workbook.xml'])->sheets->sheet as $sh) {
        $i++; $name = (string)$sh['name'];
        if ($only !== null && !in_array(trim($name), array_map('trim', $only), true)) continue;
        $target = $rels[(string)$sh['id']] ?? ('worksheets/sheet' . $i . '.xml');
        $path = 'xl/' . ltrim(preg_replace('#^/?xl/#', '', $target), '/');
        if (!isset($files[$path])) continue;
        $rows = array();
        foreach (kk_xml($files[$path])->sheetData->row as $row) {
            $r = array();
            foreach ($row->c as $c) {
                $t = (string)$c['t']; $ref = (string)$c['r'];
                if ($t === 's') $v = $ss[(int)$c->v] ?? '';
                elseif ($t === 'inlineStr') $v = kk_si_text($c->is);
                else $v = (string)$c->v;
                $r[$ref !== '' ? kk_col($ref) : count($r)] = $v;
            }
            if ($r) { $max = max(array_keys($r)); $full = array_fill(0, $max + 1, ''); foreach ($r as $k => $v) $full[$k] = $v; $rows[] = $full; }
        }
        $out[$name] = $rows;
    }
    return $out;
}

/** Excel の日付の数（1900年起点のシリアル値）を Y-m-d にする。数でなければそのまま返す。 */
function kk_xlsx_date(string $v): string
{
    if (preg_match('/^\d{5}(\.\d+)?$/', trim($v))) return gmdate('Y-m-d', (int)round(((float)$v - 25569) * 86400));
    return trim($v);
}
