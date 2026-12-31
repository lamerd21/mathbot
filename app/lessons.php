<?php
trait Lessons {
 private function lesson(int $id): ?array {
  return $this->one('SELECT * FROM lessons WHERE group_id=? AND id=?',[$this->group,$id]);
 }
 private function chooseLesson(array $u,string $mode,int $offset=0): void {
  $offset=max(0,$offset);
  $rows=$this->all("SELECT id,title FROM lessons WHERE group_id=? ORDER BY title,id LIMIT 9 OFFSET $offset",[$this->group]);
  $nonce=bin2hex(random_bytes(5));
  $this->state($u,'choose_lesson',"$nonce:$mode");
  $buttons=[];
  foreach(array_slice($rows,0,8) as $row)$buttons[]=[[$row['title'],"pick:$nonce:".$row['id']]];
  $this->navigation($buttons,"lessons:$nonce",$offset,8,count($rows)>8);
  $buttons[]=[['➕ افزودن درس',"pick:$nonce:0"]];
  $this->say($u,$rows?'این کلاس برای کدام درس است؟':'هنوز درسی ندارید. برای اولین کلاس، یک درس اضافه کنید.',$this->kb($buttons));
 }
 private function lessonSelection(array $u,array $p): void {
  if($u['state']!=='choose_lesson'){$this->say($u,'انتخاب درس را از افزودن کلاس شروع کنید.');return;}
  [$nonce,$mode]=explode(':',$u['state_data'],2);
  if(!hash_equals($nonce,$p[1]??'')||!ctype_digit($p[2]??'')){$this->say($u,'از آخرین فهرست درس‌ها انتخاب کنید.');return;}
  $id=(int)$p[2];
  if($p[0]==='lessons'){$this->chooseLesson($u,$mode,$id);return;}
  if(!$id){$this->ask($u,'new_lesson','نام درس جدید را بنویسید.',$mode);return;}
  $this->beginSlot($u,$mode,$id);
 }
 private function createLesson(array $u,string $title): void {
  $title=preg_replace('/\s+/u',' ',trim($title));
  if($title===''||mb_strlen($title)>40){$this->say($u,'نام درس باید ۱ تا ۴۰ نویسه باشد.');return;}
  $existing=$this->one('SELECT id FROM lessons WHERE group_id=? AND title=?',[$this->group,$title]);
  if($existing){
   $this->say($u,'این درس قبلاً تعریف شده است. آن را از فهرست انتخاب کنید.');
   $this->chooseLesson($u,$u['state_data']);return;
  }
  $this->q('INSERT INTO lessons(group_id,title) VALUES(?,?)',[$this->group,$title]);
  $id=(int)$this->db->lastInsertId();
  $this->audit($u,'ایجاد درس',$title);
  $this->beginSlot($u,$u['state_data'],$id);
 }
 private function beginSlot(array $u,string $mode,int $id): void {
  $lesson=$this->lesson($id);
  if(!$lesson){$this->say($u,'درس این گروه پیدا نشد.');return;}
  if($mode==='once'){
   $this->ask($u,'once',"{$lesson['title']} · تاریخ، شروع و پایان را بفرستید.\n\u{2066}1406/02/10 10:00 12:00\u{2069}",(string)$id);
  }elseif(isset(self::EXAMPLES[$mode])){
   $this->state($u,null);
   $this->addClass($u,self::EXAMPLES[$mode],$id);
  }else{
   $days=[];for($i=0;$i<7;$i++)$days[]=[dayName($i),"day:$i"];
   $this->state($u,'schedule_add',(string)$id);
   $this->say($u,"📚 {$lesson['title']}\nروز کلاس را انتخاب کنید. بعد، ساعت شروع و پایان را جداگانه بفرستید.\nبرای ثبت یک‌جا، روز (شنبه ۰ تا جمعه ۶)، شروع و پایان را از چپ به راست بنویسید.\n\u{2066}1 10:00 12:00\u{2069}",$this->kb(array_chunk($days,2)));
  }
 }
 private function announceClass(int $slot,string $date,string $start,string $end,?int $session=null): void {
  $row=$this->course($slot);
  if(!$row)return;
  $what=$session?'جلسهٔ جدید':'کلاس هفتگی جدید';
  $content="📚 $what · {$row['title']}\n$date | ".substr($start,0,5).' تا '.substr($end,0,5);
  foreach($this->reminderRecipients() as $st){
   if($st['role']==='student')$this->queue($st['id'],$content,null,"newclass:$slot:{$this->event}:{$st['id']}",$session,'newclass');
  }
 }
}
