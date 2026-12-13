<?php
declare(strict_types=1);

const BOARDS = [
    'BSL' => 'https://www.bluescope.com/our-company/who-we-are/our-leadership',
    'CPU' => 'https://www.computershare.com/corporate/about-us/board-of-directors',
];

function issuerApi(string $ticker): string {
    return "https://asx.api.markitdigital.com/asx-research/1.0/companies/$ticker/header";
}

function documentBody(string $url): string {
    $body = '';
    $client = curl_init($url);
    curl_setopt_array($client, [
        CURLOPT_USERAGENT => 'OldBoyzClub/1.0 (+https://github.com/efrgdgr0024345/old-boyz-club)',
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_ENCODING => '', CURLOPT_WRITEFUNCTION => static function ($handle, $chunk) use (&$body) {
            if (strlen($body) + strlen($chunk) > 5000000) return 0;
            $body .= $chunk;
            return strlen($chunk);
        },
    ]);
    if (!curl_exec($client) || curl_getinfo($client, CURLINFO_RESPONSE_CODE) !== 200) {
        throw new RuntimeException('Source unavailable '.curl_getinfo($client, CURLINFO_RESPONSE_CODE).' at '.parse_url($url, PHP_URL_HOST));
    }
    return $body;
}

function directors(string $ticker, string $html): array {
    $doc = new DOMDocument();
    $doc->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($doc);
    $rows = [];
    $clean = static fn($text) => trim(preg_replace('/\s+/u', ' ', $text));
    $add = static function ($name, $role) use (&$rows, $clean) {
        $name = $clean($name);
        $role = $clean($role);
        if (!$name || isset($rows[$name]) || strlen($name)>90 || strlen($role)>130 || !preg_match('/chair|director|CEO|chief executive/i', $role)) {
            throw new RuntimeException('Invalid board entry '.substr($name.' '.$role,0,160));
        }
        $rows[$name] = $role;
    };
    if ($ticker === 'BSL') {
        $inBoard = false;
        foreach ($xpath->query('//h2|//h4') as $node) {
            $label = strtolower($clean($node->textContent));
            if (!$rows && $label === 'our board of directors') $inBoard = true;
            if ($inBoard && $node->tagName === 'h2' && $rows) {
                $inBoard = false;
                break;
            }
            if ($inBoard && $node->tagName === 'h4') {
                $role = $xpath->evaluate('string(following::div[@class="bs-profilelisting__card--desc"][1])', $node);
                $add($node->textContent, $role);
            }
        }
        if ($inBoard) throw new RuntimeException('Missing executive boundary');
    } else {
        if (strtolower($clean($xpath->evaluate('string(//h1)'))) !== 'board of directors') {
            throw new RuntimeException('Unexpected company page');
        }
        foreach ($xpath->query('//h3') as $node) {
            $role = $xpath->evaluate('string(following::text()[normalize-space()][1])', $node);
            $add($node->textContent, $role);
        }
    }
    if (count($rows) < 5 || count($rows) > 20 || !preg_grep('/chair/i', $rows) ||
        !preg_grep('/CEO|chief executive/i', $rows)) {
        throw new RuntimeException("Incomplete $ticker board");
    }
    return $rows;
}

function collectBoards(): array {
    $boards = [];
    foreach (BOARDS as $symbol => $url) {
        if ($boards) sleep(1);
        $issuer = json_decode(documentBody(issuerApi($symbol)), true, 32, JSON_THROW_ON_ERROR)['data'];
        if (($issuer['symbol'] ?? '') !== $symbol || empty($issuer['displayName'])) {
            throw new RuntimeException('Issuer lookup failed');
        }
        sleep(1);
        $html = documentBody($url);
        $boards[$symbol] = [
            'company' => $issuer['displayName'], 'directors' => directors($symbol, $html),
            'checked' => gmdate('c'), 'sha256' => hash('sha256', $html),
        ];
    }
    return $boards;
}

if (PHP_SAPI === 'cli' && ($argv[1] ?? '') === '--boards') {
    echo json_encode(collectBoards(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
    return;
}

function validBoards(array $cards): bool {
    if (array_keys($cards) !== array_keys(BOARDS)) return false;
    foreach ($cards as $card) {
        if (empty($card['company']) || !is_array($card['directors'] ?? null) || count($card['directors']) < 4 ||
            !strtotime($card['checked'] ?? '') || !preg_match('/^[0-9a-f]{64}$/D', $card['sha256'] ?? '')) return false;
    }
    return true;
}

function e(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

$snapshot = json_decode(file_get_contents(__DIR__.'/../snapshot.json'), true, 512, JSON_THROW_ON_ERROR);
$boards = [];
foreach ($snapshot as $item) {
    if (isset($item['ticker'])) $boards[$item['ticker']] = $item['board'];
}
$hosted = defined('OBC_DIRECTORY');
$notice = '';
if ($hosted) {
    $cache = $home.'/boards.json';
    if (is_file($cache)) {
        $cached = ObcInstaller::readJson($cache);
        if (validBoards($cached) && min(array_column($cached,'checked')) > min(array_column($boards,'checked'))) {
            $boards = $cached;
        }
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!is_string($_POST['refresh'] ?? null) || !hash_equals($pinAccess['csrf'], $_POST['refresh'])) {
            http_response_code(403);
            exit('Please reload the directory.');
        }
        $lock = fopen($home.'/refresh.lock', 'c+');
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB) || time() - (int)stream_get_contents($lock) < 300) {
                $notice = 'Refresh is limited to once every five minutes. Showing the last saved boards.';
            } else {
                rewind($lock);
                fwrite($lock, (string)time());
                fflush($lock);
                $fresh = collectBoards();
                if (!validBoards($fresh)) throw new RuntimeException('Incomplete boards');
                ObcInstaller::jsonFile($cache, $fresh);
                $boards = $fresh;
                $notice = 'Both boards refreshed from company documents.';
            }
        } catch (Throwable $error) {
            error_log('Board refresh failed: '.$error->getMessage());
            $notice = 'The refresh could not be verified. Both saved boards are unchanged.';
        } finally {
            fclose($lock);
        }
    }
}
if (!isset($_GET['archive'])):
?>
<!doctype html>
<html lang="en-AU">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Board cards · Old Boyz Club</title>
<style<?=isset($styleNonce) ? ' nonce="'.e($styleNonce).'"' : ''?>>
*{box-sizing:border-box}body{margin:0;color:#192f35;background:#f6f5ef;font:16px/1.45 system-ui}
header,main{max-width:1130px;margin:auto;padding:0 24px}
header,nav,.intro,.foot,.row,.line,.actions{display:flex;justify-content:space-between;align-items:center;gap:14px;flex-wrap:wrap}
header{padding-block:21px;border-bottom:1px solid #cdd3ca}header b{font:700 21px Georgia;letter-spacing:-.7px}
a{color:inherit;text-underline-offset:4px}nav,.actions,.foot,button,summary{font-size:14px}
nav a{text-decoration:none}nav a:hover{text-decoration:underline}
.intro{margin:40px 0 26px}h1,h2,p{margin:0}h1{font:normal clamp(40px,5vw,62px)/1.1 Georgia;letter-spacing:-2px}
p{color:#546468;margin-top:9px}.grid{display:grid;grid-template-columns:1fr 1fr;gap:24px}
article{background:white;box-shadow:0 5px 18px #14323109;border-radius:18px;border:1px solid #d6dad1;overflow:hidden;display:flex;flex-direction:column;--ink:#164d60;--accent:#adede9}
article+article{--ink:#57364e;--accent:#ffcf98}
.top{background:var(--ink);color:white;position:relative;overflow:hidden;padding:23px 26px}
svg{position:absolute;right:0;bottom:0;color:var(--accent);width:38%;opacity:.55}
small{font:600 12px ui-monospace,monospace;text-transform:uppercase;letter-spacing:1px}
.top small{color:var(--accent)}h2{font:normal 36px Georgia;letter-spacing:-1px;margin-top:20px;position:relative}
.list{padding:8px 24px 14px;flex:1}.row{gap:2px 16px;min-height:50px;border-bottom:1px solid #edf0ed;padding:9px 0}
.row:last-child{border:0}.row b{font-weight:560;font-size:15px}.row span{color:#53636a;font-size:13px}
.row:first-child span{background:#ecf1e6;color:#315349;border-radius:6px;padding:3px 8px}
.foot{margin:0 24px;padding:16px 0;border-top:1px solid #d6dad1;font-size:13px;color:#43565b}
button,summary{border:1px solid #c5ccc6;background:white;color:#192f35;border-radius:9px;padding:10px 15px;cursor:pointer;font-weight:600}
summary{display:inline-block}button:hover,summary:hover{background:#e6ece5}
details{margin:0 24px 14px}details[open]~.list{display:none}details[open]{flex:1}
details:not([open]){order:2}.foot{order:3}details[open] summary{margin-top:20px}
details[open] .more,details:not([open]) .back{display:none}
details p{margin:18px 0}code{overflow-wrap:anywhere;font-size:12px}
main>p{margin-bottom:30px}aside{font-size:14px;margin:22px 0 50px;color:#53636a}
@media(max-width:825px){.grid{grid-template-columns:1fr}.intro{margin:24px 0}header,main{padding-inline:14px}.row{min-height:48px}.top{padding:20px}h2{font-size:31px}.list{padding-inline:18px}}
</style>
<header><b>Old Boyz Club</b><nav><a href="?archive=1">2024 archive</a>
<?php if ($hosted): ?><a href="?installer=1">Updates</a><a href="?pin=manage">Lock</a><?php endif ?>
</nav></header>
<main>
<div class="intro"><div><h1>Board cards</h1><p>Australia &nbsp; / &nbsp; <?=count($boards)?> companies &nbsp; / &nbsp; <?=array_sum(array_map('count',array_column($boards,'directors')))?> board seats</p></div>
<?php if ($hosted): ?><form method="post"><input type="hidden" name="refresh" value="<?=e($pinAccess['csrf'])?>"><button>↻ Refresh boards</button></form><?php endif ?>
</div>
<?php if ($notice): ?><p role="status"><?=e($notice)?></p><?php endif ?>
<div class="grid">
<?php foreach ($boards as $ticker => $board):
    $steel = $ticker === 'BSL';
    $checked = gmdate('j M Y', strtotime($board['checked']));
?>
<article>
<div class="top">
<svg viewBox="0 0 180 120" fill="none" stroke="currentColor" aria-hidden="true">
<?php for ($i=0;$i<13;$i++): ?>
<path transform="translate(<?=$i*5?> <?=$i*2?>)" d="<?=$steel ? 'M 0 115 L 60 20 L 130 115 M 30 68 H 95' : 'M 0 110 C 40 110 35 25 85 25 S 130 110 185 110'?>"/>
<?php endfor ?>
</svg>
<small>ASX · <?=e($ticker)?> &nbsp; / &nbsp; <?=$steel?'Steel':'Share registry'?></small>
<h2><?=$steel?'BlueScope Steel':'Computershare'?></h2>
</div>
<details>
<summary><span class="more">↻ Flip to sources</span><span class="back">↻ Back to directors</span></summary>
<p><strong><?=e($board['company'])?></strong></p>
<p><a href="<?=e(issuerApi($ticker))?>">ASX company record ↗</a></p>
<p><a href="<?=e(BOARDS[$ticker])?>">Official board document ↗</a></p>
<p>Retrieved <?=e(gmdate('j M Y, H:i',strtotime($board['checked'])))?> UTC</p>
<p>Document SHA-256<br><code><?=e($board['sha256'])?></code></p>
</details>
<div class="list">
<?php foreach ($board['directors'] as $person => $role): ?>
<div class="row"><b><?=e($person)?></b><span><?=e($role)?></span></div>
<?php endforeach ?>
</div>
<div class="foot"><strong><?=count($board['directors'])?> directors</strong><a href="<?=e(BOARDS[$ticker])?>">Checked <?=e($checked)?> ↗</a></div>
</article>
<?php endforeach ?>
</div>
<aside>Each card shows the board listed by the company on the date shown. Membership may have changed since then.</aside>
</main></html>
<?php
return;
endif;
unset($boards);

$path = __DIR__.'/profiles.json';
$profiles = json_decode(file_get_contents(is_file($path) ? $path : __DIR__.'/../snapshot.json'), true, 512, JSON_THROW_ON_ERROR);
$profiles = array_filter($profiles, fn($p) => !isset($p['ticker']));
$companies = array_unique(array_column($profiles, 'company'));
$q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$company = $_GET['company'] ?? '';
$visible = array_filter($profiles, fn($p) =>
    (!$company || $company === $p['company']) &&
    stripos(implode(' ', [$p['name'], $p['company'], $p['role'], $p['detail'], $p['snippet'] ?? '']), $q) !== false);

?>
<!doctype html>
<html lang="en-AU">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Old Boyz Club · Board directory</title>
<style<?=isset($styleNonce) ? ' nonce="'.e($styleNonce).'"' : ''?>>
*{box-sizing:border-box}body{margin:0;background:#f6f4ec;color:#152e29;font:16px/1.5 system-ui}
main,header div{max-width:1160px;margin:auto;padding:24px}header{background:#12382f;color:#fff}
header a{color:white}header div,form,footer{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px}
small,header b{font:600 12px monospace;letter-spacing:1px;text-transform:uppercase}
h1,h2{font:normal clamp(42px,6vw,76px)/1.1 Georgia;margin:24px 0 12px;letter-spacing:-.04em}
h2{font-size:31px;margin-top:16px}input,select,button{font:inherit;padding:12px;border:1px solid #869991;border-radius:5px;max-width:100%}
input{flex:1 1 280px}button{background:#19493a;color:white;padding-inline:28px;cursor:pointer}
form{margin:28px 0}section{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,325px),1fr));gap:18px;margin-top:16px}
article{padding:24px;background:white;border-top:3px solid #28725d;display:flex;flex-direction:column}
article small,a{color:#206450}article p{margin:0 0 16px}details{margin:0 0 18px;font-size:15px}summary{cursor:pointer}
footer{margin-top:auto;border-top:1px solid #ddd;padding-top:14px;font-size:14px}a{overflow-wrap:anywhere}
</style>
<header><div><a href="?">← Board cards</a><small>Australia &nbsp; / &nbsp; FY 2024</small>
<?php if (defined('OBC_DIRECTORY')): ?>
<a href="?installer=1">Updates</a><a href="?pin=manage">Lock directory</a>
<?php endif ?>
</div></header>
<main>
<h1>Board directory</h1>
Historical appointments from three annual reports. Roles may have changed since publication.
<form><input type="hidden" name="archive" value="1">
<input name="q" value="<?=e($q)?>" aria-label="Search profiles" placeholder="Search by name, company or role">
<select name="company" aria-label="Company"><option value="">All companies</option>
<?php foreach ($companies as $c): ?><option <?=$c === $company ? 'selected' : ''?>><?=e($c)?></option><?php endforeach ?>
</select><button>Search</button><a href="?archive=1">Reset</a>
</form>
<small><?=count($visible)?> of <?=count($profiles)?> profiles</small>
<section>
<?php foreach ($visible as $p): ?>
<article>
<small><?=e($p['company'])?></small>
<h2><?=e($p['name'])?></h2>
<p><?=e($p['role'])?></p>
<p>Appointed <?=e($p['appointed'])?><br><?=e($p['detail'])?></p>
<?php if (isset($p['snippet'])): ?><details><summary>Experience</summary><?=e($p['snippet'])?></details><?php endif ?>
<?php foreach ($p['mentions'] ?? [] as $m): ?>
<details><summary>Possible SEC mention · <?=e($m['filed'])?></summary><?=e($m['excerpt'])?> <a href="<?=e($m['url'])?>">Read filing</a></details>
<?php endforeach ?>
<footer>PDF page <?=(int)$p['page']?><a href="<?=e($p['source'])?>">2024 report ↗</a></footer>
</article>
<?php endforeach ?>
</section>
</main>
</html>
