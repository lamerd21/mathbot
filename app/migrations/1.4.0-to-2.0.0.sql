ALTER TABLE class_groups ADD title VARCHAR(64) NULL, ADD enrollment ENUM('open','approval','closed') NOT NULL DEFAULT 'open', ADD capacity INT NOT NULL DEFAULT 500, ADD daily_messages INT NOT NULL DEFAULT 10, ADD term_id INT NOT NULL DEFAULT 0, ADD official_days TINYINT NOT NULL DEFAULT 0;
ALTER TABLE users ADD suspended TINYINT NOT NULL DEFAULT 0;
ALTER TABLE group_members ADD status ENUM('active','left','blocked','pending') NOT NULL DEFAULT 'active', ADD joined_at DATETIME NULL, ADD INDEX (group_id,status);
UPDATE group_members SET joined_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 210 MINUTE) WHERE joined_at IS NULL;
UPDATE users SET state=NULL,state_data=NULL WHERE state IS NOT NULL;
UPDATE outbox SET status='skipped' WHERE status='pending' AND kind='step';
DELETE FROM settings WHERE k LIKE 'step_until:%';
CREATE TABLE lessons (
 id INT AUTO_INCREMENT PRIMARY KEY, group_id INT NOT NULL, title VARCHAR(64) NOT NULL, absence_limit INT NOT NULL DEFAULT 2, late_after INT NULL,
 UNIQUE KEY group_title(group_id,title)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO lessons(id,group_id,title) SELECT id,group_id,CONCAT('درس ',id) FROM schedule;
ALTER TABLE schedule DROP INDEX slot, ADD lesson_id INT NOT NULL DEFAULT 0, ADD INDEX (lesson_id,term_id), ADD title VARCHAR(64) NULL, ADD term_id INT NOT NULL DEFAULT 0, ADD archived TINYINT NOT NULL DEFAULT 0, ADD absence_limit INT NOT NULL DEFAULT 2, ADD late_after INT NULL, ADD once_on DATE NOT NULL DEFAULT '1000-01-01', ADD UNIQUE KEY slot(group_id,term_id,weekday,starts,ends,once_on,lesson_id);
UPDATE schedule SET lesson_id=id,title=CONCAT('درس ',id);
ALTER TABLE sessions ADD extra TINYINT NOT NULL DEFAULT 0, ADD absence_checked TINYINT NOT NULL DEFAULT 0, ADD INDEX(absence_checked,ends);
UPDATE sessions SET absence_checked=1 WHERE ends<DATE_ADD(UTC_TIMESTAMP(),INTERVAL 210 MINUTE);
ALTER TABLE attendance ADD late TINYINT NOT NULL DEFAULT 0;
ALTER TABLE outbox ADD INDEX deliveries(chat_id,status,kind), ADD INDEX scope_session(session_id,kind);
CREATE TABLE terms (
 id INT AUTO_INCREMENT PRIMARY KEY, group_id INT NOT NULL, title VARCHAR(64) NOT NULL, first_day DATE NOT NULL, last_day DATE NOT NULL,
 INDEX(group_id,last_day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE holidays (
 group_id INT NOT NULL, day_off DATE NOT NULL, title VARCHAR(100) NOT NULL, PRIMARY KEY(group_id,day_off)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE broadcasts (
 token VARCHAR(64) PRIMARY KEY, group_id INT NOT NULL, actor BIGINT NOT NULL, body TEXT NOT NULL, created_at DATETIME NOT NULL,
 INDEX(group_id,created_at), INDEX(actor,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE appeals (
 id BIGINT AUTO_INCREMENT PRIMARY KEY, group_id INT NOT NULL, session_id BIGINT NOT NULL, user_id BIGINT NOT NULL,
 reason TEXT NOT NULL, created_at DATETIME NOT NULL, decision ENUM('pending','accepted','rejected') NOT NULL DEFAULT 'pending',
 reviewer BIGINT NULL, reviewed_at DATETIME NULL, UNIQUE KEY appeal(session_id,user_id),INDEX(group_id,decision)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE complaints (
 id BIGINT AUTO_INCREMENT PRIMARY KEY, group_id INT NOT NULL, reporter BIGINT NOT NULL, body TEXT NOT NULL, created_at DATETIME NOT NULL, resolved TINYINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE worker_health (
 worker INT PRIMARY KEY, started_at DATETIME NULL, last_ok DATETIME NULL, alerted_at DATETIME NULL, last_delivery VARCHAR(512) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO settings VALUES ('admin_signup','1'),('cron_workers','1'),('schema_version','2.0.0');
