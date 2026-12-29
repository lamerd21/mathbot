<?php
trait School {
 private const WEEKLY='1000-01-01';
 private function term(): ?array {
  return $this->one('SELECT t.* FROM terms t JOIN class_groups g ON t.group_id=g.id AND t.id=g.term_id WHERE g.id=?',[$this->group]);
 }
 private function course(int $id): ?array {
  return $this->one('SELECT c.* FROM schedule c JOIN class_groups g ON c.group_id=g.id AND c.term_id=g.term_id WHERE c.id=? AND c.group_id=?',[$id,$this->group]);
 }
 private function courseLabel(array $row): string {
  return $row['title']?:'درس '.$row['id'];
 }
 private function courseMenu(array $u,int $id): void {
  $c=$this->course($id);
  if(!$c){$this->say($u,'درس پیدا نشد.');return;}
  $late=$c['late_after']===null?'خاموش':$c['late_after'].' دقیقه';
  $threshold=$c['absence_limit']?:'خاموش';
  $b=[[['نام درس',"title:$id"],['هشدار غیبت',"threshold:$id"],['تأخیر',"late:$id"]],
      [['جلسه جبرانی',"extra:$id"],['اکسل درس',"xlsx:course:$id"]]];
  $this->say($u,$this->courseLabel($c)."\nهشدار غیبت: $threshold\nتأخیر پس از شروع: $late",$this->kb($b));
 }
 private function calendarMenu(array $u): void {
  $g=$this->groupRow();$t=$this->term();
  $current=$t?$t['title'].' · '.jalali($t['first_day']).' تا '.jalali($t['last_day']):'بدون محدودیت زمانی';
  $b=[[['ترم تازه','newterm'],['ترم تازه با کپی برنامه','copyterm']],
      [['تک‌جلسه‌ای','once'],['تقویم تعطیلی‌ها','holidays']],
      [['اکسل کل ترم','xlsx:term:'.$g['term_id']],['آرشیو ترم‌ها','archives:0']]];
  $this->say($u,"📆 ".$this->groupLabel()."\n$current\nبرای نام، غیبت، تأخیر و جبرانی، در برنامه هفتگی «تنظیم درس» را انتخاب کنید.",$this->kb($b));
 }
 private function archiveMenu(array $u,int $offset): void {
  $offset=max(0,$offset);
  $terms=$this->all("SELECT * FROM terms WHERE group_id=? ORDER BY id DESC LIMIT 9 OFFSET $offset",[$this->group]);
  $b=[];
  foreach(array_slice($terms,0,8) as $t)$b[]=[['اکسل '.$t['title'],'xlsx:term:'.$t['id']]];
  if(!$offset)$b[]=[['اکسل قبل از اولین ترم','xlsx:term:0']];
  $this->navigation($b,'archives',$offset,8,count($terms)>8);
  $this->say($u,'برای دریافت پروندهٔ حضور ترم انتخاب کنید. گزارش تک‌جلسه‌ای نیز در «گزارش‌ها» باقی می‌ماند.',$this->kb($b));
 }
 private function holidays(array $u,int $offset=0): void {
  $offset=max(0,$offset);
  $days=$this->all("SELECT day_off,title FROM holidays WHERE group_id=? ORDER BY day_off DESC LIMIT 9 OFFSET $offset",[$this->group]);
  $mode=$this->groupRow()['official_days']?'روشن':'خاموش';
  $b=[[['تغییر تعطیلات ثابت','official'],['افزودن تاریخ','holiday']]];
  foreach(array_slice($days,0,8) as $d)$b[]=[['حذف '.jalali($d['day_off']).' · '.$d['title'],'workday:'.$d['day_off']]];
  $this->navigation($b,'holidays',$offset,8,count($days)>8);
  $this->say($u,"تعطیلات ثابت شمسی ایران: $mode\n۱ تا ۴، ۱۲ و ۱۳ فروردین، ۱۴ و ۱۵ خرداد، ۲۲ بهمن و ۲۹ اسفند. تاریخ‌های قمری و تعطیلی‌های دیگر را جداگانه اضافه کنید. تغییر تقویم فقط روی جلسات آینده اثر می‌گذارد.",$this->kb($b));
 }
 private function generate(): void {
  $g=$this->groupRow();$term=$this->term();$today=date('Y-m-d');
  if($term&&$term['last_day']<$today){
   $this->q('UPDATE schedule SET active=0,archived=1 WHERE group_id=? AND term_id=? AND active=1',[$this->group,$g['term_id']]);return;
  }
  $this->q("UPDATE schedule SET active=0 WHERE group_id=? AND active=1 AND once_on<>'1000-01-01' AND TIMESTAMP(once_on,ends)<?",[$this->group,now()]);
  $slots=$this->all('SELECT * FROM schedule WHERE active=1 AND group_id=? AND term_id=? LOCK IN SHARE MODE',[$this->group,$g['term_id']]);
  if(!$slots)return;
  $holidays=array_column($this->all('SELECT day_off FROM holidays WHERE group_id=? AND day_off>=?',[$this->group,$today]),'day_off');
  $values=[];$params=[];
  foreach($slots as $c){
   if($c['once_on']!==self::WEEKLY)continue;
   $delta=((int)$c['weekday']-weekday($today)+7)%7;
   for($i=$delta;$i<=14;$i+=7){
    $date=date('Y-m-d',strtotime("+$i days"));
    if($date.' '.$c['ends']<now())continue;
    if($term&&($date<$term['first_day']||$date>$term['last_day']))continue;
    if(in_array($date,$holidays,true)||($g['official_days']&&solarHoliday($date)))continue;
    $values[]='(?,?,?)';
    array_push($params,$c['id'],$date.' '.$c['starts'],$date.' '.$c['ends']);
   }
  }
  if($values)$this->q('INSERT IGNORE INTO sessions(schedule_id,starts,ends) VALUES'.implode(',',$values),$params);
 }
 private function refreshHolidays(array $u): void {
  $g=$this->groupRow();
  $days=array_column($this->all('SELECT day_off FROM holidays WHERE group_id=?',[$this->group]),'day_off');
  $rows=$this->all("SELECT s.*,c.title course FROM sessions s JOIN schedule c ON c.id=s.schedule_id WHERE c.group_id=? AND c.active=1 AND s.starts>? AND (s.status='scheduled' OR s.decision='holiday')",[$this->group,now()]);
  foreach($rows as $s){
   $date=substr($s['starts'],0,10);
   $off=in_array($date,$days,true)||($g['official_days']&&solarHoliday($date));
   if($off&&$s['status']==='scheduled'){
    $this->q("UPDATE sessions SET status='cancelled',decision='holiday' WHERE id=?",[$s['id']]);
    $this->notifyChange($s,'cancelled');
   }elseif(!$off&&$s['decision']==='holiday')$this->changeRestored($s);
  }
  $this->generate();
  $this->audit($u,'تغییر تعطیلات');
  $this->holidays($u);
 }
 private function schoolCallback(array $u,array $p): bool {
  $cmd=$p[0];$id=(int)($p[1]??0);
  switch($cmd){
   case 'course':$this->courseMenu($u,$id);return true;
   case 'archives':$this->archiveMenu($u,$id);return true;
   case 'xlsx':$this->requestWorkbook($u,$p[1]??'',(int)($p[2]??-1));return true;
   case 'threshold':case 'late':case 'title':case 'extra':
    if(!$this->course($id))return true;
    $prompt=match($cmd){
     'title'=>'نام درس را در حداکثر ۴۰ نویسه بفرستید.',
     'threshold'=>'بعد از چند غیبت هشدار ارسال شود؟ پیش‌فرض ۲ است. برای خاموش کردن ۰ بفرستید.',
     'late'=>'حضور پس از چند دقیقه تأخیر محسوب شود؟ عدد ۰ تا ۷۲۰ یا «خاموش» را بفرستید.',
     'extra'=>"تاریخ، شروع و پایان جلسه جبرانی را بفرستید.\n\u{2066}1406/02/10 10:00 12:00\u{2069}"
    };
    $this->ask($u,$cmd,$prompt,(string)$id);return true;
   case 'once':$this->chooseLesson($u,'once');return true;
   case 'holidays':$this->holidays($u,$id);return true;
   case 'holiday':$this->ask($u,'holiday','تاریخ و توضیح را بفرستید، مانند ۱۴۰۶/۰۲/۱۰ تعطیلی دانشگاه');return true;
   case 'workday':
    $day=schoolDate($p[1]??'');
    if($day)$this->q('DELETE FROM holidays WHERE group_id=? AND day_off=?',[$this->group,$day]);
    $this->refreshHolidays($u);return true;
   case 'official':
    $this->q('UPDATE class_groups SET official_days=1-official_days WHERE id=?',[$this->group]);
    $this->refreshHolidays($u);return true;
   case 'newterm':case 'copyterm':
    $this->ask($u,$cmd,"شروع، پایان و نام ترم را در یک پیام بفرستید.\n\u{2066}1406/07/01 1406/10/30\u{2069} پاییز\nبا ثبت، برنامهٔ قبلی بایگانی می‌شود. کپی برنامهٔ هفتگی از سهمیهٔ ایجاد کم می‌کند. شروع ترم باید از امروز به بعد و پس از پایان ترم قبلی باشد.");return true;
  }
  return false;
 }
 private function startTerm(array $u,string $text,bool $copy): void {
  $parts=preg_split('/\s+/u',$text,3);
  $start=schoolDate($parts[0]);$end=schoolDate($parts[1]??'');$title=trim($parts[2]??'');
  $g=$this->groupRow();$old=$this->term();
  if(!$title||mb_strlen($title)>40||!$start||!$end||$start<date('Y-m-d')||$end<$start||($old&&$start<=$old['last_day'])){
   $this->say($u,'تاریخ‌ها یا نام ترم معتبر نیستند.');return;
  }
  if($old&&$old['last_day']>=date('Y-m-d')){$this->say($u,'ترم فعلی هنوز تمام نشده است. برای انصراف /cancel را بفرستید.');return;}
  $rows=$copy?$this->all("SELECT * FROM schedule WHERE group_id=? AND term_id=? AND once_on='1000-01-01' AND (active=1 OR archived=1)",[$this->group,$g['term_id']]):[];
  [, $max,$used,$weekly]=$this->usage();
  if(count($rows)>$max||($rows&&$used+count($rows)>$weekly)){$this->say($u,'ظرفیت یا سهمیه برای کپی کافی نیست.');return;}
  $this->q('INSERT INTO terms(group_id,title,first_day,last_day) VALUES(?,?,?,?)',[$this->group,$title,$start,$end]);
  $id=(int)$this->db->lastInsertId();
  $this->q("UPDATE sessions s JOIN schedule c ON c.id=s.schedule_id SET s.status='cancelled',s.decision='removed' WHERE c.group_id=? AND c.term_id=? AND s.starts>?",[$this->group,$g['term_id'],now()]);
  $this->q('UPDATE schedule SET active=0,archived=1 WHERE group_id=? AND active=1',[$this->group]);
  $this->q('UPDATE class_groups SET term_id=? WHERE id=?',[$id,$this->group]);
  foreach($rows as $r){
   $this->q('INSERT INTO schedule(group_id,term_id,weekday,starts,ends,title,absence_limit,late_after,lesson_id) VALUES(?,?,?,?,?,?,?,?,?)',
    [$this->group,$id,$r['weekday'],$r['starts'],$r['ends'],$r['title'],$r['absence_limit'],$r['late_after'],$r['lesson_id']]);
   $this->recordCreation($u,(int)$this->db->lastInsertId());
  }
  $this->generate();$this->state($u,null);
  $this->audit($u,'شروع ترم',$title);
  foreach($this->reminderRecipients() as $st)if($st['role']==='student'){
   $this->queue($st['id'],$this->groupLabel()."\nترم $title از ".jalali($start)." تا ".jalali($end)." تعریف شد. برنامهٔ کلاس‌ها را بررسی کنید.",null,"term:$id:".$st['id'],null,'verdict');
  }
  $this->calendarMenu($u);
 }
 private function recordCreation(array $u,int $id): void {
  $this->q('INSERT INTO class_creations(group_id,actor,schedule_id,created_at) VALUES(?,?,?,?)',[$this->group,$u['id'],$id,now()]);
 }
 private function singleSession(array $u,string $raw,int $parent): void {
  $fields=preg_split('/\s+/u',$this->timeInput($raw),4);
  $date=schoolDate($fields[0]);$start=$fields[1]??'';$end=$fields[2]??'';$name=trim($fields[3]??'');
  $valid='/^(?:[01]\d|2[0-3]):[0-5]\d$/D';
  $term=$this->term();$g=$this->groupRow();
  $course=$parent?$this->course($parent):null;
  $lesson=$parent?null:$this->lesson((int)$u['state_data']);
  if(!$parent)$name=$lesson['title']??'';
  if(!$date||!preg_match($valid,$start)||!preg_match($valid,$end)||$start>=$end||"$date $start"<=now()||
     ($term&&($date<$term['first_day']||$date>$term['last_day']))||(!$parent&&(!$name||mb_strlen($name)>40))||
     ($parent&&(!$course||!$course['active']||$course['once_on']!==self::WEEKLY))){
   $this->say($u,'تاریخ آینده، محدودهٔ ترم، نام و ساعت‌ها را بررسی کنید.');return;
  }
  if(($g['official_days']&&solarHoliday($date))||$this->one('SELECT 1 FROM holidays WHERE group_id=? AND day_off=?',[$this->group,$date])){
   $this->say($u,'این تاریخ تعطیل است.');return;
  }
  if($this->one("SELECT id FROM schedule WHERE group_id=? AND active=1 AND weekday=? AND once_on IN ('1000-01-01',?) AND starts<? AND ends>?",[$this->group,weekday($date),$date,$end,$start])||
     $this->one("SELECT s.id FROM sessions s JOIN schedule c ON s.schedule_id=c.id WHERE c.group_id=? AND s.status='scheduled' AND s.starts<? AND s.ends>?",[$this->group,"$date $end","$date $start"])){
   $this->say($u,'کلاس دیگری در این زمان وجود دارد.');return;
  }
  [$active,$max,$used,$weekly]=$this->usage();
  if((!$parent&&$active>=$max)||$used>=$weekly){$this->say($u,'سهمیه کافی نیست.');return;}
  if(!$parent){
   $this->q('INSERT INTO schedule(group_id,term_id,weekday,starts,ends,title,once_on,lesson_id,absence_limit,late_after) VALUES(?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE active=1,title=VALUES(title),id=LAST_INSERT_ID(id)',
    [$this->group,$g['term_id'],weekday($date),$start,$end,$name,$date,$lesson['id'],$lesson['absence_limit'],$lesson['late_after']]);
   $parent=(int)$this->db->lastInsertId();
  }
  $this->q("INSERT INTO sessions(schedule_id,starts,ends,extra) VALUES(?,?,?,1) ON DUPLICATE KEY UPDATE status='scheduled',decision=NULL,ends=VALUES(ends)",[$parent,"$date $start","$date $end"]);
  $session=$this->one('SELECT id FROM sessions WHERE schedule_id=? AND starts=?',[$parent,"$date $start"])['id'];
  $this->announceClass($parent,jalali($date),$start,$end,(int)$session);
  $this->recordCreation($u,$parent);$this->state($u,null);
  $this->audit($u,'ایجاد جلسه موردی',"$date $start");$this->say($u,'✅ جلسه اضافه شد.');
 }
 private function schoolInput(array $u,string $text): bool {
  $cmd=$u['state'];$id=(int)$u['state_data'];$v=faDigits($text);
  switch($cmd){
   case 'kick':case 'block':case 'unblock':
    $this->state($u,null);$this->changeMember($u,$cmd,$v);return true;
   case 'newterm':case 'copyterm':$this->startTerm($u,$text,$cmd==='copyterm');return true;
   case 'once':case 'extra':$this->singleSession($u,$text,$cmd==='once'?0:$id);return true;
   case 'holiday':
    $parts=preg_split('/\s+/u',$text,2);
    $date=schoolDate($parts[0]);$title=$parts[1]??'تعطیلی';
    if(!$date||$date<date('Y-m-d')||mb_strlen($title)>40){$this->say($u,'تاریخ یا عنوان معتبر نیست.');return true;}
    $this->q('INSERT INTO holidays(group_id,day_off,title) VALUES(?,?,?) ON DUPLICATE KEY UPDATE title=VALUES(title)',[$this->group,$date,$title]);
    $this->state($u,null);$this->refreshHolidays($u);return true;
   case 'groupname':case 'title':case 'threshold':case 'late':
    if($cmd==='groupname'||$cmd==='title'){
     $v=preg_replace('/\s+/u',' ',$text);
     if(!$v||mb_strlen($v)>40){$this->say($u,'نام باید ۱ تا ۴۰ نویسه باشد.');return true;}
    }elseif($cmd==='late'&&$v==='خاموش')$v=null;
    elseif(!preg_match('/^\d{1,3}$/D',$v)||(int)$v>720){$this->say($u,'عدد ۰ تا ۷۲۰ بفرستید.');return true;}
    $this->state($u,null);
    if($cmd==='groupname'){
     $this->q('UPDATE class_groups SET title=? WHERE id=?',[$v,$this->group]);$this->membershipMenu($u);
    }else{
     $column=['title'=>'title','threshold'=>'absence_limit','late'=>'late_after'][$cmd];
     $course=$this->course($id);
     if(!$course)return true;
     if($column==='title'&&$this->one('SELECT id FROM lessons WHERE group_id=? AND title=? AND id<>?',[$this->group,$v,$course['lesson_id']])){
      $this->say($u,'درس دیگری با همین نام وجود دارد.');return true;
     }
     $this->q("UPDATE lessons SET $column=? WHERE group_id=? AND id=?",[$v,$this->group,$course['lesson_id']]);
     $this->q("UPDATE schedule SET $column=? WHERE group_id=? AND lesson_id=? AND term_id=?",[$v,$this->group,$course['lesson_id'],$course['term_id']]);
     $this->courseMenu($u,$id);
    }
    if($cmd==='threshold')$this->q("UPDATE sessions s JOIN schedule c ON c.id=s.schedule_id SET s.absence_checked=0
     WHERE c.group_id=? AND c.lesson_id=? AND c.term_id=? AND s.ends<?",[$this->group,$course['lesson_id'],$course['term_id'],now()]);
    $this->audit($u,'ویرایش مشخصات',"$cmd $id $v");return true;
  }
  return false;
 }
}
