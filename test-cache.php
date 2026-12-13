<?php
declare(strict_types=1);
define('OBC_NETWORK_TEST',true);
require __DIR__.'/public/index.php';

$dir = sys_get_temp_dir().'/obc-test-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
$parsed = $fetched = 0;
$parse = static function ($body) use (&$parsed) {
    ++$parsed;
    if ($body==='invalid') throw new RuntimeException('Incomplete');
    return strtoupper($body);
};
$fetch = static function ($url,$headers) use (&$fetched) {
    ++$fetched;
    if (($fetched>1) !== isset($headers['etag'])) throw new Exception('Wrong conditional headers');
    return [
        'status'=>[200,304,200,200,429,200][$fetched-1],
        'body'=>['first','','first','second','','invalid'][$fetched-1],
        'validators'=>['etag'=>'If-None-Match: "test"'],
    ];
};
$run = fn($ttl)=>cachedSource($dir,'example',$ttl,$parse,$fetch,fn($message)=>null)['value'];
try {
    foreach ([[0,1,1,'FIRST'],[3600,1,1,'FIRST'],[0,2,1,'FIRST'],[0,3,1,'FIRST'],[0,4,2,'SECOND']] as [$ttl,$calls,$count,$expected]) {
        if ($run($ttl)!==$expected || $fetched!==$calls || $parsed!==$count) throw new Exception('Unexpected work');
    }
    foreach (['429','Incomplete'] as $message) {
        try { $run(0); throw new Exception('Accepted failure'); }
        catch (RuntimeException $e) { if (!str_contains($e->getMessage(),$message)) throw $e; }
        if ($run(3600)!=='SECOND') throw new Exception('Lost valid cache');
    }
    echo "PASS fresh, conditional, identical, changed, rate-limited and incomplete documents\n";
} finally {
    foreach (glob($dir.'/*') as $path) unlink($path);
    rmdir($dir);
}
