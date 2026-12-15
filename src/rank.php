<?php
declare(strict_types=1);

/**
 * People on exactly the same set of rosters share a neighbourhood, but not
 * necessarily service points. Store edges between these groups. A board of n
 * otherwise independent members needs one group edge instead of n(n-1) pairs.
 */
final class ResearchRank {
    public static function index(ResearchStore $db): void {
        $db->exec(<<<'SQL'
DELETE FROM term;
DELETE FROM promotion;
DELETE FROM tie;
DELETE FROM cohort;
DELETE FROM member;
-- Union overlapping or consecutive years before applying the capped tenure bonus.
WITH ordered AS (
  SELECT person,company,first,last,sid,
    max(last) OVER (PARTITION BY person,company ORDER BY first,last,sid ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING) prev
  FROM seat
), groups AS (
  SELECT *,sum(CASE WHEN prev+1>=first THEN 0 ELSE 1 END)
    OVER (PARTITION BY person,company ORDER BY first,last,sid) stint FROM ordered
), spans AS (
  SELECT person,company,min(first) start,max(last) finish,max(last)-min(first)+1 n
  FROM groups GROUP BY person,company,stint
)
INSERT INTO term SELECT person,company,start,finish,n,min(n,10)*(min(n,10)-1)/2+9*max(0,n-10) FROM spans;

INSERT INTO promotion SELECT person,company,sid,transition FROM (
  SELECT *,row_number() OVER (PARTITION BY person,company ORDER BY transition,sid) seq
  FROM seat WHERE transition IS NOT NULL
) WHERE seq=1;

-- A roster number is local to this index build. Sort before concatenating so
-- repeated citations and input order cannot split identical membership sets.
CREATE TEMP TABLE attendance AS
  SELECT DISTINCT person,company,min(sid) OVER (PARTITION BY company,roster) roster_id FROM seat;
CREATE INDEX attendance_person ON attendance(person,roster_id);
INSERT INTO member
  SELECT person,dense_rank() OVER (ORDER BY signature) FROM (
    SELECT person,group_concat(roster_id) signature
    FROM (SELECT person,roster_id FROM attendance ORDER BY person,roster_id) GROUP BY person
  );
INSERT INTO cohort SELECT cohort,count(*) FROM member GROUP BY cohort;
CREATE TEMP TABLE groups_present AS
  SELECT DISTINCT roster_id,company,cohort FROM attendance JOIN member USING(person);
CREATE INDEX present_roster ON groups_present(roster_id,cohort);
INSERT INTO tie
  SELECT a.cohort,b.cohort,count(DISTINCT a.company)
  FROM groups_present a JOIN groups_present b USING(roster_id)
  JOIN cohort c ON c.id=a.cohort
  WHERE a.cohort<>b.cohort OR c.size>1
  GROUP BY a.cohort,b.cohort;
DROP TABLE groups_present;
DROP TABLE attendance;
SQL);
        self::calculate($db,boardWeights([],[]));
        $db->exec('DROP TABLE IF EXISTS baseline;
            CREATE TABLE baseline AS SELECT * FROM computed;
            CREATE UNIQUE INDEX ranked_person ON baseline(person);
            CREATE INDEX ranked_cohort ON baseline(cohort);
            CREATE INDEX ranked_place ON baseline(place,person);
            DROP TABLE computed');
    }

    public static function select(ResearchStore $db,array $weights,bool $custom): void {
        if ($custom) self::calculate($db,$weights);
        $db->exec('CREATE TEMP VIEW scores AS SELECT * FROM '.($custom?'computed':'baseline'));
    }

    private static function calculate(ResearchStore $db,array $w): void {
        $db->exec('CREATE TEMP TABLE multiplier(company TEXT PRIMARY KEY, factor REAL)');
        foreach ($w['w'] as $code=>$factor) {
            if ($factor!=1) $db->run('INSERT INTO multiplier VALUES (?,?)',[$code,$factor]);
        }
        $db->run('CREATE TEMP TABLE strength AS SELECT a,b,1.0+(shared-1)*?/100.0 weight FROM tie',[$w['repeat']]);
        $db->exec('CREATE UNIQUE INDEX by_target ON strength(b,a);
            CREATE TEMP TABLE pool(id INTEGER PRIMARY KEY, degree REAL, self REAL, sent REAL, received REAL);
            INSERT INTO pool SELECT c.id,coalesce(sum(s.weight*(d.size-(s.a=s.b))),0),
              coalesce(max(CASE WHEN s.a=s.b THEN s.weight END),0),0,0
            FROM cohort c LEFT JOIN strength s ON s.a=c.id LEFT JOIN cohort d ON s.b=d.id GROUP BY c.id;
            CREATE TEMP TABLE computed(person TEXT PRIMARY KEY,cohort INTEGER,points REAL,prior REAL,
                mass REAL,previous REAL,degree REAL,score REAL,place INTEGER,service REAL,network REAL,iterations INTEGER);
            CREATE INDEX computed_cohort ON computed(cohort)');
        $db->run('INSERT INTO computed(person,cohort,points,degree)
            SELECT t.person,m.cohort,sum(coalesce(w.factor,1.0)*(t.years+t.bonus*?/100.0+
                CASE WHEN p.year BETWEEN t.start AND t.finish THEN ?/100.0 ELSE 0 END)),pool.degree
            FROM term t JOIN member m USING(person) JOIN pool ON pool.id=m.cohort
            LEFT JOIN multiplier w ON w.company=t.company
            LEFT JOIN promotion p ON p.person=t.person AND p.company=t.company GROUP BY t.person',
            [$w['tenure'],$w['ceo']]);
        $db->exec('UPDATE computed SET prior=points/(SELECT sum(points) FROM computed);
            UPDATE computed SET mass=prior');
        $d=$w['flow']/100;
        for ($i=1;$i<=200;$i++) {
            $restart=1-$d+$d*(float)$db->value('SELECT sum(mass) FROM computed WHERE degree=0');
            // All members send the same fraction per unit of mass. Subtract
            // the recipient's own contribution inside its group (no self-link).
            $db->exec('UPDATE pool SET sent=coalesce((SELECT sum(mass) FROM computed WHERE cohort=pool.id)/degree,0);
                UPDATE pool SET received=coalesce((SELECT sum(s.weight*f.sent) FROM strength s
                    JOIN pool f ON f.id=s.a WHERE s.b=pool.id),0)');
            $db->run('UPDATE computed SET previous=mass,mass=?*prior+?*(p.received-coalesce(mass*p.self/p.degree,0))
                FROM pool p WHERE p.id=computed.cohort',[$restart,$d]);
            if ((float)$db->value('SELECT sum(abs(mass-previous)) FROM computed')<1e-11) break;
        }
        $scale=100/($db->value('SELECT max(mass) FROM computed')?:1);
        $db->run('UPDATE computed SET score=round(mass*?,1),service=prior*?,network=(mass-?*prior)*?,iterations=?',
            [$scale,$scale*$restart,$restart,$scale,min($i,200)]);
        $db->exec('CREATE TEMP TABLE positions AS SELECT person,rank() OVER (ORDER BY score DESC) place FROM computed;
            UPDATE computed SET place=p.place FROM positions p WHERE computed.person=p.person;
            DROP TABLE positions; DROP TABLE multiplier; DROP TABLE pool; DROP TABLE strength');
    }

    public static function pairs(ResearchStore $db): int {
        return (int)$db->value('SELECT sum(a.size*(b.size-(t.a=t.b)))/2 FROM tie t
            JOIN cohort a ON a.id=t.a JOIN cohort b ON b.id=t.b');
    }
}

// Only explicitly edited weights travel in a URL, regardless of catalogue size.
function scenarioWeights(ResearchStore $db,array $input): array {
    $valid=[];
    if (is_array($input['w']??null)) foreach ($input['w'] as $code=>$value) {
        if ($db->value("SELECT 1 FROM entity WHERE kind='company' AND id=?",[$code])) $valid[$code]=true;
    }
    $weights=boardWeights($input,$valid);
    $weights['w']=array_filter($weights['w']??[],fn($v)=>$v!=1);
    return $weights;
}

function contributionRows(ResearchStore $db,string $id,array $weights,bool $method): array {
    $scale=100/$db->value('SELECT max(mass) FROM scores');
    $transfer=$scale*$weights['flow']/100;
    $sql="SELECT b.person,e.name,b.score,b.cohort,b.previous,b.degree,
        ?*b.previous*(1+(t.shared-1)*?/100.0)/b.degree received,
        ?*a.previous*(1+(t.shared-1)*?/100.0)/a.degree sent
        FROM scores a JOIN tie t ON t.a=a.cohort JOIN scores b ON b.cohort=t.b AND a.person<>b.person
        JOIN entity e ON e.id=b.person AND e.kind='person' WHERE a.person=?
        ORDER BY received DESC,e.rowid";
    $args=[$transfer,$weights['repeat'],$transfer,$weights['repeat'],$id];
    return $method?[$db->rows($sql.' LIMIT 2',$args),false]:windowRows($db,$sql,$args,'contributions');
}

function methodNodes(ResearchStore $db,array $score,array $weights,array $incoming): array {
    $nodes=[$score];
    if (!$incoming) return $nodes;
    $first=$incoming[0];
    $nodes[]=$first;
    // Prefer a triangle so the worked example can explain both directions.
    if (isset($incoming[1])) {
        $mutual=$db->row("SELECT b.*,e.name FROM scores b JOIN entity e ON e.kind='person' AND e.id=b.person
            JOIN tie t ON t.a=? AND t.b=b.cohort JOIN tie u ON u.a=? AND u.b=b.cohort
            WHERE b.person NOT IN (?,?) ORDER BY b.previous*(1+(t.shared-1)*?/100.0)/b.degree DESC,e.rowid LIMIT 1",
            [$score['cohort'],$first['cohort'],$score['person'],$first['person'],$weights['repeat']]);
        $nodes[]=$mutual??$incoming[1];
    }
    return $nodes;
}

function serviceHistory(ResearchStore $db,string $id,array $weights,array $score): void {
    [$promotions,$more]=windowRows($db,SEAT_QUERY.' JOIN promotion pr ON pr.sid=s.sid WHERE s.person=? ORDER BY s.sid',[$id],'promotions');
    foreach ($promotions as $event):
        $award=($weights['w'][$event['code']]??1)*$weights['ceo']/100;
?>
<p class="promotion"><strong>Director to CEO · <?=e($event['company'])?></strong><br>
Director from <?=e($event['appointed'])?> → CEO from <?=e($event['ceo'])?><br>
+<?=number_format($award,2)?> service points in <?=$event['transition']?> · <a href="<?=e($event['source'])?>">Appointment evidence ↗</a></p>
<?php endforeach; pager('promotions',$more,'profile');
    [$years,$more]=windowRows($db,"WITH RECURSIVE service(company,start,yr,finish) AS (
        SELECT company,start,start,finish FROM term WHERE person=?
        UNION ALL SELECT company,start,yr+1,finish FROM service WHERE yr<finish
    ) SELECT s.*,c.name,p.year FROM service s JOIN entity c ON c.kind='company' AND c.id=s.company
        LEFT JOIN promotion p ON p.person=? AND p.company=s.company ORDER BY yr,s.company",[$id,$id],'points');
?>
<details class="points" id="points" <?=isset($_GET['points'])?'open':''?>><summary><?=number_format($score['points'],2)?> weighted service points · View by year</summary>
<?php foreach ($years as $r):
    $points=($weights['w'][$r['company']]??1)*(1+min(9,$r['yr']-$r['start'])*$weights['tenure']/100+($r['yr']===$r['year']?$weights['ceo']/100:0));
?>
<div class="year"><b><?=$r['yr']?></b><span><?=e($r['name'])?> +<?=number_format($points,2)?></span></div>
<?php endforeach; pager('points',$more,'points'); ?>
<p>Service points set the initial share before network calculations and scaling.</p></details>
<?php
    [$records,$more]=windowRows($db,SEAT_QUERY.' WHERE s.person=? ORDER BY s.first,s.sid',[$id],'history');
    foreach ($records as $s): ?>
<section><strong><?=e($s['company'])?></strong> · <?=e($s['role'])?>
<p><?=$s['appointed']?'Appointed '.e($s['appointed']).' · Listed in ':'Start unknown · Observed on '?><a href="<?=e($s['source'])?>"><?=e($s['roster'])?> ↗</a>
<?php if ($s['note']): ?><br><?=e($s['note'])?><?php endif ?></p>
<a href="?<?=e(http_build_query(['network'=>1,'person'=>$id,'membership'=>$s['sid']]+$weights))?>#memberships">See this roster →</a></section>
<?php endforeach; pager('history',$more,'profile');
}
