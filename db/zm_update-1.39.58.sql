--
-- This updates a 1.39.57 database to 1.39.58
--
-- Bring upgraded databases in line with zm_create.sql.in.
--

--
-- Zones.MonitorId has been ON DELETE CASCADE in zm_create.sql.in, but databases
-- created by an older release keep a plain foreign key, so deleting a monitor
-- that still has zones is refused. zm_update-1.35.11.sql can leave more than one
-- plain key. Find the keys by what they reference, because their names differ
-- between installs, drop every one that does not cascade, and add the cascading
-- key only when none exists. Zones whose monitor is gone would make the add fail,
-- so say so and leave the keys as they are instead. The list of keys to drop can
-- be longer than the default group_concat_max_len, and a key name may contain a
-- backtick.
--

SET @gcml = @@SESSION.group_concat_max_len;
SET SESSION group_concat_max_len = 1048576;
SET @fk_plain = (SELECT GROUP_CONCAT(CONCAT('DROP FOREIGN KEY `', REPLACE(k.constraint_name, '`', '``'), '`') SEPARATOR ', ')
  FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE k
  JOIN INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS r
    ON r.constraint_schema = k.table_schema AND r.constraint_name = k.constraint_name
    AND r.table_name = k.table_name
  WHERE k.table_schema = DATABASE() AND k.table_name = 'Zones' AND k.column_name = 'MonitorId'
  AND k.referenced_table_name = 'Monitors' AND r.delete_rule <> 'CASCADE');
SET SESSION group_concat_max_len = @gcml;
SET @fk_cascade = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE k
  JOIN INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS r
    ON r.constraint_schema = k.table_schema AND r.constraint_name = k.constraint_name
    AND r.table_name = k.table_name
  WHERE k.table_schema = DATABASE() AND k.table_name = 'Zones' AND k.column_name = 'MonitorId'
  AND k.referenced_table_name = 'Monitors' AND r.delete_rule = 'CASCADE');
SET @fk_orphans = (SELECT COUNT(*) FROM `Zones` z WHERE NOT EXISTS (SELECT 1 FROM `Monitors` m WHERE m.Id = z.MonitorId));
SET @s = (SELECT CASE
  WHEN @fk_cascade > 0 AND @fk_plain IS NULL
    THEN "SELECT 'Zones.MonitorId foreign key already cascades'"
  WHEN @fk_cascade > 0
    THEN CONCAT('ALTER TABLE `Zones` ', @fk_plain)
  WHEN @fk_orphans > 0
    THEN CONCAT("SELECT 'Zones.MonitorId foreign key not changed: ", @fk_orphans, " zones belong to a monitor that no longer exists. Delete them and add FOREIGN KEY (MonitorId) REFERENCES Monitors (Id) ON DELETE CASCADE to Zones by hand'")
  WHEN @fk_plain IS NULL
    THEN 'ALTER TABLE `Zones` ADD FOREIGN KEY (`MonitorId`) REFERENCES `Monitors` (`Id`) ON DELETE CASCADE'
  ELSE CONCAT('ALTER TABLE `Zones` ', @fk_plain, ', ADD FOREIGN KEY (`MonitorId`) REFERENCES `Monitors` (`Id`) ON DELETE CASCADE')
  END);
PREPARE stmt FROM @s;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

--
-- The Events_Hour, Events_Day, Events_Week, Events_Month and Events_Archived
-- tables were created with an int EventId by 1.31.x, while Events.Id is bigint
-- and zm_create.sql.in declares them bigint. Test the data type, not the column
-- type: MySQL 8 reports bigint without a display width.
--

SET @s = (SELECT IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE table_schema = DATABASE() AND table_name = 'Events_Hour' AND column_name = 'EventId'
   AND data_type = 'int') > 0,
  "ALTER TABLE `Events_Hour` MODIFY `EventId` BIGINT unsigned NOT NULL",
  "SELECT 'Events_Hour.EventId already bigint'"));
PREPARE stmt FROM @s;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE table_schema = DATABASE() AND table_name = 'Events_Day' AND column_name = 'EventId'
   AND data_type = 'int') > 0,
  "ALTER TABLE `Events_Day` MODIFY `EventId` BIGINT unsigned NOT NULL",
  "SELECT 'Events_Day.EventId already bigint'"));
PREPARE stmt FROM @s;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE table_schema = DATABASE() AND table_name = 'Events_Week' AND column_name = 'EventId'
   AND data_type = 'int') > 0,
  "ALTER TABLE `Events_Week` MODIFY `EventId` BIGINT unsigned NOT NULL",
  "SELECT 'Events_Week.EventId already bigint'"));
PREPARE stmt FROM @s;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE table_schema = DATABASE() AND table_name = 'Events_Month' AND column_name = 'EventId'
   AND data_type = 'int') > 0,
  "ALTER TABLE `Events_Month` MODIFY `EventId` BIGINT unsigned NOT NULL",
  "SELECT 'Events_Month.EventId already bigint'"));
PREPARE stmt FROM @s;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE table_schema = DATABASE() AND table_name = 'Events_Archived' AND column_name = 'EventId'
   AND data_type = 'int') > 0,
  "ALTER TABLE `Events_Archived` MODIFY `EventId` BIGINT unsigned NOT NULL",
  "SELECT 'Events_Archived.EventId already bigint'"));
PREPARE stmt FROM @s;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

--
-- zm_update-1.33.13.sql widened Monitors.MaxFPS to decimal(5,3) but
-- zm_create.sql.in kept decimal(5,2), so a fresh install rounded a rate such as
-- 0.017 to 0.02. decimal(5,3) tops out at 99.999, which a fresh install's column
-- exceeds (it holds 999.99) and the monitor form lets a rate over 100 be saved, so
-- narrowing to it fails under strict SQL mode. zm_create.sql.in now has
-- decimal(6,3), which holds both; this widens a column that is narrower.
--

SET @s = (SELECT IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE table_schema = DATABASE() AND table_name = 'Monitors' AND column_name = 'MaxFPS'
   AND data_type = 'decimal' AND (numeric_precision < 6 OR numeric_scale < 3)) > 0,
  "ALTER TABLE `Monitors` MODIFY `MaxFPS` decimal(6,3) default NULL",
  "SELECT 'Monitors.MaxFPS already at least decimal(6,3)'"));
PREPARE stmt FROM @s;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
