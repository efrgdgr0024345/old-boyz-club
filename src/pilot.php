<?php
declare(strict_types=1);

final class PilotSource {
    const DATES = [2023=>'20231229',2024=>'20241231',2025=>'20251231'];
    const FUND = 'https://www.blackrock.com/au/products/251852/ishares-core-s-p-asx-200-etf/1478358644060.ajax?fileType=csv&fileName=IOZ_holdings&dataType=fund&asOfDate=';
    const ASX = 'https://www.asx.com.au/asx/v2/statistics/';
    const PDF = '~^https://announcements\.asx\.com\.au/asxpdf/[0-9]{8}/pdf/[a-z0-9]+\.pdf$~D';

    static function ranking(string $csv,int $year): array {
        $lines = preg_split('/\R/',trim($csv));
        $date = DateTimeImmutable::createFromFormat('!Ymd',self::DATES[$year])->format('d-M-Y');
        if (!str_contains($lines[0],'Fund Holdings as of') || !str_contains($lines[0],$date)) {
            throw new RuntimeException('Holdings date did not match '.$date);
        }
        $stocks = [];
        foreach ($lines as $line) {
            $cells = str_getcsv($line,',','"','');
            if (($cells[3] ?? '') !== 'Equity' || ($cells[10] ?? '')!=='ASX - All Markets') continue;
            $value = str_replace(',','',$cells[4]);
            $symbol = $cells[0];
            if (!is_numeric($value) || !is_numeric($cells[5]) || !preg_match('/^[A-Z0-9]{2,6}$/D',$symbol)
                || empty($cells[1]) || isset($stocks[$symbol])) throw new RuntimeException('Invalid or repeated holding');
            $stocks[$symbol] = ['symbol'=>$symbol,'name'=>$cells[1],'weight'=>(float)$cells[5],'value'=>(float)$value];
        }
        if (count($stocks)<150 || count($stocks)>250) throw new RuntimeException('Incomplete IOZ equity list');
        usort($stocks,fn($a,$b)=>$b['value']<=>$a['value'] ?: strcmp($a['symbol'],$b['symbol']));
        return array_slice($stocks,0,10);
    }

    // December reporters publish the annual report in the following calendar year.
    static function publication(string $symbol,int $year): int {
        return $year + (int)in_array($symbol,['RIO','WDS'],true);
    }

    static function search(string $symbol,int $year): string {
        $year=self::publication($symbol,$year);
        return self::ASX."announcements.do?by=asxCode&asxCode=$symbol&timeframe=Y&year=$year";
    }

    static function report(string $html,string $symbol,int $year): array {
        $doc = new DOMDocument();
        $doc->loadHTML($html,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
        $text = preg_replace('/\s+/',' ',$doc->textContent);
        if (!str_contains($text,"($symbol)") || !str_contains($text,"01/01/".self::publication($symbol,$year))) {
            throw new RuntimeException('ASX results did not confirm ticker and year');
        }
        $found = [];
        foreach ($doc->getElementsByTagName('a') as $a) {
            $title = trim(preg_replace('/\s+/u',' ',$a->textContent));
            if (!preg_match('~displayAnnouncement\.do\?display=pdf&idsId=(\d+)$~',$a->getAttribute('href'),$m)
                || !preg_match('/annual (?:financial |integrated )?report/i',$title)
                || preg_match('/20.f|ANZBGL|US Annual|sustainab|meeting|AGM|changes to|amendment|notice of|tax report|half.year/i',$title)) continue;
            if (preg_match('/\b20\d\d\b/',$title,$yr) && (int)$yr[0]!==$year) continue;
            if (self::publication($symbol,$year)!==$year && !str_contains($title,(string)$year)) continue;
            $found[$m[1]] = $title;
        }
        if (!$found) throw new RuntimeException('No matching annual report in the ASX results');
        if (count($found)===2 && $symbol==='TLS') {
            $amended=array_filter($found,fn($title)=>stripos($title,'(Amended)')!==false);
            if (count($amended)===1) $found=$amended;
        }
        if (count($found)>1) throw new RuntimeException('Multiple reports matched. Document selection unresolved');
        return ['title'=>reset($found),'listing'=>self::ASX.'displayAnnouncement.do?display=pdf&idsId='.array_key_first($found)];
    }

    static function pdfLink(string $html): string {
        preg_match_all('~https://announcements\.asx\.com\.au/asxpdf/[0-9]{8}/pdf/[a-z0-9]+\.pdf~',$html,$m);
        $urls = array_unique($m[0]);
        if (count($urls)!==1) throw new RuntimeException('No unique public ASX PDF link');
        return $urls[0];
    }

    static function fetch(string $url,string $file): void {
        if (!preg_match(self::PDF,$url) && !str_starts_with($url,self::ASX) && !str_starts_with($url,self::FUND)) {
            throw new RuntimeException('Unapproved source');
        }
        $out = fopen($file,'xb');
        if (!$out) throw new RuntimeException('Cannot create private temporary file');
        $size = 0;
        $limit = preg_match(self::PDF,$url) ? 80000000 : 5000000;
        try {
            sleep(1);
            $curl = curl_init($url);
            curl_setopt_array($curl,[
                CURLOPT_USERAGENT=>'OldBoyzClub/1.0 (+https://github.com/efrgdgr0024345/old-boyz-club)',
                CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS, CURLOPT_TIMEOUT=>55, CURLOPT_CONNECTTIMEOUT=>10,
                CURLOPT_FOLLOWLOCATION=>false,CURLOPT_ENCODING=>'',
                CURLOPT_WRITEFUNCTION=>static function ($handle,$chunk) use (&$size,$limit,$out) {
                    $size+=strlen($chunk);
                    return $size>$limit ? 0 : fwrite($out,$chunk);
                }
            ]);
            $ok = curl_exec($curl);
            $status = curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
            if ($size>$limit) throw new RuntimeException('Source exceeds download limit');
            if (!$ok || !$size || $status!==200) throw new RuntimeException($status && $status!==200 ? "Source returned HTTP $status" : 'Connection failed or response incomplete',$status);
        } finally { fclose($out); }
    }

    static function extract(string $path,int $year): array {
        if (file_get_contents($path,false,null,0,5)!=='%PDF-') throw new RuntimeException('Document is not a PDF');
        $process=proc_open([pdfReader(),'-raw','-f','1','-l','450',$path,$path.'.txt'],[], $pipes);
        if (!$process || proc_close($process)!==0 || filesize($path.'.txt')>16000000) throw new RuntimeException('Could not read PDF text');
        $pages=explode("\f",file_get_contents($path.'.txt'));
        $data=self::attendance($pages);
        if (!$data) throw new RuntimeException('No reliable director attendance table found');
        return $data;
    }

    // Raw PDF text can attach consecutive superscript letters to surnames.
    // Require at least five consecutive markers before trimming any letters.
    static function stripFootnotes(array $names): array {
        $last=null;
        $sequence=[];
        $apply=static function () use (&$names,&$sequence) {
            if (count(array_unique($sequence))>=5) {
                foreach ($sequence as $index=>$letter) $names[$index]=substr($names[$index],0,-1);
            }
            $sequence=[];
        };
        foreach ($names as $index=>$name) {
            $letter=substr($name,-1);
            if (!preg_match('/^[a-z]$/D',$letter)) { $apply(); $last=null; continue; }
            if ($last!==null && $letter!==$last && ord($letter)!==ord($last)+1) {
                // An unannotated row may interrupt a sequence.
                if (isset($names[$index+1]) && substr($names[$index+1],-1)===chr(ord($last)+1)) continue;
                $apply();
            }
            $sequence[$index]=$letter;
            $last=$letter;
        }
        $apply();
        return array_values(array_unique($names));
    }

    // Table rows identify service during the reporting period. They do not prove
    // a start date, full-year overlap or membership at the end of the year.
    static function attendance(array $pages): ?array {
        $best=[];
        foreach ($pages as $n=>$page) {
            $page=str_replace(["\xc2\xa0","‑","–","’","\r"],[' ','-','-',"'",""],$page);
            if (!preg_match('/\bboard\b/i',$page) || !preg_match('/director/i',$page)
                || !preg_match('/attend|meetings of|meetings held|directors.{0,3} meetings/i',$page)) continue;
            $lines=explode("\n",$page);
            $names=[];
            foreach ($lines as $i=>$line) {
                $line=trim($line);
                if (preg_match('~^(?:C )?\d{1,2}(?:/| +)\d{1,2}\b~',$line) && $i>0) $line=trim($lines[$i-1]).' '.$line;
                if (!preg_match("~^([A-Z][\\pL.' -]{1,55}?)(?: ?\\(?\\d{1,2}\\)?)?(?: C)? +\\d{1,2}(?:/| +)\\d{1,2}(?: |$)~u",$line,$m)) continue;
                $name=trim($m[1]);
                $prior=trim($lines[$i-1] ?? '');
                if (preg_match('/^\d/',$lines[$i] ?? '')) $prior=trim($lines[$i-2] ?? '');
                if (str_ends_with($prior,'-') && !str_contains($name,' ')) {
                    $name=$prior.$name;
                    $prior=trim($lines[$i-2] ?? '');
                }
                if (preg_match('/^[A-Z][a-z]+$/',$prior) && preg_match('/^[A-Z][\pL\x27-]+(?: A[OMC])?$/u',$name)) $name=$prior.' '.$name;
                if (!str_contains($name,' ') || preg_match('/director|committee|board|meetings|other|total|financial|attendance|held|chair|report|benefits|remuneration|executive|company|number|year|group|limited|share|audit|risk|governance|capital|million|cost|fees|salary|review|section|management|entitled|independent|interest|balance|performance|note |\b(?:jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)\b/i',$name)) continue;
                if (!preg_match('/^[A-Z][\pL.\x27-]*(?: (?:[A-Z][\pL.\x27-]*|van|de|von|der)){1,5}$/uD',$name)) continue;
                if (!preg_match('/[a-z]/',$name)) continue; // A line of honours alone is not a name.
                $names[$name]=true;
            }
            if (count($names)>=5 && count($names)<=20 && count($names)>count($best)) {
                $best=self::stripFootnotes(array_keys($names));
                $pageNo=$n+1;
            }
        }
        return $best ? ['people'=>json_encode($best,JSON_THROW_ON_ERROR),'page'=>$pageNo] : null;
    }

}

final class Pilot {
    public PDO $db;
    public function __construct(private string $home, private $transfer = [PilotSource::class,'fetch']) {
        if (is_link($home.'/coverage.sqlite') || is_link($home.'/coverage.lock')) throw new RuntimeException('Unsafe crawler storage');
        $this->db = new PDO('sqlite:'.$home.'/coverage.sqlite',null,null,[
            PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC
        ]);
        $this->db->exec("PRAGMA busy_timeout=5000;
            CREATE TABLE IF NOT EXISTS run(id INTEGER PRIMARY KEY, state TEXT, pause_until INTEGER DEFAULT 0);
            INSERT OR IGNORE INTO run(id,state) VALUES(1,'idle');
            CREATE TABLE IF NOT EXISTS jobs(
                year INTEGER, place INTEGER, symbol TEXT, name TEXT, weight REAL, stage TEXT, status TEXT DEFAULT 'pending',
                title TEXT, listing TEXT, pdf TEXT, digest TEXT, page INTEGER, people TEXT, reason TEXT, checked INTEGER,
                PRIMARY KEY(year,place), UNIQUE(year,symbol));
            CREATE TABLE IF NOT EXISTS events(
                year INTEGER,place INTEGER,stage TEXT,status TEXT,reason TEXT,at INTEGER,source TEXT,hash TEXT,bytes INTEGER);
        ");
        foreach (PilotSource::DATES as $year=>$date) $this->sql("INSERT OR IGNORE INTO jobs(year,place,stage) VALUES(?,0,'ranking')",[$year]);
    }

    function sql(string $sql,array $args=[]): PDOStatement {
        $q=$this->db->prepare($sql);
        $q->execute($args);
        return $q;
    }
    function jobs(): array { return $this->sql('SELECT * FROM jobs ORDER BY year DESC,place')->fetchAll(); }
    function state(): string { return $this->sql('SELECT state FROM run')->fetchColumn(); }

    function command(string $action): void {
        if ($action==='pause') {
            $this->sql("UPDATE run SET state='paused' WHERE state='running'");
            return;
        }
        if (!in_array($action,['start','retry','step'],true)) throw new RuntimeException('Unknown operation');
        $lock=fopen($this->home.'/coverage.lock','c');
        if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) return;
        try {
            $run=$this->sql('SELECT * FROM run')->fetch();
            if ($action==='step' && $run['state']!=='running') return;
            if ($run['pause_until']>time()) return;
            if ($action==='retry') $this->sql("UPDATE jobs SET status='pending' WHERE status='gap'");
            if ($action!=='step') {
                $this->sql("UPDATE run SET state='running'");
                return;
            }
            $this->sql("UPDATE jobs SET status='pending' WHERE status='running'");
            $job=$this->sql("SELECT * FROM jobs WHERE status='pending' ORDER BY place=0 DESC,year DESC,place LIMIT 1")->fetch();
            if ($job) $this->process($job);
            if (!$this->sql("SELECT COUNT(*) FROM jobs WHERE status='pending'")->fetchColumn()) {
                $this->sql("UPDATE run SET state='finished'");
            }
        } finally { fclose($lock); }
    }
    private function process(array $job): void {
        $year=$job['year'];
        $place=$job['place'];
        $stage=$job['stage'];
        $url=match($stage) {
            'ranking'=>PilotSource::FUND.PilotSource::DATES[$year],
            'search'=>PilotSource::search($job['symbol'],$year),
            'resolve'=>$job['listing'],
            'extract'=>$job['pdf']
        };
        $this->sql("UPDATE jobs SET status='running',checked=? WHERE year=? AND place=?",[time(),$year,$place]);
        $file=$this->home.'/pilot-'.bin2hex(random_bytes(8));
        $size=0;
        $hash=null;
        $reason=null;
        $next=$stage;
        $status='pending';
        $data=[];
        $ranking=[];
        try {
            if ($stage==='extract' && $this->sql("SELECT 1 FROM jobs WHERE pdf=? AND digest IS NOT NULL AND (year!=? OR place!=?)",[$url,$year,$place])->fetchColumn()) {
                throw new RuntimeException('PDF already retrieved for another company or year. Check the source.');
            }
            if ($stage==='extract' && !pdfReader()) throw new RuntimeException('PDF linked. This host has no Poppler pdftotext, so the attendance table was not read.');
            ($this->transfer)($url,$file);
            $size=filesize($file);
            $hash=hash_file('sha256',$file);
            switch ($stage) {
                case 'ranking':
                    $ranking=PilotSource::ranking(file_get_contents($file),$year);
                    $data['digest']=$hash;
                    $status='found';
                    break;
                case 'search':
                    $data=PilotSource::report(file_get_contents($file),$job['symbol'],$year);
                    $next='resolve';
                    break;
                case 'resolve':
                    $data['pdf']=PilotSource::pdfLink(file_get_contents($file));
                    $next='extract';
                    break;
                case 'extract':
                    if ($this->sql("SELECT 1 FROM jobs WHERE digest=? AND (year!=? OR place!=?)",[$hash,$year,$place])->fetchColumn()) {
                        throw new RuntimeException('Same PDF appeared for another company or year. Check the source.');
                    }
                    $data['digest']=$hash;
                    $data+=PilotSource::extract($file,$year);
                    $status='found';
            }
        } catch (Throwable $error) {
            $status='gap';
            $reason=$error instanceof RuntimeException ? $error->getMessage() : 'Unexpected source format. Review required.';
            if (in_array($error->getCode(),[401,403,429],true)) {
                $this->sql("UPDATE run SET state='paused',pause_until=?",[time()+900]);
            }
        } finally {
            foreach ([$file,$file.'.txt'] as $path) if (is_file($path)) unlink($path);
        }
        $this->db->beginTransaction();
        try {
            foreach ($ranking as $i=>$stock) {
                $this->sql("INSERT INTO jobs(year,place,symbol,name,weight,stage) VALUES(?,?,?,?,?,'search')",
                    [$year,$i+1,$stock['symbol'],$stock['name'],$stock['weight']]);
            }
            $data+=['stage'=>$next,'status'=>$status,'reason'=>$reason,'checked'=>time()];
            $set=implode('=?,',array_keys($data)).'=?';
            $this->sql("UPDATE jobs SET $set WHERE year=? AND place=?",[...array_values($data),$year,$place]);
            $this->sql('INSERT INTO events VALUES(?,?,?,?,?,?,?,?,?)',[$year,$place,$stage,$status,$reason,time(),$url,$hash,$size]);
            $this->db->commit();
        } catch(Throwable $error) { $this->db->rollBack(); throw $error; }
    }
}
