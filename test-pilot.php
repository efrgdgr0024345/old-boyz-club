<?php
declare(strict_types=1);
if (PHP_SAPI !== "cli") exit;
define('OBC_NETWORK_TEST',true);
require __DIR__.'/public/index.php';

function expectPilot(bool $result): void {
    if (!$result) throw new RuntimeException('Failed check at '.debug_backtrace()[0]['line']);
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
$today=PilotPace::plan('2026-06-15');
$yesterday=PilotPace::plan('2026-06-14');
expectPilot($today!==$yesterday && PilotPace::plan('2026-06-15')===$today);
expectPilot($today['sleep_start']>=22*60+30 && $today['sleep_start']<24*60 && $today['sleep_minutes']>=270 && $today['sleep_minutes']<=390);
expectPilot($today['day_pdfs']>=16 && $today['day_pdfs']<=20 && $today['night_pdfs']>=2 && $today['night_pdfs']<=5);
expectPilot(str_starts_with((string)PilotPace::decision($today['sleep_start']+10,$today,$yesterday,0,100,0,0,0,0,true),'Asleep until '));
expectPilot(str_starts_with((string)PilotPace::decision(10,$today,$yesterday,0,100,0,0,0,0,false),'Asleep until '));
expectPilot(str_starts_with((string)PilotPace::decision($today['break1']+5,$today,$yesterday,0,100,0,0,0,0,false),'Day break until '));
expectPilot(PilotPace::decision(9*60,$today,$yesterday,200,100,0,0,0,0,false)==='Waiting a few minutes.');
expectPilot(PilotPace::decision(9*60,$today,$yesterday,0,100,80,0,0,0,false)==='Daily ASX request limit reached.');
expectPilot(PilotPace::decision(22*60,$today,$yesterday,0,100,0,0,$today['night_pdfs'],0,false)==='Night downloads are done until morning.');
expectPilot(PilotPace::decision(9*60,$today,$yesterday,0,100,0,$today['day_pdfs'],0,0,true)==='Daytime PDF limit reached.');
expectPilot(PilotPace::decision(9*60,$today,$yesterday,0,100,0,$today['day_pdfs'],0,0,false)===null);
$table="Board of directors meetings held\nJane Brown 12 12\nAlan Smith 10 12\nJim White 11 12\nLucy Black 10 10\nAndrew Mills 6/6\nRisk Committee 10 10";
$result=PilotSource::attendance(['',$table]);
expectPilot($result['page']===2 && count(json_decode($result['people']))===5);
expectPilot(PilotSource::stripFootnotes(['One Testd','Two King','Three Namee','Four Examplef','Five Testg','Six Testh','Seven Testh'])
    ===['One Test','Two King','Three Name','Four Example','Five Test','Six Test','Seven Test']);
expectPilot(!PilotSource::attendance(['Board of directors meetings held']));
$home=sys_get_temp_dir().'/pilot-'.bin2hex(random_bytes(8));
mkdir($home,0700);
try {
    $requests=[];
    $pilot=new Pilot($home,function($url,$file) use (&$requests) {
        $requests[]=$url;
        if (count($requests)===count(PilotSource::DATES)+1) throw new RuntimeException('Source returned HTTP 429',429);
        file_put_contents($file,str_starts_with($url,PilotSource::FUND) ? holdings(substr($url,-8)) : 'No results');
    });
    $pilot->command('start');
    $pilot->command('step');
    $pilot->command('pause');
    $pilot->command('step');
    expectPilot(count($requests)===1 && $pilot->jobs()[1]['symbol']==='A259');
    $pilot->command('start');
    for ($i=0;$i<count(PilotSource::DATES);$i++) $pilot->command('step');
    $pilot->command('retry');
    $years=count(PilotSource::DATES);
    $queued=$years*11;
    expectPilot($pilot->state()==='paused' && count($pilot->jobs())===$queued);
    $pilot->sql('UPDATE run SET pause_until=0');
    $pilot->command('start');
    for ($i=0;$i<$queued+2;$i++) $pilot->command('step');
    expectPilot($pilot->state()==='finished' && count($requests)===$queued);
    expectPilot($pilot->sql("SELECT COUNT(*) FROM jobs WHERE status='gap'")->fetchColumn()===$years*10);
    $pilot->command('retry');
    $pilot->command('step');
    expectPilot($requests[$queued]===$requests[$years] && $pilot->sql('SELECT COUNT(*) FROM events')->fetchColumn()===$queued+1);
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
        $pilot3=new Pilot($storeHome,function ($url,$file) { file_put_contents($file,"%PDF-1.4\n"); },null,function ($config,$object) use (&$stored) { $stored=$object; });
        $pilot3->sql("UPDATE run SET state='running'");
        $pilot3->sql("INSERT INTO jobs(year,place,symbol,name,weight,stage,status,pdf) VALUES(2025,1,'CBA','Bank',1,'extract','found',?)",[$pdf]);
        $pilot3->command('step');
        $kept=$pilot3->sql('SELECT * FROM jobs WHERE place=1')->fetch();
        expectPilot($kept['status']==='found' && $kept['object']===$stored && str_starts_with($stored,'asx/2025/CBA/'));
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
            // The checked CBA evidence is already published. Only WBC still needs work.
            $missing=json_decode($third[1]['result']['content'][0]['text'],true,512,JSON_THROW_ON_ERROR);
            expectPilot(array_column($missing,'symbol')===['WBC']);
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
