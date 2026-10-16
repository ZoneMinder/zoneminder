--
-- This updates a 1.39.62 database to 1.39.63
--
-- Add Monitors.VerifyTLS: whether the web interface checks the camera's TLS
-- certificate when it fetches from the camera itself (the Add Monitors
-- thumbnail and the network probe). Default 0 keeps what every monitor does
-- today: cameras usually ship a self-signed certificate, so it is not checked
-- unless the admin turns it on for that monitor.
--

SELECT 'Checking for VerifyTLS in Monitors';
SET @s = (SELECT IF(
  (SELECT COUNT(*)
  FROM INFORMATION_SCHEMA.COLUMNS
  WHERE table_name = 'Monitors'
  AND table_schema = DATABASE()
  AND column_name = 'VerifyTLS'
  ) > 0,
"SELECT 'Column VerifyTLS already exists in Monitors'",
"ALTER TABLE `Monitors` ADD COLUMN `VerifyTLS` tinyint(1) unsigned NOT NULL default '0' AFTER `Pass`"
));

PREPARE stmt FROM @s;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
