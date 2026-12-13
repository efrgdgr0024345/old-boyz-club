<?php
declare(strict_types=1);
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
