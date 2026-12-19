<?php
declare(strict_types=1);

function pageStart(string $title,string $nonce): void {
    $GLOBALS["uiNonce"] = $nonce;
?>
<!doctype html>
<html lang="en-AU">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?=e($title)?> · Financial Ties</title>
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
.subnav{display:flex;flex-wrap:wrap;gap:16px;margin-top:12px;font-size:14px}
.lede{max-width:68ch;margin:8px 0 28px;color:#3a3a3c}
.sheet{background:#fff;border-radius:16px;padding:22px 24px;margin:0 0 16px;box-shadow:0 10px 28px #1c1c1e14}
.sheet h2{margin:0 0 6px}.sheet p{margin:8px 0 12px}
.kicker{margin:0 0 8px;font:600 12px/1.3 system-ui;letter-spacing:.08em;text-transform:uppercase;color:var(--muted)}
button.quiet,button.danger{background:#fff;color:var(--ink);border-color:#d8d8de}
button.quiet:hover{background:#f2f2f7}
button.danger{color:#9f2d20}button.danger:hover{background:#fff5f4}
label.field{display:grid;gap:6px;margin:0 0 14px;font:600 13px/1.3 system-ui;color:#3a3a3c}
label.field input{width:100%;min-height:44px;padding:10px 12px;font:400 16px/1.4 system-ui;color:var(--ink)}
.actions{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-top:4px}
table.board{width:100%;border-collapse:collapse;background:#fff;border-radius:16px;overflow:hidden;box-shadow:0 10px 28px #1c1c1e14}
table.board th,table.board td{text-align:left;padding:12px 14px;border-bottom:1px solid var(--line);vertical-align:top;font-size:14px}
table.board th{font-size:12px;letter-spacing:.04em;text-transform:uppercase;color:var(--muted);font-weight:600}
table.board tr:last-child td{border-bottom:0}
pre.sample{white-space:pre-wrap;overflow:auto;margin:0;background:#1c1c1e;color:#f5f5f7;border-radius:12px;padding:16px;font:13px/1.5 ui-monospace,monospace}
.pair{display:grid;grid-template-columns:1fr 1fr;gap:16px}
ol.steps{margin:8px 0 0;padding-left:1.2em}ol.steps li{margin:8px 0}
.person{display:flex;justify-content:space-between;gap:12px;align-items:center;padding:12px 0;border-top:1px solid var(--line)}
.person:first-child{border-top:0}
@media(max-width:800px){.pair{grid-template-columns:1fr}.sheet{padding:18px 16px}}

<?php
}

function glyph(string $name): string {
    $paths = [
        'home'=>'M3 10l9-8 9 8v11h-7v-7h-4v7H3Z',
        'network'=>'M9 5a3 3 0 1 0 6 0 3 3 0 1 0-6 0M2 18a3 3 0 1 0 6 0 3 3 0 1 0-6 0M16 18a3 3 0 1 0 6 0 3 3 0 1 0-6 0M12 8v4H5v3m7-3h7v3',
        'companies'=>'M5 21V3h11v18M3 21h18V9h-5M9 7h3m-3 4h3m-3 4h3m-2 6v-3',
        'people'=>'M5 8a4 4 0 1 0 8 0 4 4 0 1 0-8 0M2 21a7 7 0 0 1 14 0M16 4a4 4 0 0 1 0 8m1 2q5 1 5 7',
        'evidence'=>'M5 2h9l5 5v15H5ZM14 2v6h5M9 12h6m-6 4h5',
        'method'=>'M12 6Q8 3 2 4v15q6-1 10 2 4-3 10-2V4q-6-1-10 2v15',
        'workspace'=>'M3 7h18v14H3ZM8 7V3h8v4M3 12q9 4 18 0m-9 0v4',
        'search'=>'M18 10a7.5 7.5 0 1 0-15 0 7.5 7.5 0 1 0 15 0m-2 6 5 5',
        'arrow'=>'M3 12h17m-7-7 7 7-7 7','next'=>'m9 6 6 6-6 6',
        'menu'=>'M3 5h18M3 12h18M3 19h18','lock'=>'M5 10h14v11H5ZM8 10V7a4 4 0 1 1 8 0v3m-4 4v3',
        'data'=>'M3 6a9 4 0 1 0 18 0 9 4 0 1 0-18 0v12a9 4 0 0 0 18 0V6M3 12a9 4 0 0 0 18 0',
        'copy'=>'M8 8h12v13H8ZM16 8V3H3v13h5',
        'refresh'=>'M20 11a8 8 0 1 0-2 6M20 4v7h-7',
        'start'=>'M6 4v16l13-8Z','stop'=>'M5 5h14v14H5Z',
        'clock'=>'M21 12a9 9 0 1 0-18 0 9 9 0 1 0 18 0M12 7v5l3 2',
        'checked'=>'M21 12a9 9 0 1 0-18 0 9 9 0 1 0 18 0M8 12l3 3 5-6',
        'discarded'=>'M21 12a9 9 0 1 0-18 0 9 9 0 1 0 18 0M9 9l6 6m0-6-6 6',
        'agent'=>'M5 7h14a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V9a2 2 0 0 1 2-2ZM12 7V3m-2 0h4M9 12v2m6-2v2M1 12v3m22-3v3',
        'compare'=>'m2 7 10-5 10 5-10 5ZM2 12l10 5 10-5M2 17l10 5 10-5',
    ];
    return '<svg class="ico" viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linejoin="round" stroke-linecap="round"><path d="'.$paths[$name].'"/></svg>';
}

function pageNav(string $active, array $scenario=[]): void {
    $workspace=['workspace'=>'Progress','crawler'=>'Collection','documents'=>'Documents','review'=>'Review','agents'=>'Agents','host'=>'Host'];
    if (defined('OBC_DIRECTORY')) $workspace['installer']='Updates';
    $selected=isset($workspace[$active])?'workspace':match($active){
        'cards'=>'companies','archive','stats'=>'evidence',default=>$active
    };
    $tabs=['home'=>'Overview','network'=>'Network','companies'=>'Companies','people'=>'People','evidence'=>'Evidence & coverage','method'=>'Method','workspace'=>'Workspace'];
    $query=is_string($_GET['q']??null)?$_GET['q']:'';
?>
/* UI CSS */
</style>
<body class="app <?=e($active)?>">
<a href="#content" class="skip">Skip to content</a>
<input type="checkbox" id="rail-toggle" aria-label="Navigation menu">
<label for="rail-toggle" class="scrim" aria-label="Close navigation"></label>
<div class="rail">
<label for="rail-toggle" class="rail-close">Close ×</label>
<a class="word" href="?overview=1"><img alt="" src="data:image/webp;base64,SMALLART">Financial Ties</a>
<div class="tagline">Australian board connections</div>
<nav aria-label="Main">
<?php foreach ($tabs as $key=>$label):
    $params = $key==='home'?['overview'=>1]:[$key=>1];
    if (in_array($key,['network','method'],true)) $params += $scenario;
?>
<a href="?<?=e(http_build_query($params))?>"<?=$key===$selected?' aria-current="page"':''?>><?=glyph($key)?><?=$label?></a>
<?php endforeach ?>
</nav>
</div>
<header class="appbar">
<label for="rail-toggle" class="menu"><?=glyph('menu')?></label>
<a href="?overview=1" class="compact"><img alt="" src="data:image/webp;base64,SMALLART">Financial Ties</a>
<?php if ($active!=='agents'): ?>
<form class="finder" role="search" method="get">
<?=glyph('search')?><input id="find" type="search" name="q" autocomplete="off" aria-label="Search a person, company or ASX code" placeholder="Search a person, company or ASX code" value="<?=e($query)?>">
<div id="matches" hidden></div>
</form>
<details class="scope"><summary><?=glyph('data')?><?=$active==='crawler'?'Collection pilot':'Partial coverage'?> ⌄</summary>
<div><b>Reviewed reports &amp; dated snapshots</b><p>Board observations and separately sourced relationships. Open a profile to check its dates and evidence. The IOZ pilot is separate.</p><a href="?evidence=1">View coverage →</a></div></details>
<?php else: ?><span class="workspace-label"><?=glyph('workspace')?> Workspace</span><?php endif ?>
<?php if (defined('OBC_DIRECTORY') || defined('FT_LOCAL_AUTH')): ?><a class="locking" href="?pin=manage"><?=glyph('lock')?> Lock</a><?php endif ?>
</header>
<div id="content" tabindex="-1"></div>
<?php if ($selected==='workspace'): ?>
<div class="worktabs"><?php foreach ($workspace as $key=>$label): ?>
<a href="?<?=$key?>=1" <?=$key===$active?'aria-current="page"':''?>><?=$label?></a>
<?php endforeach ?></div>
<?php endif ?>
<script nonce="<?=e($GLOBALS['uiNonce'])?>">
/* UI JS */
</script>
<?php
}

function pageEnd(): void {
    echo '<footer class="colophon">Financial Ties &nbsp; / &nbsp; Australian board connections</footer></body>';
}

function refreshButton(string $token, string $label): void {
?>
<form id="refresh" data-job method="post"><input type="hidden" name="refresh" value="<?=e($token)?>"><button <?=PilotPace::outsideHours()?'disabled':''?>><?=e($label)?></button></form>
<?php if ($why=PilotPace::outsideHours()): ?><p><?=e($why)?></p><?php endif ?>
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
