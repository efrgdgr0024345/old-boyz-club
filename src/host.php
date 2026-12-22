<?php
declare(strict_types=1);

function hostReport(?string $home, string $nonce, ?string $csrf = null): void {
    if (function_exists('set_time_limit')) {
        @set_time_limit(90);
    }
    $text = hostReportText($home);
    $notice = '';
    $problem = '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && is_string($home) && $home !== '' && is_string($csrf)) {
        if (!is_string($_POST['csrf'] ?? null) || !hash_equals($csrf, $_POST['csrf'])) {
            http_response_code(403);
            exit('Reload Host and try again.');
        }
        try {
            if (isset($_POST['clear_reader'])) {
                $path = $home.'/reader.json';
                if (is_link($path)) {
                    throw new RuntimeException('Refusing to remove the reader settings through a link.');
                }
                if (is_file($path)) {
                    unlink($path);
                }
                $notice = 'Reader removed. New annual reports stay a gap until another reader is saved.';
            } elseif (isset($_POST['test_reader'])) {
                $pilot=new Pilot($home);
                try {
                    RemoteRead::verifyAccess($home,(string)($_POST['replacement']??''));
                    $pilot->readerHealth(false);
                    $notice='Reader credentials verified. Remote reading is enabled.';
                } catch (RuntimeException $e) {
                    if (empty($_POST['replacement']) && in_array($e->getCode(),[401,403],true)) $pilot->readerHealth(true);
                    throw $e;
                }
            } elseif (isset($_POST['save_reader'])) {
                RemoteRead::save($home, (string) ($_POST['api'] ?? ''), (string) ($_POST['token'] ?? ''), (string) ($_POST['secret'] ?? ''));
                (new Pilot($home))->readerHealth(false);
                $notice = 'Reader saved in the private directory. It is not shown in the report.';
            } elseif (isset($_POST['clear_space'])) {
                $path = $home.'/spaces.json';
                if (is_link($path)) {
                    throw new RuntimeException('Refusing to remove the storage settings through a link.');
                }
                if (is_file($path)) {
                    unlink($path);
                }
                $notice = 'Storage settings removed. Files already stored stay in the Space until you delete them there.';
            } elseif (isset($_POST['save_space'])) {
                ReportStore::save($home, (string) ($_POST['bucket'] ?? ''), (string) ($_POST['region'] ?? ''), (string) ($_POST['access_key'] ?? ''), (string) ($_POST['space_secret'] ?? ''));
                $notice = 'Storage saved. The secret is not shown again. The bucket, region and access key are shown below.';
            } elseif (isset($_POST['open_agent'])) {
                AgentGate::openDoor($home);
                $notice = 'Agent access started. Copy the connection URL on the Agents page.';
            } elseif (isset($_POST['enable_agent'])) {
                AgentGate::setEnabled($home, true);
                $notice = 'Agent access started.';
            } elseif (isset($_POST['disable_agent'])) {
                AgentGate::setEnabled($home, false);
                $notice = 'Agent access stopped. Existing connections can resume when you start access again.';
            } elseif (isset($_POST['clear_agent'])) {
                AgentGate::clear($home);
                $notice = 'Agent access removed. Existing notes stay in the review list.';
            } elseif (isset($_POST['revoke_agent'])) {
                AgentGate::revoke($home, (string) ($_POST['key_id'] ?? ''));
                $notice = 'That agent token no longer works. The nickname stays taken.';
            } elseif (isset($_POST['review_agent'])) {
                AgentGate::review(AgentGate::open($home), (int) ($_POST['note_id'] ?? 0), (string) ($_POST['decision'] ?? ''));
                $notice = ($_POST['decision'] ?? '') === 'check' ? 'Note marked checked.' : 'Note discarded.';
            }
        } catch (RuntimeException $error) {
            $problem = $error->getMessage();
        }
        $text = hostReportText($home);
    }
    if (($_GET['copy'] ?? '') === '1') {
        header('Content-Type: text/plain; charset=utf-8');
        echo $text;
        return;
    }
    pageStart('Host', $nonce);
    echo 'main.desk .sheet{max-width:760px}#host-report{width:100%;min-height:28rem;white-space:pre;overflow:auto;font:13px/1.45 ui-monospace,monospace;background:#f6f6f8;color:var(--ink);border:0;border-radius:12px;padding:16px;box-shadow:none}';
    pageNav('host');
    echo '<main class="desk"><h1>Host</h1><p class="lede">Copy the report and paste it back. It does not include the PIN, the GitHub token, the signing key, the reader token or the storage secret.</p>';
    if ($notice !== '') {
        echo '<p>'.htmlspecialchars($notice, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</p>';
    }
    if ($problem !== '') {
        echo '<p role="alert">'.htmlspecialchars($problem, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</p>';
    }
    if (is_string($home) && $home !== '' && is_string($csrf)) {
        $on = RemoteRead::configured($home);
        echo '<details class="sheet" id="attendance-reader"'.(isset($_POST['test_reader'])?' open':'').'><summary>Attendance reader</summary>';
        if ($on) {
            echo '<form method="post" action="?host=1"><input type="hidden" name="csrf" value="'.e($csrf).'">';
            echo '<p>'.((new Pilot($home))->readerBlocked()?'DigitalOcean access was rejected. Workspace will use the browser reader. ':'').'Check the saved credentials, or enter a replacement Functions namespace credential. The replacement is saved only after a successful check.</p>';
            echo '<label class="field">Replacement namespace credential (optional)<br><input type="password" name="replacement" autocomplete="off"></label>';
            echo '<p>Use the namespace UUID and key separated by a colon, or the full Basic authorization value.</p><button name="test_reader" value="1">Test reader access</button></form>';
        }
        echo '<form method="post" action="?host=1">';
        echo '<p>'.($on ? 'A function is configured. It is used only when this server has no pdftotext.' : 'No function is configured.').' Paste the DigitalOcean action address, its API token and the reader secret. The token stays in the private directory.</p>';
        echo '<input type="hidden" name="csrf" value="'.htmlspecialchars($csrf, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'">';
        echo '<p><label class="field">Action address<br><input name="api" required pattern="https://faas-[a-z0-9-]+\\.doserverless\\.co/api/v1/namespaces/fn-[0-9a-f-]{36}/actions/[A-Za-z0-9_-]{1,32}/[A-Za-z0-9_-]{1,32}" autocomplete="off"></label></p>';
        echo '<p><label class="field">API token<br><input type="password" name="token" required autocomplete="off"></label></p>';
        echo '<p><label class="field">Reader secret<br><input type="password" name="secret" required pattern="[A-Za-z0-9]{16,80}" autocomplete="off"></label></p>';
        echo '<p><button name="save_reader" value="1">Save reader</button></p></form>';
        if ($on) {
            echo '<form method="post" action="?host=1"><input type="hidden" name="csrf" value="'.htmlspecialchars($csrf, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'"><button class="danger" name="clear_reader" value="1">Remove reader</button></form>';
        }
        echo '</details>';
        $space = ReportStore::status($home);
        echo '<details class="sheet"><summary>Report storage</summary><form method="post" action="?host=1">';
        if ($space) {
            echo '<p><b>Saved.</b> Bucket '.htmlspecialchars($space['bucket'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').', region '.htmlspecialchars($space['region'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').', access key '.htmlspecialchars($space['key'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'. The secret stays in the private directory and is not shown again.</p>';
            echo '<p>To replace it, enter the new access key and secret below, then Save storage. To remove it from this website, use Delete storage settings. Files already in the Space are not deleted.</p>';
        } else {
            echo '<p>No report storage is configured. Annual reports are stored in a private Space. A download link is created only when someone clicks, and it stops working after one minute.</p>';
        }
        echo '<input type="hidden" name="csrf" value="'.htmlspecialchars($csrf, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'">';
        echo '<p><label class="field">Bucket<br><input name="bucket" required pattern="[a-z0-9][a-z0-9-]{1,61}[a-z0-9]" autocomplete="off" value="'.htmlspecialchars($space['bucket'] ?? 'sjhd8w82', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'"></label></p>';
        echo '<p><label class="field">Region<br><input name="region" required pattern="atl1|ams3|blr1|fra1|lon1|nyc3|sfo2|sfo3|sgp1|syd1|tor1" autocomplete="off" value="'.htmlspecialchars($space['region'] ?? 'syd1', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'"></label></p>';
        echo '<p><label class="field">Access key<br><input type="password" name="access_key" required pattern="DO[A-Z0-9]{18}" autocomplete="off" value="'.htmlspecialchars($space['key'] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'"></label></p>';
        echo '<p><label class="field">Secret<br><input type="password" name="space_secret" required pattern="[A-Za-z0-9+/]{40,80}" autocomplete="off" placeholder="Not shown. Paste a new secret to replace it."></label></p>';
        echo '<p><button name="save_space" value="1">Save storage</button></p></form>';
        if ($space) {
            echo '<form method="post" action="?host=1"><input type="hidden" name="csrf" value="'.htmlspecialchars($csrf, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'"><button class="danger" name="clear_space" value="1">Delete storage settings</button></form>';
        }
        echo '</details>';
        $agent = AgentGate::status($home);
        $h = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        echo '<details class="sheet"><summary>Agent access</summary>';
        echo '<p>Use the <a href="?agents=1">Agents page</a> to start or stop access, copy the MCP endpoint and see work by agent. Setup takes place over the connection.</p>';
        if ($agent === null) {
            echo '<p>The door is closed. No agent can sign up.</p>';
            echo '<form method="post" action="?host=1"><input type="hidden" name="csrf" value="'.$h($csrf).'"><button name="open_agent" value="1">Open agent access</button></form>';
        } else {
            echo '<p><b>'.($agent['enabled']?'The door is open.':'The door is closed.').'</b> '.count($agent['agents']).' token'.(count($agent['agents'])===1?'':'s').'.</p>';
            echo '<form method="post" action="?host=1"><input type="hidden" name="csrf" value="'.$h($csrf).'">';
            echo $agent['enabled']
                ? '<button name="disable_agent" value="1">Turn off</button>'
                : '<button name="enable_agent" value="1">Turn on</button>';
            echo '</form>';
            foreach ($agent['agents'] as $one) {
                echo '<form method="post" action="?host=1"><p>'.($one['nickname']!==''?$h($one['nickname']):'Not signed up').' · '.$h($one['model']).' · key '.$h($one['key_id']).'</p>';
                echo '<input type="hidden" name="csrf" value="'.$h($csrf).'"><input type="hidden" name="key_id" value="'.$h($one['key_id']).'"><button class="danger" name="revoke_agent" value="1">Revoke</button></form>';
            }
            echo '<form method="post" action="?host=1"><input type="hidden" name="csrf" value="'.$h($csrf).'"><button class="danger" name="clear_agent" value="1">Remove agent access</button></form>';
        }
        echo '</details>';
        $notes = AgentGate::pending(AgentGate::open($home),pageNumber('notes'));
        $more=count($notes)>100;
        if ($more) array_pop($notes);
        echo '<section class="sheet" id="waiting"><h2>Waiting for a person</h2><p>These notes are live. Check the source to confirm a note, or discard it to remove it from public view.</p>';
        if ($notes === []) {
            echo '<p>No unchecked agent notes.</p>';
        }
        foreach ($notes as $note) {
            echo '<form method="post" action="?host=1"><p><b>'.$h((string)$note['year']).' '.$h((string)$note['symbol']).'</b> · '.$h((string)$note['flag']);
            if ($note['agent_number']!==null) echo sprintf(' · Agent %02d',$note['agent_number']);
            if (is_string($note['nickname'] ?? null) && $note['nickname']!=='') echo ' · '.$h($note['nickname']).' · '.$h((string)($note['model'] ?? '')).' · key '.$h((string)($note['key_id'] ?? ''));
            echo '<br><strong>'.$h($note['evidence']).'</strong> · Source comparison only';
            echo '<br>'.$h((string)$note['note']);
            if (is_string($note['pdf']) && $note['pdf']!=='') echo '<br>'.$h($note['pdf']);
            echo '</p><input type="hidden" name="csrf" value="'.$h($csrf).'"><input type="hidden" name="note_id" value="'.(int)$note['id'].'"><input type="hidden" name="review_agent" value="1">';
            echo '<button name="decision" value="check">Mark checked</button> <button class="danger" name="decision" value="discard">Discard</button></form>';
        }
        pager('notes',$more,'waiting',['host'=>1]);
        echo '</section>';
    }
    echo '<section class="sheet"><h2>Host report</h2><p><a href="?host=1&copy=1">Plain text</a></p>';
    echo '<textarea id="host-report" readonly>'.htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</textarea></section></main>';
    pageEnd();
}

function hostReportText(?string $home): string {
    $lines = [];
    $bad = [];
    $warn = [];
    $add = static function (string $line) use (&$lines): void {
        $lines[] = $line;
    };

    $add('Financial Ties host report');
    $add('generated: '.gmdate('c'));
    $add('');

    $versionOk = PHP_VERSION_ID >= 80200 && PHP_VERSION_ID < 80600;
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || (($_SERVER['REQUEST_SCHEME'] ?? '') === 'https');
    $add('php: '.PHP_VERSION.' sapi='.PHP_SAPI.($versionOk ? '' : ' BLOCKER'));
    if (!$versionOk) {
        $bad[] = 'PHP must be 8.2, 8.3, 8.4 or 8.5. This server is '.PHP_VERSION.'.';
    }
    $add('php_binary: '.(PHP_BINARY !== '' ? PHP_BINARY : 'unknown'));
    $add('php_ini: '.(php_ini_loaded_file() ?: 'none'));
    $add('https: '.($https ? 'yes' : 'no'));
    $add('forwarded_proto: '.(is_string($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? null) ? $_SERVER['HTTP_X_FORWARDED_PROTO'] : 'none'));
    $script = is_string($_SERVER['SCRIPT_FILENAME'] ?? null) ? $_SERVER['SCRIPT_FILENAME'] : '';
    $add('script: '.($script !== '' ? $script : 'unknown'));
    if ($script !== '' && PHP_BINARY !== '') {
        $add('cron: * * * * * '.escapeshellarg(PHP_BINARY).' '.escapeshellarg($script).' --crawl');
        $add('cron_hours: every minute, all day. Each Sydney day picks a different sleep, breaks and download allowance');
    }

    $add('');
    $add('extensions the installer refuses to start without:');
    foreach (['curl', 'zip', 'mbstring', 'session', 'tokenizer', 'sodium'] as $extension) {
        $loaded = extension_loaded($extension);
        $add('  '.$extension.': '.($loaded ? 'loaded' : 'MISSING'));
        if (!$loaded) {
            $bad[] = 'Enable the PHP '.$extension.' extension.';
        }
    }

    $add('');
    $add('extensions the pages use:');
    foreach (['pdo', 'pdo_sqlite', 'sqlite3', 'dom', 'libxml', 'xml', 'openssl', 'json', 'hash', 'pcre', 'iconv'] as $extension) {
        $loaded = extension_loaded($extension);
        $add('  '.$extension.': '.($loaded ? 'loaded' : 'MISSING'));
        if (!$loaded && in_array($extension, ['pdo', 'pdo_sqlite', 'dom', 'libxml', 'openssl'], true)) {
            $warn[] = 'Enable '.$extension.'. The crawler needs PDO SQLite. Board refresh needs DOM. Updates need OpenSSL.';
        }
    }
    $loaded = get_loaded_extensions();
    sort($loaded, SORT_STRING);
    $add('loaded_extensions: '.implode(' ', $loaded));

    $add('');
    $add('functions:');
    foreach (['proc_open', 'proc_close', 'proc_get_status', 'curl_init', 'curl_exec', 'json_encode', 'hash', 'random_bytes', 'password_hash', 'file_get_contents', 'file_put_contents', 'mkdir', 'tempnam'] as $function) {
        $available = function_exists($function);
        $add('  '.$function.': '.($available ? 'available' : 'DISABLED'));
        if (!$available && in_array($function, ['proc_open', 'proc_close'], true)) {
            $warn[] = $function.' is disabled. PDF name extraction cannot run until it is removed from disable_functions.';
        }
        if (!$available && in_array($function, ['curl_exec', 'file_put_contents', 'mkdir', 'json_encode'], true)) {
            $bad[] = $function.' is disabled.';
        }
    }
    $disabled = array_values(array_filter(array_map('trim', explode(',', (string) ini_get('disable_functions'))), static fn (string $name): bool => $name !== ''));
    $add('disable_functions: '.($disabled !== [] ? implode(' ', $disabled) : 'none'));
    $blacklist = (string) ini_get('suhosin.executor.func.blacklist');
    if ($blacklist !== '') {
        $add('suhosin.executor.func.blacklist: '.$blacklist);
    }

    $add('');
    $add('ini:');
    foreach (['memory_limit', 'max_execution_time', 'max_input_time', 'post_max_size', 'upload_max_filesize', 'allow_url_fopen', 'open_basedir', 'sys_temp_dir', 'session.save_path', 'session.save_handler', 'date.timezone', 'display_errors', 'opcache.enable'] as $key) {
        $value = ini_get($key);
        $add('  '.$key.': '.($value === false || $value === '' ? 'empty' : (string) $value));
    }
    $memory = ini_get('memory_limit');
    if (is_string($memory)) {
        $bytes = hostBytes($memory);
        if ($bytes > 0 && $bytes < 128 * 1024 * 1024) {
            $warn[] = 'memory_limit is '.$memory.'. 256M is safer for an install.';
        }
    }

    $add('');
    $add('poppler:');
    $binary = null;
    foreach (['/usr/bin/pdftotext', '/usr/local/bin/pdftotext'] as $path) {
        $executable = function_exists('is_executable') && @is_executable($path);
        $add('  '.$path.': '.($executable ? 'executable' : 'missing'));
        if ($executable && $binary === null) {
            $binary = $path;
        }
    }
    if ($binary !== null && function_exists('proc_open') && function_exists('proc_close')) {
        $add('  version: '.hostPdfVersion($binary));
    } elseif ($binary === null) {
        $remote = is_string($home) && RemoteRead::configured($home);
        $add('  remote_reader: '.($remote ? 'configured' : 'not configured'));
        $warn[] = $remote
            ? 'pdftotext is not installed here. The configured function can read attendance pages from one approved ASX PDF. Names are kept only from those pages.'
            : 'pdftotext is not installed. Reviewed 2024 reports can still be checked by checksum. Names in a new annual report cannot be read.';
    }
    $stored = is_string($home) ? ReportStore::status($home) : null;
    $add('  pdf_storage: '.($stored ? 'configured '.$stored['bucket'].' '.$stored['region'] : 'not configured'));
    $agentState = is_string($home) && $home !== '' ? AgentGate::status($home) : null;
    $add('  agent_access: '.($agentState===null ? 'not configured' : ($agentState['enabled'] ? 'on' : 'off')));
    if ($agentState!==null) $add('  agent_count: '.count($agentState['agents']));

    $add('');
    $add('writable:');
    $temp = sys_get_temp_dir();
    $tempOk = hostCanWrite($temp);
    $add('  temp '.$temp.': '.($tempOk ? 'yes' : 'NO'));
    if (!$tempOk) {
        $warn[] = 'The system temp directory is not writable.';
    }
    $sessionPath = (string) ini_get('session.save_path');
    $sessionDir = $sessionPath === '' ? '' : (string) (explode(';', $sessionPath)[array_key_last(explode(';', $sessionPath))]);
    if ($sessionDir !== '' && $sessionDir !== '0') {
        $add('  session '.$sessionDir.': '.(is_dir($sessionDir) && is_writable($sessionDir) ? 'yes' : 'NO'));
    }
    if (is_string($home) && $home !== '') {
        $realHome = realpath($home) ?: $home;
        $add('  private_home: '.$realHome);
        $add('  private_home_writable: '.(is_dir($realHome) && hostCanWrite($realHome) ? 'yes' : 'NO'));
        $root = is_string($_SERVER['DOCUMENT_ROOT'] ?? null) ? (realpath($_SERVER['DOCUMENT_ROOT']) ?: '') : '';
        $inside = $root !== '' && str_starts_with($realHome, rtrim($root, '/').'/');
        $add('  private_home_inside_document_root: '.($inside ? 'yes' : 'no'));
        if ($inside) {
            $warn[] = 'Private storage is inside the document root. It should sit outside the web root.';
        }
        if (!is_dir($realHome) || !hostCanWrite($realHome)) {
            $bad[] = 'The private install directory is missing or not writable.';
        }
        $free = @disk_free_space($realHome);
        if ($free !== false) {
            $add('  disk_free: '.hostBytesLabel((int) $free));
        }
    } else {
        $add('  private_home: not in a signed-in install');
        $warn[] = 'Open Host from loader.php while signed in so the private directory is checked.';
    }

    $add('');
    $add('libraries:');
    $add('  ZipArchive: '.(class_exists('ZipArchive') ? 'yes' : 'MISSING'));
    if (!class_exists('ZipArchive')) {
        $bad[] = 'ZipArchive is missing. Enable the zip extension.';
    }
    $add('  sodium_sign: '.(function_exists('sodium_crypto_sign_keypair') ? 'yes' : 'MISSING'));
    $sqlite = hostSqlite();
    $add('  pdo_sqlite_memory: '.$sqlite);
    if (!str_starts_with($sqlite, 'ok')) {
        $bad[] = 'The research directory requires PDO SQLite with SQLite 3.33 or newer.';
    }
    $curl = function_exists('curl_version') ? curl_version() : false;
    if (is_array($curl)) {
        $add('  curl: '.($curl['version'] ?? '').' ssl='.($curl['ssl_version'] ?? ''));
    }
    if (defined('OPENSSL_VERSION_TEXT')) {
        $add('  openssl: '.OPENSSL_VERSION_TEXT);
    }
    $token = getenv('OBC_GITHUB_TOKEN');
    if (($token === false || $token === '') && isset($_SERVER['OBC_GITHUB_TOKEN']) && is_string($_SERVER['OBC_GITHUB_TOKEN'])) {
        $token = $_SERVER['OBC_GITHUB_TOKEN'];
    }
    $add('  github_token_set: '.($token !== false && $token !== '' ? 'yes (value hidden)' : 'no — only required for a private repository'));

    $add('');
    $add('outbound https:');
    foreach ([
        'https://api.github.com/',
        'https://codeload.github.com/',
        'https://raw.githubusercontent.com/',
        'https://www.blackrock.com/',
        'https://www.asx.com.au/',
        'https://announcements.asx.com.au/',
        'https://asx.api.markitdigital.com/',
        'https://www.bluescope.com/',
        'https://www.computershare.com/',
    ] as $url) {
        $result = hostProbe($url);
        $add('  '.$url.' '.$result);
        $name = parse_url($url, PHP_URL_HOST);
        $name = is_string($name) ? $name : $url;
        if (str_starts_with($result, 'FAIL') && in_array($name, ['api.github.com', 'codeload.github.com'], true)) {
            $bad[] = 'Cannot reach '.$name.'. Updates will not install.';
        } elseif (str_starts_with($result, 'FAIL')) {
            $warn[] = 'Cannot reach '.$name.'.';
        }
    }

    $add('');
    $add('blockers:');
    $add($bad !== [] ? '  - '.implode("\n  - ", array_values(array_unique($bad))) : '  none');
    $add('warnings:');
    $add($warn !== [] ? '  - '.implode("\n  - ", array_values(array_unique($warn))) : '  none');
    $add('');
    $add('end');
    return implode("\n", $lines)."\n";
}

function hostBytes(string $value): int {
    $value = trim($value);
    if ($value === '' || $value === '-1') {
        return -1;
    }
    $unit = strtolower(substr($value, -1));
    $number = (float) $value;
    return (int) match ($unit) {
        'g' => $number * 1024 * 1024 * 1024,
        'm' => $number * 1024 * 1024,
        'k' => $number * 1024,
        default => $number,
    };
}

function hostBytesLabel(int $bytes): string {
    if ($bytes < 1024) {
        return $bytes.' B';
    }
    if ($bytes < 1024 * 1024) {
        return round($bytes / 1024, 1).' KB';
    }
    if ($bytes < 1024 * 1024 * 1024) {
        return round($bytes / (1024 * 1024), 1).' MB';
    }
    return round($bytes / (1024 * 1024 * 1024), 1).' GB';
}

function hostCanWrite(string $dir): bool {
    if (!is_dir($dir) || !is_writable($dir) || !function_exists('random_bytes')) {
        return false;
    }
    try {
        $file = $dir.'/.obc-host-'.bin2hex(random_bytes(4));
    } catch (Throwable) {
        return false;
    }
    $ok = @file_put_contents($file, 'ok') !== false;
    if (is_file($file)) {
        @unlink($file);
    }
    return $ok;
}

function hostSqlite(): string {
    if (!extension_loaded('pdo_sqlite') || !class_exists('PDO')) {
        return 'MISSING';
    }
    try {
        $db = new PDO('sqlite::memory:');
        $version=$db->query('SELECT sqlite_version()')->fetchColumn();
        return version_compare($version,'3.33.0','>=') ? 'ok '.$version : 'FAIL requires SQLite 3.33 or newer';
    } catch (Throwable $error) {
        return 'FAIL '.$error->getMessage();
    }
}

function hostPdfVersion(string $binary): string {
    $pipes = [];
    $process = @proc_open([$binary, '-v'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        return 'proc_open failed';
    }
    $out = (string) stream_get_contents($pipes[1]).(string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    $line = trim(strtok($out, "\n") ?: '');
    return $line !== '' ? $line : 'no version text';
}

function hostProbe(string $url): string {
    if (!function_exists('curl_init') || !function_exists('curl_exec')) {
        return 'FAIL curl missing';
    }
    $curl = curl_init($url);
    if ($curl === false) {
        return 'FAIL curl init';
    }
    $size = 0;
    curl_setopt_array($curl, [
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_USERAGENT => 'FinancialTies/1.0',
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_RANGE => '0-0',
        CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$size): int {
            $size += strlen($chunk);
            return $size > 2048 ? 0 : strlen($chunk);
        },
    ]);
    $start = microtime(true);
    curl_exec($curl);
    $ms = (int) round((microtime(true) - $start) * 1000);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $error = curl_error($curl);
    curl_close($curl);
    if ($status === 0) {
        return 'FAIL '.($error !== '' ? $error : 'no response').' '.$ms.'ms';
    }
    return 'reachable HTTP '.$status.' '.$ms.'ms';
}
