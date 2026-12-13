<?php
declare(strict_types=1);

const BOARDS = [
    'BSL' => 'https://www.bluescope.com/our-company/who-we-are/our-leadership',
    'CPU' => 'https://www.computershare.com/corporate/about-us/board-of-directors',
];

function issuerApi(string $ticker): string {
    return "https://asx.api.markitdigital.com/asx-research/1.0/companies/$ticker/header";
}

function documentBody(string $url, array $headers): array {
    static $started = false;
    if ($started) sleep(1);
    $started = true;
    $validators = [];
    $body = '';
    $client = curl_init($url);
    curl_setopt_array($client, [
        CURLOPT_HTTPHEADER => array_values($headers),
        CURLOPT_HEADERFUNCTION => static function ($handle, $line) use (&$validators) {
            if (preg_match('/^(etag|last-modified): *([ -~]{1,512})$/iD',rtrim($line),$m)) {
                $key = strtolower($m[1]);
                $validators[$key] = ($key === 'etag' ? 'If-None-Match: ' : 'If-Modified-Since: ').$m[2];
            }
            return strlen($line);
        },
        CURLOPT_USERAGENT => 'OldBoyzClub/1.0 (+https://github.com/efrgdgr0024345/old-boyz-club)',
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_ENCODING => '', CURLOPT_WRITEFUNCTION => static function ($handle, $chunk) use (&$body) {
            if (strlen($body) + strlen($chunk) > 5000000) return 0;
            $body .= $chunk;
            return strlen($chunk);
        },
    ]);
    if (!curl_exec($client)) throw new RuntimeException('Transfer failed at '.parse_url($url,PHP_URL_HOST));
    $status = curl_getinfo($client,CURLINFO_RESPONSE_CODE);
    return compact('status','body','validators');
}

function directors(string $ticker, string $html): array {
    $doc = new DOMDocument();
    $doc->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($doc);
    $rows = [];
    $clean = static fn($text) => trim(preg_replace('/\s+/u', ' ', $text));
    $add = static function ($name, $role) use (&$rows, $clean) {
        $name = $clean($name);
        $role = $clean($role);
        if (!$name || isset($rows[$name]) || strlen($name)>90 || strlen($role)>130 || !preg_match('/chair|director|CEO|chief executive/i', $role)) {
            throw new RuntimeException('Invalid board entry '.substr($name.' '.$role,0,160));
        }
        $rows[$name] = $role;
    };
    if ($ticker === 'BSL') {
        $inBoard = false;
        foreach ($xpath->query('//h2|//h4') as $node) {
            $label = strtolower($clean($node->textContent));
            if (!$rows && $label === 'our board of directors') $inBoard = true;
            if ($inBoard && $node->tagName === 'h2' && $rows) {
                $inBoard = false;
                break;
            }
            if ($inBoard && $node->tagName === 'h4') {
                $role = $xpath->evaluate('string(following::div[@class="bs-profilelisting__card--desc"][1])', $node);
                $add($node->textContent, $role);
            }
        }
        if ($inBoard) throw new RuntimeException('Missing executive boundary');
    } else {
        if (strtolower($clean($xpath->evaluate('string(//h1)'))) !== 'board of directors') {
            throw new RuntimeException('Unexpected company page');
        }
        foreach ($xpath->query('//h3') as $node) {
            $role = $xpath->evaluate('string(following::text()[normalize-space()][1])', $node);
            $add($node->textContent, $role);
        }
    }
    if (count($rows) < 5 || count($rows) > 20 || !preg_grep('/chair/i', $rows) ||
        !preg_grep('/CEO|chief executive/i', $rows)) {
        throw new RuntimeException("Incomplete $ticker board");
    }
    return $rows;
}

function cachedSource(string $dir, string $url, int $ttl, callable $parse, callable $fetch, callable $report, ?array &$metrics = null): array {
    // Increment the version when the extraction rules change.
    $path = $dir.'/source-'.hash('sha256', 'v1:'.$url).'.json';
    $saved = null;
    if (is_file($path) && !is_link($path)) {
        $row = json_decode(file_get_contents($path), true);
        if (isset($row['data']['checked'], $row['data']['value'], $row['data']['hash'], $row['data']['validators'])
            && hash('sha256', json_encode($row['data'])) === ($row['digest'] ?? null)) {
            $saved = $row['data'];
        }
    }
    if ($saved && time() >= $saved['checked'] && time()-$saved['checked'] < $ttl) {
        if ($metrics !== null) ++$metrics['fresh'];
        $report('Reused saved result from '.gmdate('j M H:i', $saved['checked']).' UTC');
        return $saved;
    }
    $headers = $saved['validators'] ?? [];
    $report($headers ? 'Checking for changes' : 'Downloading');
    if ($metrics !== null) ++$metrics['requests'];
    $response = $fetch($url, $headers);
    if ($metrics !== null) $metrics['bytes'] += strlen($response['body']);
    if ($response['status'] === 304 && $headers) {
        if ($metrics !== null) ++$metrics['unchanged'];
        $data = $saved;
        $status = 'Unchanged · no download or extraction';
    } elseif ($response['status'] === 200) {
        $hash = hash('sha256', $response['body']);
        if ($saved && $saved['hash'] === $hash) {
            if ($metrics !== null) ++$metrics['unchanged'];
            $value = $saved['value'];
            $status = 'Same SHA-256 · reused extraction';
        } else {
            $report('Extracting and validating');
            if ($metrics !== null) ++$metrics['parsed'];
            $value = $parse($response['body']);
            $status = is_array($value) ? count($value).' directors verified' : $value;
        }
        $data = compact('hash','value') + ['validators'=>$response['validators']];
    } else {
        throw new RuntimeException('Unexpected HTTP status '.$response['status'], $response['status']);
    }
    $data['checked'] = time();
    $json = json_encode(['data'=>$data,'digest'=>hash('sha256',json_encode($data, JSON_THROW_ON_ERROR))], JSON_THROW_ON_ERROR);
    $tmp = $path.'.'.bin2hex(random_bytes(8));
    if (file_put_contents($tmp,$json) !== strlen($json) || !chmod($tmp,0600) || !rename($tmp,$path)) {
        @unlink($tmp);
        throw new RuntimeException('Cannot save source cache');
    }
    $report($status);
    return $data;
}

function collectBoards(string $dir, callable $progress, ?array &$metrics = null): array {
    $boards = [];
    $step = 0;
    foreach (BOARDS as $symbol => $url) {
        ++$step;
        $issuer = cachedSource($dir,issuerApi($symbol),86400,static function ($body) use ($symbol) {
            $issuer = json_decode($body, true, 32, JSON_THROW_ON_ERROR)['data'] ?? [];
            if (($issuer['symbol'] ?? '') !== $symbol || !is_string($issuer['displayName'] ?? null) || empty($issuer['displayName'])) {
                throw new RuntimeException('Issuer lookup failed');
            }
            return $issuer['displayName'];
        }, 'documentBody', fn($message)=>$progress($step,"$symbol · ASX lookup",$message),$metrics);
        ++$step;
        $board = cachedSource($dir,$url,3600,fn($html)=>directors($symbol,$html),
            'documentBody', fn($message)=>$progress($step,"$symbol · Board document",$message),$metrics);
        $boards[$symbol] = [
            'company'=>$issuer['value'], 'directors'=>$board['value'],
            'checked'=>gmdate('c',$board['checked']), 'sha256'=>$board['hash'],
        ];
    }
    return $boards;
}

if (PHP_SAPI === 'cli' && ($argv[1] ?? '') === '--boards') {
    $dir = dirname(__DIR__).'/data';
    if (!is_dir($dir)) mkdir($dir,0700);
    $lock = fopen($dir.'/refresh.lock','c');
    if (!$lock || !flock($lock, LOCK_EX|LOCK_NB)) throw new RuntimeException('Refresh in progress');
    $result = collectBoards($dir,fn($n,$task,$message)=>fwrite(STDERR,"[$n/4] $task · $message\n"));
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
    return;
}

function validBoards(array $cards): bool {
    if (array_keys($cards) !== array_keys(BOARDS)) return false;
    foreach ($cards as $card) {
        if (empty($card['company']) || !is_array($card['directors'] ?? null) || count($card['directors']) < 4 ||
            !strtotime($card['checked'] ?? '') || !preg_match('/^[0-9a-f]{64}$/D', $card['sha256'] ?? '')) return false;
    }
    return true;
}

function e(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

$snapshot = json_decode(file_get_contents(__DIR__.'/../snapshot.json'), true, 512, JSON_THROW_ON_ERROR);
$boards = [];
foreach ($snapshot as $item) {
    if (isset($item['ticker'])) $boards[$item['ticker']] = $item['board'];
}
$hosted = defined('OBC_DIRECTORY');
$notice = '';
if ($hosted) {
    $cache = $home.'/boards.json';
    if (is_file($cache)) {
        $cached = ObcInstaller::readJson($cache);
        if (validBoards($cached) && min(array_column($cached,'checked')) > min(array_column($boards,'checked'))) {
            $boards = $cached;
        }
    }
    $history = $home.'/last-refresh.json';
    $last = is_file($history) ? ObcInstaller::readJson($history) : [];
    $steps = $last['steps'] ?? [];
    $notice = $last['notice'] ?? '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['appointment'])) {
        if (!is_string($_POST['refresh'] ?? null) || !hash_equals($pinAccess['csrf'], $_POST['refresh'])) {
            http_response_code(403);
            exit('Please reload the directory.');
        }
        $stream = ($_GET['progress'] ?? '') === '1';
        if ($stream) {
            header('Content-Type: application/x-ndjson');
            header('X-Accel-Buffering: no');
            @ini_set('zlib.output_compression','0');
            ignore_user_abort(true);
        }
        $emit = static function (array $event) use ($stream) {
            if (!$stream) return;
            echo json_encode($event,JSON_THROW_ON_ERROR)."\n";
            if (ob_get_level()) @ob_flush();
            flush();
        };
        $progress = static function ($step,$task,$message) use (&$steps,&$currentTask,$emit) {
            $currentTask = $task;
            $steps[$step] = "$task · $message";
            $emit(['step'=>$step,'label'=>$steps[$step]]);
        };
        $lock = fopen($home.'/refresh.lock', 'c+');
        $ok = $started = false;
        $currentTask = 'Starting refresh';
        try {
            if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
                $notice = 'A refresh is already running. Reload shortly to see the result.';
            } elseif (time() - (int)stream_get_contents($lock) < 300) {
                $notice = 'Refresh is limited to once every five minutes. Showing the last saved boards.';
            } else {
                rewind($lock);
                fwrite($lock, (string)time());
                fflush($lock);
                $started = true;
                $steps = [];
                $metrics = ['at'=>time(),'requests'=>0,'bytes'=>0,'fresh'=>0,'unchanged'=>0,'parsed'=>0];
                $fresh = collectBoards($home,$progress,$metrics);
                $progress(5,'Both boards','Validating and saving');
                if (!validBoards($fresh)) throw new RuntimeException('Incomplete boards');
                ObcInstaller::jsonFile($cache, $fresh);
                $boards = $fresh;
                $ok = true;
                $progress(5,'Both boards',array_sum(array_map('count',array_column($boards,'directors'))).' seats saved');
                $notice = 'Both boards refreshed · '.gmdate('j M Y H:i').' UTC';
            }
        } catch (Throwable $error) {
            error_log('Board refresh failed: '.$error->getMessage());
            $code = $error->getCode();
            $notice = $currentTask.' failed'.($code>=400 && $code<600 ? " (HTTP $code)" : '').'. Both saved boards are unchanged.';
            if ($steps) $steps[array_key_last($steps)] = $currentTask.' · Failed';
        } finally {
            if ($started) {
                try { ObcInstaller::jsonFile($history,compact('notice','steps','metrics')); }
                catch (Throwable) { $notice .= ' Could not save the activity log.'; $ok = false; }
            }
            if ($lock) fclose($lock);
        }
        if ($stream) {
            $emit(['ok'=>$ok,'notice'=>$notice]);
            return;
        }
    }
}
// For month-only evidence, require the entire board-start month to precede
// the earliest possible CEO start. Never infer a promotion from a title.
function laterCeoStart(string $appointed, string $ceo, int $through): bool {
    $date = static function (string $value, bool $latest): ?DateTimeImmutable {
        foreach (['j F Y', 'F Y'] as $format) {
            $parsed = DateTimeImmutable::createFromFormat('!'.$format, $value);
            if ($parsed && $parsed->format($format) === $value) {
                return $latest && $format === 'F Y' ? $parsed->modify('last day of this month') : $parsed;
            }
        }
        return null;
    };
    $start = $date($appointed, true);
    $promotion = $date($ceo, false);
    return $start && $promotion && $start < $promotion && (int)$promotion->format('Y') <= $through;
}

// Historical records use reviewed person IDs. Live names stay local to each issuer
// until their cross-company identities can be verified.
function boardGraph(array $snapshot, array $boards): array {
    $people = $rosters = $companies = $members = $edges = [];
    $seat = static function ($code, $company, $roster, $id, $name, $role, $appointed, $source, $note = '', $ceo = '')
        use (&$people, &$rosters, &$companies, &$members) {
        $last = (int)substr($roster, 0, 4);
        $first = $appointed ? (int)substr($appointed, -4) : $last;
        if ($first < 1800 || $first > $last || $last > 2200) throw new RuntimeException('Invalid service dates');
        $people[$id]['name'] = $name;
        if ($ceo && $source && laterCeoStart($appointed, $ceo, $last)) {
            $year = (int)substr($ceo, -4);
            // Repeated reports of one transition earn a single award per issuer.
            $existing = $people[$id]['promotions'][$code] ?? null;
            if (!$existing || $year < $existing['year']) {
                $people[$id]['promotions'][$code] = compact('year','appointed','ceo','source');
            }
        }
        $people[$id]['seats'][] = compact('code','company','roster','role','appointed','source','note','first','last');
        foreach (range($first, $last) as $year) $people[$id]['years'][$year][$code] = true;
        $companies[$code] = $company;
        $rosters[$code][$roster][$id] = $members[$code][$id] = true;
    };
    foreach ($snapshot as $row) {
        if (!isset($row['ticker']) && preg_match('~director|chair~i', $row['role'])) {
            $seat($row['company_id'], $row['company'], $row['roster_label'] ?? $row['year'].' annual report', $row['person_id'],
                $row['name'], $row['role'], $row['appointed'], $row['source'], $row['detail'], $row['ceo_appointed'] ?? '');
            foreach ($row['age_observations'] ?? [] as $observation) {
                $age = $observation['age'] ?? null;
                $year = $observation['year'] ?? null;
                if (!is_int($age) || $age < 0 || $age > 125 ||
                    ($year !== null && (!is_int($year) || $year < 1800 || $year > $row['year'])) ||
                    !in_array($observation['event'] ?? null, ['report','ceo_appointment','board_appointment'], true) ||
                    empty($observation['quote']) || empty($row['source'])) {
                    throw new RuntimeException('Invalid age evidence');
                }
                $people[$row['person_id']]['ages'][] = [
                    'company'=>$row['company'], 'source'=>$row['source'], 'age'=>$age,
                    'year'=>$year, 'event'=>$observation['event'], 'quote'=>$observation['quote'],
                    'birth_min'=>$year === null ? null : $year-$age-1, 'birth_max'=>$year === null ? null : $year-$age,
                ];
            }
        }
    }
    foreach ($boards as $ticker => $board) {
        foreach ($board['directors'] as $name => $role) {
            $seat($ticker, $ticker === 'BSL' ? 'BlueScope Steel' : 'Computershare',
                substr($board['checked'],0,10), hash('sha256', $ticker."\0".$name),
                $name, $role, '', BOARDS[$ticker]);
        }
    }
    // Co-service requires the same roster. Preserve the company IDs behind each tie.
    foreach ($rosters as $code => $dates) {
        foreach ($dates as $roster) {
            foreach ($roster as $a => $_) foreach ($roster as $b => $_b) {
                if ($a !== $b) $edges[$a][$b][$code] = true;
            }
        }
    }
    asort($companies);
    return compact('people','companies','members','rosters','edges');
}

function boardWeights(array $input, array $companies): array {
    $read = static function ($value, $default, $min, $max) {
        if (!is_numeric($value) || !is_finite((float)$value)) return $default;
        return round(max($min, min($max, (float)$value)), 2);
    };
    $weights = [
        'flow' => $read($input['flow'] ?? null, 35, 0, 85),
        'tenure' => $read($input['tenure'] ?? null, 10, 0, 50),
        'ceo' => $read($input['ceo'] ?? null, 50, 0, 200),
        'repeat' => $read($input['repeat'] ?? null, 100, 0, 300),
    ];
    foreach ($companies as $code => $_) {
        $weights['w'][$code] = $read($input['w'][$code] ?? null, 1, 0.25, 5);
    }
    return $weights;
}

function rankBoards(array $graph, array $weights): array {
    $base = $transition = $breakdown = $awards = [];
    foreach ($graph['people'] as $id => $person) {
        // Count each company once per calendar year, even across role changes.
        ksort($person['years']);
        $last = $streak = [];
        foreach ($person['years'] as $year => $seats) {
            foreach ($seats as $code => $_) {
                $streak[$code] = ($last[$code] ?? null) === $year - 1 ? $streak[$code]+1 : 1;
                $last[$code] = $year;
                $bonus = min(9, $streak[$code]-1) * $weights['tenure']/100;
                $breakdown[$id][$year][$code] = $weights['w'][$code] * (1 + $bonus);
            }
        }
        foreach ($person['promotions'] ?? [] as $code => $event) {
            $awards[$id][$code] = $weights['w'][$code] * $weights['ceo']/100;
            $breakdown[$id][$event['year']][$code] += $awards[$id][$code];
        }
        $base[$id] = array_sum(array_map('array_sum', $breakdown[$id]));
        $links = [];
        foreach ($graph['edges'][$id] ?? [] as $peer => $shared) {
            $links[$peer] = 1 + (count($shared)-1)*$weights['repeat']/100;
        }
        $total = array_sum($links);
        foreach ($links as $peer => $strength) $transition[$id][$peer] = $strength/$total;
    }
    if (!$base) return [];
    $total = array_sum($base);
    $prior = array_map(static fn($v) => $v/$total, $base);
    $rank = $prior;
    $flow = $weights['flow']/100;
    // Personalized PageRank. Redistribute isolated nodes' mass to the service prior.
    for ($iteration=1; $iteration<=200; $iteration++) {
        $next = array_fill_keys(array_keys($rank), 0.0);
        $restart = 1-$flow;
        foreach ($rank as $id => $mass) {
            if (empty($transition[$id])) $restart += $flow*$mass;
            foreach ($transition[$id] ?? [] as $peer => $share) $next[$peer] += $flow*$mass*$share;
        }
        $delta = 0;
        foreach ($prior as $id => $share) {
            $next[$id] += $restart*$share;
            $delta += abs($next[$id]-$rank[$id]);
        }
        $previousRank = $rank;
        $rank = $next;
        if ($delta < 1e-11) break;
    }
    $scale = 100/max($rank);
    $scores = [];
    foreach ($rank as $id => $mass) {
        $scores[$id] = [
            'score' => round($scale*$mass, 1), 'service' => $scale*$restart*$prior[$id],
            'network' => $scale*($mass-$restart*$prior[$id]), 'points' => $base[$id],
            'awards' => $awards[$id] ?? [],
            'years' => $breakdown[$id], 'iterations' => $iteration, 'mass' => $mass,
        ];
    }
    // Reconstruct the exact final update, without using rounded display scores.
    foreach ($transition as $from => $links) {
        foreach ($links as $to => $share) {
            $scores[$to]['incoming'][$from] = $scale*$flow*$previousRank[$from]*$share;
        }
    }
    uasort($scores, static fn($a,$b) => $b['score'] <=> $a['score']);
    $previous = null;
    $position = 0;
    foreach ($scores as $id => $score) {
        $position++;
        if ($score['score'] !== $previous) $place = $position;
        $scores[$id]['place'] = $place;
        $previous = $score['score'];
    }
    return $scores;
}

const GENDER_LABELS = ['female'=>'Female','male'=>'Male','other'=>'Other','unknown'=>'Unreported'];

function appointmentRows(array $graph, array $reviews): array {
    $rows = [];
    foreach ($graph['people'] as $id=>$person) {
        foreach ($person['seats'] as $seat) {
            // The same appointment can appear in many annual reports.
            $key = hash('sha256',json_encode([$id,$seat['code'],$seat['appointed']],JSON_THROW_ON_ERROR));
            $review = $reviews[$key] ?? [];
            $rows[$key] = [
                'id'=>(string)$id,'company'=>$seat['company'],'code'=>$seat['code'],
                'date'=>$seat['appointed'],'year'=>$seat['appointed'] ? $seat['first'] : null,
                'gender'=>$review['gender'] ?? 'unknown','source'=>$review['source'] ?? '',
            ];
        }
    }
    return $rows;
}

function appointmentCounts(array $rows, string $group): array {
    $counts = [];
    foreach ($rows as $row) {
        $key = $row[$group] ?? 'Undated';
        $counts[$key] ??= array_fill_keys(array_keys(GENDER_LABELS),0);
        ++$counts[$key][$row['gender']];
    }
    ksort($counts);
    return $counts;
}

$reviews = [];
if ($hosted && (isset($_GET['network']) || isset($_GET['stats']))) {
    $reviewFile = $home.'/appointment-reviews.json';
    $readReviews = static fn()=>is_file($reviewFile) ? ObcInstaller::readJson($reviewFile) : [];
    if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['appointment'])) {
        if (!is_string($_POST['csrf'] ?? null) || !hash_equals($pinAccess['csrf'],$_POST['csrf'])) {
            http_response_code(403);
            exit('Reload the profile and try again.');
        }
        $key = $_POST['appointment'];
        $gender = $_POST['gender'] ?? '';
        $source = is_string($_POST['source'] ?? null) ? trim($_POST['source']) : '';
        $row = is_string($key) ? (appointmentRows(boardGraph($snapshot,$boards),[])[$key] ?? null) : null;
        if (!$row || !is_string($gender) || !isset(GENDER_LABELS[$gender]) ||
            ($gender!=='unknown' && (strlen($source)>1500 || !filter_var($source,FILTER_VALIDATE_URL)
                || parse_url($source,PHP_URL_SCHEME)!=='https' || parse_url($source,PHP_URL_USER)!==null))) {
            http_response_code(422);
            exit('Select a valid appointment and supply a public HTTPS source or choose Unreported. Go back to correct the entry.');
        }
        $guard = fopen($home.'/appointment-reviews.lock','c');
        if (!$guard || !flock($guard,LOCK_EX)) throw new RuntimeException('Review storage unavailable');
        try {
            $reviews = $readReviews();
            if ($gender==='unknown') unset($reviews[$key]);
            else $reviews[$key] = compact('gender','source') + ['recorded'=>time(),'person_id'=>$row['id'],
                'company_id'=>$row['code'],'appointed'=>$row['date']];
            ObcInstaller::jsonFile($reviewFile,$reviews);
        } finally { fclose($guard); }
        header('Location: ?'.http_build_query(['network'=>1,'person'=>$row['id'],'saved'=>1]+array_intersect_key($_GET,
            array_flip(['company','w','flow','tenure','ceo','repeat']))).'#appointments',true,303);
        return;
    }
    $reviews = $readReviews();
}

if (PHP_SAPI === 'cli' && defined('OBC_NETWORK_TEST')) return;
if (isset($_GET['stats'])) {
    $graph = boardGraph($snapshot,$boards);
    $reports = [];
    foreach ($snapshot as $row) {
        if (isset($row['ticker'])) continue;
        $url = explode('#',$row['source'])[0];
        $reports[$url]['issuers'][$row['company_id']] = $row['company'];
        $reports[$url]['pages'][$row['page']] = true;
        $reports[$url]['year'] = $row['year'];
    }
    $bytes = static fn(int $n)=>$n>=1000000 ? number_format($n/1000000,2).' MB' :
        ($n>=1000 ? number_format($n/1000,1).' KB' : $n.' B');
    $snapshotBytes = filesize(__DIR__.'/../snapshot.json');
    $cacheBytes = 0;
    if ($hosted) {
        foreach (array_merge([$cache,$history,$reviewFile],glob($home.'/source-*.json') ?: []) as $path) {
            if (is_file($path) && !is_link($path)) $cacheBytes += filesize($path);
        }
    }
    $m = $last['metrics'] ?? null;
    $pairs = intdiv(array_sum(array_map('count',$graph['edges'])),2);
    $styleNonce ??= base64_encode(random_bytes(18));
?>
<!doctype html>
<html lang="en-AU"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Stats &amp; sources · Old Boyz Club</title>
<style nonce="<?=e($styleNonce)?>">
*{box-sizing:border-box}body{margin:auto;max-width:1140px;padding:0 4%;background:#f6f5ef;color:#192f35;font:16px/1.5 system-ui}
header,nav,.split,.metrics,.row{display:flex;gap:16px;flex-wrap:wrap;align-items:center}
header,.row{justify-content:space-between;padding:18px 0;border-bottom:1px solid #d9dfda}
header b{font:700 21px Georgia}nav,.row{font-size:14px}
a{color:#075e62;text-underline-offset:4px}nav a{text-decoration:none}a:hover{text-decoration:underline}
h1,h2{font:normal 32px/1.1 Georgia;letter-spacing:-.03em;margin:0 0 14px}h1{font-size:clamp(38px,5vw,60px);margin:34px 0 22px}
.metrics{background:#123e42;color:white;padding:24px;border-radius:16px;gap:24px}
.metrics div{flex:1 1 120px;font-size:14px}.metrics strong{display:block;font:36px Georgia;color:#d2f3b9}
.split{align-items:stretch;margin-top:18px}.split section{flex:1 1 350px;margin:0}
section{margin:18px 0;padding:24px;border-radius:16px;background:white;border:1px solid #d9dfda}
p{margin:10px 0;color:#445f61}small{display:block;color:#536568;font-size:14px}
summary{cursor:pointer;color:#075e62}.row:last-child{border:0;padding-bottom:0}
.row div{flex:1 1 260px}.row b{font-size:16px}.row a{display:inline-block;padding:5px}
table{width:100%;border-collapse:collapse;font-size:15px}td,th{padding:14px 10px;border-bottom:1px solid #dae1dd;vertical-align:top;text-align:left}
.breakdown{margin-top:14px;border-top:1px solid #dae1dd;padding-top:12px}.breakdown summary{padding:6px 0}.breakdown td{width:auto}.breakdown table{font-variant-numeric:tabular-nums}thead{background:#edf4ed}td{width:39%}li{margin:8px 0}
@media(max-width:660px){section{padding:16px}.metrics{gap:16px;padding:18px}.metrics div{flex-basis:40%}
.metrics strong{font-size:28px}.row{gap:4px}nav{gap:12px}thead{position:absolute;clip-path:inset(100%)}tbody,tr,td,th{display:block;width:auto}
th{background:#edf4ed}td:before{display:block;font-weight:bold;content:"Provider"}td+td:before{content:"Our settings"}.breakdown td{display:flex;justify-content:space-between;padding:5px 10px}.breakdown td:before{content:attr(data-label);font-weight:400}}
</style>
<header><b>Old Boyz Club</b><nav><a href="?">Board cards</a><a href="?network=1">Board network</a><a href="#appointments">Appointments ↓</a><a href="#documents">Documents ↓</a><a href="#limits">API limits ↓</a></nav></header>
<main><h1>Stats &amp; sources</h1>
<div class="metrics">
<?php foreach (['Companies'=>count($graph['companies']),'Director profiles'=>count($graph['people']),'Colleague pairs'=>$pairs,'Board sources'=>count($reports)+count($boards)] as $label=>$value): ?>
<div><strong><?=number_format($value)?></strong><?=$label?></div>
<?php endforeach ?>
</div>
<p>Each pair counts once across all shared rosters. Live profiles stay separate by issuer until identities are reviewed. Historical coverage is partial.</p>
<div class="split">
<section><h2>Data storage</h2>
<b><?=$bytes($snapshotBytes+$cacheBytes)?> · active board data</b>
<p><?=$bytes($snapshotBytes)?> release snapshot<?php if ($hosted): ?> + <?=$bytes($cacheBytes)?> private board cache, reviews and refresh log<?php endif ?>.</p>
<small>Excludes code, old releases, installer files and local imports. The hosted app stores no report PDFs.</small>
<details><summary>How documents become records</summary>
<p>ASX supplies the company name and ticker. PHP reads the company’s HTML in memory, extracts names and roles and checks the roster before saving both boards together.</p>
<p>The offline importer verifies a report’s SHA-256, reads selected pages with Poppler and extracts roles, appointments and short excerpts. Reviewed records enter the JSON snapshot with a source and page. Macquarie is a separately reviewed sample.</p>
<p>New PDF downloads are temporary by default. Links can disappear, and a hash alone cannot recover a lost original.</p></details>
</section>
<section><h2>Last board refresh</h2>
<?php if ($m): ?>
<small>Started <?=gmdate('j M Y H:i',$m['at'])?> UTC</small>
<p><b><?=$m['requests']?> requests</b> · <?=$bytes($m['bytes'])?> decoded responses</p>
<p><?=$m['fresh']?> fresh cache hits · <?=$m['unchanged']?> unchanged · <?=$m['parsed']?> extraction attempts</p>
<?php else: ?><p>No refresh counters recorded yet.</p><?php endif ?>
<?php if (!empty($last['notice'])): ?><b><?=e($last['notice'])?></b>
<details><summary>Task details</summary><ol><?php foreach ($last['steps'] as $label): ?><li><?=e($label)?></li><?php endforeach ?></ol></details>
<?php else: ?><small>Use Refresh boards on the signed-in Board cards page to record activity.</small><?php endif ?>
<p><a href="?">Board cards →</a></p>
</section></div>
<section id="appointments">
<h2>Board appointments by gender</h2>
<?php
$rows = appointmentRows($graph,$reviews);
$dated = array_filter($rows,static fn($r)=>$r['year']!==null);
$totals = array_count_values(array_column($dated,'gender'));
?>
<p><b><?=count($dated)?> dated appointments</b> · <?=count($rows)-count($dated)?> undated seats excluded</p>
<div class="metrics"><?php foreach (GENDER_LABELS as $value=>$label): ?>
<div><strong><?=$totals[$value] ?? 0?></strong><?=$label?></div>
<?php endforeach ?></div>
<p>A director joining two boards counts twice. Repeated reports of the same start count once. Only appointments visible in the sampled rosters are included.</p>
<small>Unreported means no individual source is recorded. A zero can reflect missing evidence. Open a <a href="?network=1&amp;review=1#appointments">director profile</a> to review a source. Gender does not affect ranking.</small>
<?php foreach (['year'=>'Year','code'=>'Company'] as $group=>$heading): ?>
<details class="breakdown"><summary>By <?=strtolower($heading)?></summary>
<table><thead><tr><th><?=$heading?></th><?php foreach (GENDER_LABELS as $label): ?><th><?=$label?></th><?php endforeach ?><th>Total</th></tr></thead>
<tbody><?php foreach (appointmentCounts($dated,$group) as $name=>$counts): ?>
<tr><th scope="row"><?=e((string)$name)?></th>
<?php foreach ($counts as $category=>$count): ?><td data-label="<?=GENDER_LABELS[$category]?>"><?=$count?></td><?php endforeach ?>
<td data-label="Total"><?=array_sum($counts)?></td></tr>
<?php endforeach ?></tbody></table></details>
<?php endforeach ?>
<details class="breakdown"><summary>Review individual appointments</summary>
<?php
uasort($rows,static fn($a,$b)=>($b['year']<=>$a['year']) ?: strcmp($a['code'],$b['code']));
foreach ($rows as $row): ?>
<div class="row"><a href="?network=1&amp;review=1&amp;person=<?=rawurlencode($row['id'])?>#appointments"><?=e($graph['people'][$row['id']]['name'])?></a>
<span><?=e($row['code'])?> · <?=e($row['date'] ?: 'Undated')?> · <?=GENDER_LABELS[$row['gender']]?></span></div>
<?php endforeach ?>
</details>
<details class="breakdown" open><summary>Reported board composition</summary>
<p>These company figures cover sitting directors. They cannot establish the gender of new appointees. Each link opens the cited PDF page.</p>
<?php
$documents = [];
foreach ($reports as $url=>$report) foreach ($report['issuers'] as $issuer=>$_) $documents[$issuer]=$url;
// Reviewed disclosures from the pinned 2024 reports. Preserve units and missing values.
foreach ([
    ['BHP',106,'FY24','40%','60%'], ['WOW',37,'FY24','56%','44%'],
    ['MBL',29,'FY24','5','8'], ['CBA',29,'Jun 2024','4','5'],
    ['CBA',29,'Jun 2023','5','5'], ['CBA',29,'Jun 2022','5','6'],
    ['CBA',29,'Jun 2021','4','6'], ['CBA',29,'Jun 2020','5','4'],
] as [$issuer,$page,$period,$female,$male]):
    if (!isset($documents[$issuer]) || !str_ends_with($documents[$issuer],'_2024.pdf')) continue;
?>
<div class="row"><a href="<?=e($documents[$issuer])?>#page=<?=$page?>" target="_blank" rel="noreferrer"><?=$issuer?> · <?=$period?> ↗</a>
<span>Female <?=$female?> · Male <?=$male?></span></div>
<?php endforeach ?>
</details>
</section>
<section id="documents"><h2>Source documents</h2>
<p><?=count($boards)?> company pages and <?=count($reports)?> distinct annual reports. A report cited by several companies appears once. The PDF links point to third-party copies that have not been authenticated against issuer originals.</p>
<?php foreach ($boards as $symbol=>$board): ?>
<div class="row"><div><b><?=e($board['company'])?></b>
<small><?=count($board['directors'])?> directors · checked <?=gmdate('j M Y H:i',strtotime($board['checked']))?> UTC</small></div>
<span><a href="<?=e(issuerApi($symbol))?>" target="_blank" rel="noreferrer">ASX record ↗</a>
<a href="<?=e(BOARDS[$symbol])?>" target="_blank" rel="noreferrer">Board page ↗</a></span></div>
<?php endforeach ?>
<?php foreach ($reports as $url=>$report): ksort($report['pages']); ?>
<div class="row"><div><b><?=e(implode(' / ',$report['issuers']))?></b>
<small><?=$report['year']?> annual report · <?=e(implode(', ',array_keys($report['issuers'])))?></small></div>
<span>PDF pages <?php foreach (array_keys($report['pages']) as $page): ?>
<a href="<?=e($url)?>#page=<?=(int)$page?>" target="_blank" rel="noreferrer"><?=(int)$page?> ↗</a>
<?php endforeach ?></span></div>
<?php endforeach ?>
</section>
<section id="limits"><h2>API limits</h2>
<p>Opening Stats uses no external API calls. These are policy limits. Remaining provider quotas are unknown.</p>
<table><thead><tr><th>Source</th><th>Provider</th><th>Our settings</th></tr></thead><tbody>
<tr><th>ASX via Markit Digital</th><td>No confirmed public quota or bulk permission.</td><td>Two symbols. One lookup per symbol, cached for 24 hours.</td></tr>
<tr><th>Issuer websites</th><td>No confirmed public quota.</td><td>One HTML page per company, cached for 1 hour. Conditional requests when supported.</td></tr>
<tr><th>PDF mirror</th><td>No confirmed raw file quota.</td><td>Offline only. Three pinned reports, 80 MB per download, 1 second before each transfer.</td></tr>
<tr><th><a href="https://www.sec.gov/about/developer-resources" rel="noreferrer">SEC EDGAR ↗</a></th><td>10 requests per second per user across machines.</td><td>Optional offline import. One submissions lookup and up to three BHP filings. Wait 1 second before each transfer.</td></tr>
<tr><th><a href="https://docs.github.com/en/rest/using-the-rest-api/rate-limits-for-the-rest-api" rel="noreferrer">GitHub REST ↗</a></th><td>Typically 60 requests per hour per IP without authentication or 5,000 per hour per authenticated user. Secondary limits apply.</td><td>Installer only. Three calls per release check and usually two more to install. 10 MiB per response.</td></tr>
</tbody></table>
<p><b>Shared web refresh limits</b></p>
<p>One refresh per installation every 5 minutes. Up to 4 requests per run, spaced at least 1 second apart. Each has a 10 second timeout and a 5 MB decoded size cap. A failure, including HTTP 429, stops the run without automatic retries.</p>
<small>Up to 12 starts and 48 requests per hour before caching. Other installations, command-line imports and CI have separate counters.</small>
</section></main></html>
<?php
    return;
}
if (isset($_GET['network']) || isset($_GET['method'])) {
    $graph = boardGraph($snapshot, $boards);
    $companies = $graph['companies'];
    $people = $graph['people'];
    $weights = boardWeights($_GET, $companies);
    $scores = rankBoards($graph, $weights);
    $defaults = boardWeights([], $companies);
    $baseline = $weights == $defaults ? $scores : rankBoards($graph, $defaults);
    uasort($people, static fn($a,$b) => strcasecmp($a['name'],$b['name']));
    $choice = is_string($_GET['company'] ?? null) && isset($graph['members'][$_GET['company']]) ? $_GET['company'] : '';
    $list = $choice ? array_intersect_key($people, $graph['members'][$choice]) : $people;
    // Sort by global rank, retaining alphabetical order for ties.
    $ids = array_keys($list);
    usort($ids, static fn($a,$b) => $scores[$a]['place'] <=> $scores[$b]['place']);
    $id = is_string($_GET['person'] ?? null) && isset($list[$_GET['person']]) ? $_GET['person'] : $ids[0];
    $person = $list[$id];
    $incoming = $scores[$id]['incoming'] ?? [];
    arsort($incoming);
    $boardCount = count(array_unique(array_column($person['seats'],'code')));
    $score = $scores[$id];
    $classic = ['network'=>1,'company'=>$choice,'person'=>$id,'flow'=>85] + $weights;
    ksort($person['years']);
    usort($person['seats'], static fn($a,$b) => $a['first'] <=> $b['first']);
    $peers = $graph['edges'][$id] ?? [];
    $repeated = array_filter($peers, static fn($shared) => count($shared)>1);
    $scenario = $weights == $defaults ? [] : $weights;
    $link = static fn($code='', $who='', $reset=false) => '?'.e(http_build_query(
        ['network'=>1,'company'=>$code,'person'=>$who] + ($reset ? [] : $scenario)));
    if (isset($_GET['method'])) {
        $papers = [
            'rank'=>['The PageRank Citation Ranking: Bringing Order to the Web',
                'Lawrence Page, Sergey Brin, Rajeev Motwani and Terry Winograd',
                'Stanford technical report · University of Pennsylvania copy',
                'https://www.cis.upenn.edu/~mkearns/teaching/NetworkedLife/pagerank.pdf'],
            'anatomy'=>['The Anatomy of a Large-Scale Hypertextual Web Search Engine',
                'Sergey Brin and Lawrence Page', 'Computer Networks and ISDN Systems, 1998 · Stanford copy',
                'https://snap.stanford.edu/class/cs224w-readings/Brin98Anatomy.pdf'],
        ];
        $paper = ($_GET['paper'] ?? '') === 'anatomy' ? 'anatomy' : 'rank';
        [$title,$authors,$publication,$pdf] = $papers[$paper];
        // Keep the application locked down. Only this route can embed the chosen PDF.
        $styleNonce ??= base64_encode(random_bytes(18));
        header("Content-Security-Policy: default-src 'none'; style-src 'nonce-$styleNonce'; frame-src $pdf; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
        header('Referrer-Policy: no-referrer');
        $method = static fn($who,$paper) => '?'.e(http_build_query(
            ['method'=>1,'person'=>$who,'company'=>$who===$id ? $choice : '','paper'=>$paper]+$scenario));
        $nodes = [$id];
        if ($incoming) {
            $first = array_key_first($incoming);
            $nodes[] = $first;
            $others = array_slice($incoming, 1, null, true);
            $mutual = array_intersect_key($others, $graph['edges'][$first] ?? []);
            if ($others) $nodes[] = array_key_first($mutual ?: $others);
        }
        $priorSum = array_sum(array_column($scores,'points'));
        $d = $weights['flow']/100;
?>
<!doctype html>
<html lang="en-AU">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>How PageRank works · Old Boyz Club</title>
<style nonce="<?=e($styleNonce)?>">
*{box-sizing:border-box}html{scroll-padding-top:16px}
body{margin:0;background:#f6f5ef;color:#183438;font:16px/1.55 system-ui}
main,header{max-width:1180px;margin:auto;padding:0 26px}
header,nav,.bar,.key,.tabs{display:flex;align-items:center;gap:14px;flex-wrap:wrap}
header,.bar{justify-content:space-between}header{padding-block:21px;border-bottom:1px solid #cdd3ca}
header b{font:700 21px Georgia;letter-spacing:-.7px}a{color:#165267;text-underline-offset:4px}
nav a{font-size:14px;text-decoration:none}a:hover{text-decoration:underline}
h1,h2,h3,p{margin:0}h1,h2{font:normal clamp(38px,5vw,58px)/1.1 Georgia;letter-spacing:-1.6px}
h2{font-size:clamp(28px,4vw,37px);letter-spacing:-.7px}h3{font-size:17px}
p{color:#445f63}small,.tag{font:600 12px/1.5 ui-monospace,monospace;text-transform:uppercase;letter-spacing:1px}
section{margin:38px 0 46px}.lead{margin:11px 0 22px;max-width:79ch}
.fig,.formula,.reader{background:white;border:1px solid #d6dad1;border-radius:18px;overflow:hidden}
.fig{display:grid;grid-template-columns:1.08fr 1fr}
.map{background:#113c40;color:#f7fcfa;padding:24px;display:flex;flex-direction:column;justify-content:space-between}
.map small{color:#b1e4d7}.map h2{margin-top:8px;font-size:30px}.map p{color:#cfe2dd;font-size:13px}
.mesh{position:relative;margin:20px auto;width:100%;max-width:550px;container-type:inline-size}
.mesh svg{display:block;width:100%}
.mesh .node{display:flex;flex-direction:column;align-items:center;justify-content:center;position:absolute;width:35%;height:25%;border:1px solid #76a4a0;border-radius:12px;font-size:clamp(11px,3.3cqw,17px);line-height:1.1;text-align:center;padding:3px;color:#fff;background:#1f5154;text-decoration:none;overflow-wrap:anywhere}
.mesh .n0{width:44%;left:28%;top:0;background:#215855}.mesh .n1{bottom:0;left:0}.mesh .n2{bottom:0;right:0}
.mesh .node:hover{background:#30676a}.mesh b{color:#d3f5c5;font:normal 5.5cqw Georgia;margin-top:4px}
.inputs{padding:24px 26px}.inputs dl{margin:6px 0 16px}
dt{font-weight:650;display:flex;justify-content:space-between;gap:8px;margin-top:12px}
dt b{color:#165267;font-variant-numeric:tabular-nums}
dd{margin:2px 0 0;font-size:14px;color:#455e62}
.key{gap:5px;margin-top:10px}.key span{border-radius:5px;padding:3px 7px;background:#e6f1ec;font-size:13px}
.btn,.tabs a{display:inline-block;border-radius:8px;font-size:14px;text-decoration:none;padding:10px 14px;border:1px solid #bfcdcb}
.btn,.tabs a[aria-current=true]{background:#164d60;color:white;border-color:#164d60}.btn:hover,.tabs a:hover{text-decoration:underline}
.formulas{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px;margin:20px 0}
.formula{padding:22px}.formula p{font-size:15px}.formula small{color:#417264;display:block;margin-bottom:6px}
.eq{padding:15px 8px;background:#eef5f0;font:21px/1.9 Georgia,serif;text-align:center;margin:14px 0;border-radius:9px;color:#113c40}
.eq sub,.eq sup{font-size:65%}.eq span{white-space:nowrap;display:inline-block}
.wide{grid-column:1/-1}.wide .eq{font-size:clamp(19px,3vw,28px);background:#113c40;color:#fff}
.note{border-left:3px solid #527f74;padding-left:15px;font-size:15px}
.tabs{margin:20px 0 14px;gap:7px}.reader .bar{padding:22px}.reader h3{max-width:65ch;font:normal 23px Georgia}
.reader p{font-size:14px;margin-top:6px}.reader .guide{margin:0;padding:0 22px 18px}iframe{display:block;border:0;width:100%;height:85vh;min-height:460px;background:#e3ebe6}
.help{margin-top:12px;font-size:14px}
@media(max-width:850px){.fig,.formulas{grid-template-columns:minmax(0,1fr)}.map{padding:20px}.mesh{max-width:550px;width:100%;align-self:center}}
@media(max-width:540px){main,header{padding-inline:14px}section{margin:24px 0}.map,.inputs,.formula,.reader .bar{padding:16px}.mesh{gap:5px}.mesh a{font-size:12px}.eq{font-size:18px}.tabs a{font-size:13px;padding:9px}.hub{width:112px;height:112px}}
</style>
<header><b>Old Boyz Club</b><nav><a href="?">Board cards</a><a href="<?=$link($choice,$id)?>">Board network</a><a href="?stats=1">Stats</a><a href="#paper">Read the paper ↓</a></nav></header>
<main>
<section>
<h1>How PageRank works</h1>
<p class="lead">Board service gives each person a starting share. Directors pass part of that share to the people they served with. Each round includes what their colleagues received in the previous round.</p>
<div class="fig">
<div class="map">
<div><small>Selected director · Rank <?=$score['place']?> of <?=count($people)?></small><h2><?=e($person['name'])?></h2></div>
<div class="mesh">
<svg viewBox="0 0 500 410" aria-label="Points passed in each direction during the final PageRank round" role="img">
<defs>
<?php foreach (['#c7f1ae','#ffcf95'] as $dir=>$colour): ?>
<marker id="tip<?=$dir?>" markerWidth="8" markerHeight="8" refX="7" refY="4" orient="auto"><path d="M0 0 L8 4 L0 8 Z" fill="<?=$colour?>"/></marker>
<?php endforeach ?>
</defs>
<?php
// Each pair uses two lanes. Label the amount credited to the receiving node.
foreach ([
    [0,1, [[178,103,62,301],[125,301,237,103]]],
    [2,0, [[438,301,322,103],[263,103,375,301]]],
    [1,2, [[179,331,321,331],[321,383,179,383]]],
] as [$a,$b,$lanes]):
    if (!isset($nodes[$b],$nodes[$a],$graph['edges'][$nodes[$a]][$nodes[$b]])) continue;
    foreach ($lanes as $dir=>[$x1,$y1,$x2,$y2]):
        $from = $nodes[$dir ? $b : $a];
        $to = $nodes[$dir ? $a : $b];
        $value = number_format($scores[$to]['incoming'][$from],2);
        $colour = $dir ? '#ffcf95' : '#c7f1ae';
        $x = ($x1+$x2)/2; $y = ($y1+$y2)/2;
?>
<g class="lane">
<title><?=e($people[$from]['name'])?> to <?=e($people[$to]['name'])?> · <?=$value?> points</title>
<line x1="<?=$x1?>" y1="<?=$y1?>" x2="<?=$x2?>" y2="<?=$y2?>" stroke="<?=$colour?>" stroke-width="3" marker-end="url(#tip<?=$dir?>)"/>
<rect x="<?=$x-32?>" y="<?=$y-16?>" width="64" height="32" rx="10" fill="#113c40" stroke="<?=$colour?>"/>
<text x="<?=$x?>" y="<?=$y+7?>" fill="<?=$colour?>" font-size="19" font-weight="600" text-anchor="middle"><?=$value?></text>
</g>
<?php endforeach; endforeach ?>
</svg>
<?php foreach ($nodes as $n=>$node): ?>
<a class="node n<?=$n?>" href="<?=$method($node,$paper)?>"><?=e($people[$node]['name'])?><b><?=number_format($scores[$node]['score'],1)?></b></a>
<?php endforeach ?>
</div>
<div><small>Service <?=number_format($score['service'],1)?> · Network <?=number_format($score['network'],1)?></small>
<p>Each arrow shows points sent to the person it points to. The boxes show overall scores. Select a colleague to explore their links. This sample shows <?=count($nodes)-1?> of <?=count($incoming)?> colleagues, with shared ties where available.</p></div>
</div>
<div class="inputs"><small>Applied weights</small>
<dl><dt>Network share <b>d = <?=$weights['flow']?>%</b></dt><dd>How much of each round comes from colleagues. The remaining <?=round(100-$weights['flow'],2)?>% comes from service.</dd>
<dt>Tenure bonus <b>t = <?=$weights['tenure']?>%</b></dt><dd>Rewards consecutive years on one board. A break resets the count.</dd>
<dt>CEO transition <b>c = <?=$weights['ceo']?>%</b></dt><dd>Recognises a documented change from director to CEO once, in the year of the move.</dd>
<dt>Repeat ties <b>r = <?=$weights['repeat']?>%</b></dt><dd>Each additional shared company strengthens the link between two people.</dd>
<dt>Company weight <b>w<sub>b</sub></b></dt><dd>Scales service at company b. These multipliers reflect your assumptions about company importance.</dd></dl>
<div class="key"><?php foreach ($companies as $code=>$company): ?><span title="<?=e($company)?>"><?=e($code)?> <?=$weights['w'][$code]?>×</span><?php endforeach ?></div>
<p class="help"><a href="<?=$link($choice,$id)?>#weights">Adjust weights in the network ↗</a></p></div>
</div>
</section>
<section id="math">
<h2>From service to a score</h2>
<p class="lead">Compare the original equation with our five steps below. Percentages enter the equations as decimals.</p>
<div class="formulas">
<div class="formula wide">
<small>Reference · 1998 Google paper, section 2.1.1</small><h3>How did a web page earn rank?</h3>
<div class="eq"><span>PR(A) = (1 − d)</span> <span>+ d ∑<sub>T → A</sub> PR(T) / C(T)</span></div>
<p>Each page <i>T</i> linking to page <i>A</i> divides its rank among its <i>C(T)</i> outgoing links. The paper gives each page the same starting term, 1 − <i>d</i>. In step 3 we use shares that sum to one and direct the restart term according to service. We also account for people without links.</p>
</div>
<div class="formula">
<small>01 · Starting share</small><h3>What service has been recorded?</h3>
<div class="eq"><span>S<sub>i</sub> = ∑<sub>b,y</sub> w<sub>b</sub></span> <span>(1 + t min(k<sub>iby</sub>, 9) + c I<sub>iby</sub>)</span><br>
<span>p<sub>i</sub> = S<sub>i</sub> / ∑<sub>j</sub> S<sub>j</sub></span></div>
<p>For director <i>i</i>, count each company <i>b</i> and calendar year <i>y</i> of service once. <i>k</i> counts preceding consecutive years there. <i>I</i> is 1 for a verified CEO transition and 0 otherwise. Divide service points <i>S</i> by everyone’s total to obtain starting share <i>p</i>.</p>
<p class="help"><b><?=number_format($score['points'],2)?> / <?=number_format($priorSum,2)?> ≈ <?=number_format(100*$score['points']/$priorSum,3)?>%</b> for <?=e($person['name'])?>.</p>
</div>
<div class="formula">
<small>02 · Link strength</small><h3>Who shares each director’s score?</h3>
<div class="eq"><span>L<sub>ji</sub> = 1 + r (m<sub>ji</sub> − 1)</span><br>
<span>P<sub>ji</sub> = L<sub>ji</sub> / ∑<sub>h</sub> L<sub>jh</sub></span></div>
<p>For each connected pair, <i>m</i> counts distinct companies where <i>j</i> and <i>i</i> appeared on the same roster. Divide link strength <i>L</i> by the sum over all colleagues <i>h</i> of <i>j</i>. This gives the fraction <i>P</i> sent to <i>i</i>. Unconnected pairs and self-links have zero weight.</p>
<p class="help">At this setting, one shared company gives <b>1</b> unit of link strength and two give <b><?=round(1+$weights['repeat']/100,4)?></b>.</p>
</div>
<div class="formula wide">
<small>03 · Personalized PageRank</small><h3>How does influence travel back?</h3>
<div class="eq"><span>R<sub>i</sub><sup>(n+1)</sup> =</span> <span>(1 − d + d D<sup>(n)</sup>) p<sub>i</sub></span> <span>+ d ∑<sub>j</sub> P<sub>ji</sub> R<sub>j</sub><sup>(n)</sup></span></div>
<p>Start with <i>R</i><sup>(0)</sup> = <i>p</i>. In round <i>n</i>, each colleague’s current share <i>R</i> contributes to the next round through <i>P</i>. The damping factor <i>d</i> is <?=round($d,4)?> here. <i>D</i> is the total share of people with no links. We return that share through <i>p</i> so the total stays at 1.</p>
</div>
<div class="formula"><small>04 · Convergence</small><h3>When do we stop?</h3>
<div class="eq">∑<sub>i</sub> |R<sub>i</sub><sup>(n+1)</sup> − R<sub>i</sub><sup>(n)</sup>| &lt; 10<sup>−11</sup></div>
<p>The calculation stops when the absolute changes across everyone sum to less than this threshold, or after 200 rounds. This scenario took <b><?=$score['iterations']?> rounds</b>.</p></div>
<div class="formula"><small>05 · Display</small><h3>Why does the leader score 100?</h3>
<div class="eq">Score<sub>i</sub> = 100 R<sub>i</sub> / max<sub>j</sub> R<sub>j</sub></div>
<p>Divide each final share by the largest. The selected share of <?=number_format($score['mass']*100,3)?>% becomes <b><?=number_format($score['score'],1)?> out of 100</b>. Equal scores at one decimal place share a rank.</p></div>
</div>
<p class="note"><strong>Comparing with the paper.</strong> Web links have a direction. Here, a shared roster connects people both ways, and each person divides their share among different colleagues. We use service as the restart distribution. Our default damping is 35%, while the 1998 search-engine paper describes 85% as typical. Age is excluded. Coverage gaps and related boards can affect every score.</p>
</section>
<section id="paper">
<h2>Read the original research</h2>
<div class="tabs">
<a href="<?=$method($id,'rank')?>#paper" aria-current="<?=$paper==='rank'?'true':'false'?>">PageRank report</a>
<a href="<?=$method($id,'anatomy')?>#paper" aria-current="<?=$paper==='anatomy'?'true':'false'?>">1998 Google paper</a>
</div>
<div class="reader">
<div class="bar"><div><h3><?=e($title)?></h3><p><?=e($authors)?><br><?=e($publication)?></p></div>
<a class="btn" href="<?=e($pdf)?>" target="_blank" rel="noopener noreferrer">Open PDF ↗</a></div>
<p class="guide"><?=$paper==='rank'?'Start on pages 4–6 for the rank source, random surfer model, computation and dangling links.':'See section 2.1.1 for the original formula and the choice of damping factor.'?> If the viewer is unavailable, use Open PDF.</p>
<iframe title="<?=e($title)?> PDF viewer" referrerpolicy="no-referrer" src="<?=e($pdf)?>#view=FitH&amp;zoom=page-width"></iframe>
</div>
<p class="help"><a href="#math">Back to the equations ↑</a> &nbsp; · &nbsp; <a href="<?=$link($choice,$id)?>">Return to the selected profile</a></p>
</section>
</main></html>
<?php
        return;
    }
?>
<!doctype html><html lang="en-AU"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?=e($person['name'])?> · Board network</title>
<style<?=isset($styleNonce) ? ' nonce="'.e($styleNonce).'"' : ''?>>
*{box-sizing:border-box}body{background:#f6f5ef;color:#192f35;font:15px/1.5 system-ui;margin:0 auto;max-width:1280px;padding:24px}
header,a.line,.facts,.years,.links{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
header,a.line{justify-content:space-between}a{color:#164d60;text-underline-offset:3px}h1,h2{font:normal 44px Georgia;letter-spacing:-1px;margin:24px 0 12px}h2{font-size:32px;margin:0 0 8px}
main{display:grid;grid-template-columns:1fr 1.1fr 2fr;gap:14px}
nav,article{border:1px solid #d7dcd6;border-radius:15px;background:white;padding:16px;min-width:0}
nav{align-self:start;max-height:72vh;overflow:auto}
h3{font:600 12px monospace;letter-spacing:1px;text-transform:uppercase;margin:4px 8px 12px;color:#51646a}
a.line{flex-wrap:nowrap;padding:11px 9px;text-decoration:none;border-radius:9px;font-size:14px}
a.line:hover,.links a:hover{background:#eef3f4}a[aria-current=true],a[aria-current=true]:hover{background:#164d60;color:white}
article{padding:24px}.facts{margin:12px 0;color:#52656b}.years{margin:18px 0}.years span,.links a{font-size:13px;border-radius:7px;background:#e2f3ef;padding:6px 10px}
.links a{background:#f3f2ed;text-decoration:none}section{border-top:1px solid #d7dcd6;padding:16px 0}p{color:#52656b;margin:6px 0 14px;font-size:14px}
footer{margin-top:16px;color:#52656b;font-size:13px}
@media(max-width:950px){main{grid-template-columns:1fr 1fr}article{grid-column:1/-1}nav{max-height:290px}}
@media(max-width:540px){body{padding:12px}main{gap:6px}nav{padding:4px}h3{font-size:10px}a.line{font-size:12px;padding:8px 4px}article{padding:16px}}
.intro,.score,.controls,.split,.year{display:flex;align-items:center;gap:12px;flex-wrap:wrap}
.intro,.score{justify-content:space-between}.intro{margin:26px 0 20px}h1{margin:0}.intro p{margin-bottom:0}
aside{background:#e4eeea;border-radius:14px;padding:16px 20px;margin-bottom:16px}
.controls{align-items:end;gap:12px 22px}.controls a{padding-bottom:10px}
label{display:grid;gap:4px;color:#30525a;font-size:13px;font-weight:600}
input,button{border:1px solid #93aaa9;border-radius:8px;background:white;padding:10px;font:inherit;color:#172d34;width:100%;min-width:0}
input{font-size:16px}button{width:auto;background:#164d60;color:white;padding:10px 22px;cursor:pointer}
button:hover{background:#0f3846}summary{cursor:pointer;color:#164d60;font-weight:600;font-size:14px}
details{margin-top:12px}.multipliers-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:12px}
.multipliers-grid label{display:flex;align-items:center;justify-content:space-between;gap:10px}
.multipliers-grid input{width:74px;flex:none}.adjust{color:#52656b;font-size:14px}
.peer{display:flex;justify-content:space-between;gap:12px;padding:7px 0;border-bottom:1px solid #d9e3dd;font-variant-numeric:tabular-nums}.peer span{flex:none}
#appointments form{display:grid;gap:10px;padding:12px;background:#edf5f3;border-radius:10px}#appointments select{padding:10px;background:white;border:1px solid #93aaa9;border-radius:8px;font-size:16px}.promotion{background:#edf5f3;border-left:3px solid #468174;padding:12px;border-radius:6px;color:#24453a}
.controls label{flex:1;min-width:145px}
.score strong{font:normal 40px Georgia;color:#164d60}small{color:#416065;font:600 12px monospace}
.split,.year{font-variant-numeric:tabular-nums;font-size:14px}.split span{border-radius:6px;padding:6px 12px;background:#e0efeb}
.split span+span{background:#f1e6ee}.year{border-bottom:1px solid #d9e3dd;padding:8px 0}
.points{margin-bottom:18px}.warning{background:#ffefd3;padding:10px;border-radius:8px}
a.line b{font-variant-numeric:tabular-nums}main{grid-template-columns:1fr 1.16fr 2fr}
@media(max-width:950px){main{grid-template-columns:1fr 1fr}.multipliers-grid{grid-template-columns:1fr 1fr}}
@media(max-width:640px){.multipliers-grid{grid-template-columns:1fr}.controls{display:grid;grid-template-columns:1fr 1fr;gap:10px}.controls label{min-width:0}.controls a{padding:0}.controls button{padding:11px 6px}.intro{margin:12px 0}aside{padding:12px}.score strong{font-size:32px}}
</style>
<header><strong>Old Boyz Club</strong><a href="?method=1&amp;<?=e(http_build_query(['company'=>$choice,'person'=>$id]+$scenario))?>">How PageRank works</a><a href="?stats=1">Stats</a><a href="?">Board cards ↗</a></header>
<div class="intro"><div><h1>Board network</h1>
<p><?=count($companies)?> companies · <?=count($people)?> people · 2024 reports and dated snapshots · Partial coverage</p></div>
<span class="adjust">Highest score = 100 · Scores rescale on each run</span></div>
<aside id="weights">
<form method="get">
<input type="hidden" name="network" value="1"><input type="hidden" name="company" value="<?=e($choice)?>"><input type="hidden" name="person" value="<?=e($id)?>">
<div class="controls">
<label>Network share (%)<input name="flow" type="number" required step="any" min="0" max="85" value="<?=$weights['flow']?>"></label>
<label>Tenure bonus (%)<input name="tenure" type="number" required step="any" min="0" max="50" value="<?=$weights['tenure']?>"></label>
<label>CEO transition (%)<input name="ceo" type="number" required step="any" min="0" max="200" value="<?=$weights['ceo']?>"></label>
<label>Repeat ties (%)<input name="repeat" type="number" required step="any" min="0" max="300" value="<?=$weights['repeat']?>"></label>
<button>Recalculate</button><a href="<?=$link($choice,$id,true)?>">Reset</a>
</div>
<details class="multipliers" <?=$scenario ? 'open' : ''?>>
<summary>Company weights · <?=$weights['w'] != $defaults['w'] ? 'Custom scenario' : 'All equal at 1×'?></summary>
<p>Set 0.25× to 5× per company. These are your assumptions about relative importance. We have no comparable historical market values for this sample.</p>
<div class="multipliers-grid">
<?php foreach ($companies as $code => $company): ?>
<label><?=e($company)?> <input type="number" required step="any" name="w[<?=e($code)?>]" min="0.25" max="5" value="<?=$weights['w'][$code]?>"></label>
<?php endforeach ?></div></details>
</form>
<details><summary>How the score works</summary>
<p><a href="?<?=e(http_build_query($classic))?>">Try the classic 85% PageRank damping factor</a> with your applied weights. The default here is 35% to give more weight to documented service.</p>
<p>Each calendar year on a board earns its company weight. The tenure bonus adds a percentage of that weight for each consecutive prior year on the same board, capped at nine increases. A break resets it. With a 10% bonus, three years at 1× earn 1 + 1.1 + 1.2 points.</p>
<p>A verified move from director to CEO at the same company earns a one-time bonus in the appointment year. At 50%, a 1× company adds 0.5 service points before ranking. Set this to 0 to remove the bonus. Simultaneous appointments and uncertain sequences earn no bonus.</p>
<p>Personalized PageRank starts with everyone’s share of weighted service points, including CEO transitions. At each step, a director passes the network share of their score to colleagues, divided by link weight. The rest comes from service. A colleague’s score can flow back through other directors and affect the original person again.</p>
<p>Network share controls how much score flows between fellow directors at each step. A pair gets one link for their first shared company and the repeat percentage for each additional company. Set network share to zero for service alone. Scores settle after <?=$score['iterations']?> iterations in this scenario.</p>
<p>The top score is 100. Company filters keep the global ranking. Bookmark the URL after recalculating to retain your weights. Scores reflect the records available and cannot establish personal power or favouritism.</p>
</details>
</aside>
<main>
<nav aria-label="Companies"><h3>Companies</h3>
<a class="line" href="<?=$link()?>" aria-current="<?=$choice===''?'true':'false'?>">All companies <b><?=count($people)?></b></a>
<?php foreach ($companies as $code => $company): ?>
<a class="line" href="<?=$link($code)?>" aria-current="<?=$choice===$code?'true':'false'?>"><?=e($company)?> <b><?=count($graph['members'][$code])?></b></a>
<?php endforeach ?></nav>
<nav aria-label="People"><h3>People · score</h3>
<?php foreach ($ids as $key): ?>
<a class="line" href="<?=$link($choice,$key)?>#profile" aria-current="<?=$id===$key?'true':'false'?>"><span><?=e($people[$key]['name'])?></span> <b><?=number_format($scores[$key]['score'],1)?></b></a>
<?php endforeach ?></nav>
<article id="profile">
<div class="score"><div><small>RANK <?=$score['place']?> OF <?=count($people)?></small><h2><?=e($person['name'])?></h2></div><strong><?=number_format($score['score'],1)?></strong></div>
<div class="split"><span>Service <b><?=number_format($score['service'],1)?></b></span><span>Network <b><?=number_format($score['network'],1)?></b></span></div>
<details class="contributions"><summary>Network contributions · <?=$score['iterations']?> iterations</summary>
<p>Each row shows points received from a colleague and points passed back in the final calculation. Received points add up to the network component before rounding.</p>
<?php foreach ($incoming as $peer => $amount): ?>
<div class="peer"><a href="<?=$link('', $peer)?>#profile"><?=e($people[$peer]['name'])?></a><span>In <?=number_format($amount,2)?> · Out <?=number_format($scores[$peer]['incoming'][$id],2)?></span></div>
<?php endforeach ?>
<?php if (!$incoming): ?><p>No shared board records.</p><?php endif ?>
</details>
<?php if ($scenario): ?><p>Default rank <?=$baseline[$id]['place']?> · Default score <?=number_format($baseline[$id]['score'],1)?> · Rank and score can move in different directions as the leader changes.</p><?php endif ?>
<div class="facts"><?=count($person['years'])?> calendar <?=count($person['years'])===1?'year':'years'?> · <?=$boardCount?> board<?=$boardCount===1?'':'s'?> · <?=count($peers)?> fellow directors</div>
<p><?=array_sum(array_map('count', $person['years']))?> board-years · <?=count($repeated)?> repeated connections across companies</p>
<?php if (empty($person['seats'][0]['appointed'])): ?><p class="warning">Snapshot only. The appointment date is unknown, so only the observation year counts.</p><?php endif ?>
<details id="appointments" <?=isset($_GET['saved']) || isset($_GET['review'])?'open':''?>>
<summary>Appointee gender · <?=count($person['seats'])?> seat records</summary>
<?php if (isset($_GET['saved'])): ?><p role="status">Review saved.</p><?php endif ?>
<p>Record only what a public source explicitly states for this appointee. Leave uncertain records unreported. This field has no effect on PageRank.</p>
<?php foreach (appointmentRows($graph,$reviews) as $key=>$row): if ($row['id']!==(string)$id) continue; ?>
<p><b><?=e($row['company'])?></b> · <?=e($row['date'] ?: 'Start unknown')?> · <?=GENDER_LABELS[$row['gender']]?>
<?php if ($row['source']): ?><a href="<?=e($row['source'])?>" rel="noreferrer" target="_blank">Evidence ↗</a><?php endif ?></p>
<?php if ($hosted): ?>
<form method="post">
<input type="hidden" name="csrf" value="<?=e($pinAccess['csrf'])?>">
<input type="hidden" name="appointment" value="<?=$key?>">
<label>Reported gender<select name="gender">
<?php foreach (GENDER_LABELS as $category=>$label): ?><option value="<?=$category?>" <?=$category===$row['gender']?'selected':''?>><?=$label?></option><?php endforeach ?>
</select></label>
<label>Public HTTPS source · required for a reported value<input type="url" name="source" placeholder="https://" maxlength="1500" value="<?=e($row['source'])?>"></label>
<button>Save review</button>
</form>
<?php endif; endforeach ?>
<p><a href="?stats=1#appointments">View appointment totals →</a></p>
</details>
<?php if (!empty($person['ages'])): ?>
<details class="age"><summary>Reported age · <?=count($person['ages'])?> source record<?=count($person['ages'])===1?'':'s'?></summary>
<?php foreach ($person['ages'] as $age): ?>
<p><strong>Age <?=$age['age']?> · <?=$age['year'] ?? 'Year unknown'?></strong> · <?=e(['report'=>'Annual report','ceo_appointment'=>'At CEO appointment','board_appointment'=>'At board appointment'][$age['event']])?><br>
<?php if ($age['year'] !== null): ?>Possible birth years <?=$age['birth_min']?>–<?=$age['birth_max']?> · <?php endif ?> <a href="<?=e($age['source'])?>"><?=e($age['company'])?> ↗</a><br>“<?=e($age['quote'])?>”</p>
<?php endforeach ?>
<p>Age is excluded from the ranking. Education dates require separate evidence.</p></details>
<?php endif ?>
<?php foreach ($person['promotions'] ?? [] as $code => $event): ?>
<p class="promotion"><strong>Director to CEO · <?=e($companies[$code])?></strong><br>
Director from <?=e($event['appointed'])?> → CEO from <?=e($event['ceo'])?><br>
+<?=number_format($score['awards'][$code],2)?> service points in <?=$event['year']?> · <a href="<?=e($event['source'])?>">Appointment evidence ↗</a></p>
<?php endforeach ?>
<details class="points"><summary><?=number_format($score['points'],2)?> weighted service points · View by year</summary>
<?php foreach ($score['years'] as $year => $seats): ?>
<div class="year"><b><?=$year?></b> <?php foreach ($seats as $code => $points): ?><span><?=e($companies[$code])?> +<?=number_format($points,2)?></span><?php endforeach ?></div>
<?php endforeach ?>
<p>Service points set the initial share before network calculations and scaling.</p></details>
<?php foreach ($person['seats'] as $seat): ?>
<section><strong><?=e($seat['company'])?></strong> · <?=e($seat['role'])?>
<p><?=$seat['appointed'] ? 'Appointed '.e($seat['appointed']).' · Listed in ' : 'Start unknown · Observed on '?><a href="<?=e($seat['source'])?>"><?=e($seat['roster'])?> ↗</a>
<?php if ($seat['note']): ?><br><?=e($seat['note'])?><?php endif ?></p>
<div class="links">
<?php foreach ($graph['rosters'][$seat['code']][$seat['roster']] as $peer => $_): if ($peer === $id) continue; ?>
<a href="<?=$link($seat['code'],$peer)?>#profile"><?=e($people[$peer]['name'])?><?=isset($repeated[$peer])?' · '.count($repeated[$peer]).' boards':''?></a>
<?php endforeach ?></div></section>
<?php endforeach ?>
</article></main>
<footer>Macquarie Group coverage includes only shared directors named in the Bank report. The two entities count separately. Partial calendar years count once per board from the reported appointment through the roster year. Company secretaries without a board seat are excluded. Names link only when a roster shows co-service. Cross-company identities require verification. Coverage is incomplete.</footer>
</html>
<?php
    return;
}
if (!isset($_GET['archive'])):
if ($hosted) header("Content-Security-Policy: default-src 'none'; style-src 'nonce-$styleNonce'; script-src 'nonce-$styleNonce'; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
?>
<!doctype html>
<html lang="en-AU">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Board cards · Old Boyz Club</title>
<style<?=isset($styleNonce) ? ' nonce="'.e($styleNonce).'"' : ''?>>
#activity{padding:18px;background:#e2efea;border-radius:12px;margin:0 0 22px}#activity ol{padding-left:22px;font-size:14px;margin-bottom:0}#activity progress{width:100%;accent-color:#165955}
*{box-sizing:border-box}body{margin:0;color:#192f35;background:#f6f5ef;font:16px/1.45 system-ui}
header,main{max-width:1130px;margin:auto;padding:0 24px}
header,nav,.intro,.foot,.row,.line,.actions{display:flex;justify-content:space-between;align-items:center;gap:14px;flex-wrap:wrap}
header{padding-block:21px;border-bottom:1px solid #cdd3ca}header b{font:700 21px Georgia;letter-spacing:-.7px}
a{color:inherit;text-underline-offset:4px}nav,.actions,.foot,button,summary{font-size:14px}
nav a{text-decoration:none}nav a:hover{text-decoration:underline}
.intro{margin:40px 0 26px}h1,h2,p{margin:0}h1{font:normal clamp(40px,5vw,62px)/1.1 Georgia;letter-spacing:-2px}
p{color:#546468;margin-top:9px}.grid{display:grid;grid-template-columns:1fr 1fr;gap:24px}
article{background:white;box-shadow:0 5px 18px #14323109;border-radius:18px;border:1px solid #d6dad1;overflow:hidden;display:flex;flex-direction:column;--ink:#164d60;--accent:#adede9}
article+article{--ink:#57364e;--accent:#ffcf98}
.top{background:var(--ink);color:white;position:relative;overflow:hidden;padding:23px 26px}
svg{position:absolute;right:0;bottom:0;color:var(--accent);width:38%;opacity:.55}
small{font:600 12px ui-monospace,monospace;text-transform:uppercase;letter-spacing:1px}
.top small{color:var(--accent)}h2{font:normal 36px Georgia;letter-spacing:-1px;margin-top:20px;position:relative}
.list{padding:8px 24px 14px;flex:1}.row{gap:2px 16px;min-height:50px;border-bottom:1px solid #edf0ed;padding:9px 0}
.row:last-child{border:0}.row b{font-weight:560;font-size:15px}.row span{color:#53636a;font-size:13px}
.row:first-child span{background:#ecf1e6;color:#315349;border-radius:6px;padding:3px 8px}
.foot{margin:0 24px;padding:16px 0;border-top:1px solid #d6dad1;font-size:13px;color:#43565b}
button,summary{border:1px solid #c5ccc6;background:white;color:#192f35;border-radius:9px;padding:10px 15px;cursor:pointer;font-weight:600}
summary{display:inline-block}button:hover,summary:hover{background:#e6ece5}
details{margin:0 24px 14px}details[open]~.list{display:none}details[open]{flex:1}
details:not([open]){order:2}.foot{order:3}details[open] summary{margin-top:20px}
details[open] .more,details:not([open]) .back{display:none}
details p{margin:18px 0}code{overflow-wrap:anywhere;font-size:12px}
main>p{margin-bottom:30px}aside{font-size:14px;margin:22px 0 50px;color:#53636a}
@media(max-width:825px){.grid{grid-template-columns:1fr}.intro{margin:24px 0}header,main{padding-inline:14px}.row{min-height:48px}.top{padding:20px}h2{font-size:31px}.list{padding-inline:18px}}
</style>
<header><b>Old Boyz Club</b><nav><a href="?network=1">Board network</a><a href="?method=1">How PageRank works</a><a href="?archive=1">2024 archive</a><a href="?stats=1">Stats</a>
<?php if ($hosted): ?><a href="?installer=1">Updates</a><a href="?pin=manage">Lock</a><?php endif ?>
</nav></header>
<main>
<div class="intro"><div><h1>Board cards</h1><p>Australia &nbsp; / &nbsp; <?=count($boards)?> companies &nbsp; / &nbsp; <?=array_sum(array_map('count',array_column($boards,'directors')))?> board seats</p></div>
<?php if ($hosted): ?><form id="refresh" method="post"><input type="hidden" name="refresh" value="<?=e($pinAccess['csrf'])?>"><button>↻ Refresh boards</button></form><?php endif ?>
</div>
<?php if ($hosted): ?>
<section id="activity" <?=$notice ? '' : 'hidden'?>>
<strong role="status"><?=e($notice)?></strong> <span></span>
<progress max="5" value="0" hidden aria-label="Refresh progress"></progress>
<ol><?php foreach ($steps as $step): ?><li><?=e($step)?></li><?php endforeach ?></ol>
</section>
<script nonce="<?=e($styleNonce)?>">
const form = document.querySelector('#refresh'), log = document.querySelector('#activity');
if (window.fetch && window.ReadableStream && window.TextDecoder) form.onsubmit = async event => {
    event.preventDefault();
    const button = form.querySelector('button'), bar = log.querySelector('progress');
    if (button.disabled) return;
    button.disabled = true;
    const text = log.querySelector('strong'), clock = log.querySelector('span'), list = log.querySelector('ol');
    list.replaceChildren();
    log.hidden = bar.hidden = false;
    bar.value = 0;
    text.textContent = 'Starting refresh…';
    const start = Date.now();
    const timer = setInterval(()=>clock.textContent = ' · '+Math.floor((Date.now()-start)/1000)+'s elapsed',1000);
    try {
        const response = await fetch('?progress=1',{method:'POST',body:new FormData(form)});
        if (!response.headers.get('content-type')?.includes('application/x-ndjson')) {
            text.textContent = 'Refresh unavailable. Reload to check your PIN session and saved boards.';
            return;
        }
        const reader = response.body.getReader(), decoder = new TextDecoder();
        let buffer = '';
        while (true) {
            const part = await reader.read();
            if (part.done) throw Error();
            buffer += decoder.decode(part.value,{stream:true});
            const lines = buffer.split('\n');
            buffer = lines.pop();
            for (const line of lines) {
                const update = JSON.parse(line);
                if (update.notice) {
                    text.textContent = update.notice;
                    if (update.ok) { bar.value = 5; location.replace(location.pathname); }
                    return;
                }
                bar.value = update.step-1;
                text.textContent = update.step+' of 5 · '+update.label;
                if (list.children.length < update.step) list.append(document.createElement('li'));
                list.lastElementChild.textContent = update.label;
            }
        }
    } catch {
        text.textContent = 'Progress interrupted. Reload to check the saved result before retrying.';
    } finally {
        clearInterval(timer);
        button.disabled = false;
        bar.hidden = true;
    }
};
</script>
<?php endif ?>

<div class="grid">
<?php foreach ($boards as $ticker => $board):
    $steel = $ticker === 'BSL';
    $checked = gmdate('j M Y', strtotime($board['checked']));
?>
<article>
<div class="top">
<svg viewBox="0 0 180 120" fill="none" stroke="currentColor" aria-hidden="true">
<?php for ($i=0;$i<13;$i++): ?>
<path transform="translate(<?=$i*5?> <?=$i*2?>)" d="<?=$steel ? 'M 0 115 L 60 20 L 130 115 M 30 68 H 95' : 'M 0 110 C 40 110 35 25 85 25 S 130 110 185 110'?>"/>
<?php endfor ?>
</svg>
<small>ASX · <?=e($ticker)?> &nbsp; / &nbsp; <?=$steel?'Steel':'Share registry'?></small>
<h2><?=$steel?'BlueScope Steel':'Computershare'?></h2>
</div>
<details>
<summary><span class="more">↻ Flip to sources</span><span class="back">↻ Back to directors</span></summary>
<p><strong><?=e($board['company'])?></strong></p>
<p><a href="<?=e(issuerApi($ticker))?>">ASX company record ↗</a></p>
<p><a href="<?=e(BOARDS[$ticker])?>">Official board document ↗</a></p>
<p>Retrieved <?=e(gmdate('j M Y, H:i',strtotime($board['checked'])))?> UTC</p>
<p>Document SHA-256<br><code><?=e($board['sha256'])?></code></p>
</details>
<div class="list">
<?php foreach ($board['directors'] as $person => $role): ?>
<div class="row"><b><?=e($person)?></b><span><?=e($role)?></span></div>
<?php endforeach ?>
</div>
<div class="foot"><strong><?=count($board['directors'])?> directors</strong><a href="<?=e(BOARDS[$ticker])?>">Checked <?=e($checked)?> ↗</a></div>
</article>
<?php endforeach ?>
</div>
<aside>Each card shows the board listed by the company on the date shown. Membership may have changed since then.</aside>
</main></html>
<?php
return;
endif;
unset($boards);

$path = __DIR__.'/profiles.json';
$profiles = json_decode(file_get_contents(is_file($path) ? $path : __DIR__.'/../snapshot.json'), true, 512, JSON_THROW_ON_ERROR);
$profiles = array_filter($profiles, fn($p) => !isset($p['ticker']) && empty($p['network_only']));
$companies = array_unique(array_column($profiles, 'company'));
$q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$company = $_GET['company'] ?? '';
$visible = array_filter($profiles, fn($p) =>
    (!$company || $company === $p['company']) &&
    stripos(implode(' ', [$p['name'], $p['company'], $p['role'], $p['detail'], $p['snippet'] ?? '']), $q) !== false);

?>
<!doctype html>
<html lang="en-AU">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Old Boyz Club · Board directory</title>
<style<?=isset($styleNonce) ? ' nonce="'.e($styleNonce).'"' : ''?>>
*{box-sizing:border-box}body{margin:0;background:#f6f4ec;color:#152e29;font:16px/1.5 system-ui}
main,header div{max-width:1160px;margin:auto;padding:24px}header{background:#12382f;color:#fff}
header a{color:white}header div,form,footer{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px}
small,header b{font:600 12px monospace;letter-spacing:1px;text-transform:uppercase}
h1,h2{font:normal clamp(42px,6vw,76px)/1.1 Georgia;margin:24px 0 12px;letter-spacing:-.04em}
h2{font-size:31px;margin-top:16px}input,select,button{font:inherit;padding:12px;border:1px solid #869991;border-radius:5px;max-width:100%}
input{flex:1 1 280px}button{background:#19493a;color:white;padding-inline:28px;cursor:pointer}
form{margin:28px 0}section{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,325px),1fr));gap:18px;margin-top:16px}
article{padding:24px;background:white;border-top:3px solid #28725d;display:flex;flex-direction:column}
article small,a{color:#206450}article p{margin:0 0 16px}details{margin:0 0 18px;font-size:15px}summary{cursor:pointer}
footer{margin-top:auto;border-top:1px solid #ddd;padding-top:14px;font-size:14px}a{overflow-wrap:anywhere}
</style>
<header><div><a href="?">← Board cards</a> · <a href="?stats=1">Stats</a><small>Australia &nbsp; / &nbsp; FY 2024</small>
<?php if (defined('OBC_DIRECTORY')): ?>
<a href="?installer=1">Updates</a><a href="?pin=manage">Lock directory</a>
<?php endif ?>
</div></header>
<main>
<h1>Board directory</h1>
Historical appointments from three annual reports. Roles may have changed since publication.
<form><input type="hidden" name="archive" value="1">
<input name="q" value="<?=e($q)?>" aria-label="Search profiles" placeholder="Search by name, company or role">
<select name="company" aria-label="Company"><option value="">All companies</option>
<?php foreach ($companies as $c): ?><option <?=$c === $company ? 'selected' : ''?>><?=e($c)?></option><?php endforeach ?>
</select><button>Search</button><a href="?archive=1">Reset</a>
</form>
<small><?=count($visible)?> of <?=count($profiles)?> profiles</small>
<section>
<?php foreach ($visible as $p): ?>
<article>
<small><?=e($p['company'])?></small>
<h2><?=e($p['name'])?></h2>
<p><?=e($p['role'])?></p>
<p>Appointed <?=e($p['appointed'])?><br><?=e($p['detail'])?></p>
<?php if (isset($p['snippet'])): ?><details><summary>Experience</summary><?=e($p['snippet'])?></details><?php endif ?>
<?php foreach ($p['mentions'] ?? [] as $m): ?>
<details><summary>Possible SEC mention · <?=e($m['filed'])?></summary><?=e($m['excerpt'])?> <a href="<?=e($m['url'])?>">Read filing</a></details>
<?php endforeach ?>
<footer>PDF page <?=(int)$p['page']?><a href="<?=e($p['source'])?>">2024 report ↗</a></footer>
</article>
<?php endforeach ?>
</section>
</main>
</html>
