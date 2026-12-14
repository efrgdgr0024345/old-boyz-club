<?php
declare(strict_types=1);

function pageStart(string $title,string $nonce): void {
?>
<!doctype html>
<html lang="en-AU">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?=e($title)?> · Old Boyz Club</title>
<style nonce="<?=e($nonce)?>">
#activity{padding:18px;background:#fff;border-radius:12px;margin:0 0 22px;box-shadow:0 10px 28px #1c1c1e14}#activity ol{padding-left:22px;font-size:14px;margin-bottom:0}#activity progress{width:100%;accent-color:#007aff}
:root{--ink:#1c1c1e;--teal:#1c1c1e;--line:#e5e5ea;--muted:#8e8e93;--paper:#f2f2f7;--action:#007aff;--radius:12px}
*{box-sizing:border-box}
html{scrollbar-gutter:stable;scroll-padding-top:16px}
body{max-width:1240px;margin:auto;padding:0 22px 48px;background:var(--paper);color:var(--ink);font:17px/1.45 Inter,Helvetica,system-ui}
a{color:var(--action);text-underline-offset:4px}
a:hover{text-decoration:underline}
:focus-visible{outline:3px solid var(--action);outline-offset:3px}
h1{font:700 clamp(32px,5vw,40px)/1.15 Inter,Helvetica,system-ui;letter-spacing:-.03em;margin:0}
h2{font:700 22px/1.2 Inter,Helvetica,system-ui;letter-spacing:-.02em}
button,input,select{font:inherit;border-radius:12px;padding:10px 14px;border:1px solid var(--line);max-width:100%;background:white;color:var(--ink)}
button{cursor:pointer;background:var(--ink);border-color:var(--ink);color:white;font-weight:600;font-size:15px}
button:hover{background:#3a3a3c}button:disabled{opacity:.6;cursor:wait}
summary{cursor:pointer}
.site{display:flex;align-items:center;justify-content:space-between;gap:16px;padding:18px 0;border-bottom:1px solid var(--line);margin-bottom:32px}
.site a{display:block;text-decoration:none;color:var(--teal);white-space:nowrap}
.site .brand{font:600 15px Inter,Helvetica,system-ui;letter-spacing:-.02em;color:var(--muted)}
.site nav,.site .account{display:flex;align-items:center;gap:2px;font:500 14px/1.4 system-ui}
.site nav a,.site .account a{padding:11px 10px;border-radius:9px;text-align:center}
.site a:hover{background:#e5e5ea}
.site nav a[aria-current=page]{background:var(--ink);color:white}
.site .account a{font-size:13px;color:var(--muted)}
.subnav{display:flex;flex-wrap:wrap;gap:16px;margin-top:12px;font-size:14px}
@media(max-width:1190px){.site{flex-wrap:wrap;gap:12px}.site nav{order:3;width:100%;justify-content:space-between}}
@media(max-width:890px){body{padding-inline:14px}.site{margin-bottom:22px;padding:12px 0}.site nav{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));font-size:13px;gap:4px}.site nav a{padding:10px 2px;white-space:normal;display:grid;place-items:center;height:100%;background:#e5e5ea;overflow-wrap:anywhere}.site nav a:last-child{grid-column:span 2}.site .account a{padding:10px 6px}.site .brand{font-size:15px}}
<?php
}

function pageNav(string $active, array $scenario=[]): void {
    $tabs = ['cards'=>'Board cards','network'=>'Board network','crawler'=>'Crawler','documents'=>'Documents',
        'archive'=>'2024 archive','stats'=>'Stats','method'=>'How PageRank works'];
?>
</style>
<header class="site"><a class="brand" href="?">Old Boyz Club</a>
<nav aria-label="Main">
<?php foreach ($tabs as $key=>$label):
    $query = $key==='cards' ? [] : [$key=>1];
    if (in_array($key,['network','method'],true)) $query += $scenario;
?>
<a href="?<?=e(http_build_query($query))?>"<?=$key===$active?' aria-current="page"':''?>><?=$label?></a>
<?php endforeach ?>
</nav>
<?php if (defined('OBC_DIRECTORY')): ?><div class="account"><a href="?host=1"<?=$active==='host'?' aria-current="page"':''?>>Host</a><a href="?installer=1">Updates</a><a href="?pin=manage">Lock</a></div><?php endif ?>
</header>
<?php
}

function refreshButton(string $token, string $label): void {
?>
<form id="refresh" data-job method="post"><input type="hidden" name="refresh" value="<?=e($token)?>"><button><?=e($label)?></button></form>
<?php
}

function activityPanel(string $styleNonce,string $notice,array $steps): void {
?>
<section id="activity" <?=$notice ? '' : 'hidden'?>>
<strong role="status"><?=e($notice)?></strong> <span></span>
<progress max="5" value="0" hidden aria-label="Refresh progress"></progress>
<ol><?php foreach ($steps as $step): ?><li><?=e($step)?></li><?php endforeach ?></ol>
</section>
<script nonce="<?=e($styleNonce)?>">
const log = document.querySelector('#activity');
if (window.fetch && window.ReadableStream && window.TextDecoder) document.addEventListener('submit', async event => {
    const form = event.target;
    if (!form.matches('[data-job]')) return;
    event.preventDefault();
    const bar = log.querySelector('progress');
    if (log.dataset.busy) return;
    log.dataset.busy = '1';
    log.hidden = false;
    log.scrollIntoView({block:'nearest'});
    const buttons = document.querySelectorAll('[data-job] button');
    buttons.forEach(b=>b.disabled=true);
    const text = log.querySelector('strong'), clock = log.querySelector('span'), list = log.querySelector('ol');
    list.replaceChildren();
    log.hidden = bar.hidden = false;
    bar.value = 0;
    text.textContent = 'Starting task…';
    const start = Date.now();
    const timer = setInterval(()=>clock.textContent = ' · '+Math.floor((Date.now()-start)/1000)+'s elapsed',1000);
    try {
        const response = await fetch(form.elements.report ? '?documents=1&progress=1' : '?progress=1',{method:'POST',body:new FormData(form)});
        if (!response.headers.get('content-type')?.includes('application/x-ndjson')) {
            text.textContent = 'Task unavailable. Reload to check your PIN session and saved results.';
            return;
        }
        const reader = response.body.getReader(), decoder = new TextDecoder();
        let buffer = '';
        while (true) {
            const part = await reader.read();
            if (part.done) throw Error();
            buffer += decoder.decode(part.value,{stream:true});
            const lines = buffer.split('\n');
            buffer = lines.pop();
            for (const line of lines) {
                const update = JSON.parse(line);
                if (update.notice) {
                    text.textContent = update.notice;
                    if (update.ok) { bar.value = 5; location.replace(location.pathname+(document.querySelector('.doc-panel')?'?documents=1':'')); }
                    return;
                }
                bar.value = update.step-1;
                text.textContent = update.step+' of 5 · '+update.label;
                if (list.children.length < update.step) list.append(document.createElement('li'));
                list.lastElementChild.textContent = update.label;
            }
        }
    } catch {
        text.textContent = 'Progress interrupted. Reload to check the saved result before retrying.';
    } finally {
        clearInterval(timer);
        delete log.dataset.busy;
        buttons.forEach(b=>b.disabled=false);
        bar.hidden = true;
    }
});
</script>
<?php
}
