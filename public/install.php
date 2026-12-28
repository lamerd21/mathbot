<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store'); header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
header('X-Content-Type-Options: nosniff');
$app=__DIR__.'/../app';
function e(string $s):string{return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function stopPage(string $s,int $code=403):never{http_response_code($code);echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><p>'.e($s).'</p></html>';exit;}
if(is_file($app.'/installed.lock')) stopPage('نصب‌کننده غیرفعال است.',410);
if(!is_file($app.'/install-key.php')) stopPage('نصب‌کننده فعال نیست.');
$key=require $app.'/install-key.php';
if(!is_string($key)||strlen($key)<24) stopPage('ابتدا از File Manager در فایل خصوصی app/install-key.php یک رمز تصادفی حداقل ۲۴ کاراکتری تعیین کنید.');
if(empty($_SERVER['HTTPS'])||$_SERVER['HTTPS']==='off') {if(($_SERVER['SERVER_PORT']??'')!='443')stopPage('نصب تنها از طریق HTTPS امکان‌پذیر است.');}
require $app.'/install_helpers.php';
$errors=[];$result=null;$existing=is_file($app.'/config.php');
if($existing){$old=require $app.'/config.php';if(empty($old['install_base_url']))stopPage('ربات قبلاً تنظیم شده است. برای ارتقا از راهنما استفاده کنید.',410);}
if(version_compare(PHP_VERSION,'8.1','<'))$errors[]='PHP 8.1 یا بالاتر لازم است.';
foreach(['pdo_mysql','curl','mbstring'] as $ext)if(!extension_loaded($ext))$errors[]='افزونه '.$ext.' فعال نیست.';
if(!is_writable($app))$errors[]='پوشه خصوصی app باید برای PHP قابل نوشتن باشد.';
$ready=!$errors;
if(($_SERVER['REQUEST_METHOD']??'GET')==='POST' && $ready){
 $lock=null;
 try {
  if(!is_string($_POST['setup_key']??null)||!hash_equals($key,$_POST['setup_key']))throw new InvalidArgumentException('رمز نصب صحیح نیست.');
  $lock=fopen($app.'/setup-process.lock','c'); if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))throw new RuntimeException('نصب دیگری در حال اجرا است.');
  if(is_file($app.'/installed.lock'))stopPage('نصب‌کننده غیرفعال است.',410);
  if(is_file($app.'/config.php')){
   $cfg=require $app.'/config.php';if(empty($cfg['install_base_url']))throw new RuntimeException('تنظیمات موجود قابل بازنویسی نیست.');
  } else {
   $get=static fn(string $k):string=>is_string($_POST[$k]??null)?$_POST[$k]:'';
   $base=setupBase($get('base')); [$owner,$observers]=setupIds($get('owner'),$get('observers'));
   $token=trim($get('token')); if(!preg_match('/^[0-9]+:[A-Za-z0-9_-]{20,}$/D',$token))throw new InvalidArgumentException('توکن ربات معتبر نیست.');
   $host=trim($get('dbhost'));$dbname=trim($get('dbname'));$dbuser=trim($get('dbuser'));$dbpass=$get('dbpass');
   if(!preg_match('/^[A-Za-z0-9_.-]+$/D',$host)||!preg_match('/^[A-Za-z0-9_]+$/D',$dbname)||!preg_match('/^[A-Za-z0-9_]+$/D',$dbuser)||$dbpass==='')throw new InvalidArgumentException('مشخصات دیتابیس کامل یا معتبر نیست.');
   $me=setupApi($token,'getMe');if(empty($me['username']))throw new RuntimeException('نام کاربری ربات دریافت نشد.');
   $cfg=['bot_token'=>$token,'bot_username'=>$me['username'],'owner_id'=>$owner,'observer_ids'=>$observers,'webhook_secret'=>bin2hex(random_bytes(32)),'cron_secret'=>bin2hex(random_bytes(32)),'db_dsn'=>'mysql:host='.$host.';dbname='.$dbname.';charset=utf8mb4','db_user'=>$dbuser,'db_password'=>$dbpass,'install_base_url'=>$base];
   $db=new PDO($cfg['db_dsn'],$dbuser,$dbpass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
   if($db->query('SHOW TABLES')->fetchColumn()!==false)throw new RuntimeException('برای نصب جدید یک دیتابیس خالی بسازید؛ دیتابیس دارای جدول تغییر داده نمی‌شود.');
   $sql=file_get_contents($app.'/schema.sql');if($sql===false)throw new RuntimeException('فایل schema.sql پیدا نشد.');
   foreach(explode(';',$sql) as $statement)if(trim($statement)!=='')$db->exec($statement);
   setupWrite($app.'/config.php',"<?php\nreturn ".var_export($cfg,true).";\n");
  }
  $existing=true;
  $base=$cfg['install_base_url'];
  setupApi($cfg['bot_token'],'setWebhook',['url'=>$base.'/webhook.php','secret_token'=>$cfg['webhook_secret'],'allowed_updates'=>json_encode(['message','callback_query'])]);
  $info=setupApi($cfg['bot_token'],'getWebhookInfo');if(($info['url']??'')!==$base.'/webhook.php')throw new RuntimeException('آدرس وب‌هوک تأیید نشد.');
  if(!is_file($app.'/panel-key.php')){
   setupWrite($app.'/panel-key.php',"<?php\nreturn '".bin2hex(random_bytes(32))."';\n");
  }
  setupWrite($app.'/installed.lock',date(DATE_ATOM));
  $result=['bot'=>$cfg['bot_username'],'cron'=>$base.'/cron.php','secret'=>$cfg['cron_secret'],'webhook'=>$base.'/webhook.php'];
 } catch(InvalidArgumentException $ex){$errors[]=$ex->getMessage();}
 catch(PDOException $ex){$errors[]='اتصال یا ایجاد جداول دیتابیس ناموفق بود. نام کامل دیتابیس، کاربر، رمز و دسترسی‌ها را بررسی کنید. اگر نصب نیمه‌کاره ماند، برای تلاش دوباره دیتابیس خالی جدید بسازید.';}
 catch(RuntimeException $ex){$errors[]=$ex->getMessage();}
 catch(Throwable $ex){$errors[]='خطای غیرمنتظره در نصب. تنظیمات PHP و گزارش خطای هاست را بررسی کنید.';}
 finally{if(is_resource($lock)){flock($lock,LOCK_UN);fclose($lock);}}
}
?><!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>نصب ربات حضور و غیاب</title><style>
*{box-sizing:border-box}body{margin:0;background:#f3f5f8;color:#182638;font:16px/1.85 Tahoma,Arial,sans-serif}main{max-width:740px;margin:32px auto;padding:24px;background:white;border:1px solid #dfe5ec;border-radius:16px}h1{font-size:23px;margin-top:0}h2{font-size:18px;margin-top:28px}label{display:block;font-weight:bold;margin:12px 0 4px}input,textarea{width:100%;padding:11px;border:1px solid #b9c5d3;border-radius:8px;font:inherit;direction:ltr}button{background:#215c9e;color:white;border:0;border-radius:8px;padding:12px 24px;font:inherit;cursor:pointer;margin-top:20px}.error{background:#fff1f1;padding:12px;border-radius:8px;color:#8a2020}.success{background:#edf8ef;padding:14px;border-radius:8px}small{color:#546477}code{display:block;direction:ltr;text-align:left;overflow-wrap:anywhere;background:#f0f3f7;padding:10px;border-radius:6px}a{color:#215c9e}@media(max-width:600px){main{margin:10px;padding:16px}}</style></head><body><main><h1>🎓 نصب ربات حضور و غیاب</h1><p>نسخه ۱.۲ | نصب تحت وب برای cPanel | ساعت ایران</p>
<?php foreach($errors as $error):?><p class="error"><?=e($error)?></p><?php endforeach;?>
<?php if($result):?><div class="success">✅ جداول و تنظیمات آماده شدند؛ تلگرام ثبت آدرس وب‌هوک را تأیید کرد. نصب‌کننده قفل شد.</div><p><a href="admin.php">پنل مدیریت دسترسی ادمین‌ها</a> — کلید پنل را از فایل خصوصی app/panel-key.php در File Manager بردارید.</p><h2>۱. شروع ربات</h2><p><a href="https://t.me/<?=e($result['bot'])?>">@<?=e($result['bot'])?></a> — مالک و ناظر هرکدام /start بزنند.</p><h2>۲. تنظیم Cron (هر دقیقه)</h2><p>URL:</p><code><?=e($result['cron'])?></code><p>نام هدر:</p><code>Authorization</code><p>مقدار هدر:</p><code>Bearer <?=e($result['secret'])?></code><p>روش GET، برنامه هر یک دقیقه، در <a href="https://cron-job.org/">cron-job.org</a> یا Cron Jobs سی‌پنل.</p><p>🔐 کلید را محرمانه نگه دارید. در صورت نیاز از فایل خصوصی app/config.php بخوانید. فایل install.php و install-key.php را حذف کنید.</p><p>ثبت وب‌هوک به معنی آزمایش تحویل پیام نیست؛ با /start و اجرای آزمایشی Cron بررسی کنید.</p>
<?php elseif($ready):?><form method="post" autocomplete="off"><label for="setup_key">🔐 رمز نصب</label><input id="setup_key" name="setup_key" type="password" required autocomplete="off" maxlength="512">
<?php if(!$existing):?><h2>🌐 مشخصات ربات</h2><label for="base">آدرس HTTPS ربات (بدون نام فایل)</label><input id="base" name="base" type="url" placeholder="https://bot.example.com" required><label for="token">توکن BotFather</label><input id="token" name="token" type="password" required><label for="owner">شناسه عددی مالک</label><input id="owner" name="owner" inputmode="numeric" required><label for="observers">شناسه عددی ناظر (اختیاری)</label><input id="observers" name="observers" placeholder="123456789"><small>برای چند ناظر، شناسه‌ها را با کاما جدا کنید.</small><h2>🗄️ پایگاه داده خالی MySQL</h2><label for="dbhost">میزبان دیتابیس</label><input id="dbhost" name="dbhost" value="localhost" required><label for="dbname">نام کامل دیتابیس</label><input id="dbname" name="dbname" placeholder="cpuser_attendance" required><label for="dbuser">نام کامل کاربر دیتابیس</label><input id="dbuser" name="dbuser" placeholder="cpuser_bot" required><label for="dbpass">رمز دیتابیس</label><input id="dbpass" name="dbpass" type="password" required><?php else:?><p>تنظیمات ذخیره شده‌اند؛ فقط ثبت وب‌هوک و نهایی‌سازی دوباره انجام می‌شود.</p><?php endif;?><button type="submit">🚀 <?= $existing?'تلاش مجدد برای فعال‌سازی':'نصب و فعال‌سازی ربات' ?></button></form><?php else:?><p>ابتدا پیش‌نیازهای بالا را در cPanel رفع کنید و صفحه را دوباره باز کنید.</p><?php endif;?></main></body></html>
