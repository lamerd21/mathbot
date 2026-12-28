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
            $link=$bot->manageAdmins((string)$action,(string)($_POST['id']??''));
        } catch(Throwable $e){http_response_code(409);exit('تغییر انجام نشد. فهرست را تازه کنید.');}
    }
    $admins=$db->query("SELECT id,name FROM users WHERE role='admin' ORDER BY id")->fetchAll();
    $pending=$db->prepare('SELECT COUNT(*) FROM invites WHERE used_by IS NULL AND expires_at>?');
    $pending->execute([now()]);
}
?>
<!doctype html><html dir="rtl" lang="fa"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>مدیریت دسترسی | حضور و غیاب</title>
<style>
body{font:16px/1.9 Tahoma,sans-serif;background:#edf3f6;color:#15304a;margin:5vh auto;padding:16px;max-width:670px}
section{background:white;border-radius:16px;padding:24px;margin:16px 0;box-shadow:0 6px 22px #14304709}
h1{font-size:24px}h2{font-size:18px;margin-top:0}
button,input{font:inherit;padding:8px 15px;border-radius:9px;border:1px solid #bbccda}
input{width:100%;box-sizing:border-box;margin:10px 0}button{background:#00675f;color:white;cursor:pointer;border:none}
.warn{background:#ffefec;color:#9b2c22}.row{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin:10px 0}
</style>
<h1>مدیریت دسترسی ربات</h1>
<?php if(!$active): ?>
<section><form method="post"><?=$csrf?><label>کلید خصوصی پنل<input name="key" type="password" dir="ltr" autocomplete="current-password" required></label><button name="action" value="login">ورود به پنل</button></form></section>
<?php else: ?>
<section><h2>دعوت ادمین جدید</h2>
<p>اولین حساب عادی که دعوت را بپذیرد ادمین می‌شود. لینک را فقط برای فرد مورد اعتماد بفرستید.</p>
<?php if(!empty($link)): ?>
<label>لینک یک‌بارمصرف با اعتبار ۲۴ ساعت را اکنون کپی کنید<input readonly dir="ltr" value="<?=esc($link)?>"></label>
<?php elseif($post): ?><p>✅ تغییر ثبت شد.</p><?php endif;?>
<form method="post"><?=$csrf?><button name="action" value="create">ساخت لینک ثبت‌نام ادمین</button></form>
<form class="row" method="post"><?=$csrf?>دعوت‌های فعال‌ ‌<?= (int)$pending->fetchColumn() ?><button class="warn" name="action" value="cancel">لغو همه دعوت‌های فعال</button></form></section>
<section><h2>ادمین‌ها (<?=count($admins)?>)</h2>
<?php foreach($admins as $a): ?>
<form class="row" method="post"><?=$csrf?><?=esc(($a['name']?:'بدون نام').' — '.$a['id'])?>
<input type="hidden" name="id" value="<?=esc((string)$a['id'])?>"><button class="warn" name="action" value="remove">تبدیل به دانشجو</button></form>
<?php endforeach;?></section>
<form method="post"><?=$csrf?><button name="action" value="logout">خروج از پنل</button></form>
<?php endif;?></html>
