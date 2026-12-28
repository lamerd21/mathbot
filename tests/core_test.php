<?php
// The runtime must have mbstring. This fallback is solely for pure tests in a minimal PHP CLI.
if(!function_exists('mb_strlen')){function mb_strlen($s,$e=null){return count(preg_split('//u',$s,-1,PREG_SPLIT_NO_EMPTY));}}
if(!function_exists('mb_strtolower')){function mb_strtolower($s,$e=null){return strtolower($s);}}
require __DIR__.'/../app/core.php';
$tests=[
 'exact Persian variants'=>similarName('علي محمدي','علی محمدی'),
 'zero width joiner'=>similarName('علی‌محمدی','علی محمدی'),
 'diacritics'=>similarName('علی محمّدی','علی محمدی'),
 'reversed'=>similarName('محمدی علی','علی محمدی'),
 'different names'=>!similarName('علی محمدی','حسین رضایی'),
 'Jalali Nowruz 1403'=>jalali('2024-03-20')==='1403/01/01',
 'Jalali Nowruz 1404'=>jalali('2025-03-21')==='1404/01/01',
 'Saturday first'=>weekday('2026-12-26')===0,
 'Sunday index'=>weekday('2026-12-27')===1,
 'Tuesday index'=>weekday('2026-12-29')===3,
 'Wednesday index'=>weekday('2026-12-30')===4,
 'Tehran timezone'=>date_default_timezone_get()==='Asia/Tehran',
 'Persian digits'=>faDigits('۱ ۱۰:۰۰ ۱۲:۰۰')==='1 10:00 12:00',
];
$s=['starts'=>'2026-12-27 10:00:00','ends'=>'2026-12-27 12:00:00','status'=>'scheduled'];
$tests['before registration window']=!attendanceOpen($s,10,120,strtotime('2026-12-27 09:49:59'));
$tests['window start']=attendanceOpen($s,10,120,strtotime('2026-12-27 09:50:00'));
$tests['after start cutoff']=!attendanceOpen($s,10,30,strtotime('2026-12-27 10:31:00'));
$tests['after class end']=!attendanceOpen($s,10,180,strtotime('2026-12-27 12:00:01'));
$s['status']='cancelled';$tests['cancelled class blocked']=!attendanceOpen($s,10,120,strtotime('2026-12-27 10:00:00'));
$tests['student number Persian and leading zero']=normalizeStudentNumber('۰۰۱۲۳')==='00123';
$tests['student number Arabic']=normalizeStudentNumber('١٢٣')==='123';
$tests['student number invalid']=normalizeStudentNumber('12A3')===null;
$tests['student number too long']=normalizeStudentNumber(str_repeat('1',33))===null;
$tests['student number empty']=normalizeStudentNumber('')===null;
$tests['self attendance roles']=canSelfAttend('student')&&canSelfAttend('admin')&&canSelfAttend('owner')&&!canSelfAttend('observer');
$tests['complete profile required']=profileComplete(['name'=>'علی محمدی','student_number'=>'0123'])&&!profileComplete(['name'=>'علی محمدی','student_number'=>null]);
$tests['duplicate number with different names']=similarIdentity('علی محمدی','0123','حسین رضایی','0123');
$tests['different identities']=!similarIdentity('علی محمدی','0123','حسین رضایی','1234');
$row=['name'=>'علی محمدی','report_number'=>'00123','recorded_at'=>'2026-12-27 10:02:35','method'=>'self','flagged'=>1];
$tests['simple report includes requested fields only']=attendanceReportLine($row,false)==='00123 | علی محمدی | 10:02:35';
$tests['detail report flags duplicate']=str_contains(attendanceReportLine($row,true),'⚠️');
$row['flagged']=0;$tests['detail no flag when distinct']=!str_contains(attendanceReportLine($row,true),'⚠️');
$row['report_number']=null;$tests['legacy missing number is honest']=str_starts_with(attendanceReportLine($row,false),'ثبت نشده');
$row['method']='manual';$tests['manual label only detailed']=str_contains(attendanceReportLine($row,true),'ثبت دستی')&&!str_contains(attendanceReportLine($row,false),'ثبت دستی');
$fail=0;foreach($tests as $name=>$ok){echo ($ok?'PASS':'FAIL')." $name\n";if(!$ok)$fail++;}echo count($tests)." checks, $fail failures\n";exit($fail?1:0);
