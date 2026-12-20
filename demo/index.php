<?php
// デモのトップ：Kurage 化学物質管理台帳 の説明。台帳の画面は kkagaku.php
$base = is_file(__DIR__ . '/kkagaku_list.php') ? __DIR__ : dirname((string)$_SERVER['SCRIPT_FILENAME']);   // 手元の試験ではリンクで置くので、開いた場所の表を読む
require $base . '/kkagaku_list.php'; require $base . '/kkagaku_seido.php';
$url = 'https://proto.exbridge.jp/kkagaku/';
$kapp = 'ed5566c3e6973f3f';   // kappstore の商品ID
$title = '化学物質管理者の台帳システム｜SDS管理・化学物質リスクアセスメントの記録（Kurage 化学物質管理台帳）';
$desc = '化学物質管理者の事務の台帳システムのデモです。化学品と SDS の PDF を台帳にし、成分の CAS 番号・名称が労働安全衛生法のラベル表示・SDS 交付等の義務対象物質（リスクアセスメント対象物）の一覧に載っているかを照合。リスクアセスメントの記録と印刷、見直し日・措置の期限・古い SDS の一覧、化学物質管理者・保護具着用管理責任者の選任の記録まで。';
$share = '【Kurage 化学物質管理台帳】化学物質管理者の事務の台帳。SDS の管理、法令の一覧（リスクアセスメント対象物）との照合、リスクアセスメントの記録と期限、選任の記録をひとつに。';
$C = KK_LIST_COUNTS;
$faq = array(
    array('化学物質管理者はどこで選任しますか？', 'リスクアセスメント対象物を製造し、又は取り扱う事業場ごとに選任します（労働安全衛生規則第12条の5第1項）。譲渡・提供だけを行う事業場も、表示や SDS の交付などのために選任します（同第2項）。選任すべき事由が発生した日から14日以内に選任し（同第3項第1号）、氏名を事業場の見やすい箇所に掲示すること等により関係労働者に周知します（同第5項）。リスクアセスメント対象物を製造している事業場では、厚生労働大臣が定める講習を修了した者などから選びます（同第3項第2号イ）。'),
    array('リスクアセスメント対象物とは？', '労働安全衛生法でラベル表示・SDS 交付（通知）の義務の対象になる物です（則第12条の5第1項：安衛令第18条各号の物と、法第57条の2第1項の通知対象物）。物は、安衛令 別表第3 第1号・別表第9、安衛則 別表第2 に掲げられています。このシステムは、この法令の番号と名称（' . number_format($C['R3'] + $C['R9'] + $C['S2']) . ' 件・令和10年4月1日施行分まで）を e-Gov 法令検索から取って同梱し、成分が一覧に載っているかを照合します。'),
    array('リスクアセスメントはいつ行いますか？', 'リスクアセスメント対象物を原材料等として新規に採用し、又は変更するとき、作業の方法又は手順を新規に採用し、又は変更するとき、危険性又は有害性等について変化が生じ、又は生ずるおそれがあるときに行います（則第34条の2の7第1項）。このシステムでは、記録ごとにきっかけを選び、次回の見直し日を入れておくと、近づいた記録が一覧に出ます。'),
    array('リスクアセスメントの記録は何を残し、いつまで保存しますか？', '対象物の名称、業務の内容、リスクアセスメントの結果、結果に基づき講ずる措置の内容の4つを記録し、次にリスクアセスメントを行うまでの期間（行った日から3年以内に次を行ったときは3年間）保存して、労働者に周知します（則第34条の2の8）。このシステムは4つの事項を載せた書式で記録を印刷でき、保存の目安も表示します。リスクの見積もり・判定の数値は計算しません（化学物質管理者が使った手法の名前と結果を書きます）。'),
    array('保護具着用管理責任者とは？', '化学物質管理者を選任した事業者が、リスクアセスメントの結果に基づく措置として労働者に保護具を使用させるときに選任し、保護具の選択・使用・保守管理を管理させる人です（則第12条の6）。選任すべき事由が発生した日から14日以内に選任し、氏名を周知します。このシステムでは、化学物質管理者と同じ画面で選任の記録と交代の履歴を残せます。'),
    array('SDS が古いかどうかは、どう見ますか？', 'SDS を渡す側（譲渡・提供する者）は、直近の確認から5年以内ごとに1回、記載の変更の必要性を確かめることになっています（則第34条の2の5第2項）。このシステムは、受け取った SDS の改訂日（無ければ作成日）から設定の年数（初めは5年）がたった製品を一覧に出し、メーカーに最新版を確かめるきっかけにします。'),
    array('CAS 番号でも照合できますか？', 'できます。CAS 登録番号は Chemical Abstracts Service の知的財産で、事前の許可なく再配布することが禁じられているため、同梱していません。厚生労働省が公開している「労働安全衛生法に基づくラベル表示・ＳＤＳ交付等の義務対象物質」の Excel を、画面から取り込む（ファイルを選ぶか、サーバーが厚生労働省のサイトから取る）と、CAS 番号で照合できます。厚生労働省の一覧のとおり、CAS 番号は参考で、対象かどうかの判断は物質名で行います。'),
    array('データはどこに置かれますか？', '自社のサーバーやレンタルサーバーに置いた PHP と SQLite のファイルに入ります。SDS の PDF も同じサーバーに入ります。外部のクラウドサービスへは送りません（AI を社外のサービスにつないだときは、貼った SDS の文章だけが送られます）。'),
);
$ld = array('@context' => 'https://schema.org', '@graph' => array(
    array('@type' => 'WebPage', 'name' => $title, 'url' => $url, 'description' => $desc, 'inLanguage' => 'ja'),
    array('@type' => 'SoftwareApplication', 'name' => 'Kurage 化学物質管理台帳', 'applicationCategory' => 'BusinessApplication', 'operatingSystem' => 'Web（PHP）',
          'url' => $url, 'image' => $url . 'kkagaku-ogp.png', 'description' => $desc, 'publisher' => array('@type' => 'Organization', 'name' => '株式会社エクスブリッジ', 'url' => 'https://exbridge.jp/')),
    array('@type' => 'FAQPage', 'mainEntity' => array_map(fn($q) => array('@type' => 'Question', 'name' => $q[0], 'acceptedAnswer' => array('@type' => 'Answer', 'text' => $q[1])), $faq)),
    array('@type' => 'BreadcrumbList', 'itemListElement' => array(
        array('@type' => 'ListItem', 'position' => 1, 'name' => 'デモ一覧', 'item' => 'https://proto.exbridge.jp/'),
        array('@type' => 'ListItem', 'position' => 2, 'name' => 'Kurage 化学物質管理台帳', 'item' => $url))),
));
function e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
?><!doctype html>
<html lang="ja"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= e($title) ?></title>
<meta name="description" content="<?= e($desc) ?>">
<link rel="canonical" href="<?= e($url) ?>">
<meta name="robots" content="index,follow,max-image-preview:large">
<meta name="color-scheme" content="light only">
<meta property="og:type" content="website"><meta property="og:site_name" content="株式会社エクスブリッジ">
<meta property="og:title" content="<?= e($title) ?>"><meta property="og:description" content="<?= e($desc) ?>">
<meta property="og:url" content="<?= e($url) ?>"><meta property="og:image" content="<?= e($url) ?>kkagaku-ogp.png"><meta property="og:image:width" content="1200"><meta property="og:image:height" content="630"><meta property="og:locale" content="ja_JP">
<meta name="twitter:card" content="summary_large_image"><meta name="twitter:image" content="<?= e($url) ?>kkagaku-ogp.png">
<script type="application/ld+json"><?= json_encode($ld, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?></script>
<style>
:root{--b:#0f766e;--bd:#0b524c;--ink:#16201f;--mut:#5d6866;--line:#dde6e4;--paper:#f5f9f8}
*{box-sizing:border-box}html,body{overflow-x:hidden;max-width:100%}
body{margin:0;background:var(--paper);color:var(--ink);font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","Hiragino Sans","Noto Sans JP",sans-serif;line-height:1.8}
img{max-width:100%;height:auto}a{color:var(--bd)}
.wrap{width:min(1060px,calc(100% - 32px));margin:0 auto}
header{background:#fff;border-bottom:1px solid var(--line)}
header .wrap{display:flex;align-items:center;gap:10px;padding:12px 0}
header a.brand{display:flex;align-items:center;gap:9px;color:var(--ink);text-decoration:none;font-weight:900}
.brand-mark{width:32px;height:32px;object-fit:contain}
.hero{display:grid;grid-template-columns:minmax(0,1.4fr) minmax(0,.8fr);gap:28px;align-items:center;padding:36px 0 18px}
.hero>*{min-width:0}
.eyebrow{display:inline-block;background:#e3f3f0;color:var(--bd);border-radius:99px;padding:4px 12px;font-size:12.5px;font-weight:900}
h1{font-size:clamp(25px,5.4vw,40px);line-height:1.35;margin:12px 0}
.lead{color:var(--mut);font-size:16.5px;margin:0 0 14px}
.mascot{width:240px;height:auto;object-fit:contain;justify-self:center}
.btns{display:flex;gap:10px;flex-wrap:wrap}
.btn{display:inline-flex;align-items:center;gap:6px;background:var(--b);color:#fff;font-weight:900;text-decoration:none;padding:13px 24px;border-radius:999px;border:0;font-size:16px;font-family:inherit;cursor:pointer}
.btn.ghost{background:#fff;color:var(--bd);border:1.5px solid var(--b)}
.pshare{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin:0 0 18px}
.pshare .btn{padding:7px 15px;font-size:13.5px;background:#fff;color:var(--ink);border:1.5px solid #c5d1ce}
.pshare .btn.xb{background:#16201f;color:#fff;border-color:#16201f}.pshare .ok{font-size:13px;color:var(--bd);font-weight:800}
.hint{font-size:13px;color:var(--mut);margin-top:8px}
section{padding:22px 0}
h2{font-size:23px;margin:0 0 12px}
h3{font-size:17px;margin:0 0 6px}
.grid3{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}
.grid2{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}
.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:18px 20px;box-shadow:0 1px 2px rgba(22,32,31,.04);min-width:0}
.card p{margin:0;font-size:15px;color:#2c3634}
.tag{display:inline-block;font-size:12px;font-weight:900;color:var(--bd);background:#e3f3f0;border-radius:99px;padding:2px 10px;margin-bottom:8px}
.rule{border-left:6px solid var(--b)}
.scroll-x{overflow-x:auto;-webkit-overflow-scrolling:touch}
table{border-collapse:collapse;width:100%;font-size:14.5px;background:#fff}th,td{border:1px solid var(--line);padding:8px 10px;text-align:left;vertical-align:top}th{background:#eef5f3}
.steps{counter-reset:s;display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}
.steps .card::before{counter-increment:s;content:counter(s);display:inline-flex;width:30px;height:30px;border-radius:50%;background:var(--b);color:#fff;font-weight:900;align-items:center;justify-content:center;margin-bottom:8px}
details{background:#fff;border:1px solid var(--line);border-radius:12px;padding:12px 16px;margin:0 0 10px}
summary{font-weight:800;cursor:pointer}details p{margin:8px 0 0;color:#2c3634}
footer{padding:26px 0 36px;text-align:center;font-size:13px;color:var(--mut)}footer a{color:var(--mut)}
[hidden]{display:none!important}
@media(max-width:760px){.hero,.grid3,.grid2,.steps{grid-template-columns:minmax(0,1fr)}.mascot{width:170px}}
</style><script>(function(){var s=document.createElement("script");s.src="https://kurage.exbridge.jp/simpletrack.php?url="+encodeURIComponent(location.href)+"&ref="+encodeURIComponent(document.referrer);s.async=true;document.head.appendChild(s)})();</script></head><body>
<header><div class="wrap"><a class="brand" href="./"><img class="brand-mark" src="https://exbridge.jp/images/logo-mark-128.png" width="32" height="32" alt="株式会社エクスブリッジ">Kurage 化学物質管理台帳</a></div></header>
<main class="wrap">
<div class="hero">
  <div>
    <span class="eyebrow">化学物質管理者の事務に（労働安全衛生法）</span>
    <h1>SDS の管理と、化学物質リスクアセスメントの記録を、ひとつの台帳で。</h1>
    <p class="lead">会社が持つ化学品と SDS の PDF を台帳にし、成分の CAS 番号・名称が法令の一覧（ラベル表示・SDS 交付等の義務対象物質＝リスクアセスメント対象物）に載っているかを照合します。リスクアセスメントを「いつ・だれが・何に・どんな措置を決めたか」の記録として残し、見直し日と措置の期限、古い SDS を一覧で追います。</p>
    <div class="pshare">
      <a class="btn xb" target="_blank" rel="noopener" href="https://x.com/intent/post?<?= e(http_build_query(array('text' => $share, 'url' => $url . '#ref=x-share-kkagaku'))) ?>">𝕏 Xで共有</a>
      <button class="btn cp" type="button" data-copy="<?= e($share . "\n" . $url . '#ref=copy-kkagaku') ?>">紹介文とURLをコピー</button>
      <span class="ok" hidden>コピーしました</span>
    </div>
    <div class="btns"><a class="btn" href="kkagaku.php">デモを開く</a></div>
    <p class="hint">デモには、架空の金属加工の会社の見本（事業場2か所・化学品7製品・リスクアセスメントの記録3件・選任の記録）が入っています。製品を足したり、記録を作ったりして試せます（あなた専用で、2日で消えます）。</p>
  </div>
  <img class="mascot" src="https://kurage.exbridge.jp/images/kurage-mascot-cutout.png" width="240" height="240" alt="Kurage のマスコット">
</div>

<section><h2>できること</h2><div class="grid3">
  <div class="card"><span class="tag">SDS 管理</span><h3>化学品の台帳と SDS</h3><p>製品名・メーカー・用途・保管場所・使用部署・年間使用量と、SDS の PDF・作成日／改訂日・受け取った日を記録します。</p></div>
  <div class="card"><span class="tag">成分の登録</span><h3>手入力・CSV・SDS の本文から</h3><p>物質名・CAS 番号・含有率（範囲も可）。SDS の本文を貼ると成分表の下書きが入ります（AI なしの読み取りと、AI の下書き〔任意〕）。保存するのは人です。</p></div>
  <div class="card"><span class="tag">法令の一覧との照合</span><h3>リスクアセスメント対象物</h3><p>成分の CAS 番号・名称が、ラベル表示・SDS 交付等の義務対象物質の一覧に載っているかだけを見て、出どころと版を表示します。令和9年・10年に一覧に入る物も分かります。</p></div>
  <div class="card"><span class="tag">リスクアセスメントの記録</span><h3>いつ・だれが・何に・どんな措置</h3><p>対象の作業・製品・実施日・実施者・方法（使った手法の名前）・結果・措置と担当と期限・次回の見直し日。記録の書式を印刷できます。リスクの数値は計算しません。</p></div>
  <div class="card"><span class="tag">期限と一覧</span><h3>見直し・措置・古い SDS</h3><p>見直し日が近い記録、期限が近い措置、改訂から年数がたった SDS、一覧に載っている成分を含む製品（記録の有無つき）を一覧に。CSV・印刷。</p></div>
  <div class="card"><span class="tag">選任の記録</span><h3>化学物質管理者・保護具着用管理責任者</h3><p>事業場ごとに氏名・選任日・周知・交代の履歴を残し、記録の保存期間の目安（条文で確かめた年数）を表示します。Claude などの AI から読む窓口（MCP）つき。</p></div>
</div></section>

<section><h2>化学物質管理者の事務と条文</h2>
<div class="scroll-x"><table><tr><th>事務</th><th>決まり（労働安全衛生規則）</th><th>このシステム</th></tr>
<tr><td>化学物質管理者の選任</td><td>リスクアセスメント対象物を製造・取り扱う事業場ごと。事由の発生から14日以内・氏名の周知（第12条の5）</td><td>選任の記録・事由の日からの日数・交代の履歴</td></tr>
<tr><td>保護具着用管理責任者の選任</td><td>保護具を使用させるとき。14日以内・氏名の周知（第12条の6）</td><td>同じ画面で記録</td></tr>
<tr><td>リスクアセスメントの時期</td><td>原材料の新規採用・変更、作業方法の新規採用・変更、危険性又は有害性等の変化（第34条の2の7）</td><td>記録ごとにきっかけを選ぶ・次回の見直し日</td></tr>
<tr><td>結果の記録・保存・周知</td><td>対象物の名称・業務の内容・結果・措置の内容。次のリスクアセスメントまで（3年以内に次を行ったときは3年間）（第34条の2の8）</td><td>記録の書式の印刷・保存の目安・周知の方法と日</td></tr>
</table></div>
<p class="hint">条文は e-Gov 法令検索（<a href="<?= e(KK_EGOV_SOKU_URL) ?>" target="_blank" rel="noopener">労働安全衛生規則</a>）で確かめて写しています。目安です。最終判断は化学物質管理者が行います。</p>
</section>

<section><h2>同梱の一覧と、CAS 番号の取り込み</h2>
<div class="grid2">
  <div class="card rule"><h3>同梱：法令の番号と名称</h3><p>安衛令 別表第3 第1号（<?= $C['R3'] ?>）・別表第9（<?= $C['R9'] ?>）、安衛則 別表第2（<?= number_format($C['S2']) ?>。うち令和9年4月から <?= $C['S2_2027'] ?>・令和10年4月から <?= $C['S2_2028'] ?>）を e-Gov 法令API から取り、厚生労働省の一覧と番号・名称を突き合わせて同梱しています。</p></div>
  <div class="card rule"><h3>CAS 番号：厚生労働省の一覧を取り込む</h3><p>CAS 登録番号は再配布に CAS の許可が要るため同梱していません。厚生労働省が公開している義務対象物質の Excel を画面から取り込むと、CAS 番号でも照合できます（内訳の行〔ニッケル／ニッケル化合物など〕も入ります）。</p></div>
</div></section>

<section><h2>使い方</h2><div class="steps">
  <div class="card"><h3>化学品と SDS を登録する</h3><p>SDS の PDF を添付し、本文を貼って成分の下書きを作り、確かめて保存します。法令の一覧に載っている成分に札が付きます。</p></div>
  <div class="card"><h3>リスクアセスメントを記録する</h3><p>対象の作業と製品を選び、実施日・実施者・方法・結果・措置と担当・期限・次回の見直し日を入れて印刷します。</p></div>
  <div class="card"><h3>期限の一覧で追う</h3><p>見直し日・措置の期限・古い SDS・記録が無い製品を一覧で見て、CSV や印刷で共有します。</p></div>
</div></section>

<section><h2>できないこと</h2><div class="grid2">
  <div class="card rule"><h3>判定・計算はしません</h3><p>物質の性質・有害性の説明、分類の判定、リスクの見積もりの数値の計算はしません。照合は一覧に載っているかを見るだけの目安で、最終判断は化学物質管理者が行います。</p></div>
  <div class="card rule"><h3>CAS の一覧は同梱しません</h3><p>CAS 番号で照合するには、厚生労働省の一覧（Excel）を取り込みます。「〜及びその化合物」のようにまとめた名前の物は CAS では当たらないので、SDS と一覧で確かめ、番号を選んでおけます。</p></div>
</div></section>

<section><h2>よくあるご質問</h2>
<?php foreach ($faq as $q): ?><details><summary><?= e($q[0]) ?></summary><p><?= e($q[1]) ?></p></details>
<?php endforeach; ?>
</section>

<section><div class="card" style="text-align:center"><h2 style="margin-bottom:6px">自社の事業場で使いたい方へ</h2>
<p>PHP が動く社内のサーバーやレンタルサーバーに置くだけで動くシステムです。ソースコードごとお渡しするので、月額はかかりません。今の化学品の一覧（Excel など）や SDS の取り込み、自社の記録の書式に合わせた印刷、設置までご相談いただけます。</p>
<p class="btns" style="justify-content:center;margin-top:12px"><?php if ($kapp !== ''): ?><a class="btn" href="https://kappstore.exbridge.jp/app.php?id=<?= e($kapp) ?>#ref=kkagaku-demo">導入版を見る</a><?php endif; ?><a class="btn ghost" href="https://exbridge.jp/contact.php?ref=kkagaku-demo&amp;subject=<?= rawurlencode('「Kurage 化学物質管理台帳」の導入について') ?>#form">導入について相談する</a></p></div></section>
</main>
<footer><a href="https://proto.exbridge.jp/">デモ一覧</a>　｜　<a href="https://exbridge.jp/">株式会社エクスブリッジ</a>
<p style="margin:6px 0">これはデモです。デモの会社と製品は架空の見本です。</p><script src="https://kurage.exbridge.jp/partner-bar.js" defer></script></footer>
<script>document.querySelectorAll("[data-copy]").forEach(function(b){b.onclick=function(){var t=b.dataset.copy,ok=b.parentNode.querySelector(".ok");function done(){if(ok){ok.hidden=false;setTimeout(function(){ok.hidden=true},2500)}}
if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(t).then(done)}else{var a=document.createElement("textarea");a.value=t;document.body.appendChild(a);a.select();document.execCommand("copy");a.remove();done()}}});</script>
</body></html>
