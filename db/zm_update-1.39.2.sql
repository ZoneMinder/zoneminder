--
-- Convert Zone Coords from pixel values to percentage values (0.00-100.00)
-- so that zones are resolution-independent, and with them the six limits
-- (MinAlarmPixels etc.) from pixel counts to percentages of the zone area.
--
-- Both have to change in the same UPDATE. zmc reads the limits as pixels when
-- Coords are pixels and as percentages when Coords are percentages, so Coords
-- are what says which a limit is. Once they have changed, a limit of 50 could
-- be either. zm_update-1.39.3.sql used to convert the limits afterwards, and
-- had to leave everything up to 100 alone.
--

-- Coords is tinytext (255 bytes).  The percentage form is longer than the pixel
-- form it replaces -- up to 13 bytes per point ("100.00,100.00") against 9
-- ("1920,1080") -- so a zone with enough points can overflow and be silently
-- truncated by the conversion below, which destroys the polygon.  Widen the
-- column first.  See also zm_update-1.39.23.sql, which does the same for
-- installations that are already past this version.
ALTER TABLE Zones MODIFY `Coords` TEXT NOT NULL;

-- The limits need decimals to hold percentages below 1. Integer columns also
-- mean that no percentage was ever stored in them: the first version that
-- saved one had these as DECIMAL. So in a zone whose Coords are already
-- percentages, from an upgrade that stopped after this file for example, they
-- are still pixel counts.
SET @zone_limits_are_pixels = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE table_schema = DATABASE() AND table_name = 'Zones'
  AND column_name = 'MinAlarmPixels' AND DATA_TYPE <> 'decimal');

SET @s = (SELECT IF(@zone_limits_are_pixels = 0,
"SELECT 'Zones threshold columns already DECIMAL'",
"ALTER TABLE `Zones`
  MODIFY `MinAlarmPixels` DECIMAL(10,2) unsigned default NULL,
  MODIFY `MaxAlarmPixels` DECIMAL(10,2) unsigned default NULL,
  MODIFY `MinFilterPixels` DECIMAL(10,2) unsigned default NULL,
  MODIFY `MaxFilterPixels` DECIMAL(10,2) unsigned default NULL,
  MODIFY `MinBlobPixels` DECIMAL(10,2) unsigned default NULL,
  MODIFY `MaxBlobPixels` DECIMAL(10,2) unsigned default NULL"
));

PREPARE stmt FROM @s;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

DELIMITER //

DROP PROCEDURE IF EXISTS `zm_update_zone_coords_to_percent` //

CREATE PROCEDURE `zm_update_zone_coords_to_percent`(IN p_limits_are_pixels INT)
BEGIN
  DECLARE done INT DEFAULT FALSE;
  DECLARE v_zone_id INT;
  DECLARE v_coords TEXT;
  DECLARE v_is_percent INT;
  DECLARE v_mon_width INT;
  DECLARE v_mon_height INT;
  DECLARE v_new_coords TEXT DEFAULT '';
  DECLARE v_pair TEXT;
  DECLARE v_x_str TEXT;
  DECLARE v_y_str TEXT;
  DECLARE v_x_pct TEXT;
  DECLARE v_y_pct TEXT;
  DECLARE v_remaining TEXT;
  DECLARE v_space_pos INT;
  DECLARE v_x, v_y DOUBLE;
  DECLARE v_prev_x, v_prev_y DOUBLE;
  DECLARE v_first_x, v_first_y DOUBLE;
  DECLARE v_have_first INT;
  DECLARE v_area, v_edge DOUBLE;

  -- Monitors holds the size the camera sends. Zones are drawn on the picture
  -- after rotation, which swaps the two sides at 90 and 270 degrees.
  DECLARE cur CURSOR FOR
    SELECT z.Id, z.Coords,
           IF(m.Orientation IN ('ROTATE_90','ROTATE_270'), m.Height, m.Width),
           IF(m.Orientation IN ('ROTATE_90','ROTATE_270'), m.Width, m.Height)
    FROM Zones z
    JOIN Monitors m ON z.MonitorId = m.Id
    WHERE m.Width > 0 AND m.Height > 0;

  DECLARE CONTINUE HANDLER FOR NOT FOUND SET done = TRUE;

  OPEN cur;

  read_loop: LOOP
    FETCH cur INTO v_zone_id, v_coords, v_mon_width, v_mon_height;
    IF done THEN
      LEAVE read_loop;
    END IF;

    -- Skip if coords already look like percentages (contain a decimal point)
    SET v_is_percent = v_coords LIKE '%.%';
    IF v_is_percent AND NOT p_limits_are_pixels THEN
      ITERATE read_loop;
    END IF;

    SET v_new_coords = '';
    SET v_have_first = FALSE;
    SET v_area = 0;
    SET v_edge = 0;
    SET v_remaining = TRIM(v_coords);

    -- Parse each space-separated x,y pair
    coord_loop: LOOP
      IF v_remaining = '' OR v_remaining IS NULL THEN
        LEAVE coord_loop;
      END IF;

      SET v_space_pos = LOCATE(' ', v_remaining);
      IF v_space_pos > 0 THEN
        SET v_pair = LEFT(v_remaining, v_space_pos - 1);
        SET v_remaining = TRIM(SUBSTRING(v_remaining, v_space_pos + 1));
      ELSE
        SET v_pair = v_remaining;
        SET v_remaining = '';
      END IF;

      -- Skip empty pairs (from double spaces, trailing commas etc)
      IF v_pair = '' OR v_pair = ',' THEN
        ITERATE coord_loop;
      END IF;

      -- Split on comma
      SET v_x_str = SUBSTRING_INDEX(v_pair, ',', 1);
      SET v_y_str = SUBSTRING_INDEX(v_pair, ',', -1);

      -- Convert to percentage with 2 decimal places
      -- Use CAST to DECIMAL which always uses '.' as decimal separator (locale-independent)
      SET v_x_pct = CAST(ROUND(CAST(v_x_str AS DECIMAL(10,2)) / v_mon_width * 100, 2) AS DECIMAL(10,2));
      SET v_y_pct = CAST(ROUND(CAST(v_y_str AS DECIMAL(10,2)) / v_mon_height * 100, 2) AS DECIMAL(10,2));

      IF v_new_coords != '' THEN
        SET v_new_coords = CONCAT(v_new_coords, ' ');
      END IF;
      SET v_new_coords = CONCAT(v_new_coords, v_x_pct, ',', v_y_pct);

      -- Add this edge to the area (shoelace formula) and to the outline
      SET v_x = CAST(v_x_str AS DECIMAL(10,2));
      SET v_y = CAST(v_y_str AS DECIMAL(10,2));
      IF v_is_percent THEN
        SET v_x = v_x * v_mon_width / 100;
        SET v_y = v_y * v_mon_height / 100;
      END IF;
      IF v_have_first THEN
        SET v_area = v_area + (v_prev_x * v_y - v_x * v_prev_y);
        SET v_edge = v_edge + GREATEST(ABS(v_x - v_prev_x), ABS(v_y - v_prev_y));
      ELSE
        SET v_first_x = v_x;
        SET v_first_y = v_y;
        SET v_have_first = TRUE;
      END IF;
      SET v_prev_x = v_x;
      SET v_prev_y = v_y;

    END LOOP coord_loop;

    IF v_new_coords != '' THEN
      -- Close the polygon. zmc takes the percentage of the pixels the zone
      -- covers, outline included, and the formula leaves out half the outline
      -- (a 100x100 zone runs from 0 to 99 and would come out as 99x99).
      SET v_area = v_area + (v_prev_x * v_first_y - v_first_x * v_prev_y);
      SET v_edge = v_edge + GREATEST(ABS(v_first_x - v_prev_x), ABS(v_first_y - v_prev_y));
      SET v_area = LEAST(ABS(v_area) / 2 + v_edge / 2 + 1, v_mon_width * v_mon_height);

      -- Rescale Area in the same statement so it can only ever be applied to a
      -- zone whose Coords were actually just converted.  A zone that was skipped
      -- above (already percent) keeps its Area untouched, which is what makes
      -- re-running this file safe.  The same goes for the limits.  0 and NULL
      -- mean no limit, so one that was set never rounds down to 0.
      UPDATE Zones
        SET Coords = IF(v_is_percent, Coords, v_new_coords),
            Area = IF(Area > 0 AND NOT v_is_percent, ROUND(Area * 10000.0 / (v_mon_width * v_mon_height)), Area),
            MinAlarmPixels = IF(MinAlarmPixels > 0, GREATEST(LEAST(ROUND(MinAlarmPixels * 100 / v_area, 2), 100), 0.01), MinAlarmPixels),
            MaxAlarmPixels = IF(MaxAlarmPixels > 0, GREATEST(LEAST(ROUND(MaxAlarmPixels * 100 / v_area, 2), 100), 0.01), MaxAlarmPixels),
            MinFilterPixels = IF(MinFilterPixels > 0, GREATEST(LEAST(ROUND(MinFilterPixels * 100 / v_area, 2), 100), 0.01), MinFilterPixels),
            MaxFilterPixels = IF(MaxFilterPixels > 0, GREATEST(LEAST(ROUND(MaxFilterPixels * 100 / v_area, 2), 100), 0.01), MaxFilterPixels),
            MinBlobPixels = IF(MinBlobPixels > 0, GREATEST(LEAST(ROUND(MinBlobPixels * 100 / v_area, 2), 100), 0.01), MinBlobPixels),
            MaxBlobPixels = IF(MaxBlobPixels > 0, GREATEST(LEAST(ROUND(MaxBlobPixels * 100 / v_area, 2), 100), 0.01), MaxBlobPixels)
        WHERE Id = v_zone_id;
    END IF;

  END LOOP read_loop;

  CLOSE cur;
END //

DELIMITER ;

CALL zm_update_zone_coords_to_percent(@zone_limits_are_pixels);
DROP PROCEDURE IF EXISTS `zm_update_zone_coords_to_percent`;

-- Update Units to Percent for all zones, and set as new default
UPDATE Zones SET Units = 'Percent' WHERE Units = 'Pixels';
ALTER TABLE Zones ALTER Units SET DEFAULT 'Percent';

--
-- Add Notifications table for FCM push token registration
--

SET @s = (SELECT IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE table_name = 'Notifications'
   AND table_schema = DATABASE()) > 0,
  "SELECT 'Notifications table already exists'",
  "CREATE TABLE `Notifications` (
    `Id`              int unsigned    NOT NULL AUTO_INCREMENT,
    `UserId`          int unsigned    DEFAULT NULL,
    `Token`           varchar(512)    NOT NULL,
    `Platform`        enum('android','ios','web') NOT NULL,
    `MonitorList`     text            DEFAULT NULL,
    `Interval`        int unsigned    NOT NULL DEFAULT 0,
    `PushState`       enum('enabled','disabled') NOT NULL DEFAULT 'enabled',
    `AppVersion`      varchar(32)     DEFAULT NULL,
    `BadgeCount`      int             NOT NULL DEFAULT 0,
    `LastNotifiedAt`  datetime        DEFAULT NULL,
    `CreatedOn`       datetime        DEFAULT NULL,
    `UpdatedOn`       timestamp       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`Id`),
    UNIQUE KEY `Notifications_Token_idx` (`Token`),
    KEY `Notifications_UserId_idx` (`UserId`),
    CONSTRAINT `Notifications_ibfk_1` FOREIGN KEY (`UserId`) REFERENCES `Users` (`Id`) ON DELETE CASCADE
  ) ENGINE=InnoDB"
));

PREPARE stmt FROM @s;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
