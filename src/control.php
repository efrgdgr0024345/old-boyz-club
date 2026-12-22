<?php
declare(strict_types=1);

function collectionPanel(Pilot $pilot,array $pipeline,string $csrf): void {
    ['run'=>$run,'job'=>$job,'hold'=>$hold,'delay'=>$delay,'pace'=>$pace]=$pilot->workPlan();
    $archive=BrowserRead::counts($pilot);
    $worker=$pilot->sql('SELECT * FROM worker WHERE id=1')->fetch();
    $events=$pilot->sql('SELECT e.at,e.stage,e.status,e.reason,e.year,e.bytes,j.symbol FROM events e
        LEFT JOIN jobs j USING(year,place) ORDER BY e.rowid DESC LIMIT 6')->fetchAll();
    $target=10*count(PilotSource::DATES);
    $found=(int)$pipeline['extracted'];
    $rankingGaps=(int)$pilot->sql("SELECT count(*) FROM jobs WHERE place=0 AND status='gap'")->fetchColumn();
    $gaps=$rankingGaps*10+$pipeline['gaps'];
    $now=time();
    $recent=$worker['last_cron'] && $now-$worker['last_cron']<=300;
    $zone=new DateTimeZone('Australia/Sydney');
    $stamp=static fn(int $time)=>(new DateTimeImmutable('@'.$time))->setTimezone($zone)->format('j M · H:i:s');
    if ($hold==='Source cooldown.') {
        $hold.=' Retry after '.$stamp($run['pause_until']).' Sydney time.';
    } elseif ($hold && !$delay && $pilot->overrideHours) {
        $hold.=' Daily limits reset at midnight Sydney time.';
    } elseif ($hold && !$delay) {
        $local=(new DateTimeImmutable('@'.$now))->setTimezone($zone);
        $opens=$local->setTime(9,0);
        if ($opens<=$local) $opens=$opens->modify('+1 day');
        while ((int)$opens->format('N')>5) $opens=$opens->modify('+1 day');
        $hold.=' Next window '.$opens->format('D j M').' at 9 am Sydney time.';
    }
    $title=$job ? ($job['symbol']?:'IOZ').' '.$job['year'].' · '.($job['stage']==='archive'?'Download PDF':pilotStage($job['stage'])) : 'No pending tasks';
    $limits=['External requests'=>[$pace['external_count'],80],'PDF transfers'=>[$pace['pdf_count'],20]];
?>
<section class="console" aria-label="Collection controls">
<div class="control-top">
<div>
<div id="run-label" role="status">This tab is idle</div>
<div id="work-plan" data-state="<?=e($run['state'])?>" data-hold="<?=e($hold??'')?>" data-delay="<?=$delay?>" data-queued="<?=(int)(bool)$job?>" data-remote="<?=(int)!empty($job['remote'])?>">
<h2><?=e($title)?></h2>
<?php if (!empty($job['name'])): ?><div class="issuer-label"><?=e($job['name'])?></div><?php endif ?>
</div>
<div id="run-note">Start to search for reports, store PDFs and read board tables.</div>
</div>
<div class="control-actions">
<button type="button" id="start-work" data-csrf="<?=e($csrf)?>" disabled>Start collection</button>
<button type="button" id="stop-work" hidden>Stop collection</button>
</div>
</div>
<div class="hours-control">
<button type="button" id="override-hours" aria-pressed="false" aria-describedby="hours-note" disabled>Override hours &amp; run</button>
<span id="hours-note">Run this tab outside Sydney working hours, including weekends. Daily limits, request spacing and cooldowns still apply.</span>
</div>
<div class="control-foot"><span>Keep this tab open and signed in. Stop pauses the shared queue after the current step.</span>
<span id="updated">Updated <?=$stamp($now)?> Sydney</span></div>
<noscript>Enable JavaScript to run collection in this tab.</noscript>
</section>
<div id="control-error" role="alert"></div>
<section class="panel archive-pass">
<div class="overline">Browser reader</div>
<h2>Stored report processing</h2>
<div id="archive-status" role="status">Runs alongside collection while this tab is open. Reads private PDFs in your browser to recover failed tables and fill missing fields.</div>
<div id="archive-counts" data-waiting="<?=$archive['waiting']?>">
<div class="archive-stats">
<?php foreach (['waiting'=>'Queued or reading','updated'=>'Reports updated','unchanged'=>'No change','review'=>'Needs review'] as $key=>$label): ?>
<span><b><?=$archive[$key]?></b> <?=$label?></span>
<?php endforeach ?>
</div>
<?php if ($pilot->readerBlocked()): ?><div class="reader-alert">DigitalOcean rejected the reader credentials. Browser reading remains available. <a href="?host=1#attendance-reader">Check access</a></div><?php endif ?>
</div>
</section>
<div id="collection-data">
<?php if ($checks=AgentGate::reviewSummary($pilot->db)): ?>
<section class="panel archive-pass">
<div class="project-head"><h2>Agent research</h2><a href="?host=1#waiting">Review <?=array_sum($checks)?> notes →</a></div>
<p>Links are compared with the stored report for the same company and year. Each note still needs human review.</p>
<div class="archive-stats">
<?php foreach ($checks as $label=>$count): ?><span><b><?=$count?></b> <?=e($label)?></span><?php endforeach ?>
</div>
</section>
<?php endif ?>
<section class="panel pilot-summary">
<div class="project-head"><h2>Collection pilot</h2><span>Top 10 IOZ holdings per year · <?=min(array_keys(PilotSource::DATES))?>–<?=max(array_keys(PilotSource::DATES))?></span></div>
<div class="pilot-counts">
<?php foreach (['Identified'=>$pipeline['ranked'],'PDFs stored'=>$pipeline['stored'],'Tables read'=>$found,
    'Awaiting work'=>max(0,$target-$found-$gaps),'Flagged slots'=>$gaps] as $label=>$value): ?>
<div><strong><?=number_format($value)?></strong><?=e($label)?></div>
<?php endforeach ?>
</div>
<progress aria-label="Pilot tables read" max="<?=$target?>" value="<?=$found?>"></progress>
<div class="meter-label"><span><?=$found?> of <?=$target?> provisional tables read</span><b><?=number_format($found*100/$target,1)?>%</b></div>
</section>
<div class="monitor-grid">
<section class="panel">
<div class="project-head"><h2>Recent activity</h2><small>Sydney time</small></div>
<?php if (!$events): ?><p>No steps recorded yet. Results will appear here after the first step.</p><?php endif ?>
<ol class="event-list">
<?php foreach ($events as $event):
    $status=match($event['status']) {'gap'=>'Flagged','running'=>'Reading',default=>'Done'};
    $detail=$event['reason'] ?: ($event['bytes'] ? number_format($event['bytes']/1024,1).' KB' : '');
?>
<li><div><b><?=e($event['symbol']?:'IOZ')?> <?=$event['year']?></b> · <?=e(pilotStage($event['stage']))?>
<small><?=$stamp($event['at'])?><?= $detail ? ' · '.e($detail) : ''?></small></div>
<span class="event-result <?=e($event['status'])?>"><?=$status?></span></li>
<?php endforeach ?>
</ol>
<a href="?crawler=1">Open collection →</a>
</section>
<section class="panel limits">
<h2>Daily limits</h2>
<?php foreach ($limits as $label=>[$used,$limit]): ?>
<div class="meter-label"><span><?=$label?></span><b><?=$used?> / <?=$limit?></b></div>
<progress aria-label="<?=e($label)?>" max="<?=$limit?>" value="<?=$used?>"></progress>
<?php endforeach ?>
<small><?=$pilot->overrideHours?'Hours override active in this tab.':'Standard hours are Mon–Fri, 9 am–5 pm Sydney time.'?> Downloads are at least one minute apart. Stored PDFs can be read anytime.</small>
<div class="schedule">
<b>Server scheduler</b>
<div class="<?=$recent?'':'late'?>"><?=$recent?'Recent check-in':($worker['last_cron']?'No check-in for over 5 minutes':'No check-in recorded')?></div>
<?php if ($worker['last_cron']): ?><small><?=$stamp($worker['last_cron'])?> · <?=e($worker['message']??'')?></small><?php endif ?>
<?php if (!$recent): ?><small>Closing this tab may leave the queue idle. <a href="?host=1">Check host settings</a></small><?php endif ?>
</div>
</section>
</div>
</div>
<?php
}

function collectionScript(string $nonce): void {
?>
<script nonce="<?=e($nonce)?>">
/* CONTROL JS */
</script>
<?php
}
