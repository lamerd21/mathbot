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
ALTER TABLE users ADD COLUMN current_group INT NULL, ADD COLUMN admin_blocked TINYINT NOT NULL DEFAULT 0, ADD INDEX(current_group,role);
ALTER TABLE schedule ADD COLUMN group_id INT NOT NULL DEFAULT 1, DROP INDEX slot, ADD UNIQUE KEY slot(group_id,weekday,starts,ends);
ALTER TABLE duplicate_pairs ADD COLUMN group_id INT NOT NULL DEFAULT 1, DROP INDEX pair, ADD UNIQUE KEY pair(group_id,user_a,user_b);
INSERT INTO group_members(group_id,user_id) SELECT 1,id FROM users WHERE role<>'observer';
UPDATE users SET current_group=1,state=NULL,state_data=NULL;
DELETE FROM settings WHERE k LIKE 'step_until:%';
UPDATE outbox SET status='skipped' WHERE status='pending' AND kind='step';
UPDATE sessions s JOIN schedule sc ON s.schedule_id=sc.id
 SET s.decision='removed' WHERE sc.active=0 AND s.status='cancelled' AND s.starts>DATE_ADD(UTC_TIMESTAMP(),INTERVAL 210 MINUTE);
