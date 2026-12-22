<?php
declare(strict_types=1);

final class PilotSource {
    const DATES = [
        2010=>'20101231',2011=>'20111230',2012=>'20121231',2013=>'20131231',2014=>'20141231',2015=>'20151231',
        2016=>'20161230',2017=>'20171229',2018=>'20181231',2019=>'20191231',2020=>'20201231',2021=>'20211231',
        2022=>'20221230',2023=>'20231229',2024=>'20241231',2025=>'20251231'
    ];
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
        $unlisted=0.0;
        foreach ($lines as $line) {
            $cells = str_getcsv($line,',','"','');
            if (($cells[3] ?? '') !== 'Equity' || ($cells[10] ?? '')!=='ASX - All Markets') continue;
            $value = str_replace(',','',$cells[4]);
            $symbol = $cells[0];
            // Older IOZ files include a residual, unlisted holding with ticker "-".
            if ($symbol==='-' && is_numeric($value)) {
                $unlisted=max($unlisted,(float)$value);
                continue;
            }
            if (!is_numeric($value) || !is_numeric($cells[5]) || !preg_match('/^[A-Z0-9]{2,6}$/D',$symbol)
                || empty($cells[1]) || isset($stocks[$symbol])) throw new RuntimeException('Invalid or repeated holding');
            $stocks[$symbol] = ['symbol'=>$symbol,'name'=>$cells[1],'weight'=>(float)$cells[5],'value'=>(float)$value];
        }
        if (count($stocks)<150 || count($stocks)>250) throw new RuntimeException('Incomplete IOZ equity list');
        usort($stocks,fn($a,$b)=>$b['value']<=>$a['value'] ?: strcmp($a['symbol'],$b['symbol']));
        if ($unlisted >= $stocks[9]['value']) throw new RuntimeException('Unlisted holding affects top ten');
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

    // Never fetch an arbitrary URL submitted over MCP. Match both the issuer
    // and reporting year, keep redirects off, and leave other hosts for review.
    const ISSUERS = [
        'WBC'=>'www.westpac.com.au','CBA'=>'www.commbank.com.au','BHP'=>'www.bhp.com',
        'ANZ'=>'www.anz.com','NAB'=>'www.nab.com.au','WES'=>'www.wesfarmers.com.au',
        'CSL'=>'www.csl.com','WOW'=>'www.woolworthsgroup.com.au','MQG'=>'www.macquarie.com',
        'TLS'=>'www.telstra.com.au','RIO'=>'www.riotinto.com','WDS'=>'www.woodside.com',
        'FMG'=>'www.fortescue.com','WPL'=>'www.woodside.com','TCL'=>'www.transurban.com',
        'GMG'=>'www.goodman.com','ALL'=>'www.aristocrat.com','WTC'=>'www.wisetechglobal.com'
    ];

    // The issuer archive uses document IDs, including filenames with no year.
    // Bind each verified investor-relations PDF to the year on its cover.
    const CSL_ARCHIVE = [
        2018=>'https://investors.csl.com/pdf/9e0d8f1f-7f3f-4caf-822c-f73170694375/Platform/ListPage/Annual-Report-2018.pdf',
        2019=>'https://investors.csl.com/pdf/6ef0e9e3-90ff-49db-988f-1190046d6b3b/Platform/ListPage/Annual-Report-2019.pdf',
        2020=>'https://investors.csl.com/pdf/a1853ab6-4a74-4d62-b5f3-b173724dd900/Platform/ListPage/Annual-Report-to-shareholders.pdf',
        2021=>'https://investors.csl.com/pdf/1ae5bb7e-85a8-4b8a-b7c6-88af598de069/Platform/ListPage/CSL-Annual-Report.pdf',
        2022=>'https://investors.csl.com/pdf/2142800c-0594-433e-86cf-a34ae84fb6d8/Platform/ListPage/CSL-Annual-Report-2022.pdf',
    ];

    static function issuerPdf(string $url,string $symbol,int $year): bool {
        if ($symbol==='CSL' && isset(self::CSL_ARCHIVE[$year]) && $url===self::CSL_ARCHIVE[$year]) return true;
        $host=self::ISSUERS[$symbol]??'';
        if ($host==='' || !str_starts_with($url,'https://'.$host.'/')) return false;
        // Wesfarmers publishes the Appendix 4E with the report. Only this
        // literal suffix may contain parentheses. Keep the original URL for storage.
        $path=$symbol==='WES' ? str_replace('-(including-appendix-4e)','',$url) : $url;
        if (!preg_match('~^https://[a-z0-9.-]+/[a-zA-Z0-9_./%-]+\.pdf$~iD',$path)
            || str_contains($path,'..') || preg_match('/%(?!20)/',$path) || !str_contains($path,(string)$year)) return false;
        if (preg_match('/annual[-_. ]*(?:integrated[-_ ]*)?report/i',str_replace('%20',' ',$path))) return true;
        return match ($symbol) {
            'NAB'=>preg_match("~^$year-annual-financial-report(?:-pdf)?\.pdf$~iD",basename($path))===1,
            'TLS'=>preg_match("~^(?:[0-9]{4}-)?TEL-AR-$year-(?:Pages-FINAL|FINAL-Singles)\.pdf$~iD",basename($path))===1,
            default=>false
        };
    }

    static function fetchIssuer(string $url,string $symbol,int $year,string $file): void {
        if (!self::issuerPdf($url,$symbol,$year)) throw new RuntimeException('Unapproved report source');
        self::download($url,$file,true);
    }

    static function fetch(string $url,string $file): void {
        if (!preg_match(self::PDF,$url) && !str_starts_with($url,self::ASX) && !str_starts_with($url,self::FUND)) {
            throw new RuntimeException('Unapproved source');
        }
        self::download($url,$file,preg_match(self::PDF,$url)===1);
    }

    static function fetchStored(array $config,string $object,string $file): void {
        self::download(ReportStore::url($config,$object),$file,true);
    }

    private static function download(string $url,string $file,bool $pdf): void {
        $out = fopen($file,'xb');
        if (!$out) throw new RuntimeException('Cannot create private temporary file');
        $size = 0;
        $limit = $pdf ? 80000000 : 5000000;
        try {
            sleep(1);
            $curl = curl_init($url);
            curl_setopt_array($curl,[
                CURLOPT_USERAGENT=>'FinancialTies/1.0',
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
        if (!$data) {
            $process=proc_open([pdfReader(),'-layout','-f','1','-l','450',$path,$path.'.txt'],[], $pipes);
            clearstatcache(true,$path.'.txt');
            if ($process && proc_close($process)===0 && filesize($path.'.txt')<=16000000) {
                $data=self::attendance(explode("\f",file_get_contents($path.'.txt')));
            }
        }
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

    // Use the first labelled Board pair. Repeated Held Attended headings also
    // contain "Attended Held" across adjacent columns, so never search both ways.
    private static function meetingOrder(string $page): ?string {
        $headers=preg_replace('/(?<=\pL)-\h*\n\h*(?=\p{Ll})/u','',$page);
        $flat=preg_replace('/\s+/u',' ',str_replace("\x07",' ',$headers));
        if (preg_match('~Column A.{0,110}eligible to attend.{0,280}Column B.{0,90}meetings attended~i',$flat)
            || preg_match('~Column A: Scheduled indicates.{0,220}Column B: Attended~i',$flat)) return 'held';
        if (preg_match('~\b(A|B)\b[.): -]*(?:Indicates the )?(?:Number of )?(?:physical )?meetings (held|eligible|attended)\b~i',$flat,$first)
            && strtoupper($first[1])==='A' && preg_match('~\bB\b[.): -]*(?:Indicates the )?(?:Number of )?(?:physical )?meetings (held|eligible|attended)\b~i',$flat,$second)) {
            $a=strtolower($first[2])==='attended';
            $b=strtolower($second[1])==='attended';
            if ($a!==$b) return $a?'attended':'held';
        }
        if (preg_match('~meetings attended by the member/total number of meetings eligible~i',$flat)) return 'attended';
        if (preg_match('~\battended\s*/\s*held\b|meetings attended and held\b~i',$flat)) return 'attended';
        if (preg_match('~\beligible to attend\d? attended\d?\b~i',$flat)) return 'held';
        if (preg_match('~\b(Held|Attended)(?:[a-z0-9]| \(?\d\)?)? (Held|Attended)(?:[a-z0-9])?\b~',$flat,$pair)
            && $pair[1]!==$pair[2]) return strtolower($pair[1]);
        return null;
    }

    private static function meetingCounts(string $order,int $a,int $b): array {
        [$held,$attended]=$order==='held'?[$a,$b]:[$b,$a];
        return $held>0 && $attended<=$held ? compact('held','attended') : [];
    }

    // Match an explicit full name and board role. Committee changes and
    // month-only statements do not supply a precise service boundary.
    private static function serviceDates(string $page,string $name): array {
        $text=preg_replace('/\s+/u',' ',$page);
        $person=preg_quote($name,'~').'(?:, (?:AO|AC|GNZM)(?: [A-Z]{2,4})?)?';
        $date='(\d{1,2} [A-Z][a-z]+ \d{4})';
        $rules=[
            'appointed'=>'(?:was appointed (?:as )?(?:an? (?:Non-Executive |Executive |Managing )?Director|to the (?:[A-Z]+ )?Board|a member of the Board)|commenced as an? (?:Non-Executive |Executive )?Director|joined the Board)',
            'departed'=>'(?:retired|resigned|ceased)(?: as (?:an? )?(?:Non-Executive |Executive )?[Dd]irector(?: of the company)?| from the Board(?: and its Committees)?)?'
        ];
        $result=[];
        foreach ($rules as $field=>$action) {
            if (preg_match_all("~(?<![\\pL'-])$person $action (?:on|effective) $date(?=[., ]|$)~u",$text,$matches)
                && count(array_unique($matches[1]))===1) {
                $value=$matches[1][0];
                $d=DateTimeImmutable::createFromFormat('!j F Y',$value);
                if ($d && $d->format('j F Y')===$value) $result[$field]=$value;
            }
        }
        return $result;
    }

    // Table rows identify service during the reporting period. They do not prove
    // a start date, full-year overlap or membership at the end of the year.
    static function attendance(array $pages, ?array $numbers=null): ?array {
        $best=[];
        foreach ($pages as $n=>$page) {
            $page=str_replace(["\xc2\xa0","‑","–","’","\r"],[' ','-','-',"'",""],$page);
            if (!preg_match('/\bboard\b/i',$page) || !preg_match('/director/i',$page)
                || !preg_match('/attend|meetings of|meetings held|directors.{0,3} meetings/i',$page)) continue;
            // Wraps in surnames and post-nominal honours often precede a numeric row.
            $page=preg_replace('/,\s*(GNZM|AO)\s+(AC|PSM)(\d*)\s+(?=\d)/',', $1 $2$3 ',$page);
            $page=preg_replace('/\b(van|von|de|der)\h*\n(?=[A-Z][a-z]+\d? +\d)/','$1 ',$page);
            $page=preg_replace('~ \((?:joined|resigned|retired)\s+[A-Z][a-z]+ \d{4}\)(?=\h+\d)~','',$page);
            $lines=explode("\n",$page);
            $names=[];
            $facts=[];
            $former=false;
            $order=self::meetingOrder($page);
            $split=preg_match('~^\h*\(?Scheduled\)?(?:\(\d\))?\s+(?:(?:meetings(?:\(\d\))?|Board)\s+)?(?:\(?Un-?\s*scheduled|Ad hoc)\b~im',$page);
            $regularOnly=preg_match('/Regular Board/i',$page) && preg_match('/Special Board/i',$page);
            $numbered=preg_match('/^Director ((?:A B\h*){2,})$/m',$page,$header);
            $columns=$numbered ? 2*substr_count($header[1],'A B') : 0;
            foreach ($lines as $i=>$line) {
                $line=trim($line);
                if (count($names)>=5 && preg_match('/^Total(?: meetings| number of meetings|$)/i',$line)) break;
                if (preg_match('/^former directors?$/iD',$line)) $former=true;
                if (preg_match('~^(?:C )?\d{1,2}(?:/| +)\d{1,2}\b~',$line) && $i>0) $line=trim($lines[$i-1]).' '.$line;
                // A separated number after honours can be a footnote. Only remove
                // one where the same marker has a numbered note on this page.
                if (preg_match('/, (?:AO|AC) (\d) +\d+ +\d+\b/',$line,$marker)
                    && preg_match('/\b'.$marker[1].'\. [A-Z]/',$page)) {
                    $line=preg_replace('/(, (?:AO|AC)) \d +/','$1 ',$line,1);
                }
                // A numbered Notes column precedes all A/B pairs in some tables.
                // Drop it only when the row width proves there is one extra item.
                $ambiguous=false;
                if ($numbered && preg_match("~^([A-Z][\\pL.' -]+?) +((?:[0-9]+|n/a|-)(?: +(?:[0-9]+|n/a|-))+)\$~u",$line,$cells)) {
                    $values=preg_split('/ +/',$cells[2]);
                    if (count($values)===$columns+1 && preg_match('/^Notes(?: Board|$)/mi',$page)) {
                        array_shift($values);
                        $line=$cells[1].' '.implode(' ',$values);
                    } elseif (count($values)!==$columns) $ambiguous=true;
                } elseif ($numbered) $ambiguous=true;
                // Capture counts separately so a superscript cannot become a meeting count.
                if (!preg_match("~^([A-Z][\\pL.' -]{1,55}?)(?:, (?:AO|AC|GNZM)(?: [A-Z]{2,4})?)?(?: *\\(\\d{1,2}\\)|(?:\\d{1,2},)*\\d{1,2})?(?: [Cc])? +(\\d{1,2})(?:/| +)(\\d{1,2})(?= |$)(?: +(\\d{1,2})(?:/| +)(\\d{1,2})(?= |$))?~u",$line,$m)) continue;
                $name=trim($m[1]);
                if ($order && !preg_match('/^(?:AO|AC|GNZM|PSM)\b/',$name) && preg_match("~^[A-Z]{2,}(?: [A-Z'-]{2,})+$~D",$name) && preg_match('/\bA B A B\b/',$page)) {
                    $name=ucwords(strtolower($name)," '-");
                }
                $prior=trim($lines[$i-1] ?? '');
                if (preg_match('/^\d/',$lines[$i] ?? '')) $prior=trim($lines[$i-2] ?? '');
                if (str_ends_with($prior,'-') && !str_contains($name,' ')) {
                    $name=$prior.$name;
                    $prior=trim($lines[$i-2] ?? '');
                }
                if (preg_match('/^[A-Z][a-z]+$/',$prior) && preg_match('/^[A-Z][\pL\x27-]+(?: A[OMC])?$/u',$name)) $name=$prior.' '.$name;
                if (!str_contains($name,' ') || preg_match('/director|committee|board|meetings|other|total|financial|attendance|held|chair|report|benefits|remuneration|executive|company|number|year|group|limited|share|audit|risk|governance|capital|million|cost|fees|salary|review|section|management|entitled|independent|interest|balance|performance|note |\b(?:jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)$/i',$name)) continue;
                if (!preg_match('/^[A-Z][\pL.\x27-]*(?: (?:[A-Z][\pL.\x27-]*|van|de|von|der)){1,5}$/uD',$name)) continue;
                if (!preg_match('/[a-z]/',$name)) continue; // A line of honours alone is not a name.
                $names[$name]=true;
                $fact=['former'=>$former];
                // Do not guess whether a detached superscript is a count.
                if ($order && !$ambiguous) {
                    $first=self::meetingCounts($order,(int)$m[2],(int)$m[3]);
                    if ($regularOnly && $first) $fact['regular']=$first;
                    elseif (!$split) $fact+=$first;
                    elseif ($first) {
                        $fact['scheduled']=$first;
                        $other=isset($m[5]) ? self::meetingCounts($order,(int)$m[4],(int)$m[5]) : [];
                        if ($other) {
                            $fact['unscheduled']=$other;
                            foreach (['held','attended'] as $field) $fact[$field]=$first[$field]+$other[$field];
                        }
                    }
                }
                // A later committee-only table can repeat the whole board.
                $facts[$name]??=$fact;
            }
            if (count($names)>=5 && count($names)<=20 && count($names)>count($best)) {
                $best=self::stripFootnotes(array_keys($names));
                $details=[];
                foreach (array_keys($names) as $i=>$raw) {
                    $clean=$best[$i]??null;
                    if ($clean===null || count($names)!==count($best)) continue;
                    $detail=$facts[$raw]+self::serviceDates($page,$clean);
                    if ($clean!==$raw && preg_match('/^'.preg_quote(substr($raw,-1),'/').'\. (.+)$/m',$page,$foot)) {
                        if (preg_match('/^(Appointed|Retired|Resigned) as a Director(?: and [^.]*)? on (\d{1,2} [A-Z][a-z]+ \d{4})\./',$foot[1],$date)) {
                            $d=DateTimeImmutable::createFromFormat('!j F Y',$date[2]);
                            if ($d && $d->format('j F Y')===$date[2]) $detail[$date[1]==='Appointed'?'appointed':'departed']=$date[2];
                        }
                        if (preg_match('/^Chair(?:man)? of the Board(?: and|[.])/',$foot[1])) $detail['chair']=true;
                    }
                    if (isset($detail['departed'])) $detail['former']=true;
                    $details[$clean]=$detail;
                }
                $pageNo=$numbers[$n] ?? ($n+1);
            }
        }
        // A profile must start with a roster name. Some multi-column PDFs
        // extract a name AFTER its biography, so do not infer from proximity.
        if ($best) foreach ($pages as $n=>$page) {
            if (!preg_match('/^Skills and experience\h*$/mi',$page)) continue;
            $page=str_replace(["’","‑","\r"],["'","-",""],$page);
            foreach ($details as $name=>&$info) {
                $heading=preg_quote($name,'~');
                if (!preg_match('~^'.$heading.'\h*\n([^\n]{2,100})\n(?:[A-Z ]{2,25}\n)?Appointment\n[^\n]{0,60}\n?Director since ([^\n]{4,30})\nSkills and experience\n(.{10,600}?[.!?])(?=\s)~msiu',$page,$profile)) continue;
                if (!preg_match('/^(?:B(?:A|Sc|Com|Bus|Eng|Econ|E|Laws|Math|Acc|Fin)|M(?:A|BA|Sc|Com|Eng|Econ)|PhD|DPhil|LLB|LLM|FCA|CPA)\b/',$profile[1])) continue;
                $source=$numbers[$n]??($n+1);
                $info+=['qualifications'=>trim($profile[1]),'qualifications_page'=>$source];
                $bio=preg_replace('/\s+/u',' ',trim($profile[3]));
                if (str_starts_with($bio,$name.' ') && !str_contains($profile[3],"\n\n")) {
                    $info+=['bio'=>$bio,'bio_page'=>$source];
                }
                $date=trim($profile[2]);
                $d=DateTimeImmutable::createFromFormat('!j F Y',$date);
                if ($d && $d->format('j F Y')===$date) $info+=['appointed'=>$date,'appointed_page'=>$source];
            }
            unset($info);
        }
        // Only attach a profile when name, qualifications, service date and the
        // opening sentence of the experience section agree in a single column.
        if ($best) foreach ($pages as $n=>$page) {
            if (!str_contains($page,'Term of office: Director since')) continue;
            $page=str_replace(["’","‑","\r","\x08"],["'","-","",""],$page);
            foreach ($details as $name=>&$info) {
                $heading=preg_quote($name,'~');
                $surname=preg_quote(substr($name,strrpos($name,' ')+1),'~');
                $pattern='~^'.$heading.'(?:, (?:AO|AC))?\h*\n'
                    .'((?:B[A-Za-z]+|M[A-Za-z]+|PhD|LLB|LLM|FCA|CPA)\b[^\n]{0,100}(?:\n[^\n:]{1,65})?)\n+'
                    .'(?:(?:CEO and Managing Director|Chair: [^\n]+)\n)?'
                    .'Term of office: Director since ([A-Z][a-z]+ [12]\d{3})[.,][^\n]*(?:\nre-?election[^\n]*|\nelection[^\n]*)?\n'
                    .'Independent: (?:Yes|No)\n(?:Country of residence: [^\n]+\n)?'
                    .'Experience: ((?:Mr|Ms|Mrs|Dr) '.$surname.'\b[^.!?]{12,550}[.!?])(?=\s|$)~mu';
                if (!preg_match($pattern,$page,$m)) continue;
                $date=DateTimeImmutable::createFromFormat('!F Y',$m[2]);
                if (!$date || $date->format('F Y')!==$m[2]) continue;
                $source=$numbers[$n]??($n+1);
                $qualification=preg_replace('/\s+/u',' ',trim($m[1]));
                $qualification=preg_replace('/ CEO and Managing Director$/','',$qualification);
                $info+=['appointed'=>$m[2],'appointed_page'=>$source,
                    'qualifications'=>$qualification,'qualifications_page'=>$source,
                    'bio'=>preg_replace('/\s+/u',' ',$m[3]),'bio_page'=>$source];
            }
            unset($info);
        }
        // Only accept explicitly labelled fields immediately under a matched name.
        if ($best) foreach ($pages as $n=>$page) {
            if (!preg_match('/qualifications:|biography:/i',$page)) continue;
            $person=null;
            foreach (explode("\n",$page) as $line) {
                $line=trim($line);
                if ($person && preg_match('/^(Qualifications|Biography):\s+(.{3,600})$/iuD',$line,$m)) {
                    $field=strtolower($m[1])==='biography'?'bio':'qualifications';
                    if (!isset($details[$person][$field])) {
                        $details[$person][$field]=$m[2];
                        $details[$person][$field.'_page']=$numbers[$n]??($n+1);
                    }
                } else $person=isset($details[$line])?$line:null;
            }
        }
        return $best ? ['people'=>json_encode($best,JSON_THROW_ON_ERROR),'page'=>$pageNo,'facts'=>json_encode($details,JSON_THROW_ON_ERROR)] : null;
    }

}

final class RemoteRead {
    const API = '~^https://faas-[a-z0-9-]+\.doserverless\.co/api/v1/namespaces/fn-[0-9a-f-]{36}/actions/[A-Za-z0-9_-]{1,32}/[A-Za-z0-9_-]{1,32}$~D';

    static function configured(?string $home): bool {
        return is_string($home) && self::load($home)!==null;
    }

    static function load(string $home): ?array {
        $path=$home.'/reader.json';
        if (is_link($path) || !is_file($path)) return null;
        $data=json_decode((string)file_get_contents($path),true);
        if (!is_array($data)) return null;
        $api=trim((string)($data['api'] ?? ''));
        $token=self::token(trim((string)($data['token'] ?? '')));
        $secret=trim((string)($data['secret'] ?? ''));
        return self::valid($api,$token,$secret) ? ['api'=>$api,'token'=>$token,'secret'=>$secret] : null;
    }

    static function save(string $home,string $api,string $token,string $secret): void {
        $api=trim($api);
        $token=self::token(trim($token));
        $secret=trim($secret);
        if (!self::valid($api,$token,$secret)) throw new RuntimeException('The function address, token or secret is not in the expected form.');
        if (is_link($home.'/reader.json')) throw new RuntimeException('Refusing to write the reader settings through a link.');
        $json=json_encode(['api'=>$api,'token'=>$token,'secret'=>$secret],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        $tmp=$home.'/reader.json.tmp';
        if (file_put_contents($tmp,$json,LOCK_EX)!==strlen($json)) throw new RuntimeException('Could not store the reader settings.');
        chmod($tmp,0600);
        if (!rename($tmp,$home.'/reader.json')) throw new RuntimeException('Could not store the reader settings.');
    }

    static function exchange(array $config,?string $activation,string $url,?string $stored=null): array {
        if (!$stored && !preg_match(PilotSource::PDF,$url)) throw new RuntimeException('The reader needs a stored document.');
        if (is_string($activation) && $activation!=='') {
            if (!preg_match('/^[0-9a-f]{32}$/D',$activation)) throw new RuntimeException('The reader job id was not valid.');
            $endpoint=preg_replace('~/actions/[A-Za-z0-9_-]+/[A-Za-z0-9_-]+$~','/activations/'.$activation,$config['api']);
            return self::interpret(self::request($config['token'],$endpoint,null),true);
        }
        $payload=json_encode(['url'=>$url,'stored_url'=>$stored,'secret'=>$config['secret']],JSON_THROW_ON_ERROR);
        return self::interpret(self::request($config['token'],$config['api'].'?blocking=true&result=true',$payload),false);
    }

    private static function token(string $token): string {
        $token=preg_replace('/^Authorization:\s*/i','',$token);
        if (preg_match('/^(Basic|Bearer)\s+/i',$token)) return $token;
        $decoded=base64_decode($token,true);
        if (is_string($decoded) && preg_match('/^[0-9a-f-]{36}:[A-Za-z0-9._-]{16,200}$/iD',$decoded)) return 'Basic '.$token;
        // OpenWhisk also issues credentials as a namespace UUID and key.
        if (preg_match('/^[0-9a-f-]{36}:[A-Za-z0-9._-]{16,200}$/iD',$token)) return 'Basic '.base64_encode($token);
        return $token;
    }

    // The action validates its secret before checking the URL. An empty URL tests
    // both credentials without transferring a report or returning a private link.
    static function verifyAccess(string $home,string $replacement=''): void {
        $config=self::load($home);
        if (!$config) throw new RuntimeException('Configure the reader first.');
        $token=$replacement!=='' ? self::token(trim($replacement)) : $config['token'];
        if (!self::valid($config['api'],$token,$config['secret'])) throw new RuntimeException('Check the namespace credential format.');
        try {
            self::request($token,$config['api'].'?blocking=true&result=true',
                json_encode(['url'=>'','secret'=>$config['secret']],JSON_THROW_ON_ERROR));
            throw new RuntimeException('The function did not confirm the reader check.');
        } catch (RuntimeException $e) {
            if ($e->getMessage()!=='Unapproved source') throw $e;
        }
        if ($replacement!=='') self::save($home,$config['api'],$token,$config['secret']);
    }

    private static function valid(string $api,string $token,string $secret): bool {
        return preg_match(self::API,$api)===1
            && preg_match('/^[A-Za-z0-9+\/=._: -]{20,400}$/D',$token)===1
            && preg_match('/^[A-Za-z0-9]{16,80}$/D',$secret)===1;
    }

    private static function request(string $token,string $url,?string $payload): array {
        $headers=['Authorization: '.$token,'Accept: application/json'];
        if ($payload!==null) $headers[]='Content-Type: application/json';
        $curl=curl_init($url);
        curl_setopt_array($curl,[
            CURLOPT_HTTPHEADER=>$headers, CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS, CURLOPT_TIMEOUT=>45, CURLOPT_CONNECTTIMEOUT=>10,
            CURLOPT_FOLLOWLOCATION=>false, CURLOPT_RETURNTRANSFER=>true,
        ]);
        if ($payload!==null) curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$payload]);
        $raw=curl_exec($curl);
        $status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
        $decoded=is_string($raw) ? json_decode($raw,true) : null;
        if ($raw===false || $status===0) throw new RuntimeException('The reader could not be reached.');
        if ($status===401 || $status===403) throw new RuntimeException('The reader refused the token.',$status);
        if ($status===429) throw new RuntimeException('The reader asked to wait.',429);
        if (is_array($decoded) && isset($decoded['error']) && is_string($decoded['error'])) {
            throw new RuntimeException(self::safe($decoded['error']));
        }
        if ($status>=400) throw new RuntimeException('The reader returned HTTP '.$status.'.');
        if (!is_array($decoded)) throw new RuntimeException('The reader returned an unexpected answer.');
        return $decoded;
    }

    private static function interpret(array $body,bool $polled): array {
        if (isset($body['activationId']) && is_string($body['activationId'])) {
            if (!preg_match('/^[0-9a-f]{32}$/D',$body['activationId'])) throw new RuntimeException('The reader job id was not valid.');
            $status=$body['response']['status'] ?? '';
            if ($polled && $status==='success') return self::ready($body['response']['result'] ?? null);
            if ($polled && in_array($status,['application error','action developer error','whisk internal error'],true)) {
                $message=$body['response']['result']['error'] ?? 'The reader failed.';
                throw new RuntimeException(is_string($message) ? self::safe($message) : 'The reader failed.');
            }
            return ['state'=>'wait','id'=>$body['activationId']];
        }
        return self::ready($body);
    }

    public static function ready(mixed $body): array {
        if (!is_array($body)) throw new RuntimeException('The reader returned an unexpected answer.');
        if (isset($body['error'])) throw new RuntimeException(is_string($body['error']) ? self::safe($body['error']) : 'The reader failed.');
        $hash=$body['sha256'] ?? '';
        $bytes=$body['bytes'] ?? 0;
        $pages=$body['pages'] ?? null;
        if (!is_string($hash) || !preg_match('/^[0-9a-f]{64}$/D',$hash) || !is_int($bytes) || $bytes<1 || $bytes>80000000 || !is_array($pages)) {
            throw new RuntimeException('The reader returned an unexpected answer.');
        }
        $clean=[];
        $total=0;
        foreach ($pages as $page) {
            if (!is_array($page) || !is_int($page['n'] ?? null) || $page['n']<1 || $page['n']>450 || !is_string($page['text'] ?? null) || strlen($page['text'])>1000000) {
                throw new RuntimeException('The reader returned an unexpected answer.');
            }
            $total+=strlen($page['text']);
            if ($total>16000000) throw new RuntimeException('Could not read PDF text');
            $clean[]=['n'=>$page['n'],'text'=>$page['text']];
        }
        if (count($clean)>80) throw new RuntimeException('The reader returned too many pages.');
        return ['state'=>'ready','sha256'=>$hash,'bytes'=>$bytes,'pages'=>$clean,'truncated'=>!empty($body['truncated'])];
    }

    private static function safe(string $message): string {
        $message=trim((string)preg_replace('/\s+/',' ',$message));
        if ($message==='' || strlen($message)>180 || preg_match('/https?:|token|secret|authorization/i',$message)) return 'The reader failed.';
        return $message;
    }
}

final class ReportStore {
    const REGIONS = 'atl1|ams3|blr1|fra1|lon1|nyc3|sfo2|sfo3|sgp1|syd1|tor1';

    static function configured(?string $home): bool {
        return is_string($home) && self::load($home)!==null;
    }

    static function load(string $home): ?array {
        $path=$home.'/spaces.json';
        if (is_link($path) || !is_file($path)) return null;
        $data=json_decode((string)file_get_contents($path),true);
        if (!is_array($data)) return null;
        $bucket=trim((string)($data['bucket'] ?? ''));
        $region=trim((string)($data['region'] ?? ''));
        $key=trim((string)($data['key'] ?? ''));
        $secret=trim((string)($data['secret'] ?? ''));
        return self::valid($bucket,$region,$key,$secret) ? ['bucket'=>$bucket,'region'=>$region,'key'=>$key,'secret'=>$secret] : null;
    }

    static function status(string $home): ?array {
        $config=self::load($home);
        return $config ? ['bucket'=>$config['bucket'],'region'=>$config['region'],'key'=>$config['key']] : null;
    }

    static function save(string $home,string $bucket,string $region,string $key,string $secret): void {
        $bucket=trim($bucket);
        $region=trim($region);
        $key=trim($key);
        $secret=trim($secret);
        if (!self::valid($bucket,$region,$key,$secret)) throw new RuntimeException('The bucket, region, access key or secret is not in the expected form.');
        if (is_link($home.'/spaces.json')) throw new RuntimeException('Refusing to write the storage settings through a link.');
        $json=json_encode(['bucket'=>$bucket,'region'=>$region,'key'=>$key,'secret'=>$secret],JSON_THROW_ON_ERROR);
        $tmp=$home.'/spaces.json.tmp';
        if (file_put_contents($tmp,$json,LOCK_EX)!==strlen($json)) throw new RuntimeException('Could not store the storage settings.');
        chmod($tmp,0600);
        if (!rename($tmp,$home.'/spaces.json')) throw new RuntimeException('Could not store the storage settings.');
    }

    static function objectKey(int $year,string $symbol,string $hash): string {
        if ($year<1990 || $year>2100 || !preg_match('/^[A-Z0-9]{2,6}$/D',$symbol) || !preg_match('/^[a-f0-9]{64}$/D',$hash)) {
            throw new RuntimeException('The stored report name is not valid.');
        }
        return "asx/$year/$symbol/$hash.pdf";
    }

    static function allow(string $home): bool {
        $path=$home.'/download-times.json';
        if (is_link($path)) return false;
        $now=time();
        $times=[];
        if (is_file($path)) {
            $decoded=json_decode((string)file_get_contents($path),true);
            if (is_array($decoded)) foreach ($decoded as $time) if (is_int($time) && $time>$now-60) $times[]=$time;
        }
        if (count($times)>=6) return false;
        $times[]=$now;
        $json=json_encode($times,JSON_THROW_ON_ERROR);
        $tmp=$path.'.tmp';
        if (file_put_contents($tmp,$json,LOCK_EX)!==strlen($json)) return false;
        chmod($tmp,0600);
        return rename($tmp,$path);
    }

    static function url(array $config,string $object): string {
        self::knownObject($object);
        $host=$config['bucket'].'.'.$config['region'].'.digitaloceanspaces.com';
        $amz=gmdate('Ymd\THis\Z');
        $date=gmdate('Ymd');
        $scope=$date.'/'.$config['region'].'/s3/aws4_request';
        $query=self::query([
            'X-Amz-Algorithm'=>'AWS4-HMAC-SHA256',
            'X-Amz-Credential'=>$config['key'].'/'.$scope,
            'X-Amz-Date'=>$amz,
            'X-Amz-Expires'=>'60',
            'X-Amz-SignedHeaders'=>'host',
        ]);
        $canonical="GET\n/".self::encodePath($object)."\n$query\nhost:$host\n\nhost\nUNSIGNED-PAYLOAD";
        $signature=self::sign($config['secret'],$config['region'],$date,"AWS4-HMAC-SHA256\n$amz\n$scope\n".hash('sha256',$canonical));
        return "https://$host/".self::encodePath($object).'?'.$query.'&X-Amz-Signature='.$signature;
    }

    static function put(array $config,string $object,string $file,array $labels): void {
        self::knownObject($object);
        if (!is_file($file)) throw new RuntimeException('The report could not be stored.');
        $hash=hash_file('sha256',$file);
        $host=$config['bucket'].'.'.$config['region'].'.digitaloceanspaces.com';
        $amz=gmdate('Ymd\THis\Z');
        $date=gmdate('Ymd');
        $scope=$date.'/'.$config['region'].'/s3/aws4_request';
        $name=rawurlencode(trim((string)($labels['name'] ?? '')));
        if ($name==='') $name='report';
        $headers=[
            'content-disposition'=>'attachment; filename="'.$labels['symbol'].'-'.$labels['year'].'.pdf"',
            'content-type'=>'application/pdf',
            'host'=>$host,
            'x-amz-content-sha256'=>$hash,
            'x-amz-date'=>$amz,
            'x-amz-meta-name'=>$name,
            'x-amz-meta-sha256'=>$hash,
            'x-amz-meta-symbol'=>(string)$labels['symbol'],
            'x-amz-meta-year'=>(string)$labels['year'],
        ];
        ksort($headers);
        $canonicalHeaders='';
        foreach ($headers as $key=>$value) $canonicalHeaders.=$key.':'.trim($value)."\n";
        $signed=implode(';',array_keys($headers));
        $canonical="PUT\n/".self::encodePath($object)."\n\n$canonicalHeaders\n$signed\n$hash";
        $signature=self::sign($config['secret'],$config['region'],$date,"AWS4-HMAC-SHA256\n$amz\n$scope\n".hash('sha256',$canonical));
        $auth='AWS4-HMAC-SHA256 Credential='.$config['key']."/$scope, SignedHeaders=$signed, Signature=$signature";
        $handle=fopen($file,'rb');
        if (!$handle) throw new RuntimeException('The report could not be stored.');
        $curl=curl_init("https://$host/".self::encodePath($object));
        curl_setopt_array($curl,[
            CURLOPT_UPLOAD=>true, CURLOPT_INFILE=>$handle, CURLOPT_INFILESIZE=>filesize($file),
            CURLOPT_HTTPHEADER=>[
                'Authorization: '.$auth,
                'Content-Type: application/pdf',
                'Content-Disposition: '.$headers['content-disposition'],
                'x-amz-content-sha256: '.$hash,
                'x-amz-date: '.$amz,
                'x-amz-meta-name: '.$name,
                'x-amz-meta-sha256: '.$hash,
                'x-amz-meta-symbol: '.$labels['symbol'],
                'x-amz-meta-year: '.$labels['year'],
            ],
            CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS, CURLOPT_TIMEOUT=>60, CURLOPT_CONNECTTIMEOUT=>10,
            CURLOPT_FOLLOWLOCATION=>false, CURLOPT_RETURNTRANSFER=>true,
        ]);
        curl_exec($curl);
        $status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
        fclose($handle);
        if ($status!==200) throw new RuntimeException('The report could not be stored.');
    }

    private static function knownObject(string $object): void {
        if (!preg_match('~^asx/[0-9]{4}/[A-Z0-9]{2,6}/[a-f0-9]{64}\.pdf$~D',$object)) {
            throw new RuntimeException('Unknown stored report.');
        }
    }

    private static function valid(string $bucket,string $region,string $key,string $secret): bool {
        return preg_match('/^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$/D',$bucket)===1
            && preg_match('/^('.self::REGIONS.')$/D',$region)===1
            && preg_match('/^DO[A-Z0-9]{18}$/D',$key)===1
            && preg_match('~^[A-Za-z0-9+/]{40,80}$~D',$secret)===1;
    }

    private static function sign(string $secret,string $region,string $date,string $request): string {
        $dateKey=hash_hmac('sha256',$date,'AWS4'.$secret,true);
        $regionKey=hash_hmac('sha256',$region,$dateKey,true);
        $serviceKey=hash_hmac('sha256','s3',$regionKey,true);
        $signing=hash_hmac('sha256','aws4_request',$serviceKey,true);
        return hash_hmac('sha256',$request,$signing);
    }

    private static function query(array $pairs): string {
        ksort($pairs);
        $encoded=[];
        foreach ($pairs as $key=>$value) $encoded[]=rawurlencode($key).'='.rawurlencode((string)$value);
        return implode('&',$encoded);
    }

    private static function encodePath(string $object): string {
        return implode('/',array_map('rawurlencode',explode('/',$object)));
    }
}

final class PilotPace {
    static function outsideHours(DateTimeImmutable $at = new DateTimeImmutable()): ?string {
        $at=$at->setTimezone(new DateTimeZone('Australia/Sydney'));
        $hour=(int)$at->format('G');
        if ((int)$at->format('N')>5 || $hour<9 || $hour>=17) return 'Outside Sydney business hours (Mon–Fri 9 am–5 pm).';
        return null;
    }

    static function decision(DateTimeImmutable $at,int $next,int $requests,int $pdfs,bool $pdf,bool $overrideHours=false): ?string {
        if (!$overrideHours && ($why=self::outsideHours($at))) return $why;
        if ($requests>=80) return 'Daily request limit reached.';
        if ($pdf && $pdfs>=20) return 'Daily PDF limit reached.';
        if ($next>$at->getTimestamp()) return 'Waiting for the next minute.';
        return null;
    }
}

final class Pilot {
    // Only the signed-in Workspace tab can opt a single step or its preview out of the schedule.
    // This is never stored in SQLite or inherited by the scheduled worker.
    public bool $overrideHours = false;
    public string $paceNote = '';
    public PDO $db;
    public function __construct(private string $home, private $transfer = [PilotSource::class,'fetch'], private $remote = null, private $archive = null, private ?DateTimeImmutable $clock = null) {
        if (is_link($home.'/coverage.sqlite') || is_link($home.'/coverage.lock')) throw new RuntimeException('Unsafe crawler storage');
        $this->db = new PDO('sqlite:'.$home.'/coverage.sqlite',null,null,[
            PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC
        ]);
        $this->db->exec("PRAGMA journal_mode=WAL; PRAGMA busy_timeout=5000;
            CREATE TABLE IF NOT EXISTS run(id INTEGER PRIMARY KEY, state TEXT, pause_until INTEGER DEFAULT 0);
            INSERT OR IGNORE INTO run(id,state) VALUES(1,'idle');
            CREATE TABLE IF NOT EXISTS jobs(
                year INTEGER, place INTEGER, symbol TEXT, name TEXT, weight REAL, stage TEXT, status TEXT DEFAULT 'pending',
                title TEXT, listing TEXT, pdf TEXT, digest TEXT, page INTEGER, people TEXT, reason TEXT, checked INTEGER, remote TEXT,
                PRIMARY KEY(year,place), UNIQUE(year,symbol));
            CREATE TABLE IF NOT EXISTS events(
                year INTEGER,place INTEGER,stage TEXT,status TEXT,reason TEXT,at INTEGER,source TEXT,hash TEXT,bytes INTEGER);
            CREATE TABLE IF NOT EXISTS reader_health(id INTEGER PRIMARY KEY, blocked INTEGER, checked INTEGER);
            CREATE TABLE IF NOT EXISTS archive_reads(
                digest TEXT,version INTEGER,state TEXT,lease TEXT,expires INTEGER,PRIMARY KEY(digest,version));
            CREATE TABLE IF NOT EXISTS worker(id INTEGER PRIMARY KEY,last_cron INTEGER,message TEXT);
            INSERT OR IGNORE INTO worker(id) VALUES(1);
            CREATE TABLE IF NOT EXISTS pace(
                id INTEGER PRIMARY KEY, last_external INTEGER DEFAULT 0, next_external INTEGER DEFAULT 0, day TEXT DEFAULT '',
                external_count INTEGER DEFAULT 0, pdf_count INTEGER DEFAULT 0, day_pdfs INTEGER DEFAULT 0,
                night_pdfs INTEGER DEFAULT 0, night_requests INTEGER DEFAULT 0);
            INSERT OR IGNORE INTO pace(id) VALUES(1);
        ");
        $names=array_column($this->db->query('PRAGMA table_info(jobs)')->fetchAll(),'name');
        if (!in_array('remote',$names,true)) $this->db->exec('ALTER TABLE jobs ADD COLUMN remote TEXT');
        if (!in_array('object',$names,true)) $this->db->exec('ALTER TABLE jobs ADD COLUMN object TEXT');
        if (!in_array('archive_after',$names,true)) $this->db->exec('ALTER TABLE jobs ADD COLUMN archive_after INTEGER DEFAULT 0');
        foreach (['facts'=>'TEXT','agent_note'=>'INTEGER','attempts'=>'INTEGER DEFAULT 0'] as $column=>$type) {
            if (!in_array($column,$names,true)) $this->db->exec("ALTER TABLE jobs ADD COLUMN $column $type");
        }
        // Requeue just the historical rows rejected by the old all-or-nothing parser once.
        $this->sql("UPDATE jobs SET status='pending',reason=NULL,attempts=1 WHERE place=0 AND status='gap'
            AND reason='Invalid or repeated holding' AND attempts=0 AND year BETWEEN 2010 AND 2017");
        $pace=array_column($this->db->query('PRAGMA table_info(pace)')->fetchAll(),'name');
        foreach (['next_external'=>'INTEGER DEFAULT 0','day_pdfs'=>'INTEGER DEFAULT 0','night_pdfs'=>'INTEGER DEFAULT 0','night_requests'=>'INTEGER DEFAULT 0'] as $column=>$type) {
            if (!in_array($column,$pace,true)) $this->db->exec("ALTER TABLE pace ADD COLUMN $column $type");
        }
        foreach (PilotSource::DATES as $year=>$date) $this->sql("INSERT OR IGNORE INTO jobs(year,place,stage) VALUES(?,0,'ranking')",[$year]);
    }

    function sql(string $sql,array $args=[]): PDOStatement {
        $q=$this->db->prepare($sql);
        $q->execute($args);
        return $q;
    }
    function jobs(): array { return $this->sql('SELECT * FROM jobs ORDER BY year DESC,place')->fetchAll(); }
    function state(): string { return $this->sql('SELECT state FROM run')->fetchColumn(); }

    public function readerBlocked(): bool {
        return (bool)$this->sql('SELECT blocked FROM reader_health WHERE id=1')->fetchColumn();
    }

    public function readerHealth(bool $blocked): void {
        $this->sql('INSERT OR REPLACE INTO reader_health VALUES(1,?,?)',[(int)$blocked,time()]);
    }

    private function remoteCaller(): ?callable {
        if ($this->remote) return $this->remote;
        $config=RemoteRead::load($this->home);
        return $config ? static fn(?string $activation,string $url,?string $stored)=>RemoteRead::exchange($config,$activation,$url,$stored) : null;
    }

    function command(string $action): void {
        if ($action==='pause') {
            $this->sql("UPDATE run SET state='paused' WHERE state='running'");
            return;
        }
        if (!in_array($action,['start','retry','step'],true)) throw new RuntimeException('Unknown operation');
        $lock=fopen($this->home.'/coverage.lock','c');
        if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) { $this->paceNote='Another worker is active.'; return; }
        try {
            $run=$this->sql('SELECT * FROM run')->fetch();
            if ($action==='step' && $run['state']!=='running') return;
            // A stored report needs neither an issuer request nor an external transfer slot.
            if ($action==='step' && ($stored=$this->nextStored())) {
                $this->process($stored);
                $this->finishIfIdle();
                return;
            }
            if ($action!=='start' && $run['pause_until']>time()) { $this->paceNote='Source cooldown.'; return; }
            if ($action==='retry') $this->sql("UPDATE jobs SET status='pending' WHERE status='gap'");
            if ($action!=='step') {
                $this->sql("UPDATE run SET state='running'");
                return;
            }
            $this->sql("UPDATE jobs SET status='pending' WHERE status='running'");
            if ($this->canStore()) {
                $this->sql("UPDATE jobs SET stage='archive' WHERE status='pending' AND stage='extract' AND object IS NULL AND pdf IS NOT NULL");
                $held=$this->pendingArchive();
                if ($held) {
                    $why=$this->blocked(true);
                    if ($why===null) {
                        $this->storeFinished($held);
                        $this->markPace(true);
                        return;
                    }
                    if ($why!=='Daily PDF limit reached.') { $this->paceNote=$why; return; }
                }
            }
            $job=$this->nextJob();
            if ($job) {
                $pdf=in_array($job['stage'],['archive','extract'],true);
                $why=$this->blocked($pdf);
                if ($why==='Daily PDF limit reached.') {
                    $alternate=$this->nextJob(true);
                    if ($alternate) { $job=$alternate; $pdf=false; $why=$this->blocked(false); }
                }
                if ($why!==null) { $this->paceNote=$why; return; }
                $this->markPace($pdf);
                $this->process($job);
            }
            $this->finishIfIdle();
        } finally { fclose($lock); }
    }

    private function finishIfIdle(): void {
        if (!$this->sql("SELECT 1 FROM jobs WHERE status IN ('pending','running') LIMIT 1")->fetchColumn()) {
            $this->sql("UPDATE run SET state='finished' WHERE state='running'");
        }
    }

    private function pendingArchive(): ?array {
        return $this->sql("SELECT * FROM jobs WHERE object IS NULL AND pdf IS NOT NULL AND status IN ('found','gap') AND stage='extract' AND IFNULL(archive_after,0)<=? ORDER BY year DESC,place LIMIT 1",[time()])->fetch() ?: null;
    }

    // Preview the same priority and quota decisions as command('step') without taking a job.
    public function workPlan(): array {
        $pace=$this->paceRow();
        $run=$this->sql('SELECT * FROM run')->fetch();
        $job=$this->nextStored();
        $hold=null;
        $delay=0;
        if (!$job) {
            $held=$this->canStore() ? $this->pendingArchive() : null;
            if ($held && $this->blocked(true)!=='Daily PDF limit reached.') {
                $job=$held;
                $job['stage']='archive';
            } else {
                $job=$this->nextJob();
            }
            $pdf=in_array($job['stage']??'',['archive','extract'],true);
            if ($pdf && $this->blocked(true)==='Daily PDF limit reached.' && ($alternate=$this->nextJob(true))) {
                $job=$alternate;
                $pdf=false;
            }
            if ($run['pause_until']>time()) {
                $hold='Source cooldown.';
                $delay=max(1,$run['pause_until']-time());
            } elseif ($job && ($hold=$this->blocked($pdf))) {
                $delay=$hold==='Waiting for the next minute.' ? max(1,$pace['next_external']-time()) : 0;
            }
        }
        return compact('run','pace','job','hold','delay');
    }

    public function nextStored(): ?array {
        return $this->sql("SELECT * FROM jobs WHERE place>0 AND stage='extract' AND object<>'' AND pdf<>''
            AND status IN ('pending','running')
            ORDER BY remote IS NOT NULL DESC,year DESC,place LIMIT 1")->fetch() ?: null;
    }

    public function nextJob(bool $discoveryOnly=false): ?array {
        if (!$discoveryOnly && ($stored=$this->nextStored())) return $stored;
        $filter=$discoveryOnly ? " AND stage NOT IN ('archive','extract')" : '';
        return $this->sql("SELECT * FROM jobs WHERE status IN ('pending','running') $filter
            ORDER BY CASE WHEN remote IS NOT NULL THEN 0 WHEN stage IN ('archive','extract') THEN 1
                WHEN stage='resolve' THEN 2 ELSE 3 END,year DESC,place LIMIT 1")->fetch() ?: null;
    }

    private const READY_PDF = "place>0 AND pdf<>'' AND stage IN ('archive','extract')
        AND status IN ('pending','running') AND (object<>'' OR COALESCE(archive_after,0)<=?)";

    public function readyPdfs(): int {
        return (int)$this->sql('SELECT COUNT(*) FROM jobs WHERE '.self::READY_PDF,[time()])->fetchColumn();
    }

    // Explicit operator action only. Pick the next eligible step under the same lock as cron.
    public function processNextPdf(): array {
        return $this->documentStep(null,null);
    }

    public function finishDocument(int $year,int $place): void {
        $this->documentStep($year,$place);
    }

    private function documentStep(?int $year,?int $place): array {
        $lock=fopen($this->home.'/coverage.lock','c');
        if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) throw new RuntimeException('Worker busy.');
        try {
            if ($year===null) {
                $job=$this->sql('SELECT * FROM jobs WHERE '.self::READY_PDF."
                    ORDER BY COALESCE(object,'')<>'' DESC, remote IS NOT NULL DESC, year DESC,place LIMIT 1",[time()])->fetch();
                if (!$job) return ['message'=>'No new PDFs waiting.','remaining'=>0,'continue'=>false];
            } else {
                $job=$this->sql("SELECT * FROM jobs WHERE year=? AND place=? AND place>0 AND pdf IS NOT NULL
                    AND stage IN ('archive','extract') AND status!='found'",[$year,$place])->fetch();
            }
            if (!$job) throw new RuntimeException('No document ready for storage.');
            if (!$this->canStore()) throw new RuntimeException('Configure private PDF storage under Host first.');
            $job['stage']=$job['object']?'extract':'archive';
            if ($job['stage']==='archive') {
                if ($this->sql('SELECT pause_until FROM run')->fetchColumn()>time()) throw new RuntimeException('Source cooldown.');
                if ($why=$this->blocked(true)) throw new RuntimeException($why);
                $this->markPace(true);
            }
            $this->process($job);
            $result=$this->sql('SELECT status,reason,stage FROM jobs WHERE year=? AND place=?',[$job['year'],$job['place']])->fetch();
            $failed=$result['status']==='gap' || $result['stage']==='search';
            $message=match(true) {
                $failed=>'Flagged for review. '.$result['reason'],
                $result['status']==='found'=>'Attendance table read.',
                $result['status']==='running'=>'Reader working.',
                default=>'PDF stored. Extraction pending.'
            };
            $remaining=$this->readyPdfs();
            $stored=$this->nextStored();
            $hold=null;
            $delay=0;
            if ($stored) {
                // Poll a pending remote activation gently. New reads can start immediately.
                if ($stored['remote']) $delay=3;
            } elseif ($remaining && !$failed) {
                $hold=$this->sql('SELECT pause_until FROM run')->fetchColumn()>time()
                    ? 'Source cooldown.' : $this->blocked(true);
                if ($hold==='Waiting for the next minute.') {
                    $hold=null;
                    $delay=max(0,(int)$this->paceRow()['next_external']-time());
                }
                if ($hold) $hold='External downloads paused. '.$hold;
            }
            return ['message'=>$job['symbol'].' '.$job['year'].' · '.$message,'remaining'=>$remaining,
                'delay'=>$delay,'hold'=>$hold,'continue'=>$remaining>0 && !$failed && !$hold];
        } finally { fclose($lock); }
    }

    // A PIN-authenticated operator may run the same reader on another trusted machine.
    // Only called after AgentGate has checked the active token and upload grant.
    public function uploadPdf(string $key,array $args): array {
        $symbol=$args['symbol']??null;
        $year=$args['year']??null;
        $digest=$args['sha256']??null;
        $total=$args['bytes']??null;
        $offset=$args['offset']??null;
        $chunk=$args['data']??null;
        $url=$args['pdf']??null;
        if (!is_string($symbol) || !is_int($year) || !is_string($url) || !PilotSource::issuerPdf($url,$symbol,$year)
            || !is_string($digest) || !preg_match('/^[a-f0-9]{64}$/D',$digest)
            || !is_int($total) || $total<10 || $total>80000000 || !is_int($offset) || $offset<0
            || !is_string($chunk) || strlen($chunk)>6000000 || ($raw=base64_decode($chunk,true))===false
            || $raw==='' || $offset>$total-strlen($raw) || (!$offset && !str_starts_with($raw,'%PDF-'))) {
            throw new RuntimeException('Invalid issuer PDF, digest, offset or chunk.');
        }
        $lock=fopen($this->home.'/coverage.lock','c');
        if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) throw new RuntimeException('Worker busy.');
        try {
            $job=$this->sql("SELECT j.* FROM jobs j JOIN agent_intake i ON j.agent_note=i.id
                WHERE j.symbol=? AND j.year=? AND j.place>0 AND j.pdf=? AND i.key_id=? AND i.status!='discarded'",
                [$symbol,$year,$url,$key])->fetch();
            if (!$job) throw new RuntimeException('Submit the matching issuer link with this agent first.');
            $receipt=['stored'=>true,'symbol'=>$symbol,'year'=>$year,'sha256'=>$digest,'bytes'=>$total];
            if ($job['object'] && $job['digest']===$digest) return $receipt;
            if ($job['object'] || $job['stage']!=='archive' || $job['status']!=='pending' || $job['digest']) {
                throw new RuntimeException('Report is no longer awaiting upload.');
            }
            if (!$this->canStore()) throw new RuntimeException('Private storage unavailable.');
            // Remove abandoned chunks even if the scheduled worker finished the job.
            if (!$offset) foreach (glob($this->home.'/upload-*.part') ?: [] as $part) {
                if (!is_link($part) && filemtime($part)<time()-86400) unlink($part);
            }
            $file=$this->home.'/upload-'.(int)$job['agent_note'].'.part';
            if (is_link($file)) throw new RuntimeException('Unsafe staging file.');
            if ($offset && (!is_file($file) || filesize($file)!==$offset)) throw new RuntimeException('Unexpected offset. Restart at zero.');
            if (file_put_contents($file,$raw,$offset?FILE_APPEND:0)!==strlen($raw)) throw new RuntimeException('Staging failed.');
            chmod($file,0600);
            $next=$offset+strlen($raw);
            if ($next<$total) return ['stored'=>false,'offset'=>$next];
            clearstatcache(true,$file);
            try {
                if (filesize($file)!==$total || !hash_equals($digest,hash_file('sha256',$file))
                    || $this->sql('SELECT 1 FROM jobs WHERE digest=?',[$digest])->fetchColumn()) {
                    throw new RuntimeException('Duplicate or mismatched report checksum.');
                }
                $object=$this->storeFile($file,$digest,$job);
                $this->db->beginTransaction();
                $updated=$this->sql("UPDATE jobs SET stage='extract',status='pending',reason=NULL,object=?,digest=?,archive_after=0,checked=?
                    WHERE year=? AND place=? AND agent_note=? AND object IS NULL AND stage='archive'",
                    [$object,$digest,time(),$year,$job['place'],$job['agent_note']]);
                if ($updated->rowCount()!==1) throw new RuntimeException('Report changed during upload.');
                $this->sql("INSERT INTO events VALUES(?,?,'archive','pending','Agent MCP upload',?,?,?,?)",
                    [$year,$job['place'],time(),$url,$digest,$total]);
                $this->sql("UPDATE run SET state='running' WHERE state='finished'");
                $this->db->commit();
                return $receipt;
            } finally {
                if ($this->db->inTransaction()) $this->db->rollBack();
                unlink($file);
            }
        } finally { fclose($lock); }
    }

    public function acceptReading(int $year,int $place,array $result,bool $enrich=false,bool $browser=false): bool {
        $answer=RemoteRead::ready($result);
        $lock=fopen($this->home.'/coverage.lock','c');
        if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) throw new RuntimeException('Worker busy.');
        try {
            $statuses=$enrich?"'found'":"'gap','pending'";
            $job=$this->sql("SELECT * FROM jobs WHERE year=? AND place=? AND place>0 AND stage='extract'
                AND status IN ($statuses) AND object IS NOT NULL AND remote IS NULL",[$year,$place])->fetch();
            if (!$job || !hash_equals($job['digest'],$answer['sha256']) ||
                $job['object']!==ReportStore::objectKey($year,$job['symbol'],$answer['sha256'])) {
                throw new RuntimeException('No matching stored report awaiting extraction.');
            }
            $found=PilotSource::attendance(array_column($answer['pages'],'text'),array_column($answer['pages'],'n'));
            if (!$found) throw new RuntimeException('No reliable attendance table.');
            $this->db->beginTransaction();
            if ($enrich) {
                if ((int)$job['page']!==$found['page']) throw new RuntimeException('Attendance page changed. Review required.');
                $people=json_decode($job['people'],true,512,JSON_THROW_ON_ERROR);
                $facts=json_decode($job['facts']??'{}',true,512,JSON_THROW_ON_ERROR);
                $before=[$people,$facts];
                foreach (json_decode($found['facts'],true,512,JSON_THROW_ON_ERROR) as $name=>$fresh) {
                    if (!in_array($name,$people,true)) {
                        if ($browser || in_array(strtolower($name),array_map('strtolower',$people),true)) continue;
                        $people[]=$name;
                    }
                    $old=$facts[$name]??[];
                    // A split table and its totals must describe the same meetings.
                    foreach (['held','attended','scheduled','unscheduled'] as $key) {
                        if (isset($old[$key]) && ($fresh[$key]??null)!==$old[$key]) {
                            unset($fresh['held'],$fresh['attended'],$fresh['scheduled'],$fresh['unscheduled']);
                            break;
                        }
                    }
                    foreach (['appointed','bio','qualifications'] as $key) {
                        if (isset($old[$key]) && $old[$key]!==($fresh[$key]??null)) unset($fresh[$key.'_page']);
                    }
                    $facts[$name]=$old+$fresh;
                }
                if (count($people)>20) throw new RuntimeException('Combined roster requires review.');
                if ($before===[$people,$facts]) return false;
                $this->sql('CREATE TABLE IF NOT EXISTS reading_history (
                    revision INTEGER PRIMARY KEY, digest TEXT, people TEXT, facts TEXT, page INTEGER, changed INTEGER)');
                $this->sql('INSERT INTO reading_history(digest,people,facts,page,changed) VALUES(?,?,?,?,?)',
                    [$job['digest'],$job['people'],$job['facts'],$job['page'],time()]);
                $found['people']=json_encode($people,JSON_THROW_ON_ERROR);
                $found['facts']=json_encode($facts,JSON_THROW_ON_ERROR);
            }
            $this->sql("UPDATE jobs SET status='found',reason=NULL,checked=?,people=?,page=?,facts=? WHERE year=? AND place=?",
                [time(),$found['people'],$found['page'],$found['facts'],$year,$place]);
            $this->sql("INSERT INTO events VALUES(?,?,'extract','found',?,?,?,?,?)",
                [$year,$place,($browser?'Workspace PDF':'Operator Poppler').($enrich?' enrichment':' reader'),time(),$job['pdf'],$job['digest'],$answer['bytes']]);
            $this->db->commit();
            return true;
        } finally {
            if ($this->db->inTransaction()) $this->db->rollBack();
            fclose($lock);
        }
    }

    private function process(array $job): void {
        $year=$job['year'];
        $place=$job['place'];
        $stage=$job['stage'];
        $url=match($stage) {
            'ranking'=>PilotSource::FUND.PilotSource::DATES[$year],
            'search'=>PilotSource::search($job['symbol'],$year),
            'resolve'=>$job['listing'],
            'archive'=>$job['pdf'],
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
            if ($this->limitsLive() && in_array($stage,['archive','extract'],true) && !$this->canStore()) {
                throw new RuntimeException('Configure private PDF storage before processing.');
            }
            if ($stage==='extract' && $job['object'] && $this->limitsLive()
                && $job['object']!==ReportStore::objectKey((int)$year,$job['symbol'],(string)$job['digest'])) {
                throw new RuntimeException('Stored report identity or checksum mismatch.');
            }
            $reader=$this->remoteCaller();
            // An explicitly injected reader takes precedence, including on development hosts with Poppler.
            if ($stage==='extract' && ($this->remote!==null || !pdfReader())) {
                if (!$reader) throw new RuntimeException('PDF linked. This host has no Poppler pdftotext, so the attendance table was not read.');
                $pending=is_string($job['remote'] ?? null) && preg_match('/^[0-9a-f]{32}$/D',$job['remote']) ? $job['remote'] : null;
                $savedUrl=null;
                if ($job['object'] && ReportStore::configured($this->home)) {
                    $savedUrl=ReportStore::url(ReportStore::load($this->home),$job['object']);
                }
                // Never let a legacy reader fall back to fetching an issuer URL for a stored job.
                if (!$this->remote && $this->readerBlocked()) throw new RuntimeException('Remote reader paused. Waiting for the browser reader.');
                try {
                    $answer=$reader($pending,$job['object']?'':$url,$savedUrl);
                } catch (RuntimeException $e) {
                    if (!$this->remote && $e->getMessage()==='The reader refused the token.') $this->readerHealth(true);
                    throw $e;
                }
                if (($answer['state'] ?? '')==='wait') {
                    if (!preg_match('/^[0-9a-f]{32}$/D',$answer['id'] ?? '')) throw new RuntimeException('The reader job id was not valid.');
                    $status='running';
                    $reason='Reading the attendance pages.';
                    $data['remote']=$answer['id'];
                } else {
                    $hash=$answer['sha256'];
                    $size=$answer['bytes'];
                    if ($job['digest'] && !hash_equals($job['digest'],$hash)) throw new RuntimeException('Reader checksum differs from stored PDF. Review required.');
                    if ($this->sql("SELECT 1 FROM jobs WHERE digest=? AND (year!=? OR place!=?)",[$hash,$year,$place])->fetchColumn()) {
                        throw new RuntimeException('Same PDF appeared for another company or year. Check the source.');
                    }
                    $texts=$numbers=[];
                    foreach ($answer['pages'] as $page) { $texts[]=$page['text']; $numbers[]=$page['n']; }
                    $found=PilotSource::attendance($texts,$numbers);
                    if (!$found) throw new RuntimeException(!empty($answer['truncated']) ? 'Attendance text did not fit in one reply. Nothing was guessed.' : 'No reliable director attendance table found');
                    $data['digest']=$hash;
                    $data['remote']=null;
                    $data+=$found;
                    $status='found';
                }
            } else {
            if ($stage==='extract' && $job['object'] && $this->limitsLive()) {
                PilotSource::fetchStored(ReportStore::load($this->home),$job['object'],$file);
            } elseif ($stage==='archive' && $this->limitsLive() && !preg_match(PilotSource::PDF,$url)) {
                PilotSource::fetchIssuer($url,$job['symbol'],(int)$job['year'],$file);
            } else {
                ($this->transfer)($url,$file);
            }
            $size=filesize($file);
            $hash=hash_file('sha256',$file);
            if ($stage==='extract' && $job['digest'] && !hash_equals($job['digest'],$hash)) throw new RuntimeException('Stored report checksum mismatch.');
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
                    if ($job['agent_note']) {
                        $candidate=$this->sql('SELECT pdf FROM agent_intake WHERE id=?',[$job['agent_note']])->fetchColumn();
                        if ($data['pdf']!==explode('#',(string)$candidate)[0]) $data['agent_note']=null;
                    }
                    $next='archive';
                    break;
                case 'archive':
                    if (file_get_contents($file,false,null,0,5)!=='%PDF-') throw new RuntimeException('Document is not a PDF');
                    $data['digest']=$hash;
                    if ($this->sql("SELECT 1 FROM jobs WHERE digest=? AND (year!=? OR place!=?)",[$hash,$year,$place])->fetchColumn()) {
                        throw new RuntimeException('Duplicate document for a different company or year. Review required.');
                    }
                    $data['object']=$this->storeFile($file,$hash,$job);
                    $data['archive_after']=0;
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
            }
        } catch (Throwable $error) {
            $status='gap';
            $reason=$error instanceof RuntimeException ? $error->getMessage() : 'Unexpected source format. Review required.';
            $data['remote']=null;
            // A reader credential failure does not restrict independent source discovery.
            if ($reason!=='The reader refused the token.' && in_array($error->getCode(),[401,403,429],true)) {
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
            if ($stage==='archive' && $status==='gap' && $job['agent_note'] && !$job['listing']) {
                // A failed issuer lead must not shut down independent discovery.
                $next='search';
                $status='pending';
                $data+=['pdf'=>null,'agent_note'=>null];
            }
            $data+=['stage'=>$next,'status'=>$status,'reason'=>$reason,'checked'=>time()];
            $set=implode('=?,',array_keys($data)).'=?';
            $this->sql("UPDATE jobs SET $set WHERE year=? AND place=?",[...array_values($data),$year,$place]);
            $this->sql('INSERT INTO events VALUES(?,?,?,?,?,?,?,?,?)',[$year,$place,$stage,$reason && $next==='search'?'gap':$status,$reason,time(),$url,$hash,$size]);
            $this->db->commit();
        } catch(Throwable $error) { $this->db->rollBack(); throw $error; }
    }

    private function limitsLive(): bool {
        return $this->transfer===[PilotSource::class,'fetch'];
    }

    private function paceRow(): array {
        $row=$this->sql('SELECT * FROM pace WHERE id=1')->fetch() ?: ['next_external'=>0,'day'=>'','external_count'=>0,'pdf_count'=>0,'day_pdfs'=>0,'night_pdfs'=>0,'night_requests'=>0];
        $day=(new DateTimeImmutable('now', new DateTimeZone('Australia/Sydney')))->format('Y-m-d');
        if (($row['day'] ?? '')!==$day) {
            $row['day']=$day;
            $row['external_count']=0;
            $row['pdf_count']=0;
            $row['day_pdfs']=0;
            $row['night_pdfs']=0;
            $row['night_requests']=0;
        }
        return $row;
    }

    public function blocked(bool $pdf): ?string {
        if (!$this->limitsLive()) return null;
        $r=$this->paceRow();
        return PilotPace::decision($this->clock ?? new DateTimeImmutable(),(int)$r['next_external'],(int)$r['external_count'],(int)$r['pdf_count'],$pdf,$this->overrideHours);
    }

    private function markPace(bool $pdf): void {
        if (!$this->limitsLive()) return;
        $r=$this->paceRow();
        $this->sql('UPDATE pace SET last_external=?,next_external=?,day=?,external_count=?,pdf_count=? WHERE id=1',
            [time(),time()+60,$r['day'],(int)$r['external_count']+1,(int)$r['pdf_count']+(int)$pdf]);
    }

    public function scheduled(): void {
        $this->sql("UPDATE worker SET last_cron=?,message='Started' WHERE id=1",[time()]);
        try {
            $this->command('step');
            $this->sql('UPDATE worker SET message=? WHERE id=1',[$this->paceNote ?: $this->state()]);
        } catch (Throwable $e) {
            $this->sql("UPDATE worker SET message='Worker failed. Check PHP cron log.' WHERE id=1");
            throw $e;
        }
    }

    private function canStore(): bool {
        return $this->archive!==null || ReportStore::configured($this->home);
    }

    private function storeFile(string $file,string $hash,array $job): string {
        $tail=file_get_contents($file,false,null,max(0,filesize($file)-2048));
        if (!str_contains($tail,'%%EOF')) throw new RuntimeException('Incomplete PDF. End marker missing.');
        $existing=$this->sql("SELECT object FROM jobs WHERE digest=? AND object IS NOT NULL AND object!='' LIMIT 1",[$hash])->fetchColumn();
        if (is_string($existing) && $existing!=='') return $existing;
        $config=ReportStore::load($this->home) ?? [];
        if (!$config && $this->archive===null) throw new RuntimeException('Report storage is not configured.');
        $object=ReportStore::objectKey((int)$job['year'],(string)$job['symbol'],$hash);
        $labels=['symbol'=>$job['symbol'],'year'=>(string)$job['year'],'name'=>(string)($job['name'] ?? ''),'sha256'=>$hash];
        if ($this->archive) ($this->archive)($config,$object,$file,$labels);
        else ReportStore::put($config,$object,$file,$labels);
        return $object;
    }

    private function storeFinished(array $job): void {
        $year=$job['year'];
        $place=$job['place'];
        $file=$this->home.'/pilot-'.bin2hex(random_bytes(8));
        $hash=null;
        $size=0;
        $reason=null;
        $status='gap';
        $object=null;
        try {
            ($this->transfer)($job['pdf'],$file);
            if (file_get_contents($file,false,null,0,5)!=='%PDF-') throw new RuntimeException('Document is not a PDF');
            $hash=hash_file('sha256',$file);
            $size=filesize($file);
            if (is_string($job['digest'] ?? null) && $job['digest']!=='' && !hash_equals($job['digest'],$hash)) {
                throw new RuntimeException('Stored file did not match the report already read.');
            }
            $object=$this->storeFile($file,$hash,$job);
            $status='found';
        } catch (Throwable $error) {
            $reason=$error instanceof RuntimeException ? $error->getMessage() : 'The report could not be stored.';
            if (in_array($error->getCode(),[401,403,429],true)) $this->sql("UPDATE run SET state='paused',pause_until=?",[time()+900]);
        } finally {
            if (is_file($file)) unlink($file);
        }
        $this->db->beginTransaction();
        try {
            if ($object) $this->sql('UPDATE jobs SET object=?, digest=COALESCE(digest, ?), archive_after=0, checked=? WHERE year=? AND place=?',[$object,$hash,time(),$year,$place]);
            else $this->sql('UPDATE jobs SET archive_after=?, checked=? WHERE year=? AND place=?',[time()+900,time(),$year,$place]);
            $this->sql('INSERT INTO events VALUES(?,?,?,?,?,?,?,?,?)',[$year,$place,'archive',$status,$reason,time(),$job['pdf'],$hash,$size]);
            $this->db->commit();
        } catch (Throwable $error) { $this->db->rollBack(); throw $error; }
    }
}
