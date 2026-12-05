--
-- This updates a 1.39.59 database to 1.39.60
--
-- Bring upgraded databases in line with zm_create.sql.in.
--

--
-- Zones and ZonePresets have had ExtendAlarmFrames since 1.27.1, but the update
-- script that added it was renamed and later removed, so a database upgraded
-- from before 1.27.1 never gets the column.
--

SELECT 'Checking for ExtendAlarmFrames in Zones';
SET @s = (SELECT IF(
  (SELECT COUNT(*)
  FROM INFORMATION_SCHEMA.COLUMNS
  WHERE table_name = 'Zones'
  AND table_schema = DATABASE()
  AND column_name = 'ExtendAlarmFrames'
  ) > 0,
"SELECT 'Column ExtendAlarmFrames already exists in Zones'",
"ALTER TABLE `Zones` ADD COLUMN `ExtendAlarmFrames` smallint(5) unsigned NOT NULL default 0 AFTER `OverloadFrames`"
));

PREPARE stmt FROM @s;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SELECT 'Checking for ExtendAlarmFrames in ZonePresets';
SET @s = (SELECT IF(
  (SELECT COUNT(*)
  FROM INFORMATION_SCHEMA.COLUMNS
  WHERE table_name = 'ZonePresets'
  AND table_schema = DATABASE()
  AND column_name = 'ExtendAlarmFrames'
  ) > 0,
"SELECT 'Column ExtendAlarmFrames already exists in ZonePresets'",
"ALTER TABLE `ZonePresets` ADD COLUMN `ExtendAlarmFrames` smallint(5) unsigned NOT NULL default 0 AFTER `OverloadFrames`"
));

PREPARE stmt FROM @s;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

--
-- Monitors.V4LMultiBuffer and Monitors.V4LCapturesPerFrame came from the same
-- removed script, so a database upgraded through the remaining scripts never
-- gets either column. zm_update-1.31.0.sql later modifies V4LMultiBuffer and
-- assumes it is there. Add a missing column, and make an existing column
-- nullable without a default like the columns zm_create.sql.in declares.
--

SELECT 'Checking for V4LMultiBuffer in Monitors';
SET @s = (SELECT IF(
  (SELECT COUNT(*)
  FROM INFORMATION_SCHEMA.COLUMNS
  WHERE table_name = 'Monitors'
  AND table_schema = DATABASE()
  AND column_name = 'V4LMultiBuffer'
  ) > 0,
"SELECT 'Column V4LMultiBuffer already exists in Monitors'",
"ALTER TABLE `Monitors` ADD COLUMN `V4LMultiBuffer` tinyint(1) unsigned AFTER `Format`"
));

PREPARE stmt FROM @s;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF(
  (SELECT COUNT(*)
  FROM INFORMATION_SCHEMA.COLUMNS
  WHERE table_name = 'Monitors'
  AND table_schema = DATABASE()
  AND column_name = 'V4LMultiBuffer'
  AND (is_nullable = 'NO' OR column_default IS NOT NULL)
  ) > 0,
"ALTER TABLE `Monitors` MODIFY `V4LMultiBuffer` tinyint(1) unsigned",
"SELECT 'Column V4LMultiBuffer already nullable with no default in Monitors'"
));

PREPARE stmt FROM @s;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SELECT 'Checking for V4LCapturesPerFrame in Monitors';
SET @s = (SELECT IF(
  (SELECT COUNT(*)
  FROM INFORMATION_SCHEMA.COLUMNS
  WHERE table_name = 'Monitors'
  AND table_schema = DATABASE()
  AND column_name = 'V4LCapturesPerFrame'
  ) > 0,
"SELECT 'Column V4LCapturesPerFrame already exists in Monitors'",
"ALTER TABLE `Monitors` ADD COLUMN `V4LCapturesPerFrame` tinyint(3) unsigned AFTER `V4LMultiBuffer`"
));

PREPARE stmt FROM @s;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF(
  (SELECT COUNT(*)
  FROM INFORMATION_SCHEMA.COLUMNS
  WHERE table_name = 'Monitors'
  AND table_schema = DATABASE()
  AND column_name = 'V4LCapturesPerFrame'
  AND (is_nullable = 'NO' OR column_default IS NOT NULL)
  ) > 0,
"ALTER TABLE `Monitors` MODIFY `V4LCapturesPerFrame` tinyint(3) unsigned",
"SELECT 'Column V4LCapturesPerFrame already nullable with no default in Monitors'"
));

PREPARE stmt FROM @s;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

--
-- Monitors.Options and Monitors.MotionFrameSkip came from the same removed
-- script.
--

SELECT 'Checking for Options in Monitors';
SET @s = (SELECT IF(
  (SELECT COUNT(*)
  FROM INFORMATION_SCHEMA.COLUMNS
  WHERE table_name = 'Monitors'
  AND table_schema = DATABASE()
  AND column_name = 'Options'
  ) > 0,
"SELECT 'Column Options already exists in Monitors'",
"ALTER TABLE `Monitors` ADD COLUMN `Options` varchar(255) AFTER `SecondPath`"
));

PREPARE stmt FROM @s;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @s = (SELECT IF(
  (SELECT COUNT(*)
  FROM INFORMATION_SCHEMA.COLUMNS
  WHERE table_name = 'Monitors'
  AND table_schema = DATABASE()
  AND column_name = 'Options'
  AND (is_nullable = 'NO' OR column_default IS NOT NULL)
  ) > 0,
"ALTER TABLE `Monitors` MODIFY `Options` varchar(255)",
"SELECT 'Column Options already nullable with no default in Monitors'"
));

PREPARE stmt FROM @s;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SELECT 'Checking for MotionFrameSkip in Monitors';
SET @s = (SELECT IF(
  (SELECT COUNT(*)
  FROM INFORMATION_SCHEMA.COLUMNS
  WHERE table_name = 'Monitors'
  AND table_schema = DATABASE()
  AND column_name = 'MotionFrameSkip'
  ) > 0,
"SELECT 'Column MotionFrameSkip already exists in Monitors'",
"ALTER TABLE `Monitors` ADD COLUMN `MotionFrameSkip` smallint(5) unsigned NOT NULL default '0' AFTER `MinSectionLength`"
));

PREPARE stmt FROM @s;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

--
-- zm_update-1.31.17.sql and zm_update-1.31.35.sql add Events.Scheme with default
-- 'Deep', while zm_create.sql.in defaults it to 'Medium'. Give an upgraded
-- column the fresh default.
--

SELECT 'Checking the default of Scheme in Events';
SET @s = (SELECT IF(
  (SELECT COUNT(*)
  FROM INFORMATION_SCHEMA.COLUMNS
  WHERE table_name = 'Events'
  AND table_schema = DATABASE()
  AND column_name = 'Scheme'
  AND COALESCE(column_default, '') <> 'Medium'
  ) > 0,
"ALTER TABLE `Events` MODIFY `Scheme` enum('Deep','Medium','Shallow') NOT NULL default 'Medium'",
"SELECT 'Column Scheme already defaults to Medium in Events'"
));

PREPARE stmt FROM @s;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
