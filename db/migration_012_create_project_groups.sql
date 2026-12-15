-- Student project groups, filled in from the public form at /form/project-group/
-- and viewed / exported from Admin > Student Corner > Project Groups.
--
-- One row per group in `project_groups`, one row per student in
-- `project_group_members`. A student (enrollment number) can belong to only one
-- group: the UNIQUE key on enrollment_no enforces that.
-- Deleting a group deletes its members (ON DELETE CASCADE).

CREATE TABLE IF NOT EXISTS `project_groups` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `project_title` VARCHAR(255) NOT NULL,
  `team_size` TINYINT UNSIGNED NOT NULL,
  `submitted_ip` VARCHAR(45) NOT NULL DEFAULT '',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_project_groups_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `project_group_members` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `group_id` INT NOT NULL,
  `member_no` TINYINT UNSIGNED NOT NULL,
  `enrollment_no` VARCHAR(20) NOT NULL,
  `student_name` VARCHAR(100) NOT NULL,
  `batch` ENUM('A','B') NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_project_member_enrollment` (`enrollment_no`),
  KEY `idx_project_member_group` (`group_id`),
  CONSTRAINT `fk_project_member_group` FOREIGN KEY (`group_id`)
    REFERENCES `project_groups` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
