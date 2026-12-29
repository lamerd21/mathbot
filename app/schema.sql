CREATE TABLE IF NOT EXISTS users (
 id BIGINT PRIMARY KEY, chat_id BIGINT NOT NULL, role ENUM('student','admin','owner','observer') NOT NULL DEFAULT 'student',
 name VARCHAR(150) NULL, student_number VARCHAR(32) NULL, state VARCHAR(60) NULL, state_data TEXT NULL, created_at DATETIME NOT NULL,
 current_group INT NULL, admin_blocked TINYINT NOT NULL DEFAULT 0, INDEX(current_group,role), INDEX(role), INDEX(student_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS settings (k VARCHAR(60) PRIMARY KEY, v VARCHAR(255) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO settings VALUES ('reminder_enabled','1'),('reminder_minutes','10'),('cancel_prompt_time','18:00'),('attendance_before','10'),('attendance_after','120'),('auto_report','1');
CREATE TABLE IF NOT EXISTS schedule (
 id INT AUTO_INCREMENT PRIMARY KEY, weekday TINYINT NOT NULL, starts TIME NOT NULL, ends TIME NOT NULL, active TINYINT NOT NULL DEFAULT 1,
 group_id INT NOT NULL DEFAULT 1, UNIQUE KEY slot(group_id,weekday,starts,ends)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO schedule(weekday,starts,ends) VALUES (1,'10:00','12:00'),(3,'10:00','12:00'),(4,'13:00','15:00');
CREATE TABLE IF NOT EXISTS sessions (
 id BIGINT AUTO_INCREMENT PRIMARY KEY, schedule_id INT NOT NULL, starts DATETIME NOT NULL, ends DATETIME NOT NULL,
 status ENUM('scheduled','cancelled') NOT NULL DEFAULT 'scheduled', decision VARCHAR(20) NULL,
 UNIQUE KEY occurrence(schedule_id,starts), INDEX(starts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS attendance (
 session_id BIGINT NOT NULL, user_id BIGINT NOT NULL, name VARCHAR(150) NOT NULL, student_number VARCHAR(32) NULL, recorded_at DATETIME NOT NULL,
 method ENUM('self','manual') NOT NULL DEFAULT 'self', PRIMARY KEY(session_id,user_id), INDEX(user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS duplicate_pairs (
 id BIGINT AUTO_INCREMENT PRIMARY KEY, user_a BIGINT NOT NULL, user_b BIGINT NOT NULL,
 status ENUM('pending','duplicate','distinct') NOT NULL DEFAULT 'pending', reviewed_by BIGINT NULL, reviewed_at DATETIME NULL,
 group_id INT NOT NULL DEFAULT 1, UNIQUE KEY pair(group_id,user_a,user_b), INDEX(user_b), INDEX(status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS invites (
 token_hash CHAR(64) PRIMARY KEY, created_by BIGINT NOT NULL, expires_at DATETIME NOT NULL, used_by BIGINT NULL, used_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS audit (
 id BIGINT AUTO_INCREMENT PRIMARY KEY, actor BIGINT NOT NULL, action VARCHAR(150) NOT NULL, details TEXT NOT NULL, created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS outbox (
 id BIGINT AUTO_INCREMENT PRIMARY KEY, event_key VARCHAR(190) NOT NULL UNIQUE, chat_id BIGINT NOT NULL,
 payload TEXT NOT NULL, session_id BIGINT NULL, kind VARCHAR(30) NOT NULL DEFAULT 'generic',
 status ENUM('pending','sent','failed','skipped') NOT NULL DEFAULT 'pending', attempts INT NOT NULL DEFAULT 0, next_attempt DATETIME NOT NULL, last_error TEXT NULL,
 INDEX(status,next_attempt)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS processed_updates (id BIGINT PRIMARY KEY, created_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS class_groups (
 id INT AUTO_INCREMENT PRIMARY KEY, creator_id BIGINT NULL UNIQUE, join_code CHAR(12) NULL UNIQUE,
 enabled TINYINT NOT NULL DEFAULT 1, active_limit INT NULL, weekly_limit INT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO class_groups(id) VALUES(1);
CREATE TABLE IF NOT EXISTS group_members (
 group_id INT NOT NULL, user_id BIGINT NOT NULL, name VARCHAR(150) NULL, student_number VARCHAR(32) NULL,
 PRIMARY KEY(group_id,user_id), INDEX(user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS class_creations (
 id BIGINT AUTO_INCREMENT PRIMARY KEY, group_id INT NOT NULL, actor BIGINT NOT NULL, schedule_id INT NOT NULL,
 created_at DATETIME NOT NULL, INDEX(group_id,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO settings VALUES ('limit_active','7'),('limit_weekly','30');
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
