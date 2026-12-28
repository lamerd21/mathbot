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
    $cfg=require __DIR__.'/../app/config.php';
    $secret=$cfg['cron_secret']??'';
    $header=$_SERVER['HTTP_AUTHORIZATION']??$_SERVER['REDIRECT_HTTP_AUTHORIZATION']??'';
    $key=$_GET['key']??null;
    $https=(!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off') || ($_SERVER['SERVER_PORT']??0)==443;
    $authorized=is_string($secret) && strlen($secret)>=32 && (
        hash_equals('Bearer '.$secret,$header) ||
        ($method==='GET' && $https && is_string($key) && hash_equals($secret,$key))
    );
    if(!$authorized){
        http_response_code(403);
        exit('{"ok":false}');
    }
    require __DIR__.'/../app/bootstrap.php';
    if(!$bot->cron()){
        http_response_code(503);
        exit('{"ok":false,"busy":true}');
    }
    $delivery=$bot->flush(1000);
    $queue=$bot->queueSummary();
    $ok=!$delivery['busy']&&!$delivery['failed']&&!$delivery['uncertain']
        &&!$delivery['retry']&&!$delivery['rate_limited']&&!$queue['pending'];
    echo json_encode(['ok'=>$ok,'scheduled'=>true,'delivery'=>$delivery,'queue'=>$queue,
        'timezone'=>'Asia/Tehran','checked_at'=>now()]);
} catch(Throwable $e){
    error_log('Attendance cron error: '.get_class($e));
    http_response_code(500);
    echo '{"ok":false}';
}
