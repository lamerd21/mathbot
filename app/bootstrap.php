<?php
require_once __DIR__.'/core.php';
$config=require __DIR__.'/config.php';
foreach(['bot_token','bot_username','owner_id','webhook_secret','cron_secret','db_dsn','db_user','db_password'] as $key){if(!isset($config[$key])||str_contains((string)$config[$key],'CHANGE_ME'))throw new RuntimeException('Configuration incomplete: '.$key);}
if(strlen($config['cron_secret'])<32||strlen($config['webhook_secret'])<32)throw new RuntimeException('Secrets must be at least 32 characters');
$db=new PDO($config['db_dsn'],$config['db_user'],$config['db_password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
require_once __DIR__.'/bot.php';
$bot=new AttendanceBot($db,$config,static fn()=>require __DIR__.'/config.php');
