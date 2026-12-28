<?php
declare(strict_types=1);
function setupBase(string $url): string {
 $url=rtrim(trim($url),'/'); $p=parse_url($url);
 if(!$p||($p['scheme']??'')!=='https'||empty($p['host'])||isset($p['user'])||isset($p['pass'])||isset($p['query'])||isset($p['fragment'])||isset($p['port'])||!filter_var($url,FILTER_VALIDATE_URL)||!preg_match('~^https://[a-zA-Z0-9.-]+(?:/[a-zA-Z0-9_/-]+)?$~D',$url)) throw new InvalidArgumentException('آدرس HTTPS ربات را بدون نام فایل، پورت یا پارامتر وارد کنید.');
 return $url;
}
function setupIds(string $owner,string $observers): array {
 $owner=trim($owner); $ids=preg_split('/[\s,،]+/u',trim($observers),-1,PREG_SPLIT_NO_EMPTY);
 foreach(array_merge([$owner],$ids) as $id) if(!preg_match('/^[1-9][0-9]{0,15}$/D',$id)) throw new InvalidArgumentException('شناسه‌های تلگرام باید عددی و مثبت باشند.');
 if(in_array($owner,$ids,true)) throw new InvalidArgumentException('شناسه مالک و ناظر نباید یکسان باشد.');
 return [$owner,array_values(array_unique($ids))];
}
function setupApi(string $token,string $method,array $params=[]): mixed {
 $c=curl_init('https://api.telegram.org/bot'.$token.'/'.$method);
 curl_setopt_array($c,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>http_build_query($params),CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>20,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);
 $raw=curl_exec($c); $code=curl_getinfo($c,CURLINFO_RESPONSE_CODE); curl_close($c);
 $r=is_string($raw)?json_decode($raw,true):null;
 if(!is_array($r)||empty($r['ok'])||$code!==200) throw new RuntimeException('ارتباط با تلگرام یا عملیات '.$method.' ناموفق بود. توکن، SSL، دسترسی خروجی هاست و آدرس وب‌هوک را بررسی کنید.');
 return $r['result'];
}
function setupWrite(string $path,string $content): void {
 $tmp=tempnam(dirname($path),'.setup-'); if($tmp===false) throw new RuntimeException('پوشه app قابل نوشتن نیست.');
 try { chmod($tmp,0600); if(file_put_contents($tmp,$content) !== strlen($content)||!rename($tmp,$path)) throw new RuntimeException('ذخیره فایل تنظیمات ناموفق بود.'); } finally { if(is_file($tmp)) unlink($tmp); }
}
