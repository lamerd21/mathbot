<?php
foreach(['groups','lessons','membership','school','records','xlsx','workers'] as $module)require_once __DIR__."/$module.php";
final class AttendanceBot {
 use AttendanceGroups, Lessons, Membership, School, Records, Workers;
 private array $settings=[]; private string $event=''; private int $seq=0;
 public function __construct(private PDO $db,private array $cfg,private ?Closure $reloadConfig=null,private ?Closure $transport=null){}
 private function q(string $sql,array $p=[]): PDOStatement {$s=$this->db->prepare($sql);$s->execute($p);return $s;}
 private function one(string $sql,array $p=[]): ?array {return $this->q($sql,$p)->fetch()?:null;}
 private function all(string $sql,array $p=[]): array {return $this->q($sql,$p)->fetchAll();}



 private function user(string $id): ?array {return $this->one('SELECT * FROM users WHERE id=?',[$id]);}
 private function state(array $u,?string $s,?string $d=null): void {
  $this->q("UPDATE outbox SET status='skipped' WHERE status='pending' AND kind='step' AND chat_id=?",[$u['id']]);
  $key='step_until:'.$u['id'];
  if($s===null)$this->q('DELETE FROM settings WHERE k=?',[$key]);
  else $this->q('INSERT INTO settings(k,v) VALUES(?,?) ON DUPLICATE KEY UPDATE v=VALUES(v)',[$key,time()+900]);
  $this->q('UPDATE users SET state=?,state_data=? WHERE id=?',[$s,$d,$u['id']]);
 }
 private function kb(array $rows): array {return ['inline_keyboard'=>array_map(fn($r)=>array_map(fn($b)=>['text'=>$b[0],'callback_data'=>$b[1]],$r),$rows)];}
 private function menu(string $role): array {
  $rows=match($role){
   'owner'=>[['📅 برنامه هفتگی','❌ مدیریت کلاس‌ها'],['👥 دانشجویان','✅ حضور و غیاب'],['📊 گزارش‌ها','🔍 اسامی مشابه'],['⚙️ تنظیمات','🔑 کد گروه'],['📢 پیام به دانشجویان','👤 مدیریت اعضا'],['📆 ترم و تعطیلات','📥 درخواست‌های اصلاح'],['✅ ثبت حضور خودم','👤 پروفایل من']],
   'admin'=>[['📅 برنامه هفتگی','❌ مدیریت کلاس‌ها'],['👥 دانشجویان','✅ حضور و غیاب'],['📊 گزارش‌ها','🔍 اسامی مشابه'],['⚙️ تنظیمات','🔑 کد گروه'],['📢 پیام به دانشجویان','👤 مدیریت اعضا'],['📆 ترم و تعطیلات','📥 درخواست‌های اصلاح'],['✅ ثبت حضور خودم','👤 پروفایل من']],
   'observer'=>[['📋 فعالیت‌های مدیریتی','📊 گزارش‌ها'],['👥 دانشجویان','📅 برنامه هفتگی'],['🔍 اسامی مشابه','👥 گروه‌های من'],['📨 تاریخچه پیام‌ها']],
   default=>[['✅ ثبت حضور','📅 برنامه کلاس‌ها'],['📊 سوابق من','👤 پروفایل من'],['👥 گروه‌های من','➕ عضویت در گروه'],['📝 درخواست اصلاح','💬 امور گروه'],['ℹ️ راهنما']]
  }; return ['keyboard'=>array_map(fn($r)=>array_map(fn($t)=>['text'=>$t],$r),$rows),'resize_keyboard'=>true,'is_persistent'=>true];
 }
 // Local delivery metadata is stored with each part, never passed to Telegram.
 private ?string $actor=null;
 private function queue(string|int $chat,string $text,?array $markup=null,?string $key=null,?int $session=null,string $kind='reply'): void {
  $chat=(string)$chat;
  $user=$this->user($chat);
  if(!$user||(string)$user['chat_id']!==$chat)return;
  $meta=['group'=>$this->group,'actor'=>$this->actor,'recipient'=>$chat,'role'=>$user['role'],'queued_at'=>now()];
  if(in_array($kind,['attendance','reply','report','step','confirm_cancelled','confirm_scheduled','workbook'],true)){
   $meta['expires']=time()+900;
  }
  if($kind==='step')$meta['step']=[$user['state'],$user['state_data']];
  $parts=[];$current='';
  foreach(explode("\n",$text) as $line){
   if(mb_strlen($current)+mb_strlen($line)+1>3500&&$current!==''){$parts[]=$current;$current='';}
   $current.=($current===''?'':"\n").$line;
  }
  if($current!=='')$parts[]=$current;
  $key??=$this->event.':'.(++$this->seq).':'.$chat;
  foreach($parts as $i=>$part){
   $p=['chat_id'=>$chat,'text'=>$part,'_delivery'=>$meta];
   if($markup!==null&&$i===count($parts)-1)$p['reply_markup']=$markup;
   $this->q('INSERT IGNORE INTO outbox(event_key,chat_id,payload,session_id,kind,next_attempt) VALUES(?,?,?,?,?,?)',
    [$key.':'.$i,$chat,json_encode($p,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$session,$kind,now()]);
  }
 }
 private function say(array $u,string $text,?array $markup=null): void {
  $id=(string)$u['id'];
  $kind=$this->user($id)['state']!==null?'step':'reply';
  $this->queue($id,$text,$markup,null,null,$kind);
 }
 private function audit(array $u,string $action,string $details=''): void {
  $details="گروه {$this->group} | ".$details;
  $this->q('INSERT INTO audit(actor,action,details,created_at) VALUES(?,?,?,?)',[$u['id'],$action,$details,now()]);$id=$this->db->lastInsertId();
  foreach($this->cfg['observer_ids']??[] as $oid){$o=$this->user((string)$oid);if($o&&$o['role']==='observer')$this->queue($o['id'],"🔔 فعالیت مدیریتی\n👤 شناسه: {$u['id']}\n📝 $action\n$details\n🕒 ".jalali(now()).' '.date('H:i:s'),null,'audit:'.$id.':'.$oid,null,'audit');}
 }
 private function role(string $id): string {return $id===(string)$this->cfg['owner_id']?'owner':(in_array($id,array_map('strval',$this->cfg['observer_ids']??[]),true)?'observer':'student');}
 private function api(string $method,array $payload): array {
  if($this->transport)return ($this->transport)($method,$payload);
  if($method==='sendDocument'){
   $payload['document']=new CURLStringFile($payload['document'],'attendance.xlsx','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
  }
  $ch=curl_init('https://api.telegram.org/bot'.$this->cfg['bot_token'].'/'.$method);curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$method==='sendDocument'?$payload:json_encode($payload,JSON_UNESCAPED_UNICODE),CURLOPT_HTTPHEADER=>$method==='sendDocument'?[]:['Content-Type: application/json'],CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>10]);$raw=curl_exec($ch);$err=curl_error($ch);$notConnected=in_array(curl_errno($ch),[5,6,7],true);curl_close($ch);return is_string($raw)?(json_decode($raw,true)?:['ok'=>false,'description'=>'Invalid API response']):['ok'=>false,'description'=>$err,'not_connected'=>$notConnected];
 }
 private function eligible(array $row,array $payload): bool {
  $id=(string)$row['chat_id'];
  $meta=$payload['_delivery']??null;
  if(!$meta||($meta['recipient']??null)!==$id||($payload['chat_id']??null)!==$id)return false;
  $user=$this->user($id);
  if(!$user||(string)$user['chat_id']!==$id||$user['role']!==$meta['role'])return false;
  if($row['kind']==='suspension')return (bool)$user['suspended'];
  if($user['suspended'])return false;
  $role=$user['role'];
  if($this->role($id)!==($role==='admin'?'student':$role))return false;
  if(isset($meta['expires'])&&$meta['expires']<=time())return false;
  $kind=$row['kind'];
  if($kind!=='audit'&&$kind!=='demotion'&&$this->group){
   if($role!=='observer'){
    $user=$this->member($id);
    if(!$user)return false;
   }elseif(!$this->one('SELECT id FROM class_groups WHERE enabled=1 AND id=?',[$this->group]))return false;
  }
  if($kind==='membership'||$kind==='verdict')return $role==='student';
  if($kind==='staff')return in_array($role,['admin','owner'],true);
  if($kind==='workbook')return $meta['actor']===$id&&in_array($role,['admin','owner'],true);
  if($kind==='health')return $role==='owner';
  if($kind==='absence')return $role==='student'&&$this->ready($user);
  if($kind==='newclass'){
   $slot=(int)(explode(':',$row['event_key'])[1]??0);
   $c=$this->course($slot);
   if(!$c||!$c['active']||$role!=='student'||!$this->ready($user))return false;
   if(!$row['session_id'])return true;
   $meeting=$this->session((int)$row['session_id']);
   return $meeting&&$meeting['status']==='scheduled'&&$meeting['ends']>now();
  }
  if($kind==='removed'){
   $slot=(int)(explode(':',$row['event_key'])[1]??0);
   return $this->ready($user)&&(bool)$this->one('SELECT id FROM schedule WHERE group_id=? AND id=? AND active=0',[$this->group,$slot]);
  }
  if($kind==='broadcast'){
   $sender=$this->member((string)$meta['actor']);
   return $role==='student'&&$this->ready($user)&&$sender&&in_array($sender['role'],['admin','owner'],true)
    &&$this->role((string)$sender['id'])===($sender['role']==='owner'?'owner':'student');
  }
  if(in_array($kind,['attendance','reply','step','report','confirm_cancelled','confirm_scheduled'],true)&&$meta['actor']!==$id)return false;
  if($kind==='reply'){
   // Old releases sent unbound confirmations as generic replies.
   return !str_starts_with($payload['text'],'✅ حضور شما ثبت شد.')&&!str_starts_with($payload['text'],'ℹ️ حضور شما قبلاً ثبت شده است.');
  }
  if($kind==='step')return $meta['step']===[$user['state'],$user['state_data']];
  if($kind==='audit')return $role==='observer';
  if($kind==='demotion')return $role==='student';
  $admin=in_array($role,['admin','owner'],true);
  if($kind==='duplicate'){
   $pair=explode(':',$row['event_key'])[1]??0;
   return $admin && (bool)$this->one("SELECT id FROM duplicate_pairs WHERE group_id=? AND id=? AND status='pending'",[$this->group,$pair]);
  }
  $s=$this->session((int)$row['session_id']);
  if(!$s)return false;
  $start=strtotime($s['starts']);
  $scheduled=$s['status']==='scheduled';
  $recipient=canSelfAttend($role)&&$this->ready($user);
  return match($kind){
   'attendance'=>$scheduled&&$recipient&&(bool)$this->one('SELECT 1 FROM attendance WHERE session_id=? AND user_id=?',[$s['id'],$id]),
   'report'=>($admin||$role==='observer')&&$scheduled,
   'prompt'=>$admin&&$scheduled&&$s['decision']===null&&substr($s['starts'],0,10)===date('Y-m-d',strtotime('+1 day')),
   'end'=>$admin&&$scheduled&&$this->val('auto_report')==='1'&&time()<strtotime($s['ends'])+86400,
   'reminder'=>$recipient&&$scheduled&&$this->val('reminder_enabled')==='1'&&time()<$start+((int)$this->val('reminder_minutes')===0?60:0),
   'cancelled','scheduled'=>$recipient&&$kind===$s['status']&&time()<strtotime($s['ends']),
   'confirm_cancelled','confirm_scheduled'=>$admin&&$kind==='confirm_'.$s['status'],
   default=>false
  };
 }
 private function refreshMessage(array $row,array &$payload): void {
  if(!in_array($row['kind'],['reminder','end'],true))return;
  $session=$this->session((int)$row['session_id']);
  $label=labelSession($session);
  if($row['kind']==='end'){
   $count=$this->one('SELECT COUNT(*) n FROM attendance WHERE session_id=?',[$session['id']])['n'];
   $payload['text']="📊 گزارش پایان کلاس\n$label\n✅ تعداد حاضرین: $count";
   return;
  }
  $user=$this->member((string)$row['chat_id']);
  $start=strtotime($session['starts']);
  $before=(int)$this->val('attendance_before');
  $minutes=(int)ceil(($start-time())/60);
  $when=$minutes>0?"تا $minutes دقیقه دیگر کلاس شما شروع می‌شود.":'کلاس شما در حال شروع است.';
  $open=date('H:i',$start-$before*60);
  $payload['text']="👋 {$user['name']} عزیز!\n📚 $when\n📅 $label\n✅ ثبت حضور از ساعت $open امکان‌پذیر است.";
  $payload['reply_markup']=$this->kb([[[$minutes>$before?'🕒 ثبت حضور در زمان مجاز':'✅ ثبت حضور','mark:'.$session['id']]]]);
 }
 private function claim(array $row): ?array {
  $payload=json_decode($row['payload'],true);
  $this->context((int)($payload['_delivery']['group']??1));
  if(!isset($payload['_delivery'])&&in_array($row['kind'],['prompt','reminder','end'],true)){
   $this->q('DELETE FROM outbox WHERE id=?',[$row['id']]);
   return null;
  }
  if(!is_array($payload)||!$this->eligible($row,$payload)||($row['kind']==='absence'&&!$this->validateWarning($row,$payload))){
   $this->q("UPDATE outbox SET status='skipped',last_error='delivery check failed' WHERE id=?",[$row['id']]);
   return null;
  }
  $this->refreshMessage($row,$payload);
  if(in_array($row['kind'],['attendance','scheduled','cancelled','reminder','removed','newclass'],true)){
   $tag="\n".$this->groupLabel();
   if(!str_ends_with($payload['text'],$tag))$payload['text'].=$tag;
  }
  // Telegram has no sendMessage idempotency key. A crash after this durable
  // claim must not put an unconfirmed send back into the automatic retry pool.
  $payload['_delivery']['attempted_at']=now();
  $this->q("UPDATE outbox SET status='failed',last_error='delivery_unknown',attempts=attempts+1,payload=? WHERE id=?",
   [json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$row['id']]);
  return $payload;
 }
 private function dispatch(array $row,array $payload): string {
  $meta=$payload['_delivery'];
  unset($payload['_delivery']);
  if($row['kind']==='workbook'){
   [$scope,$id]=explode(':',$payload['text']);
   try{
    $file=$this->workbook((int)$meta['group'],$scope,(int)$id);
    $res=$this->api('sendDocument',['chat_id'=>$payload['chat_id'],'document'=>$file,'caption'=>'گزارش حضور · '.$this->groupLabel()]);
   }catch(Throwable $e){$res=['ok'=>false,'error_code'=>400,'description'=>'Excel generation failed'];}
  }else $res=$this->api('sendMessage',$payload);
  if(!empty($res['ok'])){
   $meta['sent_at']=now();
   $meta['message_id']=$res['result']['message_id']??null;
   $payload['_delivery']=$meta;
   $this->q("UPDATE outbox SET status='sent',last_error=NULL,payload=? WHERE id=?",
     [json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$row['id']]);
   return 'sent';
  }
  $code=(int)($res['error_code']??0);
  if(!$code && empty($res['not_connected']))return 'uncertain';
  $attempt=(int)$row['attempts']+1;
  $delay=max(1,(int)($res['parameters']['retry_after']??min(3600,30*2**min(6,$attempt))));
  $status=($code>=400&&$code<500&&$code!==429)||$attempt>=8?'failed':'pending';
  $this->q('UPDATE outbox SET status=?,next_attempt=?,last_error=? WHERE id=?',
   [$status,date('Y-m-d H:i:s',time()+$delay),mb_substr((string)($res['description']??'error'),0,900),$row['id']]);
  return $code===429?'rate_limited':($status==='pending'?'retry':'failed');
 }
 public function flush(int $limit=20,?int $index=null,?int $count=null,int $seconds=30): array {
  $count??=$this->workerCount();
  $index??=(int)$this->actor%$count;
  $lock="mathbot_delivery_$index";
  $stats=['sent'=>0,'skipped'=>0,'retry'=>0,'failed'=>0,'uncertain'=>0,'rate_limited'=>0,'busy'=>false];
  if((int)$this->one("SELECT GET_LOCK(?,0) AS l",[$lock])['l']!==1){
   $stats['busy']=true;
   return $stats;
  }
  try {
   $deadline=microtime(true)+$seconds;
   for($i=0;$i<$limit&&microtime(true)<$deadline;$i++){
    if((int)$this->one("SELECT GET_LOCK('attendance_state',1) AS l")['l']!==1){
     $stats['busy']=true;
     break;
    }
    try{
     if($count!==$this->workerCount())break;
     $row=$this->one("SELECT * FROM outbox WHERE status='pending' AND next_attempt<=? AND MOD(chat_id,?)=?
      ORDER BY CASE kind WHEN 'attendance' THEN 0 WHEN 'health' THEN 0 WHEN 'broadcast' THEN 3 WHEN 'workbook' THEN 2 ELSE 1 END,id LIMIT 1",[now(),$count,$index]);
     if(!$row)break;
     $this->settings=[];
     if($this->reloadConfig)$this->cfg=($this->reloadConfig)();
     $payload=$this->claim($row);
    }finally{$this->q("SELECT RELEASE_LOCK('attendance_state')");}
    // Keep the recipient partition lock, but never hold the update lock over HTTP.
    $result=$payload===null?'skipped':$this->dispatch($row,$payload);
    $stats[$result]++;
    if($result==='rate_limited')break;
   }
  }finally{$this->q("SELECT RELEASE_LOCK(?)",[$lock]);}
  return $stats;
 }
 public function queueSummary(): array {
  $counts=$this->one("SELECT COUNT(CASE WHEN status='pending' THEN 1 END) pending,
   COUNT(CASE WHEN status='failed' AND last_error='delivery_unknown' THEN 1 END) uncertain,
   COUNT(CASE WHEN status='failed' AND COALESCE(last_error,'')<>'delivery_unknown' THEN 1 END) failed
   FROM outbox WHERE status IN ('pending','failed')");
  return array_map('intval',$counts);
 }
 private function session(int $id): ?array {return $this->one('SELECT s.*,c.title course,c.late_after FROM sessions s JOIN schedule c ON c.id=s.schedule_id WHERE s.id=? AND c.group_id=?',[$id,$this->group]);}
 private function reminderRecipients(): array {return array_filter($this->students(),fn($u)=>$this->ready($u));}

 private function beginProfile(array $u,?int $session=null): void {
  $data=$session===null?null:(string)$session;
  if($u['name']===null){$this->state($u,'name',$data);$this->say($u,'👤 لطفاً نام و نام خانوادگی خود را وارد کنید. پس از ثبت، فقط ادمین می‌تواند نام را اصلاح کند.');}
  elseif($u['student_number']===null){$this->state($u,'student_number',$data);$this->say($u,'🎓 لطفاً شماره دانشجویی خود را وارد کنید. پس از ثبت، فقط ادمین می‌تواند شماره را اصلاح کند.');}
  else{$this->state($u,null);$this->say($u,'🔒 برای اصلاح مشخصات ثبت‌شده با ادمین تماس بگیرید.');}
 }
 private function selfAttendance(array $u): void {
  if(!canSelfAttend($u['role']))return;
  if($u['role']==='student'){$this->studentAttendance($u);return;}
  if(!$this->ready($u)){$this->beginProfile($u);return;}
  $this->generate();$s=$this->openSessions();if(count($s)===1)$this->mark($u,(int)$s[0]['id']);elseif($s)$this->say($u,'📅 جلسه را انتخاب کنید.',$this->kb(array_map(fn($x)=>[[labelSession($x),'mark:'.$x['id']]],$s)));else $this->say($u,'⏳ در حال حاضر ثبت حضور فعال نیست.');
 }
 private function recheckIdentity(string $id): void {
  // Keep confirmed duplicates for historical reports. New cases get new IDs,
  // so buttons from the previous review cannot resolve them.
  $this->q("DELETE FROM duplicate_pairs WHERE group_id=? AND status IN ('pending','distinct') AND (user_a=? OR user_b=?)",[$this->group,$id,$id]);
  $fresh=$this->member($id);
  if($this->ready($fresh))$this->detect($fresh,$fresh['name']);
 }
 private function detect(array $u,string $name): void {
  foreach($this->students() as $other){if((string)$other['id']===(string)$u['id']||!similarIdentity($name,$u['student_number']??null,$other['name'],$other['student_number']))continue;$a=min((int)$u['id'],(int)$other['id']);$b=max((int)$u['id'],(int)$other['id']);
   if(!$this->q('INSERT IGNORE INTO duplicate_pairs(group_id,user_a,user_b) VALUES(?,?,?)',[$this->group,$a,$b])->rowCount())continue;$id=(int)$this->db->lastInsertId();
   foreach($this->admins() as $admin)$this->queue($admin['id'],"⚠️ نام مشابه یا شماره دانشجویی یکسان\n👤 $name | شماره: {$u['student_number']} | حساب: {$u['id']}\n👤 {$other['name']} | شماره: {$other['student_number']} | حساب: {$other['id']}\nآیا این دو حساب متعلق به یک نفر هستند؟",$this->kb([[['⚠️ تکراری است',"dup:$id:duplicate"],['✅ متفاوت هستند',"dup:$id:distinct"]]]),'duplicate:'.$id.':'.$admin['id'],null,'duplicate');
  }
 }
 public function manageAdmins(string $action,string $id='',string $active='',string $weekly=''): ?string {
  if((int)$this->one("SELECT GET_LOCK('attendance_state',10) AS l")['l']!==1)throw new RuntimeException('Busy');
  try{
   $this->db->beginTransaction();
   $this->actor=(string)$this->cfg['owner_id'];
   $this->context(1);
   $owner=['id'=>$this->cfg['owner_id']];
   $link=null;
   switch($action){
    case 'suspend':case 'resume':
     $off=(int)($action==='suspend');
     if(!ctype_digit($id)||$this->role($id)!=='student'||!$this->q("UPDATE users SET suspended=?,state=NULL,state_data=NULL WHERE role='admin' AND id=?",[$off,$id])->rowCount())throw new InvalidArgumentException();
     $this->q('UPDATE class_groups SET enabled=? WHERE creator_id=?',[1-$off,$id]);
     $this->q("UPDATE outbox SET status='skipped' WHERE status='pending' AND (chat_id=? OR (kind='broadcast' AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$._delivery.actor'))=?))",[$id,$id]);
     $this->audit($owner,$off?'تعلیق ادمین':'رفع تعلیق ادمین',$id);break;
    case 'capacity':
     if(!preg_match('/^[0-9]{1,6}$/D',$active)||!preg_match('/^[0-9]{1,5}$/D',$weekly)||!ctype_digit($id))throw new InvalidArgumentException();
     $this->q('UPDATE class_groups SET capacity=?,daily_messages=? WHERE id=?',[$active,$weekly,$id]);
     $this->audit($owner,'سقف دانشجو و پیام',"$id · $active · $weekly");break;
    case 'resolve':
     $this->q('UPDATE complaints SET resolved=1 WHERE id=?',[(int)$id]);
     $this->audit($owner,'رسیدگی به گزارش',$id);break;
    case 'options':
     if(!in_array($active,['0','1'],true)||!in_array($weekly,array_map('strval',range(1,8)),true))throw new InvalidArgumentException();
     $this->set('admin_signup',$active);
     if((int)$weekly!==$this->workerCount()){
      $this->set('cron_workers',$weekly);
      $this->q('DELETE FROM worker_health');
     }
     $this->audit($owner,'ثبت‌نام آزاد و تعداد پردازشگر',"$active · $weekly");break;
    case 'limits':
     $this->saveQuota($id,faDigits($active),faDigits($weekly));
     $this->audit($owner,'تغییر سقف کلاس‌ها',"گروه $id | فعال $active | هفتگی $weekly");
     break;
    case 'reset_limits':
     if(!ctype_digit($id))throw new InvalidArgumentException();
     $this->q('UPDATE class_groups SET active_limit=NULL,weekly_limit=NULL WHERE id=?',[$id]);
     $this->audit($owner,'بازگشت به سقف عمومی',$id);
     break;
    case 'create':
     $token=bin2hex(random_bytes(24));
     $this->q('INSERT INTO invites(token_hash,created_by,expires_at) VALUES(?,?,?)',
      [hash('sha256',$token),$owner['id'],date('Y-m-d H:i:s',time()+86400)]);
     $link='https://t.me/'.$this->cfg['bot_username'].'?start=a_'.$token;
     $this->audit($owner,'ساخت دعوت ادمین از پنل وب');
     break;
    case 'cancel':
     $this->q('UPDATE invites SET expires_at=? WHERE used_by IS NULL AND expires_at>?',[now(),now()]);
     $this->audit($owner,'لغو دعوت‌های فعال از پنل وب');
     break;
    case 'remove':
     if(!ctype_digit($id)||$this->role($id)!=='student'||!$this->q("UPDATE users SET role='student',suspended=0,admin_blocked=1,state=NULL,state_data=NULL WHERE id=? AND role='admin'",[$id])->rowCount())throw new InvalidArgumentException();
     $this->q('UPDATE class_groups SET enabled=0 WHERE creator_id=?',[$id]);
     $this->q("UPDATE outbox SET status='skipped' WHERE chat_id=? AND status='pending'",[$id]);
     $this->audit($owner,'لغو دسترسی ادمین',$id);
     $this->queue($id,'دسترسی شما به دانشجو تغییر کرد.',$this->menu('student'),bin2hex(random_bytes(16)),null,'demotion');
     break;
    default: throw new InvalidArgumentException();
   }
   $this->db->commit();
   return $link;
  }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
  finally{$this->q("SELECT RELEASE_LOCK('attendance_state')");}
 }
 private function redeem(array $u,string $token): void {
  if($u['role']!=='student'){$this->say($u,'ℹ️ این لینک فقط برای حساب عادی قابل استفاده است.');return;}
  if(!preg_match('/^[a-f0-9]{48}$/D',$token)||!$this->q('UPDATE invites SET used_by=?,used_at=? WHERE token_hash=? AND used_by IS NULL AND expires_at>?',[$u['id'],now(),hash('sha256',$token),now()])->rowCount()){$this->say($u,'❌ لینک نامعتبر، منقضی یا مصرف‌شده است.');return;}
  $this->context(1);
  $this->q("INSERT INTO group_members(group_id,user_id) VALUES(1,?) ON DUPLICATE KEY UPDATE status='active'",[$u['id']]);
  $this->q("UPDATE users SET role='admin',current_group=1,state=NULL,state_data=NULL WHERE id=?",[$u['id']]);$this->say($u,'✅ دسترسی ادمین گروه اصلی فعال شد. ℹ️ فعالیت‌های مدیریتی ثبت و قابل بررسی هستند.',$this->menu('admin'));$this->audit($u,'فعال‌سازی دسترسی ادمین');
 }
 private function navigation(array &$buttons,string $prefix,int $offset,int $size,bool $more): void {
  $nav=[];
  if($offset>0)$nav[]=['قبلی',$prefix.':'.max(0,$offset-$size)];
  if($more)$nav[]=['بعدی',$prefix.':'.($offset+$size)];
  if($nav)$buttons[]=$nav;
 }
 private function scheduleMenu(array $u,bool $edit,int $offset=0): void {
  $offset=max(0,$offset);
  $rows=$this->all("SELECT * FROM schedule WHERE active=1 AND group_id=? ORDER BY lesson_id,once_on,weekday,starts LIMIT 13 OFFSET $offset",[$this->group]);
  $text="📅 برنامه هفتگی ".$this->groupLabel()." (ساعت ایران)\n";
  $buttons=[];
  $lastLesson=null;
  foreach(array_slice($rows,0,12) as $s){
   if($lastLesson!==$s['lesson_id']){
    $text.="\n\n📚 ".$this->courseLabel($s);
    $lastLesson=$s['lesson_id'];
    if($edit)$buttons[]=[['⚙️ تنظیم درس · '.$this->courseLabel($s),'course:'.$s['id']]];
   }
   $label=($s['once_on']===self::WEEKLY?dayName((int)$s['weekday']):jalali($s['once_on'])).' '.substr($s['starts'],0,5).' تا '.substr($s['ends'],0,5);
   $text.="\n  • $label";
   if($edit)$buttons[]=[['🗑 حذف '.$this->courseLabel($s).' · '.$label,'sd:'.$s['id']]];
  }
  $this->navigation($buttons,'slots',$offset,12,count($rows)>12);
  if(!$rows)$text.="\nکلاسی برای نمایش نیست.";
  if($edit){
   $text.="\n\n".$this->groupInfo();
   $buttons[]=[['➕ افزودن کلاس','sa'],['📚 کلاس‌های نمونه','examples']];
  }
  $this->say($u,$text,$buttons?$this->kb($buttons):null);
 }
 private function sessionList(array $u,string $mode,int $offset=0): void {
  $this->generate();$offset=max(0,$offset);$past=$mode==='report';$cond=$past?'starts<=?':'starts>?';$sort=$past?'DESC':'ASC';if($mode==='manage')$cond='starts>?';if($mode==='att')$cond='ends>=?';
  $rows=$this->all("SELECT sessions.*,(SELECT title FROM schedule WHERE id=sessions.schedule_id) course FROM sessions WHERE schedule_id IN (SELECT id FROM schedule WHERE group_id=?) AND COALESCE(decision,'')<>'removed' AND $cond ORDER BY starts $sort LIMIT 9 OFFSET $offset",[$this->group,now()]);$b=[];foreach(array_slice($rows,0,8) as $s)$b[]=[[(($s['status']==='cancelled')?'❌ ':'📅 ').labelSession($s),"s:$mode:{$s['id']}"]];$nav=[];if($offset>0)$nav[]=['◀️ قبلی',"page:$mode:".max(0,$offset-8)];if(count($rows)>8)$nav[]=['بعدی ▶️',"page:$mode:".($offset+8)];if($nav)$b[]=$nav;$this->say($u,$rows?'📅 جلسه را انتخاب کنید:':'ℹ️ جلسه‌ای وجود ندارد.',$b?$this->kb($b):null);
 }
 private function openSessions(): array {return array_values(array_filter($this->all("SELECT sessions.*,(SELECT title FROM schedule WHERE id=sessions.schedule_id) course FROM sessions WHERE schedule_id IN (SELECT id FROM schedule WHERE group_id=?) AND status='scheduled' AND starts BETWEEN ? AND ? ORDER BY starts",[$this->group,date('Y-m-d H:i:s',time()-86400),date('Y-m-d H:i:s',time()+86400)]),fn($s)=>attendanceOpen($s,(int)$this->val('attendance_before'),(int)$this->val('attendance_after'))));}
 private function mark(array $u,int $id): void {
  $s=$this->session($id);if(!$s||!attendanceOpen($s,(int)$this->val('attendance_before'),(int)$this->val('attendance_after'))){$this->say($u,'⏳ زمان ثبت حضور این جلسه فعال نیست.');return;}
  if(!canSelfAttend($u['role']))return;
  if(!$this->ready($u)){$this->beginProfile($u,$id);return;}
  $late=$s['late_after']!==null&&time()>strtotime($s['starts'])+60*(int)$s['late_after'];
  $n=$this->q("INSERT IGNORE INTO attendance(session_id,user_id,name,student_number,recorded_at,method,late) VALUES(?,?,?,?,?,'self',?)",[$id,$u['id'],$u['name'],$u['student_number'],now(),(int)$late])->rowCount();if($n&&in_array($u['role'],['admin','owner'],true))$this->audit($u,'ثبت حضور شخصی ادمین',$u['name'].' | '.labelSession($s));
  $r=$this->one('SELECT name,student_number,recorded_at,late FROM attendance WHERE session_id=? AND user_id=?',[$id,$u['id']]);
  if(!$r)throw new RuntimeException('Missing attendance record');
  $number=$r['student_number']??'ثبت نشده';
  $message=($n?'✅ حضور شما ثبت شد.':'ℹ️ حضور شما قبلاً ثبت شده است.').
   "\n👤 {$r['name']}\n🎓 شماره دانشجویی: $number\n📅 ".labelSession($s)."\n🕒 ".substr($r['recorded_at'],11);
  if($r['late'])$message.="\n🕒 با تأخیر";
  $this->queue($u['id'],$message,null,null,$id,'attendance');
 }
 private function changeRestored(array $s): void {
  $this->q("UPDATE sessions SET status='scheduled',decision=NULL WHERE id=?",[$s['id']]);
  $this->q("DELETE FROM outbox WHERE session_id=? AND kind IN ('prompt','reminder') AND status='skipped'",[$s['id']]);
  $this->notifyChange($s,'scheduled');
 }
 private function notifyChange(array $s,string $status): void {
  $id=$s['id'];
  $this->q("UPDATE outbox SET status='skipped' WHERE session_id=? AND status='pending' AND kind IN ('attendance','scheduled','cancelled','confirm_scheduled','confirm_cancelled','report')",[$id]);
  $message=($status==='cancelled'?'❌ کلاس لغو شد.':'✅ کلاس مجدداً برقرار شد.')."\n📅 ".labelSession($s);
  foreach($this->reminderRecipients() as $st)$this->queue($st['id'],$message,null,null,$id,$status);
 }
 private function changeSession(array $u,int $id,string $decision): void {
  $s=$this->session($id);if(!$s||strtotime($s['starts'])<=time()||$s['decision']==='removed'||!$this->one('SELECT id FROM schedule WHERE id=? AND active=1',[$s['schedule_id']])){$this->say($u,'⏳ امکان تغییر جلسه حذف‌شده یا شروع‌شده وجود ندارد.');return;}
  $status=$decision==='cancel'?'cancelled':'scheduled';$this->q('UPDATE sessions SET status=?,decision=? WHERE id=?',[$status,$decision,$id]);if($status==='scheduled'&&$s['status']==='cancelled')$this->q("DELETE FROM outbox WHERE session_id=? AND kind='reminder' AND status='skipped'",[$id]);
  if($status!==$s['status'])$this->notifyChange($s,$status);
  $this->queue($u['id'],($status==='cancelled'?'❌ کلاس لغو شد.':'✅ برگزاری کلاس تأیید شد.')."\n📅 ".labelSession($s),null,null,$id,'confirm_'.$status);$this->audit($u,'تغییر وضعیت جلسه',labelSession($s).' | '.($status==='scheduled'?'برقرار':'لغو'));
 }
 private function report(array $u,int $id,bool $detail): void {
  $s=$this->session($id);if(!$s){$this->say($u,'❌ جلسه پیدا نشد.');return;}if($s['status']==='cancelled'){$this->say($u,'❌ این جلسه لغو شده و حضور معتبر ندارد.');return;}$rows=$this->all("SELECT a.*,a.student_number AS report_number,EXISTS(SELECT 1 FROM duplicate_pairs d WHERE d.group_id=? AND (d.user_a=a.user_id OR d.user_b=a.user_id) AND d.status='duplicate' AND d.reviewed_at<=s.ends) AS flagged FROM attendance a JOIN sessions s ON s.id=a.session_id WHERE a.session_id=? ORDER BY report_number,a.name,a.user_id",[$this->group,$id]);$lines=[];
  if($detail)$lines[]='📊 '.labelSession($s).' | '.count($rows).' حاضر'.($s['status']==='cancelled'?' | لغوشده':'');
  foreach($rows as $r)$lines[]=attendanceReportLine($r,$detail);
  $this->queue($u['id'],$lines?implode("\n",$lines):'ℹ️ هیچ حضوری ثبت نشده است.',null,null,$id,'report');if(in_array($u['role'],['admin','owner'],true))$this->audit($u,'دریافت گزارش '.($detail?'کامل':'ساده'),labelSession($s));
 }
 private function history(array $u,string $mode,int $offset=0): void {
  $offset=max(0,$offset);
  $query=match($mode){
   'audit'=>'SELECT * FROM audit ORDER BY id DESC',
   'mine'=>"SELECT s.*,(SELECT title FROM schedule WHERE id=s.schedule_id) course,a.late,a.recorded_at FROM attendance a JOIN sessions s ON s.id=a.session_id WHERE s.schedule_id IN (SELECT id FROM schedule WHERE group_id=?) AND s.status='scheduled' AND a.user_id=? ORDER BY s.starts DESC,s.id DESC",
   'pairs'=>"SELECT d.*,COALESCE(ma.name,a.name) an,COALESCE(mb.name,b.name) bn,COALESCE(ma.student_number,a.student_number) asn,COALESCE(mb.student_number,b.student_number) bsn FROM duplicate_pairs d JOIN users a ON a.id=d.user_a JOIN users b ON b.id=d.user_b JOIN group_members ma ON ma.group_id=d.group_id AND ma.user_id=a.id JOIN group_members mb ON mb.group_id=d.group_id AND mb.user_id=b.id WHERE d.group_id=? ORDER BY d.id DESC"
  };
  $rows=$this->all("$query LIMIT 11 OFFSET $offset",$mode==='mine'?[$this->group,$u['id']]:($mode==='pairs'?[$this->group]:[]));
  $nav=[];
  if($offset>0)$nav[]=['قبلی','hist:'.$mode.':'.max(0,$offset-10)];
  if(count($rows)>10)$nav[]=['بعدی','hist:'.$mode.':'.($offset+10)];
  $rows=array_slice($rows,0,10);
  $lines=[match($mode){'audit'=>'📋 فعالیت‌های مدیریتی','mine'=>"📊 سوابق حضور گروه {$this->group}",'pairs'=>'🔍 پرونده‌های مشابه'}];
  if(!$rows)$lines[]='موردی ثبت نشده است.';
  foreach($rows as $r){
   if($mode==='audit')$lines[]=jalali($r['created_at']).' '.substr($r['created_at'],11).' | '.$r['actor'].' | '.$r['action'].' | '.$r['details'];
   elseif($mode==='mine')$lines[]=labelSession($r).' | '.substr($r['recorded_at'],11).($r['late']?' | تأخیر':'');
   else {
    $id=$r['id'];$label=['pending'=>'در انتظار بررسی','duplicate'=>'تکراری','distinct'=>'متفاوت'][$r['status']];$this->say($u,"🔍 {$r['an']} | شماره: {$r['asn']} | حساب: {$r['user_a']}\n{$r['bn']} | شماره: {$r['bsn']} | حساب: {$r['user_b']}\nوضعیت: $label",$u['role']==='observer'||$r['status']!=='pending'?null:$this->kb([[['⚠️ تکراری است',"dup:$id:duplicate"],['✅ متفاوت هستند',"dup:$id:distinct"]]]));}
  }
  if($mode!=='pairs'||$nav||!$rows)$this->say($u,implode("\n",$lines),$nav?$this->kb([$nav]):null);
 }
 private function changeSetting(array $u,string $k,string $v): void {
  $labels=['require_number'=>'الزام شماره دانشجویی','reminder_enabled'=>'یادآوری','auto_report'=>'گزارش خودکار','reminder_minutes'=>'دقایق یادآوری','attendance_before'=>'دقایق قبل از شروع','attendance_after'=>'دقایق بعد از شروع','cancel_prompt_time'=>'ساعت پرسش لغو'];
  $display=fn($value)=>in_array($k,['require_number','reminder_enabled','auto_report'],true)?($value==='1'?'روشن':'خاموش'):$value;
  $old=$this->val($k);
  $this->set($k,$v);
  if(in_array($k,['reminder_minutes','reminder_enabled','attendance_before'],true)){
   $this->q("DELETE FROM outbox WHERE session_id IN (SELECT s.id FROM sessions s JOIN schedule sc ON sc.id=s.schedule_id WHERE sc.group_id=?) AND kind='reminder' AND status IN ('pending','skipped')",[$this->group]);
  }
  $this->audit($u,'تغییر تنظیمات',$labels[$k].' از '.$display($old).' به '.$display($v));
 }
 private function settingsMenu(array $u): void {
  $required=$this->val('require_number')==='1'?'اجباری':'اختیاری';
  $r=$this->val('reminder_enabled')==='1'?'روشن':'خاموش';$a=$this->val('auto_report')==='1'?'روشن':'خاموش';$this->say($u,"⚙️ تنظیمات (ساعت ایران)\n🔔 یادآوری: $r\n🕒 دقایق یادآوری: ".$this->val('reminder_minutes')."\n❓ ساعت سؤال لغو: ".$this->val('cancel_prompt_time')."\n✅ ثبت حضور: ".$this->val('attendance_before').' دقیقه قبل تا '.$this->val('attendance_after')." دقیقه بعد از شروع (حداکثر تا پایان)\n📊 گزارش خودکار: $a\n🎓 شماره دانشجویی: $required\nشماره دانشجویی به تشخیص حساب تکراری و جلوگیری از ثبت حضور به‌جای دیگران کمک می‌کند، ولی به‌تنهایی هویت را اثبات نمی‌کند.",$this->kb([[['🎓 تغییر الزام شماره دانشجویی','set:require_number']],[['🔔 تغییر وضعیت یادآوری','set:reminder_enabled']],[['⏱ دقایق یادآوری','set:reminder_minutes'],['❓ ساعت پرسش','set:cancel_prompt_time']],[['قبل از شروع','set:attendance_before'],['بعد از شروع','set:attendance_after']],[['📊 تغییر گزارش خودکار','set:auto_report']]]));
 }
 private function callback(array $u,string $data): void {
  $admin=in_array($u['role'],['admin','owner'],true);$reader=$admin||$u['role']==='observer';$p=explode(':',$data);$cmd=$p[0];
  if($admin&&in_array($cmd,['send','discard'],true)){$this->confirmBroadcast($u,$cmd,$p[1]??'');return;}
  if($admin&&in_array($cmd,['pick','lessons'],true)){$this->lessonSelection($u,$p);return;}
  if($admin&&$cmd==='day'&&$u['state']==='schedule_add'&&preg_match('/^[0-6]$/D',$p[1]??'')){
   $this->state($u,'class_start',$u['state_data'].'|'.$p[1]);$this->say($u,"ساعت شروع را بفرستید. نمونه\n\u{2066}10:00\u{2069}");return;
  }
  if($u['state']==='student_number'&&$this->val('require_number')==='0'&&$cmd==='mark'){
   $this->state($u,null);$u['state']=null;
  }
  if($u['state']!==null){$this->say($u,'ابتدا مرحله فعلی را تکمیل کنید یا برای لغو /cancel را بفرستید.');return;}
  if($this->communityCallback($u,$p,$admin)||($admin&&$this->schoolCallback($u,$p)))return;
  if($cmd==='add_number'&&canSelfAttend($u['role'])&&$u['student_number']===null){$this->beginProfile($u);return;}
  if($cmd==='slots'){$this->scheduleMenu($u,$admin,(int)($p[1]??0));return;}
  if($cmd==='groups'&&!$admin){$this->groupMenu($u,(int)($p[1]??0));return;}
  if($cmd==='group'){$this->selectGroup($u,(int)($p[1]??0));return;}
  if($cmd==='mark'&&$u['role']==='student'){$this->studentMark($u,(int)($p[1]??0));return;}
  if($cmd==='mark'&&canSelfAttend($u['role'])){$this->mark($u,(int)($p[1]??0));return;}
  if($cmd==='hist'){
   $mode=$p[1]??'';
   if(($mode==='mine'&&$u['role']==='student')||($mode==='audit'&&$u['role']==='observer')||($mode==='pairs'&&$reader))$this->history($u,$mode,(int)($p[2]??0));
   return;
  }
  if(!$reader){$this->say($u,'⛔ دسترسی مجاز نیست.');return;}
  if($cmd==='page'&&in_array($p[1]??'',['report','manage','att'],true)&&($admin||$p[1]==='report')){$this->sessionList($u,$p[1],(int)($p[2]??0));return;}
  if($cmd==='s'&&in_array($p[1]??'',['report','manage','att'],true)&&($admin||$p[1]==='report')){$id=(int)($p[2]??0);$s=$this->session($id);if(!$s)return;$b=match($p[1]){'manage'=>[[['✅ برگزاری',"dec:$id:hold"],['❌ لغو',"dec:$id:cancel"]]],'att'=>[[['➕ ثبت دستی',"manual:$id:add"],['➖ حذف دستی',"manual:$id:remove"]],[['📋 حاضرین',"rep:$id:simple"]]],default=>array_merge([[['📋 خروجی ساده',"rep:$id:simple"],['📑 خروجی کامل',"rep:$id:detail"]]],$admin?[[['➕ ثبت دستی',"manual:$id:add"],['➖ حذف دستی',"manual:$id:remove"]]]:[])};if($admin&&$p[1]==='report')$b[]=[['دریافت اکسل جلسه',"xlsx:session:$id"]];$this->say($u,labelSession($s),$this->kb($b));return;}
  if($cmd==='rep'){$this->report($u,(int)($p[1]??0),($p[2]??'')==='detail');return;}
  if(!$admin){$this->say($u,'⛔ دسترسی فقط خواندنی است.');return;}
  if($cmd==='dec'&&in_array($p[2]??'',['hold','cancel'],true)){$this->changeSession($u,(int)$p[1],$p[2]);return;}
  if($cmd==='dup'&&in_array($p[2]??'',['duplicate','distinct'],true)){$id=(int)$p[1];if($this->one('SELECT id FROM duplicate_pairs WHERE group_id=? AND id=? AND status=\'pending\'',[$this->group,$id])){$this->q('UPDATE duplicate_pairs SET status=?,reviewed_by=?,reviewed_at=? WHERE id=?',[$p[2],$u['id'],now(),$id]);$this->say($u,'✅ نتیجه بررسی ثبت شد.');$this->audit($u,'بررسی نام مشابه',"شناسه پرونده: $id | ".($p[2]==='duplicate'?'تکراری':'متفاوت'));}else $this->say($u,'این پرونده قبلاً بررسی شده یا دیگر موجود نیست.');return;}
  if($cmd==='examples'){
   $b=[];
   foreach(self::EXAMPLES as $i=>$slot)$b[]=[['➕ '.dayName((int)$slot[0]).' | '.substr($slot,2,5).' تا '.substr($slot,8),"example:$i"]];
   $this->say($u,'نمونه و سپس درس را انتخاب کنید. پس از تعیین درس، کلاس فعال می‌شود و یک ایجاد از سهمیه مصرف می‌کند.',$this->kb($b));return;
  }
  if($cmd==='example'&&isset(self::EXAMPLES[$p[1]??''])){$this->chooseLesson($u,$p[1]);return;}
  if($cmd==='sa'){$this->chooseLesson($u,'weekly');return;}
  if(in_array($cmd,['sd','sdc'],true)&&!$this->one('SELECT 1 FROM schedule WHERE id=? AND group_id=? AND active=1',[(int)($p[1]??0),$this->group])){$this->say($u,'کلاس فعال پیدا نشد.');return;}
  if($cmd==='sd'){$id=(int)$p[1];$this->say($u,'⚠️ حذف برنامه هفتگی و لغو جلسات آینده؟',$this->kb([[['✅ تأیید حذف',"sdc:$id"]]]));return;}
  if($cmd==='sdc'){
   $id=(int)$p[1];
   $this->q('UPDATE schedule SET active=0 WHERE id=? AND group_id=?',[$id,$this->group]);
   foreach($this->all('SELECT * FROM sessions WHERE schedule_id=? AND starts>?',[$id,now()]) as $s){
    $this->q("UPDATE sessions SET status='cancelled',decision='removed' WHERE id=?",[$s['id']]);
    $this->q("UPDATE outbox SET status='skipped' WHERE session_id=? AND status='pending'",[$s['id']]);
   }
   $this->q("UPDATE outbox SET status='skipped' WHERE status='pending' AND kind='newclass' AND event_key LIKE ?",["newclass:$id:%"]);
   $slot=$this->course($id);
   $title=$this->courseLabel($slot).' · '.($slot['once_on']===self::WEEKLY?dayName((int)$slot['weekday']):jalali($slot['once_on'])).' '.substr($slot['starts'],0,5);
   foreach($this->reminderRecipients() as $st)$this->queue($st['id'],"برنامهٔ $title حذف شد و جلسات آیندهٔ آن برگزار نمی‌شوند.",null,"removed:$id:{$this->event}:{$st['id']}",null,'removed');
   $this->say($u,'✅ برنامه حذف شد.');
   $this->audit($u,'حذف زمان هفتگی',"شناسه: $id");
   return;
  }
  if($cmd==='rename'){$this->state($u,'rename_id');$this->say($u,'👤 شناسه عددی دانشجو را وارد کنید.');return;}
  if($cmd==='number'){$this->state($u,'number');$this->say($u,'شناسه تلگرام دانشجو و شماره دانشجویی جدید را با یک فاصله وارد کنید.');return;}
  if($cmd==='manual'&&ctype_digit($p[1]??'')&&$this->session((int)$p[1])&&in_array($p[2]??'',['add','remove'],true)){$this->state($u,'manual',$p[1].':'.$p[2]);$this->say($u,'👤 شناسه عددی دانشجو را وارد کنید (از منوی دانشجویان).');return;}
  if($cmd==='set'){$k=$p[1]??'';if(in_array($k,['require_number','reminder_enabled','auto_report'],true)){$v=$this->val($k)==='1'?'0':'1';$this->changeSetting($u,$k,$v);$this->settingsMenu($u);}elseif(in_array($k,['reminder_minutes','attendance_before','attendance_after','cancel_prompt_time'],true)){$this->state($u,'setting',$k);$this->say($u,$k==='cancel_prompt_time'?'🕒 ساعت را مانند 18:00 وارد کنید.':'⏱ تعداد دقیقه را وارد کنید (۰ تا ۷۲۰؛ زمان بعد از شروع حداقل ۱).');}return;}
 }
 private function text(array $u,string $text): void {
  $admin=in_array($u['role'],['admin','owner'],true);$reader=$admin||$u['role']==='observer';
  if($text==='/menu')$text='/start';
  if(preg_match('/^\/start(?:\s+(\S+))?$/u',$text,$m)){$this->state($u,null);if($u['role']==='student'&&!$this->ready($u)){$this->say($u,'👋 خوش آمدید! 🎓 نام، شماره دانشجویی، شناسه حساب و زمان ثبت حضور برای مدیریت کلاس ذخیره می‌شوند.',$this->menu('student'));$this->beginProfile($u);}else{$this->say($u,"👋 خوش آمدید! گروه {$this->group}".($admin?' ℹ️ فعالیت‌های مدیریتی ثبت و قابل بررسی هستند.':''),$this->menu($u['role']));}return;}
  if($text==='/cancel'){$this->state($u,null);$this->say($u,'✅ عملیات لغو شد.',$this->menu($u['role']));return;}
  $menus=['📝 درخواست اصلاح','💬 امور گروه','📨 تاریخچه پیام‌ها','👤 مدیریت اعضا','📆 ترم و تعطیلات','📥 درخواست‌های اصلاح','👥 گروه‌های من','➕ عضویت در گروه','🔑 کد گروه','📢 پیام به دانشجویان','📅 برنامه هفتگی','❌ مدیریت کلاس‌ها','👥 دانشجویان','✅ حضور و غیاب','📊 گزارش‌ها','🔍 اسامی مشابه','⚙️ تنظیمات','📋 فعالیت‌های مدیریتی','✅ ثبت حضور','✅ ثبت حضور خودم','📅 برنامه کلاس‌ها','📊 سوابق من','👤 پروفایل من','ℹ️ راهنما'];
  if($u['state']==='student_number'&&$this->val('require_number')==='0'&&in_array($text,$menus,true)){
   $this->state($u,null);$u['state']=null;
  }
  if($u['state']!==null&&in_array($text,$menus,true)){$this->say($u,'ابتدا مرحله فعلی را تکمیل کنید یا برای لغو /cancel را بفرستید.');return;}
  if(in_array($text,$menus,true)){$this->state($u,null);switch($text){
   case '📨 تاریخچه پیام‌ها':if($u['role']==='observer')$this->messages($u);return;
   case '📆 ترم و تعطیلات':if($admin)$this->calendarMenu($u);return;
   case '👤 مدیریت اعضا':if($admin)$this->membershipMenu($u);return;
   case '📥 درخواست‌های اصلاح':if($admin)$this->appealList($u,true);return;
   case '📝 درخواست اصلاح':if($u['role']==='student')$this->appealList($u,false);return;
   case '💬 امور گروه':if($u['role']==='student')$this->say($u,$this->groupLabel(),$this->kb([[['گزارش تخلف ادمین','abuse'],['خروج از گروه','leave']]]));return;
   case '👥 گروه‌های من':if(!$admin)$this->groupMenu($u);return;
   case '➕ عضویت در گروه':if($u['role']==='student')$this->askCode($u);return;
   case '🔑 کد گروه':if($admin)$this->say($u,$this->groupInfo());return;
   case '📢 پیام به دانشجویان':
    if($admin){
     $this->state($u,'broadcast');
     $this->say($u,"متن پیام را برای دانشجویان گروه {$this->group} بفرستید. مسئولیت محتوای پیام با شماست و این توضیح زیر پیام درج می‌شود. پیش از ارسال آن را تأیید خواهید کرد. برای لغو /cancel را بزنید.");
    }
    return;
   case '📅 برنامه هفتگی':if($reader)$this->scheduleMenu($u,$admin);return;
   case '📅 برنامه کلاس‌ها':$this->scheduleMenu($u,false);return;
   case '❌ مدیریت کلاس‌ها':if($admin)$this->sessionList($u,'manage');return;
   case '✅ حضور و غیاب':if($admin)$this->sessionList($u,'att');return;
   case '📊 گزارش‌ها':if($reader)$this->sessionList($u,'report');return;
   case '🔍 اسامی مشابه':if($reader)$this->history($u,'pairs');return;
   case '⚙️ تنظیمات':if($admin)$this->settingsMenu($u);return;
   case '👥 دانشجویان':if($reader){$l=array_map(fn($s)=>$s['name'].' | شماره دانشجویی: '.($s['student_number']??'ثبت نشده').' | شناسه تلگرام: '.$s['id'],$this->students());$this->say($u,'👥 دانشجویان: '.count($l)."\n".implode("\n",$l),$admin?$this->kb([[['✏️ اصلاح نام و نام خانوادگی','rename']],[['🎓 اصلاح شماره دانشجویی','number']]]):null);}return;
   case '📋 فعالیت‌های مدیریتی':if($u['role']==='observer')$this->history($u,'audit');return;
   case '✅ ثبت حضور':case '✅ ثبت حضور خودم':$this->selfAttendance($u);return;
   case '📊 سوابق من':if($u['role']==='student')$this->history($u,'mine');return;
   case '👤 پروفایل من':if(canSelfAttend($u['role'])){if(!$this->ready($u))$this->beginProfile($u);elseif($u['student_number']===null)$this->say($u,"👤 {$u['name']} | گروه {$this->group}\nشماره دانشجویی اختیاری است.",$this->kb([[['ثبت شماره دانشجویی','add_number']]]));else $this->say($u,'👤 '.$u['name']."\n🎓 شماره دانشجویی: {$u['student_number']}\nشناسه: {$u['id']}\nبرای اصلاح مشخصات با ادمین تماس بگیرید.");}return;
   case 'ℹ️ راهنما':$this->say($u,'برای عضویت در چند گروه، «عضویت در گروه» را بزنید. برنامه و سوابق مربوط به گروه انتخابی در «گروه‌های من» است. برای ثبت حضور از دکمه ثبت حضور استفاده کنید. زمان‌بندی بر اساس ساعت ایران است.');return;
  }}
  if($admin&&$this->schoolInput($u,$text))return;
  switch($u['state']){
   case 'abuse':if($u['role']==='student')$this->abuse($u,$text);return;
   case 'appeal':if($u['role']==='student')$this->submitAppeal($u,$text);return;
   case 'name':if(!canSelfAttend($u['role'])||$u['name']!==null)break;$name=preg_replace('/\s+/u',' ',trim($text));if(!preg_match('/^[\p{L}\p{M}\x{200c} -]{3,100}$/u',$name)||!preg_match('/\p{L}.* .*\p{L}/u',$name)){$this->say($u,'⚠️ نام و نام خانوادگی را کامل و بدون عدد وارد کنید.');return;}if(!$this->q('UPDATE users SET name=? WHERE id=? AND name IS NULL',[$name,$u['id']])->rowCount())break;
    $fresh=$this->member((string)$u['id']);
    if($this->ready($fresh)){
     $this->state($u,null);$this->detect($fresh,$fresh['name']);
     $this->say($u,'✅ نام ثبت شد. شماره دانشجویی در این گروه اختیاری است.',$this->menu($u['role']));
     if($u['state_data']!==null)$this->mark($fresh,(int)$u['state_data']);
     return;
    }
    $this->beginProfile($fresh,$u['state_data']===null?null:(int)$u['state_data']);
    return;
   case 'student_number':if(!canSelfAttend($u['role'])||!$u['name']||$u['student_number']!==null)break;$number=normalizeStudentNumber($text);if($number===null){$this->say($u,'⚠️ شماره دانشجویی را فقط با عدد و حداکثر ۳۲ رقم وارد کنید.');return;}$pending=$u['state_data'];if(!$this->q('UPDATE users SET student_number=?,state=NULL,state_data=NULL WHERE id=? AND student_number IS NULL',[$number,$u['id']])->rowCount())break;$this->state($u,null);$fresh=$this->member((string)$u['id']);$this->detect($fresh,$fresh['name']);$this->say($fresh,"✅ ثبت مشخصات انجام شد.\n👤 {$fresh['name']}\n🎓 شماره دانشجویی: $number",$this->menu($fresh['role']));if(in_array($fresh['role'],['admin','owner'],true))$this->audit($fresh,'تکمیل مشخصات حضور شخصی',$fresh['name']);if($pending!==null&&ctype_digit($pending))$this->mark($fresh,(int)$pending);return;
   case 'broadcast':if($admin)$this->previewBroadcast($u,$text);return;
   case 'broadcast_confirm':$this->say($u,'پیش‌نمایش را تأیید کنید یا /cancel را بفرستید.');return;
   case 'choose_lesson':$this->say($u,'یک درس را انتخاب کنید یا /cancel بزنید.');return;
   case 'new_lesson':if($admin)$this->createLesson($u,$text);return;
   case 'class_start':case 'class_end':
    if(!$admin)break;
    $time=$this->timeInput($text);
    if(!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$time)){
     $this->say($u,"ساعت را مانند نمونه بفرستید.\n\u{2066}10:00\u{2069}");return;
    }
    if($u['state']==='class_start'){
     $this->state($u,'class_end',$u['state_data'].' '.$time);
     $this->say($u,"ساعت پایان را بفرستید. نمونه\n\u{2066}12:00\u{2069}");return;
    }
    [$lesson,$dayTime]=explode('|',$u['state_data'],2);
    if(substr($dayTime,2)>=$time){$this->say($u,'ساعت پایان باید بعد از شروع باشد.');return;}
    $this->addClass($u,$dayTime.' '.$time,(int)$lesson);return;
   case 'schedule_add':if($admin)$this->addClass($u,$text,(int)$u['state_data']);return;
   case 'setting':if(!$admin)break;$k=$u['state_data'];$v=faDigits($text);$ok=$k==='cancel_prompt_time'?preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$v):in_array($k,['reminder_minutes','attendance_before','attendance_after'],true)&&ctype_digit($v)&&(int)$v<=720&&($k!=='attendance_after'||(int)$v>=1);if(!$ok){$this->say($u,'⚠️ مقدار نامعتبر است.');return;}$this->changeSetting($u,$k,$v);$this->state($u,null);$this->settingsMenu($u);return;
   case 'rename_id':if(!$admin)break;$id=faDigits($text);$st=ctype_digit($id)?$this->member($id):null;if(!$st||!canSelfAttend($st['role'])||!$st['name']){$this->say($u,'⚠️ دانشجو یافت نشد.');return;}$this->state($u,'rename_name',$id);$this->say($u,'✏️ نام جدید را وارد کنید: '.$st['name']);return;
   case 'number':
    if(!$admin)break;
    if(!preg_match('/^([0-9]+)\s+([0-9]{1,32})$/D',faDigits($text),$m)||!($st=$this->member($m[1]))||!canSelfAttend($st['role'])||!$st['name']||$st['student_number']===null){$this->say($u,'مشخصات معتبر نیست.');return;}
    $this->q('UPDATE group_members SET student_number=? WHERE user_id=? AND group_id=?',[$m[2],$st['id'],$this->group]);
    $this->audit($u,'اصلاح شماره دانشجویی',$st['id'].' | '.$st['student_number'].' ← '.$m[2]);
    if($st['student_number']!==$m[2])$this->recheckIdentity($st['id']);
    $this->state($u,null);$this->say($u,'✅ شماره برای حضورهای بعدی اصلاح شد.');return;
   case 'rename_name':if(!$admin)break;$st=$this->member($u['state_data']);$name=preg_replace('/\s+/u',' ',trim($text));if(!$st||!canSelfAttend($st['role'])||!preg_match('/^[\p{L}\p{M}\x{200c} -]{3,100}$/u',$name)||!preg_match('/\p{L}.* .*\p{L}/u',$name)){$this->say($u,'⚠️ نام کامل معتبر وارد کنید.');return;}$this->q('UPDATE group_members SET name=? WHERE user_id=? AND group_id=?',[$name,$st['id'],$this->group]);if($name!==$st['name'])$this->recheckIdentity($st['id']);$this->state($u,null);$this->say($u,'✅ نام اصلاح شد. سوابق قبلی بدون تغییر باقی ماند.');$this->audit($u,'اصلاح نام دانشجو',$st['name'].' → '.$name.' | '.$st['id']);return;
   case 'manual':if(!$admin)break;[$id,$op]=explode(':',$u['state_data']);$sid=faDigits($text);$st=ctype_digit($sid)?$this->member($sid):null;$s=$this->session((int)$id);if(!$st||!canSelfAttend($st['role'])||!$st['name']||!$s||$s['status']==='cancelled'){$this->say($u,'⚠️ دانشجو یا جلسه معتبر نیست.');return;}if($op==='add'&&!$this->ready($st)){$this->say($u,'⚠️ دانشجو ابتدا باید شماره دانشجویی خود را تکمیل کند.');return;}if($op==='add'&&strtotime($s['starts'])-((int)$this->val('attendance_before'))*60>time()){$this->say($u,'⏳ هنوز زمان ثبت حضور این جلسه نرسیده است.');return;}if($op==='add')$changed=$this->q("INSERT IGNORE INTO attendance(session_id,user_id,name,student_number,recorded_at,method) VALUES(?,?,?,?,?,'manual')",[$id,$st['id'],$st['name'],$st['student_number'],now()])->rowCount();else $changed=$this->q('DELETE FROM attendance WHERE session_id=? AND user_id=?',[$id,$st['id']])->rowCount();
    if($changed)$this->q('UPDATE sessions SET absence_checked=0 WHERE id=?',[$id]);
    if($changed&&$op==='remove')$this->q("UPDATE outbox SET status='skipped' WHERE kind='attendance' AND session_id=? AND chat_id=? AND status='pending'",[$id,$st['id']]);
    $this->state($u,null);$this->say($u,$changed?'✅ تغییر ثبت شد.':'ℹ️ تغییری انجام نشد.');if($changed)$this->audit($u,$op==='add'?'ثبت دستی حضور':'حذف دستی حضور',$st['name'].' | '.labelSession($s));return;
  }
  if($u['role']==='student'&&!$this->ready($u)){$this->beginProfile($u);}else $this->say($u,'ℹ️ یکی از گزینه‌های منو را انتخاب کنید.',$this->menu($u['role']));
 }
 public function update(array $update): void {
  if(!isset($update['update_id']))return;$m=$update['message']??null;$cb=$update['callback_query']??null;$from=$m['from']??$cb['from']??null;$chat=$m['chat']??$cb['message']['chat']??null;if(!$from||!$chat||$chat['type']!=='private'||!empty($from['is_bot']))return;$id=(string)$from['id'];
  if(!ctype_digit($id)||$id!==(string)$chat['id']||($m&&$cb))return;
  $this->actor=$id;
  $this->event='update:'.$update['update_id'];$this->seq=0;
  if($cb&&preg_match('/^mark:([0-9]+)$/D',$cb['data']??'',$match)&&$this->quickCheckin($id,(int)$match[1],(int)$update['update_id'])){
   $this->api('answerCallbackQuery',['callback_query_id'=>$cb['id']]);return;
  }
  if((int)$this->one("SELECT GET_LOCK('attendance_state',10) AS l")['l']!==1)throw new RuntimeException('Busy');
  try{$this->db->beginTransaction();if(!$this->q('INSERT IGNORE INTO processed_updates(id,created_at) VALUES(?,?)',[$update['update_id'],now()])->rowCount()){$this->db->commit();return;}
   $role=$this->role($id);$this->q('INSERT IGNORE INTO users(id,chat_id,role,created_at) VALUES(?,?,?,?)',[$id,$chat['id'],$role,now()]);$u=$this->user($id);
   if((string)$u['chat_id']!==$id)throw new RuntimeException('Invalid private chat mapping');
   if($role!=='student'&&$u['role']!==$role||$role==='student'&&in_array($u['role'],['owner','observer'],true)){$this->q('UPDATE users SET role=?,state=NULL,state_data=NULL WHERE id=?',[$role,$id]);$u=$this->user($id);}
   $this->context((int)$u['current_group']);
   if($u['state']!==null){
    $expires=(int)($this->one('SELECT v FROM settings WHERE k=?',['step_until:'.$id])['v']??0);
    if($expires<=time()){
     $this->state($u,null);
     $u=$this->user($id);
     if(!$cb&&$u['current_group']&&!str_starts_with(trim($m['text']??''),'/')){
      $this->say($u,'⌛ مهلت مرحله قبلی تمام شد. دوباره از منو شروع کنید.',$this->menu($u['role']));
      $this->db->commit();
      return;
     }
    }
   }
   if($cb||isset($m['text']))$this->route($u,$cb,trim($m['text']??''));
   $this->db->commit();
  }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}finally{$this->q("SELECT RELEASE_LOCK('attendance_state')");}
  if($cb)$this->api('answerCallbackQuery',['callback_query_id'=>$cb['id']]);
  if(isset($m['text'])&&(preg_match('/^\/start(?:\s|$)/',$m['text'])||$m['text']==='/menu')){$commands=[['command'=>'menu','description'=>'منوی اصلی'],['command'=>'start','description'=>'شروع']];$this->api('setMyCommands',['commands'=>$commands,'scope'=>['type'=>'chat','chat_id'=>$chat['id']]]);}
 }
 public function cron(int $index=0,?int $count=null): bool {
  $count??=$this->workerCount();
  if($index<0||$index>=$count||$count!==$this->workerCount())return false;
  $lock="mathbot_schedule_$index";
  if((int)$this->one("SELECT GET_LOCK(?,0) AS l",[$lock])['l']!==1)return false;
  $this->actor=null;$this->event='cron:'.date('YmdHi').':'.$index;$this->seq=0;
  try{
   $this->q("INSERT INTO worker_health(worker,started_at) VALUES(?,?) ON DUPLICATE KEY UPDATE started_at=VALUES(started_at)",[$index,now()]);
   $groups=$this->all("SELECT id FROM class_groups WHERE enabled=1 AND MOD(id-1,?)=? AND id IN (SELECT group_id FROM schedule)",[$count,$index]);
   foreach($groups as $g){
    if($count!==$this->workerCount())return false;
    $this->db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    $this->db->beginTransaction();
    $this->context((int)$g['id']);
    if($this->one('SELECT id FROM class_groups WHERE id=? AND enabled=1 LOCK IN SHARE MODE',[$this->group]))$this->scheduleGroup();
    $this->db->commit();
   }
   return true;
  }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
  finally{$this->q("SELECT RELEASE_LOCK(?)",[$lock]);}
 }
 private function scheduleGroup(): void {
   $this->generate();$this->checkAbsences();$tomorrow=date('Y-m-d',strtotime('+1 day'));$today=date('Y-m-d');$t=time();$admins=$this->admins();
   foreach($this->all("SELECT sessions.*,(SELECT title FROM schedule WHERE id=sessions.schedule_id) course FROM sessions WHERE schedule_id IN (SELECT id FROM schedule WHERE group_id=?) AND starts>=? AND starts<? AND status='scheduled'",[$this->group,date('Y-m-d 00:00:00',strtotime('-1 day')),date('Y-m-d 00:00:00',strtotime('+2 days'))]) as $s){$id=(int)$s['id'];$start=strtotime($s['starts']);$end=strtotime($s['ends']);$label=labelSession($s);$date=substr($s['starts'],0,10);
    if($date===$tomorrow&&date('H:i')>=$this->val('cancel_prompt_time')&&$s['decision']===null)foreach($admins as $a)$this->queue($a['id'],"📅 فردا کلاس دارید.\n$label\nآیا کلاس لغو شود؟ در صورت عدم پاسخ، کلاس برگزار می‌شود.",$this->kb([[['✅ برگزار می‌شود',"dec:$id:hold"],['❌ لغو کلاس',"dec:$id:cancel"]]]),"prompt:$id:{$a['id']}",$id,'prompt');
    if($this->val('reminder_enabled')==='1'&&$t>=$start-(int)$this->val('reminder_minutes')*60&&$t<$start+((int)$this->val('reminder_minutes')===0?60:0)){foreach($this->reminderRecipients() as $st){
     $this->queue($st['id'],"🔔 یادآوری کلاس\n$label",null,"reminder:$id:{$st['id']}",$id,'reminder');
    }}
    if($this->val('auto_report')==='1'&&$t>=$end&&$t<$end+86400){$n=$this->one('SELECT COUNT(*) n FROM attendance WHERE session_id=?',[$id])['n'];foreach($admins as $a)$this->queue($a['id'],"📊 گزارش پایان کلاس\n$label\n✅ تعداد حاضرین: $n",$this->kb([[['📋 خروجی ساده',"rep:$id:simple"],['📑 خروجی کامل',"rep:$id:detail"]]]),"end:$id:{$a['id']}",$id,'end');}
   }
 }
}
