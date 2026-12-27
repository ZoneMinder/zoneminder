--
-- This updates a 1.39.62 database to 1.39.63
--

--
-- Add LastWidth and LastHeight to Monitors: the last size zmc took from the camera.
-- It does that for an Ffmpeg monitor whose Width and Height are 0. Those stay 0, so
-- they only ever hold a size that somebody typed.
--

SELECT 'Checking for LastWidth and LastHeight in Monitors';
SET @s = (SELECT IF(
  (SELECT COUNT(*)
  FROM INFORMATION_SCHEMA.COLUMNS
  WHERE table_name = 'Monitors'
  AND table_schema = DATABASE()
  AND column_name = 'LastWidth'
  ) > 0,
"SELECT 'Columns LastWidth and LastHeight already exist in Monitors'",
"ALTER TABLE `Monitors` ADD COLUMN `LastWidth` smallint(5) unsigned NOT NULL default '0' AFTER `Height`, ADD COLUMN `LastHeight` smallint(5) unsigned NOT NULL default '0' AFTER `LastWidth`"
));

PREPARE stmt FROM @s;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
