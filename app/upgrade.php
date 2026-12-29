<?php
// Only bundled version steps are accepted. Always take a database snapshot first.
function schemaVersion(PDO $db): string {
    $version=$db->query("SELECT v FROM settings WHERE k='schema_version'")->fetchColumn();
    if($version)return $version;
    return $db->query("SHOW COLUMNS FROM users LIKE 'current_group'")->fetchColumn()?'1.4.0':'1.3.4';
}
function upgradeDatabase(PDO $db): void {
    if(!$db->query("SELECT GET_LOCK('attendance_state',10)")->fetchColumn())throw new RuntimeException('Busy');
    try{
        $version=schemaVersion($db);
        if($version==='2.0.0')return;
        if(!in_array($version,['1.3.4','1.4.0'],true))throw new RuntimeException('Unknown version');
        $steps=$version==='1.3.4'?['1.3.4-to-1.4.0']:[];
        $steps[]='1.4.0-to-2.0.0';
        foreach($steps as $step){
            $sql=file_get_contents(__DIR__."/migrations/$step.sql");
            if(!$sql)throw new RuntimeException('Missing migration');
            foreach(explode(';',$sql) as $command)if(trim($command)!=='')$db->exec($command);
        }
        // Old broadcasts have one outbox row per recipient.
        $insert=$db->prepare('INSERT IGNORE INTO broadcasts(token,group_id,actor,body,created_at) VALUES(?,?,?,?,?)');
        $cursor=0;
        do{
            $rows=$db->query("SELECT id,event_key,payload FROM outbox WHERE kind='broadcast' AND id>$cursor ORDER BY id LIMIT 250")->fetchAll();
            foreach($rows as $row){
                $cursor=(int)$row['id'];
                $p=json_decode($row['payload'],true);
                $meta=$p['_delivery']??[];
                if(isset($meta['group'],$meta['actor'],$meta['queued_at'],$p['text'])&&preg_match('/^broadcast:([a-f0-9]+):/',$row['event_key'],$m))
                    $insert->execute([$m[1],$meta['group'],$meta['actor'],$p['text'],$meta['queued_at']]);
            }
        }while(count($rows)===250);
    }finally{$db->query("SELECT RELEASE_LOCK('attendance_state')");}
}
function backupFolder(): string {
    $dir=__DIR__.'/private-backups';
    if(!is_dir($dir)&&!mkdir($dir,0700))throw new RuntimeException('Backup directory');
    return $dir;
}
function createBackup(PDO $db): string {
    $name='mathbot-'.date('Ymd-His').'-'.bin2hex(random_bytes(5)).'.sql';
    $path=backupFolder().'/'.$name;
    $fp=fopen($path.'.part','xb');
    if(!$fp)throw new RuntimeException('Backup file');
    chmod($path.'.part',0600);
    $write=static function(string $sql)use($fp){
        if(fwrite($fp,$sql)!==strlen($sql))throw new RuntimeException('Storage full');
    };
    try{
        $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->beginTransaction();
        $write("SET NAMES utf8mb4;\nSET sql_mode='';\n");
        $tables=['users','settings','schedule','sessions','attendance','duplicate_pairs','invites','audit','outbox','processed_updates','class_groups','group_members','class_creations','lessons','terms','holidays','broadcasts','appeals','complaints','worker_health'];
        foreach($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table){
            if(!in_array($table,$tables,true))continue;
            $ddl=$db->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1];
            $write($ddl.";\n");
            $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false);
            $result=$db->query("SELECT * FROM `$table`");
            while($row=$result->fetch(PDO::FETCH_NUM)){
                $values=array_map(fn($v)=>$v===null?'NULL':$db->quote((string)$v),$row);
                $write("INSERT INTO `$table` VALUES (".implode(',',$values).");\n");
            }
            $result->closeCursor();
            $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,true);
        }
        $db->commit();
        if(!fflush($fp))throw new RuntimeException('Backup flush');
        fclose($fp);
        if(!rename($path.'.part',$path))throw new RuntimeException('Backup rename');
        return $name;
    }finally{
        if(is_resource($fp))fclose($fp);
        if($db->inTransaction())$db->rollBack();
        $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,true);
    }
}
