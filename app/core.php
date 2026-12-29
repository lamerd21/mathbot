<?php
// All persisted timestamps are local Tehran time. No server timezone dependency.
date_default_timezone_set('Asia/Tehran');
function now(): string { return date('Y-m-d H:i:s'); }
function normName(string $s): string {
 $s=strtr($s,['ي'=>'ی','ى'=>'ی','ك'=>'ک','ة'=>'ه','ۀ'=>'ه','أ'=>'ا','إ'=>'ا','آ'=>'ا','ؤ'=>'و','ئ'=>'ی']);
 $s=mb_strtolower($s,'UTF-8');
 return preg_replace('/[^\p{L}\p{N}]/u','', $s) ?? '';
}
function unicodeDistance(string $a,string $b): int {
 $a=preg_split('//u',$a,-1,PREG_SPLIT_NO_EMPTY); $b=preg_split('//u',$b,-1,PREG_SPLIT_NO_EMPTY);
 $prev=range(0,count($b)); foreach($a as $i=>$x){$cur=[$i+1];foreach($b as $j=>$y){$cur[]=min($cur[$j]+1,$prev[$j+1]+1,$prev[$j]+($x===$y?0:1));}$prev=$cur;} return $prev[count($b)];
}
function similarName(string $a,string $b): bool {
 $x=normName($a);$y=normName($b); if($x===''||$y==='')return false; if($x===$y)return true;
 $parts=function($n){$p=preg_split('/[\s\x{200c}]+/u',trim($n));$p=array_map('normName',$p);sort($p);return implode('|',$p);};
 if($parts($a)===$parts($b))return true;
 $n=max(mb_strlen($x),mb_strlen($y));return $n>=6 && unicodeDistance($x,$y)<=($n>=12?2:1);
}
function jalali(string $date): string {
 [$gy,$gm,$gd]=array_map('intval',explode('-',substr($date,0,10))); $gdm=[0,31,59,90,120,151,181,212,243,273,304,334];
 $gy2=$gm>2?$gy+1:$gy; $days=355666+365*$gy+intdiv($gy2+3,4)-intdiv($gy2+99,100)+intdiv($gy2+399,400)+$gd+$gdm[$gm-1];
 $jy=-1595+33*intdiv($days,12053);$days%=12053;$jy+=4*intdiv($days,1461);$days%=1461;if($days>365){$jy+=intdiv($days-1,365);$days=($days-1)%365;}
 $jm=$days<186?1+intdiv($days,31):7+intdiv($days-186,30);$jd=1+($days<186?$days%31:($days-186)%30);return sprintf('%04d/%02d/%02d',$jy,$jm,$jd);
}
function weekday(string $d): int {return ((int)date('w',strtotime($d))+1)%7;}
function dayName(int $d): string {return ['شنبه','یکشنبه','دوشنبه','سه‌شنبه','چهارشنبه','پنجشنبه','جمعه'][$d];}
function faDigits(string $s): string {return strtr($s,['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);}
function labelSession(array $s): string {return (empty($s['course'])?'':$s['course'].' | ').dayName(weekday($s['starts'])).' '.jalali($s['starts']).' | '.substr($s['starts'],11,5).' تا '.substr($s['ends'],11,5);}
function attendanceOpen(array $s, int $before,int $after,?int $t=null): bool { $t??=time();return $s['status']==='scheduled'&&$t>=strtotime($s['starts'])-$before*60&&$t<=min(strtotime($s['ends']),strtotime($s['starts'])+$after*60); }

function normalizeStudentNumber(string $s): ?string { $s=faDigits(trim($s));return preg_match('/^[0-9]{1,32}$/D',$s)?$s:null; }
function canSelfAttend(string $role): bool {return in_array($role,['student','admin','owner'],true);}
function profileComplete(array $u): bool {return !empty($u['name']) && isset($u['student_number']) && normalizeStudentNumber($u['student_number'])!==null;}
function similarIdentity(string $a,?string $an,string $b,?string $bn): bool {return similarName($a,$b)||($an!==null&&$bn!==null&&$an===$bn);}
function attendanceReportLine(array $r,bool $detail): string {return ($r['report_number']??'ثبت نشده').' | '.$r['name'].' | '.substr($r['recorded_at'],11).(!empty($r['late'])?' | تأخیر':'').($detail? (($r['method']==='manual'?' | ثبت دستی':'').(!empty($r['flagged'])?' | ⚠️ احتمالاً این فرد تکراری است':'')):'');}

// Dates from a Persian chat may be Solar Hijri or ISO Gregorian dates.
function schoolDate(string $raw): ?string {
 $raw=str_replace('/','-',faDigits(trim($raw)));
 if(!preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/D',$raw,$m))return null;
 [$y,$month,$day]=array_map('intval',array_slice($m,1));
 if($y>=2000&&$y<=2100&&checkdate($month,$day,$y))return sprintf('%04d-%02d-%02d',$y,$month,$day);
 if($y<1378||$y>1478||$month<1||$month>12||$day<1||$day>31)return null;
 $expect=sprintf('%04d/%02d/%02d',$y,$month,$day);
 $days=($month<=6?($month-1)*31:186+($month-7)*30)+$day-1;
 for($start=19;$start<=22;$start++){
  $date=date('Y-m-d',strtotime(($y+621)."-03-$start +$days days"));
  if(jalali($date)===$expect)return $date;
 }
 return null;
}
function solarHoliday(string $date): bool {
 return in_array(substr(jalali($date),5),['01/01','01/02','01/03','01/04','01/12','01/13','03/14','03/15','11/22','12/29'],true);
}
function workerToken(string $secret,string $worker): string {
 return hash_hmac('sha256','mathbot-cron:'.$worker,$secret);
}
