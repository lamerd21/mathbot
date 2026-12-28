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
if($post&&!$active) deny('دوباره وارد شوید.');
if($post||empty($_SESSION['csrf'])) $_SESSION['csrf']=bin2hex(random_bytes(32));
$csrf='<input type="hidden" name="csrf" value="'.$_SESSION['csrf'].'">';
if($active){
    require __DIR__.'/../app/bootstrap.php';
    if($post){
        try {
            $link=$bot->manageAdmins((string)$action,(string)($_POST['id']??''),(string)($_POST['active']??''),(string)($_POST['weekly']??''));
        } catch(Throwable $e){http_response_code(409);exit('تغییر انجام نشد. فهرست را تازه کنید.');}
    }
    [$defaults,$groups]=$bot->quotas();
    $admins=$db->query("SELECT id,name,current_group FROM users WHERE role='admin' ORDER BY id")->fetchAll();
    $pending=$db->prepare('SELECT COUNT(*) FROM invites WHERE used_by IS NULL AND expires_at>?');
    $pending->execute([now()]);
}
?>
<!doctype html><html dir="rtl" lang="fa"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>مدیریت دسترسی | حضور و غیاب</title>
<style>
body{font:16px/1.9 Tahoma,sans-serif;background:#edf3f6;color:#15304a;margin:5vh auto;padding:16px;max-width:780px}
section{background:white;border-radius:16px;padding:24px;margin:16px 0;box-shadow:0 6px 22px #14304709}
h1{font-size:24px}h2{font-size:18px;margin-top:0}
button,input{font:inherit;padding:8px 15px;border-radius:9px;border:1px solid #bbccda}
input{width:100%;box-sizing:border-box;margin:10px 0}button{background:#00675f;color:white;cursor:pointer;border:none}
.warn{background:#ffefec;color:#9b2c22}.row{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin:10px 0}
.limits{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:12px;align-items:end}
.limits button{margin:10px 0}.muted{color:#495e70;font-size:14px}small{color:#00675f}
details{border-top:1px solid #e1eaef;padding:14px 0}summary{cursor:pointer}input[type=number]{direction:ltr}
</style>
<h1>مدیریت دسترسی ربات</h1>
<?php if(!$active): ?>
<section><form method="post"><?=$csrf?><label>کلید خصوصی پنل<input name="key" type="password" dir="ltr" autocomplete="current-password" required></label><button name="action" value="login">ورود به پنل</button></form></section>
<?php else: ?>
<?php if($post&&empty($link)): ?><section>✅ تغییر ثبت شد.</section><?php endif;?>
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
<details><summary>گروه <?= (int)$g['id']?> · <?= $g['creator_id']?'ادمین '.esc((string)$g['creator_id']):'گروه اصلی'?>
 · فعال <?= (int)$g['active_count']?> از <?= (int)$activeLimit?> · این هفته <?= (int)$g['weekly_count']?> از <?= (int)$weeklyLimit?>
 <small><?= $g['active_limit']===null?'عمومی':'اختصاصی'?></small></summary>
<form method="post" class="limits"><?=$csrf?><input type="hidden" name="id" value="<?= (int)$g['id']?>">
<label>کلاس فعال<input name="active" type="number" min="0" max="999999" required value="<?= (int)$activeLimit?>"></label>
<label>ایجاد در هفته<input name="weekly" type="number" min="0" max="999999" required value="<?= (int)$weeklyLimit?>"></label>
<button name="action" value="limits">ذخیرهٔ اختصاصی</button>
<?php if($g['active_limit']!==null):?><button name="action" value="reset_limits" class="warn" formnovalidate>استفاده از سقف عمومی</button><?php endif;?></form>
</details>
<?php endforeach;?></section>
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
<input type="hidden" name="id" value="<?=esc((string)$a['id'])?>"><button class="warn" name="action" value="remove">تبدیل به دانشجو</button></form>
<?php endforeach;?></section>
<form method="post"><?=$csrf?><button name="action" value="logout">خروج از پنل</button></form>
<?php endif;?></html>
