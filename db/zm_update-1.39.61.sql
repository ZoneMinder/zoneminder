--
-- This updates a 1.39.60 database to 1.39.61
--

--
-- The ONVIF control module now does relative moves (moveRel<Dir>), so the two
-- generic ONVIF rows advertise them again, as db/controls.sql does.  Track
-- Motion needs them on a control without Can Move Map.
--
UPDATE `Controls` SET `CanMoveRel` = 1
  WHERE (`Name` = 'ONVIF Camera' AND `Protocol` = 'ONVIF')
     OR (`Name` = 'ONVIF' AND `Protocol` = 'ONVIF');

--
-- ZoneMinder::Control::TapoC520WS_ONVIF is retired in favour of the ONVIF
-- module.  No shipped row used it; rows added by hand move to ONVIF.
--
UPDATE `Controls` SET `Protocol` = 'ONVIF' WHERE `Protocol` = 'TapoC520WS_ONVIF';
