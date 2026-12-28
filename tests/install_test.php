<?php
require __DIR__.'/../app/install_helpers.php';
$n=0;
function check(bool $c):void{global $n;if(!$c)throw new RuntimeException('check failed #'.($n+1));$n++;}
function invalid(callable $f):void{try{$f();}catch(InvalidArgumentException $e){check(true);return;}check(false);}
check(setupBase('https://bot.example.com/')==='https://bot.example.com');
check(setupBase('https://bot.example.com/bot')==='https://bot.example.com/bot');
foreach(['http://example.com','https://foo@example.com','https://example.com?a=1','https://example.com/#test','https://example.com:123','https://example.com/../test','https://example.com/cron.php'] as $s)invalid(fn()=>setupBase($s));
check(setupIds('123','456, 789،456')===['123',['456','789']]);
check(setupIds('123','')===['123',[]]);
invalid(fn()=>setupIds('123','123'));invalid(fn()=>setupIds('-123',''));invalid(fn()=>setupIds('123','abc'));
$path=tempnam(sys_get_temp_dir(),'attendance-test-');setupWrite($path,'hello');check(file_get_contents($path)==='hello');check((fileperms($path)&0777)===0600);unlink($path);
echo "$n installer checks passed\n";
