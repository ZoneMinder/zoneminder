--
-- ZM_UPLOAD_PASS holds the password for the remote upload account but shipped
-- with Private = 0, so the Config API returned it to System=View accounts and
-- the web UI wrote it into every page as a JavaScript constant for any logged-in
-- user. Mark it Private so it is withheld like the other secrets.
-- refs GHSA-8g63-hqg8-82cv
--
UPDATE `Config` SET `Private` = 1 WHERE `Name` = 'ZM_UPLOAD_PASS';

--
-- Bring upgraded databases in line with zm_create.sql.in: Logs.Pid.
--
-- Logs.Pid is smallint(6) in databases created by 1.26 through 1.29. zm_update-1.29.1.sql
-- widened it in 2016, and a 2017 merge dropped that statement from zm_update-1.31.0.sql, so
-- no other script widens it. A process ID above 32767 is refused under strict mode.
--

SET @s = (SELECT IF(
  (SELECT DATA_TYPE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Logs' AND COLUMN_NAME = 'Pid') = 'smallint',
  'ALTER TABLE `Logs` MODIFY `Pid` int(10) DEFAULT NULL',
  'SELECT \'Logs.Pid is already wide\''));

PREPARE stmt FROM @s;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
