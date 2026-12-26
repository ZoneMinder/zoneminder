--
-- This updates a 1.39.62 database to 1.39.63
--

--
-- Add AutoResolution to Monitors: when set, zmc takes Width and Height from the
-- camera when it first connects and again whenever the camera's size changes.
-- Off for existing monitors, whose size may differ from the camera's on purpose.
--

SELECT 'Checking for AutoResolution in Monitors';
SET @s = (SELECT IF(
  (SELECT COUNT(*)
  FROM INFORMATION_SCHEMA.COLUMNS
  WHERE table_name = 'Monitors'
  AND table_schema = DATABASE()
  AND column_name = 'AutoResolution'
  ) > 0,
"SELECT 'Column AutoResolution already exists in Monitors'",
"ALTER TABLE `Monitors` ADD COLUMN `AutoResolution` BOOLEAN NOT NULL DEFAULT false AFTER `Height`"
));

PREPARE stmt FROM @s;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
