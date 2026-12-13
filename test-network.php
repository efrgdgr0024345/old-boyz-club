<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
define('OBC_NETWORK_TEST', true);
require __DIR__.'/public/index.php';

function verifyRank(bool $ok, string $description): void {
    if (!$ok) throw new RuntimeException($description);
    echo "PASS $description\n";
}
function term(string $person, string $company, int $from, int $until): array {
    return ['name'=>$person,'person_id'=>$person,'company'=>$company,'company_id'=>$company,
        'role'=>'Director','year'=>$until,'appointed'=>(string)$from,'source'=>'fixture','detail'=>''];
}
$graph = boardGraph([
    term('Long','A',2019,2024),term('Long','A',2021,2024),
    term('Short','B',2019,2021),term('Short','C',2022,2024),
    term('Peer','A',2024,2024),term('Other','B',2021,2021),
    term('Solo','D',2022,2022),term('Solo','D',2024,2024)
], []);
$weights = boardWeights([], $graph['companies']);
$rank = rankBoards($graph, $weights);
verifyRank($rank['Long']['points'] === 7.5 && $rank['Long']['score'] > $rank['Short']['score'],
    'One sustained term beats split terms with equal service in this fixture, ignoring duplicate years');
verifyRank($rank['Solo']['points'] == 2.0, 'A gap resets tenure');
verifyRank(abs(array_sum(array_column($rank,'mass'))-1)<1e-9 && $rank['Solo']['mass']>0, 'Mass conserved with isolated nodes');
$weights['flow'] = $weights['tenure'] = 0;
$flat = rankBoards($graph, $weights);
verifyRank($flat['Long']['place'] === $flat['Short']['place'] && $flat['Long']['network'] === 0.0,
    'Equal years tie with tenure and network disabled');
$weights['w']['A'] = 3;
$larger = rankBoards($graph, $weights);
verifyRank($larger['Long']['points'] == 18.0 && $larger['Long']['score'] > $larger['Short']['score'],
    'Company multiplier affects only its own service points');
$paths = boardGraph([
    term('A','X',2023,2024),term('B','X',2023,2024),term('C','X',2023,2024),
    term('A','Y',2023,2024),term('B','Y',2023,2024),term('D','Y',2010,2012),
], []);
verifyRank(count($paths['edges']['A']['B']) === 2 && !isset($paths['edges']['A']['D']),
    'Two shared companies count twice, separate rosters do not imply overlap');
$plain = rankBoards($paths, boardWeights(['repeat'=>0],$paths['companies']));
$strong = rankBoards($paths, boardWeights(['repeat'=>200],$paths['companies']));
verifyRank($strong['B']['mass'] > $plain['B']['mass'], 'Repeated ties redirect network contributions');
$limit = boardWeights(['flow'=>99,'repeat'=>-10,'tenure'=>[], 'w'=>['X'=>'bad']], $paths['companies']);
verifyRank($limit['flow'] == 85 && $limit['repeat'] == 0 && $limit['tenure'] == 10 && $limit['w']['X']==1, 'Bound invalid scenario inputs');
verifyRank(rankBoards($paths,$limit)['A']['iterations']<200, 'Convergence at maximum network weight');
$real = boardGraph($snapshot,$boards);
$results = rankBoards($real,boardWeights([],$real['companies']));
verifyRank(count($real['edges']['michelle-hinchliffe']) === 21 &&
    count($results['michelle-hinchliffe']['years']) === 3 && count($results['michelle-hinchliffe']['years'][2022]) === 3,
    'Verified cross-company identity keeps three seats per year and distinct peers');

verifyRank(laterCeoStart('August 2018', 'December 2018', 2024)
    && laterCeoStart('1 August 2018', '2 August 2018', 2024), 'Ordered same-year appointments qualify');
foreach ([
    ['', 'December 2018'], ['August 2018',''], ['2018','December 2018'],
    ['August 2018','15 August 2018'], ['15 August 2018','August 2018'],
    ['1 August 2018','1 August 2018'], ['August 2018','July 2018'],
    ['August 2018','December 2025'], ['31 February 2018','December 2018'],
] as [$start,$ceo]) {
    if (laterCeoStart($start,$ceo,2024)) throw new RuntimeException("Incorrect CEO credit for $start and $ceo");
}
$promotion = term('Leader','X',2020,2024);
$promotion['appointed'] = 'January 2020';
$promotion['ceo_appointed'] = 'May 2021';
$simultaneous = $promotion;
$simultaneous['ceo_appointed'] = 'January 2020';
$simultaneous['name'] = $simultaneous['person_id'] = 'Peer';
$trial = boardGraph([$promotion,$promotion,$simultaneous,term('Leader','Y',2020,2024)], []);
$on = rankBoards($trial, boardWeights(['w'=>['X'=>3]],$trial['companies']));
$off = rankBoards($trial, boardWeights(['w'=>['X'=>3],'ceo'=>0],$trial['companies']));
verifyRank(abs($on['Leader']['points']-$off['Leader']['points']-1.5)<1e-9
    && $on['Leader']['years'][2021]['X']>$off['Leader']['years'][2021]['X']
    && $on['Leader']['years'][2022]===$off['Leader']['years'][2022]
    && $on['Leader']['years'][2021]['Y']===$off['Leader']['years'][2021]['Y']
    && !$on['Peer']['awards'] && $on['Leader']['mass']>$off['Leader']['mass'],
    'A single issuer-weighted CEO bonus changes PageRank without duplicating years or crediting another company');
verifyRank(array_keys(array_filter($results,static fn($row)=>$row['awards']))===['804f09688e2eb3b2']
    && $results['804f09688e2eb3b2']['awards']===['MGL'=>0.5], 'Only the documented Group CEO transition receives credit');

// A–B–C path with service prior (1, 2, 3)/6. The middle receives all
// outgoing mass from both endpoints, so b=(1-d)/3 + d*(1-b).
$path = boardGraph([term('A','X',2024,2024),term('B','X',2024,2024),
    term('B','Y',2024,2024),term('C','Y',2022,2024)], []);
$params = boardWeights(['flow'=>85,'tenure'=>0],$path['companies']);
$walk = rankBoards($path,$params);
$middle = (0.15/3+0.85)/1.85;
verifyRank(abs($walk['B']['mass']-$middle)<1e-10 &&
    abs($walk['A']['mass']-(0.15/6+0.85*$middle/2))<1e-10 &&
    $walk['B']['iterations']>2, 'Three-person feedback matches the exact PageRank solution');
foreach ($walk as $node) {
    verifyRank(abs(array_sum($node['incoming'])-$node['network'])<1e-10, 'Incoming contributions reconcile');
}
$aged = term('D','X',2020,2024);
$aged['age_observations'] = [
    ['age'=>21,'year'=>2020,'event'=>'ceo_appointment','quote'=>'appointed CEO at age 21'],
    ['age'=>19,'year'=>null,'event'=>'board_appointment','quote'=>'joined the board at 19'],
];
$evidence = boardGraph([$aged],[])['people']['D']['ages'];
verifyRank($evidence[0]['birth_min']===1998 && $evidence[0]['birth_max']===1999 &&
    $evidence[1]['birth_min']===null, 'Age observations preserve uncertain dates');
$withoutAge = $real;
foreach ($withoutAge['people'] as &$profile) unset($profile['ages']);
unset($profile);
verifyRank(rankBoards($withoutAge,boardWeights([],$real['companies']))===$results, 'Removing age observations leaves all scores unchanged');

$records = appointmentRows($graph,[]);
verifyRank(count(array_filter($records,fn($r)=>$r['id']==='Solo'))===2,'New appointment after a gap counts separately');
$twice = term('A','C',2018,2023);
$appointments = boardGraph([$twice,$twice,term('B','C',2018,2024),term('A','D',2018,2024)],[]);
$keys = array_keys(appointmentRows($appointments,[]));
verifyRank(count($keys)===3,'Two reports of one start count once while distinct boards count separately');
$classified = appointmentRows($appointments,[$keys[0]=>['gender'=>'male'],$keys[1]=>['gender'=>'female']]);
verifyRank(appointmentCounts($classified,'year')[2018]===['female'=>1,'male'=>1,'other'=>0,'unknown'=>1],
    'Known and unreported appointment categories stay distinct');
