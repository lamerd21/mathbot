<?php
trait Workers {
 public function globalOption(string $key,int $default): int {
  return (int)($this->one('SELECT v FROM settings WHERE k=?',[$key])['v']??$default);
 }
 public function workerCount(): int {
  return max(1,min(8,$this->globalOption('cron_workers',1)));
 }
 public function heartbeats(): array {
  return array_column($this->all('SELECT * FROM worker_health'),null,'worker');
 }
 public function monitor(): array {
  $missing=[];
  $beats=$this->heartbeats();
  $count=$this->workerCount();
  for($i=0;$i<$count;$i++){
   $last=$beats[$i]['last_ok']??null;
   if(!$last||strtotime($last)<time()-240){
    $missing[]=$i+1;
    $this->q('INSERT IGNORE INTO worker_health(worker,started_at) VALUES(?,?)',[$i,now()]);
    $since=$last??($beats[$i]['started_at']??now());
    if(strtotime($since)>time()-240)continue;
    $owner=(string)$this->cfg['owner_id'];
    if(!$this->user($owner))continue;
    if(!$this->q('UPDATE worker_health SET alerted_at=? WHERE worker=? AND (alerted_at IS NULL OR alerted_at<?)',[now(),$i,date('Y-m-d H:i:s',time()-3600)])->rowCount())continue;
    $this->context(0);
    $this->queue($owner,'⚠️ بیش از چهار دقیقه از آخرین اجرای موفق زمان‌بند شماره '.($i+1).' گذشته است. پنل را بررسی کنید.',null,"health:$i:".time(),null,'health');
   }
  }
  return $missing;
 }
 public function heartbeat(int $index,array $stats): void {
  $this->q('INSERT INTO worker_health(worker,last_ok,last_delivery) VALUES(?,?,?) ON DUPLICATE KEY UPDATE last_ok=VALUES(last_ok),last_delivery=VALUES(last_delivery),alerted_at=NULL',[$index,now(),json_encode($stats)]);
 }
 public function pendingWorker(int $index,int $count): int {
  return (int)$this->one("SELECT COUNT(*) n FROM outbox WHERE status='pending' AND MOD(chat_id,?)=?",[$count,$index])['n'];
 }
 // A plain check-in has no wizard or admin mutations. Lock that user and
 // take shared locks on their membership and session until receipt commit.
 private function quickCheckin(string $uid,int $sid,int $update): bool {
  if($this->role($uid)!=='student')return false;
  $this->db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
  $this->db->beginTransaction();
  try{
   $user=$this->one("SELECT * FROM users WHERE id=? AND chat_id=? AND role='student' AND suspended=0 AND state IS NULL FOR UPDATE",[$uid,$uid]);
   if(!$user)return false;
   $row=$this->one("SELECT c.group_id FROM sessions s JOIN schedule c ON c.id=s.schedule_id
    JOIN class_groups g ON g.id=c.group_id JOIN group_members m ON m.group_id=g.id
    WHERE s.id=? AND g.enabled=1 AND m.status='active' AND m.user_id=? LOCK IN SHARE MODE",[$sid,$uid]);
   if(!$row)return false;
   $this->context((int)$row['group_id']);
   $u=$this->member($uid);
   if(!$u||!$this->ready($u))return false;
   if($this->q('INSERT IGNORE INTO processed_updates(id,created_at) VALUES(?,?)',[$update,now()])->rowCount())$this->mark($u,$sid);
   $this->db->commit();
   return true;
  }finally{if($this->db->inTransaction())$this->db->rollBack();}
 }
}
