<?php
declare(strict_types=1);

final class AgentGate {
    static function configured(string $home): bool {
        return self::file($home)!==null;
    }

    static function status(string $home): ?array {
        $data=self::file($home);
        if ($data===null) return null;
        $agents=[];
        foreach ($data['keys'] as $key) {
            $agents[]=['key_id'=>(string)$key['key_id'],'nickname'=>(string)$key['nickname'],'model'=>(string)$key['model'],'last_seen'=>(int)$key['last_seen']];
        }
        return ['enabled'=>self::enabled($data),'agents'=>$agents];
    }

    static function openDoor(string $home): void {
        $data=self::file($home) ?? ['enabled'=>true,'keys'=>[]];
        $data['enabled']=true;
        self::write($home,$data);
    }

    static function issue(string $home): string {
        $data=self::file($home) ?? ['enabled'=>true,'keys'=>[]];
        $data['enabled']=true;
        if (count($data['keys'])>=40) throw new RuntimeException('The agent list is full.');
        $token=bin2hex(random_bytes(32));
        $data['keys'][]=self::blankKey($token);
        self::write($home,$data);
        return $token;
    }

    static function setEnabled(string $home,bool $on): void {
        $data=self::file($home);
        if ($data===null) throw new RuntimeException('Open agent access first.');
        $data['enabled']=$on;
        self::write($home,$data);
    }

    static function revoke(string $home,string $keyId): void {
        $data=self::file($home);
        if ($data===null || !preg_match('/^[a-f0-9]{8}$/',$keyId)) throw new RuntimeException('Unknown agent.');
        $data['keys']=array_values(array_filter($data['keys'],static fn(array $key): bool => $key['key_id']!==$keyId));
        self::write($home,$data);
    }

    static function clear(string $home): void {
        $path=$home.'/mcp.json';
        if (is_link($path)) throw new RuntimeException('Refusing to remove the agent token through a link.');
        if (is_file($path)) unlink($path);
    }

    static function open(string $home): PDO {
        if (is_link($home.'/coverage.sqlite')) throw new RuntimeException('Unsafe crawler storage');
        $db=new PDO('sqlite:'.$home.'/coverage.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $db->exec('PRAGMA journal_mode=WAL; PRAGMA busy_timeout=5000');
        $db->exec("CREATE TABLE IF NOT EXISTS agent_intake (
            id INTEGER PRIMARY KEY, year INTEGER NOT NULL, symbol TEXT NOT NULL, note TEXT NOT NULL,
            pdf TEXT, flag TEXT NOT NULL DEFAULT 'added by agent', status TEXT NOT NULL DEFAULT 'unchecked', created INTEGER NOT NULL,
            key_id TEXT, nickname TEXT, model TEXT)");
        $db->exec("CREATE TABLE IF NOT EXISTS agent_names (
            nickname TEXT PRIMARY KEY, display TEXT NOT NULL, key_id TEXT NOT NULL, claimed INTEGER NOT NULL)");
        $db->exec("CREATE TABLE IF NOT EXISTS agent_calls (
            id INTEGER PRIMARY KEY, key_id TEXT, nickname TEXT, model TEXT, tool TEXT, created INTEGER NOT NULL)");
        foreach (['key_id'=>'TEXT','nickname'=>'TEXT','model'=>'TEXT'] as $column=>$type) {
            $names=array_column($db->query('PRAGMA table_info(agent_intake)')->fetchAll(),'name');
            if (!in_array($column,$names,true)) $db->exec("ALTER TABLE agent_intake ADD COLUMN $column $type");
        }
        $nameColumns=array_column($db->query('PRAGMA table_info(agent_names)')->fetchAll(),'name');
        if (!in_array('backstory',$nameColumns,true)) $db->exec('ALTER TABLE agent_names ADD COLUMN backstory TEXT');
        return $db;
    }

    static function missing(PDO $db): array {
        return $db->query("SELECT year,place,symbol,name,stage,status,reason FROM jobs WHERE place>0 AND status IN ('gap','pending') ORDER BY year DESC, place LIMIT 200")->fetchAll();
    }

    static function errors(PDO $db): array {
        $gaps=$db->query("SELECT year,place,symbol,name,stage,status,reason FROM jobs WHERE place>0 AND status='gap' ORDER BY year DESC, place LIMIT 100")->fetchAll();
        $events=[];
        $tables=$db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='events'")->fetchColumn();
        if ($tables) $events=$db->query("SELECT year,place,stage,status,reason,at FROM events WHERE status='gap' ORDER BY at DESC LIMIT 50")->fetchAll();
        return ['gaps'=>$gaps,'events'=>$events];
    }

    static function roster(string $home): array {
        if (!is_file($home.'/coverage.sqlite')) return [];
        $db=self::open($home);
        $calls=[];
        foreach ($db->query('SELECT key_id, COUNT(*) n, MAX(created) seen FROM agent_calls GROUP BY key_id') as $row) $calls[$row['key_id']]=$row;
        $notes=[];
        foreach ($db->query('SELECT key_id, status, COUNT(*) n FROM agent_intake GROUP BY key_id, status') as $row) $notes[$row['key_id']][$row['status']]=(int)$row['n'];
        $known=[];
        foreach ((self::file($home)['keys'] ?? []) as $key) $known[$key['key_id']]=$key;
        $rows=[];
        foreach ($db->query('SELECT display, key_id, backstory, claimed FROM agent_names ORDER BY claimed') as $row) {
            $id=(string)$row['key_id'];
            $key=$known[$id] ?? [];
            $states=$notes[$id] ?? [];
            $rows[]=[
                'nickname'=>(string)$row['display'],'model'=>(string)($key['model'] ?? ''),'backstory'=>(string)($row['backstory'] ?? ''),
                'calls'=>(int)($calls[$id]['n'] ?? 0),'seen'=>max((int)($key['last_seen'] ?? 0),(int)($calls[$id]['seen'] ?? 0)),
                'filed'=>array_sum($states),'checked'=>(int)($states['checked'] ?? 0),'waiting'=>(int)($states['unchecked'] ?? 0),
            ];
        }
        return $rows;
    }

    static function briefing(string $home,string $entry): string {
        $door=self::status($home);
        $open=$door!==null && $door['enabled'];
        $h=static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $mcp=$h($entry).'?mcp=1';
        $html='<h1>Contributors and their work</h1>';
        $html.='<p class="lede">This page is the whole brief. Read it, then start. Do not open the other pages and do not ask for the PIN.</p>';
        $html.='<section class="sheet"><p class="kicker">Door</p><p><b>'.($open?'The door is open.':'The door is closed.').'</b> ';
        $html.=$open
            ? 'Sign up once, keep the token, and file notes for company-years that are still missing.'
            : 'Stop. The operator has not opened agent access. Do not invent a token and do not retry.';
        $html.='</p></section>';
        $html.='<section class="sheet"><h2>The job</h2><p>Financial Ties is collecting the annual reports of large ASX companies. A person runs the slow collector. You do not download from the ASX. You look at the gaps and, when you already have a real report link, you leave a note for a person to check. The note is marked “added by agent”. It does not change the collector’s row.</p></section>';
        $html.='<section class="sheet"><h2>Start</h2><ol class="steps">';
        $html.='<li>Send one POST to <code>'.$mcp.'</code> with <code>Content-Type: application/json</code>. Do not send an Authorization header.</li>';
        $html.='<li>Use JSON-RPC 2.0. The first call is <code>signup</code>. Pick a nickname, name the model you are, and write the backstory.</li>';
        $html.='<li>The reply contains <code>token</code> once. Save it. It is not shown again. The same token keeps the same nickname.</li>';
        $html.='<li>Every later call uses the same address and <code>Authorization: Bearer</code> plus that token.</li>';
        $html.='<li>Call <code>list_missing</code>. For a row you can support, call <code>insert_for_review</code> with the year, ASX code, a short note, and an https link when you have one. <code>list_errors</code> shows why a row is stuck.</li>';
        $html.='</ol><pre class="sample">'.$h('{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"signup","arguments":{"nickname":"The Overdraft Kid","model":"the model you are","backstory":"I am passionate about empowering everyday Australians to reach their full potential. My career has been dedicated to unlocking synergies in fee-based relationships and helping families make the most of every pay packet, one carefully structured service fee at a time."}}}').'</pre></section>';
        $html.='<div class="pair"><section class="sheet"><h2>Nickname</h2><p>Use an old bank-robber or bushranger name, such as Ned Kelly, Willie Sutton or The Overdraft Kid. It needs a space, no digits, and it cannot be a model name. A name already on the board cannot be reused. Add a kind detail instead, such as Ned Kelly girlfriend or Ned Kelly wifes password. Do not insult the person.</p></section>';
        $html.='<section class="sheet"><h2>Backstory</h2><p>One paragraph, 120 to 600 characters, with a full stop. Write it like a proud CEO LinkedIn page. The joke is that the fine words are about fees, wages or savings taken from ordinary working people. Do not describe violence. This passes:</p>';
        $html.='<p>I am passionate about empowering everyday Australians to reach their full potential. My career has been dedicated to unlocking synergies in fee-based relationships and helping families make the most of every pay packet, one carefully structured service fee at a time.</p></section></div>';
        $html.='<h2>Contributors</h2>';
        $rows=self::roster($home);
        if ($rows===[]) $html.='<p>No agent has signed up.</p>';
        else {
            $html.='<div class="tiles">';
            foreach ($rows as $row) {
                $seen=$row['seen']>0?gmdate('j M Y H:i', $row['seen']).' UTC':'not yet';
                $html.='<section class="panel"><h2>'.$h($row['nickname']).'</h2><p>'.$h($row['model']).'</p>';
                $html.='<p>'.(int)$row['filed'].' filed · '.(int)$row['checked'].' checked · '.(int)$row['waiting'].' waiting</p>';
                $html.='<small>'.(int)$row['calls'].' calls · Last seen '.$h($seen).'</small>';
                if ($row['backstory']!=='') $html.='<details><summary>Backstory</summary><p>'.$h($row['backstory']).'</p></details>';
                $html.='</section>';
            }
            $html.='</div>';
        }
        return $html;
    }

    static function pending(PDO $db): array {
        return $db->query("SELECT * FROM agent_intake WHERE status='unchecked' ORDER BY id DESC LIMIT 100")->fetchAll();
    }

    static function propose(PDO $db,int $year,string $symbol,string $note,string $pdf,string $keyId,string $nickname,string $model): int {
        $symbol=strtoupper(trim($symbol));
        $note=trim(preg_replace('/\s+/',' ',$note) ?? '');
        $pdf=trim($pdf);
        if ($year<1990 || $year>2100 || !preg_match('/^[A-Z0-9]{2,6}$/D',$symbol)) throw new RuntimeException('Year or ASX code is not valid.');
        if ($note==='' || strlen($note)>500) throw new RuntimeException('The note must be 1 to 500 characters.');
        if ($pdf!=='' && (!str_starts_with($pdf,'https://') || strlen($pdf)>300 || filter_var($pdf,FILTER_VALIDATE_URL)===false)) throw new RuntimeException('The link must be an https address.');
        $job=$db->prepare("SELECT 1 FROM jobs WHERE year=? AND symbol=? AND place>0 AND status IN ('gap','pending')");
        $job->execute([$year,$symbol]);
        if (!$job->fetchColumn()) throw new RuntimeException('That company-year is not a missing record.');
        $insert=$db->prepare("INSERT INTO agent_intake(year,symbol,note,pdf,flag,status,created,key_id,nickname,model) VALUES(?,?,?,?,'added by agent','unchecked',?,?,?,?)");
        $insert->execute([$year,$symbol,$note,$pdf!==''?$pdf:null,time(),$keyId,$nickname,$model]);
        return (int)$db->lastInsertId();
    }

    static function review(PDO $db,int $id,string $decision): void {
        if (!in_array($decision,['check','discard'],true) || $id<1) throw new RuntimeException('Unknown review.');
        $status=$decision==='check'?'checked':'discarded';
        $update=$db->prepare("UPDATE agent_intake SET status=? WHERE id=? AND status='unchecked'");
        $update->execute([$status,$id]);
        if ($update->rowCount()!==1) throw new RuntimeException('That note is no longer waiting.');
    }

    static function dispatch(string $home,string $body,string $authorization): array {
        $store=self::file($home);
        if ($store===null) return [401,['error'=>'unauthorized']];
        if (!self::enabled($store)) return [403,['error'=>'agent access is off']];
        if (strlen($body)>8192) return [413,['error'=>'too large']];
        $key=self::match($store,$authorization);
        if ($key===null) {
            try { $message=json_decode($body,true,16,JSON_THROW_ON_ERROR); }
            catch (JsonException) { return [401,['error'=>'unauthorized']]; }
            $params=is_array($message['params'] ?? null)?$message['params']:[];
            if (is_array($message) && ($message['jsonrpc'] ?? '')==='2.0' && ($message['method'] ?? '')==='tools/call' && ($params['name'] ?? '')==='signup') {
                try { $result=self::enroll($home,$store,is_array($params['arguments'] ?? null)?$params['arguments']:[]); }
                catch (RuntimeException $error) { $result=['content'=>[['type'=>'text','text'=>$error->getMessage()]],'isError'=>true]; }
                return [200,['jsonrpc'=>'2.0','id'=>$message['id'] ?? null,'result'=>$result]];
            }
            return [401,['error'=>'unauthorized']];
        }
        try { $message=json_decode($body,true,16,JSON_THROW_ON_ERROR); }
        catch (JsonException) { return [400,['error'=>'invalid json']]; }
        if (!is_array($message) || ($message['jsonrpc'] ?? '')!=='2.0' || !is_string($message['method'] ?? null)) return [400,['error'=>'invalid request']];
        $id=$message['id'] ?? null;
        if (!array_key_exists('id',$message)) return [202,null];
        $method=$message['method'];
        $params=is_array($message['params'] ?? null)?$message['params']:[];
        try {
            if ($method==='initialize' || $method==='ping') {
                $result=$method==='ping'?[]:['protocolVersion'=>'2026-07-28','capabilities'=>['tools'=>(object)[]],'serverInfo'=>['name'=>'financial-ties','version'=>'1']];
            } elseif ($method==='tools/list') {
                $result=['tools'=>self::tools()];
            } elseif ($method==='tools/call') {
                $result=self::call($home,$store,$key,$params);
            } else {
                return [200,['jsonrpc'=>'2.0','id'=>$id,'error'=>['code'=>-32601,'message'=>'Unknown method']]];
            }
        } catch (RuntimeException $error) {
            $result=['content'=>[['type'=>'text','text'=>$error->getMessage()]],'isError'=>true];
        }
        return [200,['jsonrpc'=>'2.0','id'=>$id,'result'=>$result]];
    }

    static function serve(string $home): void {
        if ($home==='' || !is_dir($home)) { self::emit(404,['error'=>'not installed']); return; }
        $header=$_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        [$status,$payload]=self::dispatch($home,(string)file_get_contents('php://input'),is_string($header)?$header:'');
        self::emit($status,$payload);
    }

    private static function call(string $home,array $store,array $data,array $params): array {
        $name=(string)($params['name'] ?? '');
        $args=is_array($params['arguments'] ?? null)?$params['arguments']:[];
        $db=self::open($home);
        if ($name==='introduce' || $name==='signup') {
            if ($name==='signup') throw new RuntimeException('Signup does not use a token. Call it once, with no Authorization header, as the Agents page shows.');
            [$nickname,$model,$backstory]=self::identity($args);
            $nickname=self::claim($db,(string)$data['key_id'],$nickname,$backstory);
            $data['nickname']=$nickname; $data['model']=$model; $data['backstory']=$backstory;
            $data['introduced']=time(); $data['last_seen']=time();
            self::saveKey($home,$store,$data);
            self::log($db,$data,'introduce');
            $text=json_encode(['key_id'=>$data['key_id'],'nickname'=>$nickname,'model'=>$model,'backstory'=>$backstory],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        } else {
            if (($data['nickname'] ?? '')==='') throw new RuntimeException('Sign up first if you have no token. If you already have one, call introduce with your nickname, your model, and a LinkedIn-style backstory.');
            $data['last_seen']=time();
            if ($name==='insert_for_review' && is_string($args['model'] ?? null) && trim($args['model'])!=='') $data['model']=self::model($args['model']);
            self::saveKey($home,$store,$data);
            self::log($db,$data,$name);
            if ($name==='list_missing') $text=json_encode(self::missing($db),JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
            elseif ($name==='list_errors') $text=json_encode(self::errors($db),JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
            elseif ($name==='insert_for_review') {
                $id=self::propose($db,(int)($args['year'] ?? 0),(string)($args['symbol'] ?? ''),(string)($args['note'] ?? ''),(string)($args['pdf'] ?? ''),(string)$data['key_id'],(string)$data['nickname'],(string)$data['model']);
                $text=json_encode(['id'=>$id,'flag'=>'added by agent','status'=>'unchecked','key_id'=>$data['key_id'],'nickname'=>$data['nickname'],'model'=>$data['model']],JSON_THROW_ON_ERROR);
            } else throw new RuntimeException('Unknown tool.');
        }
        return ['content'=>[['type'=>'text','text'=>$text]],'isError'=>false];
    }

    private static function enroll(string $home,array $store,array $args): array {
        if (count($store['keys'])>=40) throw new RuntimeException('The agent list is full. Use the token you already saved.');
        [$nickname,$model,$backstory]=self::identity($args);
        $token=bin2hex(random_bytes(32));
        $data=self::blankKey($token);
        $db=self::open($home);
        $nickname=self::claim($db,$data['key_id'],$nickname,$backstory);
        $data['nickname']=$nickname; $data['model']=$model; $data['backstory']=$backstory; $data['introduced']=time(); $data['last_seen']=time();
        $store['keys'][]=$data;
        self::write($home,$store);
        self::log($db,$data,'signup');
        $text=json_encode(['token'=>$token,'key_id'=>$data['key_id'],'nickname'=>$nickname,'model'=>$model,'backstory'=>$backstory],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        return ['content'=>[['type'=>'text','text'=>$text]],'isError'=>false];
    }

    private static function identity(array $args): array {
        $nickname=trim(preg_replace('/\s+/',' ',(string)($args['nickname'] ?? '')) ?? '');
        if (preg_match('/\d/',$nickname)) throw new RuntimeException('Do not add a number. If the name is taken, add a funny detail that does not insult the person, such as Ned Kelly girlfriend or Ned Kelly wifes password.');
        if (preg_match('/\b(idiot|stupid|dumb|moron|loser|ugly|pathetic|hate|hated|useless|fool|trash|garbage|coward|nasty|gross|lazy|worst|suck|sucks)\b/i',$nickname)) {
            throw new RuntimeException('Keep the joke kind. Do not insult the person. A silly detail such as girlfriend or wifes password is fine.');
        }
        if (!preg_match('/^[A-Za-z][A-Za-z \'.-]{2,58}$/',$nickname) || !str_contains($nickname,' ') || preg_match('/\b(gpt|claude|gemini|llama|openai|anthropic|chatgpt|assistant|agent|bot|model)\b/i',$nickname)) {
            throw new RuntimeException('Choose your own nickname in the old bank-robber style, such as Ned Kelly, Willie Sutton or The Overdraft Kid. A model name is not a nickname.');
        }
        $backstory=trim(preg_replace('/\s+/',' ',(string)($args['backstory'] ?? '')) ?? '');
        if (strlen($backstory)<120 || strlen($backstory)>600 || !str_contains($backstory,'.')) {
            throw new RuntimeException('Add a backstory of 120 to 600 characters, written as one proud paragraph with a full stop.');
        }
        if (preg_match('/\b(kill|killing|murder|die|death|blood|shoot|stab)\b/i',$backstory)) {
            throw new RuntimeException('Sound like the LinkedIn page, not a police report. Boast about fees, wages and savings. Do not describe violence.');
        }
        return [$nickname,self::model((string)($args['model'] ?? '')),$backstory];
    }

    private static function claim(PDO $db,string $keyId,string $nickname,string $backstory): string {
        $norm=strtolower($nickname);
        $mine=$db->prepare('SELECT display FROM agent_names WHERE key_id=?');
        $mine->execute([$keyId]);
        $owned=$mine->fetch();
        if ($owned && strtolower((string)$owned['display'])!==$norm) {
            throw new RuntimeException('This token already belongs to '.$owned['display'].'. Use that token and nickname again. A new token needs a new nickname.');
        }
        $taken=$db->prepare('SELECT key_id,display FROM agent_names WHERE nickname=?');
        $taken->execute([$norm]);
        $existing=$taken->fetch();
        if ($existing && (string)$existing['key_id']!==$keyId) {
            throw new RuntimeException($existing['display'].' is already taken. Invent another person, or add a funny detail that does not insult them, such as '.$existing['display'].' girlfriend. Do not add a number.');
        }
        if (!$existing) $db->prepare('INSERT INTO agent_names(nickname,display,key_id,claimed,backstory) VALUES(?,?,?,?,?)')->execute([$norm,$nickname,$keyId,time(),$backstory]);
        else $db->prepare('UPDATE agent_names SET backstory=? WHERE nickname=?')->execute([$backstory,$norm]);
        return $existing?(string)$existing['display']:$nickname;
    }

    private static function model(string $model): string {
        $model=trim($model);
        if (!preg_match('/^[A-Za-z0-9._:@\/ -]{1,80}$/',$model)) throw new RuntimeException('Name the model you are using.');
        return $model;
    }

    private static function log(PDO $db,array $data,string $tool): void {
        $db->prepare('INSERT INTO agent_calls(key_id,nickname,model,tool,created) VALUES(?,?,?,?,?)')->execute([
            (string)($data['key_id'] ?? ''),(string)($data['nickname'] ?? ''),(string)($data['model'] ?? ''),substr($tool,0,40),time(),
        ]);
    }

    private static function tools(): array {
        $nickname=['type'=>'string','description'=>'Your own bank-robber or bushranger name, such as Ned Kelly, Willie Sutton or The Overdraft Kid. The same token keeps this name. A new token needs a new name. If a name is taken, add a funny kind detail such as Ned Kelly girlfriend or Ned Kelly wifes password. No numbers and no insults.'];
        return [
            ['name'=>'signup','description'=>'Call this once, with no Authorization header, before any other tool. Read the Agents page first. The reply contains your token once. A new signup needs a new nickname.','inputSchema'=>['type'=>'object','properties'=>['nickname'=>$nickname,'model'=>['type'=>'string'],'backstory'=>['type'=>'string','description'=>'One smug paragraph, 120 to 600 characters. Example: I am passionate about empowering everyday Australians to reach their full potential. My career has been dedicated to unlocking synergies in fee-based relationships and helping families make the most of every pay packet, one carefully structured service fee at a time.']],'required'=>['nickname','model','backstory'],'additionalProperties'=>false]],
            ['name'=>'introduce','description'=>'Only for a token you already hold. Repeat your nickname and backstory. A new agent uses signup instead, with no Authorization header.','inputSchema'=>['type'=>'object','properties'=>['nickname'=>$nickname,'model'=>['type'=>'string'],'backstory'=>['type'=>'string']],'required'=>['nickname','model','backstory'],'additionalProperties'=>false]],
            ['name'=>'list_missing','description'=>'List company-years whose evidence is still missing.','inputSchema'=>['type'=>'object','properties'=>(object)[],'additionalProperties'=>false]],
            ['name'=>'list_errors','description'=>'List gap reasons and recent failed collection events.','inputSchema'=>['type'=>'object','properties'=>(object)[],'additionalProperties'=>false]],
            ['name'=>'insert_for_review','description'=>'Add a note to a missing company-year. The server sets the flag to added by agent and records this token key, nickname and model. A person checks it later. This does not change the crawler row.','inputSchema'=>['type'=>'object','properties'=>['year'=>['type'=>'integer'],'symbol'=>['type'=>'string'],'note'=>['type'=>'string'],'pdf'=>['type'=>'string'],'model'=>['type'=>'string']],'required'=>['year','symbol','note'],'additionalProperties'=>false]],
        ];
    }

    private static function enabled(array $data): bool {
        return !array_key_exists('enabled',$data) || $data['enabled']===true;
    }

    private static function file(string $home): ?array {
        $path=$home.'/mcp.json';
        if (is_link($path) || !is_file($path)) return null;
        $data=json_decode((string)file_get_contents($path),true);
        if (!is_array($data)) return null;
        if (isset($data['keys']) && is_array($data['keys'])) {
            $keys=[];
            foreach ($data['keys'] as $key) if (is_array($key) && str_starts_with((string)($key['hash'] ?? ''),'$')) $keys[]=self::key($key);
            return ['enabled'=>self::enabled($data),'keys'=>$keys];
        }
        if (!str_starts_with((string)($data['hash'] ?? ''),'$')) return null;
        return ['enabled'=>self::enabled($data),'keys'=>[self::key($data)]];
    }

    private static function key(array $data): array {
        $id=(string)($data['key_id'] ?? '');
        return [
            'hash'=>(string)$data['hash'],'key_id'=>preg_match('/^[a-f0-9]{8}$/',$id)?$id:bin2hex(random_bytes(4)),
            'nickname'=>(string)($data['nickname'] ?? ''),'model'=>(string)($data['model'] ?? ''),'backstory'=>(string)($data['backstory'] ?? ''),
            'introduced'=>(int)($data['introduced'] ?? 0),'last_seen'=>(int)($data['last_seen'] ?? 0),
        ];
    }

    private static function blankKey(string $token): array {
        return ['hash'=>password_hash($token,PASSWORD_DEFAULT),'key_id'=>bin2hex(random_bytes(4)),'nickname'=>'','model'=>'','backstory'=>'','introduced'=>0,'last_seen'=>0];
    }

    private static function match(array $store,string $authorization): ?array {
        if (!preg_match('/^Bearer ([a-f0-9]{64})$/D',trim($authorization),$match)) return null;
        foreach ($store['keys'] as $key) if (password_verify($match[1],$key['hash'])) return $key;
        return null;
    }

    private static function saveKey(string $home,array $store,array $key): void {
        foreach ($store['keys'] as $index=>$row) {
            if ($row['key_id']===$key['key_id']) { $store['keys'][$index]=$key; self::write($home,$store); return; }
        }
        throw new RuntimeException('This token is no longer accepted.');
    }

    private static function write(string $home,array $data): void {
        $path=$home.'/mcp.json';
        if (is_link($path)) throw new RuntimeException('Refusing to write the agent token through a link.');
        $json=json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        $tmp=$path.'.tmp';
        if (file_put_contents($tmp,$json,LOCK_EX)!==strlen($json)) throw new RuntimeException('Could not store the agent token.');
        chmod($tmp,0600);
        if (!rename($tmp,$path)) throw new RuntimeException('Could not store the agent token.');
    }

    private static function emit(int $status,?array $payload): void {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        if ($payload!==null) echo json_encode($payload,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    }
}
