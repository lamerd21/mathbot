-- Run once, ONLY on an existing v1.0 database, after backing up.
ALTER TABLE users ADD COLUMN student_number VARCHAR(32) NULL AFTER name, ADD INDEX idx_student_number (student_number);
ALTER TABLE attendance ADD COLUMN student_number VARCHAR(32) NULL AFTER name;
