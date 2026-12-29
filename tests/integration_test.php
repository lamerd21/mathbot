<?php
declare(strict_types=1);
// Run via scripts/test.sh. Never use a production socket.
if (PHP_SAPI !== 'cli' || empty($argv[1])) exit(2);
require __DIR__.'/../app/core.php';
require __DIR__.'/../app/bot.php';

function verify(bool $ok, string $case): void {
    if (!$ok) throw new RuntimeException($case);
    echo "PASS $case\n";
}

$dsn = 'mysql:unix_socket='.$argv[1].';charset=utf8mb4';
$db = new PDO($dsn, 'root', '', [
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$db->exec('CREATE DATABASE mathbot_test CHARACTER SET utf8mb4');
$db->exec('USE mathbot_test');
$db->exec(file_get_contents(__DIR__.'/../app/schema.sql'));
$other = new PDO($dsn, 'root', '');
$config = ['owner_id'=>'1', 'observer_ids'=>['33'], 'bot_username'=>'ExampleBot'];
$sent = [];
$error = null;
$transport = function ($method, $payload) use (&$sent, &$error, $other) {
    if (isset($payload['_delivery'])) throw new RuntimeException('Private metadata exposed');
    if ($method === 'sendMessage') {
        if (!$other->query("SELECT IS_FREE_LOCK('attendance_state')")->fetchColumn()) {
            throw new RuntimeException('Update lock held during HTTP');
        }
        if ($error !== null) return $error;
        $sent[$payload['chat_id']][] = $payload['text'];
    }
    return ['ok'=>true, 'result'=>['message_id'=>123]];
};
$reload = function () use (&$config) { return $config; };
$bot = new AttendanceBot($db, $config, $reload, $transport);
$seq = 0;
$request = function (int $id, string $text, bool $button=false, ?int $chat=null) use ($bot, &$seq) {
    $msg = ['from'=>['id'=>$id], 'chat'=>['id'=>$chat ?? $id,'type'=>'private'], 'text'=>$text];
    $update = ['update_id'=>++$seq];
    if ($button) {
        $update['callback_query'] = ['id'=>(string)$seq,'from'=>$msg['from'],'message'=>$msg,'data'=>$text];
    } else {
        $update['message'] = $msg;
    }
    $bot->update($update);
    return $update;
};
$user = fn(int $id) => $db->query("SELECT * FROM users WHERE id=$id")->fetch();
$invite = function () use ($bot) {
    $url = $bot->manageAdmins('create');
    return '/start '.explode('?start=', $url)[1];
};
$request(11,'/start',false,22);
verify(!$user(11), 'private chat must match sender');
$request(33,'/start');
$link = $invite();
$request(11,$link);
$request(44,$link);
verify($user(11)['role']==='admin' && $user(44)['role']==='student','single-use invitation');
$link = $invite();
$bot->manageAdmins('cancel');
$request(55,$link);
verify($user(55)['role']==='student','cancelled invitation');
$link = $invite();
$db->exec("UPDATE invites SET expires_at='2001-01-01' WHERE used_by IS NULL");
$request(55,$link);
verify($user(55)['role']==='student','expired invitation');
$request(22,$invite());
$request(22,'🔑 کد گروه');
$mainCode=$db->query('SELECT join_code FROM class_groups WHERE id=1')->fetchColumn();
$request(44,'/start');
$request(44,'🎓 دانشجو');
$request(44,$mainCode);
$request(44,'علی محمدی');
$request(44,'/cancel');
$request(44,'/start');
$request(44,'رضا احمدی');
$request(44,'۰۰۹');
$request(44,'/start');
$request(44,'5555');
verify($user(44)['name']==='علی محمدی' && $user(44)['student_number']==='009','profile locked, leading zeros retained');
foreach ([33,44] as $actor) {
    $request($actor,'number',true);
    $request($actor,'44 01234');
}
verify($user(44)['student_number']==='009','student and observer cannot edit');
$bot->flush(200);
$sent = [];
$db->exec("UPDATE schedule SET active=0 WHERE id<>3");
$time = fn(int $offset) => date('Y-m-d H:i:s',time()+$offset);
$db->prepare("INSERT INTO sessions(schedule_id,starts,ends) VALUES(3,?,?)")->execute([$time(300),$time(3900)]);
$id = $db->lastInsertId();
$update = $request(44,"mark:$id",true);
$bot->update($update);
verify((int)$db->query('SELECT COUNT(*) FROM attendance')->fetchColumn()===1,'webhook replay ignored');
$error = ['ok'=>false,'error_code'=>500];
$stats = $bot->flush();
$error = null;
verify($stats['retry']===1 && $bot->queueSummary()['pending']===1,'retry explicit temporary error');
$request(11,"dec:$id:cancel",true);
$db->exec("UPDATE outbox SET next_attempt='2020-01-01' WHERE status='pending'");
$bot->flush();
verify(count($sent[44])===1 && str_contains($sent[44][0],'لغو'),'cancelled session invalidates queued receipt');
$request(11,"dec:$id:hold",true);
$bot->flush();
$sent = [];
$request(11,'number',true);
$request(11,'44 01234');
$request(44,"mark:$id",true);
$request(11,"rep:$id:simple",true);
$bot->flush();
verify($db->query('SELECT student_number FROM group_members WHERE group_id=1 AND user_id=44')->fetchColumn()==='01234' && str_contains($sent[44][0],'009') && str_contains(end($sent[11]),'009'),'receipt and report retain historical number');
verify(empty($sent[22]) && !empty($sent[33]), 'private report and observer audit routed separately');
$request(55,'/start');
$request(55,'🎓 دانشجو');
$request(55,$mainCode);
$request(55,'رضا احمدی');
$request(55,'999');
$db->exec("INSERT INTO duplicate_pairs(user_a,user_b,status) VALUES(44,55,'distinct')");
$old = $db->lastInsertId();
$request(11,'number',true);
$request(11,'44 999');
$request(11,"dup:$old:distinct",true);
$pair = $db->query('SELECT * FROM duplicate_pairs WHERE user_a=44 AND user_b=55')->fetch();
verify($pair['status']==='pending' && $pair['id']!=$old,'changed identity triggers fresh review');
$bot->flush(100);
$sent = [];
$bot->cron();
$db->prepare('UPDATE sessions SET starts=? WHERE id=?')->execute([$time(175),$id]);
$bot->flush(100);
verify(str_contains(implode(' ',$sent[44]),'تا 3 دقیقه دیگر'),'countdown refreshed at send time');
$db->prepare('UPDATE sessions SET starts=?,ends=? WHERE id=?')->execute([$time(-7200),$time(-120),$id]);
$sent = [];
$bot->cron();
$request(11,"manual:$id:add",true);
$request(11,'55');
$bot->flush(100);
verify(str_contains(implode(' ',$sent[11]),'تعداد حاضرین: 2'),'automatic report includes manual correction');
$request(11,'rename',true);
$request(11,'44');
$db->exec("UPDATE settings SET v='1' WHERE k='step_until:11'");
$request(11,'نام اشتباه');
$bot->flush();
verify($user(44)['name']==='علی محمدی' && $user(11)['state']===null,'expired operation ignored');
$sent = [];
$request(11,"rep:$id:detail",true);
$bot->manageAdmins('remove','11');
$config['observer_ids'] = [];
$bot->flush();
verify(count($sent[11])===1 && str_contains($sent[11][0],'دانشجو') && !isset($sent[33]),'revoked privileges invalidate pending deliveries');
$request(44,'👤 پروفایل من');
$error = ['ok'=>false];
$result = $bot->flush();
$error = null;
verify($result['uncertain']===1 && $bot->queueSummary()['uncertain']===1 && $bot->flush()['sent']===0,'ambiguous delivery not retried');

require __DIR__.'/groups_test.php';
require __DIR__.'/school_test.php';
require __DIR__.'/lessons_test.php';
require __DIR__.'/panel_test.php';
