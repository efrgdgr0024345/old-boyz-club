<?php
declare(strict_types=1);

function pdfReader(): ?string {
    if (!function_exists('is_executable') || !function_exists('proc_open') || !function_exists('proc_close')) return null;
    foreach (['/usr/bin/pdftotext','/usr/local/bin/pdftotext'] as $binary) {
        if (@is_executable($binary)) return $binary;
    }
    return null;
}

function savedReport(string $home,string $code): ?array {
    $path = $home.'/report-'.$code.'.json';
    if (!is_file($path)) return null;
    $data = ObcInstaller::readJson($path);
    if (($data['hash'] ?? '')!==REPORTS[$code][4] || ($data['version'] ?? '')!==REPORT_VERSION ||
        !is_array($data['rows'] ?? null) || count($data['rows'])!==REPORTS[$code][3] ||
        ($data['digest'] ?? '')!==hash('sha256',json_encode($data['rows'],JSON_THROW_ON_ERROR))) return null;
    return $data;
}

function downloadReport(string $code,string $file,callable $progress): void {
    $out = fopen($file,'xb');
    if (!$out) throw new RuntimeException('Cannot create temporary file');
    try {
        $curl = curl_init(MIRROR.$code.'_2024.pdf');
        $size = $reported = 0;
        curl_setopt_array($curl,[
            CURLOPT_USERAGENT=>'FinancialTies/1.0', CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT=>10, CURLOPT_TIMEOUT=>90, CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_WRITEFUNCTION=>static function ($curl,$chunk) use ($out,&$size,&$reported,$progress) {
                $size += strlen($chunk);
                if ($size>80000000) return 0;
                if ($size-$reported>=2000000) {
                    $reported=$size;
                    $progress(1,'Download',floor($size/1000000).' MB received');
                }
                return fwrite($out,$chunk);
            }
        ]);
        $ok = curl_exec($curl);
        $status = curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
        if (!$ok || $status!==200) throw new RuntimeException('Report transfer failed',$status);
    } finally { fclose($out); }
}

function processReport(string $home,string $code,array $snapshot,callable $progress): string {
    [$company,$first,$last,$expected,$hash] = REPORTS[$code];
    $lock = fopen($home.'/reports.lock','c+');
    if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) throw new RuntimeException('Another PDF is being processed. Try again shortly.');
    $file = $home.'/pdf-'.bin2hex(random_bytes(12));
    try {
        $prior=savedReport($home,$code);
        $space=ReportStore::load($home);
        if ($prior && (!$space || !empty($prior['object']))) return "$company · Reused $expected verified profiles without downloading or parsing.";
        if ($why=PilotPace::outsideHours()) throw new RuntimeException($why);
        $binary = pdfReader();
        $progress(1,$company,'Downloading 2024 report');
        sleep(1);
        if ($why=PilotPace::outsideHours()) throw new RuntimeException($why);
        downloadReport($code,$file,$progress);
        $progress(1,$company,number_format(filesize($file)/1000000,1).' MB downloaded');
        $progress(2,'Verify PDF','Checking SHA-256 against the pinned report');
        if (hash_file('sha256',$file)!==$hash) throw new RuntimeException('Report checksum changed. Import stopped.');
        $object=null;
        if ($space) {
            $symbol=strtoupper($code);
            $object=ReportStore::objectKey(2024,$symbol,$hash);
            ReportStore::put($space,$object,$file,['year'=>2024,'symbol'=>$symbol,'name'=>$company]);
        } elseif (is_file($home.'/current.json')) {
            throw new RuntimeException('Configure private report storage on the Host page first.');
        }
        if ($binary) {
            $progress(3,'Extract profiles',"Reading PDF pages {$first}–{$last}");
            $rows = profiles($code,$file,$file.'.txt',$binary);
        } else {
            $progress(3,'Reviewed report','Checksum matched. Names are kept from the review because this host cannot re-read PDF text.');
            $rows = reviewedRows($company,$expected,$snapshot);
        }
        $progress(4,'Compare records','Checking names, roles, dates and page references');
        $matches = [];
        foreach ($snapshot as $record) {
            if ($record['company']===$company && empty($record['ticker'])) $matches[$record['name']]=$record;
        }
        foreach ($rows as $row) {
            foreach (['role','appointed','page','source'] as $field) {
                if (($matches[$row['name']][$field] ?? null)!==$row[$field]) throw new RuntimeException('Report differs from the reviewed snapshot.');
            }
        }
        $progress(5,'Save results',"Saving $expected profiles in private storage");
        ObcInstaller::jsonFile($home.'/report-'.$code.'.json',compact('rows','hash','object')+[
            'version'=>REPORT_VERSION,'checked'=>time(),'digest'=>hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR))
        ]);
        return $binary
            ? "$company · $expected profiles verified. Experience excerpts are available in the 2024 archive."
            : "$company · $expected profiles kept. The PDF checksum matched the reviewed report. Experience excerpts were not re-read.";
    } finally {
        foreach ([$file,$file.'.txt'] as $path) if (is_file($path)) unlink($path);
        fclose($lock);
    }
}

function reviewedRows(string $company, int $expected, array $snapshot): array {
    $rows = [];
    foreach ($snapshot as $record) {
        if (($record['company'] ?? '') !== $company || !empty($record['ticker'])) continue;
        $row = [
            'company' => $record['company'],
            'name' => $record['name'],
            'role' => $record['role'],
            'appointed' => $record['appointed'],
            'detail' => $record['detail'] ?? '',
            'page' => $record['page'],
            'year' => $record['year'] ?? 2024,
            'source' => $record['source'],
        ];
        if (!empty($record['age_observations']) && is_array($record['age_observations'])) {
            $row['age_observations'] = $record['age_observations'];
        }
        $rows[] = $row;
    }
    if (count($rows) !== $expected) throw new RuntimeException('Reviewed snapshot does not match this report.');
    return $rows;
}

function documentPage(bool $hosted,?string $home,array $boards,bool $saved,string $nonce,?string $token,string $notice,array $steps): void {
    pageStart('Documents',$nonce);
?>
.doc-lead{max-width:78ch;color:var(--muted);margin:10px 0 26px}
.doc-panel{padding:24px;background:white;border:1px solid var(--line);border-radius:var(--radius);margin-bottom:20px}
.doc-panel h2{margin:0 0 6px}.doc-panel p{margin:6px 0 14px;color:var(--muted)}
.doc-row{display:flex;align-items:center;justify-content:space-between;gap:16px;padding:18px 0;border-top:1px solid var(--line);flex-wrap:wrap}
.doc-row:last-child{padding-bottom:0}.doc-row div{flex:1 1 280px}.doc-row span{display:block;font-size:14px;color:var(--muted);margin-top:5px}
.doc-row a,.doc-panel a{font-size:14px}.doc-row form{margin:0}
.doc-tag{font:600 12px monospace;letter-spacing:1px;color:#216558;text-transform:uppercase;margin-bottom:8px}
@media(max-width:650px){.doc-panel{padding:16px}.doc-row{gap:8px}}
<?php pageNav('documents'); ?>
<main>
<h1>Documents</h1>
<p class="doc-lead">The initial board lists and historical records come from snapshot.json, included in the release. Your host saves refreshed boards, report extracts and appointment reviews separately in private JSON files. <a href="?stats=1#limits">Storage and API limits →</a></p>
<?php if ($hosted) activityPanel($nonce,$notice,$steps); ?>
<section class="doc-panel">
<div class="doc-tag">Company websites · <?=$saved?'Host copy':'Release snapshot'?></div>
<h2>Board lists</h2>
<p>Check both companies with ASX, then extract directors from their websites. Fresh results are reused. Both lists update together.</p>
<?php foreach ($boards as $ticker=>$board): ?>
<div class="doc-row"><div><b><?=e($board['company'])?></b><span><?=count($board['directors'])?> directors · Checked <?=gmdate('j M Y H:i',strtotime($board['checked']))?> UTC</span></div>
<a href="<?=e(BOARDS[$ticker])?>" target="_blank" rel="noreferrer">Company page ↗</a></div>
<?php endforeach ?>
<div class="doc-row"><a href="?">View board cards →</a>
<?php if ($hosted): refreshButton($token,'Download & process boards'); else: ?>
<span>Sign in through loader.php to run imports.</span>
<?php endif ?></div></section>
<section class="doc-panel">
<div class="doc-tag">Historical records · 2024</div>
<h2>Annual reports</h2>
<p>External downloads run Monday to Friday, 9 am–5 pm Sydney time. Choose a report to download temporarily and verify its SHA-256. When Poppler is installed, selected pages are read and matching profiles gain experience excerpts. Without it, a checksum match keeps the names already reviewed, and a different file is refused. The temporary PDF is deleted either way.</p>
<?php if ($hosted && !pdfReader()): ?><p role="alert">This host has no Poppler pdftotext, so it cannot re-read a PDF. The download still checks the file. A matching checksum keeps the reviewed names.</p><?php endif ?>
<?php foreach (REPORTS as $code=>[$company,$first,$last,$expected]):
    $data = $hosted ? savedReport($home,$code) : null; ?>
<div class="doc-row"><div><b><?=e($company)?></b><span>Pages <?=$first?>–<?=$last?> · <?=$expected?> profiles · <?=$data?'Processed on host '.gmdate('j M Y H:i',$data['checked']).' UTC':'Release snapshot'?></span></div>
<a href="<?=e(MIRROR.$code.'_2024.pdf')?>" target="_blank" rel="noreferrer">Source PDF ↗</a>
<?php if ($data): ?><a href="?archive=1&amp;company=<?=rawurlencode($company)?>">View extracts →</a>
<?php elseif ($hosted): ?>
<form method="post" data-job><input type="hidden" name="refresh" value="<?=e($token)?>"><input type="hidden" name="report" value="<?=$code?>"><button <?=PilotPace::outsideHours()?'disabled':''?>><?=pdfReader() ? 'Download & process' : 'Download & check'?></button></form>
<?php endif ?></div>
<?php endforeach ?>
<div class="doc-row"><div><b>Macquarie Bank / Group</b><span>Manually reviewed sample · No automated parser</span></div>
<a href="<?=e(MIRROR.'mqg_2024.pdf')?>" target="_blank" rel="noreferrer">Source PDF ↗</a></div>
</section></main>
<?php pageEnd(); ?>
</html>
<?php
}
