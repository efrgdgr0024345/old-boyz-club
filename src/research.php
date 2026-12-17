<?php
declare(strict_types=1);

function paramText(string $key): string {
    return is_string($_GET[$key]??null) ? trim($_GET[$key]) : '';
}

function profileUrl(string $kind,string $id): string {
    $route=$kind==='person'?'people':'companies';
    return '?'.$route.'='.($id==='1'?'1&entity=1':rawurlencode($id));
}

function pageNumber(string $key): int {
    return max(1,filter_var(paramText($key),FILTER_VALIDATE_INT) ?: 1);
}

// Only the displayed window is bounded. Never use it as the ranking population.
function windowRows(ResearchStore $db,string $sql,array $args,string $key,int $size=24,?int $number=null): array {
    $offset=min(($number??pageNumber($key))-1,intdiv(PHP_INT_MAX,$size))*$size;
    $rows=$db->rows($sql.' LIMIT '.($size+1).' OFFSET '.$offset,$args);
    $next=count($rows)>$size;
    if ($next) array_pop($rows);
    return [$rows,$next];
}

function pager(string $key,bool $next,string $anchor='',?array $params=null): void {
    $params??=$_GET;
    $n=isset($params[$key]) && is_numeric($params[$key])?max(1,(int)$params[$key]):1;
    if ($n===1 && !$next) return;
    $href=fn(int $p)=>'?'.e(http_build_query([$key=>$p]+$params)).($anchor?'#'.$anchor:'');
    echo '<div class="paging">';
    if ($n>1) echo '<a href="'.$href($n-1).'">← Previous</a>';
    echo '<span>Page '.$n.'</span>';
    if ($next) echo '<a href="'.$href($n+1).'">Next →</a>';
    echo '</div>';
}

function observation(array $seat): string {
    if ($seat['evidence']==='snapshot' && preg_match('/^\d{4}-\d{2}-\d{2}$/D',$seat['roster'])) {
        return 'Checked '.gmdate('j M Y',strtotime($seat['roster']));
    }
    return $seat['roster'];
}

function companyName(string $name): string {
    return $name==='Commonwealth Bank of Australia'?'Commonwealth Bank':$name;
}

function companyTile(array $company): void {
    $label=$company['roster']??'No board observations';
    if (($company['evidence']??'')==='snapshot') $label='Issuer snapshot';
    elseif (str_contains($label,'partial')) $label='Partial roster';
    else $label=str_replace(' annual report',' report',$label);
?>
<a class="issuer" href="<?=e(profileUrl('company',$company['id']))?>">
<span class="initial"><?=e(mb_substr($company['name'],0,1))?></span>
<span><strong><?=e(companyName($company['name']))?></strong><small><?=e(($company['ticker']!==''?$company['ticker'].' · ':'').$label)?></small></span>
<?=glyph('next')?></a>
<?php
}

// Single deterministic preview. Complete observations are available on the profile.
const COMPANY_PREVIEW="SELECT e.*,s.roster,s.evidence,s.last FROM directory_entity e LEFT JOIN (
    SELECT company,last,roster,evidence,row_number() OVER (
        PARTITION BY company ORDER BY last DESC,sid IS NULL,sid) AS priority FROM company_evidence
    ) s ON s.company=e.id AND s.priority=1 WHERE e.kind='company'";
const SEAT_QUERY="SELECT s.*,s.company code,c.name company,p.name person_name
    FROM seat s JOIN entity c ON c.kind='company' AND c.id=s.company
    JOIN entity p ON p.kind='person' AND p.id=s.person";

function suggestions(ResearchStore $db,string $q,string $kind=''): array {
    if ($q==='') return [];
    $items=[];
    foreach (['company'=>'Companies','person'=>'People'] as $type=>$title) {
        if ($kind!=='' && $type!==$kind) continue;
        $eligible=$kind==='person'?' AND e.id IN (SELECT person FROM member)':'';
        $rows=$db->rows("SELECT e.*,(SELECT c.name FROM seat s JOIN entity c ON c.kind='company' AND c.id=s.company
            WHERE s.person=e.id ORDER BY sid LIMIT 1) first_company
            FROM directory_entity e WHERE e.kind=? AND instr(e.search,?)>0 $eligible ORDER BY e.name COLLATE NOCASE,e.id LIMIT 6",
            [$type,mb_strtolower($q)]);
        foreach ($rows as $r) $items[]=[$title,$r['name'],$type==='person'?($r['first_company']??''):$r['ticker'],profileUrl($type,$r['id']),$r['id']];
    }
    return $items;
}

function entityPicker(ResearchStore $db,string $kind,string $field,string $selected,string $label,bool $all=false): void {
    $eligible=$field==='person'?' AND id IN (SELECT person FROM member)':'';
    $options=$db->rows('SELECT id,name FROM entity WHERE kind=?'.$eligible.' ORDER BY name COLLATE NOCASE,id LIMIT 81',[$kind]);
    if (count($options)>80) {
        echo '<label>'.e($label).'<input name="'.e($field).'" value="'.e($selected).'" data-lookup="'.$kind.'" list="lookup-'.$field.'" autocomplete="off" placeholder="Find by name or ID"><datalist id="lookup-'.$field.'"></datalist></label>';
        return;
    }
    echo '<label>'.e($label).'<select name="'.e($field).'">';
    if ($all) echo '<option value="">All</option>';
    foreach ($options as $r) echo '<option value="'.e($r['id']).'"'.($r['id']===$selected?' selected':'').'>'.e($r['name']).'</option>';
    echo '</select></label>';
}

function evidenceLink(string $id,int $i,array $seat,string $label='View evidence'): void {
    $target='ref-'.$id.'-'.$i;
?>
<a class="citation" href="#<?=e($target)?>"><?=glyph('evidence')?><?=e($label)?></a>
<?php
}

function evidencePanel(string $id,int $i,array $seat,string $name): void {
    $issuer=$seat['evidence']==='snapshot';
    $page=parse_url($seat['source'],PHP_URL_FRAGMENT);
    $doc=$seat['document']?:($issuer?'Issuer board page':$seat['company'].' annual report '.$seat['last']);
    if ($page) $doc.=' · '.str_replace('page=','p. ',$page);
    $mirror=str_starts_with($seat['source'],MIRROR);
    $citation=implode(' · ',[$name,$seat['company'],$seat['role'],'Appointed '.($seat['appointed']?:'unknown'),observation($seat),$doc,$seat['source']]);
?>
<div class="ref" id="ref-<?=e($id)?>-<?=$i?>">
<div class="refbody" role="dialog" aria-modal="true" aria-label="Evidence" tabindex="-1">
<a class="close-ref" href="#content" aria-label="Close evidence">×</a>
<div class="overline">Evidence / Board membership</div>
<h2><?=e($name)?></h2><b><?=e($seat['company'])?></b>
<p><?=e($seat['role'])?></p>
<dl><dt>Reported appointment</dt><dd><?=e($seat['appointed']?:'Unknown')?></dd>
<dt>Observation</dt><dd><?=e(observation($seat))?></dd></dl>
<h3>Supporting source</h3><p><?=e($doc)?></p>
<?php if ($seat['note']): ?><p><?=e($seat['note'])?></p><?php endif ?>
<p class="callout"><?=$issuer?'The issuer page may have changed since this check. The snapshot does not establish the appointment date.':($mirror?'This report copy comes from a third-party mirror. It has not been authenticated against the issuer original.':'Check the cited source for the reported role and dates.')?></p>
<a class="primary" target="_blank" rel="noreferrer" href="<?=e($seat['source'])?>">Open source <?=glyph("arrow")?></a>
<button class="secondary copy" data-copy="<?=e($citation)?>">Copy citation</button>
<a class="close-ref return" href="#content">Return to record</a>
</div></div>
<?php
}

function overview(ResearchStore $db): void {
    $companies=$db->value("SELECT count(*) FROM directory_entity WHERE kind='company'");
    $samples=$db->rows(COMPANY_PREVIEW." ORDER BY e.seeded DESC,instr(lower(s.roster),'partial')>0,e.position LIMIT 6");
?>
<div class="hero">
<div class="overline">Australian board research</div>
<h1>See the people<br>behind the boards.</h1>
<p>Explore Australian board appointments, shared service and the documents behind them.</p>
<div class="buttons"><a class="primary" href="?network=1">Explore network <?=glyph('arrow')?></a>
<a class="secondary" href="?companies=1">Browse companies</a></div>
<svg class="constellation" viewBox="0 0 510 295" role="img" aria-label="Illustrative network">
<?php
// A decorative engraving, independent of the research graph.
$nodes=[[29,123],[100,72],[112,202],[193,143],[237,44],[269,240],[314,107],[366,188],[425,54],[457,152],[427,254]];
foreach ([[0,1],[0,2],[1,2],[1,3],[1,4],[2,3],[2,5],[3,4],[3,5],[3,6],[3,7],[4,6],[4,8],[5,7],[5,10],[6,7],[6,8],[6,9],[7,9],[7,10],[8,9],[9,10]] as [$a,$b]):
    [$x,$y]=$nodes[$a]; [$u,$v]=$nodes[$b]; ?>
<path d="M<?=$x?> <?=$y?> L<?=$u?> <?=$v?>"/>
<?php endforeach;
foreach ($nodes as $k=>[$x,$y]): $r=[5,14,9,23,8,12,16,24,9,12,6][$k]; ?>
<g transform="translate(<?=$x?> <?=$y?>)">
<?php if ($r>10): foreach (range(1,$r>15?8:3) as $ring): ?>
<circle r="<?=$r+5*$ring?>" opacity="<?=1-$ring*.1?>"/>
<?php endforeach; endif ?>
<circle r="<?=$r?>" fill="<?=$k%3===2?'#bf8840':'#145d61'?>" stroke="none"/>
<?php if ($r>14): ?><path d="M-9 9a9 8 0 0 1 18 0M-5-5a5 5 0 1 0 10 0 5 5 0 1 0-10 0" stroke="white" stroke-width="1.5"/><?php endif ?>
</g>
<?php endforeach ?>
</svg>
</div>
<div class="strip"><?=glyph('data')?><b>Current collection</b><span>Board reports &amp; dated snapshots</span><span class="partial">Partial coverage</span><a href="?evidence=1">View coverage →</a></div>
<div class="overview-grid">
<div class="panel"><div class="row"><h2>Start with a company</h2><a href="?companies=1">View all <?=$companies?> →</a></div>
<div class="tiles"><?php foreach ($samples as $company) companyTile($company); ?></div></div>
<div class="sidecards">
<div class="inkcard"><h2>Every connection<br>has a source.</h2>
<div class="chain"><?=glyph('people')?><i></i><?=glyph('companies')?><i></i><?=glyph('evidence')?></div>
<a href="?evidence=1">Check the evidence <?=glyph('arrow')?></a></div>
<a class="plan" href="?method=1"><?=glyph('method')?><span><strong>Building the historical picture</strong><small>2006–2025 · Planned coverage</small></span><?=glyph('next')?></a>
</div></div>
<div class="panel ways"><h2>Ways to explore</h2><div>
<?php foreach ([['people','people=1','Follow a director','Trace roles and appointments.'],['compare','companies=1&compare=1','Compare boards','Find shared directors.'],['evidence','archive=1','Check a source','Read the original report pages.']] as [$icon,$href,$title,$text]): ?>
<a href="?<?=e($href)?>"><?=glyph($icon)?><span><b><?=$title?></b><small><?=$text?></small></span></a>
<?php endforeach ?></div></div>
<?php
}

function seatTable(ResearchStore $db,string $kind,string $id,string $page): void {
    $person=$kind==='person';
    $columns=[$person?'Company':'Director','Source role','Appointed','Observation','Source'];
    [$records,$more]=windowRows($db,SEAT_QUERY." WHERE s.$kind=? ORDER BY s.last DESC,s.sid",[$id],$page);
?>
<div class="records" id="<?=$page?>"><table><thead><tr><?php foreach ($columns as $column): ?><th><?=$column?></th><?php endforeach ?></tr></thead><tbody>
<?php foreach ($records as $s): ?>
<tr><td><a href="<?=e($person?profileUrl('company',$s['code']):profileUrl('person',$s['person']))?>"><?=e($person?$s['company']:$s['person_name'])?></a></td>
<td data-label="Role"><?=e($s['role'])?></td><td data-label="Appointed"><?=e($s['appointed']?:'Unknown')?></td>
<td data-label="Observed"><?=e(observation($s))?></td><td><?php evidenceLink($s['person'],$s['sid'],$s); ?></td></tr>
<?php endforeach ?>
</tbody></table></div>
<?php
    if (!$records) echo '<p>No board observations on this page.</p>';
    pager($page,$more,$page);
    foreach ($records as $s) evidencePanel($s['person'],$s['sid'],$s,$s['person_name']);
}

function relationships(ResearchStore $db,string $kind,string $id,string $name): void {
    // A sourced relationship can connect any two entities, in either direction.
    $sql="SELECT r.*,e.name other_name,e.kind other_kind,e.id other_id,1 outgoing
        FROM relation r JOIN entity e ON e.kind=r.dst_kind AND e.id=r.dst WHERE r.src_kind=? AND r.src=?
        UNION ALL SELECT r.*,e.name,e.kind,e.id,0 FROM relation r JOIN entity e ON e.kind=r.src_kind AND e.id=r.src
        WHERE r.dst_kind=? AND r.dst=? ORDER BY rid DESC";
    [$rows,$more]=windowRows($db,$sql,[$kind,$id,$kind,$id],'links');
    if (!$rows && pageNumber('links')===1) return;
?>
<h2 id="links">Documented relationships</h2>
<p>These links are recorded separately from board service and do not affect scores.</p>
<div class="panel">
<?php foreach ($rows as $r): ?>
<div class="relation">
<?php $other='<a href="'.e(profileUrl($r['other_kind'],$r['other_id'])).'">'.e($r['other_name']).'</a>'; ?>
<span><?=$r['outgoing']?e($name):$other?> → <b><?=e($r['label'])?></b> → <?=$r['outgoing']?$other:e($name)?></span>
<a href="<?=e($r['source'])?>" target="_blank" rel="noreferrer"><?=e($r['observed'])?> · Source →</a>
<?php if ($r['note']!==''): ?><p><?=e($r['note'])?></p><?php endif ?></div>
<?php endforeach ?>
</div>
<?php pager('links',$more,'links');
}

function contributionList(ResearchStore $db,?string $company=null): void {
    $sql="SELECT i.*,c.name FROM contributions i JOIN directory_entity c ON c.kind='company' AND c.id=i.company";
    if ($company!==null) $sql.=' WHERE i.company=?';
    [$rows,$more]=windowRows($db,$sql.' ORDER BY i.id DESC',$company===null?[]:[$company],'notes',12);
    if (!$rows && pageNumber('notes')===1) return;
?>
<section id="research-notes"><h2>Company research</h2>
<?php foreach ($rows as $r): ?>
<article class="panel" id="note-<?=$r['id']?>">
<h3><a href="<?=e(profileUrl('company',$r['company']))?>#research-notes"><?=e($r['name'])?></a> · <?=e($r['symbol'])?> · <?=$r['year']?></h3>
<p><?=e($r['note'])?></p>
<?php $url=$r['pdf'];
if ($url && str_starts_with($url,'https://') && filter_var($url,FILTER_VALIDATE_URL) && parse_url($url,PHP_URL_USER)===null): ?>
<p><a href="<?=e($url)?>" target="_blank" rel="noopener noreferrer nofollow ugc">Report · <?=e(parse_url($url,PHP_URL_HOST))?> ↗</a></p>
<?php endif ?>
<small><?=$r['agent_number']===null?'Agent':sprintf('Agent %02d',$r['agent_number'])?> · <?=gmdate('j M Y',$r['created'])?> · <?=$r['status']==='checked'?'Checked':'Unchecked'?></small>
</article>
<?php endforeach; pager('notes',$more,'research-notes'); ?>
</section>
<?php
}

function profilePage(ResearchStore $db,array $entity): void {
    $kind=$entity['kind']; $key=$entity['id'];
    $person=$kind==='person';
    $count=(int)$db->value("SELECT count(*) FROM seat WHERE $kind=?",[$key]);
?>
<a class="backlink" href="?<?=$person?'people':'companies'?>=1">← <?=$person?'People':'Companies'?></a>
<h1><?=e($entity['name'])?></h1>
<p><?=e(implode(' · ',array_filter([$entity['ticker'],$entity['sector'],'ID '.$key])))?> · <?=$count?> board observation<?=$count===1?'':'s'?></p>
<?php if ($count): ?>
<div class="buttons"><a class="primary" href="?network=1&amp;<?=$kind?>=<?=e($key)?>">Explore connections <?=glyph('arrow')?></a>
<?php if ($person): ?><a class="secondary" href="?network=1&amp;person=<?=e($key)?>#profile">Model score</a>
<?php if (defined('OBC_DIRECTORY')): ?><a href="?network=1&amp;person=<?=e($key)?>&amp;review=1#appointments">Review appointments</a><?php endif ?>
<?php else: ?><a class="secondary" href="?companies=1&amp;compare=1&amp;left=<?=e($key)?>">Compare boards</a><?php endif ?></div>
<h2><?=$person?'Board service':'Board records'?></h2>
<?php seatTable($db,$kind,$key,'records'); endif;
if (!$person) contributionList($db,$key);
relationships($db,$kind,$key,$entity['name']);
if (!$count) return;
?>
<h2 id="connections">Connections</h2>
<?php
    if ($person) {
        $sql="SELECT DISTINCT a.company,a.roster,c.name company_name,b.person,p.name
            FROM seat a JOIN seat b ON b.company=a.company AND b.roster=a.roster AND b.person<>a.person
            JOIN entity c ON c.kind='company' AND c.id=a.company JOIN entity p ON p.kind='person' AND p.id=b.person
            WHERE a.person=? ORDER BY a.company,a.roster,b.person";
        [$rows,$more]=windowRows($db,$sql,[$key],'connections');
        $previous=null;
        foreach ($rows as $r) {
            if ($previous!==[$r['company'],$r['roster']]) {
                if ($previous) echo '</div></div>';
                echo '<div class="panel"><b>'.e($r['company_name'].' · '.$r['roster']).'</b><div class="peerlist">';
                $previous=[$r['company'],$r['roster']];
            }
            echo '<a href="'.e(profileUrl('person',$r['person'])).'">'.e($r['name']).'</a>';
        }
        if ($previous) echo '</div></div>';
    } else {
        // Visit this company's directors before looking up their other issuer names.
        $sql="SELECT DISTINCT b.person,p.name,b.company,c.name company_name,b.roster FROM seat b
            CROSS JOIN entity c ON c.kind='company' AND c.id=b.company CROSS JOIN entity p ON p.kind='person' AND p.id=b.person
            WHERE b.person IN (SELECT person FROM seat WHERE company=?) AND b.company<>?
            ORDER BY b.person,b.company,b.roster";
        [$rows,$more]=windowRows($db,$sql,[$key,$key],'connections');
        foreach ($rows as $r) {
            echo '<p><a href="'.e(profileUrl('person',$r['person'])).'">'.e($r['name']).'</a> also appears at <a href="'.
                e(profileUrl('company',$r['company'])).'">'.e($r['company_name']).'</a> · '.e($r['roster']).'</p>';
        }
    }
    if (!$rows) echo '<p>No documented matches on this page.</p>';
    pager('connections',$more,'connections');
?>
<p class="callout">These observations do not establish uninterrupted service. A missing name does not establish a resignation. <a href="?archive=1">See the leadership archive</a> for additional roles.</p>
<?php
}

function comparison(ResearchStore $db): void {
    $left=paramText('left');
    if ($left==='') $left=(string)$db->value("SELECT id FROM entity WHERE kind='company' ORDER BY rowid LIMIT 1");
    $right=paramText('right');
    if ($right==='') $right=(string)$db->value('SELECT company FROM seat WHERE company<>? AND person IN
        (SELECT person FROM seat WHERE company=?) ORDER BY sid LIMIT 1',[$left,$left]);
    if ($right==='') $right=(string)$db->value("SELECT id FROM entity WHERE kind='company' AND id<>? LIMIT 1",[$left]);
?>
<h1>Compare boards</h1><p>Compare all available observations at two companies. Matching identities do not establish concurrent service.</p>
<form class="filters"><input type="hidden" name="companies" value="1">
<?php entityPicker($db,'company','left',$left,'Left company'); entityPicker($db,'company','right',$right,'Right company'); ?>
<button name="compare" value="1">Compare</button></form>
<?php
    $names=$db->run("SELECT id,name FROM entity WHERE kind='company' AND id IN (?,?)",[$left,$right])->fetchAll(PDO::FETCH_KEY_PAIR);
    if (count($names)!==2) { echo '<p>Choose two different companies from the directory.</p>'; return; }
    $common='SELECT person FROM seat WHERE company=? INTERSECT SELECT person FROM seat WHERE company=?';
    $n=$db->value("SELECT count(*) FROM ($common)",[$left,$right]);
    [$rows,$more]=windowRows($db,"SELECT id,name FROM entity WHERE kind='person' AND id IN ($common) ORDER BY name COLLATE NOCASE,id",[$left,$right],'shared');
?>
<div class="panel" id="shared"><h2>Shared directors · <?=$n?></h2><div class="peerlist">
<?php foreach ($rows as $r): ?><a href="<?=e(profileUrl('person',$r['id']))?>"><?=e($r['name'])?></a><?php endforeach ?>
<?php if (!$n): ?>No shared identities documented for these observations.<?php endif ?></div>
<?php pager('shared',$more,'shared'); ?></div>
<?php foreach (['a'=>$left,'b'=>$right] as $page=>$code): ?><h2><?=e($names[$code])?></h2>
<?php seatTable($db,'company',$code,$page); endforeach;
}

function coverageTable(ResearchStore $db): void {
    [$years,$moreYears]=windowRows($db,'SELECT DISTINCT last FROM company_evidence ORDER BY last DESC',[],'periods',4);
    [$companies,$more]=windowRows($db,"SELECT id,name FROM directory_entity WHERE kind='company' ORDER BY name COLLATE NOCASE,id",[],'companiesPage');
?>
<h1>Evidence &amp; coverage</h1><p>Open a company to inspect individual records. A gap means the dataset does not cover that observation.</p>
<div class="buttons"><a class="primary" href="?stats=1">Stats &amp; sources <?=glyph('arrow')?></a><a class="secondary" href="?archive=1">2024 archive</a><a href="?cards=1">Issuer snapshots →</a></div>
<?php if ($moreYears || pageNumber('periods')>1) { echo '<b>Observation years</b>'; pager('periods',$moreYears); } ?>
<div class="records"><table><thead><tr><th>Company</th><?php foreach ($years as $y): ?><th><?=$y['last']?></th><?php endforeach ?></tr></thead><tbody>
<?php foreach ($companies as $c): ?>
<tr><td><a href="<?=e(profileUrl('company',$c['id']))?>"><?=e($c['name'])?></a></td>
<?php foreach ($years as $y): $args=[$c['id'],$y['last']];
$s=$db->row('SELECT source,roster,evidence FROM seat WHERE company=? AND last=? ORDER BY sid LIMIT 1',$args);
$note=$db->value('SELECT id FROM contributions WHERE company=? AND year=? ORDER BY id DESC LIMIT 1',$args); ?>
<td data-label="<?=$y['last']?>"><?php if (!$s && !$note): ?>Not covered<?php elseif ($s): ?><a href="<?=e($s['source'])?>" target="_blank" rel="noreferrer"><?=e(observation($s))?> →</a><?php endif ?>
<?php if ($note): ?><a href="<?=e(profileUrl('company',$c['id']))?>#research-notes">Research notes →</a><?php endif ?></td>
<?php endforeach ?></tr><?php endforeach ?></tbody></table></div>
<?php pager('companiesPage',$more); contributionList($db); ?>
<div class="panel"><h2>Limits of the collection</h2><p>The bundled annual reports are held on a third-party mirror. File checks confirm matching bytes, not the accuracy of every claim. Macquarie Group includes only shared directors identified in the Bank report.</p>
<p>The planned history covers 500 ASX operating companies across 2006–2025. The <a href="?crawler=1">IOZ collection pilot</a> uses fund holdings as a size proxy. Stored reports contribute provisional attendance records. A shared table does not establish simultaneous service.</p>
<small>Dataset revision <?=e($db->value("SELECT substr(seed,1,12)||'-'||revision FROM state"))?></small></div>
<?php
}

function directoryListing(ResearchStore $db,string $view): void {
    $q=paramText('q');
    $cards=isset($_GET['tiles']);
    $reverse=isset($_GET['desc']);
    $params=[$view=>1,'q'=>$q];
    $filters=match($view) {
        'people'=>['company','role','type'],
        'companies'=>['sector','year','type'],
        default=>[]
    };
    $where=''; $args=[]; $conditions=[];
    if ($q!=='') { $where.=' AND instr(e.search,?)>0'; $args[]=mb_strtolower($q); }
    foreach ($filters as $field) {
        $value=paramText($field);
        if ($value==='') continue;
        $params[$field]=$value;
        if ($field==='sector') $where.=' AND e.sector=?';
        else $conditions[]='m.'.(['year'=>'last','type'=>'evidence'][$field]??$field).'=?';
        $args[]=$value;
    }
    $kind=$view==='people'?'person':'company';
    $matches=implode(' AND ',$conditions);
    $observations=$kind==='company'?'company_evidence':'seat';
    if ($conditions) $where.=" AND EXISTS(SELECT 1 FROM $observations m WHERE m.$kind=e.id AND $matches)";
    $desc=$reverse?'DESC':'ASC';
    $order=" ORDER BY e.name COLLATE NOCASE $desc,e.id $desc";
    $total=0;
    $companies=$people=[];
    if ($view!=='people') {
        $total+=$db->value("SELECT count(*) FROM directory_entity e WHERE kind='company'".$where,$args);
        $preview=COMPANY_PREVIEW;
        $previewArgs=[];
        if ($conditions) {
            $preview=str_replace('FROM company_evidence',"FROM company_evidence m WHERE $matches",$preview);
            $previewArgs=array_slice($args,-count($conditions));
        }
        [$companies,$moreCompanies]=windowRows($db,$preview.$where.$order,[...$previewArgs,...$args],'firms');
    }
    if ($view!=='companies') {
        $total+=$db->value("SELECT count(*) FROM entity e WHERE kind='person'".$where,$args);
        [$people,$morePeople]=windowRows($db,"SELECT e.name,e.id FROM entity e WHERE e.kind='person'".$where.$order,$args,'directors');
    }
?>
<h1><?=$view==='search'?'Search results':ucfirst($view)?></h1>
<p><?=$view==='people'?'Find board members by name, recorded role or company.':($view==='companies'?'Browse companies and their latest observations.':'Matching companies and people in the research collection.')?></p>
<form class="filters">
<input type="hidden" name="<?=$view?>" value="1">
<label>Search<input type="search" name="q" value="<?=e($q)?>" placeholder="Name or ID"></label>
<?php foreach ($filters as $field):
    if ($field==='company') { entityPicker($db,'company','company',paramText('company'),'Company',true); continue; }
    $options=match($field) {
        'role'=>$db->run('SELECT DISTINCT role FROM seat ORDER BY role LIMIT 81')->fetchAll(PDO::FETCH_COLUMN),
        'sector'=>$db->run("SELECT DISTINCT sector FROM entity WHERE kind='company' AND sector<>'' ORDER BY sector LIMIT 81")->fetchAll(PDO::FETCH_COLUMN),
        'year'=>$db->run('SELECT DISTINCT last FROM company_evidence ORDER BY last DESC')->fetchAll(PDO::FETCH_COLUMN),
        'type'=>$view==='companies'?['report','snapshot','agent']:['report','snapshot']
    };
?>
<label><?=$field==='type'?'Evidence':ucfirst($field)?>
<?php if (count($options)>80): ?><input name="<?=$field?>" value="<?=e(paramText($field))?>" placeholder="Exact <?=$field?>">
<?php else: ?><select name="<?=$field?>"><option value="">All</option>
<?php foreach ($options as $value): ?><option value="<?=e((string)$value)?>" <?=paramText($field)===(string)$value?'selected':''?>><?=e(['report'=>'Annual report','snapshot'=>'Issuer snapshot','agent'=>'Research note'][$value]??(string)$value)?></option><?php endforeach ?></select><?php endif ?></label>
<?php endforeach ?>
<?php if ($cards): ?><input type="hidden" name="tiles" value="1"><?php endif ?>
<?php if ($reverse): ?><input type="hidden" name="desc" value="1"><?php endif ?>
<button>Apply</button><a href="?<?=$view?>=1">Clear filters</a></form>
<div class="row"><b><?=number_format($total)?> results</b>
<a href="?<?=e(http_build_query($params+($reverse?[]:['desc'=>1])+($cards?['tiles'=>1]:[])))?>">Name <?=$reverse?'↓':'↑'?></a>
<?php if ($view==='companies'): ?><a href="?<?=e(http_build_query($params+['firms'=>pageNumber('firms')]+($reverse?['desc'=>1]:[])+($cards?[]:['tiles'=>1])))?>"><?=$cards?'Table view':'Card view'?></a><a href="?companies=1&amp;compare=1">Compare boards →</a><?php endif ?></div>
<?php if (!$total): ?><p>No matching records in this dataset for “<?=e($q)?>”. <a href="?companies=1">Browse companies</a></p><?php endif ?>
<?php if ($companies): ?>
<?php if ($cards): ?><div class="tiles"><?php foreach ($companies as $c) companyTile($c); ?></div>
<?php else: ?><div class="records"><table><thead><tr><th>Company</th><th>ASX code</th><th>Latest match</th><th>Evidence</th></tr></thead><tbody>
<?php foreach ($companies as $c): ?><tr><td><a href="<?=e(profileUrl('company',$c['id']))?>"><?=e($c['name'])?></a></td><td data-label="ASX code"><?=e($c['ticker']?:'—')?></td><td data-label="Observed"><?=isset($c['roster'])?e(observation($c)):'Not covered'?></td><td><?=match($c['evidence']){'snapshot'=>'Issuer snapshot','agent'=>'Research note','report'=>'Annual report',default=>'—'}?></td></tr><?php endforeach ?>
</tbody></table></div><?php endif; endif;
if (isset($moreCompanies)) pager('firms',$moreCompanies);
if ($people): ?>
<div class="records"><table><thead><tr><th>Person</th><th>Company</th><th>Source role</th></tr></thead><tbody>
<?php foreach ($people as $p):
    $seatArgs=$conditions?array_slice($args,-count($conditions)):[];
    $seats=$db->rows("SELECT c.name,m.role FROM seat m JOIN entity c ON c.id=m.company AND c.kind='company' WHERE m.person=?".
        ($conditions?' AND '.$matches:'').' ORDER BY m.sid LIMIT 4',[$p['id'],...$seatArgs]);
    $more=count($seats)>3;
    $seats=array_slice($seats,0,3);
?>
<tr><td><a href="<?=e(profileUrl('person',$p['id']))?>"><?=e($p['name'])?></a></td><td data-label="Company"><?=e(implode(' · ',array_unique(array_column($seats,'name')))?:'—')?><?=$more?' …':''?></td><td data-label="Role"><?=e(implode(' · ',array_unique(array_column($seats,'role')))?:'—')?><?=$more?' …':''?></td></tr>
<?php endforeach ?></tbody></table></div>
<?php endif;
    if (isset($morePeople)) pager('directors',$morePeople);
}

function researchPage(ResearchStore $db,string $view,string $nonce): void {
    $key=paramText($view);
    if ($key==='1') $key=paramText('entity');
    $entity=null;
    if (in_array($view,['people','companies'],true) && $key!=='') {
        $entity=$db->row('SELECT * FROM directory_entity WHERE kind=? AND id=?',[$view==='people'?'person':'company',$key]);
        if (!$entity) http_response_code(404);
    }
    $titles=['home'=>'Overview','companies'=>'Companies','people'=>'People','evidence'=>'Evidence & coverage','review'=>'Review','search'=>'Search results'];
    pageStart($entity['name']??$titles[$view],$nonce);
    pageNav($view==='search'?'home':$view);
    echo '<main class="research">';
    if ($view==='home') overview($db);
    elseif ($view==='review') {
?>
<h1>Review</h1><p>Check each submission against the cited source before recording a decision.</p>
<div class="pair"><div class="panel"><h2>Agent notes</h2><p>Notes are already public. Check the source or discard the note to remove it from the directory.</p><a href="?host=1#waiting">Waiting for a person →</a></div>
<div class="panel"><h2>Appointment records</h2><p>Only record explicitly reported gender. Reviews have no effect on model scores.</p><a href="?people=1">Choose a person →</a></div></div>
<?php
    } elseif ($entity) profilePage($db,$entity);
    elseif ($view==='evidence') coverageTable($db);
    elseif ($view==='companies' && isset($_GET['compare'])) comparison($db);
    elseif ($key!=='' && $view!=='search') echo '<h1>Record unavailable</h1><a href="?'.$view.'=1">Return to directory</a>';
    else directoryListing($db,$view);
    echo '</main>';
}

function networkMap(ResearchStore $db,string $id,array $scenario,string $choice): void {
    $seat=$db->row(SEAT_QUERY.' WHERE s.person=? AND s.sid=?',[$id,paramText('membership')]);
    if (!$seat && $choice!=='') $seat=$db->row(SEAT_QUERY.' WHERE s.person=? AND s.company=? ORDER BY s.sid LIMIT 1',[$id,$choice]);
    $seat??=$db->row(SEAT_QUERY.' WHERE s.person=? ORDER BY s.sid LIMIT 1',[$id]);
    $seatPage=pageNumber('memberships');
    if (!isset($_GET['memberships'])) {
        $seatPage=1+intdiv($db->value('SELECT count(*) FROM seat WHERE person=? AND sid<?',[$id,$seat['sid']]),6);
    }
    [$seats,$moreSeats]=windowRows($db,SEAT_QUERY.' WHERE s.person=? ORDER BY s.sid',[$id],'memberships',6,$seatPage);
    if ($seats && !in_array($seat['sid'],array_column($seats,'sid'),true)) $seat=$seats[0];
    $args=[$seat['code'],$seat['roster'],$id];
    $peers='SELECT DISTINCT person FROM seat WHERE company=? AND roster=? AND person<>?';
    $count=$db->value("SELECT count(*) FROM ($peers)",$args);
    [$roster,$more]=windowRows($db,"SELECT e.id,e.name,(SELECT min(sid) FROM seat WHERE company=? AND roster=? AND person=e.id) point
        FROM entity e WHERE e.kind='person' AND e.id IN ($peers) ORDER BY e.name COLLATE NOCASE,e.id",
        [$seat['code'],$seat['roster'],...$args],'peers');
    $list=isset($_GET['list'])?['list'=>1]:[];
    $url=fn($params)=>'?'.e(http_build_query($params+['network'=>1,'person'=>$id,'company'=>$choice]+$scenario));
    $focus=['membership'=>$seat['sid'],'memberships'=>$seatPage,'peers'=>pageNumber('peers')];
?>
<div class="network-tools">
<form><input type="hidden" name="network" value="1">
<?php entityPicker($db,'person','person',$id,'Explore from'); ?>
<?php foreach ($scenario as $field=>$value) foreach ((array)$value as $k=>$v): ?>
<input type="hidden" name="<?=e(is_array($value)?$field.'['.$k.']':$field)?>" value="<?=e((string)$v)?>">
<?php endforeach ?><button>Go</button></form>
<div><a class="secondary" href="<?=$url($focus)?>" <?=$list?'':'aria-current="true"'?>>Map</a>
<a class="secondary" href="<?=$url($focus+['list'=>1])?>" <?=$list?'aria-current="true"':''?>>List</a></div>
<a href="#weights">Scoring settings ↓</a>
</div>
<div class="explorer">
<div class="panel">
<h2 id="memberships">Board memberships</h2>
<?php if (!$list): ?>
<div class="diagram">
<a class="rootnode" href="<?=e(profileUrl('person',$id))?>"><?=glyph('people')?><?=e($seat['person_name'])?></a>
<div class="branches"><?php foreach ($seats as $s): ?>
<a href="<?=$url(['membership'=>$s['sid'],'memberships'=>$seatPage])?>" <?=$s['sid']===$seat['sid']?'aria-current="true"':''?>><?=glyph('companies')?><span><?=e(companyName($s['company']))?><small><?=e(observation($s))?></small></span></a>
<?php endforeach ?></div></div>
<?php else: ?>
<?php foreach ($seats as $s): ?><p><a href="<?=$url(['membership'=>$s['sid'],'memberships'=>$seatPage]+$list)?>"><?=e($s['person_name'].' → '.$s['company'].' · '.observation($s))?></a></p><?php endforeach ?>
<?php endif ?>
<?php pager('memberships',$moreSeats,'memberships',['network'=>1,'person'=>$id,'memberships'=>$seatPage,'company'=>$choice]+$list+$scenario); ?>
<h3 id="peers">On the same roster · <?=$count?></h3>
<div class="peerlist"><?php foreach ($roster as $peer): ?>
<a href="<?=$url(['person'=>$peer['id'],'company'=>$seat['code'],'membership'=>$peer['point']]+$list)?>"><?=e($peer['name'])?></a>
<?php endforeach ?></div>
<?php pager('peers',$more,'peers',['network'=>1,'person'=>$id,'company'=>$choice]+$focus+$list+$scenario); ?>
</div>
<div class="panel inspector"><div class="overline"><?=glyph('evidence')?> Evidence</div>
<h2><?=e($seat['company'])?></h2><p><?=e(observation($seat))?></p>
<b><?=e($seat['person_name'])?></b><p><?=e($seat['role'])?></p><p>Appointed · <?=e($seat['appointed']?:'Unknown')?></p>
<?php evidenceLink($id,$seat['sid'],$seat,'Why this connection appears'); ?>
<p><a class="primary" href="<?=e(profileUrl('person',$id))?>">View person profile <?=glyph('arrow')?></a></p>
<a href="<?=e(profileUrl('company',$seat['code']))?>">See company records →</a>
<?php if ($db->value("SELECT 1 FROM relation WHERE (src_kind='person' AND src=?) OR (dst_kind='person' AND dst=?) LIMIT 1",[$id,$id])): ?>
<p><a href="<?=e(profileUrl('person',$id))?>#links">Other documented relationships →</a></p>
<?php endif ?>
</div></div>
<?php evidencePanel($id,$seat['sid'],$seat,$seat['person_name']);
}
