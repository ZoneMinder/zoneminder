--
-- This updates a 1.39.64 database to 1.39.65
--

--
-- Add MotionDetectionBackend to Monitors: what motion detection runs on. It
-- replaces the ZM_VK_MONITOR environment variable. Existing monitors stay on
-- the CPU.
--

SELECT 'Checking for MotionDetectionBackend in Monitors';
SET @s = (SELECT IF(
  (SELECT COUNT(*)
  FROM INFORMATION_SCHEMA.COLUMNS
  WHERE table_name = 'Monitors'
  AND table_schema = DATABASE()
  AND column_name = 'MotionDetectionBackend'
  ) > 0,
"SELECT 'Column MotionDetectionBackend already exists in Monitors'",
"ALTER TABLE `Monitors` ADD COLUMN `MotionDetectionBackend` enum('CPU','Vulkan') NOT NULL default 'CPU' AFTER `MotionFrameSkip`"
));

PREPARE stmt FROM @s;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
