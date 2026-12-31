<?php
// All mutations run in the same attendance_state transaction as the update.
trait AttendanceGroups {
 private int $group=0;
 private const EXAMPLES=['1 10:00 12:00','3 10:00 12:00','4 13:00 15:00'];
 private const DEFAULTS=[
  'reminder_enabled'=>'1','reminder_minutes'=>'10','cancel_prompt_time'=>'18:00',
  'attendance_before'=>'10','attendance_after'=>'120','auto_report'=>'1','require_number'=>'1'
 ];

 private function context(int $group): void {
  $this->group=$group;
  $this->settings=[];
 }
 private function settingKey(string $key): string {
  return $this->group===1?$key:"g{$this->group}:$key";
 }
 private function val(string $key): string {
  return $this->settings[$key]??=($this->one('SELECT v FROM settings WHERE k=?',[$this->settingKey($key)])['v']??self::DEFAULTS[$key]);
 }
 private function set(string $key,string $value): void {
  $this->q('INSERT INTO settings(k,v) VALUES(?,?) ON DUPLICATE KEY UPDATE v=VALUES(v)',[$this->settingKey($key),$value]);
  $this->settings[$key]=$value;
 }
 // Initial registration is reused. Admin corrections apply only in the admin's group.
 private const MEMBERS="SELECT u.*,m.joined_at,COALESCE(m.name,u.name) AS name,COALESCE(m.student_number,u.student_number) AS student_number
  FROM users u JOIN group_members m ON m.user_id=u.id JOIN class_groups g ON g.id=m.group_id
  WHERE m.status='active' AND u.suspended=0 AND g.enabled=1 AND m.group_id=? AND (u.role='student' OR (u.role IN ('owner','admin') AND u.current_group=m.group_id))";
 private function member(string $id): ?array {
  return $this->one(self::MEMBERS.' AND u.id=?',[$this->group,$id]);
 }
 private function admins(): array {
  return $this->all(self::MEMBERS." AND u.role IN ('admin','owner')",[$this->group]);
 }
 private function students(): array {
  return $this->all(self::MEMBERS.' AND u.name IS NOT NULL ORDER BY COALESCE(m.name,u.name),u.id',[$this->group]);
 }
 private function groups(array $u): array {
  if($u['role']==='observer')return $this->all('SELECT id FROM class_groups WHERE enabled=1 ORDER BY id');
  return $this->all("SELECT g.id FROM class_groups g JOIN group_members m ON m.group_id=g.id WHERE g.enabled=1 AND m.status='active' AND m.user_id=? ORDER BY g.id" ,[$u['id']]);
 }
 private function groupMenu(array $u,int $offset=0): void {
  $buttons=[];
  $offset=max(0,$offset);
  $groups=$this->groups($u);
  foreach(array_slice($groups,$offset,12) as $row){
   $id=(int)$row['id'];
   $buttons[]=[[(($this->group===$id)?'✓ ':'').$this->groupLabel($id),"group:$id"]];
  }
  $this->navigation($buttons,'groups',$offset,12,count($groups)>$offset+12);
  $hint=$u['role']==='student'?"\nیادآوری‌های همهٔ گروه‌ها طبق تنظیمات هر گروه ارسال می‌شود.":'';
  $this->say($u,"گروه مورد نظر را برای مشاهده انتخاب کنید.$hint",$buttons?$this->kb($buttons):null);
 }
 private function selectGroup(array $u,int $id): void {
  if(!in_array($u['role'],['student','observer'],true))return;
  if(!$this->one('SELECT id FROM class_groups WHERE enabled=1 AND id=?',[$id])||
     ($u['role']==='student'&&!$this->one("SELECT 1 FROM group_members WHERE group_id=? AND user_id=? AND status='active'",[$id,$u['id']]))){
   $this->say($u,'گروه در دسترس نیست.');return;
  }
  $this->context($id);
  $this->q('UPDATE users SET current_group=? WHERE id=?',[$id,$u['id']]);
  $this->say($u,"✅ گروه $id انتخاب شد.",$this->menu($u['role']));
  $this->scheduleMenu($u,false);
 }
 private function askCode(array $u): void {
  $this->state($u,'join');
  $this->say($u,"🔑 کد گروه را از ادمین بگیرید و همین‌جا بفرستید.\nنام، شماره دانشجویی، شناسهٔ تلگرام و زمان حضور شما در اختیار مدیریت این گروه قرار می‌گیرد.\nبرای انصراف /cancel را بفرستید.",['remove_keyboard'=>true]);
 }
 private function entry(array $u,string $input): void {
  if(!$this->globalOption('admin_signup',1)||$this->one("SELECT user_id FROM group_members WHERE user_id=? AND status='pending'",[$u['id']]))$u['admin_blocked']=1;
  if($input==='🎓 دانشجو'||$input==='➕ عضویت در گروه'){$this->askCode($u);return;}
  if($input==='👨‍🏫 ادمین'&&$u['state']==='role'&&!$u['admin_blocked']){
   $this->q('INSERT INTO class_groups(creator_id,join_code) VALUES(?,?)',[$u['id'],strtoupper(bin2hex(random_bytes(6)))]);
   $this->context((int)$this->db->lastInsertId());
   $this->q('INSERT INTO group_members(group_id,user_id) VALUES(?,?)',[$this->group,$u['id']]);
   $this->q("UPDATE users SET role='admin',current_group=? WHERE id=?",[$this->group,$u['id']]);
   $this->state($u,null);
   $this->say($u,"✅ حساب ادمین ساخته شد. فعالیت‌های مدیریتی ثبت می‌شوند.\nاز برنامه هفتگی، «افزودن کلاس» را بزنید.\n".$this->groupInfo(),$this->menu('admin'));
   $this->audit($u,'ساخت گروه مستقل');
   $this->say($u,'برای اینکه دانشجوها گروه را در یادآوری‌ها بشناسند، نامش را انتخاب کنید.',$this->kb([[['✏️ انتخاب نام گروه','groupname']]]));
   return;
  }
  $this->state($u,'role');
  $roles=[['text'=>'🎓 دانشجو']];
  if(!$u['admin_blocked'])$roles[]=['text'=>'👨‍🏫 ادمین'];
  $this->say($u,$u['admin_blocked']?'برای ورود به گروه، دانشجو را انتخاب کنید.':'👋 می‌خواهید به عنوان دانشجو وارد شوید یا ادمین؟ ادمین یک گروه مستقل می‌سازد.',
   ['keyboard'=>[$roles],'resize_keyboard'=>true,'one_time_keyboard'=>true]);
 }

 public function quotas(?int $only=null): array {
  $rows=$this->all("SELECT k,v FROM settings WHERE k IN ('limit_active','limit_weekly')");
  $defaults=array_map('intval',array_column($rows,'v','k'));
  $today=date('Y-m-d');
  $start=date('Y-m-d',strtotime($today.' -'.weekday($today).' days'));
  $end=date('Y-m-d',strtotime($start.' +7 days'));
  $groups=$this->all("SELECT g.id,g.creator_id,g.title,g.capacity,g.daily_messages,g.active_limit,g.weekly_limit,
   (SELECT COUNT(*) FROM group_members m JOIN users u ON m.user_id=u.id WHERE m.group_id=g.id AND m.status='active' AND u.role='student') students,
   (SELECT COUNT(*) FROM schedule s WHERE s.group_id=g.id AND active=1) AS active_count,
   (SELECT COUNT(*) FROM class_creations c WHERE c.group_id=g.id AND c.created_at>=? AND c.created_at<?) AS weekly_count
   FROM class_groups g WHERE g.enabled=1".($only===null?'':' AND g.id=?').' ORDER BY g.id',$only===null?[$start,$end]:[$start,$end,$only]);
  return [$defaults,array_column($groups,null,'id')];
 }
 private function usage(): array {
  [$defaults,$groups]=$this->quotas($this->group);
  $g=$groups[$this->group];
  return [$g['active_count'],$g['active_limit']??$defaults['limit_active'],$g['weekly_count'],$g['weekly_limit']??$defaults['limit_weekly']];
 }
 private function groupInfo(): string {
  $row=$this->one('SELECT join_code FROM class_groups WHERE id=?',[$this->group]);
  $code=$row['join_code'];
  if($code===null){
   $code=strtoupper(bin2hex(random_bytes(6)));
   $this->q('UPDATE class_groups SET join_code=? WHERE id=?',[$code,$this->group]);
  }
  [$active,$max,$created,$weekly]=$this->usage();
  return "🔑 کد عضویت ".$this->groupLabel()." برای دانشجویان:\n$code\nکلاس فعال: $active از $max\nایجاد از شنبه: $created از $weekly (حذف کلاس سهمیه را برنمی‌گرداند).";
 }
 private function saveQuota(string $id,string $active,string $weekly): void {
  foreach([$id,$active,$weekly] as $v)if(!preg_match('/^[0-9]{1,9}$/D',$v))throw new InvalidArgumentException();
  if((int)$active>999999||(int)$weekly>999999)throw new InvalidArgumentException();
  if((int)$id===0){
   $this->q("UPDATE settings SET v=? WHERE k='limit_active'",[$active]);
   $this->q("UPDATE settings SET v=? WHERE k='limit_weekly'",[$weekly]);
  }else{
   if(!$this->one('SELECT 1 FROM class_groups WHERE id=? AND enabled=1',[$id]))throw new InvalidArgumentException();
   $this->q('UPDATE class_groups SET active_limit=?,weekly_limit=? WHERE id=?',[$active,$weekly,$id]);
  }
 }
 private function timeInput(string $text): string {
  return faDigits(str_replace(["\u{2066}","\u{2069}","\u{202a}","\u{202c}"],'',$text));
 }
 private function addClass(array $u,string $text,int $lessonId): void {
  $lesson=$this->lesson($lessonId);
  if(!$lesson){$this->say($u,'درس انتخاب‌شده معتبر نیست.');return;}
  $t=$this->timeInput($text);
  if(!preg_match('/^([0-6])\s+((?:[01]\d|2[0-3]):[0-5]\d)\s+((?:[01]\d|2[0-3]):[0-5]\d)$/D',$t,$m)||$m[2]>=$m[3]){
   $this->say($u,"⚠️ قالب نامعتبر است. نمونه از چپ به راست\n\u{2066}1 10:00 12:00\u{2069}");return;
  }
  [$active,$max,$created,$weekly]=$this->usage();
  if($active>=$max||$created>=$weekly){
   $this->state($u,null);
   $this->say($u,$created>=$weekly?"سقف $weekly بار ایجاد این هفته پر شده است. سهمیه شنبه به وقت ایران تازه می‌شود.":"سقف $max کلاس فعال پر شده است.");
   return;
  }
  $term=$this->term();
  if($term&&$term['last_day']<date('Y-m-d')){
   $this->state($u,null);$this->say($u,'ترم تمام شده است. ترم جدید بسازید.');return;
  }
  $slot=[$this->group,$m[1],$m[2],$m[3]];
  if($this->one('SELECT id FROM schedule WHERE group_id=? AND weekday=? AND active=1 AND ends>? AND starts<?',$slot)){
   $this->state($u,null);
   $this->say($u,'⚠️ این زمان با کلاس دیگری هم‌پوشانی دارد. برای ثبت زمان جدید، «افزودن کلاس» را بزنید یا /cancel را بفرستید.');return;
  }
  $slot[]=$term['id']??0;
  $this->q('INSERT INTO schedule(group_id,weekday,starts,ends,term_id,lesson_id,title,absence_limit,late_after) VALUES(?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE active=1,id=LAST_INSERT_ID(id)',
   [...$slot,$lessonId,$lesson['title'],$lesson['absence_limit'],$lesson['late_after']]);
  $id=(int)$this->db->lastInsertId();
  $this->recordCreation($u,$id);
  $this->q("UPDATE sessions SET status='scheduled',decision=NULL WHERE schedule_id=? AND starts>? AND decision='removed' AND extra=0",[$id,now()]);
  $this->q("DELETE FROM outbox WHERE session_id IN (SELECT id FROM sessions WHERE schedule_id=? AND starts>?) AND kind IN ('reminder','prompt') AND status='skipped'",[$id,now()]);
  $this->q("UPDATE outbox SET status='skipped' WHERE status='pending' AND kind='removed' AND event_key LIKE ?",["removed:$id:%"]);
  $this->announceClass($id,dayName((int)$m[1]),$m[2],$m[3]);
  $this->generate();
  $this->state($u,null);
  $this->say($u,"✅ کلاس هفتگی {$lesson['title']} اضافه شد.\n".$this->groupInfo(),$this->kb([[['نام‌گذاری درس',"title:$id"],['تنظیم درس',"course:$id"]]]));
  $this->audit($u,'افزودن زمان هفتگی',$t);
 }

 private function ready(array $u): bool {
  return !empty($u['name'])&&($this->val('require_number')==='0'||profileComplete($u));
 }
 private function broadcastStudents(): array {
  return array_filter($this->students(),fn($u)=>$u['role']==='student'&&$this->ready($u));
 }
 private function previewBroadcast(array $u,string $body): void {
  if($body===''||mb_strlen($body)>3000){
   $this->say($u,'متن پیام را در ۱ تا ۳۰۰۰ نویسه بفرستید.');return;
  }
  $count=count($this->broadcastStudents());
  if(!$count){$this->state($u,null);$this->say($u,'این گروه هنوز دانشجوی ثبت‌نام‌شده ندارد.');return;}
  $nonce=bin2hex(random_bytes(10));
  $message="📢 پیام ادمین ".$this->groupLabel()."\n\n$body\n\n— مسئولیت محتوای این پیام بر عهدهٔ ادمین ارسال‌کننده است.";
  $this->state($u,'broadcast_confirm',json_encode([$nonce,$message],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
  $this->say($u,"پیش‌نمایش برای $count دانشجوی گروه {$this->group}\nمسئولیت محتوای پیام با شماست. جملهٔ پایانی نیز ارسال می‌شود.\n\n$message",
   $this->kb([[['✅ ارسال به دانشجویان',"send:$nonce"],['انصراف',"discard:$nonce"]]]));
 }
 private function confirmBroadcast(array $u,string $cmd,string $token): void {
  if($u['state']!=='broadcast_confirm'){$this->say($u,'این پیش‌نمایش دیگر معتبر نیست.');return;}
  [$nonce,$message]=json_decode($u['state_data'],true,8,JSON_THROW_ON_ERROR);
  if(!hash_equals($nonce,$token)){$this->say($u,'فقط پیش‌نمایش آخر معتبر است.');return;}
  $this->state($u,null);
  if($cmd==='discard'){$this->say($u,'ارسال لغو شد.');return;}
  $limit=(int)$this->groupRow()['daily_messages'];
  $used=$this->one("SELECT COUNT(*) n FROM broadcasts WHERE group_id=? AND actor=? AND created_at>=?",[$this->group,$u['id'],date('Y-m-d')])['n'];
  if($used>=$limit){$this->say($u,"سقف روزانهٔ $limit پیام پر شده است.");return;}
  $students=$this->broadcastStudents();
  if(!$students){$this->say($u,'گیرنده‌ای وجود ندارد.');return;}
  $this->q('INSERT INTO broadcasts(token,group_id,actor,body,created_at) VALUES(?,?,?,?,?)',[$nonce,$this->group,$u['id'],$message,now()]);
  $count=count($students);
  $this->say($u,"پیام برای $count دانشجو در صف ارسال قرار گرفت.");
  foreach($students as $student){
   $this->queue($student['id'],$message,null,"broadcast:$nonce:".$student['id'],null,'broadcast');
  }
  $this->audit($u,'ارسال پیام گروهی',"$count دانشجو");
 }

 private function studentAttendance(array $u): void {
  $original=$this->group;
  $buttons=[];
  $single=null;
  foreach($this->groups($u) as $g){
   $this->context((int)$g['id']);
   $this->generate();
   foreach($this->openSessions() as $session){
    $single=(int)$session['id'];
    $buttons[]=[[$this->groupLabel()." | ".labelSession($session),'mark:'.$session['id']]];
   }
  }
  $this->context($original);
  if(count($buttons)===1){$this->studentMark($u,$single);return;}
  if($buttons)$this->say($u,'گروه و جلسه را انتخاب کنید.',$this->kb($buttons));
  elseif(!$this->ready($u))$this->beginProfile($u);
  else $this->say($u,'⏳ در حال حاضر ثبت حضور فعال نیست.');
 }
 private function studentMark(array $u,int $id): void {
  $g=$this->one('SELECT sc.group_id FROM sessions s JOIN schedule sc ON sc.id=s.schedule_id
   JOIN class_groups g ON g.id=sc.group_id JOIN group_members m ON m.group_id=g.id
   WHERE s.id=? AND g.enabled=1 AND m.status=\'active\' AND m.user_id=?',[$id,$u['id']]);
  if(!$g){$this->say($u,'جلسه در دسترس نیست.');return;}
  $this->context((int)$g['group_id']);
  $fresh=$this->member((string)$u['id']);
  if(!$this->ready($fresh)){
   $this->q('UPDATE users SET current_group=? WHERE id=?',[$this->group,$u['id']]);
  }
  $this->mark($fresh,$id);
 }
 private function route(array $u,?array $cb,string $text): void {
  $id=(string)$u['id'];
  $role=$u['role'];
  if($role==='owner'||($role==='observer'&&!$u['current_group'])){
   if((int)$u['current_group']!==1)$this->q('UPDATE users SET current_group=1 WHERE id=?',[$id]);
   if($role==='owner')$this->q('INSERT IGNORE INTO group_members(group_id,user_id) VALUES(1,?)',[$id]);
   $u['current_group']=1;
  }
  $this->context((int)$u['current_group']);
  if($u['suspended']){
   $this->context(0);
   $this->queue($id,'دسترسی شما موقتاً تعلیق شده است.',null,null,null,'suspension');return;
  }
  if(!$cb&&preg_match('/^\/start\s+a_(\S+)$/D',$text,$m)){
   $this->state($u,null);$this->redeem($u,$m[1]);return;
  }
  if($role==='student'&&$u['state']==='join'&&!$cb&&!str_starts_with($text,'/')){
   if(!$this->member($id))$this->context(0);
   $this->joinGroup($u,$text);return;
  }
  if($role==='student'&&!$this->member($id)){
   $groups=$this->groups($u);
   if(!$groups){
    $this->context(0);
    if($u['current_group']!==null)$u['admin_blocked']=1;
    $this->entry($u,$cb?'':$text);return;
   }
   $this->context((int)$groups[0]['id']);
   $this->q('UPDATE users SET current_group=? WHERE id=?',[$this->group,$id]);
   $this->state($u,null);
  }
  if($role!=='observer'){
   $u=$this->member($id);
   if(!$u)return;
  }
  if($cb)$this->callback($u,(string)($cb['data']??''));
  else $this->text($u,$text);
 }
}
