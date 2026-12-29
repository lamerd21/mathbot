<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
function esc(string $s):string {return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function deny(string $message):never {http_response_code(403);exit($message);}
if(empty($_SERVER['HTTPS']) || $_SERVER['HTTPS']==='off') deny('اتصال امن لازم است.');
$keyFile=__DIR__.'/../app/panel-key.php';
$key=is_file($keyFile)?require $keyFile:null;
if(!is_string($key)||strlen($key)<32) deny('ابتدا کلید پنل را مطابق راهنما تنظیم کنید.');
ini_set('session.use_strict_mode','1');
session_name('__Host-attendance');
session_start(['cookie_secure'=>true,'cookie_httponly'=>true,'cookie_samesite'=>'Strict','cookie_path'=>'/']);
$identity=hash_hmac('sha256',session_id(),$key);
$active=hash_equals($identity,$_SESSION['auth']??'') && ($_SESSION['until']??0)>time();
$post=$_SERVER['REQUEST_METHOD']==='POST';
$action=$post?($_POST['action']??''):'';
if($post && (!isset($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'],(string)($_POST['csrf']??'')))) deny('صفحه را دوباره باز کنید.');
if($action==='logout'){
    $_SESSION=[];session_destroy();header('Location: admin.php',true,303);exit;
}
if($action==='login'){
    if(!hash_equals($key,(string)($_POST['key']??''))) deny('کلید معتبر نیست.');
    session_regenerate_id(true);
    $_SESSION=['auth'=>hash_hmac('sha256',session_id(),$key),'until'=>time()+900];
    header('Location: admin.php',true,303);exit;
}
if($post&&!$active)deny('دوباره وارد شوید.');
if(empty($_SESSION['csrf']))$_SESSION['csrf']=bin2hex(random_bytes(32));
$csrf='<input type="hidden" name="csrf" value="'.$_SESSION['csrf'].'">';
$tabs=['home'=>'نمای کلی','limits'=>'گروه‌ها و سقف‌ها','admins'=>'ادمین‌ها','students'=>'دانشجوها','messages'=>'پیام‌ها','complaints'=>'تخلف‌ها','audit'=>'فعالیت‌ها','health'=>'سلامت و Cron','backup'=>'پشتیبان'];
$page=(string)($_GET['page']??'home');
if(!isset($tabs[$page]))$page='home';
$offset=max(0,min(10000000,(int)($_GET['offset']??0)));
$notice='';
function listPanel(PDO $db,string $sql,array $args=[]): array {
    $q=$db->prepare($sql);$q->execute($args);return $q->fetchAll();
}
function pages(int $offset,array $list):void{
    foreach([-20=>'قبلی',20=>'بعدی'] as $step=>$label){
        if(($step<0&&$offset<20)||($step>0&&count($list)<=20))continue;
        echo '<a href="?'.esc(http_build_query(array_merge($_GET,['offset'=>$offset+$step]))).'">'.$label.'</a> ';
    }
}
if($active){
    require __DIR__.'/../app/bootstrap.php';
    require_once __DIR__.'/../app/upgrade.php';
    $version=schemaVersion($db);
    try{
        if($post){
            if($action==='backup'){
                $notice='ذخیره شد · '.createBackup($db);
            }elseif(in_array($action,['download','delete_backup'],true)){
                $name=(string)($_POST['file']??'');
                if(!preg_match('/^mathbot-[0-9]{8}-[0-9]{6}-[a-f0-9]{10}\.sql$/D',$name))deny('نام نامعتبر است.');
                $file=backupFolder().'/'.$name;
                if(!is_file($file)||is_link($file))deny('فایل موجود نیست.');
                if($action==='download'){
                    header('Content-Type: application/octet-stream');
                    header('Content-Disposition: attachment; filename="'.$name.'"');
                    readfile($file);exit;
                }
                if(empty($_POST['confirm']))deny('تأیید حذف لازم است.');
                if(!unlink($file))throw new RuntimeException();
                $notice='نسخهٔ انتخاب‌شده حذف شد.';
            }elseif($action==='upgrade'&&$version!=='2.0.0'&&!empty($_POST['confirm'])){
                $copy=createBackup($db);
                upgradeDatabase($db);$version=schemaVersion($db);
                $notice='ارتقای دیتابیس انجام شد. پشتیبان قبلی · '.$copy;
            }elseif($version!=='2.0.0')deny('ابتدا ارتقا را تکمیل کنید.');
            elseif($action==='webhook'){
                require_once __DIR__.'/../app/install_helpers.php';
                $hook=setupApi($config['bot_token'],'getWebhookInfo',[]);
                $notice='وب‌هوک '.(empty($hook['url'])?'ثبت نشده':'ثبت شده').' · آپدیت منتظر '.(int)($hook['pending_update_count']??0).
                 ' · آخرین خطا '.(isset($hook['last_error_date'])?date('Y-m-d H:i:s',$hook['last_error_date']):'ثبت نشده');
            }else{
                $link=$bot->manageAdmins((string)$action,(string)($_POST['id']??''),(string)($_POST['active']??''),(string)($_POST['weekly']??''));
                $notice='تغییر ثبت شد.';
                if(in_array($action,['limits','reset_limits','capacity'],true))$page='limits';
            }
        }
    }catch(Throwable $e){
        http_response_code(409);
        $notice=$action==='upgrade'?'ارتقا کامل نشد. قبل از تلاش دوباره پشتیبان را بازیابی کنید.':'عملیات کامل نشد. ورودی‌ها و دسترسی فایل‌ها را بررسی کنید.';
    }
    if($version!=='2.0.0')$page='backup';
    if($page==='limits')[$defaults,$groups]=$bot->quotas();
    if($page==='admins'){
        $admins=$db->query("SELECT id,name,current_group,suspended FROM users WHERE role='admin' ORDER BY id")->fetchAll();
        $pending=$db->prepare('SELECT COUNT(*) FROM invites WHERE used_by IS NULL AND expires_at>?');
        $pending->execute([now()]);
    }
}
?>
<!doctype html><html dir="rtl" lang="fa"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>مث‌بات | مدیریت حضور و غیاب</title>
<style>
*{box-sizing:border-box}body{font:15px/1.95 Tahoma,Arial,sans-serif;background:#f0f5f7;color:#15304a;margin:0 auto;padding:24px;max-width:1080px}
header{background:#102e41;color:white;padding:22px 28px;border-radius:20px;display:flex;align-items:center;justify-content:space-between}
header small{color:#8fefd8}h1{font-size:23px;margin:0}h2{font-size:18px;margin:0 0 12px}h3{font-size:16px}
nav,.row,.metrics{display:flex;flex-wrap:wrap;gap:12px;align-items:center;justify-content:space-between}
nav{margin:18px 0;justify-content:start;gap:6px}
nav a,a,button{font:inherit;text-decoration:none;padding:7px 13px;border-radius:10px;display:inline-block}
nav a,a{color:#125d61;background:#def0ef}nav a{background:transparent}
nav a:hover,nav a.active,button{background:#006c64;color:white}
section,.metric{background:white;border-radius:16px;padding:22px;margin:14px 0;box-shadow:0 3px 14px #14304709;overflow-wrap:anywhere}
.metric{flex:1;min-width:135px;margin:0}.metric b{font-size:26px;display:block;color:#006c64}
button{border:none;cursor:pointer}button:hover{background:#104a4e}
input,select{font:inherit;padding:8px 12px;border-radius:9px;border:1px solid #bbccda;width:100%;margin:8px 0;background:white}
input[type=checkbox]{width:auto}input[type=number]{direction:ltr}
.warn{background:#ffefec;color:#962920}.warn:hover{background:#f9d1c9}.muted{color:#526b7a;font-size:14px}
.limits{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:12px;align-items:end}
.limits button{margin:9px 0}small{color:#00675f}details,article{border-top:1px solid #e1eaef;padding:14px 0}summary{cursor:pointer}
pre{white-space:pre-wrap;overflow-wrap:anywhere;font:inherit;background:#f2f7f8;padding:14px;border-radius:10px}
.notice{background:#dcf6ec;color:#145049}.login{margin:8vh auto;max-width:460px}
@media(max-width:600px){body{padding:10px;font-size:14px}section,header,.metric{padding:15px}h1{font-size:20px}nav a{padding:5px 8px}}
</style>
<body><header><div><small>مث‌بات · نسخه ۲</small><h1>مدیریت حضور و غیاب</h1></div>
<?php if($active):?><form method="post"><?=$csrf?><button name="action" value="logout">خروج</button></form><?php endif;?></header>
<?php if(!$active):?>
<section class="login"><form method="post"><?=$csrf?><label>کلید خصوصی پنل<input name="key" type="password" dir="ltr" autocomplete="current-password" required></label><button name="action" value="login">ورود به پنل</button></form></section>
<?php else:?>
<?php if($version==='2.0.0'):?><nav><?php foreach($tabs as $slug=>$label):?><a class="<?=$page===$slug?'active':''?>" href="?page=<?=$slug?>"><?=$label?></a><?php endforeach;?></nav><?php endif;?>
<?php if($notice):?><section class="<?=http_response_code()===409?'warn':'notice'?>"><?=esc($notice)?></section><?php endif;?>
<?php if($page==='home'):
$stats=['کاربران'=>'SELECT COUNT(*) FROM users','گروه فعال'=>'SELECT COUNT(*) FROM class_groups WHERE enabled=1',
 'کلاس فعال'=>'SELECT COUNT(*) FROM schedule s JOIN class_groups g ON g.id=s.group_id WHERE s.active=1 AND g.enabled=1',
 'حضور ثبت‌شده امروز'=>"SELECT COUNT(*) FROM attendance WHERE recorded_at>='".date('Y-m-d')."'",
 'گزارش باز'=>'SELECT COUNT(*) FROM complaints WHERE resolved=0'];
?>
<section class="row"><h2>وضعیت امروز</h2><span><?=jalali(now())?> · <?=date('H:i')?> به وقت ایران</span></section>
<div class="metrics"><?php foreach($stats as $label=>$sql):?><div class="metric"><?=$label?><b><?=number_format((int)$db->query($sql)->fetchColumn())?></b></div><?php endforeach;?></div>
<section><h2>آخرین فعالیت‌ها</h2>
<?php foreach(listPanel($db,'SELECT * FROM audit ORDER BY id DESC LIMIT 6') as $r):?>
<article><small><?=esc($r['created_at'])?> · <?=esc((string)$r['actor'])?></small><br><?=esc($r['action'])?></article>
<?php endforeach;?><a href="?page=audit">همهٔ فعالیت‌ها</a></section>
<?php elseif($page==='limits'):?>
<section><h2>سقف کلاس‌های هر گروه</h2>
<p>کلاس فعال یعنی یک زمان تکرارشونده در برنامهٔ هفتگی. هر بار ساخت یا فعال‌سازی مجدد از سهمیهٔ همان هفته کم می‌کند. حذف کلاس این سهمیه را برنمی‌گرداند.</p>
<p class="muted">هفته از شنبه ساعت صفر به وقت ایران شروع می‌شود. کاهش سقف کلاس‌های قبلی را حذف نمی‌کند. صفر جلوی ایجاد جدید را می‌گیرد.</p>
<form class="limits" method="post"><?=$csrf?><input type="hidden" name="id" value="0">
<label>کلاس فعال<input name="active" type="number" min="0" max="999999" required value="<?=$defaults['limit_active']?>"></label>
<label>ایجاد در هفته<input name="weekly" type="number" min="0" max="999999" required value="<?=$defaults['limit_weekly']?>"></label>
<button name="action" value="limits">ذخیرهٔ سقف عمومی</button></form>
<h2>مصرف و سقف اختصاصی</h2>
<?php foreach($groups as $g):
 $activeLimit=$g['active_limit']??$defaults['limit_active'];
 $weeklyLimit=$g['weekly_limit']??$defaults['limit_weekly'];
?>
<details><summary>گروه <?= (int)$g['id']?> <?=esc($g['title']??'')?> · <?= $g['creator_id']?'ادمین '.esc((string)$g['creator_id']):'گروه اصلی'?>
 · فعال <?= (int)$g['active_count']?> از <?= (int)$activeLimit?> · این هفته <?= (int)$g['weekly_count']?> از <?= (int)$weeklyLimit?>
 <small><?= $g['active_limit']===null?'عمومی':'اختصاصی'?></small></summary>
<form method="post" class="limits"><?=$csrf?><input type="hidden" name="id" value="<?= (int)$g['id']?>">
<label>کلاس فعال<input name="active" type="number" min="0" max="999999" required value="<?= (int)$activeLimit?>"></label>
<label>ایجاد در هفته<input name="weekly" type="number" min="0" max="999999" required value="<?= (int)$weeklyLimit?>"></label>
<button name="action" value="limits">ذخیرهٔ اختصاصی</button>
<?php if($g['active_limit']!==null):?><button name="action" value="reset_limits" class="warn" formnovalidate>استفاده از سقف عمومی</button><?php endif;?></form>
<form method="post" class="limits"><?=$csrf?><input type="hidden" name="id" value="<?=(int)$g['id']?>">
<label>سقف دانشجو · فعلی <?=(int)$g['students']?><input type="number" required name="active" min="0" max="999999" value="<?=(int)$g['capacity']?>"></label>
<label>پیام روزانهٔ هر ادمین<input type="number" required name="weekly" min="0" max="99999" value="<?=(int)$g['daily_messages']?>"></label>
<button name="action" value="capacity">ذخیرهٔ ظرفیت و پیام</button></form>
</details>
<?php endforeach;?></section>
<?php elseif($page==='admins'):?>
<section><h2>دعوت همکار به گروه اصلی</h2>
<p>ثبت‌نام در ربات گروه مستقلی می‌سازد. این دعوت به اولین حساب عادی دسترسی مدیریت کلاس‌ها و اطلاعات دانشجویان گروه ۱ را می‌دهد. لینک را فقط برای فرد مورد اعتماد بفرستید.</p>
<?php if(!empty($link)): ?>
<label>لینک یک‌بارمصرف با اعتبار ۲۴ ساعت را اکنون کپی کنید<input readonly dir="ltr" value="<?=esc($link)?>"></label>
<?php endif;?>
<form method="post"><?=$csrf?><button name="action" value="create">ساخت لینک ثبت‌نام ادمین</button></form>
<form class="row" method="post"><?=$csrf?>دعوت‌های فعال‌ ‌<?= (int)$pending->fetchColumn() ?><button class="warn" name="action" value="cancel">لغو همه دعوت‌های فعال</button></form></section>
<section><h2>ادمین‌ها (<?=count($admins)?>)</h2>
<p class="muted">تبدیل مدیر یک گروه مستقل به دانشجو، آن گروه و پیام‌هایش را غیرفعال می‌کند. سوابق حفظ می‌شود. حذف همکار گروه اصلی فقط دسترسی همان فرد را لغو می‌کند.</p>
<?php foreach($admins as $a): ?>
<form class="row" method="post"><?=$csrf?><?=esc(($a['name']?:'بدون نام').' — '.$a['id'].' · گروه '.$a['current_group'])?>
<input type="hidden" name="id" value="<?=esc((string)$a['id'])?>"><button name="action" value="<?=$a['suspended']?'resume':'suspend'?>"><?=$a['suspended']?'رفع تعلیق':'تعلیق'?></button><button class="warn" name="action" value="remove">تبدیل به دانشجو</button></form>
<?php endforeach;?></section>
<?php elseif($page==='students'):
$term=mb_substr(trim((string)($_GET['q']??'')),0,80);
$find='%'.faDigits($term).'%';
$list=listPanel($db,"SELECT u.id,COALESCE(m.name,u.name) student,COALESCE(m.student_number,u.student_number) number,m.group_id,m.status,g.title FROM users u LEFT JOIN group_members m ON u.id=m.user_id LEFT JOIN class_groups g ON m.group_id=g.id WHERE u.role='student' AND (u.id LIKE ? OR COALESCE(m.name,u.name) LIKE ? OR COALESCE(m.student_number,u.student_number) LIKE ?) ORDER BY u.id,m.group_id LIMIT 21 OFFSET $offset",[$find,$find,$find]);?>
<section><h2>دانشجویان و عضویت‌ها</h2>
<form class="limits"><input type="hidden" name="page" value="students"><label>نام، شماره دانشجویی یا شناسه تلگرام<input name="q" value="<?=esc($term)?>"></label><button>جست‌وجو</button></form>
<?php foreach(array_slice($list,0,20) as $r):?>
<article><?=esc(($r['student']?:'بدون نام').' · '.($r['number']?:'بدون شماره').' · حساب '.$r['id'])?><br>
<small><?=esc(($r['group_id']?'گروه '.$r['group_id'].' '.$r['title']:'بدون گروه').' · '.(['active'=>'فعال','left'=>'خارج شده','pending'=>'در انتظار','blocked'=>'مسدود'][$r['status']]??''))?></small></article>
<?php endforeach;pages($offset,$list);?></section>
<?php elseif($page==='messages'):
$group=max(0,(int)($_GET['group']??0));
$list=listPanel($db,'SELECT * FROM broadcasts '.($group?'WHERE group_id=? ':'')."ORDER BY created_at DESC,token LIMIT 21 OFFSET $offset",$group?[$group]:[]);?>
<section><h2>تاریخچهٔ پیام‌های گروهی</h2>
<form class="limits"><input type="hidden" name="page" value="messages"><label>شماره گروه، صفر برای همه<input type="number" min="0" name="group" value="<?=$group?>"></label><button>نمایش</button></form>
<?php if(!$list):?>هنوز پیامی ثبت نشده است.<?php endif;?>
<?php foreach(array_slice($list,0,20) as $r):
$states=listPanel($db,"SELECT status,COUNT(*) n FROM outbox WHERE kind='broadcast' AND event_key LIKE ? GROUP BY status",['broadcast:'.$r['token'].':%']);
$counts=array_column($states,'n','status');?>
<article><b>گروه <?=(int)$r['group_id']?> · ادمین <?=esc((string)$r['actor'])?></b> · <?=esc($r['created_at'])?>
<pre><?=esc($r['body'])?></pre>
<small>ارسال موفق <?=$counts['sent']??0?> · در صف <?=$counts['pending']??0?> · رد شده <?=$counts['skipped']??0?> · ناموفق یا نامطمئن <?=$counts['failed']??0?></small></article>
<?php endforeach;pages($offset,$list);?></section>
<?php elseif($page==='audit'||$page==='complaints'):
$abuse=$page==='complaints';$table=$abuse?'complaints':'audit';
$list=listPanel($db,"SELECT * FROM $table ORDER BY id DESC LIMIT 21 OFFSET $offset");?>
<section><h2><?=$tabs[$page]?></h2>
<?php if(!$list):?>موردی پیدا نشد.<?php endif;?>
<?php foreach(array_slice($list,0,20) as $r):?><article>
<small><?=esc($r['created_at'])?> · <?=esc((string)($r['actor']??$r['reporter']))?></small>
<b><?=esc($abuse?'گروه '.$r['group_id']:$r['action'])?></b><pre><?=esc($abuse?$r['body']:$r['details'])?></pre>
<?php if($abuse&&!$r['resolved']):?><form method="post"><?=$csrf?><input type="hidden" name="id" value="<?=(int)$r['id']?>"><button name="action" value="resolve">رسیدگی شد</button></form>
<?php elseif($abuse):?>بررسی شده<?php endif;?></article>
<?php endforeach;pages($offset,$list);?></section>
<?php elseif($page==='health'):
$queue=$bot->queueSummary();$beats=$bot->heartbeats();$count=$bot->workerCount();
$base=$config['install_base_url']??('https://'.($_SERVER['HTTP_HOST']??'example.com').rtrim(dirname($_SERVER['SCRIPT_NAME']??'/admin.php'),'/'));
?>
<div class="metrics">
<?php foreach(['pending'=>'در صف','failed'=>'ناموفق','uncertain'=>'نامطمئن'] as $k=>$label):?><div class="metric"><?=$label?><b><?=$queue[$k]?></b></div><?php endforeach;?></div>
<section><h2>ورود و تقسیم کار</h2>
<form method="post" class="limits"><?=$csrf?>
<label>ساخت ادمین از ربات<select name="active"><option value="1">آزاد</option><option value="0" <?=$bot->globalOption('admin_signup',1)?'':'selected'?>>بسته</option></select></label>
<label>تعداد لینک‌های Cron<select name="weekly"><?php for($i=1;$i<=8;$i++):?><option <?=$count===$i?'selected':''?>><?=$i?></option><?php endfor;?></select></label>
<button name="action" value="options">ذخیره تنظیمات</button></form>
<p>ابتدا با یک لینک شروع کنید. افزایش تعداد، کار را بین درخواست‌ها تقسیم می‌کند اما ممکن است مصرف هم‌زمان هاست بیشتر شود. پس از تغییر، همهٔ لینک‌های فعال را هر دقیقه با کمی فاصله اجرا کنید. لینک قدیمی همان بخش اول است.</p>
<p class="muted">این آدرس‌ها محرمانه‌اند. برای هشدار قطع کل سرویس، لینک پایش را در سرویس مستقلی هر دقیقه اجرا کنید. مالک باید قبلاً ربات را شروع کرده باشد.</p>
<?php foreach(array_merge(range(1,$count),['watch']) as $n):
$heartbeat=$n==='watch'?null:($beats[$n-1]??null);
$time=$heartbeat['last_ok']??null;?>
<article><b><?=$n==='watch'?'پایش مستقل':'بخش '.$n?></b>
<?php if($n!=='watch'):?> · آخرین اجرا <?=esc($time?:'در انتظار')?> · <?=!$time||strtotime($time)<time()-240?'نیاز به بررسی':'فعال'?><?php endif;?>
<input dir="ltr" readonly value="<?=esc(rtrim($base,'/').'/cron.php?part='.$n.'&key='.workerToken($config['cron_secret'],(string)$n))?>">
<?php if($time):?><small dir="ltr"><?=esc($heartbeat['last_delivery'])?></small><?php endif;?></article>
<?php endforeach;?></section>
<section><h2>وب‌هوک و خطاهای تحویل</h2>
<form method="post"><?=$csrf?><button name="action" value="webhook">بررسی اتصال در تلگرام</button></form>
<?php foreach(listPanel($db,"SELECT id,kind,attempts,last_error FROM outbox WHERE status='failed' ORDER BY id DESC LIMIT 15") as $r):?>
<article dir="ltr"><?=esc('#'.$r['id'].' · '.$r['kind'].' · '.$r['attempts'].' · '.mb_substr((string)$r['last_error'],0,180))?></article>
<?php endforeach;?></section>
<?php elseif($page==='backup'):?>
<section><h2>پشتیبان و ارتقای دیتابیس</h2>
<p>نسخهٔ دیتابیس <bdi><?=esc($version)?></bdi> · خروجی SQL فقط جدول‌های ربات را دارد. فایل‌ها و کلیدها را جدا ذخیره کنید. برای بازیابی، فایل SQL را در یک دیتابیس خالی وارد کنید.</p>
<form method="post"><?=$csrf?><button name="action" value="backup">تهیهٔ پشتیبان</button></form>
<?php if($version!=='2.0.0'):?>
<p>قبل از ارتقا، Cron و ورودی وب‌هوک را متوقف کنید و نسخه‌ای از فایل‌ها و دیتابیس را نزد خود نگه دارید. پنل ابتدا یک نسخهٔ SQL دیگر تهیه می‌کند. در صورت خطا دوباره اجرا نکنید.</p>
<form method="post"><?=$csrf?><label><input type="checkbox" name="confirm" required> پشتیبان مستقل دارم و ورودی‌ها متوقف شده‌اند.</label>
<button name="action" value="upgrade">ارتقای دیتابیس به ۲.۰.۰</button></form>
<?php endif;?>
<?php foreach(array_reverse(glob(__DIR__.'/../app/private-backups/mathbot-*.sql')?:[]) as $path):?>
<article><form class="row" method="post"><?=$csrf?><input type="hidden" name="file" value="<?=esc(basename($path))?>">
<bdi><?=esc(basename($path))?> · <?=number_format(filesize($path))?> B</bdi><button name="action" value="download" formnovalidate>دانلود</button>
<label><input name="confirm" type="checkbox" required> تأیید حذف</label><button class="warn" name="action" value="delete_backup">حذف</button></form></article>
<?php endforeach;?></section>
<?php endif;endif;?></body></html>
