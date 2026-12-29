--
-- This updates a 1.39.63 database to 1.39.64
--
-- Bring upgraded databases in line with zm_create.sql.in: Logs.Pid.
--
-- Logs.Pid is smallint(6) in databases created by 1.26 through 1.29. zm_update-1.29.1.sql
-- widened it in 2016, and a 2017 merge dropped that statement from zm_update-1.31.0.sql, so
-- no script widens it now. A process ID above 32767 is refused under strict mode.
--
-- zmupdate runs a script only when its version is at or above the database's stamp, so this
-- one covers every database stamped up to 1.39.64. The widening is guarded by data_type, so
-- the table is copied only while the column is narrow.
--

SET @s = (SELECT IF(
  (SELECT DATA_TYPE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Logs' AND COLUMN_NAME = 'Pid') = 'smallint',
  'ALTER TABLE `Logs` MODIFY `Pid` int(10) DEFAULT NULL',
  'SELECT \'Logs.Pid is already wide\''));

PREPARE stmt FROM @s;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
