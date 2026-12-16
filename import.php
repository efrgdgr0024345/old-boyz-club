<?php
declare(strict_types=1);

require_once __DIR__.'/reports.php';

function download(string $url, string $path, string $agent, ?string $sha = null): void {
    if ($sha && is_file($path) && hash_file('sha256', $path) === $sha) {
        echo "Reusing verified $path\n";
        return;
    }
    echo "Downloading $path\n";
    // Serialize calls and wait a full second between transfers. Never retry a refusal.
    sleep(1);
    $tmp = $path.'.part';
    try {
        $proc = proc_open(['curl', '--disable', '--silent', '--show-error', '--fail',
            '--connect-timeout', '15', '--max-time', '120', '--max-filesize', '80000000',
            '--user-agent', $agent, '--output', $tmp, '--write-out', '%{http_code}', $url],
            [1 => ['pipe', 'w']], $pipes);
        $status = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (proc_close($proc) !== 0 || $status !== '200') {
            throw new RuntimeException("Download failed ($status) for $url. Stopping without retries.");
        }
        if ($sha && hash_file('sha256', $tmp) !== $sha) throw new RuntimeException("Checksum mismatch for $url");
        if (!rename($tmp, $path)) throw new RuntimeException("Cannot save $path");
    } finally {
        if (is_file($tmp)) unlink($tmp);
    }
}

function saveJson(string $path, array $data): void {
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    if (file_put_contents($path.'.tmp', $json."\n") === false || !rename($path.'.tmp', $path)) {
        throw new RuntimeException("Cannot write $path");
    }
}

function cachedExtraction(string $path, string $key, callable $extract): array {
    if (is_file($path)) {
        $saved = json_decode(file_get_contents($path), true);
        if (($saved['key'] ?? '') === $key && is_array($saved['result'] ?? null)
            && ($saved['digest'] ?? '') === hash('sha256',json_encode($saved['result']))) {
            echo "Reusing extraction $path\n";
            return $saved['result'];
        }
    }
    echo "Extracting $path\n";
    $result = $extract();
    saveJson($path, compact('key','result') + ['digest'=>hash('sha256',json_encode($result,JSON_THROW_ON_ERROR))]);
    return $result;
}

function filings(array $recent): array {
    $found = [];
    foreach ($recent['form'] as $i => $form) {
        if (!in_array($form, ['20-F', '6-K'], true)) continue;
        $number = $recent['accessionNumber'][$i];
        $doc = $recent['primaryDocument'][$i];
        if (!preg_match('/^\d{10}-\d{2}-\d{6}$/D', $number) || !preg_match('/^[\w.-]+\.html?$/iD', $doc)) continue;
        $url = 'https://www.sec.gov/Archives/edgar/data/811809/'.str_replace('-', '', $number).'/'.$doc;
        $found[] = compact('number', 'form', 'url') + ['filed' => $recent['filingDate'][$i]];
        if (count($found) === 3) break;
    }
    return $found;
}

function filingText(string $html): string {
    $html = preg_replace('~<(script|style|ix:header)\b[^>]*>.*?</\1>~is', ' ', $html);
    return clean(html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}

function importSec(array $people): void {
    $agent = getenv('SEC_USER_AGENT') ?: '';
    if (!preg_match('/^[ -~]+ [^ @]+@[^ @]+\.[^ @]+$/D', $agent)) {
        throw new RuntimeException('Set SEC_USER_AGENT to your organisation and contact email.');
    }
    download('https://data.sec.gov/submissions/CIK0000811809.json', 'data/bhp.json', $agent);
    $issuer = json_decode(file_get_contents('data/bhp.json'), true, 512, JSON_THROW_ON_ERROR);
    if ((int)$issuer['cik'] !== 811809) throw new RuntimeException('Unexpected SEC issuer');
    $docs = filings($issuer['filings']['recent']);
    if (!$docs) throw new RuntimeException('No eligible BHP filings');
    foreach ($docs as $doc) {
        $base = 'data/'.$doc['number'];
        if (!is_file($base.'.html')) download($doc['url'], $base.'.html', $agent);
        else echo "Reusing filing $base.html\n";
        $key = hash_file('sha256',$base.'.html').':'.hash_file('sha256',__FILE__).':'.hash_file('sha256',__DIR__.'/reports.php');
        $key .= ':'.hash('sha256',json_encode(array_column($people,'name')));
        $hits = cachedExtraction($base.'.mentions.json',$key,static function () use ($people,$base) {
            $text = filingText(file_get_contents($base.'.html'));
            if ($text === '' || file_put_contents($base.'.txt', $text) !== strlen($text)) throw new RuntimeException('Missing filing text');
            $hits = [];
            foreach ($people as $i=>$person) {
                if ($person['company'] !== REPORTS['bhp'][0]) continue;
                if (preg_match('/.{0,90}\b'.preg_quote($person['name'], '/').'\b.{0,100}/iu', $text, $match)) {
                    $hits[$i] = $match[0];
                }
            }
            return $hits;
        });
        foreach ($hits as $i=>$excerpt) $people[$i]['mentions'][] = $doc + compact('excerpt');
    }
    saveJson('data/filings.json', $docs);
    saveJson('public/profiles.json', $people);
    echo count($docs)." SEC documents processed\n";
}

function loadReports(bool $sec, bool $keep = false): void {
    chdir(__DIR__);
    if (!is_dir('data') && !mkdir('data', 0700)) throw new RuntimeException('Cannot create cache');
    $lock = fopen('data/loader.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) throw new RuntimeException('Loader is busy');
    $people = [];
    foreach (REPORTS as $code => $report) {
        $url = MIRROR.$code.'_2024.pdf';
        $path = "data/$code.pdf";
        $key = $report[4].':'.hash_file('sha256',__DIR__.'/reports.php');
        if ($keep || is_file($path)) {
            if (is_file($path) && hash_file('sha256',$path) !== $report[4]) {
                throw new RuntimeException("Unexpected $path preserved. Inspect it before importing.");
            }
            download($url,$path,'FinancialTies/1.0',$report[4]);
        }
        $rows = cachedExtraction("data/$code.profiles.json",$key,
            static function () use ($path,$code,$report,$url) {
                if (is_file($path)) return profiles($code,$path,"data/$code-board.txt");
                $temp = tempnam(realpath('data'),'report-');
                if (!$temp) throw new RuntimeException('Temporary storage unavailable');
                try {
                    download($url,$temp,'FinancialTies/1.0',$report[4]);
                    return profiles($code,$temp,"data/$code-board.txt");
                } finally {
                    if (is_file($temp)) unlink($temp);
                }
            });
        echo $report[0].' · '.count($rows)." profiles\n";
        array_push($people,...$rows);
    }
    if ($sec) importSec($people);
    else saveJson('public/profiles.json', $people);
    echo count($people)." historical profiles saved\n";
}

if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__ || defined('OBC_IMPORT')) {
    if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
    try {
        $flags = array_slice($argv,1);
        if (array_diff($flags,['--sec','--keep-pdfs'])) throw new RuntimeException('Usage: php loader.php [--sec] [--keep-pdfs]');
        loadReports(in_array('--sec',$flags,true),in_array('--keep-pdfs',$flags,true));
    } catch (Throwable $e) {
        fwrite(STDERR, $e->getMessage()."\n");
        exit(1);
    }
}
