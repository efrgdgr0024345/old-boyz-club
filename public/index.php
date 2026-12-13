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
$path = __DIR__.'/profiles.json';
$profiles = json_decode(file_get_contents(is_file($path) ? $path : __DIR__.'/../snapshot.json'), true, 512, JSON_THROW_ON_ERROR);
$companies = array_unique(array_column($profiles, 'company'));
$q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$company = $_GET['company'] ?? '';
$visible = array_filter($profiles, fn($p) =>
    (!$company || $company === $p['company']) &&
    stripos(implode(' ', [$p['name'], $p['company'], $p['role'], $p['detail'], $p['snippet'] ?? '']), $q) !== false);
function e(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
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
<header><div><b>Old Boyz Club</b><small>Australia &nbsp; / &nbsp; FY 2024</small>
<?php if (defined('OBC_DIRECTORY')): ?>
<a href="?installer=1">Updates</a><a href="?pin=manage">Lock directory</a>
<?php endif ?>
</div></header>
<main>
<h1>Board directory</h1>
Historical appointments from three annual reports. Roles may have changed since publication.
<form>
<input name="q" value="<?=e($q)?>" aria-label="Search profiles" placeholder="Search by name, company or role">
<select name="company" aria-label="Company"><option value="">All companies</option>
<?php foreach ($companies as $c): ?><option <?=$c === $company ? 'selected' : ''?>><?=e($c)?></option><?php endforeach ?>
</select><button>Search</button><a href="?">Reset</a>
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
