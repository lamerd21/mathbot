<?php
trait Membership {
 private function groupRow(): array {
  return $this->one('SELECT * FROM class_groups WHERE id=?',[$this->group]);
 }
 private function groupLabel(?int $id=null): string {
  $id??=$this->group;
  $title=$this->one('SELECT title FROM class_groups WHERE id=?',[$id])['title']??'';
  return "گروه $id".($title!==''?" · $title":'');
 }
 private function ask(array $u,string $step,string $prompt,?string $data=null): void {
  $this->state($u,$step,$data);
  $this->say($u,$prompt."\nبرای انصراف /cancel را بفرستید.");
 }
 private function memberCount(int $id): int {
  return (int)$this->one("SELECT COUNT(*) n FROM group_members m JOIN users u ON u.id=m.user_id WHERE m.group_id=? AND m.status='active' AND u.role='student'",[$id])['n'];
 }
 private function joinGroup(array $u,string $code): void {
  $code=strtoupper(faDigits($code));
  $g=preg_match('/^[A-F0-9]{12}$/D',$code)?$this->one('SELECT * FROM class_groups WHERE enabled=1 AND join_code=?',[$code]):null;
  if(!$g){$this->say($u,'کد نامعتبر یا غیرفعال است. دوباره بفرستید یا /cancel را بزنید.');return;}
  $id=(int)$g['id'];
  $status=$this->one('SELECT status FROM group_members WHERE group_id=? AND user_id=?',[$id,$u['id']])['status']??null;
  if($status!=='active'){
   $error=match(true){
    $status==='blocked'=>'عضویت شما در این گروه مسدود است.',
    $status==='pending'=>'درخواست قبلی در انتظار تأیید است.',
    $g['enrollment']==='closed'=>'عضوگیری این گروه بسته است.',
    $this->memberCount($id)>=(int)$g['capacity']=>'ظرفیت گروه تکمیل است.',
    default=>null
   };
   if($error){$this->say($u,$error."\nکد دیگری بفرستید یا /cancel را بزنید.");return;}
   $approval=$g['enrollment']==='approval';
   $this->q('INSERT INTO group_members(group_id,user_id,status,joined_at) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE status=VALUES(status),joined_at=VALUES(joined_at)',
    [$id,$u['id'],$approval?'pending':'active',now()]);
   if($approval){
    $this->state($u,null);
    $this->say($u,'درخواست عضویت در '.$this->groupLabel($id).' ارسال شد. بعد از تأیید /start را بزنید.',$this->group?$this->menu('student'):null);
    $this->context($id);
    $buttons=$this->kb([[['تأیید',"allow:{$u['id']}"],['رد',"deny:{$u['id']}"]]]);
    foreach($this->admins() as $a)$this->queue($a['id'],"درخواست عضویت حساب {$u['id']}",$buttons,null,null,'staff');
    return;
   }
  }
  $this->context($id);
  $this->q('UPDATE users SET current_group=? WHERE id=?',[$id,$u['id']]);
  $this->state($u,null);
  $fresh=$this->member((string)$u['id']);
  $this->say($u,($status==='active'?'از قبل عضو بودید.':'✅ عضویت انجام شد.')."\n".$this->groupLabel(),$this->menu('student'));
  if(!$this->ready($fresh))$this->beginProfile($fresh);
  elseif($status!=='active')$this->detect($fresh,$fresh['name']);
 }
 private function membershipMenu(array $u,int $offset=0): void {
  $g=$this->groupRow();
  $mode=['open'=>'آزاد با کد','closed'=>'بسته','approval'=>'با تأیید ادمین'][$g['enrollment']];
  $b=[[['✏️ نام گروه','groupname'],['تعویض کد','rotate']],
      [['آزاد با کد','mode:open'],['با تأیید','mode:approval'],['بسته','mode:closed']],
      [['اخراج با شناسه','kick'],['مسدودسازی','block'],['رفع مسدودی','unblock']]];
  $offset=max(0,$offset);
  $pending=$this->all("SELECT m.user_id FROM group_members m JOIN users u ON m.user_id=u.id WHERE m.group_id=? AND m.status='pending' AND u.role='student' ORDER BY m.joined_at,m.user_id LIMIT 9 OFFSET $offset",[$this->group]);
  foreach(array_slice($pending,0,8) as $p){
   $id=$p['user_id'];$b[]=[["✅ $id","allow:$id"],['رد',"deny:$id"]];
  }
  $this->navigation($b,'membership',$offset,8,count($pending)>8);
  $this->say($u,$this->groupLabel()."\nعضویت $mode · ".$this->memberCount($this->group)." از {$g['capacity']} دانشجو\nسقف پیام روزانهٔ هر ادمین: {$g['daily_messages']}\nاخراج امکان عضویت دوباره با کد را باقی می‌گذارد.",$this->kb($b));
 }
 private function changeMember(array $u,string $op,string $id): void {
  $row=ctype_digit($id)?$this->one("SELECT m.status FROM group_members m JOIN users u ON m.user_id=u.id WHERE m.group_id=? AND m.user_id=? AND u.role='student'",[$this->group,$id]):null;
  $from=['block'=>['active','left','pending'],'unblock'=>['blocked'],'kick'=>['active'],'allow'=>['pending'],'deny'=>['pending'],'leave'=>['active']];
  if(!$row||!in_array($row['status'],$from[$op],true)){$this->say($u,'عضو یا درخواست معتبر پیدا نشد.');return;}
  $g=$this->groupRow();
  if($op==='allow'&&($g['enrollment']==='closed'||$this->memberCount($this->group)>=(int)$g['capacity'])){
   $this->say($u,'عضویت بسته است یا ظرفیت تکمیل شده.');return;
  }
  $status=match($op){'block'=>'blocked','allow'=>'active',default=>'left'};
  $this->q("UPDATE group_members SET status=?,joined_at=IF(?='active',?,joined_at) WHERE group_id=? AND user_id=?",[$status,$status,now(),$this->group,$id]);
  $label=['kick'=>'اخراج','block'=>'مسدودی','unblock'=>'رفع مسدودی','leave'=>'خروج','allow'=>'تأیید عضویت','deny'=>'رد درخواست'][$op];
  if($op!=='leave')$this->audit($u,$label,$id);
  if($status==='active'){
   $this->q("UPDATE users SET current_group=?,state=NULL,state_data=NULL WHERE id=? AND current_group IS NULL",[$this->group,$id]);
   $fresh=$this->member($id);
   if($this->ready($fresh))$this->detect($fresh,$fresh['name']);
  }else{
   $this->q("UPDATE users SET current_group=NULL,state=NULL,state_data=NULL WHERE id=? AND current_group=?",[$id,$this->group]);
   $this->q("UPDATE appeals SET decision='rejected',reviewer=?,reviewed_at=? WHERE user_id=? AND group_id=? AND decision='pending'",[$u['id'],now(),$id,$this->group]);
  }
  $message=$label.' · '.$this->groupLabel()."\nبرای ادامه /start را بزنید.";
  if($op!=='leave')$this->say($u,"✅ $label ثبت شد.");
  $this->context(0);
  $this->queue($id,$message,null,null,null,'membership');
 }
 private function communityCallback(array $u,array $p,bool $admin): bool {
  $cmd=$p[0];$arg=$p[1]??'';
  if($u['role']==='student'){
   switch($cmd){
    case 'leave':
     $this->say($u,'از '.$this->groupLabel().' خارج می‌شوید؟',$this->kb([[['تأیید خروج',"exit:{$this->group}"]]]));return true;
    case 'exit':
     if((string)$this->group===$arg)$this->changeMember($u,'leave',(string)$u['id']);return true;
    case 'abuse':
     $this->ask($u,'abuse','شرح تخلف، شناسه یا نام ادمین و زمان آن را برای مسئول سامانه بنویسید. هویت شما در پنل وب قابل مشاهده است.');return true;
    case 'appealList':$this->appealList($u,false,(int)$arg);return true;
    case 'appeal':
     if($this->appealable($u,(int)$arg))$this->ask($u,'appeal','دلیل درخواست ثبت حضور را بنویسید.',$arg);
     else $this->say($u,'جلسه برای درخواست معتبر نیست.');
     return true;
   }
  }
  if($u['role']==='observer'&&$cmd==='messages'){$this->messages($u,(int)$arg);return true;}
  if(!$admin)return false;
  switch($cmd){
   case 'membership':$this->membershipMenu($u,(int)$arg);return true;
   case 'groupname':$this->ask($u,'groupname','نام گروه را در حداکثر ۴۰ نویسه بفرستید.');return true;
   case 'rotate':
    $this->say($u,'کد قبلی از اعتبار می‌افتد. اعضای قبلی حفظ می‌شوند.',$this->kb([[['تعویض کد','rotateNow']]]));return true;
   case 'rotateNow':
    $this->q('UPDATE class_groups SET join_code=? WHERE id=?',[strtoupper(bin2hex(random_bytes(6))),$this->group]);
    $this->audit($u,'تعویض کد عضویت');$this->say($u,$this->groupInfo());return true;
   case 'mode':
    if(in_array($arg,['closed','open','approval'],true)){
     $this->q('UPDATE class_groups SET enrollment=? WHERE id=?',[$arg,$this->group]);
     $this->audit($u,'تغییر عضوگیری',$arg);$this->membershipMenu($u);
    }return true;
   case 'kick':case 'block':case 'unblock':
    $this->ask($u,$cmd,'شناسه عددی تلگرام دانشجو را بفرستید.');return true;
   case 'allow':case 'deny':$this->changeMember($u,$cmd,$arg);return true;
   case 'appeals':$this->appealList($u,true,(int)$arg);return true;
   case 'accept':case 'reject':$this->decideAppeal($u,(int)$arg,$cmd==='accept');return true;
  }
  return false;
 }
 private function messages(array $u,int $offset=0): void {
  $offset=max(0,$offset);
  $rows=$this->all("SELECT * FROM broadcasts WHERE group_id=? ORDER BY created_at DESC,token LIMIT 4 OFFSET $offset",[$this->group]);
  foreach(array_slice($rows,0,3) as $r)$this->say($u,"{$r['created_at']} · ادمین {$r['actor']}\n{$r['body']}");
  $buttons=[];$this->navigation($buttons,'messages',$offset,3,count($rows)>3);
  $this->say($u,$this->groupLabel().($rows?' · تاریخچه پیام‌ها':' · بدون پیام'),$buttons?$this->kb($buttons):null);
 }
 private function abuse(array $u,string $text): void {
  if(!$text||mb_strlen($text)>1000){$this->say($u,'شرح را در ۱ تا ۱۰۰۰ نویسه بفرستید.');return;}
  $this->q('INSERT INTO complaints(group_id,reporter,body,created_at) VALUES(?,?,?,?)',[$this->group,$u['id'],$text,now()]);
  $this->state($u,null);$this->say($u,'گزارش برای بررسی در پنل ثبت شد.');
 }
}
