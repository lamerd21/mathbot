<?php
// Only run from scripts/test.sh with its temporary local socket.
if(PHP_SAPI!=='cli'||empty($argv[1]))exit(2);
require __DIR__.'/../app/core.php';
require __DIR__.'/../app/bot.php';
$db=new PDO('mysql:unix_socket='.$argv[1].';charset=utf8mb4','root','',[
 PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false
]);
if(isset($argv[2])){
 $db->exec('USE attendance_load');
 $bot=new AttendanceBot($db,['owner_id'=>'1'],null,static fn()=>['ok'=>true]);
 for($i=(int)$argv[2];$i<=(int)$argv[3];$i+=12){
  $id=$i+2000;
  $bot->update(['update_id'=>10000*(int)$argv[3]+$i,'callback_query'=>['id'=>(string)$id,'from'=>['id'=>$id],
   'message'=>['chat'=>['id'=>$id,'type'=>'private']],'data'=>'mark:'.$argv[4]]]);
 }
 exit;
}
$db->exec('CREATE DATABASE attendance_load CHARACTER SET utf8mb4');
$db->exec('USE attendance_load');
$db->exec(file_get_contents(__DIR__.'/../app/schema.sql'));
$db->beginTransaction();
$add=$db->prepare("INSERT INTO users(id,chat_id,name,student_number,created_at,current_group) VALUES(?,?,'دانشجوی آزمون',?,?,1)");
for($i=1;$i<=1000;$i++)$add->execute([2000+$i,2000+$i,(string)$i,now()]);
$db->exec('UPDATE class_groups SET capacity=1000 WHERE id=1');
$db->exec('INSERT INTO group_members(group_id,user_id) SELECT 1,id FROM users');
$db->commit();
foreach([100,500,1000] as $n){
 $db->prepare('INSERT INTO sessions(schedule_id,starts,ends) VALUES(1,?,?)')->execute([date('Y-m-d H:i:s',time()-$n),date('Y-m-d H:i:s',time()+3600)]);
 $session=$db->lastInsertId();
 $children=[];$started=microtime(true);
 for($i=1;$i<=12;$i++)$children[]=proc_open([getenv('PHP_BIN')?:PHP_BINARY,__FILE__,$argv[1],(string)$i,(string)$n,$session],[], $pipes);
 foreach($children as $child)if(proc_close($child)!==0)throw new RuntimeException("Worker failed for $n");
 $seconds=round(microtime(true)-$started,2);
 $records=$db->query("SELECT COUNT(*) FROM attendance WHERE session_id=$session")->fetchColumn();
 $receipts=$db->query("SELECT COUNT(DISTINCT chat_id) FROM outbox WHERE kind='attendance' AND session_id=$session")->fetchColumn();
 if($records!=$n||$receipts!=$n)throw new RuntimeException("Incomplete $records / $receipts of $n");
 echo "PASS load $n distinct check-ins / 12 concurrent processes / $seconds seconds incl. startup\n";
}
