<?php
declare(strict_types=1);
if (PHP_SAPI !== "cli") exit;
define('OBC_NETWORK_TEST',true);
require __DIR__.'/public/index.php';

function expectPilot(bool $result): void {
    if (!$result) throw new RuntimeException('Failed check at '.debug_backtrace()[0]['line']);
}
foreach (PilotSource::CSL_ARCHIVE as $year=>$url) {
    expectPilot(PilotSource::issuerPdf($url,'CSL',$year));
    expectPilot(!PilotSource::issuerPdf($url,'CSL',$year+1));
    expectPilot(!PilotSource::issuerPdf($url,'MQG',$year));
    expectPilot(!PilotSource::issuerPdf($url.'?extra=1','CSL',$year));
    expectPilot(!PilotSource::issuerPdf(str_replace('ListPage','Other',$url),'CSL',$year));
}
$issuerCases=[
    ['WES',2024,'2024-annual-report-(including-appendix-4e).pdf'],
    ['TLS',2021,'0821-TEL-AR-2021-FINAL-Singles.pdf'],
    ['TLS',2022,'TEL-AR-2022-Pages-FINAL.pdf'],
    ['NAB',2019,'2019-annual-financial-report-pdf.pdf'],
    ['NAB',2021,'2021-annual-financial-report.pdf']
];
foreach ($issuerCases as [$ticker,$year,$file]) {
    $prefix='https://'.PilotSource::ISSUERS[$ticker].'/reports/';
    expectPilot(PilotSource::issuerPdf($prefix.$file,$ticker,$year));
    expectPilot(!PilotSource::issuerPdf($prefix.$file,$ticker,$year+1));
    foreach (['../','%2F','(other)'] as $bad) expectPilot(!PilotSource::issuerPdf($prefix.$bad.$file,$ticker,$year));
    expectPilot(!PilotSource::issuerPdf($prefix.$file.'?next=1',$ticker,$year));
    expectPilot(!PilotSource::issuerPdf('https://www.bhp.com/'.$file,'BHP',$year));
}
function holdings(string $day): string {
    $csv='Fund Holdings as of '.date('d-M-Y',strtotime($day))."\n";
    for ($i=100;$i<260;$i++) $csv.="A$i,Company $i,Sector,Equity,$i,1.2,,,,,ASX - All Markets\n";
    return $csv;
}
try {
    PilotSource::ranking(holdings('20231229'),2025);
    expectPilot(false);
} catch (RuntimeException $ex) { expectPilot(str_contains($ex->getMessage(),'date')); }
$report='<a href="displayAnnouncement.do?display=pdf&amp;idsId=123">2023 Annual Report</a>';
expectPilot(str_contains(PilotSource::report('(RIO) 01/01/2024 '.$report,'RIO',2023)['listing'],'123'));
$at=new DateTimeImmutable('2026-06-15 09:00',new DateTimeZone('Australia/Sydney'));
expectPilot(PilotPace::decision($at,0,0,0,true)===null);
foreach (['-1 minute','+8 hours','-1 day'] as $offset) expectPilot(str_starts_with(PilotPace::decision($at->modify($offset),0,0,0,true),'Outside'));
expectPilot(PilotPace::decision($at,$at->getTimestamp()+5,0,0,true)!==null);
expectPilot(PilotPace::decision($at,0,80,0,false)!==null);
expectPilot(PilotPace::decision($at,0,0,20,true)==='Daily PDF limit reached.');
expectPilot(PilotPace::decision($at,0,0,20,false)===null);
foreach (['-1 day','+8 hours','-1 minute'] as $offset) {
    $closed=$at->modify($offset);
    expectPilot(PilotPace::decision($closed,0,0,0,true,true)===null);
    expectPilot(PilotPace::decision($closed,0,80,0,false,true)==='Daily request limit reached.');
    expectPilot(PilotPace::decision($closed,0,0,20,true,true)==='Daily PDF limit reached.');
    expectPilot(PilotPace::decision($closed,$closed->getTimestamp()+10,0,0,false,true)==='Waiting for the next minute.');
}
expectPilot(count(PilotSource::ranking(holdings('20171229')."-,Residual,Sector,Equity,0.06,0.00,,,,,ASX - All Markets\n",2017))===10);
try {
    PilotSource::ranking(holdings('20171229')."-,Unknown,Sector,Equity,1000,3.00,,,,,ASX - All Markets\n",2017);
    expectPilot(false);
} catch (RuntimeException $e) { expectPilot(str_contains($e->getMessage(),'top ten')); }
$table="Board of directors meetings held\nJane Brown 12 12\nAlan Smith 10 12\nJim White 11 12\nLucy Black 10 10\nAndrew Mills 6/6\nRisk Committee 10 10";
$result=PilotSource::attendance(['',$table]);
expectPilot($result['page']===2 && count(json_decode($result['people']))===5);
expectPilot(PilotSource::stripFootnotes(['One Testd','Two King','Three Namee','Four Examplef','Five Testg','Six Testh','Seven Testh'])
    ===['One Test','Two King','Three Name','Four Example','Five Test','Six Test','Seven Test']);
expectPilot(!PilotSource::attendance(['Board of directors meetings held']));
$profiles=PilotSource::attendance([$table,"Jane Brown\nQualifications: BCom\nBiography: Chair since 2020.\nOther Name\nQualifications: PhD"],[3,8]);
$jane=json_decode($profiles['facts'],true)['Jane Brown'];
expectPilot($jane['qualifications']==='BCom' && $jane['bio_page']===8);
// Repeated header pairs must not invert the first pair at a column boundary.
$names="Jane Brown2 9 7 2 1\nNiek Jan van Damme 8 7 1 1\nLUCY BLACK 9 8 1 1\nAndrew Mills3,6 7 6 2 2\nAlan Smith (joined\nMay 2021) 6 6 1 1\nJim White 7 9 2 1";
$header="Board of directors meetings held\nScheduled\nmeetings\nUnscheduled\nmeetings\nHeld2\nAttended Held3\nAttended";
$dates="Jane Brown was appointed as a Director on 5 June 2023. Alan Smith joined the Board on 31 February 2021. Andrew Mills retired from the Board Risk Committee on 1 May 2021.";
$parsed=PilotSource::attendance(["$header\n$names\n$dates"]);
$rows=json_decode($parsed['facts'],true);
expectPilot($rows['Jane Brown']['held']===11 && $rows['Jane Brown']['attended']===8);
expectPilot($rows['Jane Brown']['scheduled']['held']===9 && $rows['Jane Brown']['appointed']==='5 June 2023');
expectPilot($rows['Niek Jan van Damme']['attended']===8 && $rows['Andrew Mills']['held']===9);
expectPilot(!isset($rows['Jim White']['held']) && !isset($rows['Alan Smith']['appointed']) && !isset($rows['Andrew Mills']['departed']));
$legend="Board directors attendance\nA B A B\nColumn A indicates the number of meetings the Director was eligible to attend. Column B indicates the number of meetings attended.";
$ab=PilotSource::attendance(["$legend\n$names"]);
expectPilot(json_decode($ab['facts'],true)['Lucy Black']['attended']===8);
$reverse=PilotSource::attendance(["Board directors attendance\nAttended /\nHeld\n$names"]);
expectPilot(json_decode($reverse['facts'],true)['Jim White']['attended']===7);
expectPilot(!isset(json_decode($result['facts'],true)['Andrew Mills']['attended']));
$profile="Jane Brown\nBCom\nPR RA\nAppointment\nIndependent Non-executive\nDirector since October 2020\nSkills and experience\nJane Brown has worked in banking for over a decade.\nOther text.";
$detail=json_decode(PilotSource::attendance([$table,$profile],[7,22])['facts'],true)['Jane Brown'];
expectPilot($detail['qualifications']==='BCom' && $detail['bio_page']===22 && !isset($detail['appointed']));
$twice=PilotSource::attendance(["$header\n$names\nTotal meetings held\nCommittee meetings\nJane Brown 2 1 1 1"]);
expectPilot(json_decode($twice['facts'],true)['Jane Brown']['held']===11);
$regular=PilotSource::attendance(["Board directors attendance\nRegular Board and Special Board\nNumber of meetings attended by the member/total number of meetings eligible\n".$table]);
$only=json_decode($regular['facts'],true)['Andrew Mills'];
expectPilot($only['regular']['held']===6 && !isset($only['held']));
$noted=PilotSource::attendance(["$legend\nNotes Board\nDirector A B A B\nJane Brown 1 9 7 2 1\nAlan Smith 2 9 9 2 2\nJim White 3 9 8 2 2\nLucy Black 4 8 8 1 1\nAndrew Mills 5 6 6 1 1"]);
expectPilot(json_decode($noted['facts'],true)['Jane Brown']['attended']===7);
echo "PASS split board columns, reversed ratios, dates, footnotes, profile evidence and ambiguous rows\n";
$home=sys_get_temp_dir().'/pilot-'.bin2hex(random_bytes(8));
mkdir($home,0700);
try {
    $requests=[];
    $pilot=new Pilot($home,function($url,$file) use (&$requests) {
        $requests[]=$url;
        if (count($requests)===2) throw new RuntimeException('Source returned HTTP 429',429);
        file_put_contents($file,str_starts_with($url,PilotSource::FUND) ? holdings(substr($url,-8)) : 'No results');
    });
    $pilot->command('start');
    $pilot->command('step');
    $pilot->command('pause');
    $pilot->command('step');
    expectPilot(count($requests)===1 && $pilot->jobs()[1]['symbol']==='A259');
    $pilot->command('start');
    $pilot->scheduled();
    expectPilot($pilot->sql('SELECT last_cron FROM worker')->fetchColumn()>0);
    $pilot->command('retry');
    $years=count(PilotSource::DATES);
    $queued=$years*11;
    expectPilot($pilot->state()==='paused' && count($pilot->jobs())===$years+10);
    $pilot->sql('UPDATE run SET pause_until=0');
    $pilot->command('start');
    for ($i=0;$i<$queued+2;$i++) $pilot->command('step');
    expectPilot($pilot->state()==='finished' && count($requests)===$queued);
    expectPilot($pilot->sql("SELECT COUNT(*) FROM jobs WHERE status='gap'")->fetchColumn()===$years*10);
    $pilot->command('retry');
    $pilot->command('step');
    expectPilot($requests[$queued]===$requests[1] && $pilot->sql('SELECT COUNT(*) FROM events')->fetchColumn()===$queued+1);
    expectPilot(!glob($home.'/pilot-*'));
    $pilot->sql("UPDATE jobs SET status='found',stage='extract',pdf=?,people=?,page=2,digest=? WHERE year=2025 AND place=1",
        ['https://announcements.asx.com.au/asxpdf/20250101/pdf/report.pdf',$result['people'],str_repeat('a',64)]);
    $pilot->sql("UPDATE jobs SET stage='extract',pdf=(SELECT pdf FROM jobs WHERE year=2025 AND place=1) WHERE year=2025 AND place=2");
    $pilot->command('step');
    expectPilot(count($requests)===$queued+1 && str_contains($pilot->jobs()[2]['reason'],'already retrieved'));
    expectPilot(count(pilotGraph($pilot->jobs()))===5);
    expectPilot(PilotSource::attendance([$table],[48])['page']===48);
    $readerHome=sys_get_temp_dir().'/pilot-reader-'.bin2hex(random_bytes(4));
    mkdir($readerHome,0700);
    try {
        $api='https://faas-sgp1-example.doserverless.co/api/v1/namespaces/fn-8d435ad7-7e06-4121-8bf2-17367c77bfd8/actions/pdf/read';
        RemoteRead::save($readerHome,$api,'Basic '.str_repeat('a',24),str_repeat('b',16));
        expectPilot(RemoteRead::configured($readerHome));
        $pair='8d435ad7-7e06-4121-8bf2-17367c77bfd8:'.str_repeat('b',32);
        foreach ([$pair,base64_encode($pair),'authorization: Basic '.base64_encode($pair)] as $credential) {
            RemoteRead::save($readerHome,$api,$credential,str_repeat('b',16));
            expectPilot(RemoteRead::load($readerHome)['token']==='Basic '.base64_encode($pair));
        }
        try {
            RemoteRead::save($readerHome,'https://example.com/read','Basic '.str_repeat('a',24),str_repeat('b',16));
            expectPilot(false);
        } catch (RuntimeException $ex) {
            expectPilot(str_contains($ex->getMessage(),'not in the expected form'));
        }
        $pdf='https://announcements.asx.com.au/asxpdf/20250101/pdf/abc.pdf';
        $seen=[];
        $pilot2=new Pilot($readerHome,function () { throw new RuntimeException('downloaded'); },function ($id,$url) use (&$seen,$table) {
            $seen[]=[$id,$url];
            if (!$id) return ['state'=>'wait','id'=>str_repeat('c',32)];
            return ['state'=>'ready','sha256'=>str_repeat('d',64),'bytes'=>1200,'pages'=>[['n'=>48,'text'=>$table]],'truncated'=>false];
        });
        $pilot2->sql("UPDATE jobs SET status='found' WHERE place=0");
        $pilot2->sql("UPDATE run SET state='running'");
        $pilot2->sql("INSERT INTO jobs(year,place,symbol,name,weight,stage,status,pdf) VALUES(2025,1,'CBA','Bank',1,'extract','pending',?)",[$pdf]);
        $pilot2->command('step');
        $waiting=$pilot2->sql('SELECT * FROM jobs WHERE place=1')->fetch();
        expectPilot($pilot2->state()==='running' && $waiting['status']==='running' && $waiting['remote']===str_repeat('c',32) && $seen[0][0]===null);
        $pilot2->command('step');
        $done=$pilot2->sql('SELECT * FROM jobs WHERE place=1')->fetch();
        expectPilot($done['status']==='found' && (int)$done['page']===48 && count(json_decode($done['people']))===5 && $done['remote']===null);
        expectPilot($seen[1][0]===str_repeat('c',32) && $pilot2->state()==='finished');
    } finally {
        unset($pilot2);
        foreach (glob($readerHome.'/*') ?: [] as $path) if (is_file($path)) unlink($path);
        @rmdir($readerHome);
    }
    $storeHome=sys_get_temp_dir().'/pilot-store-'.bin2hex(random_bytes(4));
    mkdir($storeHome,0700);
    try {
        $secret=str_repeat('a',43);
        ReportStore::save($storeHome,'sjhd8w82','syd1','DOAAAAAAAAAAAAAAAAAA',$secret);
        expectPilot(ReportStore::configured($storeHome) && ReportStore::status($storeHome)['key']==='DOAAAAAAAAAAAAAAAAAA' && !array_key_exists('secret', ReportStore::status($storeHome)));
        try {
            ReportStore::save($storeHome,'Bad','syd1','DOAAAAAAAAAAAAAAAAAA',$secret);
            expectPilot(false);
        } catch (RuntimeException $ex) {
            expectPilot(str_contains($ex->getMessage(),'not in the expected form'));
        }
        $stored='';
        $pilot3=new Pilot($storeHome,function ($url,$file) { file_put_contents($file,"%PDF-1.4\n%%EOF\n"); },null,function ($config,$object) use (&$stored) { $stored=$object; });
        $pilot3->sql("UPDATE run SET state='running'");
        $pilot3->sql("INSERT INTO jobs(year,place,symbol,name,weight,stage,status,pdf) VALUES(2025,1,'CBA','Bank',1,'extract','found',?)",[$pdf]);
        $pilot3->command('step');
        $kept=$pilot3->sql('SELECT * FROM jobs WHERE place=1')->fetch();
        expectPilot($kept['status']==='found' && $kept['object']===$stored && str_starts_with($stored,'asx/2025/CBA/'));
        // The reader must confirm the stored file before the catalogue can use its names.
        $pilot3->sql("UPDATE jobs SET status='pending' WHERE place=1");
        $table=str_replace("meetings held","meetings held\nAttended Held",$table);
        $reader=function($id,$url,$storedUrl) use ($table,$kept) {
            expectPilot(str_contains($storedUrl,'digitaloceanspaces.com'));
            return ['state'=>'ready','bytes'=>100,'sha256'=>$kept['digest'],'pages'=>[['n'=>20,'text'=>$table]]];
        };
        $process=new Pilot($storeHome,fn()=>throw new RuntimeException('unexpected source fetch'),$reader);
        $process->command('step');
        expectPilot($process->sql('SELECT status FROM jobs WHERE place=1')->fetchColumn()==='found');
        for ($pass=0;$pass<2;$pass++) {
            $catalogue=new ResearchStore($storeHome,[],[],$storeHome);
            expectPilot((int)$catalogue->value('SELECT count(*) FROM seat')===5);
            expectPilot((int)$catalogue->value('SELECT count(*) FROM baseline')===5);
            unset($catalogue);
        }
        $extra=$reader(null,$pdf,'digitaloceanspaces.com');
        $extra['pages'][0]['n']=21;
        try { $process->acceptReading(2025,1,$extra,true); expectPilot(false); }
        catch (RuntimeException $e) { expectPilot(str_contains($e->getMessage(),'page changed')); }
        $extra['pages'][0]['n']=20;
        $extra['pages'][0]['text']=str_replace(['Risk Committee','Andrew Mills 6/6','Lucy Black 10 10'],
            ["Alice Jones 9/9\nRisk Committee",'Andrew Mills 5/6',''],$table);
        $extra['pages'][]=['n'=>22,'text'=>"Jane Brown\nQualifications: BCom\nAlan Smith\nQualifications: LLB"];
        $catalogue=new ResearchStore($storeHome,[],[],$storeHome);
        $catalogue->exec("UPDATE seat SET note='Manual' WHERE person IN (SELECT id FROM entity WHERE name='Alan Smith')");
        unset($catalogue);
        for ($pass=0;$pass<2;$pass++) {
            $process->acceptReading(2025,1,$extra,true);
            expectPilot((int)$process->sql('SELECT count(*) FROM reading_history')->fetchColumn()===1);
            $catalogue=new ResearchStore($storeHome,[],[],$storeHome);
            expectPilot((int)$catalogue->value('SELECT count(*) FROM seat')===6);
            expectPilot((int)$catalogue->value("SELECT count(*) FROM seat WHERE note LIKE '%BCom' OR note='Manual'")===2);
            expectPilot((int)$catalogue->value("SELECT count(*) FROM seat WHERE note LIKE '%6/6.%'")===1);
            unset($catalogue);
        }
        $process->sql("UPDATE run SET state='running'");
        $claim=BrowserRead::claim($process);
        expectPilot(isset($claim['lease']) && BrowserRead::claim($process)['busy']);
        $process->sql('UPDATE archive_reads SET expires=0');
        $again=BrowserRead::claim($process);
        try { BrowserRead::job($process,$claim['lease']); expectPilot(false); }
        catch (RuntimeException $e) { expectPilot($e->getMessage()==='Task expired.'); }
        $enrich=$reader(null,$pdf,'digitaloceanspaces.com');
        $enrich['pages'][0]['text']=str_replace('Risk Committee',"Eric Example 9/9\nRisk Committee",$table);
        $enrich['pages'][]=['n'=>25,'text'=>"Jane Brown\nBSc, MBA\nTerm of office: Director since May 2018.\nIndependent: Yes\nExperience: Ms Brown served on the board for five years.\n"];
        expectPilot(BrowserRead::finish($process,$again['lease'],$enrich)['outcome']==='updated');
        $revised=$process->sql('SELECT * FROM jobs WHERE place=1')->fetch();
        $jf=json_decode($revised['facts'],true)['Jane Brown'];
        expectPilot($jf['qualifications']==='BCom' && $jf['bio_page']===25 && $jf['appointed']==='May 2018');
        expectPilot(!str_contains($revised['people'],'Eric Example'));
        expectPilot(BrowserRead::counts($process)['updated']===1 && BrowserRead::claim($process)['empty']);
        $process->sql("UPDATE run SET state='paused'");
        expectPilot(BrowserRead::claim($process)['paused']);
        $process->command("start");
        echo "PASS archive leases, pause, matched profiles, revisions and duplicate suppression\n";
        $process->sql("UPDATE jobs SET status='pending',digest=? WHERE place=1",[str_repeat('f',64)]);
        $process->command('step');
        expectPilot(str_contains($process->sql('SELECT reason FROM jobs WHERE place=1')->fetchColumn(),'checksum'));
        $reading=$reader(null,$pdf,'digitaloceanspaces.com');
        try { $process->acceptReading(2025,1,$reading); expectPilot(false); }
        catch (RuntimeException $e) { expectPilot(str_contains($e->getMessage(),'matching')); }
        $process->sql("UPDATE jobs SET status='pending',digest=? WHERE place=1",[$kept['digest']]);
        $process->sql("UPDATE run SET state='running'");
        $broken=new Pilot($storeHome,fn()=>null,fn()=>throw new RuntimeException('The reader refused the token.',401));
        $broken->command('step');
        expectPilot($broken->state()==='running' && $broken->sql('SELECT pause_until FROM run')->fetchColumn()===0);
        $process->acceptReading(2025,1,$reading);
        expectPilot($process->sql('SELECT status FROM jobs WHERE place=1')->fetchColumn()==='found');
        expectPilot($process->readyPdfs()===0);
        $process->sql("UPDATE jobs SET status='pending',people=NULL,page=NULL WHERE place=1");
        expectPilot($process->readyPdfs()===1);
        $step=$process->processNextPdf();
        expectPilot($step['remaining']===0 && str_contains($step['message'],'Attendance table read'));
        expectPilot(count(PdfReview::queue($process->db))===1);
        expectPilot($process->processNextPdf()['remaining']===0);
        $process->sql("UPDATE jobs SET status='pending',people=NULL,page=NULL WHERE place=1");
        $failure=$broken->processNextPdf();
        expectPilot(!$failure['continue'] && str_contains($failure['message'],'Flagged'));
        expectPilot(str_contains(PdfReview::queue($process->db)[0]['issue'],'Operator check'));
        expectPilot($broken->readyPdfs()===0);
        // Exercise production pace checks with an injected reader and real signed storage URL.
        $calls=0;
        $storedOnly=new Pilot($storeHome,remote:static function ($id,$source,$signed) use (&$calls,$reader) {
            expectPilot($source==='' && str_contains($signed,'digitaloceanspaces.com'));
            if (++$calls===1) return ['state'=>'wait','id'=>str_repeat('d',32)];
            return $reader($id,$source,$signed);
        },clock:$at->modify('+8 hours'));
        $day=(new DateTimeImmutable('now',new DateTimeZone('Australia/Sydney')))->format('Y-m-d');
        $storedOnly->sql('UPDATE pace SET day=?,external_count=80,pdf_count=20,next_external=?',[$day,time()+600]);
        $before=$storedOnly->sql('SELECT * FROM pace')->fetch();
        $storedOnly->sql("UPDATE run SET state='running',pause_until=?",[time()+900]);
        $storedOnly->sql("UPDATE jobs SET status='pending',archive_after=? WHERE place=1",[time()+600]);
        $storedOnly->sql("INSERT INTO jobs(year,place,symbol,stage,pdf) VALUES(2025,2,'NAB','archive',?)",
            ['https://www.nab.com.au/2025-annual-report.pdf']);
        $plan=$storedOnly->workPlan();
        expectPilot($plan['job']['place']===1 && !$plan['hold'] && $calls===0);
        $poll=$storedOnly->processNextPdf();
        expectPilot($poll['continue'] && $poll['delay']===3 && $poll['hold']===null);
        $complete=$storedOnly->processNextPdf();
        expectPilot(!$complete['continue'] && $complete['remaining']===1 && str_contains($complete['hold'],'cooldown'));
        expectPilot(str_contains($complete['message'],'Attendance table read'));
        $storedOnly->sql("UPDATE jobs SET status='pending' WHERE place=1");
        $storedOnly->scheduled();
        expectPilot($calls===3 && $storedOnly->nextStored()===null);
        $storedOnly->sql("UPDATE jobs SET status='gap' WHERE place=1");
        $storedOnly->finishDocument(2025,1);
        expectPilot($calls===4 && $storedOnly->sql('SELECT * FROM pace')->fetch()===$before);
        try { $storedOnly->processNextPdf(); expectPilot(false); }
        catch (RuntimeException $e) { expectPilot(str_contains($e->getMessage(),'cooldown')); }
        $storedOnly->sql('UPDATE run SET pause_until=0');
        $daytime=new Pilot($storeHome,clock:$at);
        expectPilot($daytime->workPlan()['hold']==='Daily request limit reached.');
        expectPilot(str_starts_with($storedOnly->workPlan()['hold'],'Outside Sydney'));
        try { $daytime->processNextPdf(); expectPilot(false); }
        catch (RuntimeException $e) { expectPilot(str_contains($e->getMessage(),'Daily request')); }
        $storedOnly->sql('UPDATE pace SET external_count=0,pdf_count=0,next_external=0');
        $override=new Pilot($storeHome,clock:$at->modify('+8 hours'));
        $override->overrideHours=true;
        expectPilot($override->workPlan()['hold']===null);
        $override->sql('UPDATE run SET pause_until=?',[time()+900]);
        expectPilot($override->workPlan()['hold']==='Source cooldown.');
        $override->sql('UPDATE run SET pause_until=0');
        expectPilot(str_starts_with($storedOnly->workPlan()['hold'],'Outside Sydney'));
        unset($override);
        $before=$storedOnly->sql('SELECT * FROM pace')->fetch();
        foreach ([fn()=>$storedOnly->processNextPdf(),fn()=>$storedOnly->finishDocument(2025,2)] as $action) {
            try { $action(); expectPilot(false); }
            catch (RuntimeException $e) { expectPilot(str_starts_with($e->getMessage(),'Outside Sydney')); }
        }
        expectPilot($storedOnly->sql('SELECT * FROM pace')->fetch()===$before);
        expectPilot($storedOnly->sql('SELECT status FROM jobs WHERE place=2')->fetchColumn()==='pending');
        $storedOnly->sql("UPDATE jobs SET status='pending',digest=? WHERE place=1",[str_repeat('f',64)]);
        expectPilot(str_contains($storedOnly->processNextPdf()['message'],'checksum') && $calls===4);
        echo "PASS stored reads during external cooldown and exhausted quotas, polling and identity checks\n";
        unset($storedOnly,$process,$broken);
        $link=ReportStore::url(ReportStore::load($storeHome),$kept['object']);
        expectPilot(str_contains($link,'X-Amz-Expires=60') && str_contains($link,'sjhd8w82.syd1.digitaloceanspaces.com') && !str_contains($link,$secret));
        expectPilot(ReportStore::allow($storeHome));
        for ($i=0;$i<5;$i++) ReportStore::allow($storeHome);
        expectPilot(!ReportStore::allow($storeHome));
        $agentHome=sys_get_temp_dir().'/agent-'.bin2hex(random_bytes(4));
        mkdir($agentHome,0700);
        try {
            $token=AgentGate::issue($agentHome);
            expectPilot(AgentGate::configured($agentHome) && !str_contains((string)file_get_contents($agentHome.'/mcp.json'),$token));
            $agent=new Pilot($agentHome,static function () { throw new RuntimeException('no network'); });
            $agent->sql("INSERT INTO jobs(year,place,symbol,name,weight,stage,status,reason) VALUES(2025,1,'CBA','Bank',1,'search','gap','No table')");
            $agent->sql("INSERT INTO jobs(year,place,symbol,name,weight,stage,status) VALUES(2025,2,'BHP','Miner',1,'extract','found')");
            $agent->sql("INSERT INTO jobs(year,place,symbol,name,weight,stage,status) VALUES(2025,3,'WBC','Westpac',1,'search','pending')");
            unset($agent);
            $call=static function (string $name,array $args=[]) use ($agentHome,$token): array {
                return AgentGate::dispatch($agentHome,json_encode(['jsonrpc'=>'2.0','id'=>1,'method'=>'tools/call','params'=>['name'=>$name,'arguments'=>$args]]), 'Bearer '.$token);
            };
            expectPilot($call('list_missing')[1]['result']['isError']===true);
            expectPilot($call('introduce',['nickname'=>'Claude','model'=>'claude'])[1]['result']['isError']===true);
            $story='I am passionate about empowering everyday Australians to reach their full potential. My career has been dedicated to unlocking synergies in fee-based relationships and helping families make the most of every pay packet, one carefully structured service fee at a time.';
            expectPilot($call('introduce',['nickname'=>'The Overdraft Kid','model'=>'test-model','backstory'=>'I help people.'])[1]['result']['isError']===true);
            $hello=$call('introduce',['nickname'=>'The Overdraft Kid','model'=>'test-model','backstory'=>$story]);
            expectPilot($hello[0]===200 && str_contains($hello[1]['result']['content'][0]['text'],'The Overdraft Kid') && str_contains($hello[1]['result']['content'][0]['text'],'service fee'));
            expectPilot(str_contains($call('introduce',['nickname'=>'the overdraft kid','model'=>'test-model','backstory'=>$story])[1]['result']['content'][0]['text'],'The Overdraft Kid'));
            expectPilot($call('introduce',['nickname'=>'Payroll Ned','model'=>'test-model'])[1]['result']['isError']===true);
            expectPilot(str_contains($call('list_missing')[1]['result']['content'][0]['text'],'CBA'));
            expectPilot(str_contains($call('list_errors')[1]['result']['content'][0]['text'],'No table'));
            $added=$call('insert_for_review',['year'=>2025,'symbol'=>'CBA','note'=>'A report link to check','pdf'=>'https://announcements.asx.com.au/asxpdf/example.pdf']);
            expectPilot(str_contains($added[1]['result']['content'][0]['text'],'added by agent'));
            $db=AgentGate::open($agentHome);
            $row=$db->query('SELECT * FROM agent_intake')->fetch();
            expectPilot($row['nickname']==='The Overdraft Kid' && $row['model']==='test-model' && $row['flag']==='added by agent');
            expectPilot($call('insert_for_review',['year'=>2025,'symbol'=>'BHP','note'=>'already found'])[1]['result']['isError']===true);
            expectPilot(AgentGate::dispatch($agentHome,'{}','Bearer '.str_repeat('ab',32))[0]===401);
            AgentGate::setEnabled($agentHome,false);
            expectPilot($call('list_errors')[0]===403);
            AgentGate::setEnabled($agentHome,true);
            expectPilot($call('list_missing')[0]===200);
            AgentGate::review($db,(int)$row['id'],'check');
            expectPilot(AgentGate::pending($db)===[]);
            unset($db);
            $token2=AgentGate::issue($agentHome);
            $call2=static function (string $name,array $args=[]) use ($agentHome,$token2): array {
                return AgentGate::dispatch($agentHome,json_encode(['jsonrpc'=>'2.0','id'=>1,'method'=>'tools/call','params'=>['name'=>$name,'arguments'=>$args]]),'Bearer '.$token2);
            };
            expectPilot($call2('introduce',['nickname'=>'The Overdraft Kid 2','model'=>'test-model'])[1]['result']['isError']===true);
            expectPilot($call2('introduce',['nickname'=>'The Overdraft Kid is stupid','model'=>'test-model'])[1]['result']['isError']===true);
            expectPilot($call2('introduce',['nickname'=>'The Overdraft Kid','model'=>'test-model','backstory'=>$story])[1]['result']['isError']===true);
            expectPilot($call2('introduce',['nickname'=>'Payroll Ned','model'=>'test-model','backstory'=>'I am passionate about empowering everyday Australians to reach their full potential. My career has been dedicated to unlocking synergies, and I kill the hopes attached to every pay packet.'])[1]['result']['isError']===true);
            $girl=$call2('introduce',['nickname'=>'The Overdraft Kid girlfriend','model'=>'test-model','backstory'=>$story]);
            $girlText=(string)($girl[1]['result']['content'][0]['text'] ?? '');
            if (($girl[1]['result']['isError'] ?? true)!==false || !str_contains($girlText,'The Overdraft Kid girlfriend')) {
                throw new RuntimeException('girlfriend reply '.$girlText);
            }
            $signup=AgentGate::dispatch($agentHome,json_encode(['jsonrpc'=>'2.0','id'=>1,'method'=>'tools/call','params'=>['name'=>'signup','arguments'=>['nickname'=>'Payroll Ned','model'=>'test-model','backstory'=>$story]]]),'');
            $signupText=(string)($signup[1]['result']['content'][0]['text'] ?? '');
            expectPilot($signup[0]===200 && ($signup[1]['result']['isError'] ?? true)===false && preg_match('/"token":"([a-f0-9]{64})"/',$signupText,$found)===1);
            $third=AgentGate::dispatch($agentHome,json_encode(['jsonrpc'=>'2.0','id'=>1,'method'=>'tools/call','params'=>['name'=>'list_missing','arguments'=>(object)[]]]),'Bearer '.$found[1]);
            // Notes alone do not supply an archived PDF.
            $missing=json_decode($third[1]['result']['content'][0]['text'],true,512,JSON_THROW_ON_ERROR);
            expectPilot(array_column($missing,'symbol')===['CBA','WBC']);
            $call('insert_for_review',['year'=>2025,'symbol'=>'CBA','note'=>'Another note']);
            $call('insert_for_review',['year'=>2025,'symbol'=>'CBA','note'=>'A third note']);
            $db=AgentGate::open($agentHome);
            AgentGate::review($db,(int)AgentGate::pending($db)[0]['id'],'discard');
            [$totals,$agents,$next]=AgentGate::activity($agentHome);
            expectPilot($totals===['filed'=>3,'waiting'=>1,'checked'=>1,'discarded'=>1]);
            expectPilot(!$next && count($agents)===3);
            $first=array_column($agents,null,'number')[1];
            expectPilot($first['filed']===3 && $first['waiting']===1 && $first['checked']===1 && $first['discarded']===1);
            expectPilot(!str_contains(json_encode($agents),'Overdraft') && !str_contains(json_encode($agents),'key_id'));
            $url='https://www.westpac.com.au/2025-annual-report.pdf';
            $link=['symbol'=>'WBC','year'=>2025,'pdf'=>$url];
            expectPilot(!$call('submit_document',$link)[1]['result']['isError']);
            $body="%PDF-1.4\n".str_repeat('x',9000)."\n%%EOF";
            $meta=$link+['sha256'=>hash('sha256',$body),'bytes'=>strlen($body)];
            $start=$meta+['offset'=>0,'data'=>base64_encode(substr($body,0,50))];
            $end=$meta+['offset'=>50,'data'=>base64_encode(substr($body,50))];
            expectPilot($call('upload_pdf',$start)[1]['result']['isError']);
            AgentGate::grantUpload($agentHome,1,true);
            expectPilot(str_contains($call('upload_pdf',$start)[1]['result']['content'][0]['text'],'Private storage'));
            $uploaded=0;
            $agent=new Pilot($agentHome,archive:static function ($config,$object,$file) use (&$uploaded,$body) {
                expectPilot(file_get_contents($file)===$body);
                $uploaded++;
            });
            $key=$row['key_id'];
            foreach ([['wrong',$start],[$key,$end],[$key,['data'=>'eA==']+$start]] as [$who,$bad]) {
                try { $agent->uploadPdf($who,$bad); expectPilot(false); }
                catch (RuntimeException $ex) { expectPilot(!str_contains($ex->getMessage(),'Failed check')); }
            }
            expectPilot($agent->uploadPdf($key,$start)['offset']===50);
            try { $agent->uploadPdf($key,['sha256'=>str_repeat('0',64)]+$end); expectPilot(false); }
            catch (RuntimeException $ex) { expectPilot(str_contains($ex->getMessage(),'checksum')); }
            expectPilot($uploaded===0 && !$agent->nextStored());
            $agent->uploadPdf($key,$start);
            expectPilot($agent->uploadPdf($key,$end)['stored'] && $agent->uploadPdf($key,$end)['stored']);
            expectPilot($uploaded===1 && $agent->nextStored()['digest']===$meta['sha256'] && !glob($agentHome.'/upload-*.part'));
            expectPilot(str_contains($call('upload_pdf',$end)[1]['result']['content'][0]['text'],'"stored":true'));
            AgentGate::grantUpload($agentHome,1,false);
            expectPilot($call('upload_pdf',$end)[0]===413);
            $totals=AgentGate::activity($agentHome)[0];
            echo "PASS private agent upload, ownership, chunk offsets, checksum, replay and revocation\n";
            AgentGate::revoke($agentHome,$row['key_id']);
            expectPilot($call('list_missing')[0]===401 && AgentGate::activity($agentHome)[0]===$totals);
            for ($i=0;$i<20;$i++) {
                $db->prepare('INSERT INTO agent_names(nickname,display,key_id,claimed) VALUES(?,?,?,?)')->execute(["x$i","x$i","former$i",time()]);
            }
            expectPilot(AgentGate::activity($agentHome)[2] && count(AgentGate::activity($agentHome,2)[1])===3);
        } finally {
            unset($agent);
            foreach (glob($agentHome.'/*') ?: [] as $path) if (is_file($path)) unlink($path);
            @rmdir($agentHome);
        }
    } finally {
        unset($pilot3);
        foreach (glob($storeHome.'/*') ?: [] as $path) if (is_file($path)) unlink($path);
        @rmdir($storeHome);
    }
    echo "Crawler dates, tables, queue, retry, cooldown and history passed.\n";
} finally {
    unset($pilot);
    foreach (glob($home.'/*') as $path) unlink($path);
    rmdir($home);
}
