<?php
declare(strict_types=1);

// One independent archive pass per digest and parser revision, shared across tabs.
final class BrowserRead {
    const VERSION=1;

    static function asset(string $name): void {
        $source=match($name) {
            'pdf'=>'PDFJS_LIBRARY',
            'engine'=>'PDFJS_ENGINE',
            'worker'=>'PDFJS_READER',
            default=>null
        };
        if (!$source) { http_response_code(404); return; }
        header('Content-Type: text/javascript; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; script-src 'self'; connect-src 'none'");
        header('Cache-Control: private, max-age=3600');
        $bytes=base64_decode($source,true);
        echo $name==='worker'?$bytes:gzdecode($bytes);
    }

    static function candidates(Pilot $db): Generator {
        $rows=$db->sql("SELECT j.* FROM jobs j LEFT JOIN archive_reads r ON r.digest=j.digest AND r.version=?
            WHERE j.place>0 AND j.stage='extract' AND j.object<>'' AND j.digest<>'' AND j.remote IS NULL
            AND j.status IN ('found','gap') AND (r.digest IS NULL OR r.state='active')
            ORDER BY j.status='gap' DESC, j.year DESC,j.place",[self::VERSION]);
        foreach ($rows as $row) {
            if ($row['status']==='found' && !reportGaps($row)) continue;
            if ($row['status']==='gap' && preg_match('/checksum|duplicate|identity|already retrieved/i',$row['reason']??'')) continue;
            if ($row['object']!==ReportStore::objectKey($row['year'],$row['symbol'],$row['digest'])) continue;
            yield $row;
        }
    }

    static function counts(Pilot $db): array {
        $counts=['waiting'=>iterator_count(self::candidates($db)),'updated'=>0,'unchanged'=>0,'review'=>0];
        foreach ($db->sql('SELECT state,count(*) AS n FROM archive_reads WHERE version=? GROUP BY state',[self::VERSION]) as $row) {
            $counts[$row['state']]=$row['n'];
        }
        return $counts;
    }

    static function claim(Pilot $db): array {
        $db->sql('BEGIN IMMEDIATE');
        try {
            if (!in_array($db->state(),['running','finished'],true)) return ['paused'=>true];
            if ($db->sql("SELECT 1 FROM archive_reads WHERE state='active' AND expires>? LIMIT 1",[time()])->fetchColumn()) return ['busy'=>true];
            foreach (self::candidates($db) as $j) {
                $lease=bin2hex(random_bytes(16));
                $db->sql("INSERT OR REPLACE INTO archive_reads(digest,version,state,lease,expires)
                    VALUES(?,?,'active',?,?)",[$j['digest'],self::VERSION,$lease,time()+300]);
                return ['lease'=>$lease,'digest'=>$j['digest'],'symbol'=>$j['symbol'],'year'=>$j['year'],
                    'page'=>$j['status']==='found'?(int)$j['page']:null];
            }
            return ['empty'=>true];
        } finally { $db->sql('COMMIT'); }
    }

    static function job(Pilot $db,string $lease): array {
        if (!preg_match('/^[a-f0-9]{32}$/D',$lease)) throw new RuntimeException('Unknown task.');
        $j=$db->sql("SELECT j.* FROM jobs j JOIN archive_reads r ON r.digest=j.digest
            WHERE r.lease=? AND r.state='active' AND r.expires>? AND r.version=?
            AND j.stage='extract' AND j.status IN ('gap','found')",[$lease,time(),self::VERSION])->fetch();
        if (!$j || $j['object']!==ReportStore::objectKey($j['year'],$j['symbol'],$j['digest'])) throw new RuntimeException('Task expired.');
        return $j;
    }

    static function finish(Pilot $db,string $lease,?array $answer): array {
        $j=self::job($db,$lease);
        $state='review';
        if ($answer) {
            if (!hash_equals($j['digest'],(string)($answer['sha256']??''))) throw new RuntimeException('Checksum mismatch.');
            try {
                $state=$db->acceptReading($j['year'],$j['place'],$answer,$j['status']==='found',true)?'updated':'unchanged';
            } catch (PDOException $e) { throw $e; }
            catch (RuntimeException $e) {
                if ($e->getMessage()==='Worker busy.') return ['busy'=>true];
                // Preserve the original evidence on ambiguous or incomplete readings.
            }
        }
        $db->sql('UPDATE archive_reads SET state=?,lease=NULL,expires=0 WHERE lease=?',[$state,$lease]);
        return ['outcome'=>$state];
    }

    static function serve(Pilot $db,string $home,string $task): void {
        header('Cache-Control: no-store');
        header('Content-Type: application/json');
        $lease=(string)($_POST['lease']??'');
        try {
            if ($task==='claim_read') {
                $reply=self::claim($db);
            } elseif ($task==='read_copy') {
                $j=self::job($db,$lease);
                $config=ReportStore::load($home);
                if (!$config) throw new RuntimeException('Storage unavailable.');
                if (!ReportStore::allow($home)) { http_response_code(429); echo '{"wait":true}'; return; }
                $path=$home.'/browser-read-'.bin2hex(random_bytes(12));
                try {
                    PilotSource::fetchStored($config,$j['object'],$path);
                    if (!hash_equals($j['digest'],hash_file('sha256',$path))) throw new RuntimeException('Checksum mismatch.');
                    header('Content-Type: application/octet-stream');
                    header('X-Content-Type-Options: nosniff');
                    header('Content-Disposition: attachment; filename="report.pdf"');
                    readfile($path);
                } finally { if (is_file($path)) unlink($path); }
                return;
            } elseif ($task==='release_read') {
                $db->sql("DELETE FROM archive_reads WHERE state='active' AND lease=?",[$lease]);
                $reply=['released'=>true];
            } else {
                $raw=$_POST['reading']??'';
                $answer=is_string($raw) && strlen($raw)<=2000000 ? json_decode($raw,true,8) : null;
                if (!is_array($answer) && ($_POST['review']??'')!=='1') throw new RuntimeException('Invalid reading.');
                $reply=self::finish($db,$lease,$answer);
            }
        } catch (Throwable $e) {
            http_response_code(409);
            $reply=['error'=>'Archive step unavailable. Check the saved report and connection.'];
        }
        echo json_encode($reply,JSON_THROW_ON_ERROR);
    }
}
