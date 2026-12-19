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
        CURLOPT_USERAGENT => 'FinancialTies/1.0',
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_ENCODING => '', CURLOPT_WRITEFUNCTION => static function ($handle, $chunk) use (&$body) {
            if (strlen($body) + strlen($chunk) > 5000000) return 0;
            $body .= $chunk;
            return strlen($chunk);
        },
    ]);
    if (PHP_SAPI !== 'cli' && ($why=PilotPace::outsideHours())) throw new RuntimeException($why);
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
    if (isset($item['ticker'],$item['board'])) $boards[$item['ticker']] = $item['board']+['source'=>$item['source']??''];
}
$hosted = defined('OBC_DIRECTORY');
if (PHP_SAPI !== 'cli' && !$hosted && !defined('FT_PUBLIC_HOME')) {
    $root = dirname(__DIR__);
    if (!$_GET && $_SERVER['REQUEST_METHOD']==='GET' && is_file($root.'/index.php')) {
        define('FT_LOCAL_DOOR', true);
        require $root.'/index.php';
        return;
    }
    // Local development serves only public/. Reuse the loader's PIN and lockout logic.
    if (is_file($root.'/loader.php')) {
        define('FT_LOCAL_LIBRARY', true);
        require_once $root.'/loader.php';
        $marker=$root.'/.obc-local-pin.php';
        $public=ObcPin::publicRequest();
        if (!$public || (isset($_COOKIE['obc_pin']) && is_file($marker))) {
            header('Cache-Control: no-store');
            if (!is_file($marker) && !in_array($_SERVER['REMOTE_ADDR'], ['127.0.0.1','::1'], true)) {
                http_response_code(403);
                exit('Set the Workspace PIN locally first.');
            }
            if (!is_dir($root.'/data')) mkdir($root.'/data',0700,true);
            $pinAccess=ObcPin::gate('/', $marker, !empty($_SERVER['HTTPS']), $public);
            if ($pinAccess===null) return;
            if (empty($pinAccess['guest'])) define('FT_LOCAL_AUTH', true);
        }
    } elseif (isset($_GET['workspace']) || isset($_GET['crawler']) || isset($_GET['documents']) || isset($_GET['host']) || isset($_GET['agents']) || isset($_GET['review'])) {
        http_response_code(403);
        exit('Workspace requires the installed loader.');
    }
}
if (defined('OBC_MCP')) {
    AgentGate::serve(isset($home) && is_string($home) ? $home : '');
    return;
}
$styleNonce ??= base64_encode(random_bytes(18));
$usingSaved = false;
$notice = '';
if (($_GET['agents'] ?? '')==='1' && PHP_SAPI !== 'cli') {
    $installed = $hosted && is_string($home ?? null) && is_dir($home);
    $operator = $installed && is_string($pinAccess['csrf'] ?? null) && $pinAccess['csrf'] !== '';
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        if (!$operator || !is_string($_POST['csrf'] ?? null) || !hash_equals($pinAccess['csrf'],$_POST['csrf'])) {
            http_response_code(403);
            exit('Reload Agents and sign in to change access.');
        }
        $action=$_POST['access'] ?? '';
        if (in_array($action,['allow_upload','deny_upload'],true)) {
            try { AgentGate::grantUpload($home,(int)($_POST['agent']??0),$action==='allow_upload'); }
            catch (RuntimeException $e) { http_response_code(422); exit('Check agent settings.'); }
            header('Location: ?agents=1',true,303);
            return;
        }
        if (!in_array($action,['start','stop'],true)) {
            http_response_code(422);
            exit('Choose Start or Stop.');
        }
        AgentGate::setEnabled($home,$action==='start');
        header('Location: ?agents=1',true,303);
        return;
    }
    $entryHost = $_SERVER['HTTP_HOST'] ?? '';
    $entryScript = $_SERVER['SCRIPT_NAME'] ?? '';
    $scheme = !empty($local) && empty($secure) ? 'http://' : 'https://';
    $endpoint = $installed && preg_match('/^(?:[A-Za-z0-9.-]+|\[::1\])(?::\d+)?$/D',$entryHost)
        && preg_match('~^/[A-Za-z0-9_./-]+\.php$~D',$entryScript) ? $scheme.$entryHost.$entryScript.'?mcp=1' : '';
    pageStart('Agents', $styleNonce);
    pageNav('agents');
    agentDashboard($installed?$home:null,$endpoint,$operator?$pinAccess['csrf']:'');
    pageEnd();
    return;
}
if (isset($_GET['host']) && PHP_SAPI !== 'cli') {
    hostReport(isset($home) && is_string($home) ? $home : null, $styleNonce, (isset($pinAccess) && is_array($pinAccess)) ? ($pinAccess['csrf'] ?? null) : null);
    return;
}
if (isset($_GET['crawler']) && PHP_SAPI!=='cli') {
    crawlerPage($hosted ? $home : null,$pinAccess['csrf'] ?? null,$styleNonce);
    return;
}
if ($hosted) {
    $cache = $home.'/boards.json';
    if (is_file($cache)) {
        $cached = ObcInstaller::readJson($cache);
        if (validBoards($cached) && min(array_column($cached,'checked')) > min(array_column($boards,'checked'))) {
            $boards = $cached;
            $usingSaved = true;
        }
    }
    $history = $home.'/last-refresh.json';
    $last = is_file($history) ? ObcInstaller::readJson($history) : [];
    $steps = $last['steps'] ?? [];
    $notice = $last['notice'] ?? '';
    if (PHP_SAPI!=='cli' && $_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['appointment'])) {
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
        if (isset($_POST['report'])) {
            $code = $_POST['report'];
            if (!is_string($code) || !isset(REPORTS[$code])) {
                http_response_code(422);
                exit('Choose a supported report.');
            }
            $steps = [];
            $ok = false;
            try {
                $notice = processReport($home,$code,$snapshot,$progress);
                $ok = true;
            } catch (Throwable $error) {
                error_log('Report import failed: '.$error->getMessage());
                $notice = 'Processing stopped. '.($error instanceof RuntimeException ? $error->getMessage() : 'Check server settings.').
                    ($error->getCode()>=400 ? ' HTTP '.(int)$error->getCode() : '');
            }
            ObcInstaller::jsonFile($home.'/last-report.json',compact('notice','steps')+['time'=>time()]);
            if ($stream) {
                $emit(compact('ok','notice'));
                return;
            }
            header('Location: ?documents=1',true,303);
            return;
        }
        $lock = fopen($home.'/refresh.lock', 'c+');
        $ok = $started = false;
        $currentTask = 'Starting refresh';
        try {
            if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
                $notice = 'A refresh is already running. Reload shortly to see the result.';
            } elseif ($why=PilotPace::outsideHours()) {
                $notice = $why;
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
                $usingSaved = true;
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
                try { ObcInstaller::jsonFile($history,compact('notice','steps','metrics')+['time'=>time()]); }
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
        if (!isset($row['board']) && preg_match('~director|chair~i', $row['role'])) {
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
            $seat($ticker, ['BSL'=>'BlueScope Steel','CPU'=>'Computershare'][$ticker]??$board['company'],
                substr($board['checked'],0,10), hash('sha256', $ticker."\0".$name),
                $name, $role, '', BOARDS[$ticker]??$board['source']);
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
    $weights['w']=[];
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

if (PHP_SAPI==='cli' && defined('OBC_NETWORK_TEST')) return;
$researchHome=$hosted?$home:(defined('FT_PUBLIC_HOME') ? FT_PUBLIC_HOME : dirname(__DIR__).'/data');
$evidenceHome=($hosted || defined('FT_PUBLIC_HOME')) ? $home : null;
$research=new ResearchStore($researchHome,$snapshot,$boards,$evidenceHome);
if (isset($_GET['workspace']) && PHP_SAPI!=='cli') {
    if (!$hosted && !defined('FT_LOCAL_AUTH')) {
        http_response_code(403);
        exit('Sign in to open Workspace.');
    }
    projectProgressPage($research,$hosted ? new Pilot($home) : null,$styleNonce,$pinAccess['csrf']??'');
    return;
}
if (PHP_SAPI==='cli' && ($argv[1]??'')==='--import-research') {
    try {
        $added=$research->ingest(STDIN);
        echo "Imported $added new records.\n";
    } catch (Throwable $error) {
        fwrite(STDERR,'Import rolled back. '.$error->getMessage()."\n");
        exit(1);
    }
    return;
}
if ($hosted && (isset($_GET['network']) || isset($_GET['stats']))) {
    $reviewFile = $home.'/appointment-reviews.json';
    if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['appointment'])) {
        if (!is_string($_POST['csrf'] ?? null) || !hash_equals($pinAccess['csrf'],$_POST['csrf'])) {
            http_response_code(403);
            exit('Reload the profile and try again.');
        }
        $key = $_POST['appointment'];
        $gender = $_POST['gender'] ?? '';
        $source = is_string($_POST['source'] ?? null) ? trim($_POST['source']) : '';
        $row = is_string($key) ? $research->row('SELECT person id FROM seat WHERE appointment=? LIMIT 1',[$key]) : null;
        if (!$row || !is_string($gender) || !isset(GENDER_LABELS[$gender]) ||
            ($gender!=='unknown' && (strlen($source)>1500 || !filter_var($source,FILTER_VALIDATE_URL)
                || parse_url($source,PHP_URL_SCHEME)!=='https' || parse_url($source,PHP_URL_USER)!==null))) {
            http_response_code(422);
            exit('Select a valid appointment and supply a public HTTPS source or choose Unreported. Go back to correct the entry.');
        }
        if ($gender==='unknown') $research->run('DELETE FROM review WHERE appointment=?',[$key]);
        else $research->run('INSERT OR REPLACE INTO review VALUES(?,?,?,?)',[$key,$gender,$source,time()]);
        header('Location: ?'.http_build_query(['network'=>1,'person'=>$row['id'],'saved'=>1]+array_intersect_key($_GET,
            array_flip(['company','w','flow','tenure','ceo','repeat']))).'#appointments',true,303);
        return;
    }
}
// Give all panels on one request the same committed revision.
$research->exec('BEGIN');
if (isset($_GET['suggest'])) {
    header('Content-Type: application/json');
    header('Cache-Control: private, no-store');
    echo json_encode(suggestions($research,paramText('q'),paramText('kind')),JSON_THROW_ON_ERROR);
    return;
}
$destination=array_key_first(array_intersect_key(array_flip(['companies','people','evidence','review','search']),$_GET));
if (!$destination && isset($_GET['q']) && !isset($_GET['archive'])) $destination='search';
if (!$destination && !array_intersect_key($_GET,array_flip(['cards','network','stats','method','documents','archive']))) $destination='home';
if ($destination) {
    researchPage($research,$destination,$styleNonce);
    if ($destination==='home' && $hosted) {
        echo '<details class="sheet"><summary>Issuer snapshot details</summary>';
        foreach ($boards as $ticker=>$board) {
            echo '<p>'.e($ticker).' · Retrieved '.e($board['checked']).' · SHA-256 <code>'.e($board['sha256']).'</code></p>';
        }
        echo '<a href="?cards=1">View issuer board cards →</a></details>';
        refreshButton($pinAccess['csrf'],'Refresh boards');
        activityPanel($styleNonce,$notice,$steps);
    }
    pageEnd();
    return;
}
if (isset($_GET['stats'])) {
    $reports = [];
    foreach ($snapshot as $row) {
        if (isset($row['board'])) continue;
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
        foreach (array_merge([$cache,$history,$reviewFile,$home.'/last-report.json',...(glob($home.'/report-*.json') ?: [])],glob($home.'/source-*.json') ?: []) as $path) {
            if (is_file($path) && !is_link($path)) $cacheBytes += filesize($path);
        }
    }
    $m = $last['metrics'] ?? null;
    $pairs=ResearchRank::pairs($research);
    $storeBytes=filesize($researchHome.'/research.sqlite');
    $metrics=[
        'Companies'=>$research->value("SELECT count(*) FROM entity WHERE kind='company'"),
        'People'=>$research->value("SELECT count(*) FROM entity WHERE kind='person'"),
        'Board observations'=>$research->value('SELECT count(*) FROM seat'),
        'Colleague pairs'=>$pairs,
        'Other relationships'=>$research->value('SELECT count(*) FROM relation'),
    ];
    pageStart('Stats & sources',$styleNonce);
?>

.split,.metrics,.row{display:flex;gap:16px;flex-wrap:wrap;align-items:center}
.row{justify-content:space-between;padding:18px 0;border-bottom:1px solid var(--line);font-size:14px}
h2{margin:0 0 14px}.subnav{margin-bottom:22px}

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
.metrics strong{font-size:28px}.row{gap:4px}thead{position:absolute;clip-path:inset(100%)}tbody,tr,td,th{display:block;width:auto}
th{background:#edf4ed}td:before{display:block;font-weight:bold;content:"Provider"}td+td:before{content:"Our settings"}.breakdown td{display:flex;justify-content:space-between;padding:5px 10px}.breakdown td:before{content:attr(data-label);font-weight:400}}
<?php pageNav('stats'); ?>
<main><h1>Stats &amp; sources</h1>
<div class="subnav"><a href="#appointments">Appointments ↓</a><a href="#documents">Source documents ↓</a><a href="#limits">API limits ↓</a></div>

<div class="metrics">
<?php foreach ($metrics as $label=>$value): ?>
<div><strong><?=number_format($value)?></strong><?=$label?></div>
<?php endforeach ?>
</div>
<p>Each pair counts once across all shared rosters. Live profiles stay separate by issuer until identities are reviewed. Historical coverage is partial.</p>
<div class="split">
<section><h2>Data storage</h2>
<b><?=$bytes($snapshotBytes+$cacheBytes+$storeBytes)?> · active board data</b>
<p><?=$bytes($snapshotBytes)?> release snapshot + <?=$bytes($storeBytes)?> research database<?php if ($hosted): ?> + <?=$bytes($cacheBytes)?> private board cache, extracts, reviews and refresh log<?php endif ?>.</p>
<?php if ($hosted && is_file($home.'/coverage.sqlite')): ?>
<p><a href="?crawler=1">Historical crawler</a> · <?=$bytes(filesize($home.'/coverage.sqlite'))?> private SQLite database, counted separately. Stored attendance observations are indexed separately from manual imports.</p>
<?php endif ?>
<small>Excludes code, old releases, installer files and local imports. The hosted app keeps no permanent PDF copies.</small>
<details><summary>How documents become records</summary>
<p>ASX supplies the company name and ticker. PHP reads the company’s HTML in memory, extracts names and roles and checks the roster before saving both boards together.</p>
<p>The report importer verifies a report’s SHA-256, reads selected pages with Poppler and extracts roles, appointments and short excerpts. Reviewed records enter the JSON snapshot with a source and page. Macquarie is a separately reviewed sample.</p>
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
$totals=$research->run('SELECT gender,count(*) FROM appointments WHERE year IS NOT NULL GROUP BY gender')->fetchAll(PDO::FETCH_KEY_PAIR);
$undated=$research->value('SELECT count(*) FROM appointments WHERE year IS NULL');
?>
<p><b><?=array_sum($totals)?> dated appointments</b> · <?=$undated?> undated seats excluded</p>
<div class="metrics"><?php foreach (GENDER_LABELS as $value=>$label): ?>
<div><strong><?=$totals[$value] ?? 0?></strong><?=$label?></div>
<?php endforeach ?></div>
<p>A director joining two boards counts twice. Repeated reports of the same start count once. Only appointments visible in the sampled rosters are included.</p>
<small>Unreported means no individual source is recorded. A zero can reflect missing evidence. Open a <a href="?network=1&amp;review=1#appointments">director profile</a> to review a source. Gender does not affect ranking.</small>
<?php foreach (['year'=>'Year','code'=>'Company'] as $group=>$heading): ?>
<?php
    $pageKey='group_'.$group;
    [$groups,$more]=windowRows($research,"SELECT $group name,sum(gender='female') female,sum(gender='male') male,
        sum(gender='other') other,sum(gender='unknown') unknown FROM appointments WHERE year IS NOT NULL GROUP BY $group ORDER BY $group",[],$pageKey);
?>
<details class="breakdown" id="<?=$pageKey?>" <?=isset($_GET[$pageKey])?'open':''?>><summary>By <?=strtolower($heading)?></summary>
<table><thead><tr><th><?=$heading?></th><?php foreach (GENDER_LABELS as $label): ?><th><?=$label?></th><?php endforeach ?><th>Total</th></tr></thead>
<tbody><?php foreach ($groups as $counts): $name=$counts["name"]; unset($counts["name"]); ?>
<tr><th scope="row"><?=e((string)$name)?></th>
<?php foreach ($counts as $category=>$count): ?><td data-label="<?=GENDER_LABELS[$category]?>"><?=$count?></td><?php endforeach ?>
<td data-label="Total"><?=array_sum($counts)?></td></tr>
<?php endforeach ?></tbody></table><?php pager($pageKey,$more,$pageKey); ?></details>
<?php endforeach ?>
<details class="breakdown" id="reviewList" <?=isset($_GET['reviewPage'])?'open':''?>><summary>Review individual appointments</summary>
<?php
[$rows,$more]=windowRows($research,"SELECT a.*,p.name FROM appointments a JOIN entity p ON p.kind='person' AND p.id=a.id
    ORDER BY a.year DESC,a.code,a.appointment",[],'reviewPage');
foreach ($rows as $row): ?>
<div class="row"><a href="?network=1&amp;review=1&amp;person=<?=rawurlencode($row['id'])?>#appointments"><?=e($row['name'])?></a>
<span><?=e($row['code'])?> · <?=e($row['date'] ?: 'Undated')?> · <?=GENDER_LABELS[$row['gender']]?></span></div>
<?php endforeach; pager('reviewPage',$more,'reviewList'); ?>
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
<section id="documents"><h2>Bundled source documents</h2><p>Additional evidence is linked on each <a href="?companies=1">company</a> and <a href="?people=1">person</a> profile.</p>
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
<tr><th>PDF mirror</th><td>No confirmed raw file quota.</td><td>Three pinned reports, one PDF job at a time, 80 MB per download, 1 second before each transfer.</td></tr>
<tr><th><a href="https://www.sec.gov/about/developer-resources" rel="noreferrer">SEC EDGAR ↗</a></th><td>10 requests per second per user across machines.</td><td>Optional offline import. One submissions lookup and up to three BHP filings. Wait 1 second before each transfer.</td></tr>
<tr><th><a href="?crawler=1">IOZ / ASX crawler</a></th><td>No confirmed public quota. Check provider terms before running.</td><td><?=10*count(PilotSource::DATES)?> company-years · one transfer per step · 1 s delay · 80 MB per PDF · 450 pages. HTTP 401, 403 or 429 pauses collection for at least 15 minutes.</td></tr>
<tr><th><a href="https://docs.github.com/en/rest/using-the-rest-api/rate-limits-for-the-rest-api" rel="noreferrer">GitHub REST ↗</a></th><td>Typically 60 requests per hour per IP without authentication or 5,000 per hour per authenticated user. Secondary limits apply.</td><td>Installer only. Three calls per release check and usually two more to install. 10 MiB per response.</td></tr>
</tbody></table>
<p><b>Shared web refresh limits</b></p>
<p>One board refresh per installation every 5 minutes. Up to 4 requests per run, spaced at least 1 second apart. Each has a 10 second timeout and a 5 MB decoded size cap. A failure, including HTTP 429, stops the run without automatic retries.</p>
<small>Up to 12 starts and 48 requests per hour before caching. Other installations, command-line imports and CI have separate counters.</small>
</section></main><?php pageEnd(); ?>
</html>
<?php
    return;
}
if (isset($_GET['network']) || isset($_GET['method'])) {
    $db=$research;
    $weights=scenarioWeights($db,$_GET);
    $scenario=($weights==boardWeights([],[]))?[]:$weights;
    ResearchRank::select($db,$weights,(bool)$scenario);
    $peopleCount=$db->value('SELECT count(*) FROM scores');
    $companyCount=$db->value('SELECT count(DISTINCT company) FROM seat');
    if (!$peopleCount) {
        pageStart('Network',$styleNonce);
        pageNav('network');
        echo '<h1>Network</h1><p>No board memberships have been recorded.</p>';
        pageEnd();
        return;
    }
    $choice=(string)$db->value('SELECT company FROM seat WHERE company=? LIMIT 1',[paramText('company')]);
    $population=" FROM scores s JOIN entity p ON p.kind='person' AND p.id=s.person";
    $where=$choice!==''?' WHERE s.person IN (SELECT person FROM seat WHERE company=?)':'';
    $args=$choice!==''?[$choice]:[];
    $order=' ORDER BY s.place,p.name COLLATE NOCASE,p.id';
    [$ranked,$moreRanked]=windowRows($db,'SELECT s.person,p.name,s.score'.$population.$where.$order,$args,'ranks');
    $requested=paramText('person');
    if (!isset($_GET['person']) && $choice==='' && !isset($_GET['method'])) {
        // A multi-board example is a more useful starting point than an isolated node.
        $requested=(string)$db->value('SELECT person FROM term GROUP BY person ORDER BY count(DISTINCT company) DESC,person LIMIT 1');
    }
    $score=$db->row('SELECT s.*,p.name'.$population.$where.($where?' AND':' WHERE').' s.person=?',[...$args,$requested]);
    if (($score===null && $requested!=='') || (paramText('company')!=='' && $choice==='')) {
        pageStart('Board membership unavailable',$styleNonce);
        pageNav('network');
        echo '<h1>Board membership unavailable</h1><p>No board record matches this selection. Search for a name or check the selected ID.</p>';
        echo '<a href="?people=1">Browse people</a> · <a href="?companies=1">Browse companies</a>';
        pageEnd();
        return;
    }
    $score??=$db->row('SELECT s.*,p.name'.$population.$where.$order.' LIMIT 1',$args);
    $id=$score['person'];
    $baseline=$db->row('SELECT place,score FROM baseline WHERE person=?',[$id]);
    [$companies,$moreCompanies]=windowRows($db,"SELECT e.id,e.name,(SELECT count(DISTINCT person) FROM seat WHERE company=e.id) seats
        FROM entity e WHERE kind='company' AND EXISTS(SELECT 1 FROM seat WHERE company=e.id)
        ORDER BY name COLLATE NOCASE,e.id",[],'issuers');
    $firstSeat=$db->row(SEAT_QUERY.' WHERE s.person=? ORDER BY s.first,s.sid LIMIT 1',[$id]);
    $person=['name'=>$score['name'],'seats'=>[$firstSeat]];
    $ages=$db->run(SEAT_QUERY." WHERE s.person=? AND s.ages<>'[]' ORDER BY s.sid",[$id]);
    foreach ($ages as $s) foreach (json_decode($s['ages'],true,32,JSON_THROW_ON_ERROR) as $age) {
        $year=$age['year']??null;
        $person['ages'][]=$age+['year'=>$year,'company'=>$s['company'],'source'=>$s['source'],
            'birth_min'=>$year===null?null:$year-$age['age']-1,'birth_max'=>$year===null?null:$year-$age['age']];
    }
    $facts=$db->row('SELECT count(DISTINCT company) boards,sum(years) years FROM term WHERE person=?',[$id]);
    $calendar=$db->value('WITH RECURSIVE years(yr,finish) AS (SELECT start,finish FROM term WHERE person=?
        UNION SELECT yr+1,finish FROM years WHERE yr<finish) SELECT count(DISTINCT yr) FROM years',[$id]);
    $peerStats=$db->row('SELECT coalesce(sum(c.size-(t.a=t.b)),0) peers,coalesce(sum((t.shared>1)*(c.size-(t.a=t.b))),0) repeated
        FROM tie t JOIN cohort c ON c.id=t.b WHERE t.a=?',[$score['cohort']]);
    [$incoming,$moreIncoming]=contributionRows($db,$id,$weights,isset($_GET['method']));
    $classic = ['network'=>1,'company'=>$choice,'person'=>$id,'flow'=>85] + $weights;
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
        header("Content-Security-Policy: default-src 'none'; style-src 'nonce-$styleNonce'; script-src 'nonce-$styleNonce'; connect-src 'self'; img-src data:; frame-src $pdf; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
        header('Referrer-Policy: no-referrer');
        $method = static fn($who,$paper) => '?'.e(http_build_query(
            ['method'=>1,'person'=>$who,'company'=>$who===$id ? $choice : '','paper'=>$paper]+$scenario));
        $nodes=methodNodes($db,$score,$weights,$incoming);
        $priorSum=$db->value('SELECT sum(points) FROM scores');
        $scale=100/$db->value('SELECT max(mass) FROM scores');
        $d = $weights['flow']/100;
        pageStart('How PageRank works',$styleNonce);
?>
.bar,.key,.tabs{display:flex;align-items:center;gap:14px;flex-wrap:wrap}
.bar{justify-content:space-between}h2,h3,p{margin:0}main>section:first-child{margin-top:0}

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
@media(max-width:540px){section{margin:24px 0}.map,.inputs,.formula,.reader .bar{padding:16px}.mesh{gap:5px}.mesh a{font-size:12px}.eq{font-size:18px}.tabs a{font-size:13px;padding:9px}.hub{width:112px;height:112px}}
<?php pageNav('method',['company'=>$choice,'person'=>$id]+$scenario); ?>

<main>
<section>
<h1>How PageRank works</h1>
<details class="method-note"><summary>From a source record to a score</summary>
<p><a href="<?=e(profileUrl('person',$id))?>"><?=e($person['name'])?></a> appears at <?=e($person['seats'][0]['company'])?> · <?=e(observation($person['seats'][0]))?>. People on the same roster are linked. Each link carries part of the model score in the calculation below.</p>
<p>Cross-company matches require identity review. A common name alone is insufficient. Companies in the same group count separately, and missing observations do not establish a departure. The model estimates calendar years from the reported start, counting only the observation year for an unknown start.</p>
<a href="?evidence=1">Check coverage and limitations →</a></details><a href="#paper">Read the paper ↓</a>
<p class="lead">Board service gives each person a starting share. Directors pass part of that share to the people they served with. Each round includes what their colleagues received in the previous round.</p>
<div class="fig">
<div class="map">
<div><small>Selected director · Rank <?=$score['place']?> of <?=$peopleCount?></small><h2><?=e($person['name'])?></h2></div>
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
    if (!isset($nodes[$b],$nodes[$a])) continue;
    $shared=$db->value('SELECT shared FROM tie WHERE a=? AND b=?',[$nodes[$a]['cohort'],$nodes[$b]['cohort']]);
    if (!$shared) continue;
    foreach ($lanes as $dir=>[$x1,$y1,$x2,$y2]):
        $from = $nodes[$dir ? $b : $a];
        $to = $nodes[$dir ? $a : $b];
        $value = number_format($scale*$d*$from['previous']*(1+($shared-1)*$weights['repeat']/100)/$from['degree'],2);
        $colour = $dir ? '#ffcf95' : '#c7f1ae';
        $x = ($x1+$x2)/2; $y = ($y1+$y2)/2;
?>
<g class="lane">
<title><?=e($from['name'])?> to <?=e($to['name'])?> · <?=$value?> points</title>
<line x1="<?=$x1?>" y1="<?=$y1?>" x2="<?=$x2?>" y2="<?=$y2?>" stroke="<?=$colour?>" stroke-width="3" marker-end="url(#tip<?=$dir?>)"/>
<rect x="<?=$x-32?>" y="<?=$y-16?>" width="64" height="32" rx="10" fill="#113c40" stroke="<?=$colour?>"/>
<text x="<?=$x?>" y="<?=$y+7?>" fill="<?=$colour?>" font-size="19" font-weight="600" text-anchor="middle"><?=$value?></text>
</g>
<?php endforeach; endforeach ?>
</svg>
<?php foreach ($nodes as $n=>$node): ?>
<a class="node n<?=$n?>" href="<?=$method($node['person'],$paper)?>"><?=e($node['name'])?><b><?=number_format($node['score'],1)?></b></a>
<?php endforeach ?>
</div>
<div><small>Service <?=number_format($score['service'],1)?> · Network <?=number_format($score['network'],1)?></small>
<p>Each arrow shows points sent to the person it points to. The boxes show overall scores. Select a colleague to explore their links. This sample shows <?=count($nodes)-1?> of <?=$peerStats['peers']?> colleagues, with shared ties where available.</p></div>
</div>
<div class="inputs"><small>Applied weights</small>
<dl><dt>Network share <b>d = <?=$weights['flow']?>%</b></dt><dd>How much of each round comes from colleagues. The remaining <?=round(100-$weights['flow'],2)?>% comes from service.</dd>
<dt>Tenure bonus <b>t = <?=$weights['tenure']?>%</b></dt><dd>Rewards consecutive years on one board. A break resets the count.</dd>
<dt>CEO transition <b>c = <?=$weights['ceo']?>%</b></dt><dd>Recognises a documented change from director to CEO once, in the year of the move.</dd>
<dt>Repeat ties <b>r = <?=$weights['repeat']?>%</b></dt><dd>Each additional shared company strengthens the link between two people.</dd>
<dt>Company weight <b>w<sub>b</sub></b></dt><dd>Scales service at company b. These multipliers reflect your assumptions about company importance.</dd></dl>
<div class="key"><?php foreach ($weights['w'] as $code=>$weight): ?><span><?=e((string)$code)?> <?=$weight?>×</span><?php endforeach ?><span>Other companies 1×</span></div>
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
</main><?php pageEnd(); ?>
</html>
<?php
        return;
    }
    pageStart($person['name'].' · Board network',$styleNonce);
?>
a.line,.facts,.years,.links{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
a.line{justify-content:space-between}h2{margin:0 0 8px}

main{display:grid;grid-template-columns:1fr 1.1fr 2fr;gap:14px}
main nav,article{border:1px solid #d7dcd6;border-radius:15px;background:white;padding:16px;min-width:0}
main nav{align-self:start;max-height:72vh;overflow:auto}
h3{font:600 12px monospace;letter-spacing:1px;text-transform:uppercase;margin:4px 8px 12px;color:#51646a}
a.line{flex-wrap:nowrap;padding:11px 9px;text-decoration:none;border-radius:9px;font-size:14px}
a.line:hover,.links a:hover{background:#eef3f4}a[aria-current=true],a[aria-current=true]:hover{background:#164d60;color:white}
article{padding:24px}.facts{margin:12px 0;color:#52656b}.years{margin:18px 0}.years span,.links a{font-size:13px;border-radius:7px;background:#e2f3ef;padding:6px 10px}
.links a{background:#f3f2ed;text-decoration:none}section{border-top:1px solid #d7dcd6;padding:16px 0}p{color:#52656b;margin:6px 0 14px;font-size:14px}
footer{margin-top:16px;color:#52656b;font-size:13px}
@media(max-width:950px){main{grid-template-columns:1fr 1fr}article{grid-column:1/-1}main nav{max-height:290px}}
@media(max-width:540px){main{gap:6px}main nav{padding:4px}h3{font-size:10px}a.line{font-size:12px;padding:8px 4px}article{padding:16px}}
.intro,.score,.controls,.split,.year{display:flex;align-items:center;gap:12px;flex-wrap:wrap}
.intro,.score{justify-content:space-between}.intro{margin:26px 0 20px}h1{margin:0}.intro p{margin-bottom:0}
aside{background:#e4eeea;border-radius:14px;padding:16px 20px;margin-bottom:16px}
.controls{align-items:end;gap:12px 22px}.controls a{padding-bottom:10px}
label{display:grid;gap:4px;color:#30525a;font-size:13px;font-weight:600}
input{width:100%;min-width:0;font-size:16px}
summary{cursor:pointer;color:#164d60;font-weight:600;font-size:14px}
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
<?php pageNav('network',['company'=>$choice,'person'=>$id]+$scenario); ?>

<div class="intro"><div><h1>Follow the connections.</h1>
<p><?=$companyCount?> companies · <?=$peopleCount?> people · Board observations · Partial coverage</p></div>
<span class="adjust">Highest score = 100 · Scores rescale on each run</span></div>
<?php networkMap($db,$id,$scenario,$choice); ?>
<details id="weights" <?=$scenario || isset($_GET['issuers'])?'open':''?>><summary>Scoring settings · <?=$weights['flow']?>% network share · <?=$weights['tenure']?>% tenure bonus</summary>
<p>Company filters preserve global ranking. Scores are relative to the highest score in this partial dataset.</p>
<form method="get">
<input type="hidden" name="network" value="1"><input type="hidden" name="company" value="<?=e($choice)?>"><input type="hidden" name="person" value="<?=e($id)?>">
<div class="controls">
<label>Network share (%)<input name="flow" type="number" required step="any" min="0" max="85" value="<?=$weights['flow']?>"></label>
<label>Tenure bonus (%)<input name="tenure" type="number" required step="any" min="0" max="50" value="<?=$weights['tenure']?>"></label>
<label>CEO transition (%)<input name="ceo" type="number" required step="any" min="0" max="200" value="<?=$weights['ceo']?>"></label>
<label>Repeat ties (%)<input name="repeat" type="number" required step="any" min="0" max="300" value="<?=$weights['repeat']?>"></label>
<button>Apply settings</button><a href="<?=$link($choice,$id,true)?>">Reset</a>
</div>
<details class="multipliers" <?=$scenario || isset($_GET['issuers']) ? 'open' : ''?>>
<summary>Company weights · <?=$weights['w'] ? 'Custom scenario' : 'All equal at 1×'?></summary>
<p>Set 0.25× to 5× per company. These are your assumptions about relative importance. We have no comparable historical market values for this sample.</p>
<div class="multipliers-grid">
<?php foreach (array_diff_key($weights['w'],array_flip(array_column($companies,'id'))) as $code=>$weight): ?>
<input type="hidden" name="w[<?=e((string)$code)?>]" value="<?=$weight?>">
<?php endforeach; foreach ($companies as $company): $code=$company['id']; ?>
<label><?=e($company['name'])?> <input type="number" required step="any" name="w[<?=e($code)?>]" min="0.25" max="5" value="<?=$weights['w'][$code]??1?>"></label>
<?php endforeach ?></div><?php pager('issuers',$moreCompanies,'weights'); ?></details>
</form>
<details><summary>How the score works</summary>
<p><a href="?<?=e(http_build_query($classic))?>">Try the classic 85% PageRank damping factor</a> with your applied weights. The default here is 35% to give more weight to documented service.</p>
<p>Each calendar year on a board earns its company weight. The tenure bonus adds a percentage of that weight for each consecutive prior year on the same board, capped at nine increases. A break resets it. With a 10% bonus, three years at 1× earn 1 + 1.1 + 1.2 points.</p>
<p>A verified move from director to CEO at the same company earns a one-time bonus in the appointment year. At 50%, a 1× company adds 0.5 service points before ranking. Set this to 0 to remove the bonus. Simultaneous appointments and uncertain sequences earn no bonus.</p>
<p>Personalized PageRank starts with everyone’s share of weighted service points, including CEO transitions. At each step, a director passes the network share of their score to colleagues, divided by link weight. The rest comes from service. A colleague’s score can flow back through other directors and affect the original person again.</p>
<p>Network share controls how much score flows between fellow directors at each step. A pair gets one link for their first shared company and the repeat percentage for each additional company. Set network share to zero for service alone. Scores settle after <?=$score['iterations']?> iterations in this scenario.</p>
<p>The top score is 100. Company filters keep the global ranking. Bookmark the URL after recalculating to retain your weights. Scores reflect the records available and cannot establish personal power or favouritism.</p>
</details>
</details>
<h2 class="model" id="ranked">Relative model score</h2>
<main>
<nav aria-label="Companies"><h3>Companies</h3>
<a class="line" href="<?=$link()?>" aria-current="<?=$choice===''?'true':'false'?>">All companies <b><?=$peopleCount?></b></a>
<?php foreach ($companies as $c): ?>
<a class="line" href="<?=$link($c['id'])?>" aria-current="<?=$choice===$c['id']?'true':'false'?>"><?=e($c['name'])?> <b><?=$c['seats']?></b></a>
<?php endforeach; pager('issuers',$moreCompanies,'ranked'); ?></nav>
<nav aria-label="People"><h3>People · score</h3>
<?php foreach ($ranked as $r): ?>
<a class="line" href="<?=$link($choice,$r['person'])?>#profile" aria-current="<?=$id===$r['person']?'true':'false'?>"><span><?=e($r['name'])?></span> <b><?=number_format($r['score'],1)?></b></a>
<?php endforeach; pager('ranks',$moreRanked,'ranked'); ?></nav>
<article id="profile">
<div class="score"><div><small>RANK <?=$score['place']?> OF <?=$peopleCount?></small><h2><?=e($person['name'])?></h2></div><strong><?=number_format($score['score'],1)?></strong></div>
<div class="split"><span>Service <b><?=number_format($score['service'],1)?></b></span><span>Network <b><?=number_format($score['network'],1)?></b></span></div>
<details id="contributions" class="contributions" <?=isset($_GET['contributions'])?'open':''?>><summary>Network contributions · <?=$score['iterations']?> iterations</summary>
<p>Each row shows points received from a colleague and points passed back in the final calculation. Received points add up to the network component before rounding.</p>
<?php foreach ($incoming as $peer): ?>
<div class="peer"><a href="<?=$link('', $peer['person'])?>#profile"><?=e($peer['name'])?></a><span>In <?=number_format($peer['received'],2)?> · Out <?=number_format($peer['sent'],2)?></span></div>
<?php endforeach; pager('contributions',$moreIncoming,'contributions'); ?>
<?php if (!$incoming): ?><p>No shared board records.</p><?php endif ?>
</details>
<?php if ($scenario): ?><p>Default rank <?=$baseline['place']?> · Default score <?=number_format($baseline['score'],1)?> · Rank and score can move in different directions as the leader changes.</p><?php endif ?>
<div class="facts"><?=$calendar?> calendar <?=$calendar===1?'year':'years'?> · <?=$facts['boards']?> board<?=$facts['boards']===1?'':'s'?> · <?=$peerStats['peers']?> fellow directors</div>
<p><?=$facts['years']?> board-years · <?=$peerStats['repeated']?> repeated connections across companies</p>
<?php if (empty($person['seats'][0]['appointed'])): ?><p class="warning">Snapshot only. The appointment date is unknown, so only the observation year counts.</p><?php endif ?>
<details id="appointments" <?=isset($_GET['saved']) || isset($_GET['review']) || isset($_GET['reviews'])?'open':''?>>
<summary>Appointee gender · <?=$db->value('SELECT count(*) FROM seat WHERE person=?',[$id])?> seat records</summary>
<?php if (isset($_GET['saved'])): ?><p role="status">Review saved.</p><?php endif ?>
<p>Record only what a public source explicitly states for this appointee. Leave uncertain records unreported. This field has no effect on PageRank.</p>
<?php
[$appointments,$moreReviews]=windowRows($db,"SELECT s.appointment,s.appointed date,c.name company,coalesce(r.gender,'unknown') gender,coalesce(r.source,'') source
    FROM seat s JOIN entity c ON c.kind='company' AND c.id=s.company LEFT JOIN review r USING(appointment)
    WHERE s.person=? GROUP BY s.appointment ORDER BY min(s.sid)",[$id],'reviews');
foreach ($appointments as $row): $key=$row['appointment']; ?>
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
<?php endif; endforeach; pager('reviews',$moreReviews,'appointments'); ?>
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
<?php serviceHistory($db,$id,$weights,$score); ?>
</article></main>
<footer>Macquarie Group coverage includes only shared directors named in the Bank report. The two entities count separately. Partial calendar years count once per board from the reported appointment through the roster year. Company secretaries without a board seat are excluded. Names link only when a roster shows co-service. Cross-company identities require verification. Coverage is incomplete.</footer>
<?php pageEnd(); ?>
</html>
<?php
    return;
}
if (!isset($_GET['archive'])):
if ($hosted) header("Content-Security-Policy: default-src 'none'; style-src 'nonce-$styleNonce'; script-src 'nonce-$styleNonce'; connect-src 'self'; img-src data:; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
if (isset($_GET['documents'])) {
    if ($hosted && $_SERVER['REQUEST_METHOD']==='GET' && is_file($home.'/last-report.json')) {
        $result = ObcInstaller::readJson($home.'/last-report.json');
        if ($result['time']>=($last['time'] ?? 0)) {
            $notice = $result['notice'];
            $steps = $result['steps'];
        }
    }
    documentPage($hosted,$home ?? null,$boards,$usingSaved,$styleNonce,$pinAccess['csrf'] ?? null,$notice,$steps ?? []);
    return;
}
pageStart('Board cards',$styleNonce);
?>
.intro,.foot,.row,.line,.actions{display:flex;justify-content:space-between;align-items:center;gap:14px;flex-wrap:wrap}
.actions,.foot,summary{font-size:14px}
.intro{margin-bottom:26px}h2,p{margin:0}

p{color:#8e8e93;margin-top:9px}.grid{display:grid;grid-template-columns:1fr 1fr;gap:24px}
article{background:white;box-shadow:0 10px 28px #1c1c1e14;border-radius:18px;border:1px solid #e5e5ea;overflow:hidden;display:flex;flex-direction:column;--ink:#1c1c1e;--accent:#007aff}
article+article{--ink:#1c1c1e;--accent:#8e8e93}
.top{background:var(--ink);color:white;position:relative;overflow:hidden;padding:23px 26px}
.top svg{position:absolute;right:0;bottom:0;color:var(--accent);width:38%;opacity:.55}
small{font:600 12px ui-monospace,monospace;text-transform:uppercase;letter-spacing:1px}
.top small{color:var(--accent)}h2{font:700 34px/1.15 Inter,Helvetica,system-ui;letter-spacing:-.03em;margin-top:20px;position:relative}
.list{padding:8px 24px 14px;flex:1}.row{gap:2px 16px;min-height:50px;border-bottom:1px solid #edf0ed;padding:9px 0}
.row:last-child{border:0}.row b{font-weight:560;font-size:15px}.row span{color:#53636a;font-size:13px}
.row:first-child span{background:#f2f2f7;color:#1c1c1e;border-radius:6px;padding:3px 8px}
.foot{margin:0 24px;padding:16px 0;border-top:1px solid #e5e5ea;font-size:13px;color:#8e8e93}
summary{border:1px solid #c5ccc6;background:white;color:#192f35;border-radius:9px;padding:10px 15px;cursor:pointer;font-weight:600}
summary{display:inline-block}summary:hover{background:#e6ece5}
details{margin:0 24px 14px}details[open]~.list{display:none}details[open]{flex:1}
details:not([open]){order:2}.foot{order:3}details[open] summary{margin-top:20px}
details[open] .more,details:not([open]) .back{display:none}
details p{margin:18px 0}code{overflow-wrap:anywhere;font-size:12px}
main>p{margin-bottom:30px}aside{font-size:14px;margin:22px 0 50px;color:#53636a}
@media(max-width:825px){.grid{grid-template-columns:1fr}.intro{margin:24px 0}.row{min-height:48px}.top{padding:20px}h2{font-size:31px}.list{padding-inline:18px}}
<?php pageNav('cards'); ?>

<main>
<div class="intro"><div><h1>Board cards</h1><p>Australia &nbsp; / &nbsp; <?=count($boards)?> companies &nbsp; / &nbsp; <?=array_sum(array_map('count',array_column($boards,'directors')))?> board seats</p></div>
<?php if ($hosted) refreshButton($pinAccess['csrf'],'↻ Refresh boards'); ?>
</div>
<?php if ($hosted) activityPanel($styleNonce,$notice,$steps); ?>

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
</main><?php pageEnd(); ?>
</html>
<?php
return;
endif;
unset($boards);

$path = __DIR__.'/profiles.json';
$profiles = json_decode(file_get_contents(is_file($path) ? $path : __DIR__.'/../snapshot.json'), true, 512, JSON_THROW_ON_ERROR);
$profiles = array_filter($profiles, fn($p) => !isset($p['board']) && empty($p['network_only']));
if ($hosted) {
    foreach (REPORTS as $code=>[$companyName]) {
        $saved = savedReport($home,$code);
        if (!$saved) continue;
        $excerpts = array_column($saved['rows'],'snippet','name');
        foreach ($profiles as $i=>$profile) {
            if ($profile['company']===$companyName && isset($excerpts[$profile['name']])) {
                $profiles[$i]['snippet']=$excerpts[$profile['name']];
            }
        }
    }
}
$companies = array_unique(array_column($profiles, 'company'));
$q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$company = $_GET['company'] ?? '';
$visible = array_filter($profiles, fn($p) =>
    (!$company || $company === $p['company']) &&
    stripos(implode(' ', [$p['name'], $p['company'], $p['role'], $p['detail'], $p['snippet'] ?? '']), $q) !== false);

pageStart('2024 archive',$styleNonce);
?>
form,footer{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px}
small{font:600 12px monospace;letter-spacing:1px;text-transform:uppercase}
h2{font-size:31px;margin-top:16px}input{flex:1 1 280px}

form{margin:28px 0}section{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,325px),1fr));gap:18px;margin-top:16px}
article{padding:24px;background:white;border-top:3px solid #28725d;display:flex;flex-direction:column}
article small,a{color:#206450}article p{margin:0 0 16px}details{margin:0 0 18px;font-size:15px}summary{cursor:pointer}
footer{margin-top:auto;border-top:1px solid #ddd;padding-top:14px;font-size:14px}a{overflow-wrap:anywhere}
<?php pageNav('archive'); ?>
<main>
<h1>2024 archive</h1>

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
<?php pageEnd(); ?>
</html>
