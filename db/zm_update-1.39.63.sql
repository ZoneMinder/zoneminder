--
-- This updates a 1.39.62 database to 1.39.63
--
-- Add capture-side dims to Monitor_Status so the web UI can read the
-- actual resolution a running monitor is producing without having to
-- attach to /dev/shm. A monitor whose size is taken from the camera keeps Monitors.Width/Height at
-- 0; these columns are the live source of truth populated by zmc
-- once the camera is open. NULL when zmc hasn't reported yet.
--

SELECT 'Checking for CaptureWidth in Monitor_Status' AS '';
SET @s = (SELECT IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE table_schema = DATABASE()
      AND table_name = 'Monitor_Status'
      AND column_name = 'CaptureWidth') > 0,
  "SELECT 'Column CaptureWidth already exists in Monitor_Status'",
  "ALTER TABLE Monitor_Status ADD COLUMN `CaptureWidth` int(10) unsigned default NULL AFTER `CaptureBandwidth`"
));
PREPARE stmt FROM @s;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SELECT 'Checking for CaptureHeight in Monitor_Status' AS '';
SET @s = (SELECT IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE table_schema = DATABASE()
      AND table_name = 'Monitor_Status'
      AND column_name = 'CaptureHeight') > 0,
  "SELECT 'Column CaptureHeight already exists in Monitor_Status'",
  "ALTER TABLE Monitor_Status ADD COLUMN `CaptureHeight` int(10) unsigned default NULL AFTER `CaptureWidth`"
));
PREPARE stmt FROM @s;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
