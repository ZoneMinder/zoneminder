--
-- This updates a 1.39.59 database to 1.39.60
--

--
-- Clear Controls flags that advertise commands the control module does not
-- implement, which gave buttons that did nothing.  Same flags as db/controls.sql.
--
UPDATE `Controls` SET `CanAutoZoom` = 0, `CanAutoWhite` = 0
  WHERE (`Name` = 'Pelco-D' AND `Protocol` = 'PelcoD')
     OR (`Name` = 'Pelco-P' AND `Protocol` = 'PelcoP');

UPDATE `Controls` SET `CanMoveRel` = 0
  WHERE (`Name` = 'ONVIF Camera' AND `Protocol` = 'ONVIF')
     OR (`Name` = 'ONVIF' AND `Protocol` = 'ONVIF')
     OR (`Name` = 'Maginon Supra IPC' AND `Protocol` = 'MaginonIPC');

UPDATE `Controls` SET `CanMoveRel` = 0, `CanAutoZoom` = 0, `CanAutoFocus` = 0, `CanAutoIris` = 0, `CanAutoWhite` = 0
  WHERE (`Name` = 'Wanscam HW0025' AND `Protocol` = 'WanscamHW0025')
     OR (`Name` = 'IPCC 7210W' AND `Protocol` = 'IPCC7210W')
     OR (`Name` = 'Keekoon' AND `Protocol` = 'Keekoon');

UPDATE `Controls` SET `CanAutoFocus` = 0, `CanAutoIris` = 0
  WHERE (`Name` = 'Floureon 1080P' AND `Protocol` = 'Floureon');

UPDATE `Controls` SET `HasPresets` = 0
  WHERE (`Name` = 'IOS Camera' AND `Protocol` = 'IPCAMIOS');

UPDATE `Controls` SET `CanAutoWhite` = 0
  WHERE (`Name` = 'Netcat ONVIF' AND `Protocol` = 'ONVIF');
