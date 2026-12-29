<?php
trait Records {
 private function appealable(array $u,int $id): bool {
  $s=$this->session($id);
  if(!$s||$s['status']!=='scheduled'||$s['ends']>=now()||!$this->ready($u))return false;
  return (bool)$this->one("SELECT 1 FROM group_members m WHERE m.group_id=? AND m.user_id=? AND m.status='active'
   AND (m.joined_at IS NULL OR m.joined_at<=?) AND NOT EXISTS(SELECT 1 FROM attendance WHERE session_id=? AND user_id=m.user_id)
   AND NOT EXISTS(SELECT 1 FROM appeals WHERE session_id=? AND user_id=m.user_id)",[$this->group,$u['id'],$s['ends'],$id,$id]);
 }
 private function appealList(array $u,bool $admin,int $offset=0): void {
  $offset=max(0,$offset);
  $buttons=[];
  if($admin){
   $rows=$this->all("SELECT r.*,s.starts,s.ends,c.title course FROM appeals r JOIN sessions s ON s.id=r.session_id JOIN schedule c ON c.id=s.schedule_id
    WHERE r.group_id=? AND c.group_id=? AND r.decision='pending' ORDER BY r.id LIMIT 6 OFFSET $offset",[$this->group,$this->group]);
   foreach(array_slice($rows,0,5) as $r){
    $st=$this->member((string)$r['user_id']);
    $this->say($u,labelSession($r)."\n".($st['name']??'').' · '.$r['user_id']."\n".$r['reason'],$this->appealButtons($r['id']));
   }
  }else{
   $rows=$this->all("SELECT s.*,c.title course FROM sessions s JOIN schedule c ON c.id=s.schedule_id
    JOIN group_members m ON m.group_id=c.group_id AND m.user_id=?
    WHERE c.group_id=? AND s.ends<? AND s.status='scheduled' AND (m.joined_at IS NULL OR s.ends>=m.joined_at)
    AND NOT EXISTS(SELECT 1 FROM attendance WHERE session_id=s.id AND user_id=m.user_id)
    AND NOT EXISTS(SELECT 1 FROM appeals WHERE session_id=s.id AND user_id=m.user_id)
    ORDER BY s.starts DESC LIMIT 6 OFFSET $offset",[$u['id'],$this->group,now()]);
   foreach(array_slice($rows,0,5) as $r)$buttons[]=[[labelSession($r),'appeal:'.$r['id']]];
  }
  $this->navigation($buttons,$admin?'appeals':'appealList',$offset,5,count($rows)>5);
  $this->say($u,$rows?($admin?'درخواست‌های در انتظار بررسی':'جلسهٔ غیبت را انتخاب کنید. برای هر جلسه یک درخواست می‌توانید ثبت کنید.'):'موردی پیدا نشد.',$buttons?$this->kb($buttons):null);
 }
 private function appealButtons(int $id): array {
  return $this->kb([[['ثبت حضور دستی',"accept:$id"],['رد درخواست',"reject:$id"]]]);
 }
 private function submitAppeal(array $u,string $reason): void {
  $id=(int)$u['state_data'];
  if(!trim($reason)||mb_strlen($reason)>600){$this->say($u,'علت را در حداکثر ۶۰۰ نویسه بنویسید.');return;}
  $this->state($u,null);
  if(!$this->appealable($u,$id)){$this->say($u,'درخواست برای این جلسه ممکن نیست.');return;}
  $this->q('INSERT INTO appeals(group_id,session_id,user_id,reason,created_at) VALUES(?,?,?,?,?)',[$this->group,$id,$u['id'],$reason,now()]);
  $ref=(int)$this->db->lastInsertId();
  foreach($this->admins() as $a)$this->queue($a['id'],"درخواست اصلاح حضور · {$u['name']} · {$u['id']}\n".labelSession($this->session($id))."\n$reason",$this->appealButtons($ref),null,null,'staff');
  $this->say($u,'درخواست شما ثبت شد.');
 }
 private function decideAppeal(array $u,int $id,bool $accept): void {
  $r=$this->one("SELECT * FROM appeals WHERE group_id=? AND id=? AND decision='pending' FOR UPDATE",[$this->group,$id]);
  if(!$r){$this->say($u,'درخواست فعال پیدا نشد.');return;}
  $s=$this->session((int)$r['session_id']);$st=$this->member((string)$r['user_id']);
  if(!$s||!$st||$st['role']!=='student'||($accept&&($s['status']!=='scheduled'||$s['ends']>=now()))){
   $this->say($u,'جلسه یا عضو در دسترس نیست.');return;
  }
  if($accept)$this->q("INSERT IGNORE INTO attendance(session_id,user_id,name,student_number,recorded_at,method) VALUES(?,?,?,?,?,'manual')",
   [$s['id'],$st['id'],$st['name'],$st['student_number'],now()]);
  $this->q('UPDATE appeals SET decision=?,reviewer=?,reviewed_at=? WHERE id=?',[$accept?'accepted':'rejected',$u['id'],now(),$id]);
  $message='درخواست اصلاح حضور '.($accept?'پذیرفته':'رد').' شد. '.labelSession($s);
  $this->queue($st['id'],$this->groupLabel()."\n".$message,null,null,null,'verdict');
  $this->say($u,$message);$this->audit($u,$message,"#{$id} · {$st['id']}");
 }
 private function absenceStats(int $course,?string $student=null): array {
  $slot=$this->one('SELECT lesson_id,term_id FROM schedule WHERE id=? AND group_id=?',[$course,$this->group]);
  if(!$slot)return [];
  $params=[$slot['lesson_id'],$slot['term_id'],$this->group,now()];
  if($student!==null)$params[]=$student;
  return $this->all("SELECT m.user_id,c.title,c.absence_limit,COUNT(*) total,COUNT(*)-COUNT(a.user_id) missed
   FROM schedule c JOIN sessions s ON s.schedule_id=c.id JOIN group_members m ON m.group_id=c.group_id
   JOIN users u ON u.id=m.user_id LEFT JOIN attendance a ON a.session_id=s.id AND a.user_id=u.id
   WHERE c.lesson_id=? AND c.term_id=? AND c.group_id=? AND s.status='scheduled' AND s.ends<? AND c.absence_limit>0 AND u.role='student'
   AND m.status='active' AND u.name IS NOT NULL AND (m.joined_at IS NULL OR m.joined_at<=s.ends)".
   ($student===null?'':' AND m.user_id=?')." GROUP BY m.user_id,c.title,c.absence_limit HAVING missed>=c.absence_limit",$params);
 }
 private function warningText(array $row,int $id): string {
  $rate=round(100*($row['total']-$row['missed'])/$row['total']);
  return "⚠️ هشدار غیبت · ".$this->groupLabel()."\n".($row['title']?:"درس $id")."\nتعداد غیبت: {$row['missed']} از {$row['total']} جلسه\nدرصد حضور: {$rate}٪";
 }
 private function warningKey(int $id): string {
  $row=$this->one('SELECT term_id,lesson_id FROM schedule WHERE group_id=? AND id=?',[$this->group,$id]);
  return "absence:{$row['term_id']}:{$row['lesson_id']}";
 }
 private function checkAbsences(): void {
  // Process completed meetings once. Group by lesson, even when it has several slots.
  $ended=$this->all("SELECT s.id,s.schedule_id,c.lesson_id,c.term_id FROM schedule c JOIN sessions s ON s.schedule_id=c.id
   WHERE c.group_id=? AND s.status='scheduled' AND s.absence_checked=0 AND s.ends<? ORDER BY s.ends DESC LIMIT 100",[$this->group,now()]);
  if(!$ended)return;
  $checked=[];
  foreach($ended as $session){
   $scope=$session['term_id'].':'.$session['lesson_id'];
   if(isset($checked[$scope]))continue;
   $checked[$scope]=true;
   $course=(int)$session['schedule_id'];
   foreach($this->absenceStats($course) as $r){
    $key="absence:$scope:{$r['user_id']}:{$r['absence_limit']}";
    $this->q("DELETE FROM outbox WHERE event_key=? AND status='skipped'",[$key.':0']);
    $this->queue($r['user_id'],$this->warningText($r,$course),null,$key,$session['id'],'absence');
   }
  }
  $ids=implode(',',array_map('intval',array_column($ended,'id')));
  $this->q("UPDATE sessions SET absence_checked=1 WHERE id IN ($ids)");
 }
 private function validateWarning(array $row,array &$payload): bool {
  $s=$this->session((int)$row['session_id']);
  if(!$s||$s['status']!=='scheduled')return false;
  $course=(int)$s['schedule_id'];
  $stats=$this->absenceStats($course,(string)$row['chat_id'])[0]??null;
  if(!$stats||$row['event_key']!==($this->warningKey($course).":{$row['chat_id']}:{$stats['absence_limit']}:0"))return false;
  $payload['text']=$this->warningText($stats,$course);return true;
 }
 private function requestWorkbook(array $u,string $scope,int $id): void {
  if(!$this->exportAllowed($scope,$id)){$this->say($u,'گزارش در دسترس نیست.');return;}
  $this->queue($u['id'],"$scope:$id",null,null,null,'workbook');
  $this->audit($u,'درخواست اکسل',"$scope $id");
 }
 private function exportAllowed(string $scope,int $id): bool {
  return match($scope){
   'session'=>($s=$this->session($id))&&$s['status']==='scheduled',
   'course'=>(bool)$this->one('SELECT id FROM schedule WHERE group_id=? AND id=?',[$this->group,$id]),
   'term'=>$id===0||(bool)$this->one('SELECT id FROM terms WHERE group_id=? AND id=?',[$this->group,$id]),
   default=>false
  };
 }
 public function workbook(int $group,string $scope,int $id): string {
  $this->context($group);
  if(!$this->exportAllowed($scope,$id))throw new InvalidArgumentException();
  $filter=['term'=>'c.term_id','course'=>'c.lesson_id','session'=>'s.id'][$scope];
  if($scope==='course'){
   $course=$this->one('SELECT term_id,lesson_id FROM schedule WHERE group_id=? AND id=?',[$group,$id]);
   $filter='c.term_id='.(int)$course['term_id'].' AND c.lesson_id';
   $id=(int)$course['lesson_id'];
  }
  $sessions=$this->all("SELECT s.id,s.starts,s.ends,COALESCE(c.title,CONCAT('درس ',c.id)) course FROM sessions s JOIN schedule c ON c.id=s.schedule_id
   WHERE c.group_id=? AND $filter=? AND s.starts<=? AND s.status='scheduled' ORDER BY s.starts,s.id",[$group,$id,now()]);
  $students=[];$cells=[];
  foreach($this->students() as $u)if($u['role']==='student')$students[$u['id']]=$u;
  $records=$this->all("SELECT a.* FROM attendance a JOIN sessions s ON s.id=a.session_id JOIN schedule c ON c.id=s.schedule_id
   WHERE c.group_id=? AND $filter=? AND s.starts<=? AND s.status='scheduled' ORDER BY s.starts",[$group,$id,now()]);
  foreach($records as $r){
   $uid=$r['user_id'];
   if(!isset($students[$uid])||$scope==='session')$students[$uid]=['name'=>$r['name'],'student_number'=>$r['student_number'],'joined_at'=>null,'inactive'=>true];
   $cells[$uid][$r['session_id']]=($r['late']?'تأخیر':'حاضر').($r['method']==='manual'?' دستی':'').' '.substr($r['recorded_at'],11,5);
  }
  $header=['نام دانشجو','شماره دانشجویی','شناسه تلگرام'];
  foreach($sessions as $s)$header[]=$s['course'].' '.jalali($s['starts']).' '.substr($s['starts'],11,5);
  $rows=[array_merge($header,['حضور','غیبت','درصد حضور'])];
  foreach($students as $uid=>$student){
   $line=[$student['name'],$student['student_number']??'',$uid];$present=0;$absent=0;
   foreach($sessions as $s){
    if(isset($cells[$uid][$s['id']])){$line[]=$cells[$uid][$s['id']];$present++;}
    elseif(!empty($student['inactive'])||($student['joined_at']??'')>$s['ends']||$s['ends']>=now())$line[]='—';
    else{$line[]='غایب';$absent++;}
   }
   $rows[]=array_merge($line,[$present,$absent,$present+$absent?round(100*$present/($present+$absent),1).'%':'—']);
  }
  return attendanceXlsx($rows);
 }
}
