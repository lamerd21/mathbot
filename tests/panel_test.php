<?php
// Use a disposable panel clone, never the deployed credentials or backups.
mkdir($panel.'/app/migrations',0700);
foreach(glob(__DIR__.'/../app/migrations/*.sql') as $path)copy($path,$panel.'/app/migrations/'.basename($path));
copy(__DIR__.'/../public/cron.php',$panel.'/public/cron.php');
file_put_contents($panel.'/render.php', <<<'PANEL'
<?php
session_save_path(__DIR__);
session_name('__Host-attendance');
session_start();
$key=require __DIR__.'/app/panel-key.php';
$_SESSION=['auth'=>hash_hmac('sha256',session_id(),$key),'until'=>time()+60,'csrf'=>'test'];
session_write_close();
$_SERVER['HTTPS']='on';
$_SERVER['HTTP_HOST']='example.com';
$_SERVER['SCRIPT_NAME']='/admin.php';
$_GET=json_decode($argv[1],true);
$_POST=json_decode($argv[2],true);
$_SERVER['REQUEST_METHOD']=$_POST?'POST':'GET';
if($_POST)$_POST['csrf']='test';
require __DIR__.($argv[3]==='cron'?'/public/cron.php':'/public/admin.php');
PANEL);
$render=function(array $get,array $post=[],string $file='admin')use($panel){
 $child=proc_open([getenv('PHP_BIN')?:PHP_BINARY,$panel.'/render.php',json_encode($get),json_encode($post),$file],[1=>['pipe','w']],$pipes);
 $html=stream_get_contents($pipes[1]);fclose($pipes[1]);
 if(proc_close($child)!==0||str_contains($html,'Warning:'))throw new RuntimeException('Render error');
 return $html;
};
$panelConfig=function(string $database)use($testConfig,$dsn,$panel){
 $testConfig['db_dsn']=$dsn.';dbname='.$database;
 file_put_contents($panel.'/app/config.php','<?php return '.var_export($testConfig,true).';');
};
$panelConfig('school_test');
foreach(['home','students','admins','complaints','audit','health','backup'] as $page){
 $html=$render(['page'=>$page]);
 verify(str_contains($html,'</body>')&&str_contains($html,'class="active"'),"render signed-in $page tab");
}
$html=$render(['page'=>'messages']);
verify(str_contains($html,'&lt;متن خصوصی&gt;')&&str_contains($html,'پیام قدیمی')&&!str_contains($html,'<متن خصوصی>'),'web history includes current and imported messages, escaped');
$html=$render(['page'=>'backup'],['action'=>'backup']);
$backups=glob($panel.'/app/private-backups/*.sql');
verify(count($backups)===1&&str_contains($html,'ذخیره شد'),'panel snapshot created');
$db->exec('CREATE DATABASE restored CHARACTER SET utf8mb4');
$db->exec('USE restored');
$db->exec(file_get_contents($backups[0]));
verify($scalar('SELECT COUNT(*) FROM lessons')==$scalar('SELECT COUNT(*) FROM school_test.lessons')&&$scalar('SELECT COUNT(*) FROM broadcasts')>=2,'restored backup preserves lessons and messages');
$db->exec('CREATE DATABASE panel_upgrade CHARACTER SET utf8mb4');
$db->exec('USE panel_upgrade');
$db->exec(file_get_contents(__DIR__.'/fixtures/1.3.4.sql'));
$panelConfig('panel_upgrade');
$html=$render(['page'=>'backup'],['action'=>'upgrade','confirm'=>1]);
verify(schemaVersion($db)==='2.0.0'&&str_contains($html,'ارتقای دیتابیس انجام شد')&&count(glob($panel.'/app/private-backups/*.sql'))===2,'1.3.4 through both migrations with panel backup');
$render(['page'=>'health'],['action'=>'options','active'=>'1','weekly'=>'2']);
$cron=fn($n,$key)=>json_decode($render(['part'=>(string)$n,'key'=>$key],[],'cron'),true);
$k1=workerToken($dummy,'1');$k2=workerToken($dummy,'2');
verify(!$cron(2,$k1)['ok']&&$cron(1,$k1)['scheduled']&&$cron(2,$k2)['scheduled']&&$cron(1,$dummy)['scheduled'],'Cron GET credentials are scoped, legacy key still works');
verify($cron('watch',workerToken($dummy,'watch'))['ok'],'independent Cron monitor endpoint');
