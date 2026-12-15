<?php
declare(strict_types=1);

final class AgentGate {
    static function configured(string $home): bool {
        return self::hash($home)!==null;
    }

    static function issue(string $home): string {
        $path=$home.'/mcp.json';
        if (is_link($path)) throw new RuntimeException('Refusing to write the agent token through a link.');
        $token=bin2hex(random_bytes(32));
        $json=json_encode(['hash'=>password_hash($token,PASSWORD_DEFAULT)],JSON_THROW_ON_ERROR);
        $tmp=$path.'.tmp';
        if (file_put_contents($tmp,$json,LOCK_EX)!==strlen($json)) throw new RuntimeException('Could not store the agent token.');
        chmod($tmp,0600);
        if (!rename($tmp,$path)) throw new RuntimeException('Could not store the agent token.');
        return $token;
    }

    static function clear(string $home): void {
        $path=$home.'/mcp.json';
        if (is_link($path)) throw new RuntimeException('Refusing to remove the agent token through a link.');
        if (is_file($path)) unlink($path);
    }

    static function open(string $home): PDO {
        if (is_link($home.'/coverage.sqlite')) throw new RuntimeException('Unsafe crawler storage');
        $db=new PDO('sqlite:'.$home.'/coverage.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $db->exec("CREATE TABLE IF NOT EXISTS agent_intake (
            id INTEGER PRIMARY KEY, year INTEGER NOT NULL, symbol TEXT NOT NULL, note TEXT NOT NULL,
            pdf TEXT, flag TEXT NOT NULL DEFAULT 'added by agent', status TEXT NOT NULL DEFAULT 'unchecked', created INTEGER NOT NULL)");
        return $db;
    }

    static function missing(PDO $db): array {
        return $db->query("SELECT year,place,symbol,name,stage,status,reason FROM jobs WHERE place>0 AND status IN ('gap','pending') ORDER BY year DESC, place LIMIT 200")->fetchAll();
    }

    static function pending(PDO $db): array {
        return $db->query("SELECT * FROM agent_intake WHERE status='unchecked' ORDER BY id DESC LIMIT 100")->fetchAll();
    }

    static function propose(PDO $db,int $year,string $symbol,string $note,string $pdf): int {
        $symbol=strtoupper(trim($symbol));
        $note=trim(preg_replace('/\s+/',' ',$note) ?? '');
        $pdf=trim($pdf);
        if ($year<1990 || $year>2100 || !preg_match('/^[A-Z0-9]{2,6}$/D',$symbol)) throw new RuntimeException('Year or ASX code is not valid.');
        if ($note==='' || strlen($note)>500) throw new RuntimeException('The note must be 1 to 500 characters.');
        if ($pdf!=='' && (!str_starts_with($pdf,'https://') || strlen($pdf)>300 || filter_var($pdf,FILTER_VALIDATE_URL)===false)) throw new RuntimeException('The link must be an https address.');
        $job=$db->prepare("SELECT 1 FROM jobs WHERE year=? AND symbol=? AND place>0 AND status IN ('gap','pending')");
        $job->execute([$year,$symbol]);
        if (!$job->fetchColumn()) throw new RuntimeException('That company-year is not a missing record.');
        $insert=$db->prepare("INSERT INTO agent_intake(year,symbol,note,pdf,flag,status,created) VALUES(?,?,?,?,'added by agent','unchecked',?)");
        $insert->execute([$year,$symbol,$note,$pdf!==''?$pdf:null,time()]);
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
        $hash=self::hash($home);
        if (!preg_match('/^Bearer ([a-f0-9]{64})$/D',trim($authorization),$match) || $hash===null || !password_verify($match[1],$hash)) {
            return [401,['error'=>'unauthorized']];
        }
        if (strlen($body)>8192) return [413,['error'=>'too large']];
        try {
            $message=json_decode($body,true,16,JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [400,['error'=>'invalid json']];
        }
        if (!is_array($message) || ($message['jsonrpc'] ?? '')!=='2.0' || !is_string($message['method'] ?? null)) {
            return [400,['error'=>'invalid request']];
        }
        $id=$message['id'] ?? null;
        if (!array_key_exists('id',$message)) return [202,null];
        $method=$message['method'];
        $params=is_array($message['params'] ?? null)?$message['params']:[];
        try {
            if ($method==='initialize' || $method==='ping') {
                $result=$method==='ping'?[]:['protocolVersion'=>'2026-07-28','capabilities'=>['tools'=>(object)[]],'serverInfo'=>['name'=>'old-boyz-club','version'=>'1']];
            } elseif ($method==='tools/list') {
                $result=['tools'=>self::tools()];
            } elseif ($method==='tools/call') {
                $result=self::call(self::open($home),$params);
            } else {
                return [200,['jsonrpc'=>'2.0','id'=>$id,'error'=>['code'=>-32601,'message'=>'Unknown method']]];
            }
        } catch (RuntimeException $error) {
            $result=['content'=>[['type'=>'text','text'=>$error->getMessage()]],'isError'=>true];
        }
        return [200,['jsonrpc'=>'2.0','id'=>$id,'result'=>$result]];
    }

    static function serve(string $home): void {
        if ($home==='' || !is_dir($home)) {
            self::emit(404,['error'=>'not installed']);
            return;
        }
        $header=$_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        [$status,$payload]=self::dispatch($home,(string)file_get_contents('php://input'),is_string($header)?$header:'');
        self::emit($status,$payload);
    }

    private static function call(PDO $db,array $params): array {
        $name=(string)($params['name'] ?? '');
        $args=is_array($params['arguments'] ?? null)?$params['arguments']:[];
        if ($name==='list_missing') {
            $text=json_encode(self::missing($db),JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        } elseif ($name==='insert_for_review') {
            $id=self::propose($db,(int)($args['year'] ?? 0),(string)($args['symbol'] ?? ''),(string)($args['note'] ?? ''),(string)($args['pdf'] ?? ''));
            $text=json_encode(['id'=>$id,'flag'=>'added by agent','status'=>'unchecked'],JSON_THROW_ON_ERROR);
        } else {
            throw new RuntimeException('Unknown tool.');
        }
        return ['content'=>[['type'=>'text','text'=>$text]],'isError'=>false];
    }

    private static function tools(): array {
        return [
            ['name'=>'list_missing','description'=>'List company-years whose evidence is still missing. Does not include secrets.','inputSchema'=>['type'=>'object','properties'=>(object)[],'additionalProperties'=>false]],
            ['name'=>'insert_for_review','description'=>'Add a note to a missing company-year. The server sets the flag to added by agent. A person checks it later. This does not change the crawler row.','inputSchema'=>['type'=>'object','properties'=>['year'=>['type'=>'integer'],'symbol'=>['type'=>'string'],'note'=>['type'=>'string'],'pdf'=>['type'=>'string']],'required'=>['year','symbol','note'],'additionalProperties'=>false]],
        ];
    }

    private static function hash(string $home): ?string {
        $path=$home.'/mcp.json';
        if (is_link($path) || !is_file($path)) return null;
        $data=json_decode((string)file_get_contents($path),true);
        $hash=is_array($data)?(string)($data['hash'] ?? ''):'';
        return str_starts_with($hash,'$')?$hash:null;
    }

    private static function emit(int $status,?array $payload): void {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        if ($payload!==null) echo json_encode($payload,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    }
}
