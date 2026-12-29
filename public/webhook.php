<?php
// Configure Telegram setWebhook with this URL and the matching secret_token.
header('Content-Type: application/json; charset=utf-8');
if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){http_response_code(405);echo '{"ok":false}';exit;}
try {
 $cfg=require __DIR__.'/../app/config.php';
 $secret=$_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN']??'';
 if(!is_string($secret)||strlen($cfg['webhook_secret']??'')<32||!hash_equals($cfg['webhook_secret'],$secret)){http_response_code(403);echo '{"ok":false}';exit;}
 $update=json_decode(file_get_contents('php://input',false,null,0,1048576),true,512,JSON_THROW_ON_ERROR);if(!is_array($update)){http_response_code(400);exit;}
 require __DIR__.'/../app/bootstrap.php';$bot->update($update);
 if($bot->globalOption('monitor_check',0)<time()-60){
  $db->prepare("INSERT INTO settings(k,v) VALUES('monitor_check',?) ON DUPLICATE KEY UPDATE v=VALUES(v)")->execute([time()]);
  $bot->monitor();
 }
 echo '{"ok":true}';
 if(function_exists('fastcgi_finish_request')){fastcgi_finish_request();try{$bot->flush(4);}catch(Throwable $e){error_log('Attendance outbox error: '.get_class($e));}}
 // On other SAPIs, the cron drains the durable outbox. Try a short flush for immediate replies.
 else {try{$bot->flush(2);}catch(Throwable $e){error_log('Attendance outbox error: '.get_class($e));}}
} catch(Throwable $e){error_log('Attendance webhook error: '.get_class($e).' code '.$e->getCode());http_response_code(500);echo '{"ok":false}';}
