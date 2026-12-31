<?php
ini_set('display_errors','0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
try {
    $method=$_SERVER['REQUEST_METHOD']??'';
    if(!in_array($method,['GET','POST'],true)){
        header('Allow: GET, POST');
        http_response_code(405);
        exit('{"ok":false}');
    }
    require_once __DIR__.'/../app/core.php';
    $cfg=require __DIR__.'/../app/config.php';
    $secret=$cfg['cron_secret']??'';
    $header=$_SERVER['HTTP_AUTHORIZATION']??$_SERVER['REDIRECT_HTTP_AUTHORIZATION']??'';
    $key=$_GET['key']??null;
    $https=(!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off') || ($_SERVER['SERVER_PORT']??0)==443;
    $part=(string)($_GET['part']??'1');
    if(!preg_match('/^(?:[1-8]|watch)$/D',$part)){http_response_code(400);exit('{"ok":false}');}
    $authorized=is_string($secret) && strlen($secret)>=32 && (
        hash_equals('Bearer '.$secret,$header) ||
        ($method==='GET' && $https && is_string($key) && (hash_equals(workerToken($secret,$part),$key)||hash_equals($secret,$key)))
    );
    if(!$authorized){
        http_response_code(403);
        exit('{"ok":false}');
    }
    require __DIR__.'/../app/bootstrap.php';
    $count=$bot->workerCount();
    if($part==='watch'){
        $missing=$bot->monitor();
        $bot->flush(4,(int)$cfg['owner_id']%$count,$count,5);
        echo json_encode(['ok'=>!$missing,'missing'=>$missing,'checked_at'=>now()]);exit;
    }
    $index=(int)$part-1;
    if($index>=$count){http_response_code(400);exit('{"ok":false,"inactive":true}');}
    if(!$bot->cron($index,$count)){
        http_response_code(503);exit('{"ok":false,"busy":true}');
    }
    $delivery=$bot->flush(200,$index,$count,20);
    $bot->heartbeat($index,$delivery);
    $missing=$bot->monitor();
    $queue=$bot->queueSummary();
    $pending=$bot->pendingWorker($index,$count);
    $ok=!$delivery['busy']&&!$delivery['failed']&&!$delivery['uncertain']
        &&!$delivery['retry']&&!$delivery['rate_limited']&&!$pending;
    echo json_encode(['ok'=>$ok,'scheduled'=>true,'part'=>$index+1,'workers'=>$count,'missing'=>$missing,
        'delivery'=>$delivery,'pending_here'=>$pending,'queue'=>$queue,'timezone'=>'Asia/Tehran','checked_at'=>now()]);
} catch(Throwable $e){
    error_log('Attendance cron error: '.get_class($e));
    http_response_code(500);
    echo '{"ok":false}';
}
