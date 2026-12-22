<?php
declare(strict_types=1);

function pilotGraph(array $jobs): array {
    $rows=[];
    foreach ($jobs as $j) {
        if (!$j['people']) continue;
        foreach (json_decode($j['people'],true,32,JSON_THROW_ON_ERROR) as $name) {
            // No identity joins between issuers from names alone.
            $rows[]=['person_id'=>pilotId($j,$name),'name'=>$name,'company_id'=>$j['symbol'],'company'=>$j['name'],
                'year'=>$j['year'],'appointed'=>'','role'=>'Director · attendance table','detail'=>'Provisional',
                'source'=>$j['pdf'].'#page='.$j['page']];
        }
    }
    $graph=boardGraph($rows,[]);
    return $rows ? rankBoards($graph,boardWeights([],$graph['companies'])) : [];
}

function pilotId(array $job,string $name): string {
    return hash('sha256',$job['symbol']."\0".$name);
}

function pilotStage(string $stage): string {
    return ['ranking'=>'Year-end holdings','search'=>'Annual report search','resolve'=>'PDF link','archive'=>'Stored report','extract'=>'Director extraction'][$stage];
}

function reportGaps(array $job): array {
    if (!$job['people']) return [];
    $facts=json_decode($job['facts']??'{}',true);
    $gaps=[];
    foreach (json_decode($job['people'],true) as $name) {
        $f=$facts[$name]??[];
        $fields=['appointed'=>'appointment','attended'=>'attendance','bio'=>'biography','qualifications'=>'qualifications'];
        if (!empty($f['former'])) $fields['departed']='departure';
        $missing=array_values(array_diff_key($fields,$f));
        if ($missing) $gaps[$name]=$missing;
    }
    return $gaps;
}

function crawlerPage(?string $home,?string $csrf,string $nonce): void {
    if ($home && $csrf && isset($_GET['reader_asset'])) {
        BrowserRead::asset((string)$_GET['reader_asset']);
        return;
    }
    $db=$home && extension_loaded('pdo_sqlite') ? new Pilot($home) : null;
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        if (!$db || !$csrf || !is_string($_POST['csrf'] ?? null) || !hash_equals($csrf,$_POST['csrf'])) {
            http_response_code(403);
            exit('Sign in and reload the crawler.');
        }
        $action=$_POST['task'] ?? '';
        if (in_array($action,['claim_read','read_copy','finish_read','release_read'],true)) {
            BrowserRead::serve($db,$home,$action);
            return;
        }
        if (!in_array($action,['start','pause','step','retry','fetch','finish','reading','process_pdf'],true)) {
            http_response_code(422);
            exit('Unknown action');
        }
        if ($action==='process_pdf') {
            header('Content-Type: application/json');
            header('Cache-Control: no-store');
            try { $result=$db->processNextPdf(); }
            catch (RuntimeException $error) {
                http_response_code(409);
                $result=['continue'=>false,'message'=>$error instanceof PDOException?'Storage unavailable.':$error->getMessage()];
            }
            echo json_encode($result,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
            return;
        }
        if ($action==='reading') {
            $raw=$_POST['reading']??null;
            $result=is_string($raw) && strlen($raw)<=2000000 ? json_decode($raw,true,8) : null;
            if (!is_array($result)) { http_response_code(422); exit('Invalid reading'); }
            try { $db->acceptReading((int)($_POST['year']??0),(int)($_POST['place']??0),$result,($_POST['enrich']??'')==='1'); }
            catch (Throwable $error) { http_response_code(409); exit('Could not match report or read attendance.'); }
            header('Content-Type: application/json');
            exit('{"ok":true}');
        }
        if ($action==='finish') {
            $year=(int)($_POST['year']??0);
            $place=(int)($_POST['place']??0);
            try { $db->finishDocument($year,$place); }
            catch (RuntimeException $ex) { http_response_code(409); exit(e($ex->getMessage())); }
            $symbol=$db->sql('SELECT symbol FROM jobs WHERE year=? AND place=?',[$year,$place])->fetchColumn();
            header('Location: ?crawler=1&ticker='.rawurlencode($symbol).'&period='.$year.'#evidence',true,303);
            return;
        }
        if ($action==='fetch') {
            $year=(int)($_POST['year'] ?? 0);
            $place=(int)($_POST['place'] ?? 0);
            $job=$home ? $db->sql("SELECT * FROM jobs WHERE year=? AND place=? AND object IS NOT NULL AND object!=''",[$year,$place])->fetch() : false;
            $config=$home ? ReportStore::load($home) : null;
            if (!$job || !$config) {
                http_response_code(404);
                exit('That report is not stored.');
            }
            if (!ReportStore::allow($home)) {
                http_response_code(429);
                exit('Wait a minute before another download.');
            }
            header('Cache-Control: no-store');
            header('Referrer-Policy: no-referrer');
            header('Location: '.ReportStore::url($config,$job['object']),true,303);
            return;
        }
        $db->overrideHours=$action==='step' && isset($_GET['tick']) && ($_POST['override_hours']??'')==='1';
        $db->command($action);
        if (isset($_GET['tick'])) {
            header('Content-Type: application/json');
            $stored=$db->nextStored();
            echo json_encode(['state'=>$db->state(),'busy'=>$db->paceNote==='Another worker is active.','delay'=>$stored ? ($stored['remote']?3:0) : 60]);
            return;
        }
        header('Location: ?crawler=1',true,303);
        return;
    }
    header("Content-Security-Policy: default-src 'none'; style-src 'nonce-$nonce'; script-src 'nonce-$nonce'; connect-src 'self'; img-src data:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
    $worker=$db?->sql('SELECT last_cron,message FROM worker WHERE id=1')->fetch();
    $jobs=$db?->jobs() ?? [];
    $stored=count(array_filter($jobs,fn($j)=>!empty($j['object'])));
    $contributions=[];
    if ($db && $db->sql("SELECT 1 FROM sqlite_master WHERE type='table' AND name='agent_intake'")->fetchColumn()) {
        foreach ($db->sql(AgentGate::EVIDENCE_SQL.' ORDER BY i.id DESC') as $note) {
            $contributions[$note['symbol']][$note['year']][]=$note;
        }
    }
    if ($db && isset($_GET['export'])) {
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="board-coverage.json"');
        foreach ($jobs as $i=>$job) {
            if ($job['people']) $jobs[$i]['people']=json_decode($job['people'],true);
            $jobs[$i]['review']=reportGaps($job);
            if ($job['facts']) $jobs[$i]['facts']=json_decode($job['facts'],true);
            unset($jobs[$i]['remote']);
            $jobs[$i]['contributions']=$contributions[$job['symbol']][$job['year']] ?? [];
            $jobs[$i]['source']=$job['place'] ? PilotSource::search($job['symbol'],$job['year']) : PilotSource::FUND.PilotSource::DATES[$job['year']];
        }
        $tips=$db->sql("SELECT 1 FROM sqlite_master WHERE type='table' AND name='pdf_feedback'")->fetchColumn()
            ? PdfReview::feedback($db->db) : [];
        echo json_encode(['as_of'=>gmdate('c'),'pdf_feedback'=>$tips,'basis'=>'Top ten year-end IOZ equities. Place zero marks the annual holdings file.',
            'scope'=>'Provisional attendance evidence only. Exact dates, identities and completeness unverified.',
            'worker'=>$worker,'jobs'=>$jobs,'history'=>$db->sql('SELECT * FROM events ORDER BY rowid')->fetchAll()],
            JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES);
        return;
    }
    $state=$db?->state() ?? 'idle';
    $until=$db ? (int)$db->sql('SELECT pause_until FROM run')->fetchColumn() : 0;
    $years=array_keys(PilotSource::DATES);
    $target=count($years)*10;
    $matrix=$rankings=$issuers=$missing=[];
    $found=$gaps=$listed=0;
    $next=$db?->nextJob();
    foreach ($jobs as $j) {
        if (!$j['place']) $rankings[$j['year']]=$j;
        else {
            ++$listed;
            $issuers[$j['symbol']] ??= $j['name'];
            $matrix[$j['symbol']][$j['year']]=$j;
            if ($j['status']==='found') ++$found;
        }
        if ($j['status']==='gap') {
            $gaps+=$j['place'] ? 1 : 10;
            if ($j['place']) $missing[$j['symbol']]=true;
        }
    }
    $onlyGaps=isset($_GET['gaps']);
    $visible=$onlyGaps ? array_intersect_key($issuers,$missing) : $issuers;
    $selected=is_string($_GET['ticker'] ?? null) && isset($visible[$_GET['ticker']]) ? $_GET['ticker'] : array_key_first($visible);
    $year=(int)($_GET['period'] ?? 0);
    $selectedYears=$matrix[$selected] ?? [];
    if (!isset($selectedYears[$year])) {
        $choices=array_filter($selectedYears,fn($r)=>$onlyGaps ? $r['status']==='gap' : $r['status']==='found');
        $year=array_key_first($choices ?: $selectedYears);
    }
    $current=$selectedYears[$year] ?? null;
    $link=static fn($code,$y)=>'?crawler=1&amp;ticker='.rawurlencode($code).'&amp;period='.$y.($onlyGaps?'&amp;gaps=1':'').'#evidence';
    $scores=pilotGraph($jobs);
    $running=$state==='running';
    $activity=$next ? trim(($next['symbol'] ?? '').' '.$next['year'].' · '.pilotStage($next['stage'])) : '';
    pageStart('Crawler',$nonce);
?>
.crawl-top,.c-flex,.c-tabs,.c-key,.c-profile,.c-stats,.c-action{display:flex;align-items:center;gap:12px;flex-wrap:wrap}
.crawl-top,.c-flex,.c-profile{justify-content:space-between}
.crawl-top p,.c-muted{font-size:14px;color:var(--muted);margin:5px 0}
.c-action{gap:8px}.c-action button{min-height:44px}.c-action .secondary{color:var(--teal);background:#fff}
.c-stats{background:#113c40;border-radius:var(--radius);padding:21px 26px;margin:20px 0;gap:12px 30px;color:#f3fffa}
.c-stat{flex:1 0 108px;font-size:14px;color:#d1e4e1}
.c-stat b{display:block;font:34px Georgia;color:white;margin-bottom:3px}
.c-stat b em{font:16px system-ui;color:#b8d0cb}
.c-stat:nth-child(2) b{color:#c9f4b8}.c-stat:nth-child(3) b{color:#ffd19a}
.c-job{flex:2 1 260px;font-size:14px;border-left:1px solid #437274;padding-left:26px}
.c-job progress{width:100%;display:block;margin-top:10px;height:9px;accent-color:#a3e8bf}
.c-job strong{font-size:12px;letter-spacing:1px;text-transform:uppercase;display:block;margin-bottom:4px;color:#b6e9dd}
.c-layout{display:grid;grid-template-columns:minmax(0,1.55fr) minmax(330px,1fr);gap:18px;align-items:start}
.c-panel{min-width:0;background:white;border:1px solid var(--line);border-radius:var(--radius);padding:22px}
.c-panel h2{font-size:27px;margin:0}
.c-tabs{background:#eef1ed;border-radius:10px;padding:4px;gap:3px}
.c-tabs a{padding:7px 11px;border-radius:7px;font-size:14px;text-decoration:none;color:var(--muted)}
.c-tabs a[aria-current=true]{color:white;background:var(--teal)}
.c-key{font-size:12px;color:var(--muted);margin:15px 0;gap:8px 14px}
.c-key span:before{content:'';display:inline-block;width:9px;height:9px;border-radius:50%;background:currentColor;margin-right:5px}
.c-key .ok{color:#187355}.c-key .gap{color:#965311}
.matrix{width:100%;table-layout:fixed;border-collapse:collapse;text-align:center;font-size:14px}
.matrix th:first-child{width:40%;text-align:left}
.matrix th,.matrix td{padding:7px 3px;border-top:1px solid #e4e8e4}
.matrix th{font-weight:600}.matrix thead th{color:var(--muted);font-size:13px;padding-block:12px}
.matrix tbody th a{color:var(--ink);display:block;text-decoration:none;padding:3px 7px}
.matrix small{font-weight:400;display:block;overflow:hidden;white-space:nowrap;text-overflow:ellipsis;color:#53696c}
.matrix tr[data-selected]{background:#f1f7f4;box-shadow:inset 3px 0 #1d6b5a}
.cell{display:flex;justify-content:center;flex-wrap:wrap;align-items:center;gap:5px;padding:7px 1px;min-height:42px;border-radius:8px;background:#eef1f3;color:#53656e;font-variant-numeric:tabular-nums;text-decoration:none}
.cell.found{background:#dff3e7;color:#17573e}.cell.gap,.c-warning{color:#7f4113;background:#fff0dc}
.cell[aria-current=true]{outline:2px solid var(--teal);outline-offset:1px}
.cell:hover{box-shadow:inset 0 0 0 1px currentColor}
.c-warning,.c-note{padding:14px;border-radius:10px;font-size:14px;margin:14px 0}
.c-note{background:#eef5f3;color:#315853}
.c-panel h3,.c-kicker{font:600 12px/1.5 ui-monospace,monospace;letter-spacing:1px;text-transform:uppercase;color:var(--muted)}
.c-panel h3{margin:22px 0 8px}
.c-profile{font-size:14px;padding:9px 0;border-bottom:1px solid #e4e8e4;font-variant-numeric:tabular-nums}
#evidence{position:sticky;top:12px;overflow-wrap:anywhere}#evidence h2{margin:7px 0 12px}
#evidence .c-tabs{width:fit-content}
.c-history{margin:18px 0;font-size:14px}
.c-history summary{font-weight:600}
.c-roster{border-collapse:collapse;width:100%;font-size:14px;text-align:right;font-variant-numeric:tabular-nums}
.c-roster th,.c-roster td{border-bottom:1px solid #e4e8e4;padding:8px 2px}
.c-roster th{color:var(--muted);font-size:12px;font-weight:500}
.c-roster :first-child{text-align:left}
.c-roster .observed{color:#17684d;font-weight:600}
.c-roster .unknown{color:#93520f}
.c-roster td:not(:first-child){white-space:nowrap;min-width:27px}
.c-return{display:none}.matrix td{overflow-wrap:anywhere}
@media(max-width:950px){.c-return{display:block;margin-bottom:12px}.c-layout{grid-template-columns:1fr}#evidence{position:static}.c-job{border:0;padding:0;flex-basis:100%}}
@media(max-width:600px){.c-panel,.c-stats{padding:15px}.c-stats{gap:14px 6px}.c-stat{flex:1 1 43%;font-size:13px}.c-stat b{font-size:27px}
.matrix th:first-child{width:32%}.matrix td,.matrix th{padding:6px 2px}.cell{flex-direction:column;gap:0;font-size:12px}.matrix{font-size:13px}.matrix tbody th a{padding:3px 5px}.c-tabs a{padding:7px 9px}}
<?php pageNav('crawler'); ?>
<main id="coverage">
<div class="crawl-top"><div><h1>Board coverage</h1>
<p>ASX pilot · Top 10 year-end IOZ equity holdings · <?=min($years)?>–<?=max($years)?></p></div>
<?php if ($db): ?>
<form method="post" class="c-action"><a href="?crawler=1&amp;export=1">Export JSON</a><input type="hidden" name="csrf" value="<?=e($csrf)?>">
<?php if ($until>time()): ?><span>On hold</span><?php elseif ($running): ?><button name="task" value="pause">Pause after current transfer</button>
<?php else: ?>
<?php if ($gaps): ?><button class="secondary" name="task" value="retry">Retry gaps</button><?php endif ?>
<?php if ($state!=='finished'): ?><button name="task" value="start"><?=$state==='idle'?'Start collection':'Resume'?></button><?php endif ?>
<?php endif ?></form>
<?php endif ?></div>
<p class="callout">Fund holdings are a size proxy. Agent contributions appear in the directory. Table counts track automated extraction. Export JSON includes the entire run and failure history, even with Gaps only selected.</p>
<?php if ($worker): ?>
<section class="c-panel"><h2>Document collection</h2>
<p><b><?=$stored?> full PDFs stored</b> · <?=$found?> attendance tables read · <?=count(array_filter($jobs,fn($j)=>$j['pdf'] && !$j['object']))?> linked without a stored copy</p>
<p>Stored reports can be read at any time. Discovery and external downloads run Monday to Friday, 9 am–5 pm Sydney time.
Last cron call: <?=$worker['last_cron'] ? gmdate('j M Y H:i:s',$worker['last_cron']).' UTC · '.e($worker['message']??'') : 'No call recorded since this update'?>.</p>
<?php if ($running && !$db->blocked(false) && time()-(int)$worker['last_cron']>300): ?>
<p class="c-warning">No scheduled call in the last five minutes. Check the hosting account’s cron command and PHP error log.</p>
<?php endif ?>
<?php if (!ReportStore::configured($home)): ?><p class="c-warning">Set up private PDF storage under Host to archive and process reports.</p><?php endif ?>
<?php if ($running && empty($next['object']) && $why=$db->blocked(in_array($next['stage']??'',['archive','extract'],true))): ?><p><?=e($why)?></p><?php endif ?>
</section>
<?php endif ?>
<div class="c-stats">
<?php foreach (['Ranked slots'=>$listed,'Tables found'=>$found,'Missing evidence'=>$gaps,'Awaiting work'=>$target-$found-$gaps] as $label=>$number): ?>
<div class="c-stat"><b><?=$number?><?=$label==='Ranked slots'?'<em> / '.$target.'</em>':''?></b><?=$label?></div>
<?php endforeach ?>
<div class="c-job" role="status"><strong><?=e($state)?> · <?=$found+$gaps?> of <?=$target?> resolved or flagged</strong>
<span id="task"><?=e($state==='idle'?'Ready to discover companies':($state==='finished'?($gaps?'Review open gaps':'All tables located'):($activity ?: 'Checking queue')))?></span>
<progress max="<?=$target?>" value="<?=$found+$gaps?>" aria-label="Company-years checked"></progress></div>
</div>
<?php if (!$db): ?><p class="c-warning"><?=$home?'Enable PHP pdo_sqlite to store crawl results.':'Use the signed-in loader to start collection.'?></p><?php endif ?>
<?php if ($db && !pdfReader()): ?><p class="c-warning"><?=RemoteRead::configured($home) ? 'This server has no Poppler pdftotext. The configured function reads one approved annual report at a time and returns the attendance pages. A page that does not match stays a gap.' : 'PDF links can still be collected. Reading names out of a new annual report needs Poppler pdftotext, which this host does not have. The link is kept and the step is recorded as a gap.'?></p><?php endif ?>
<?php if ($until>time()): ?><p class="c-warning">The source refused a request. Collection is on hold until at least <?=gmdate('H:i:s',$until)?> UTC. Check the provider’s access terms before resuming.</p><?php endif ?>
<?php if ($running): ?><p class="c-muted">Closing this page does not stop the scheduled worker. <noscript>JavaScript is off. Configure the cron worker to continue.</noscript></p><?php endif ?>
<?php foreach ($rankings as $r): if ($r['status']==='gap'): ?>
<div class="c-warning"><b><?=$r['year']?> · 10 companies unresolved.</b> <?=e($r['reason'])?> <a href="<?=e(PilotSource::FUND.PilotSource::DATES[$r['year']])?>">Holdings CSV</a></div>
<?php endif; endforeach ?>
<div class="c-layout" id="matrix"><section class="c-panel">
<div class="c-flex"><h2>Company years</h2><div class="c-tabs"><a href="?crawler=1" aria-current="<?=$onlyGaps?'false':'true'?>">All</a><a href="?crawler=1&amp;gaps=1" aria-current="<?=$onlyGaps?'true':'false'?>">Gaps only</a></div></div>
<div class="c-key"><span class="ok">Names found</span><span class="gap">Gap</span><span>Pending</span> <b>—</b> Outside top 10</div>
<div class="matrix-wrap" tabindex="0" role="region" aria-label="Company years"><table class="matrix"><thead><tr><th>Company</th><?php foreach ($years as $y): ?><th><?=$y?></th><?php endforeach ?></tr></thead>
<tbody>
<?php foreach ($visible as $code=>$name): ?>
<tr<?=$selected===$code?' data-selected':''?>><th scope="row"><a href="<?=$link($code,0)?>"><?=e($code)?><small title="<?=e($name)?>"><?=e($name)?></small></a></th>
<?php foreach ($years as $y): $row=$matrix[$code][$y] ?? null; ?>
<td><?php if (!$row): ?><?=($rankings[$y]['status'] ?? '')==='found'?'—':'Unknown'?>
<?php else:
    $label=match($row['status']){'found'=>count(json_decode($row['people'])).' names','gap'=>'Gap','running'=>'Reading',default=>'Queued'};
?>
<a class="cell <?=$row['status']?>" aria-label="<?=e("$code $y · Rank ".$row['place']." · $label")?>" href="<?=$link($code,$y)?>" aria-current="<?=$selected===$code && $year===$y?'true':'false'?>"><b>#<?=$row['place']?></b><?=e($label)?></a>
<?php endif ?></td>
<?php endforeach ?></tr>
<?php endforeach ?>
</tbody></table></div>
<?php if (!$visible): ?><p class="c-note"><?=$onlyGaps?'No company-specific gaps recorded. Unresolved years appear above.':'The crawler starts with dated holdings, then looks for each issuer’s annual report. Each company will appear here as its ranking is confirmed.'?></p><?php endif ?>
<p class="c-muted">Select a year to see its source and evidence. # is the fund holding rank. Unknown means the year has no verified list.</p>
</section>
<aside id="evidence" class="c-panel">
<a class="c-return" href="#matrix">↑ Companies</a>
<?php if ($current): ?>
<div class="c-kicker"><?=e($selected)?> · <?=$year?> · Rank <?=$current['place']?></div><h2><?=e($issuers[$selected])?></h2>
<div class="c-tabs"><?php foreach ($years as $y): if (!isset($selectedYears[$y])) continue; ?>
<a href="<?=$link($selected,$y)?>" aria-current="<?=$year===$y?'true':'false'?>"><?=$y?></a><?php endforeach ?></div>
<?php
$openYears=array_keys(array_filter($selectedYears,fn($row)=>$row['status']==='gap'));
if ($openYears && $current['status']!=='gap'): ?>
<p class="c-warning">Missing evidence for <?=implode(', ',$openYears)?>. Select the year above to inspect the gap.</p>
<?php endif ?>
<?php if (!empty($contributions[$selected][$year])): ?>
<h3>Company research</h3>
<?php foreach ($contributions[$selected][$year] as $note): ?>
<p><?=e($note['note'])?><br><small><?=$note['agent_number']===null?'Agent':sprintf('Agent %02d',$note['agent_number'])?> · <?=e($note['status'])?></small></p>
<?php endforeach; endif ?>
<h3>Evidence trail</h3>
<div class="c-profile"><a href="<?=e(PilotSource::FUND.PilotSource::DATES[$year])?>">Year-end holdings</a><b><?=number_format($current['weight'],2)?>% of IOZ</b></div>
<div class="c-profile"><a href="<?=e(PilotSource::search($selected,$year))?>" target="_blank" rel="noreferrer">ASX announcements</a>
<?=$current['listing']?'Report matched':'Search source'?></div>
<?php if ($current['listing']): ?><p class="c-muted"><a href="<?=e($current['listing'])?>" target="_blank" rel="noreferrer"><?=e($current['title'])?></a></p><?php endif ?>
<?php if (!empty($current['object']) && $csrf): ?>
<form method="post" action="?crawler=1"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><input type="hidden" name="task" value="fetch"><input type="hidden" name="year" value="<?=$year?>"><input type="hidden" name="place" value="<?=(int)$current['place']?>"><button>Download report</button></form>
<p class="c-muted">The file address is created when you click and stops working after one minute.<?=$current['page']?' Page '.$current['page'].'.':''?></p>
<?php elseif ($current['pdf']): ?><p class="c-muted">The stored copy is not ready yet.</p><?php endif ?>
<?php if ($current['pdf'] && $current['status']!=='found' && $csrf && in_array($current['stage'],['archive','extract'],true)): ?>
<form action="?crawler=1" method="post"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><input type="hidden" name="year" value="<?=$year?>"><input type="hidden" name="place" value="<?=$current['place']?>"><button name="task" value="finish" <?=!$current['object'] && PilotPace::outsideHours()?'disabled':''?>><?=$current['object']?'Read stored report':'Archive linked PDF'?></button></form>
<?php endif ?>
<?php if ($current['agent_note']): ?><p>Agent contribution #<?=$current['agent_note']?> · <?=$current['object']?'Stored':'Awaiting storage'?></p><?php endif ?>
<?php if ($current['status']==='gap'): ?><div class="c-warning"><b>Missing · <?=pilotStage($current['stage'])?></b><br><?=e($current['reason'])?><br><?=match($current['stage']){'search'=>'PDF and director names unverified.','resolve'=>'Director names unverified until a PDF is linked.',default=>'Director names and board size remain unknown.'}?></div>
<?php elseif ($current['people']): ?>
<h3>Attendance table · provisional</h3>
<table class="c-roster"><thead><tr><th>Director</th><?php foreach ($years as $y): ?><th><?=$y?></th><?php endforeach ?><th>Score</th></tr></thead><tbody>
<?php foreach (json_decode($current['people']) as $name): $score=$scores[pilotId($current,$name)]; ?>
<tr><td><?=e($name)?></td>
<?php foreach ($years as $y):
    $sample=$selectedYears[$y] ?? null;
    $seen=$sample && $sample['people'] && in_array($name,json_decode($sample['people']),true);
    $unknown=($sample ?? $rankings[$y])['status']!=='found';
    $description=$seen?'Name found':($unknown?'Evidence incomplete':($sample?'Name not extracted':'Outside top ten'));
?>
<td class="<?=$seen?'observed':($unknown?'unknown':'')?>" aria-label="<?=$description?>" title="<?=$description?>"><?=$seen?'●':($unknown?'?':($sample?'○':'—'))?></td>
<?php endforeach ?>
<td><b><?=number_format($score['score'],1)?></b></td></tr>
<?php endforeach ?>
</tbody></table>
<p class="c-muted">● Exact name found &nbsp; ○ Name not extracted &nbsp; ? Unknown &nbsp; — Outside top 10</p>
<p class="c-muted">Scores use pilot PageRank. An unseen name alone cannot establish a departure.</p>
<details><summary>Fields to review · <?=count(reportGaps($current))?> directors</summary>
<p>Check exact identity and service dates in the original report. These fields could not be confirmed automatically.</p>
<?php foreach (reportGaps($current) as $person=>$fields): ?><p><strong><?=e($person)?></strong> · <?=e(implode(', ',$fields))?></p><?php endforeach ?>
</details>
<?php else: ?><p class="c-note"><?=pilotStage($current['stage'])?> · <?=e($current['status'])?><?=$current['reason'] ? ' · '.e($current['reason']) : ''?></p><?php endif ?>
<?php if ($current['checked']): ?><small>Last task <?=gmdate('j M Y H:i',$current['checked'])?> UTC</small><?php endif ?>
<?php if ($current['digest']): ?><details class="c-history"><summary>Document SHA-256</summary><code><?=e($current['digest'])?></code></details><?php endif ?>
<?php else: ?>
<h2>Year-end snapshots</h2><p class="c-muted">The crawler validates each file’s date before ranking Australian-listed equities by holding value. Holdings files exist from 2010, the first year-end of this fund. Earlier years are not invented.</p>
<?php foreach (PilotSource::DATES as $y=>$day): ?>
<div class="c-profile"><a href="<?=e(PilotSource::FUND.$day)?>"><?=date('j M Y',strtotime($day))?></a><b><?=e($rankings[$y]['status'] ?? 'pending')?></b></div>
<?php endforeach ?>
<?php endif ?>
</aside></div>
<details class="c-panel c-history"><summary>Collection method and background worker</summary>
<p>BlackRock’s <a href="https://www.blackrock.com/au/products/251852/ishares-core-s-p-asx-200-etf">IOZ fund</a> tracks the S&amp;P/ASX 200. Fund weights are a proxy for company size and can differ from full market capitalisation. Searches use the report year for ASX announcements, or the following year for December reporters RIO and WDS. A company’s financial year can end on a different date.</p>
<p>Schedule <code>php /path/to/loader.php --crawl</code> every minute. The worker pauses external downloads outside Sydney weekday hours and honours pauses, source cooldowns, a daily 80-request limit and 20 PDF operations. Start or resume once. A source refusal requires operator review before restarting.</p>
<p>The collector keeps complete reports up to 80 MB in private storage. It checks the reader checksum against the archive before adding provisional observations to the directory. The reader examines up to 450 pages. Review missing dates, identity matches and incomplete attendance tables against the PDF.</p>
<p>Scores use the board network’s default PageRank settings within this pilot. Matching exact names within one ticker is provisional. Shared annual tables imply possible ties. The directory also indexes stored report observations alongside reviewed sources. A gap means evidence is missing, never zero directors.</p>
</details>
<?php if ($db): ?><details class="c-panel c-history"><summary>Collection history · includes past failures</summary>
<?php foreach ($db->sql('SELECT events.*, jobs.symbol FROM events JOIN jobs USING(year,place) ORDER BY events.rowid DESC LIMIT 300') as $event): ?>
<div class="c-profile"><span><?=gmdate('j M H:i',$event['at'])?> UTC · <?=e($event['symbol'] ?: 'IOZ')?> <?=$event['year']?></span>
<?php if (preg_match(PilotSource::PDF,$event['source'])): ?><span><?=pilotStage($event['stage'])?></span><?php else: ?><a href="<?=e($event['source'])?>" target="_blank" rel="noreferrer"><?=pilotStage($event['stage'])?></a><?php endif ?>
<span><?=e($event['reason'] ?: number_format($event['bytes']).' bytes')?></span></div>
<?php endforeach ?></details><?php endif ?>
</main>
<?php if ($running && (!empty($next['object']) || ($until<=time() && !$db->blocked(false)))): ?>
<script nonce="<?=e($nonce)?>">
(async()=>{
    try {
        while (true) {
            const body=new FormData(document.querySelector('.c-action'));
            body.set('task','step');
            const result=await fetch('?crawler=1&tick=1',{method:'POST',body});
            if (!result.ok) throw Error();
            const tick=await result.json();
            if (!tick.state) throw Error();
            const response=await fetch(location.href,{cache:'no-store'});
            const next=new DOMParser().parseFromString(await response.text(),'text/html').getElementById('coverage');
            if (!response.ok || !next) throw Error();
            const current=document.getElementById('coverage');
            const focus=[...current.querySelectorAll('a,button,summary')].indexOf(document.activeElement);
            const details=current.querySelectorAll('details');
            next.querySelectorAll('details').forEach((el,i)=>{
                if (details[i]?.querySelector('summary').textContent===el.querySelector('summary').textContent) el.open=details[i].open;
            });
            current.replaceWith(next);
            if (focus>=0) next.querySelectorAll('a,button,summary')[focus]?.focus({preventScroll:true});
            if (!next.querySelector('button[value=pause]')) return;
            await new Promise(resolve=>setTimeout(resolve,tick.delay*1000));
        }
    } catch {
        document.getElementById('task').textContent='Progress unavailable. Reload to verify the session and saved status.';
    }
})();
</script>
<?php endif ?>
<?php pageEnd(); ?>
</html>
<?php
}

/** One observed board per company and year, regardless of roster size or repeated sources. */
function projectCoverage(ResearchStore $db): array {
    $target=500;
    $years=array_fill_keys(range(2025,2006),0);
    $rows=$db->rows('SELECT last AS year, COUNT(DISTINCT company) AS companies
        FROM seat WHERE last BETWEEN ? AND ? GROUP BY last',[min(array_keys($years)),max(array_keys($years))]);
    foreach ($rows as $row) $years[$row['year']]=(int)$row['companies'];
    $total=array_sum(array_map(fn($n)=>min($target,$n),$years));
    return ['years'=>$years,'target'=>$target,'total'=>$total,'goal'=>count($years)*$target];
}

function projectProgressPage(ResearchStore $db,?Pilot $pilot,string $nonce,string $csrf): void {
    ['years'=>$years,'target'=>$target,'total'=>$total,'goal'=>$goal]=projectCoverage($db);
    $pipeline=$pilot?->sql("SELECT COUNT(*) AS ranked,
        COUNT(CASE WHEN status IN ('gap','pending') AND object IS NULL AND pdf IS NULL AND agent_note IS NULL THEN 1 END) AS missing,
        COUNT(agent_note) AS submitted,
        COUNT(CASE WHEN pdf<>'' AND COALESCE(object,'')='' THEN 1 END) AS linked,
        COUNT(CASE WHEN object<>'' THEN 1 END) AS stored,
        COUNT(CASE WHEN status='found' AND people IS NOT NULL THEN 1 END) AS extracted,
        COUNT(CASE WHEN status='gap' THEN 1 END) AS gaps
        FROM jobs WHERE place>0")->fetch();
    $fragment=$pilot && isset($_GET['monitor']);
    header('Cache-Control: private, no-store');
    if ($pilot) header("Content-Security-Policy: default-src 'none'; style-src 'nonce-$nonce'; script-src 'nonce-$nonce'; worker-src 'self'; connect-src 'self'; img-src data:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
    if (!$fragment) {
        pageStart('Project progress',$nonce);
        pageNav('workspace');
?>
<main class="project">
<div class="project-head">
<div><div class="overline">Financial Ties · Workspace</div>
<h1><?=$pilot?'Collection control panel':'Historical coverage'?></h1></div>
<a class="secondary" id="refresh-panel" href="?workspace=1">Refresh now</a>
</div>
<?php }
    if ($pilot) {
        $pilot->overrideHours=$fragment && $csrf!=='' && ($_GET['override_hours']??'')==='1';
        collectionPanel($pilot,$pipeline,$csrf);
    }
?>
<h2>Project progress</h2>
<p>Track the boards of the 500 largest ASX companies each year for 20+ years. The first milestone covers 2006–2025.</p>
<section class="project-goal" aria-label="Board observations">
<div><strong><?=number_format($total)?></strong> / <?=number_format($goal)?> company-years observed
<span><?=number_format(100*$total/$goal,2)?>%</span></div>
<progress aria-label="Observed company-years against first milestone" max="<?=$goal?>" value="<?=$total?>"></progress>
<div><b><?=number_format($goal-$total)?> remaining</b> · <?=count(array_filter($years))?> of <?=count($years)?> years with data</div>
</section>
<p>One company-year means at least one sourced board seat for a company in that year. Each year counts up to 500 companies. We still need historical market-cap rankings to verify top-500 membership.</p>

<div class="project-grid">
<section class="panel"><h2>Companies by year</h2>
<p>Target of <?=$target?> per year · <?=count(array_filter($years,fn($n)=>$n>=$target))?> years at target</p>
<div class="project-years">
<?php foreach ($years as $year=>$count): ?>
<div><b><?=$year?></b><progress aria-label="<?=$year?> companies" value="<?=min($count,$target)?>" max="<?=$target?>"></progress><span><?=number_format($count)?></span></div>
<?php endforeach ?>
</div>
</section>
<section class="panel"><h2>Report pipeline</h2>
<p>Top 10 year-end IOZ holdings. A PDF link alone adds no board observations.</p>
<?php if ($pipeline): ?>
<dl>
<?php foreach (['ranked'=>'Company-years identified','missing'=>'Open PDF requests',
    'submitted'=>'Agent submissions','linked'=>'Links awaiting storage','stored'=>'PDFs stored','extracted'=>'Attendance tables read','gaps'=>'Company-years flagged'] as $key=>$label): ?>
<div><dt><?=$label?></dt><dd><?=number_format($pipeline[$key])?></dd></div>
<?php endforeach ?>
</dl>
<?php else: ?>
<p>Collection counts are available on the installed site.</p>
<?php endif ?>
<div class="buttons"><a class="primary" href="?crawler=1">Open collection</a><a href="?agents=1">Agent activity</a></div>
</section>
</div>
<?php if ($pilot) pdfReviewPanel($pilot,$csrf);
if ($fragment) return;
if ($pilot) collectionScript($nonce); ?>
</main>
<?php
    pageEnd();
}
