<?php
declare(strict_types=1);

/** The private catalogue combines the small release snapshot with streamed imports. */
final class ResearchStore {
    private PDO $db;
    private array $writes=[];

    public function __construct(string $home, array $snapshot, array $boards, ?string $evidenceHome=null) {
        if (!extension_loaded('pdo_sqlite')) throw new RuntimeException('Enable PHP PDO SQLite for the research directory.');
        if (!is_dir($home) && !mkdir($home,0700,true) && !is_dir($home)) throw new RuntimeException('Research directory unavailable');
        $file=$home.'/research.sqlite';
        if (is_link($file)) throw new RuntimeException('Refusing linked database');
        $this->db=new PDO('sqlite:'.$file,null,null,[
            PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC
        ]);
        if (version_compare($this->value('SELECT sqlite_version()'),'3.33.0','<')) {
            throw new RuntimeException('The research directory requires SQLite 3.33 or newer.');
        }
        $this->exec('PRAGMA foreign_keys=ON; PRAGMA busy_timeout=15000; PRAGMA temp_store=FILE');
        if (!$this->value('PRAGMA user_version')) {
            chmod($file,0600);
            $this->create($home);
        }
        // Version the derived index independently from the durable tables.
        $seed=hash('sha256',json_encode([2,$snapshot,$boards],JSON_THROW_ON_ERROR));
        if ($this->value('SELECT seed FROM state')!==$seed) {
            $this->transaction(function () use ($seed,$snapshot,$boards) {
                if ($this->value('SELECT seed FROM state')===$seed) return;
                $this->exec("DELETE FROM seat WHERE seeded=1; UPDATE entity SET seeded=0 WHERE seeded=1");
                $this->seed($snapshot,$boards);
                // Retain an old release identity if a private observation still references it.
                $this->exec("DELETE FROM entity WHERE seeded=0 AND private=0
                    AND NOT EXISTS (SELECT 1 FROM seat WHERE person=entity.id AND entity.kind='person')
                    AND NOT EXISTS (SELECT 1 FROM seat WHERE company=entity.id AND entity.kind='company')
                    AND NOT EXISTS (SELECT 1 FROM relation WHERE src_kind=entity.kind AND src=entity.id)
                    AND NOT EXISTS (SELECT 1 FROM relation WHERE dst_kind=entity.kind AND dst=entity.id)");
                $this->run('UPDATE state SET seed=?',[$seed]);
                $this->rebuild();
            });
        }
        if ($evidenceHome!==null) $this->syncReports($evidenceHome);
        $this->directoryEvidence($evidenceHome);
    }

    // Import only stored, successfully parsed PDFs. The public and operator
    // catalogues have separate indexes and consume the same source observations.
    private function syncReports(string $home): void {
        $path=$home.'/coverage.sqlite';
        if (!is_file($path) || is_link($path)) return;
        $pilot=new PDO('sqlite:'.$path,null,null,[PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $columns=$pilot->query('PRAGMA table_info(jobs)')->fetchAll(PDO::FETCH_COLUMN,1);
        if (!in_array('object',$columns,true)) return;
        $history=$pilot->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='reading_history'")->fetchColumn();
        $revision=$history?'(SELECT COALESCE(MAX(revision),0) FROM reading_history WHERE digest=jobs.digest)':'0';
        $jobs=$pilot->query("SELECT jobs.*,$revision AS version FROM jobs WHERE place>0 AND status='found' AND object IS NOT NULL
            AND people IS NOT NULL AND page>0 ORDER BY year,place")->fetchAll();
        if (!$jobs) return;
        $this->exec('CREATE TABLE IF NOT EXISTS indexed_reports(digest TEXT PRIMARY KEY, company TEXT, year INTEGER, page INTEGER, imported INTEGER)');
        $this->exec('CREATE TABLE IF NOT EXISTS report_versions(digest TEXT PRIMARY KEY, version INTEGER)');
        $versions='SELECT i.digest,COALESCE(v.version,0) AS version FROM indexed_reports i LEFT JOIN report_versions v USING(digest)';
        $known=$this->run($versions)->fetchAll(PDO::FETCH_KEY_PAIR);
        $new=array_filter($jobs,fn($j)=>($known[$j['digest']]??-1)<$j['version'] && preg_match('/^[a-f0-9]{64}$/D',$j['digest']??'')
            && preg_match('/^[A-Z0-9]{2,6}$/D',$j['symbol']) && $j['object']===ReportStore::objectKey((int)$j['year'],$j['symbol'],$j['digest']));
        if (!$new) return;
        $this->transaction(function() use ($new,$versions,$pilot) {
            $changed=0;
            foreach ($new as $j) {
                $year=(int)$j['year'];
                $ticker=$j['symbol'];
                $names=json_decode($j['people'],true);
                if (!is_array($names) || count($names)<5 || count($names)>20 || !filter_var($j['pdf'],FILTER_VALIDATE_URL) || !str_starts_with($j['pdf'],'https://')) continue;
                $current=$this->row($versions.' WHERE i.digest=?',[$j['digest']]);
                $previous=null;
                if ($current) {
                    $version=(int)$current['version'];
                    if ($version>=$j['version']) continue;
                    $snapshot=$pilot->prepare('SELECT facts FROM reading_history WHERE digest=? AND revision>? ORDER BY revision LIMIT 1');
                    $snapshot->execute([$j['digest'],$version]);
                    $previous=json_decode($snapshot->fetchColumn()?:'{}',true);
                }
                $company=$this->value("SELECT id FROM entity WHERE kind='company' AND (ticker=? OR id=?) ORDER BY id=? DESC LIMIT 1",[$ticker,$ticker,$ticker]);
                if (!$company) {
                    $company=$ticker;
                    $this->entity('company',$ticker,$j['name']?:$ticker,$ticker,'',false);
                }
                $facts=json_decode($j['facts']??'{}',true);
                foreach ($names as $name) {
                    if (!is_string($name) || trim($name)==='') continue;
                    // Only reuse a unique name already observed at this issuer.
                    $matches=$this->rows("SELECT DISTINCT s.person FROM seat s JOIN entity e ON e.kind='person' AND e.id=s.person
                        WHERE s.company=? AND e.name=? COLLATE NOCASE LIMIT 2",[$company,$name]);
                    $person=count($matches)===1?$matches[0]['person']:'report-'.hash('sha256',$ticker."\0".$name);
                    if (count($matches)!==1) $this->entity('person',$person,$name,'','',false);
                    $existing=$this->row('SELECT * FROM seat WHERE company=? AND person=? AND last=?',[$company,$person,$year]);
                    $next=self::reportSeat($j,$company,$person,$facts[$name]??[]);
                    if ($existing) {
                        if ($previous===null || $existing['seeded'] || $existing['ceo']!=='' || $existing['ages']!=='[]'
                            || $existing['evidence']!=='report') continue;
                        // Only refresh an exact, unreviewed projection of the prior reading.
                        $old=self::reportSeat($j,$company,$person,$previous[$name]??[]);
                        if ($old===$next || $existing['note']!==$old['detail'] || $existing['role']!==$old['role']
                            || $existing['appointed']!==$old['appointed'] || $existing['source']!==$old['source']
                            || $existing['roster']!==$old['roster_label'] || $existing['document']!==$old['document']
                            || $this->value('SELECT 1 FROM review WHERE appointment=?',[$existing['appointment']])) continue;
                    }
                    $changed+=$this->seat($next,false,$existing['sid']??null);
                }
                $this->run('INSERT OR IGNORE INTO indexed_reports VALUES(?,?,?,?,?)',[$j['digest'],$company,$year,$j['page'],time()]);
                if ($j['version']) $this->run('INSERT OR REPLACE INTO report_versions VALUES(?,?)',[$j['digest'],$j['version']]);
            }
            if ($changed) $this->rebuild();
        });
    }

    private static function reportSeat(array $j,string $company,string $person,array $f): array {
        $year=(int)$j['year'];
        $ticker=$j['symbol'];
        $detail=['Attendance table, provisional identity.'];
        if (isset($f['held'])) $detail[]='Board meetings attended: '.$f['attended'].'/'.$f['held'].'.';
        if (isset($f['regular']['held'],$f['regular']['attended'])) {
            $detail[]='Regular board meetings attended '.$f['regular']['attended'].'/'.$f['regular']['held'].'. Special meetings excluded.';
        }
        if (isset($f['departed'])) $detail[]='Departed '.$f['departed'].'.';
        foreach (['bio'=>'Biography','qualifications'=>'Qualifications'] as $key=>$label) {
            if (isset($f[$key],$f[$key.'_page'])) $detail[]=$label.' (p. '.$f[$key.'_page'].'): '.$f[$key];
        }
        $date=$f['appointed']??'';
        if ((int)substr($date,-4)>$year) $date='';
        return ['person_id'=>$person,'company_id'=>$company,'year'=>$year,
            'role'=>(!empty($f['former']) || isset($f['departed']))?'Former director':(!empty($f['chair'])?'Board chair':'Director'),
            'appointed'=>$date,'detail'=>implode(' ',$detail),'document'=>$ticker.' annual report '.$year,
            'roster_label'=>$year.' attendance table','source'=>explode('#',$j['pdf'])[0].'#page='.$j['page']];
    }

    /** Read the live evidence ledger, including earlier submissions, without
     * copying private imports or inventing board memberships from prose. */
    private function directoryEvidence(?string $home): void {
        $file=$home.'/coverage.sqlite';
        $available=false;
        if ($home!==null && is_file($file) && !is_link($file)) {
            $this->run('ATTACH DATABASE ? AS pilot',[$file]);
            $available=(int)$this->value("SELECT count(*) FROM pilot.sqlite_master WHERE type='table'
                AND name IN ('jobs','agent_intake','agent_names')")===3;
        }
        if (!$available) {
            $this->exec("CREATE TEMP VIEW directory_entity AS SELECT rowid AS position,* FROM entity;
                CREATE TEMP VIEW contributions AS SELECT NULL id,NULL year,NULL symbol,NULL note,NULL pdf,
                    NULL status,NULL created,NULL agent_number,NULL company WHERE 0");
        } else {
            $this->exec("CREATE TEMP VIEW contributions AS SELECT i.*,
                COALESCE((SELECT id FROM entity WHERE kind='company' AND id=i.symbol),
                    (SELECT id FROM entity WHERE kind='company' AND ticker=i.symbol ORDER BY id LIMIT 1),
                    i.symbol) company FROM (".AgentGate::EVIDENCE_SQL.") i");
            $this->exec("CREATE TEMP VIEW directory_entity AS
                SELECT rowid AS position,* FROM entity UNION ALL
                SELECT NULL,'company',c.company,COALESCE(NULLIF(j.name,''),c.symbol),c.symbol,'',
                    lower(c.symbol||' '||COALESCE(j.name,'')),0,0
                FROM (SELECT company,symbol,max(year) year FROM contributions GROUP BY company,symbol) c
                LEFT JOIN pilot.jobs j USING(symbol,year)
                WHERE NOT EXISTS(SELECT 1 FROM entity WHERE kind='company' AND id=c.company)");
        }
        $this->exec("CREATE TEMP VIEW company_evidence AS
            SELECT company,last,evidence,roster,sid FROM seat UNION ALL
            SELECT company,year,'agent',year||' research note',NULL FROM contributions GROUP BY company,year");
    }

    public function exec(string $sql): void { $this->db->exec($sql); }
    public function run(string $sql,array $args=[]): PDOStatement {
        $stmt=$this->db->prepare($sql);
        $stmt->execute($args);
        return $stmt;
    }
    public function value(string $sql,array $args=[]): mixed { return $this->run($sql,$args)->fetchColumn(); }
    public function row(string $sql,array $args=[]): ?array { return $this->run($sql,$args)->fetch() ?: null; }
    public function rows(string $sql,array $args=[]): array { return $this->run($sql,$args)->fetchAll(); }

    private function transaction(callable $work): void {
        $this->exec('BEGIN IMMEDIATE');
        try {
            $work();
            $this->exec('COMMIT');
        } catch (Throwable $e) {
            $this->exec('ROLLBACK');
            throw $e;
        }
    }

    private function create(string $home): void {
        $this->transaction(function () use ($home) {
            if ($this->value('PRAGMA user_version')) return;
            $this->exec(<<<'SQL'
CREATE TABLE state(seed TEXT, revision INTEGER NOT NULL);
INSERT INTO state VALUES('',0);
CREATE TABLE entity(
    kind TEXT NOT NULL CHECK(kind IN ('company','person')), id TEXT NOT NULL, name TEXT NOT NULL,
    ticker TEXT NOT NULL, sector TEXT NOT NULL, search TEXT NOT NULL,
    seeded INTEGER NOT NULL, private INTEGER NOT NULL, PRIMARY KEY(kind,id)
);
CREATE INDEX entity_name ON entity(kind,name COLLATE NOCASE,id);
CREATE INDEX entity_sector ON entity(kind,sector);
CREATE TABLE seat(
    sid INTEGER PRIMARY KEY, person TEXT NOT NULL, company TEXT NOT NULL,
    person_kind TEXT GENERATED ALWAYS AS ('person'), company_kind TEXT GENERATED ALWAYS AS ('company'),
    roster TEXT NOT NULL, role TEXT NOT NULL, appointed TEXT NOT NULL, first INTEGER NOT NULL, last INTEGER NOT NULL,
    source TEXT NOT NULL, note TEXT NOT NULL, evidence TEXT NOT NULL, document TEXT NOT NULL,
    ceo TEXT NOT NULL, transition INTEGER, ages TEXT NOT NULL, seeded INTEGER NOT NULL,
    appointment TEXT NOT NULL, fingerprint TEXT NOT NULL UNIQUE,
    FOREIGN KEY(person_kind,person) REFERENCES entity(kind,id),
    FOREIGN KEY(company_kind,company) REFERENCES entity(kind,id)
);
CREATE INDEX career ON seat(person,company,roster);
CREATE INDEX by_person ON seat(person,sid);
CREATE INDEX by_company ON seat(company,last DESC,sid);
CREATE INDEX roster ON seat(company,roster,person);
CREATE INDEX observed ON seat(last,company);
CREATE INDEX by_role ON seat(role,person);
CREATE INDEX by_appointment ON seat(appointment);
CREATE TABLE relation(
    rid INTEGER PRIMARY KEY, src_kind TEXT NOT NULL, src TEXT NOT NULL, label TEXT NOT NULL,
    dst_kind TEXT NOT NULL, dst TEXT NOT NULL, observed TEXT NOT NULL, source TEXT NOT NULL,
    note TEXT NOT NULL, UNIQUE(src_kind,src,label,dst_kind,dst,observed,source,note),
    FOREIGN KEY(src_kind,src) REFERENCES entity(kind,id),
    FOREIGN KEY(dst_kind,dst) REFERENCES entity(kind,id)
);
CREATE INDEX outgoing ON relation(src_kind,src,rid);
CREATE INDEX incoming ON relation(dst_kind,dst,rid);
CREATE TABLE term(person TEXT, company TEXT, start INTEGER, finish INTEGER, years INTEGER, bonus INTEGER,
    PRIMARY KEY(person,company,start)) WITHOUT ROWID;
CREATE TABLE promotion(person TEXT, company TEXT, sid INTEGER, year INTEGER, PRIMARY KEY(person,company)) WITHOUT ROWID;
CREATE TABLE member(person TEXT PRIMARY KEY, cohort INTEGER);
CREATE INDEX cohort_members ON member(cohort);
CREATE TABLE cohort(id INTEGER PRIMARY KEY, size INTEGER);
CREATE TABLE tie(a INTEGER,b INTEGER,shared INTEGER,PRIMARY KEY(a,b)) WITHOUT ROWID;
CREATE TABLE review(appointment TEXT PRIMARY KEY, gender TEXT NOT NULL, source TEXT NOT NULL, recorded INTEGER NOT NULL);
CREATE VIEW appointments AS
  SELECT s.appointment,s.person id,s.company code,s.appointed date,
    CASE WHEN s.appointed<>'' THEN s.first END year,coalesce(r.gender,'unknown') gender,coalesce(r.source,'') source
  FROM seat s LEFT JOIN review r USING(appointment) GROUP BY s.appointment;
PRAGMA user_version=1;
SQL);
            // Migrate the original private reviews only once. Leave the JSON file untouched.
            if (defined('OBC_DIRECTORY') && is_file($home.'/appointment-reviews.json')) {
                foreach (ObcInstaller::readJson($home.'/appointment-reviews.json') as $key=>$r) {
                    $this->run('INSERT INTO review VALUES (?,?,?,?)',[$key,$r['gender'],$r['source'],$r['recorded']]);
                }
            }
        });
    }

    private function write(string $sql,array $args): int {
        $stmt=$this->writes[$sql] ??= $this->db->prepare($sql);
        $stmt->execute($args);
        return $stmt->rowCount();
    }

    private function entity(string $kind,string $id,string $name,string $ticker,string $sector,bool $seed): int {
        $args=[$kind,$id,$name,$ticker,$sector,mb_strtolower($name.' '.$ticker.' '.$id),(int)$seed,(int)!$seed];
        $changed=$this->write('INSERT INTO entity VALUES(?,?,?,?,?,?,?,?) ON CONFLICT(kind,id) DO NOTHING',$args);
        if (!$changed) {
            $current=$this->row('SELECT * FROM entity WHERE kind=? AND id=?',[$kind,$id]);
            if ($current['name']!==$name || $current['ticker']!==$ticker || $current['sector']!==$sector) {
                if (!$seed || $current['private'] || $current['seeded']) throw new InvalidArgumentException("Conflicting $kind ID $id");
                $this->run('UPDATE entity SET name=?,ticker=?,sector=?,search=? WHERE kind=? AND id=?',
                    [$name,$ticker,$sector,$args[5],$kind,$id]);
            }
            if ($seed && !$current['seeded']) $this->run('UPDATE entity SET seeded=1 WHERE kind=? AND id=?',[$kind,$id]);
        }
        return $changed;
    }

    private function seat(array $r,bool $seed,?int $refresh=null): int {
        $person=self::id($r,'person_id');
        $company=self::id($r,'company_id');
        $last=$r['year']??null;
        if (!is_int($last) || $last<1800 || $last>2200) throw new InvalidArgumentException('Expected observation year 1800–2200');
        $appointed=self::field($r,'appointed','');
        $first=$appointed===''?$last:self::year($appointed);
        if ($first>$last) throw new InvalidArgumentException('Appointment after observation');
        $ceo=self::field($r,'ceo_appointed','');
        if (!$seed && $ceo!=='' && !laterCeoStart($appointed,$ceo,$last)) {
            throw new InvalidArgumentException('CEO transition needs a confirmed earlier appointment and a dated CEO start');
        }
        $transition=$ceo!=='' && laterCeoStart($appointed,$ceo,$last) ? (int)substr($ceo,-4) : null;
        $roster=self::field($r,'roster_label',$last.' annual report');
        if (!preg_match('/^'.$last.'\b/',$roster)) throw new InvalidArgumentException('Roster must start with the observation year');
        $type=self::field($r,'evidence','report');
        if ($type==='snapshot' && !isset($r['roster_label'])) throw new InvalidArgumentException('Snapshots require a dated roster_label');
        if (!in_array($type,['snapshot','report'],true)) throw new InvalidArgumentException('Unknown evidence type');
        $args=[$person,$company,$roster,self::field($r,'role'),$appointed,$first,$last,self::source($r),
            self::field($r,'detail',''),$type,self::field($r,'document',''),$ceo,$transition,
            json_encode($r['age_observations']??[],JSON_THROW_ON_ERROR)];
        $key=hash('sha256',json_encode([$person,$company,$appointed],JSON_THROW_ON_ERROR));
        $fingerprint=hash('sha256',json_encode($args,JSON_THROW_ON_ERROR));
        if ($refresh!==null) {
            return $this->write('UPDATE seat SET role=?,appointed=?,first=?,note=?,appointment=?,fingerprint=? WHERE sid=?',
                [$args[3],$appointed,$first,$args[8],$key,$fingerprint,$refresh]);
        }
        return $this->write('INSERT INTO seat(person,company,roster,role,appointed,first,last,source,note,evidence,document,
            ceo,transition,ages,seeded,appointment,fingerprint) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
            ON CONFLICT(fingerprint) DO NOTHING',[...$args,(int)$seed,$key,$fingerprint]);
    }

    private static function year(string $value): int {
        foreach (['Y','F Y','j F Y','Y-m','Y-m-d'] as $format) {
            $date=DateTimeImmutable::createFromFormat('!'.$format,$value);
            if ($date && $date->format($format)===$value && $date->format('Y')>=1800) return (int)$date->format('Y');
        }
        throw new InvalidArgumentException('Invalid appointment date');
    }

    private static function field(array $r,string $name,?string $default=null): string {
        $v=$r[$name]??$default;
        if (!is_string($v) || ($default===null && trim($v)==='') || str_contains($v,"\0")) {
            throw new InvalidArgumentException("Invalid $name");
        }
        return trim($v);
    }
    private static function id(array $r,string $name): string {
        $v=self::field($r,$name);
        if (!preg_match('/^[a-zA-Z0-9_.~-]+$/D',$v)) throw new InvalidArgumentException("Invalid $name");
        return $v;
    }
    private static function source(array $r): string {
        $url=self::field($r,'source');
        if (parse_url($url,PHP_URL_SCHEME)!=='https' || !filter_var($url,FILTER_VALIDATE_URL) || parse_url($url,PHP_URL_USER)!==null) {
            throw new InvalidArgumentException('Expected an HTTPS source');
        }
        return $url;
    }

    private function seed(array $snapshot,array $boards): void {
        // Defaults describe the bundled sample only. Unknown issuers require no code change.
        $metadata=['BHP'=>['BHP','Materials'],'CBA'=>['CBA','Financials'],'WOW'=>['WOW','Consumer staples'],
            'MBL'=>['','Financials'],'MGL'=>['MQG','Financials'],'BSL'=>['BSL','Materials'],'CPU'=>['CPU','Industrials']];
        foreach ($snapshot as $r) {
            if (isset($r['board']) || !preg_match('~director|chair~i',$r['role'])) continue;
            $code=$r['company_id'];
            [$ticker,$sector]=$metadata[$code]??['',''];
            $this->entity('company',$code,$r['company'],$r['asx_code']??$ticker,$r['sector']??$sector,true);
            $this->entity('person',$r['person_id'],$r['name'],'','',true);
            if ($code==='MGL' && $r['year']===2024) $r['document']='Macquarie Bank annual report 2024';
            $this->seat($r,true);
        }
        foreach ($boards as $code=>$board) {
            $name=['BSL'=>'BlueScope Steel','CPU'=>'Computershare'][$code]??$board['company'];
            $this->entity('company',(string)$code,$name,(string)$code,$metadata[$code][1]??'',true);
            foreach ($board['directors'] as $director=>$role) {
                $id=hash('sha256',$code."\0".$director);
                $this->entity('person',$id,$director,'','',true);
                $this->seat(['company_id'=>(string)$code,'person_id'=>$id,'role'=>$role,'year'=>(int)substr($board['checked'],0,4),
                    'roster_label'=>substr($board['checked'],0,10),'source'=>BOARDS[$code]??$board['source'],'evidence'=>'snapshot'],true);
            }
        }
    }

    /** One transaction per stream. No whole-file decode and no network fetches. */
    public function ingest($input): int {
        $count=0;
        $this->transaction(function () use ($input,&$count) {
            $line=0;
            $memberships=0;
            while (($raw=fgets($input))!==false) {
                ++$line;
                if (trim($raw)==='') continue;
                try {
                    $r=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
                    if (!is_array($r)) throw new InvalidArgumentException('Expected an object');
                    $type=self::field($r,'type');
                    if ($type==='company' || $type==='person') {
                        $count+=$this->entity($type,self::id($r,'id'),self::field($r,'name'),
                            $type==='company'?self::field($r,'ticker',''):'',$type==='company'?self::field($r,'sector',''):'',false);
                    } elseif ($type==='membership') {
                        if (isset($r['age_observations'])) throw new InvalidArgumentException('Age evidence is only supported in reviewed releases');
                        $memberships+=$this->seat($r,false);
                    } elseif ($type==='relationship') {
                        $from=self::id($r,'from_id'); $to=self::id($r,'to_id');
                        $src=self::field($r,'from_kind'); $dst=self::field($r,'to_kind');
                        if ($src===$dst && $from===$to) throw new InvalidArgumentException('Self relationship');
                        $observed=self::field($r,'observed');
                        self::year($observed);
                        $count+=$this->write('INSERT INTO relation(src_kind,src,label,dst_kind,dst,observed,source,note)
                            VALUES(?,?,?,?,?,?,?,?) ON CONFLICT DO NOTHING',
                            [$src,$from,self::field($r,'label'),$dst,$to,$observed,self::source($r),self::field($r,'detail','')]);
                    } else throw new InvalidArgumentException('Unknown record type');
                } catch (Throwable $e) {
                    throw new InvalidArgumentException("Line $line: ".$e->getMessage(),0,$e);
                }
            }
            if (!feof($input)) throw new RuntimeException('Input stopped unexpectedly');
            $count+=$memberships;
            if ($memberships) $this->rebuild();
            elseif ($count) $this->exec('UPDATE state SET revision=revision+1');
        });
        return $count;
    }

    private function rebuild(): void {
        ResearchRank::index($this);
        $this->exec('UPDATE state SET revision=revision+1');
    }
}
