--
-- This updates a 1.39.58 database to 1.39.59
--

--
-- Databases created by 1.34 or earlier keep the column defaults of that release for four
-- Monitors columns that db/zm_create.sql.in has changed since: ImageBufferCount was 100,
-- WarmupCount 25, StreamReplayBuffer 1000 and LabelFormat a timestamp label. A monitor
-- added through the API without these fields takes the column default. Existing rows are
-- not touched.
--

SELECT 'Setting the defaults of ImageBufferCount, WarmupCount, StreamReplayBuffer and LabelFormat in Monitors';
ALTER TABLE `Monitors`
  ALTER `ImageBufferCount` SET DEFAULT 3,
  ALTER `WarmupCount` SET DEFAULT 0,
  ALTER `StreamReplayBuffer` SET DEFAULT 0,
  ALTER `LabelFormat` SET DEFAULT NULL;
