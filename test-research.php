<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
define('OBC_NETWORK_TEST',true);
require __DIR__.'/public/index.php';

function checkResearch(bool $test,string $message): void {
    if (!$test) throw new RuntimeException($message);
}

function batch(ResearchStore $db,array $rows): int {
    $stream=fopen('php://temp','w+');
    try {
        foreach ($rows as $r) fwrite($stream,json_encode($r,JSON_THROW_ON_ERROR)."\n");
        rewind($stream);
        return $db->ingest($stream);
    } finally { fclose($stream); }
}

function compareModel(ResearchStore $db,array $graph): void {
    $custom=['flow'=>85,'w'=>['BHP'=>3,'added'=>2],'repeat'=>230,'tenure'=>7.5,'ceo'=>60];
    $weights=scenarioWeights($db,$custom);
    ResearchRank::select($db,$weights,true);
    foreach (['baseline'=>[], 'scores'=>$custom] as $table=>$settings) {
        $expected=rankBoards($graph,boardWeights($settings,$graph['companies']));
        checkResearch(count($expected)===$db->value("SELECT count(*) FROM $table"),'Population changed');
        foreach ($db->rows("SELECT * FROM $table") as $actual) {
            $id=$actual['person'];
            foreach (['points','mass','score','place','service','network','iterations'] as $field) {
                checkResearch(abs($actual[$field]-$expected[$id][$field])<1e-9,"Mismatched $table $field for $id");
            }
            if ($settings) {
                [$rows,$more]=contributionRows($db,$id,$weights,false);
                checkResearch(!$more,'Fixture exceeds a single contributions page');
                foreach ($rows as $row) {
                    $peer=$row['person'];
                    checkResearch(abs($row['received']-$expected[$id]['incoming'][$peer])<1e-9,'Incorrect received points');
                    checkResearch(abs($row['sent']-$expected[$peer]['incoming'][$id])<1e-9,'Incorrect sent points');
                }
            }
        }
    }
    checkResearch(ResearchRank::pairs($db)===intdiv(array_sum(array_map('count',$graph['edges'])),2),'Incorrect unique pair count');
}

$home=sys_get_temp_dir().'/obc-research-'.bin2hex(random_bytes(8));
try {
    $db=new ResearchStore($home,$snapshot,$boards);
    compareModel($db,boardGraph($snapshot,$boards));
    echo "PASS bundled scores and directed contributions match the reference model\n";
    $db=new ResearchStore($home,$snapshot,$boards);
    $before=projectCoverage($db);
    $input=[
        ['type'=>'person','id'=>'a','name'=>'Someone'],
        ['type'=>'person','id'=>'b','name'=>'Someone'],
        ['type'=>'person','id'=>'c','name'=>'Another'],
        ['type'=>'person','id'=>'unranked','name'=>'Researcher'],
        ['type'=>'company','id'=>'added','name'=>'Sample Group'],
        ['type'=>'company','id'=>'other','name'=>'Other Company'],
    ];
    $extra=[];
    foreach ([
        ['a','added',2000,2021],['b','added',2021,2021],['a','added',2020,2023],
        ['b','added',2023,2023],['c','added',2024,2024],['a','other',2020,2020],['b','other',2020,2020],
    ] as [$id,$code,$from,$until]) {
        $row=['type'=>'membership','person_id'=>$id,'company_id'=>$code,'year'=>$until,'role'=>'Director',
            'appointed'=>(string)$from,'source'=>'https://example.org/annual','detail'=>''];
        $extra[]=$row+['name'=>$id,'company'=>$code];
        $input[]=$row;
    }
    $relationship=['type'=>'relationship','from_kind'=>'person','from_id'=>'a','label'=>'advises',
        'to_kind'=>'company','to_id'=>'other','observed'=>'2024-02','source'=>'https://example.org/notice'];
    $input[]=$relationship;
    $input[]=['to_kind'=>'person','to_id'=>'c']+$relationship;
    $input[]=['from_kind'=>'company','from_id'=>'added']+$relationship;
    checkResearch(batch($db,$input)===count($input) && batch($db,$input)===0,'Duplicate import');
    checkResearch(count(suggestions($db,'someone'))===2,'Identical names merged');
    checkResearch($db->value('SELECT count(*) FROM relation')===3,'Missing relationships');
    checkResearch($db->value("SELECT count(*) FROM seat WHERE person='a' AND company='added'")===2,'Lost observation');
    $coverage=projectCoverage($db);
    checkResearch($coverage['goal']===10000 && count($coverage['years'])===20 &&
        isset($coverage['years'][2006],$coverage['years'][2025]) && !isset($coverage['years'][2026]),
        'Unexpected historical milestone');
    checkResearch($coverage['total']===$before['total']+4 && $coverage['years'][2021]===$before['years'][2021]+1,
        'Count each observed company-year once without backfilling appointments');
    echo "PASS historical project coverage and duplicate directors\n";
    $revision=$db->value('SELECT revision FROM state');
    foreach ([
        ['to_id'=>'missing']+$relationship,
        ['source'=>'javascript:alert(1)']+$relationship,
        ['id'=>'b','name'=>'Conflict','type'=>'person'],
        ['appointed'=>'31 February 2020']+$row
    ] as $invalid) {
        try {
            batch($db,[['type'=>'person','id'=>'temp','name'=>'Uncommitted'],$invalid]);
            throw new RuntimeException('Invalid batch accepted');
        } catch (InvalidArgumentException $e) {
            checkResearch(str_starts_with($e->getMessage(),'Line 2:'),'Incorrect offending line');
        }
        checkResearch(!$db->value("SELECT 1 FROM entity WHERE id='temp'") && $db->value('SELECT revision FROM state')===$revision,
            'Failed batch changed catalogue');
    }
    compareModel($db,boardGraph([...$snapshot,...$extra],$boards));
    echo "PASS multiple years, repeat ties, gaps, identical names, typed relationships, replay and rollback\n";
    $boards['CPU']['checked']='2027-01-01T00:00:00Z';
    $db=new ResearchStore($home,$snapshot,$boards);
    checkResearch($db->value("SELECT count(*) FROM seat WHERE company='CPU' AND last<>2027")===0,'Stale snapshot');
    checkResearch($db->value('SELECT count(*) FROM relation')===3,'Refresh lost private records');
    compareModel($db,boardGraph([...$snapshot,...$extra],$boards));
    echo "PASS release refresh preserves private records\n";
} finally {
    unset($db);
    foreach (glob($home.'/research.sqlite*') ?: [] as $file) unlink($file);
    if (is_dir($home)) rmdir($home);
}
