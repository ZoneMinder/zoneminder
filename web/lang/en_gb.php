<?php
//
// ZoneMinder web UK English language file, $Date$, $Revision$
// Copyright (C) 2001-2008 Philip Coombes
//
// This program is free software; you can redistribute it and/or
// modify it under the terms of the GNU General Public License
// as published by the Free Software Foundation; either version 2
// of the License, or (at your option) any later version.
//
// This program is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with this program; if not, write to the Free Software
// Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA.
//

// ZoneMinder <your language> Translation by <your name>

// Notes for Translators
// 0. Get some credit, put your name in the line above (optional)
// 1. When composing the language tokens in your language you should try and keep to roughly the
//   same length text if possible. Abbreviate where necessary as spacing is quite close in a number of places.
// 2. There are four types of string replacement
//   a) Simple replacements are words or short phrases that are static and used directly. This type of
//     replacement can be used 'as is'.
//   b) Complex replacements involve some dynamic element being included and so may require substitution
//     or changing into a different order. The token listed in this file will be passed through sprintf as
//     a formatting string. If the dynamic element is a number you will usually need to use a variable
//     replacement also as described below.
//   c) Variable replacements are used in conjunction with complex replacements and involve the generation
//     of a singular or plural noun depending on the number passed into the zmVlang function. See the
//     the zmVlang section below for a further description of this.
//   d) Optional strings which can be used to replace the prompts and/or help text for the Options section
//     of the web interface. These are not listed below as they are quite large and held in the database
//     so that they can also be used by the zmconfig.pl script. However you can build up your own list
//     quite easily from the Config table in the database if necessary.
// 3. The tokens listed below are not used to build up phrases or sentences from single words. Therefore
//   you can safely assume that a single word token will only be used in that context.
// 4. In new language files, or if you are changing only a few words or phrases it makes sense from a
//   maintenance point of view to include the original language file and override the old definitions rather
//   than copy all the language tokens across. To do this change the line below to whatever your base language
//   is and uncomment it.
// require_once( 'zm_lang_en_gb.php' );

// You may need to change the character set here, if your web server does not already
// do this by default, uncomment this if required.
//
// Example
// header( "Content-Type: text/html; charset=iso-8859-1" );

// Simple String Replacements
$SLANG = array(
    'PrivateValueHidden'    => 'This value is private and is shown only to users who can edit System settings.',
    'OptionSetInConfigFile' => 'Set by the system owner in %s.',
    'OptionSetInConfigFileHidden' => 'Set by the system owner in %s. The value is not shown.',
    'Go2RTCPathNotice'      => 'Browsers are not sent the password in this URL, and it is not on the address you opened ZoneMinder on. If browsers reach go2rtc directly there and it asks for the password, its live view will not play.',
    'Go2RTCPathNoticeLink'  => 'Setting up go2rtc behind the web server',
    'SystemLog'             => 'System Log',
    'DateTime'              => 'Date/Time',
    'DiskSpace'             => 'Disk Space',
    'FilterDebug'           => 'Filter Debug',
    'FilterEmailServer'     => 'Email Server',
    'FirstEvent'            => 'First Event',
    'HostName'              => 'Host Name',
    'LastEvent'             => 'Last Event',
    'ManageTags'            => 'Manage Tags',
    'MaxGap'                => 'Max Gap',
    'MinGap'                => 'Min Gap',
    'MissingFiles'          => 'Missing Files',
    'DecoderHWAccelDevice'  => 'Decoder HW Accel Device',
    'DecoderHWAccelName'    => 'Decoder HW Accel Name',
    'EncoderHWAccelDevice'  => 'Encoder HW Accel Device',
    'EncoderHWAccelName'    => 'Encoder HW Accel Name',
    'NewStorage'            => 'New Storage',
    'OutputCodec'           => 'Output Codec',
    'OutputContainer'       => 'Output Container',
    'Pid'                   => 'PID',
    '24BitColour'           => '24 bit colour',
    '32BitColour'           => '32 bit colour',
    '8BitGrey'              => '8 bit greyscale',
    'AddAlias'              => 'Add alias, then Enter',
    'AddNewClass'           => 'Add New Class',
    'AddNewControl'         => 'Add New Control',
    'AddNewDataset'         => 'Add New Dataset',
    'AddNewModel'           => 'Add New Model',
    'AddNewMonitor'         => 'Add',
    'AddMonitorDisabled'    => 'Your user is not allowed to add a new monitor',
    'AddReportDisabled'     => 'Your user is not allowed to add a new report',
    'EditReportDisabled'    => 'Your user is not allowed to edit this report',
    'AddNewServer'          => 'Add New Server',
    'AddNewStorage'         => 'Add New Storage',
    'AddNewRole'            => 'Add New Role',
    'AddNewUser'            => 'Add New User',
    'AddNewZone'            => 'Add New Zone',
    'AddLabel'              => 'Add Label',
    'AJAXRequestError'      => 'AJAX request error',
    'AlarmBrFrames'         => 'Alarm<br/>Frames',
    'AlarmFrame'            => 'Alarm Frame',
    'AlarmFrameCount'       => 'Alarm Frame Count',
    'AlarmLimits'           => 'Alarm Limits',
    'AlarmMaximumFPS'       => 'Alarm Maximum FPS',
    'AlarmPx'               => 'Alarm Px',
    'AlarmRefImageBlendPct' => 'Alarm Reference Image Blend %ge',
    'AlarmRGBUnset'         => 'You must set an alarm RGB colour',
    'Aliases'               => 'Aliases',
    'All'                   => 'All',
    'AllTokensRevoked'      => 'All Tokens Revoked',
    'AnalysisFPS'           => 'Analysis FPS',
    'AnalysisSource'        => 'Analysis Source',
    'AnalysisUpdateDelay'   => 'Analysis Update Delay',
    'AcceptDetection'       => 'Accept',
    'APIEnabled'            => 'API Enabled',
    'ApplyEncoderTemplate'  => 'Apply template',
    'ApplyingStateChange'   => 'Applying State Change',
    'ArchArchived'          => 'Archived Only',
    'Assigned Users'        => 'Assigned Users',
    'ArchUnarchived'        => 'Unarchived Only',
    'AreaUnits'             => 'Area (px/%)',
    'AttrAlarmFrames'       => 'Alarm Frames',
    'AttrAlarmedZone'       => 'Alarmed Zone',
    'AttrArchiveStatus'     => 'Archive Status',
    'AttrAvgScore'          => 'Avg. Score',
    'AttrCause'             => 'Cause',
    'AttrDate'              => 'Date',
    'AttrDateTime'          => 'Date/Time',
    'AttrStartDate'         => 'Start Date',
    'AttrEndDate'           => 'End Date',
    'AttrStartDateTime'     => 'Start Date/Time',
    'AttrEndDateTime'       => 'End Date/Time',
    'AttrEventDiskSpace'    => 'Event Disk Space',
    'AttrDiskSpace'         => 'File System Disk Space',
    'AttrDiskBlocks'        => 'Disk Blocks',
    'AttrDiskPercent'       => 'Disk Percent',
    'AttrDuration'          => 'Duration',
    'AttrEmailed'           => 'Emailed',
    'AttrExecuted'          => 'Executed',
    'AttrFrames'            => 'Frames',
    'AttrId'                => 'Id',
    'AttrMaxScore'          => 'Max. Score',
    'AttrMessaged'          => 'Messaged',
    'AttrMonitorId'         => 'Monitor Id',
    'AttrMonitorName'       => 'Monitor Name',
    'AttrSecondaryStorageArea' => 'Secondary Storage Area',
    'AttrStorageArea'       => 'Storage Area',
    'AttrFilterServer'      => 'Server Filter is Running On',
    'AttrUploaded'          => 'Uploaded',
    'AttrVideoed'           => 'Videoed',
    'AttrMonitorServer'     => 'Server Monitor is Running On',
    'AttrStorageServer'     => 'Server Hosting Storage',
    'AttrStateId'           => 'Run State',
    'AttrName'              => 'Name',
    'AttrNotes'             => 'Notes',
    'AttrSystemLoad'        => 'System Load',
    'AttrStartTime'         => 'Start Time',
    'AttrEndTime'           => 'End Time',
    'AttrTotalScore'        => 'Total Score',
    'AttrStartWeekday'      => 'Start Weekday',
    'AttrEndWeekday'        => 'End Weekday',
    'AudioMotionVersionOK'  => 'Correct version installed "{AudioMotionVersionInstalled}"',
    'AudioMotionVersionNotInstalled' => 'Requires audio motion analyzer version "{AudioMotionVersionRequired}" to be installed~~Download link: https://cdn.jsdelivr.net/npm/audiomotion-analyzer@{AudioMotionVersionRequired}/src/audioMotion-analyzer.js or https://github.com/hvianna/audioMotion-analyzer/releases/tag/{AudioMotionVersionRequired}',
    'AudioMotionVersionWrongVersion' => 'The required analyzer version is "{AudioMotionVersionRequired}", but you have "{AudioMotionVersionInstalled}" installed~~Download link: https://cdn.jsdelivr.net/npm/audiomotion-analyzer@{AudioMotionVersionRequired}/src/audioMotion-analyzer.js or https://github.com/hvianna/audioMotion-analyzer/releases/tag/{AudioMotionVersionRequired}',
    'Auth'                  => 'Authentication',
    'AutoResolution'        => 'Auto',
    'AutoStopTimeout'       => 'Auto Stop Timeout',
    'AvgBrScore'            => 'Avg.<br/>Score',
    'BackgroundFilter'      => 'Run filter in background',
    'BadAlarmFrameCount'    => 'Alarm frame count must be an integer of one or more',
    'BadAlarmMaxFPS'        => 'Alarm Maximum FPS must be a positive integer or floating point value',
    'BadAnalysisFPS'        => 'Analysis FPS must be a positive integer or floating point value',
    'BadAnalysisUpdateDelay'=> 'Analysis update delay must be set to an integer of zero or more',
    'BadChannel'            => 'Channel must be set to an integer of zero or more',
    'BadDevice'             => 'Device must be set to a valid value',
    'BadEncoderParameters'  => 'Encoder does not work well without at least a value for crf. Please see the help.',
    'BadFfmpegOptions'      => 'Source -> Options must be key=value pairs separated by commas or new lines, such as tls_verify=0. Write ffmpeg command line flags like -tls_verify 0 without the dash and with =. Could not use:',
    'BadFfmpegPathProtocol' => 'Source -> Path must start with a protocol such as rtsp://, or be an absolute file path.',
    'BadFormat'             => 'Format must be set to a valid value',
    'BadFPSReportInterval'  => 'FPS report interval buffer count must be an integer of 0 or more',
    'BadMotionFrameSkip'    => 'Motion Frame skip count must be an integer of zero or more',
    'BadHeight'             => 'Height must be set to a valid value',
    'BadHost'               => 'Host must be set to a valid ip address or hostname, do not include http://',
    'BadImageBufferCount'   => 'Image buffer size must be an integer of 2 or more',
    'BadLabelX'             => 'Label X co-ordinate must be set to an integer of zero or more',
    'BadLabelY'             => 'Label Y co-ordinate must be set to an integer of zero or more',
    'BadMaxFPS'             => 'Maximum FPS must be a positive integer or floating point value',
    'BadNameChars'          => 'Names may only contain letters, numbers, parentheses, slashes, and the space, period, minus, colon, and underscore characters.',
    'BadNameCharsList'      => 'The monitor name contains invalid characters, such as:',
    'BadPalette'            => 'Palette must be set to a valid value',
    'BadColours'            => 'Target colour must be set to a valid value',
    'BadPassthrough'        => 'Recording -> Passthrough only works with ffmpeg type monitors.',
    'BadPath'               => 'Source -> Path must be set to a valid value',
    'BadPathNotEncoded'     => 'Source -> Path must be set to a valid value. We have detected invalid characters !*\'()$ ,#[] that may need to be url percent encoded.',
    'BadPort'               => 'Source -> Port must be set to a valid number',
    'BadPostEventCount'     => 'Post event image count must be an integer of zero or more',
    'BadPreEventCount'      => 'Pre event image count must be at least zero, and less than image buffer size',
    'BadPreEventCountMaxImageBufferCount'      => 'Max Image Buffer Count should be greater than Pre event image count or else it cannot be satisfied',
    'BadRefBlendPerc'       => 'Reference blend percentage must be a positive integer',
    'BadNoSaveJPEGsOrVideoWriter' => 'SaveJPEGs and VideoWriter are both set to disabled.  Nothing will be recorded!',
    'BadSectionLength'      => 'Section length must be an integer of 10 or more',
    'BadSignalCheckColour'  => 'Signal check colour must be a valid RGB colour string',
    'BadStreamReplayBuffer' => 'Stream replay buffer must be an integer of zero or more',
    'BadSourceType'         => 'Source Type \"Web Site\" requires the Function to be set to \"Monitor\"',
    'BadWarmupCount'        => 'Warmup frames must be an integer of zero or more',
    'BadWebColour'          => 'Web colour must be a valid web colour string',
    'BadWebSitePath'        => 'Please enter a complete website url, including the http:// or https:// prefix.',
    'BadWidth'              => 'Width must be set to a valid value',
    'BandwidthHead'         => 'Bandwidth',	// This is the end of the bandwidth status on the top of the console, different in many language due to phrasing
    'BlobPx'                => 'Blob Px',
    'BlobSizes'             => 'Blob Sizes',
    'CanAutoFocus'          => 'Can Auto Focus',
    'CanAutoGain'           => 'Can Auto Gain',
    'CanAutoIris'           => 'Can Auto Iris',
    'CanAutoWhite'          => 'Can Auto White Bal.',
    'CanAutoZoom'           => 'Can Auto Zoom',
    'CancelForcedAlarm'     => 'Cancel Forced Alarm',
    'CanFocusAbs'           => 'Can Focus Absolute',
    'CanFocus'              => 'Can Focus',
    'CanFocusCon'           => 'Can Focus Continuous',
    'CanFocusRel'           => 'Can Focus Relative',
    'CanGainAbs'            => 'Can Gain Absolute',
    'CanGain'               => 'Can Gain ',
    'CanGainCon'            => 'Can Gain Continuous',
    'CanGainRel'            => 'Can Gain Relative',
    'CanIrisAbs'            => 'Can Iris Absolute',
    'CanIris'               => 'Can Iris',
    'CanIrisCon'            => 'Can Iris Continuous',
    'CanIrisRel'            => 'Can Iris Relative',
    'CanMoveAbs'            => 'Can Move Absolute',
    'CanMove'               => 'Can Move',
    'CanMoveCon'            => 'Can Move Continuous',
    'CanMoveDiag'           => 'Can Move Diagonally',
    'CanMoveMap'            => 'Can Move Mapped',
    'CanMoveRel'            => 'Can Move Relative',
    'CanPan'                => 'Can Pan' ,
    'CanReset'              => 'Can Reset',
    'CanReboot'             => 'Can Reboot',
    'CanSetPresets'         => 'Can Set Presets',
    'CanSleep'              => 'Can Sleep',
    'CanTilt'               => 'Can Tilt',
    'CanWake'               => 'Can Wake',
    'CanWhiteAbs'           => 'Can White Bal. Absolute',
    'CanWhiteBal'           => 'Can White Bal.',
    'CanWhite'              => 'Can White Balance',
    'CanWhiteCon'           => 'Can White Bal. Continuous',
    'CanLight'              => 'Can Light',
    'CanIndicatorLight'     => 'Can Indicator Light',
    'ConfirmUnarchiveTitle' => 'Confirm Unarchive',
    'CpuLoad'               => 'CPU Load',
    'Indicator'             => 'Indicator',
    'Actions'               => 'Actions',
    'ActionTrigger'         => 'When',
    'ActionTarget'          => 'Device',
    'ActionType'            => 'Does',
    'ActionAudioFile'       => 'Sound',
    'ActionTriggerEventStart' => 'Event starts',
    'ActionTriggerEventEnd'   => 'Event ends',
    'ActionTriggerAlarm'      => 'Alarm begins',
    'ActionTriggerAlarmEnd'     => 'Alarm ends',
    'ActionTriggerManual'     => 'Manually triggered',
    'ActionTriggerSchedule'     => 'At a time',
    'ActionSchedule'            => 'Schedule',
    'ActionScheduleAdvanced'    => 'This schedule was set outside the editor and is shown as it stands. Clear the row and add it again to use the pickers.',
    'CommandNotAllowed'         => 'That command is not permitted. ZM_ALLOWED_COMMANDS limits this to:',
    'ScheduledTasks'            => 'Scheduled Tasks',
    'ScheduledTasksHelp'        => 'Commands run on a schedule by cron, from the web user\'s own crontab. ZoneMinder rewrites only its own block there and leaves any other entries alone. These run as the web user, so adding one is the same level of trust as a filter that runs a command.',
    'CronCommand'               => 'Command',
    'CronCommandHelp'           => 'Run as the web user. A literal percent sign must be written \\%, because cron treats an unescaped one as the end of the command.',
    'CronWhen'                  => 'When',
    'CronAddTask'               => 'Add a scheduled task',
    'CronEditTask'              => 'Edit scheduled task',
    'CronAdvanced'              => 'Enter as cron',
    'CronAdvancedHelp'          => 'Set by the pickers, or type five cron fields directly for anything they cannot express.',
    'CronAnyServer'             => 'Every server',
    'CronScheduleAsCron'        => '(as the cron field below)',
    'CronNoTasks'               => 'No scheduled tasks yet.',
    'CronBadSchedule'           => 'That is not a schedule this can run. Five cron fields are expected, for example "0 3 * * *".',
    'CronBadCommand'            => 'That is not a command this can run. It must not be empty, must stay on one line, and any percent sign must be written \\%.',
    'CronWriteFailed'           => 'Saved, but the crontab could not be written, so this will not run. See the log for why.',
    'CronConfirmDelete'         => 'Delete the selected scheduled tasks?',
    'ScheduleEvery'             => 'Every',
    'ScheduleAt'                => 'at',
    'ScheduleEveryDay'          => 'day',
    'ScheduleEveryWeekday'      => 'weekday (Mon-Fri)',
    'ScheduleEveryWeekend'      => 'weekend day (Sat & Sun)',
    'ScheduleEveryMonday'       => 'Monday',
    'ScheduleEveryTuesday'      => 'Tuesday',
    'ScheduleEveryWednesday'    => 'Wednesday',
    'ScheduleEveryThursday'     => 'Thursday',
    'ScheduleEveryFriday'       => 'Friday',
    'ScheduleEverySaturday'     => 'Saturday',
    'ScheduleEverySunday'       => 'Sunday',
    'ActionLightOn'           => 'Turn light on',
    'ActionLightOff'          => 'Turn light off',
    'ActionIndicatorLightOn'  => 'Turn indicator on',
    'ActionIndicatorLightOff' => 'Turn indicator off',
    'ActionAudioPlay'         => 'Play sound',
    'ActionAudioStop'         => 'Stop sound',
    'ActionsHelp'             => 'Actions this monitor performs when it alarms. The device acted on need not be this monitor - a camera can sound a speaker elsewhere. Only devices whose control capabilities support an action are offered.',
    'ActionsRemoveHelp'       => 'To remove an action, set its device to None and save.',
    'ActionsNoCapableDevices' => 'No monitor has a control that supports a light or audio playback, so there is nothing to act on yet. Give a monitor a Control entry with Can Light or Can Play Audio first.',
    'DeviceClass'           => 'Device Class',
    'DeviceClassCamera'     => 'Camera',
    'DeviceClassSpeaker'    => 'Speaker',
    'CanAudioPlay'          => 'Can Play Audio',
    'CanAudioVolume'        => 'Can Set Audio Volume',
    'MinAudioFile'          => 'Min Audio File Id',
    'MaxAudioFile'          => 'Max Audio File Id',
    'AudioStop'             => 'Stop Audio',
    'AudioVolume'           => 'Volume',
    'CanWhiteRel'           => 'Can White Bal. Relative',
    'CanZoomAbs'            => 'Can Zoom Absolute',
    'CanZoom'               => 'Can Zoom',
    'CanZoomCon'            => 'Can Zoom Continuous',
    'CanZoomRel'            => 'Can Zoom Relative',
    'CaptureHeight'         => 'Capture Height',
    'CaptureMethod'         => 'Capture Method',
    'CaptureResolution'     => 'Capture Resolution',
    'CapturePalette'        => 'Capture Palette',
    'CaptureWidth'          => 'Capture Width',
    'CheckMethod'           => 'Alarm Check Method',
    'ChooseDetectedCamera'  => 'Choose Detected Camera',
    'ChooseDetectedProfile' => 'Choose Detected Profile',
    'ChooseFilter'          => 'Choose Filter',
    'ChooseLogFormat'       => 'Choose a log format',
    'ChooseLogSelection'    => 'Choose a log selection',
    'ChoosePreset'          => 'Choose Preset',
    'ClassIndexInUse'       => 'Index %1$s is already used by %2$s in this dataset',
    'ClassNameInUse'        => '%1$s is already in that dataset',
    'ClassLabel'            => 'Label',
    'ClearLogs'             => 'Clear Logs',
    'CloneMonitor'          => 'Clone',
    'CloneZones'            => 'Also clone the zones',
    'CloudAccount'          => 'Account',
    'CloudConnected'        => 'Connected to ZoneMinder+',
    'CloudConnectedNoSubscription' => 'Connected, but this account has no ZoneMinder+ subscription in effect',
    'CloudConnection'       => 'Connection',
    'CloudExpires'          => 'Expires',
    'CloudFeatures'         => 'Includes',
    'CloudInvalidUrl'       => 'CLOUD_URL must be an http or https address',
    'CloudJobCancel'        => 'Cancel',
    'CloudJobCancelled'     => 'Cancelled',
    'CloudJobFailed'        => 'Failed',
    'CloudJobQueued'        => 'Queued',
    'CloudJobRunning'       => 'Training',
    'CloudJobRunningEpoch'  => 'Training, epoch %d of %d',
    'CloudJobStopping'      => 'Stopping',
    'CloudJobSucceeded'     => 'Done',
    'CloudKeyRefused'       => 'ZoneMinder+ did not accept the API key',
    'CloudMalformedKey'     => 'CLOUD_API_KEY is not a ZoneMinder+ API key. Keys start with zmp_ and are 36 characters long',
    'CloudModelChanged'     => 'The downloaded model is not the one ZoneMinder+ listed, so it was not installed',
    'CloudModelDirNotWritable' => 'The web server cannot write to %s. Make it writable, or change CLOUD_MODEL_DIR in Options > ZoneMinder+',
    'CloudModelDownloadFailed' => 'The model could not be downloaded',
    'CloudModelInstall'     => 'Install',
    'CloudModelInstalled'   => 'Installed',
    'CloudModelInstalledIn' => 'Installed in %s',
    'CloudModelNotReady'    => 'That training job has no model to install',
    'CloudModels'           => 'ZoneMinder+ models',
    'CloudModelsFailed'     => 'ZoneMinder+ could not be asked about models',
    'CloudModelsHint'       => 'Train detection models on the datasets you uploaded, and install them here',
    'CloudModelsNoDatasets' => 'Upload the annotations to ZoneMinder+ first. Once a dataset has finished uploading you can train on it',
    'CloudModelsNoJobs'     => 'No models have been trained yet',
    'CloudModelsRefresh'    => 'Refresh',
    'CloudNeverExpires'     => 'Does not expire',
    'CloudNotConfigured'    => 'No API key is set. Create one on your account page at cloud.zoneminder.com and paste it into CLOUD_API_KEY',
    'CloudPlan'             => 'Plan',
    'CloudTestFailed'       => 'The connection test could not be run',
    'CloudTestHint'         => 'Tests the saved settings, so save any changes first.',
    'CloudTesting'          => 'Testing…',
    'CloudTrain'            => 'Train',
    'CloudTrainBadRequest'  => 'Choose a dataset, a model to start from and 1 to 300 epochs',
    'CloudTrainBaseModel'   => 'Start from',
    'CloudTrainDataset'     => 'Dataset',
    'CloudTrainEpochs'      => 'Epochs',
    'CloudTrainQueued'      => 'Training job %d queued. It starts when a GPU is free.',
    'CloudUnexpectedResponse' => 'ZoneMinder+ gave an unexpected answer (HTTP %d)',
    'CloudUnreachable'      => 'Could not reach ZoneMinder+',
    'CloudUploadAllMonitors' => 'Uploading the training data needs access to every monitor, as it holds frames from all of them',
    'CloudUploadBadRequest' => 'That is not an image of this upload',
    'CloudUploadDataChanged' => 'The training data changed while the upload was being prepared. Start the upload again',
    'CloudUploadDone'       => 'Uploaded %d images to ZoneMinder+, %d of them new.',
    'CloudUploadFailed'     => 'The upload to ZoneMinder+ failed',
    'CloudUploadHint'       => 'Send the saved annotations to ZoneMinder+ for training custom models',
    'CloudUploadImageChanged' => 'The training image %s changed or was removed during the upload. Start the upload again',
    'CloudUploadIncomplete' => 'Sent %d images to ZoneMinder+, %d of them new, but the cloud does not have them all yet. Start the upload again to finish it.',
    'CloudUploadName'       => 'Dataset name (optional)',
    'CloudUploadNoData'     => 'There are no saved annotations to upload',
    'CloudUploadPreparing'  => 'Preparing the upload…',
    'CloudUploadProgress'   => 'Uploading image %d of %d…',
    'CloudUploadShare'      => 'Let ZoneMinder use these images to improve the shared models',
    'CloudUploadSkipped'    => '%d images could not be sent: their class names, boxes or files are not usable.',
    'CloudUploadStart'      => 'Upload',
    'CloudUploadTitle'      => 'Upload to ZoneMinder+',
    'CloudUploadTooMany'    => 'ZoneMinder+ takes at most %d images in one upload',
    'ConcurrentFilter'      => 'Run filter concurrently',
    'ConfigOptions'         => 'ConfigOptions',
    'ConfigType'            => 'Config Type',
    'ConfiguredFor'         => 'Configured for',
    'ConfigURL'             => 'Config Base URL',
    'ConfirmAction'         => 'Action Confirmation',
    'ClearAllLogs'          => 'Clear ALL Logs',
    'ClearFilteredLogs'     => 'Clear Filtered Logs',
    'ConfirmClearAllLogs'   => 'No rows are selected, so this will delete all log entries. Are you sure?',
    'ConfirmClearFilteredLogs' => 'No rows are selected, so this will delete every log entry matching the current filter. Are you sure?',
    'ConfirmClearLogs'      => 'Are you sure you wish to delete the selected log entries?',
    'ConfirmClearLogsTitle' => 'Clear Logs Confirmation',
    'ConfirmDeleteControl'  => 'Warning, deleting a control will reset all monitors that use it to be uncontrollable.<br><br>Are you sure you wish to delete?',
    'ConfirmDeleteFiles'    => 'Are you sure you wish to delete the selected files?',
    'ConfirmDeleteGroups'   => 'Are you sure you wish to delete the selected groups?',
    'ConfirmDeleteTag'      => 'Are you sure you wish to delete this unused tag?',
    'ConfirmDeleteDevices'  => 'Are you sure you wish to delete the selected devices?',
    'ConfirmDeleteEvents'   => 'Are you sure you wish to delete the selected events?',
    'MonitorFilters'        => 'Monitor Filters',
    'ConfirmDeleteTrainingData' => 'This will permanently delete ALL training data (images, labels, and class definitions). Type agree to confirm:',
    'ConfirmDeleteLayout'   => 'Are you sure you wish to delete current layout?',
    'ConfirmDeleteTitle'    => 'Delete Confirmation',
    'ConfirmDeleteUserTitle'=> 'Confirm User Deletion',
    'ConfirmDeleteUser'     => 'Are you sure you wish to delete the selected users?',
    'ConfirmDeleteServerTitle'=> 'Confirm Server Deletion',
    'ConfirmDeleteServer'   => 'Are you sure you wish to delete the selected servers?',
    'ConfirmDeleteReport'   => 'Are you sure you wish to delete the selected reports?',
    'ConfirmDeleteStorage'  => 'Are you sure you wish to delete the selected storages?',
    'ConfirmDeleteStorageTitle'=> 'Confirm Storage Deletion',
    'ConfirmDeleteRole'     => 'Are you sure you wish to delete the selected roles?',
    'ConfirmDeleteRoleTitle'=> 'Confirm Role Deletion',
    'ConfirmDeleteSnapshots'=> 'Are you sure you wish to delete the selected snapshots?',
    'ConfirmPassword'       => 'Confirm Password',
    'ConfirmUnarchiveEvents'=> 'Are you sure you wish to unarchive the selected events?',
    'ConjAnd'               => 'and',
    'ConjOr'                => 'or',
    'ContactAdmin'          => 'Please contact your administrator for details.',
    'ControlAddress'        => 'Control Address',
    'ControlCap'            => 'Control Capability',
    'ControlCaps'           => 'Control Capabilities',
    'ControlDevice'         => 'Control Device',
    'Controllable'          => 'Controllable',
    'ControlType'           => 'Control Type',
    'CycleWatch'            => 'Cycle Watch',
    'DatasetNameInUse'      => 'A dataset named %1$s already exists',
    'DefaultRate'           => 'Default Rate',
    'DefaultScale'          => 'Default Scale',
    'DefaultCodec'          => 'Default Method For Event View',
    'DefaultView'           => 'Default View',
    'DefaultPasswordChange' => 'This account uses the password admin, which everyone knows. Enter it again and choose a new password to log in.',
    'RamAfterDetection'     => 'Known once the resolution is detected',
    'RecordingSource'       => 'Recording Source',
    'DeleteAndNext'         => 'Delete &amp; Next',
    'DeleteAndPrev'         => 'Delete &amp; Prev',
    'DeleteSavedFilter'     => 'Delete saved filter',
    'DeletingRowsFromTable' => 'Deleting rows from the table',
    'DetectedCameras'       => 'Detected Cameras',
    'DetectedProfiles'      => 'Detected Profiles',
    'DeviceChannel'         => 'Device Channel',
    'DeviceFormat'          => 'Device Format',
    'DeviceNumber'          => 'Device Number',
    'DevicePath'            => 'Device Path',
    'DisableAlarms'         => 'Disable Alarms',
    'Dnsmasq'               => 'DHCP',
    'DonateAlready'         => 'No, I\'ve already donated',
    'DonateEnticement'      => 'You\'ve been running ZoneMinder for a while now and hopefully are finding it a useful addition to your home or workplace security. Although ZoneMinder is, and will remain, free and open source, it costs money to develop and support. If you would like to help support future development and new features then please consider donating. Donating is, of course, optional but very much appreciated and you can donate as much or as little as you like.<br/><br/>If you would like to donate please select the option below or go to <a href="https://zoneminder.com/donate/" target="_blank">https://zoneminder.com/donate/</a> in your browser.<br/><br/>Thank you for using ZoneMinder and don\'t forget to visit the forums on <a href="https://forums.zoneminder.com">ZoneMinder.com</a> for support or suggestions about how to make your ZoneMinder experience even better.',
    'Donate'                => 'Please Donate',
    'DonateRemindDay'       => 'Not yet, remind again in 1 day',
    'DonateRemindHour'      => 'Not yet, remind again in 1 hour',
    'DonateRemindMonth'     => 'Not yet, remind again in 1 month',
    'DonateRemindNever'     => 'No, I don\'t want to donate, never remind',
    'DonateRemindWeek'      => 'Not yet, remind again in 1 week',
    'DonateYes'             => 'Yes, I\'d like to donate now',
    'DoNativeMotionDetection'=> 'Do Native Motion Detection',
    'DontSave'              => 'Do not save',
    'DuplicateMonitorName'  => 'Duplicate Monitor Name',
    'DrawBox'               => 'Draw a bounding box around the object',
    'DuplicateRTSPStreamName' =>  'Duplicate RTSP Stream Name',
    'EditControl'           => 'Edit Control',
    'EditLayout'            => 'Edit Layout',
    'EnableAlarms'          => 'Enable Alarms',
    'EncoderTemplate'       => 'Encoder Template',
    'EncoderTemplates'      => 'Encoder Templates',
    'EncoderTemplatesDescription' => 'Curated parameter sets for ffmpeg encoders. Apply one to a monitor\'s Encoder Parameters from the monitor edit page.',
    'EditEncoderTemplate'   => 'Edit Encoder Template',
    'NewEncoderTemplate'    => 'New Encoder Template',
    'AddNewEncoderTemplate' => 'Add New Template',
    'AllEncoders'           => 'All Encoders',
    'FilterByEncoder'       => 'Filter by Encoder',
    'EnterNewFilterName'    => 'Enter new filter name',
    'Enter password for QR code' => 'Enter password for QR code',
    'ErrorBrackets'         => 'Error, please check you have an equal number of opening and closing brackets',
    'ErrorDeletingRowFromLogTable' => 'Error deleting row from log table',
    'ErrorUpdatingEventTable' => 'Error updating event table',
    'ErrorUpdatingLogTable' => 'Error updating log table',
    'ErrorValidValue'       => 'Error, please check that all terms have a valid value',
    'ErrorVerifyingMonitorName'=> 'Unable to verify the monitor name because the name is missing',
    'Etc'                   => 'etc',
    'EventFilter'           => 'Event Filter',
    'EventId'               => 'Event Id',
    'EventName'             => 'Event Name',
    'EventPrefix'           => 'Event Prefix',
    'ExportCompress'        => 'Use Compression',
    'ExportDetails'         => 'Export Event Details',
    'ExportMatches'         => 'Export Matches',
    'Exif'                  => 'Embed EXIF data into image',
    'DownloadVideo'         => 'Download Video',
    'GenerateDownload'      => 'Generate Download',
    'EventsLoading'         => 'Events are loading',
    'ExistsInFileSystem'    => 'Exists In File System',
    'ExportFailed'          => 'Export Failed',
    'ExportFormat'          => 'Export File Format',
    'ExportFormatTar'       => 'Tar',
    'ExportFormatZip'       => 'Zip',
    'ExportFrames'          => 'Export Frame Details',
    'ExportImageFiles'      => 'Export Image Files',
    'ExportLog'             => 'Export Log',
    'Exporting'             => 'Exporting',
    'ExportMiscFiles'       => 'Export Other Files (if present)',
    'ExportOptions'         => 'Export Options',
    'ExportSucceeded'       => 'Export Succeeded',
    'ExportVideoFiles'      => 'Export Video Files (if present)',
    'FastForward'           => 'Fast Forward',
    'FilterArchiveEvents'   => 'Archive all matches',
    'FilterUnarchiveEvents' => 'Unarchive all matches',
    'FilterUpdateDiskSpace' => 'Update used disk space',
    'FilterDeleteEvents'    => 'Delete all matches',
    'FilterExecuted'        => 'Filter executed. The number of events it matched is in the log.',
    'FilterExecuteFailed'   => 'Filter failed to execute. See the log for the reason.',
    'FilterCopyEvents'      => 'Copy all matches',
    'FilterLockRows'        => 'Lock Rows',
    'FilterMoveEvents'      => 'Move all matches',
    'FilterTagEvents'       => 'Tag all matches',
    'FilterEmailEvents'     => 'Email details of all matches',
    'FilterEmailTo'    			=> 'Email To',
    'FilterEmailSubject'	  => 'Email Subject',
    'FilterEmailBody'   	  => 'Email Body',
    'FilterExecuteEvents'   => 'Execute command on all matches',
    'FilterLog'             => 'Filter log',
    'FilterMessageEvents'   => 'Message details of all matches',
    'FilterPx'              => 'Filter Px',
    'FilterUnset'           => 'You must specify a filter width and height',
    'FilterUploadEvents'    => 'Upload all matches',
    'FilterUser'            => 'User to run filter as',
    'FilterVideoEvents'     => 'Create video for all matches',
    'FirstRunAuthFixed'     => 'A setting in zm.conf or conf.d requires a login, so it can\'t be turned off here.',
    'FirstRunAuthOff'       => 'Don\'t require a login',
    'FirstRunAuthOffText'   => 'Anyone who can reach this server, including any web page opened in a browser on the same network, can view and control every camera and change every setting. You can turn logins on later in Options, System (OPT_USE_AUTH).',
    'FirstRunAuthOn'        => 'Require a login (recommended)',
    'FirstRunAuthOnText'    => 'Choose a password for the admin account. You can add users with their own permissions later in Options, Users.',
    'FirstRunContinue'      => 'Continue without a login',
    'FirstRunIntro'         => 'Choose whether ZoneMinder asks for a login. Until you do, the web interface, the API and camera streams can\'t be used.',
    'FirstRunSetPassword'   => 'Set password and continue',
    'FirstRunTitle'         => 'Set up ZoneMinder',
    'FlippedHori'           => 'Flipped Horizontally',
    'FlippedVert'           => 'Flipped Vertically',
    'ForceAlarm'            => 'Force Alarm',
    'FPS'                   => 'fps',
    'FPSReportInterval'     => 'FPS Report Interval',
    'FrameId'               => 'Frame Id',
    'Free'                  => 'Free',
    'FrameRate'             => 'Frame Rate',
    'MotionFrameSkip'       => 'Motion Frame Skip',
    'GenerateVideo'         => 'Generate Video',
    'GeneratingVideo'       => 'Generating Video',
    'Generate QR Code'      => 'Generate QR Code',
    'GetCurrentLocation'    => 'Get Current Location',
    'Go2RTCDisableBackchannel' => 'Disable Go2RTC audio backchannel',
    'GoToFrame'             => 'Go to Frame',
    'GoToZoneMinder'        => 'Go to ZoneMinder.com',
    'HasFocusSpeed'         => 'Has Focus Speed',
    'HasGainSpeed'          => 'Has Gain Speed',
    'HasHomePreset'         => 'Has Home Preset',
    'HasIrisSpeed'          => 'Has Iris Speed',
    'HasPanSpeed'           => 'Has Pan Speed',
    'HasPresets'            => 'Has Presets',
    'HasTiltSpeed'          => 'Has Tilt Speed',
    'HasTurboPan'           => 'Has Turbo Pan',
    'HasTurboTilt'          => 'Has Turbo Tilt',
    'HasWhiteSpeed'         => 'Has White Bal. Speed',
    'HasZoomSpeed'          => 'Has Zoom Speed',
    'Highband'              => 'High&nbsp;B/W',
    'ImageBufferSize'       => 'Image Buffer Size (frames)',
    'ImagesPerClass'        => 'Images per class',
    'InsufficientPermissionsUser'=> 'Insufficient permissions for user',
    'MaxImageBufferCount'   => 'Maximum Image Buffer Size (frames)',
    'IntelGpu'              => 'Intel GPU',
    'InvalidateTokens'      => 'Invalidate all generated tokens',
    'IPAddress'             => 'IP Address',
    'KeyString'             => 'Key String',
    'LimitResultsPost'      => 'results only', // This is used at the end of the phrase 'Limit to first N results only'
    'LimitResultsPre'       => 'Limit to first', // This is used at the beginning of the phrase 'Limit to first N results only'
    'LinkedMonitors'        => 'Linked Monitors',
    'ListMatches'           => 'List Matches',
    'LoggedInAs'            => 'Logged in as',
    'LoggingIn'             => 'Logging In',
    'Lowband'               => 'Low&nbsp;B/W',
    'Mail'                  => 'Email',
    'MapUnavailable'        => 'Map unavailable: the Leaflet library is not installed (js/leaflet in the web root).',
    'MaxBandwidth'          => 'Max Bandwidth',
    'MaxBrScore'            => 'Max.<br/>Score',
    'MaxFocusRange'         => 'Max Focus Range',
    'MaxFocusSpeed'         => 'Max Focus Speed',
    'MaxFocusStep'          => 'Max Focus Step',
    'MaxGainRange'          => 'Max Gain Range',
    'MaxGainSpeed'          => 'Max Gain Speed',
    'MaxGainStep'           => 'Max Gain Step',
    'MaximumFPS'            => 'Maximum FPS',
    'MaxIrisRange'          => 'Max Iris Range',
    'MaxIrisSpeed'          => 'Max Iris Speed',
    'MaxIrisStep'           => 'Max Iris Step',
    'MaxPanRange'           => 'Max Pan Range',
    'MaxPanSpeed'           => 'Max Pan Speed',
    'MaxPanStep'            => 'Max Pan Step',
    'MaxTiltRange'          => 'Max Tilt Range',
    'MaxTiltSpeed'          => 'Max Tilt Speed',
    'MaxTiltStep'           => 'Max Tilt Step',
    'MaxWhiteRange'         => 'Max White Bal. Range',
    'MaxWhiteSpeed'         => 'Max White Bal. Speed',
    'MaxWhiteStep'          => 'Max White Bal. Step',
    'MaxZoomRange'          => 'Max Zoom Range',
    'MaxZoomSpeed'          => 'Max Zoom Speed',
    'MaxZoomStep'           => 'Max Zoom Step',
    'Medband'               => 'Medium&nbsp;B/W',
    'MessageSavingDataWhenLeavingPage' => 'You are leaving the page.<br>Want to save data?',
    'MetaConfig'            => 'Meta Config',
    'MinAlarmAreaLtMax'     => 'Minimum alarm area should be less than maximum',
    'MinAlarmAreaUnset'     => 'You must specify the minimum alarm pixel count',
    'MinBlobAreaLtMax'      => 'Minimum blob area should be less than maximum',
    'MinBlobAreaUnset'      => 'You must specify the minimum blob pixel count',
    'MinBlobLtMinFilter'    => 'Minimum blob area should be less than or equal to minimum filter area',
    'MinBlobsLtMax'         => 'Minimum blobs should be less than maximum',
    'MinBlobsUnset'         => 'You must specify the minimum blob count',
    'MinFilterAreaLtMax'    => 'Minimum filter area should be less than maximum',
    'MinFilterAreaUnset'    => 'You must specify the minimum filter pixel count',
    'MinFilterLtMinAlarm'   => 'Minimum filter area should be less than or equal to minimum alarm area',
    'MinFocusRange'         => 'Min Focus Range',
    'MinFocusSpeed'         => 'Min Focus Speed',
    'MinFocusStep'          => 'Min Focus Step',
    'MinGainRange'          => 'Min Gain Range',
    'MinGainSpeed'          => 'Min Gain Speed',
    'MinGainStep'           => 'Min Gain Step',
    'MinIrisRange'          => 'Min Iris Range',
    'MinIrisSpeed'          => 'Min Iris Speed',
    'MinIrisStep'           => 'Min Iris Step',
    'MinPanRange'           => 'Min Pan Range',
    'MinPanSpeed'           => 'Min Pan Speed',
    'MinPanStep'            => 'Min Pan Step',
    'MinPixelThresLtMax'    => 'Minimum pixel threshold should be less than maximum',
    'MinPixelThresUnset'    => 'You must specify a minimum pixel threshold',
    'MinSectionlength'      => 'Minimum section length',
    'MinTiltRange'          => 'Min Tilt Range',
    'MinTiltSpeed'          => 'Min Tilt Speed',
    'MinTiltStep'           => 'Min Tilt Step',
    'MinWhiteRange'         => 'Min White Bal. Range',
    'MinWhiteSpeed'         => 'Min White Bal. Speed',
    'MinWhiteStep'          => 'Min White Bal. Step',
    'MinZoomRange'          => 'Min Zoom Range',
    'MinZoomSpeed'          => 'Min Zoom Speed',
    'MinZoomStep'           => 'Min Zoom Step',
    'ModectDuringPTZ'       => 'Do motion detection during PTZ motion',
    'MonitorDataIsSaved'    => 'Monitor data is saved',
    'MonitorIds'            => 'Monitor&nbsp;Ids',
    'MonitorPresetIntro'    => 'Select an appropriate preset from the list below.<br/><br/>Please note that this may overwrite any values you already have configured for the current monitor.<br/><br/>',
    'MonitorPreset'         => 'Monitor Preset',
    'MonitorProbeIntro'     => 'The list below shows detected analog and network cameras and whether they are already being used or available for selection.<br/><br/>Select the desired entry from the list below.<br/><br/>Please note that not all cameras may be detected and that choosing a camera here may overwrite any values you already have configured for the current monitor.<br/><br/>',
    'MonitorProbe'          => 'Monitor Probe',
    'MontageReview'         => 'Montage Review',
    'MtgDefault'            => 'Default',              // Added 2013.08.15.
    'Mtg2widgrd'            => '2-wide grid',              // Added 2013.08.15.
    'Mtg3widgrd'            => '3-wide grid',              // Added 2013.08.15.
    'Mtg4widgrd'            => '4-wide grid',              // Added 2013.08.15.
    'Mtg3widgrx'            => '3-wide grid, scaled, enlarge on alarm',              // Added 2013.08.15.
    'MustBeGe'              => 'must be greater than or equal to',
    'MustBeLe'              => 'must be less than or equal to',
    'MustConfirmPassword'   => 'You must confirm the password',
    'MustSupplyPassword'    => 'You must supply a password',
    'MustSupplyUsername'    => 'You must supply a username',
    'NewGroup'              => 'New Group',
    'NewLabel'              => 'New Label',
    'NewRole'               => 'New Role',
    'NewPassword'           => 'New Password',
    'NewPasswordIsDefault'  => 'The new password must not be admin.',
    'NewPasswordRequired'   => 'Enter a new password.',
    'NewState'              => 'New State',
    'NewUser'               => 'New User',
    'NextFreeIndex'         => 'Next free',
    'NextFrame'             => 'Next Frame',
    'NextMonitor'           => 'Next Monitor',
    'NoDetectedCameras'     => 'No Detected Cameras',
    'NoDetectedProfiles'    => 'No Detected Profiles',
    'NoDetectionData'       => 'No detection data available for this event',
    'NoFramesRecorded'      => 'There are no frames recorded for this event',
    'NoGroup'               => 'No Group',
    'NoRole'                => 'No Role (Direct Permissions Only)',
    'No users assigned to this role' => 'No users assigned to this role',
    'NoneAvailable'         => 'None available',
    'NoSavedFilters'        => 'No Saved Filters',
    'NoStatisticsRecorded'  => 'There are no statistics recorded for this event/frame',
    'Any Tag'               => 'Any Tag',
    'No Tag'                => 'No Tag',
    'NumPresets'            => 'Num Presets',
    'ObjDetect'             => 'ObjDetect',
    'ObjectImageLive'       => 'Go back to the live view',
    'ObjectImageLiveOff'    => 'Showing a still - use the image button to go live',
    'ObjectImageLoad'       => 'Replace this image',
    'ObjectImageNotAnImage' => 'That file could not be read as an image',
    'ObjectImageUse'        => 'Measure against a still image instead of the live view',
    'ObjectSizeFilterTooSmall' => 'That object is narrower than the %sx%s filter, which erases it entirely. Reduce the filter size, or draw a box around a larger object.',
    'ObjectSizeHeight'      => 'Object height in pixels',
    'ObjectSizeInactive'    => 'Object measuring does not apply to Inactive or Privacy zones',
    'ObjectSizeMeasure'     => 'Drag a box around the smallest object that should trigger an alarm, or type its size below',
    'ObjectSizeNeeded'      => 'Enter the width and height of the object in pixels first',
    'ObjectSizeUndo'        => 'Undo the last object measurement',
    'ObjectSizeWidth'       => 'Object width in pixels',
    'OnvifProbe'            => 'ONVIF',
    'OnvifProbeIntro'       => 'The list below shows detected ONVIF cameras and whether they are already being used or available for selection.<br/><br/>Select the desired entry from the list below.<br/><br/>Please note that not all cameras may be detected and that choosing a camera here may overwrite any values you already have configured for the current monitor.<br/><br/>',
    'OnvifCredentialsIntro' => 'Optionally supply user name and password for the selected camera. Leave blank if the camera does not require authentication.<br/>If no user has been created for the camera then the user given here will be created with the given password.<br/><br/>',
    'OnvifManualOr'         => 'Or connect to an ONVIF camera directly:',
    'OnvifManualLabel'      => 'Camera IP / URL',
    'OnvifManualPlaceholder' => 'e.g. 192.168.1.100 or http://192.168.1.100/onvif/device_service',
    'OnvifManualConnect'    => 'Connect ONVIF',
    'ONVIF'                 => 'ONVIF',
    'ONVIF_Alarm_Text'      => 'ONVIF Alarm Text',
    'ONVIF_Event_Listener'  => 'ONVIF Event Listener',
    'ONVIF_Event_Tags'      => 'Tag Events From ONVIF',
    'ONVIF_EVENTS_PATH'     => 'ONVIF Events Path',
    'ONVIF_Options'         => 'ONVIF Options',
    'ONVIF_URL'             => 'ONVIF URL',
    'ONVIF_Subscription'    => 'ONVIF Subscription',
    'OnvifStatusNotInUse'   => 'Not in use',
    'OnvifStatusNotSubscribed' => 'Not subscribed (connecting or failing, see the logs)',
    'OnvifStatusSubscribed' => 'Subscribed',
    'OnvifStatusUnavailable' => 'Unavailable (capture is not running)',
    'ObjectTraining'        => 'Object Training',
    'OpBlank'               => 'is blank',
    'OpEq'                  => 'equal to',
    'OpGtEq'                => 'greater than or equal to',
    'OpGt'                  => 'greater than',
    'OpIn'                  => 'in set',
    'OpLtEq'                => 'less than or equal to',
    'OpLt'                  => 'less than',
    'OpMatches'             => 'matches',
    'OpNe'                  => 'not equal to',
    'OpNotIn'               => 'not in set',
    'OpNotMatches'          => 'does not match',
    'OpIs'                  => 'is',
    'OpIsNot'               => 'is not',
    'OpLike'                => 'contains',
    'OpNotLike'             => 'does not contain',
    'OptionalEncoderParam'  => 'Optional Encoder Parameters',
    'OptionHelp'            => 'Option Help',
    'OptionRestartWarning'  => 'These changes may not come into effect fully\nwhile the system is running. When you have\nfinished making your changes please ensure that\nyou restart ZoneMinder.',
    'Options'               => 'Options',
    'Order'                 => 'Order',
    'OrEnterNewName'        => 'or enter new name',
    'OverwriteExisting'     => 'Overwrite Existing',
    'PanLeft'               => 'Pan Left',
    'PanRight'              => 'Pan Right',
    'PanTilt'               => 'Pan/Tilt',
    'ParentGroup'           => 'Parent Group',
    'PasswordHasNull'       => 'The new password must not contain a null character.',
    'PasswordTooShort'      => 'The new password must have at least %d characters.',
    'PasswordsDifferent'    => 'The new and confirm passwords are different',
    'Password'              => 'Password',
    'PathToIndex'           => 'Path To Index',
    'PathToZMS'             => 'Path To ZMS',
    'PathToApi'             => 'Path To Api',
    'PauseAll'              => 'Pause All',
    'PauseCycle'            => 'Pause Cycle',
    'PhoneBW'               => 'Phone&nbsp;B/W',
    'PixelDiff'             => 'Pixel Diff',
    'Pixels'                => 'pixels',
    'PlayAll'               => 'Play All',
    'PlayCycle'             => 'Play Cycle',
    'PlayerDisabledInMonitorSettings'  => 'The player is disabled in the monitor settings.',
    'Please enter a password' => 'Please enter a password',
    'PleaseWait'            => 'Please Wait',
    'PostEventImageBuffer'  => 'Post Event Image Count',
    'PreEventImageBuffer'   => 'Pre Event Image Count',
    'PreserveAspect'        => 'Preserve Aspect Ratio',
    'PreviewRate'           => 'Preview Rate',
    'PreviousFrame'         => 'Previous Frame',
    'PreviousMonitor'       => 'Previous Monitor',
    'PrivacyAbout'          => 'About',
    'PrivacyAboutText'      => 'Since 2002, ZoneMinder has been the premier free and open-source Video Management System (VMS) solution for Linux platforms. ZoneMinder is supported by the community and is managed by those who choose to volunteer their spare time to the project. The best way to improve ZoneMinder is to get involved.',
    'PrivacyContact'        => 'Contact',
    'PrivacyContactText'    => 'Please contact us <a href="https://zoneminder.com/contact/">here</a> for any questions regarding our privacy policy or to have your information removed.<br><br>For support, there are three primary ways to engage with the community:<ul><li>The ZoneMinder <a href="https://forums.zoneminder.com/">user forum</a></li><li>The ZoneMinder <a href="https://zoneminder-chat.herokuapp.com/">Slack channel</a></li><li>The ZoneMinder <a href="https://github.com/ZoneMinder/zoneminder/issues">Github forum</a></li></ul><p>Our Github forum is only for bug reporting. Please use our user forum or slack channel for all other questions or comments.</p>',
    'PrivacyCookies'        => 'Cookies',
    'PrivacyCookiesText'    => 'Whether you use a web browser or a mobile app to communicate with the ZoneMinder server, a ZMSESSID cookie is created on the client to uniquely identify a session with the ZoneMinder server. ZmCSS and zmSkin cookies are created to remember your style and skin choices.',
    'PrivacyTelemetry'      => 'Telemetry',
    'PrivacyTelemetryText'  => 'Because ZoneMinder is open-source, anyone can install it without registering. This makes it difficult to  answer questions such as: how many systems are out there, what is the largest system out there, what kind of systems are out there, or where are these systems located? Knowing the answers to these questions, helps users who ask us these questions, and it helps us set priorities based on the majority user base.',
    'PrivacyTelemetryList'  => 'The ZoneMinder Telemetry daemon collects the following data about your system:
    <ul>
      <li>A unique identifier (UUID)</li>
      <li>City based location is gathered by querying <a href="https://ipinfo.io/geo">ipinfo.io</a>. City, region, country, latitude, and longitude parameters are saved. The latitude and longitude coordinates are accurate down to the city or town level only!</li>
      <li>Current time</li>
      <li>Total number of monitors</li>
      <li>Total number of events</li>
      <li>System architecture</li>
      <li>Operating system kernel, distro, and distro version</li>
      <li>Version of ZoneMinder</li>
      <li>Total amount of memory</li>
      <li>Number of cpu cores</li>
    </ul>',
    'PrivacyMonitorList'    => 'The following configuration parameters from each monitor are collected:
   <ul>
    <li>Id</li>
    <li>Name</li>
    <li>Manufacturer</li>
    <li>Model</li>
    <li>Type</li>
    <li>Capturing, Analysing and Recording</li>
    <li>Source path, with the user name, password and host removed</li>
    <li>Width</li>
    <li>Height</li>
    <li>Colours</li>
    <li>MaxFPS</li>
    <li>AlarmMaxFPS</li>
    <li>Whether Janus, Go2RTC, RTSP2Web and the RTSP server are enabled</li>
   </ul>',
    'PrivacyConclusionText' => 'We are <u>NOT</u> collecting any image specific data from your cameras. We don’t know what your cameras are watching. This data will not be sold or used for any purpose not stated herein. By clicking accept, you agree to send us this data to help make ZoneMinder a better product. By clicking decline, you can still freely use ZoneMinder and all its features.',
    'Probe'                 => 'Probe',
    'ProfileProbe'          => 'Stream Probe',
    'ProfileProbeIntro'     => 'The list below shows the existing stream profiles of the selected camera .<br/><br/>Select the desired entry from the list below.<br/><br/>Please note that ZoneMinder cannot configure additional profiles and that choosing a camera here may overwrite any values you already have configured for the current monitor.<br/><br/>',
    'RecaptchaWarning'      => 'Your reCaptcha secret key is invalid. Please correct it, or reCaptcha will not work', // added Sep 24 2015 - PP
    'RecordAudio'		       	=> 'Whether to store the audio stream when saving an event.',
    'AudioDetection'            => 'Audio Detection',
    'AudioDetectionHelp'        => 'Score the monitor on how loud its audio is, alongside motion.',
    'MotionDetectionSettings'   => 'Motion detection',
    'AudioDetectionSettings'    => 'Audio detection',
    'OtherAnalysisSettings'     => 'Other',
    'AudioThreshold'            => 'Audio Threshold',
    'AudioThresholdHelp'        => 'Level, 0-100, at or above which the monitor alarms. 0 turns audio detection off. Measure the device\'s quiet level first and set this above it.',
    'AudioLevelNow'             => 'Current Level',
    'AudioLevelNowHelp'         => 'Live reading from the capture process, on the same 0-100 scale as the threshold. Watch it while the room is quiet to find the floor, then make some noise to see the range. Measuring only runs while this page is open, so it costs nothing the rest of the time.',
    'AudioAlarmScore'           => 'Audio Alarm Score',
    'AudioAlarmScoreHelp'       => 'Score contributed to a frame while the audio level is over the threshold.',
    'Audio detection only available with FFMPEG' => 'Audio detection only available with FFMPEG',
    'RectangleAlarmedArea'  => 'Alarmed area',
    'RectangleBlobArea'     => 'Blob area',
    'RectangleFilteredArea' => 'Filtered area',
    'RectangleMeasure'      => 'Rectangle measurement',
    'RectangleOfAlarmed'    => 'of alarmed area',
    'RectangleOfFiltered'   => 'of filtered area',
    'RectangleObjectSize'   => 'Object size',
    'RectangleOfRectangle'  => 'of the drawn rectangle',
    'RectangleOrTypeSize'   => 'in capture pixels, if you would rather not draw',
    'RefImageBlendPct'      => 'Reference Image Blend %ge',
    'RememberMe'            => 'Remember Me',
    'RemoteHostName'        => 'Host Name',
    'RemoteHostPath'        => 'Path',
    'RemoteHostSubPath'     => 'SubPath',
    'RemoteHostPort'        => 'Port',
    'RemoteImageColours'    => 'Image Colours',
    'RemoteMethod'          => 'Method',
    'RemoteProtocol'        => 'Protocol',
    'RemoteRtspDeprecated'      => 'ZoneMinder\'s own RTSP support has been removed in favour of Ffmpeg. This monitor will not capture until you change it to Type Ffmpeg, putting the full rtsp:// URL in Source Path. The capture log names the exact URL to use.',
    'ReplayAll'             => 'All Events',
    'ReplayGapless'         => 'Gapless Events',
    'ReplaySingle'          => 'Single Event',
    'ReportEventAudit'      => 'Audit Events Report',
    'RequestMissing'        => 'The request is missing',
    'RequiresAudioMotionEnabled' => 'Requires installation of the file "skins/classic/assets/audioMotion-analyzer/src/audioMotion-analyzer.js"',
    'ResetEventCounts'      => 'Reset Event Counts',
    'Restart'               => 'Restart',
    'RestrictedCameraIds'   => 'Restricted Camera Ids',
    'RestrictedMonitors'    => 'Restricted Monitors',
    'ResumeAll'             => 'Resume All',
    'ReturnDelay'           => 'Return Delay',
    'ReturnLocation'        => 'Return Location',
    'RevokeAllTokens'       => 'Revoke All Tokens',
    'Role'                  => 'Role',
    'Role Details'          => 'Role Details',
    'Roles'                 => 'Roles',
    'RotateLeft'            => 'Rotate Left',
    'RotateRight'           => 'Rotate Right',
    'RTSPServer'            => 'RTSP Server',
    'RTSPStreamName'        => 'RTSP Stream Name',
    'RTSPTransport'         => 'RTSP Transport Protocol',
    'RunAudit'              => 'Run Audit Process',
    'RunLocalUpdate'        => 'Please run zmupdate.pl to update',
    'RunMode'               => 'Run Mode',
    'RunState'              => 'Run State',
    'RunStats'              => 'Run Stats Process',
    'RunTrigger'            => 'Run Trigger Process',
    'RunEventNotification'  => 'Run Event Notification Process',
    'SaveAndClose'          => 'Save and close',
    'SaveAs'                => 'Save as',
    'SaveFilter'            => 'Save Filter',
    'SaveJPEGs'             => 'Save JPEGs',
    'Scan this QR code with the zmNg app to add this profile' => 'Scan this QR code with the zmNg app to add this profile',
    'Sectionlength'         => 'Section length',
    'SelectMonitors'        => 'Select Monitors',
    'SelectFormat'          => 'Select Format',
    'SelectLabel'           => 'Select a label for this object',
    'SelectLog'             => 'Select Log',
    'SelfIntersecting'      => 'Polygon edges must not intersect',
    'SetNewBandwidth'       => 'Set New Bandwidth',
    'SetPreset'             => 'Set Preset',
    'ShowFilterWindow'      => 'Show Filter Window',
    'ShowTimeline'          => 'Show Timeline',
    'Show Analysis'         => 'Show Analysis',
    'Showing Analysis'      => 'Showing Analysis',
    'SignalCheckColour'     => 'Signal Check Colour',
    'SignalCheckPoints'     => 'Signal Check Points',
    'SkinDescription'       => 'Change the skin for this session',
    'CSSDescription'        => 'Change the css for this session',
    'SortAsc'               => 'Asc',
    'SortBy'                => 'Sort by',
    'SortDesc'              => 'Desc',
    'SourceColours'         => 'Source Colours',
    'SourcePath'            => 'Source Path',
    'SourceSecondPath'      => 'Source Second Path',
    'SourceType'            => 'Source Type',
    'SOAP WSA COMPLIANCE'   => 'SOAP WSA Compliance',
    'SpeedHigh'             => 'High Speed',
    'SpeedLow'              => 'Low Speed',
    'SpeedMedium'           => 'Medium Speed',
    'SpeedTurbo'            => 'Turbo Speed',
    'StatusDeleted'         => 'Deleted',
    'StatusUnknown'         => 'Unknown',
    'StatusConnected'       => 'Capturing',
    'StatusNotRunning'      => 'Not Running',
    'StatusRunning'         => 'Not Capturing',
    'StepBack'              => 'Step Back',
    'StepForward'           => 'Step Forward',
    'StepLarge'             => 'Large Step',
    'StepMedium'            => 'Medium Step',
    'StepNone'              => 'No Step',
    'StepSmall'             => 'Small Step',
    'StorageArea'           => 'Storage Area',
    'StorageDoDelete'       => 'Do Deletes',
    'StorageScheme'         => 'Scheme',
    'StreamReplayBuffer'    => 'Stream Replay Image Buffer',
    'TargetColorspace'      => 'Target colorspace',
    'TestConnection'        => 'Test connection',
    'Removed'                   => 'removed',
    'DeprecatedColoursSetting' => 'Deprecated - will be auto-detected in a future release',
    'ThisSession'           => 'This Session',
    'ThisSessionHint'       => 'These settings apply to this browser session only. They are kept in a cookie rather than saved on the server, so they do not affect other sessions or other users.',
    'TimeDelta'             => 'Time Delta',
    'TimelineTip1'          => 'Pass your mouse over the graph to view a snapshot image and event details.',              // Added 2013.08.15.
    'TimelineTip2'          => 'Click on the coloured sections of the graph, or the image, to view the event.',              // Added 2013.08.15.
    'TimelineTip3'          => 'Click on the background to zoom in to a smaller time period based around your click.',              // Added 2013.08.15.
    'TimelineTip4'          => 'Use the controls below to zoom out or navigate back and forward through the time range.',              // Added 2013.08.15.
    'TimestampLabelFormat'  => 'Timestamp Label Format',
    'TimestampLabelX'       => 'Timestamp Label X',
    'TimestampLabelY'       => 'Timestamp Label Y',
    'TimestampLabelSize'    => 'Font Size',
    'TimeStamp'             => 'Time Stamp',
    'TooManyEventsForTimeline' => 'Too many events for Timeline. Reduce the number of monitors or reduce the visible range of the Timeline',
    'TotalBrScore'          => 'Total<br/>Score',
    'TrackDelay'            => 'Track Delay',
    'TrackMotion'           => 'Track Motion',
    'TrainingBackgroundConfirm' => 'No objects marked. Save as a background image (no objects)? Background images help the model learn to reduce false positives.',
    'TrainingBackgroundImages' => 'Background images (no objects)',
    'TrainingBrowse'        => 'Browse Training Data',
    'TrainingBrowseFrames'  => 'Browse Frames',
    'TrainingConfirmDeleteFile' => 'Delete this file and its paired image/label?',
    'TrainingDataDeleted'   => 'All training data has been deleted.',
    'TrainingDataStats'     => 'Training Data Statistics',
    'TrainingDeleteAll'     => 'Delete All Training Data',
    'TrainingDeleteBox'     => 'Delete Box',
    'TrainingDeleteFailed'  => 'Failed to delete',
    'TrainingDetect'        => 'Detect',
    'TrainingEditAnnotation' => 'Edit annotation',
    'TrainingDetectFailed'  => 'Detection failed',
    'TrainingDetectNoResults' => 'No objects detected in this frame.',
    'TrainingDetectNoScript' => 'No detection script configured. Set ZM_TRAINING_DETECT_SCRIPT in Options.',
    'TrainingDetectObjects' => 'Run object detection on current frame',
    'TrainingDetectRunning' => 'Running detection...',
    'TrainingDetectedObjects' => 'object(s) detected — accept or reject each',
    'TrainingFailedCreateDirectory' => 'Failed to create training directory',
    'TrainingFailedToLoadEvent' => 'Failed to load event data',
    'TrainingFailedToLoadFrame' => 'Failed to load frame image',
    'TrainingGuidance'      => 'Training is generally possible with at least 50+ images per class. For best results, aim for 100+ images per class.',
    'TrainingLoadFrameFirst' => 'Load a frame first',
    'TrainingLoading'       => 'Loading...',
    'TrainingNoData'        => 'No training data yet. Save annotations to build your dataset.',
    'TrainingPendingDiscard' => '%1 unaccepted detection(s) (orange boxes) will not be saved. Continue?',
    'TrainingPendingOnly'   => 'You have %1 unaccepted detection(s) (orange boxes). Accept them first, or save as a background image with no objects?',
    'TrainingNoFiles'       => 'No files',
    'TrainingNoObjects'     => 'No annotated objects yet',
    'TrainingObjects'       => 'Objects',
    'TrainingNoFrameLoaded' => 'No frame loaded',
    'TrainingPreviewUnavailable' => 'Preview not available for this file type',
    'TrainingRemoved'       => 'Training annotation removed',
    'TrainingSave'          => 'Save for Training',
    'TrainingSaved'         => 'Training annotation saved',
    'TrainingSavedLoaded'   => 'saved annotation(s) loaded',
    'TrainingShiftDrawHint' => 'Hold Shift to draw a box inside another box',
    'TrainingSaveFailed'    => 'Save failed',
    'TrainingSaving'        => 'Saving...',
    'TrainingSelectBoxFirst' => 'Select a box first',
    'TrainingSkipBack'      => 'Back 10 frames',
    'TrainingSkipForward'   => 'Forward 10 frames',
    'TrainingTotalClasses'  => 'Total classes',
    'TrainingTotalImages'   => 'Total annotated images',
    'TrainingUnsaved'       => 'You have unsaved annotations. Discard changes?',
    'TurboPanSpeed'         => 'Turbo Pan Speed',
    'TurboTiltSpeed'        => 'Turbo Tilt Speed',
    'TZUnset'               => 'Unset - use value in php.ini',
    'Undo'                  => 'Undo',
    'UnrecognisedAction'    => 'Unrecognised action',
    'UpdateAvailable'       => 'An update to ZoneMinder is available.',
    'UpdateNotNecessary'    => 'No update is necessary.',
    'use_Amcrest_API'       => 'Use Amcrest API',
    'UsedPlugins'	          => 'Used Plugins',
    'Username'              => 'Username',
    'UseFilterExprsPost'    => '&nbsp;filter&nbsp;expressions', // This is used at the end of the phrase 'use N filter expressions'
    'UseFilterExprsPre'     => 'Use&nbsp;', // This is used at the beginning of the phrase 'use N filter expressions'
    'UseFilter'             => 'Use Filter',
    'VersionIgnore'         => 'Ignore this version',
    'VersionRemindDay'      => 'Remind again in 1 day',
    'VersionRemindHour'     => 'Remind again in 1 hour',
    'VersionRemindNever'    => 'Don\'t remind about new versions',
    'VersionRemindWeek'     => 'Remind again in 1 week',
    'VersionRemindMonth'    => 'Remind again in 1 month',
    'ViewMatches'           => 'View Matches',
    'VideoFormat'           => 'Video Format',
    'VideoGenFailed'        => 'Video Generation Failed!',
    'VideoGenFiles'         => 'Existing Video Files',
    'VideoGenNoFiles'       => 'No Video Files Found',
    'VideoGenParms'         => 'Video Generation Parameters',
    'VideoGenSucceeded'     => 'Video Generation Succeeded!',
    'VideoSize'             => 'Video Size',
    'VideoWriter'           => 'Video Writer',
    'ViewAll'               => 'View All',
    'ViewEvent'             => 'View Event',
    'ViewPaged'             => 'View Paged',
    'V4LCapturesPerFrame'  	=> 'Captures Per Frame',
    'V4LMultiBuffer'		    => 'Multi Buffering',
    'WarmupFrames'          => 'Warmup Frames',
    'WebColour'             => 'Web Colour',
    'WebSiteUrl'            => 'Website URL',
    'WhiteBalance'          => 'White Balance',
    'X10ActivationString'   => 'X10 Activation String',
    'X10InputAlarmString'   => 'X10 Input Alarm String',
    'X10OutputAlarmString'  => 'X10 Output Alarm String',
    'YouNoPerms'            => 'You do not have permissions to access this resource.',
    'ZeroSize'              => 'Zero Size',
    'ZoneAlarmColour'       => 'Alarm Colour (Red/Green/Blue)',
    'ZoneArea'              => 'Zone Area',
    'ZoneFilterSize'        => 'Filter Width/Height (pixels)',
    'ZoneMinderLog'         => 'ZoneMinder Log',
    'ZoneMinderPlus'        => 'ZoneMinder+',
    'ZoneMinMaxAlarmArea'   => 'Min/Max Alarmed Area',
    'ZoneMinMaxBlobArea'    => 'Min/Max Blob Area',
    'ZoneMinMaxBlobs'       => 'Min/Max Blobs',
    'ZoneMinMaxFiltArea'    => 'Min/Max Filtered Area',
    'ZoneMinMaxPixelThres'  => 'Min/Max Pixel Threshold (0-255)',
    'ZoneNeedsResolution'   => 'Zones can be edited once the camera\'s resolution has been detected',
    'ZoneOverloadFrames'    => 'Overload Frame Ignore Count',
    'ZoneLegendAlarm'     => 'min alarmed',
    'ZoneLegendBlob'      => 'min blob',
    'ZoneLegendBlobBox'   => 'largest blob',
    'ZoneLegendEstimate'  => 'your setting (estimated)',
    'ZoneLegendFilter'    => 'min filtered',
    'ZoneLegendFrame'     => 'This frame:',
    'ZoneLegendKernel'    => 'filter size',
    'ZoneLegendObject'    => 'your setting',
    'ZoneReplayLiveOff'     => 'Showing a recording - Exit to go live',
    'ZoneReplayAlarmed'     => 'alarmed',
    'ZoneReplayBlob'        => 'blob',
    'ZoneReplayClose'       => 'Close the replay and return to the live view',
    'ZoneReplayFails'     => 'fails',
    'ZoneReplayFailsAt'   => 'fails at %1',
    'ZoneReplayFiltered'    => 'filtered',
    'ZoneReplayGot'       => 'got',
    'ZoneReplayInAlarm'     => 'part of an alarm',
    'ZoneReplayInAlarmKey'  => 'alarm (enough in a row)',
    'ZoneReplayMin'       => 'min',
    'ZoneReplayNext'        => 'Next frame with motion',
    'ZoneReplayNoChange'    => 'no change',
    'ZoneReplayRerun'       => 're-run to tell',
    'ZoneReplayNoMotion'    => 'no motion',
    'ZoneReplayOverload'    => 'skipped - overload',
    'ZoneReplayPrev'        => 'Previous frame with motion',
    'ZoneReplayScored'      => 'qualifies, too few in a row',
    'ZoneReplayTimeline'    => 'One mark per frame: dark green is part of an alarm, light green qualifies but too few in a row, red fails. Click to jump.',
    'ZoneTest'              => 'Try these settings on a past event',
    'ZoneTestClosest'     => 'most stop at %1 - best %2 of %3',
    'ZoneTestEventId'       => 'or event id',
    'ZoneTestEventIdHelp'   => 'Any event id of this monitor; overrides the list',
    'ZoneTestHelp'          => 'Re-runs detection on a recorded event with the settings in this form, saved or not. Nothing is written. Each zone is judged on its own, without Inclusive/Exclusive/Preclusive rules.',
    'ZoneTestNeedSave'      => 'Save the zone once before testing it',
    'ZoneTestNoEvents'      => 'This monitor has no recorded events to test against',
    'ZoneTestNoVideo'       => 'no replay - this event kept no video or frames',
    'ZoneTestNoZma'         => 'Needs the zma utility, which is not installed',
    'ZoneTestNotDetecting'  => 'This zone is Inactive or Privacy - nothing to test',
    'ZoneTestNotInARow'   => 'never %1 in a row',
    'ZoneTestQualify'     => '%1/%2 frames qualify',
    'ZoneTestRunning'       => 'Analysing the event…',
    'ZoneTestStale'         => 'Threshold, filter or zone shape changed - run again',
    'ZoneTestUnknown'       => '%1 need a re-run',
    'ZoneTestUnsure'        => 'Can\'t tell',
    'ZoneTestWouldAlarm'    => 'Would alarm',
    'ZoneTestWouldNotAlarm' => 'Would not alarm',
    'ZoneExtendAlarmFrames' => 'Extend Alarm Frame Count',
    'ZoneActive'            => 'Active',
    'ZoneInclusive'         => 'Inclusive',
    'ZoneExclusive'         => 'Exclusive',
    'ZonePreclusive'        => 'Preclusive',
    'ZoneInactive'          => 'Inactive',
    'ZonePrivacy'           => 'Privacy',
    'ZoneActiveDesc'        => 'Triggers an alarm when motion is detected within this zone',
    'ZoneInclusiveDesc'     => 'Triggers an alarm only if an Active zone is also triggered',
    'ZoneExclusiveDesc'     => 'Triggers an alarm only if no Active zone is triggered',
    'ZonePreclusiveDesc'    => 'Prevents alarms from being triggered in other zones when motion is detected here',
    'ZoneInactiveDesc'      => 'Ignores motion and does not trigger an alarm',
    'ZonePrivacyDesc'       => 'Masks the area with solid black pixels during capture and analysis',
    'ZoneCannotDeleteBuiltInPreset' => 'Built-in presets cannot be deleted.',
    'ZoneCannotModifyBuiltInPreset' => 'Built-in presets cannot be modified.',
    'ZoneConfirmDeletePreset'       => 'Are you sure you want to delete this preset?',
    'ZoneDeletePresetDesc'          => 'Delete selected user preset',
    'ZoneEnterPresetName'           => 'Enter zone preset name:',
    'ZoneInvalidPresetName'         => 'Please enter a valid preset name that does not match a built-in preset.',
    'ZoneLoadPresetDesc'            => 'Apply selected preset values to the zone',
    'ZonePresetBestHigh'            => 'Best, high sensitivity',
    'ZonePresetBestHighDesc'        => 'High accuracy with blob filtering (Blobs). Detects small objects while filtering noise.',
    'ZonePresetBestLow'             => 'Best, low sensitivity',
    'ZonePresetBestLowDesc'         => 'High accuracy with blob filtering (Blobs). Ignores noise and triggers on large objects.',
    'ZonePresetBestMedium'          => 'Best, medium sensitivity',
    'ZonePresetBestMediumDesc'      => 'High accuracy with blob filtering (Blobs). Recommended for most outdoor scenes.',
    'ZonePresetDefault'             => 'Default',
    'ZonePresetDefaultDesc'         => 'Standard balanced motion detection settings.',
    'ZonePresetFastHigh'            => 'Fast, high sensitivity',
    'ZonePresetFastHighDesc'        => 'Low CPU usage (AlarmedPixels). Detects small or subtle movements.',
    'ZonePresetFastLow'             => 'Fast, low sensitivity',
    'ZonePresetFastLowDesc'         => 'Low CPU usage (AlarmedPixels). Triggers only on large, high-contrast changes.',
    'ZonePresetFastMedium'          => 'Fast, medium sensitivity',
    'ZonePresetFastMediumDesc'      => 'Low CPU usage (AlarmedPixels). Balanced thresholds for general monitoring.',
    'ZoneSavePresetDesc'            => 'Save current zone detection settings as a preset',
    'ZoomIn'                => 'Zoom In',
    'ZoomOut'               => 'Zoom Out',
    'zmNg Mobile App QR Code' => 'zmNg Mobile App QR Code',
    'Generate a QR code to quickly set up this user in the zmNg mobile app. Enter the user\'s password to generate the QR code.' => 'Generate a QR code to quickly set up this user in the zmNg mobile app. Enter the user\'s password to generate the QR code.',
// language names translation
    'es_la' => 'Spanish Latam',
    'es_CR' => 'Spanish Costa Rica',
    'es_ar' => 'Spanish Argentina',
    'es_es' => 'Spanish Spain',
    'en_gb' => 'British English',
    'en_us' => 'US English',
    'fr_fr' => 'French',
    'cs_cz' => 'Czech',
    'zh_cn' => 'Simplified Chinese',
    'zh_tw' => 'Traditional Chinese',
    'de_de' => 'German',
    'it_it' => 'Italian',
    'ja_jp' => 'Japanese',
    'hu_hu' => 'Hungarian',
    'pl_pl' => 'Polish',
    'pt_br' => 'Portuguese Brazil',
    'ru_ru' => 'Russian',
    'nl_nl' => 'Dutch',
    'se_se' => 'Sami',
    'et_ee' => 'Estonian',
    'he_il' => 'Hebrew',
    'dk_dk' => 'Danish',
    'ro_ro' => 'Romanian',
    'no_nb' => 'Norwegian',
    'ba_ba' => 'Bosnian',
    'big5_big5' => 'Traditional Chinese (Big5)',
    'tr_tr' => 'Turkish',
  'option:router' => 'Gateway',
  // Modern skin
  'NetworkScan' => 'Network Scan',
  'MonitorsOnline' => 'Monitors Online',
  'Events1h24h' => 'Events (1h / 24h)',
  'IncomingStream' => 'Incoming Stream',
  'LoadAndStorage' => 'Load / Storage',
  'AvgFPS' => 'Avg FPS',
  'For7Days' => 'Last 7 days',
  'Issues' => 'Issues',
  'Stopped' => 'Stopped',
  'SearchByNameOrId' => 'Search by name, ID...',
  'RegexPlaceholder' => 'text or regular expression',
  'SelectedCount' => 'Selected',
  'ChangeModePrompt' => 'Change mode...',
  'StreamEngine' => 'Stream Engine',
  'ZmcStatus' => 'zmc Status',
  'MinFPS' => 'Min FPS',
  'Events1hGe' => 'Events 1h (>=)',
  'LastEventFrom' => 'Last Event From',
  'LastEventTo' => 'Last Event To',
  'Last1Hour' => 'Last 1 hour',
  'Last24Hours' => 'Last 24 hours',
  'Last7Days' => 'Last 7 days',
  'NoActiveFilters' => 'No active filters',
  'NothingFound' => 'Nothing found',
  'SearchPlaceholder' => 'Search...',
  'Online' => 'Online',
  'Offline' => 'Offline',
  'Processes' => 'Processes',
  'MonitorNode' => 'Monitor / Node',
  'EventsAndDisk' => 'Events & Disk',
  'ConfirmDeleteSelectedMonitors' => 'Delete selected monitors? Events will be purged according to schedule.',
  'NoDataToDisplay' => 'No data to display',
  'CpuUsage' => 'CPU Usage',
  'RamAndSwap' => 'RAM and Swap',
  'DbConnections' => 'DB Connections',
  'NetworkTraffic' => 'Network Traffic',
  'TrafficRate' => 'Rate',
  'TrafficTotal' => 'Total',
  'ToggleMenu' => 'Toggle menu',
  'Period1h' => '1h',
  'Period24h' => '24h',
  'Period7d' => '7d',
  'ArchShort' => 'Arch',
  'ReasonNoResponse' => 'No response from daemon > 90s',
  'ReasonNoFrames' => 'No capture frames (0 FPS)',
  'Disks'                 => 'Disks',
  'DisksUpTo'             => 'Disks up to',
  'StorageAndDb'          => 'Storage & DB',
  'LoadingData'           => 'Loading...',
);

// Complex replacements with formatting and/or placements, must be passed through sprintf
$CLANG = array(
    'CurrentLogin'          => 'Current login is \'%1$s\'',
    'EventCount'            => '%1$s %2$s', // For example '37 Events' (from Vlang below)
    'LastEvents'            => 'Last %1$s %2$s', // For example 'Last 37 Events' (from Vlang below)
    'LatestRelease'         => 'The latest release is v%1$s, you have v%2$s.',
    'MonitorCount'          => '%1$s %2$s', // For example '4 Monitors' (from Vlang below)
    'MonitorFunction'       => 'Monitor %1$s Function',
    'RunningRecentVer'      => 'You are running the most recent version of ZoneMinder, v%s.',
    'VersionMismatch'       => 'Version mismatch, system is version %1$s, database is %2$s.',
);

// The next section allows you to describe a series of word ending and counts used to
// generate the correctly conjugated forms of words depending on a count that is associated
// with that word.
// This intended to allow phrases such a '0 potatoes', '1 potato', '2 potatoes' etc to
// conjugate correctly with the associated count.
// In some languages such as English this is fairly simple and can be expressed by assigning
// a count with a singular or plural form of a word and then finding the nearest (lower) value.
// So '0' of something generally ends in 's', 1 of something is singular and has no extra
// ending and 2 or more is a plural and ends in 's' also. So to find the ending for '187' of
// something you would find the nearest lower count (2) and use that ending.
//
// So examples of this would be
// $zmVlangPotato = array( 0=>'Potatoes', 1=>'Potato', 2=>'Potatoes' );
// $zmVlangSheep = array( 0=>'Sheep' );
//
// where you can have as few or as many entries in the array as necessary
// If your language is similar in form to this then use the same format and choose the
// appropriate zmVlang function below.
// If however you have a language with a different format of plural endings then another
// approach is required . For instance in Russian the word endings change continuously
// depending on the last digit (or digits) of the numerator. In this case then zmVlang
// arrays could be written so that the array index just represents an arbitrary 'type'
// and the zmVlang function does the calculation about which version is appropriate.
//
// So an example in Russian might be (using English words, and made up endings as I
// don't know any Russian!!)
// 'Potato' => array( 1=>'Potati', 2=>'Potaton', 3=>'Potaten' ),
//
// and the zmVlang function decides that the first form is used for counts ending in
// 0, 5-9 or 11-19 and the second form when ending in 1 etc.
//

// Variable arrays expressing plurality, see the zmVlang description above
$VLANG = array(
    'Event'                 => array( 0=>'Events', 1=>'Event', 2=>'Events' ),
    'Monitor'               => array( 0=>'Monitors', 1=>'Monitor', 2=>'Monitors' ),
);
// You will need to choose or write a function that can correlate the plurality string arrays
// with variable counts. This is used to conjugate the Vlang arrays above with a number passed
// in to generate the correct noun form.
//
// In languages such as English this is fairly simple
// Note this still has to be used with printf etc to get the right formatting
if (!function_exists('zmVlang')) {
  // To avoid overriding the function, this file may be loaded alongside another language translation file.
  function zmVlang($langVarArray, $count) {
    krsort($langVarArray);
    foreach ($langVarArray as $key=>$value) {
      if (abs($count) >= $key) {
        return $value;
      }
    }
    ZM\Error('Unable to correlate variable language string');
  }
}
// This is an version that could be used in the Russian example above
// The rules are that the first word form is used if the count ends in
// 0, 5-9 or 11-19. The second form is used then the count ends in 1
// (not including 11 as above) and the third form is used when the
// count ends in 2-4, again excluding any values ending in 12-14.
//
// function zmVlang( $langVarArray, $count )
// {
//  $secondlastdigit = substr( $count, -2, 1 );
//  $lastdigit = substr( $count, -1, 1 );
//  // or
//  // $secondlastdigit = ($count/10)%10;
//  // $lastdigit = $count%10;
//
//  // Get rid of the special cases first, the teens
//  if ( $secondlastdigit == 1 && $lastdigit != 0 )
//  {
//      return( $langVarArray[1] );
//  }
//  switch ( $lastdigit )
//  {
//      case 0 :
//      case 5 :
//      case 6 :
//      case 7 :
//      case 8 :
//      case 9 :
//      {
//          return( $langVarArray[1] );
//          break;
//      }
//      case 1 :
//      {
//          return( $langVarArray[2] );
//          break;
//      }
//      case 2 :
//      case 3 :
//      case 4 :
//      {
//          return( $langVarArray[3] );
//          break;
//      }
//  }
//  die( 'Error, unable to correlate variable language string' );
// }

// This is an example of how the function is used in the code which you can uncomment and
// use to test your custom function.
//$monitors = array();
//$monitors[] = 1; // Choose any number
//echo sprintf( $CLANG['MonitorCount'], count($monitors), zmVlang( $VLANG['VlangMonitor'], count($monitors) ) );

// In this section you can override the default prompt and help texts for the options area
// These overrides are in the form show below where the array key represents the option name minus the initial ZM_
// So for example, to override the help text for ZM_LANG_DEFAULT do
$OLANG = array(
	'OPTIONS_FFMPEG' => array(
    'Help' => '
      Parameters in this field are passed on to FFmpeg as key=value pairs. Multiple parameters can be separated by , or put on separate lines.~~
      An ffmpeg command line flag such as -tls_verify 0 is written tls_verify=0: no leading dash, and = between the name and the value.~~
      Examples (do not enter quotes)~~~~
      "tls_verify=0" Accept the camera certificate without verifying it on rtsps:// sources~~~~
      "allowed_media_types=video" Set datatype to request from cam (audio, video, data)~~~~
      "reorder_queue_size=nnn" Set number of packets to buffer for handling of reordered packets
    '
	),
  'OPTIONS_ENCODERHWACCELNAME' => array(
    'Help' => '
    This is equivalent to the ffmpeg -hwaccel command line option.  With intel graphics support, use "vaapi".  For NVIDIA cuda support use "cuda". To check for support, run ffmpeg -hwaccels on the command line.'
    ),
  'OPTIONS_ENCODERHWACCELDEVICE' => array(
    'Help' => '
    This is equivalent to the ffmpeg -hwaccel_device command line option.  You should only have to specify this if you have multiple GPUs.  A typical value for Intel VAAPI would be /dev/dri/renderD128.'
    ),
  'OPTIONS_ENCODER_PARAMETERS' => array(
    'Help' => '
    Parameters passed to the encoding codec. name=value separated by either , or newline.~~
    For example to changing quality, use the crf option.  1 is best, 51 is worst 23 is default.~~
~~
    crf=23~~
    ~~
    You might want to alter the movflags value to support different behaviours. Some people have troubles viewing videos due to the frag_keyframe option, but that option is supposed to allow viewing of incomplete events. See 
    [https://ffmpeg.org/ffmpeg-formats.html](https://ffmpeg.org/ffmpeg-formats.html)
    for more information.  ZoneMinder\'s default is frag_keyframe,empty_moov~~
    ',
  ),
  'OPTIONS_RECORDAUDIO' => array(
    'Help' => '
    Whether to store the audio stream when saving an event.'
    ),
  'OPTIONS_DECODERHWACCELNAME' => array(
    'Help' => '
    This is equivalent to the ffmpeg -hwaccel command line option.  With intel graphics support, use "vaapi".  For NVIDIA cuda support use "cuda". To check for support, run ffmpeg -hwaccels on the command line.'
    ),
  'OPTIONS_DECODERHWACCELDEVICE' => array(
    'Help' => '
    This is equivalent to the ffmpeg -hwaccel_device command line option.  You should only have to specify this if you have multiple GPUs.  A typical value for Intel VAAPI would be /dev/dri/renderD128.'
    ),
    'OPTIONS_RTSPTrans' => array(
      'Help' => '
        This sets the RTSP Transport Protocol for FFmpeg.~~
        TCP - Use TCP (interleaving within the RTSP control channel) as transport protocol.~~
        UDP - Use UDP as transport protocol. Higher resolution cameras have experienced some \'smearing\' while using UDP, if so try TCP~~
        UDP Multicast - Use UDP Multicast as transport protocol~~
        HTTP - Use HTTP tunneling as transport protocol, which is useful for passing proxies.~~
      '
	),
	'OPTIONS_EXIF' => array(
		'Help' => 'Enable this option to embed EXIF data into each jpeg frame.'
	),
	'OPTIONS_MAXFPS' => array(
    'Help' => '
      This field has certain limitations when used for non-local devices.~~
      Failure to adhere to these limitations will cause a delay in live video, irregular frame skipping,
      and missed events~~
      For streaming IP cameras, do not use this field to reduce the frame rate. Set the frame rate in the
      camera, instead. In the past it was advised to set a value higher than the frame rate of the camera
      but this is no longer needed or a good idea.
      Some, mostly older, IP cameras support snapshot mode. In this case ZoneMinder is actively polling the camera
      for new images. In this case, it is safe to use the field.
      '
	),
	'OPTIONS_ALARMMAXFPS' => array(
    'Help' => '
    This field has certain limitations when used for non-local devices.~~
    Failure to adhere to these limitations will cause a delay in live video, irregular frame skipping,
    and missed events~
    This setting allows you to override the Maximum FPS value if this circumstance occurs. As with the Maximum FPS 
    setting, leaving this blank implies no limit.
    '
	),
	'OPTIONS_LINKED_MONITORS' => array(
    'Help' => '
      This field allows you to select other monitors on your system that act as 
      triggers for this monitor. So if you have a camera covering one aspect of 
      your property you can force all cameras to record while that camera 
      detects motion or other events. Click on ‘Select’ to choose linked monitors. 
      Be very careful not to create circular dependencies with this feature 
      because you will have infinitely persisting alarms which is almost 
      certainly not what you want! To unlink monitors you can ctrl-click.
      '
	),
  'OPTIONS_CAPTURING' => array(
    'Help' => 'When to do capturing:~~~~
None: Do not run a process, do not do capturing.  Equivalent to the old Function == None~~~~
Ondemand: A zmc process will run, but will wait for a viewer (live view, thumbnail or rstp server connection) before connecting to the camera.~~~~
Always: A zmc process will run and immediately connect and stay connected.~~~~
',
  ),
  'OPTIONS_RTSPSERVER' => array(
    'Help' => '
     ZM supplies its own RTSP server that can re-stream RTSP or attempt to convert the
     monitor stream into RTSP. This is useful if you want to use the ZM Host machines
     resources instead of having multiple clients pulling from a single camera.~~~~
     NOTE:~~
     Options > Network > MIN_RTSP_PORT is configurable.
     ',
    ),
  'OPTIONS_RTSPSTREAMNAME' => array(
     'Help' => '
     If RTSPServer is enabled, this will be the endpoint it will be available at.
     For example, if MIN_RTSP_PORT=20000 and RTSPStreamName
     is set to "my_camera", access the stream at rtsp://ZM_HOST:20000/my_camera
     ',
    ),
  'OPTIONS_WHATTODISPLAY' => array(
     'Help' => '
     On the Watch, Montage, Event page, you can display either a video stream, or an audio stream visualization, or both a video stream and an audio visualization.~~
     The visualization is drawn by the audioMotion-analyzer library, which is licensed AGPL-3.0-or-later and so is not shipped with ZoneMinder. To display it, install the library as "skins/classic/assets/audioMotion-analyzer/src/audioMotion-analyzer.js" under your web directory, substituting your own skin name for "classic" if you use a different skin.~~
     Download it from one of the following, where X.X.X is the required version:~~
     https://cdn.jsdelivr.net/npm/audiomotion-analyzer@X.X.X/src/audioMotion-analyzer.js~~
     https://github.com/hvianna/audioMotion-analyzer/releases/tag/X.X.X (the file is under src/ in the source tarball)~~
     Do not use the bare https://cdn.jsdelivr.net/npm/audiomotion-analyzer@X.X.X URL: it serves the minified UMD bundle rather than the ES module this path expects.~~
     The required version is reported below this setting, and is set by SUPPORTED_AUDIO_MOTION_ANALYZER_VERSION in skins/classic/js/audioMotionAnalyzer.js.
     ',
    ),
  'OPTIONS_WALL_CLOCK_TIMESTAMPS' => array(
    'Help' => 'Applies to Passthrough recording only (Encode always uses server time). Controls where ZoneMinder gets the timing for each frame: from the camera\'s video stream itself or from the server\'s system clock.~~~~'
            . '- Off (Default - recommended for most cameras): ZoneMinder uses the original timestamps (PTS/DTS) embedded in the stream by the camera. This ensures smooth playback with consistent frame intervals, avoids distortion from network delays, and properly supports B-frames.~~'
            . '- On: ZoneMinder ignores the camera\'s stream timestamps and assigns each frame the server\'s system clock time at the exact moment the packet arrives.~~~~'
            . 'When to enable this option:~~'
            . '- Your camera has buggy firmware that sends broken, jumping, or duplicate timestamps (causing \'non increasing dts\' warnings in logs, dropped recordings, or unplayable files).~~'
            . '- The camera\'s internal clock drifts significantly (e.g., a 10-minute real-time recording plays back as 7 or 13 minutes).~~~~'
            . 'Important caveats when enabled:~~'
            . '- Over unstable networks (such as Wi-Fi or congested links), playback may appear slightly jittery because network packet delays are baked directly into frame timings.~~'
            . '- Not recommended for streams containing B-frames, as presentation timestamps (PTS) are forced equal to decoding timestamps (DTS).'
  ),
  'FUNCTION_ANALYSIS_ENABLED' => array(
    'Help' => '
      When to perform motion detection on the captured video.  
      This setting sets the default state when the process starts up.
      It can then be turned on/off through external triggers zmtrigger zmu or the web ui.
      When not enabled no motion detection or linked monitor checking will be performed and 
      no events will be created.
      '
  ),
  'FUNCTION_DECODING' => array(
    'Help' => '
      When not performing motion detection and using H264Passthrough with no jpegs being saved, we can
      optionally choose to not decode the H264/H265 packets.  This will drastically reduce cpu use.~~~~
Always: every frame will be decoded, live view and thumbnails will be available.~~~~
OnDemand: only do decoding when someone is watching.~~~~
KeyFrames: Only keyframes will be decoded, so viewing frame rate will be very low, depending on the keyframe interval set in the camera.~~~~
None: No frames will be decoded, live view and thumbnails will not be available~~~~
With Analysis Source set to Secondary, motion detection runs on the SourceSecondPath stream and does not need the main stream decoded. Choose On Demand or Keyframes + Ondemand to save the CPU: the main stream is then decoded in full only while someone is watching.~~~~
'
  ),
  'FUNCTION_RTSP2WEB_ENABLED' => array(
    'Help' => '
      Attempt to use RTSP2Web streaming server for h264/h265 live view. Experimental, but allows
      for significantly better performance.'
  ),
  'FUNCTION_RTSP2WEB_TYPE' => array(
    'Help' => '
      RTSP2Web supports MSE (Media Source Extensions), HLS (HTTP Live Streaming), and WebRTC.
      Each has its advantages, with WebRTC probably being the most performant, but also the most picky about codecs.'
  ),
  'FUNCTION_GO2RTC_DISABLE_BACKCHANNEL_FULL' => array(
    'Help' => '
      Enabled by default to prevent compatibility issues with some cameras, particularly Dahua models.~~
      When live viewing through go2rtc is active, these issues may cause ONVIF events (such as motion or sound detection) to stop working and prevent ZoneMinder from recording events.~~~~
      Disable this option if your camera requires RTSP backchannel functionality, or if you need two-way audio (talkback) through go2rtc.~~
      If your camera works correctly with ONVIF events and recording while live viewing is active, you can also disable this option to retain the default backchannel behavior.'
  ),
  'FUNCTION_GO2RTC_DISABLE_BACKCHANNEL_SHORT' => array(
    'Help' => '
      Disable RTSP backchannel to prevent ONVIF event and recording issues with some cameras (particularly Dahua). 
      Disable this option if two-way audio is required or your camera works correctly with backchannel enabled.'
  ),
  'FUNCTION_JANUS_ENABLED' => array(
    'Help' => '
      Attempt to use Janus streaming server for h264/h265 live view. Experimental, but allows
      for significantly better performance.'
  ),
  'FUNCTION_JANUS_AUDIO_ENABLED' => array(
    'Help' => '
      Attempt to enable audio in the Janus stream. Has no effect for cameras without audio support,
      but can prevent a stream playing if your camera sends an audio format unsupported by the browser.'
  ),
  'FUNCTION_JANUS_PROFILE_OVERRIDE' => array(
    'Help' => '
      Manually set a Profile-ID, which can force a browser to try to play a given stream. Try "42e01f"
      for a universally supported value, or leave this blank to use the Profile-ID specified by the source.'
  ),
  'FUNCTION_RESTREAM' => array(
    'Help' => '
      Enable this to use the ZoneMinder RTSP restream as the source for streaming services
      (Janus, Go2RTC, RTSP2Web) instead of the camera directly. Useful if your camera does not
      work with a streaming service directly.'
  ),
  'FUNCTION_JANUS_RTSP_SESSION_TIMEOUT' => array(
    'Help' => '
    Override or set a timeout period in seconds for the RTSP session. Useful if you see a lot of 401
    Unauthorized responses in janus logs. Set to 0 to use the timeout (if sent) from the source.'
  ),
  'ImageBufferCount' => array(
    'Help' => '
    Number of raw images available in /dev/shm. Currently should be set in the 3-5 range.  Used for live viewing.'
  ),
  'MaxImageBufferCount' => array(
    'Help' => '
    Maximum number of video packets that will be held in the packet queue.
    The packetqueue will normally manage itself, keeping Pre Event Count frames or all since last keyframe if using 
    passthrough mode. You can set a maximum to prevent the monitor from consuming too much ram, but your events might
    not have all the frames they should if your keyframe interval is larger than this value.
    You will get errors in your logs about this. So make sure your keyframe interval is low or you have enough ram.
  '
  ),
// Help for soap_wsa issue with chinesse cameras
   'OPTIONS_SOAP_wsa' => array(
    'Help' => '
     Disable it if you receive an error ~~~ Couldnt do Renew Error 12 ActionNotSupported
     <env:Text>The device do NOT support this feature</env:Text> ~~~ when trying to enable/use ONVIF ~~it may
     help to get it to work... it is confirmed to work in some chinese cameras that do not implement ONVIF entirely
    '
   ),
   'OPTIONS_ONVIF_Event_Tags' => array(
    'Help' => '
     Tag events raised by the ONVIF event listener with what the camera detected.~~
     Object detections from the camera become the same tags object detection uses:
     person, vehicle, animal, package, face, and doorbell for a doorbell press.~~
     What a camera calls each object is set in Options, AI Classes, as the class
     Aliases (PeopleDetect and Human are aliases of person). Add the words your
     camera uses there. Saving a class restarts the monitors that tag events.~~
     An alarm that names no object, such as plain motion or tampering, is tagged with
     the name of its topic, for example MotionAlarm.~~
     With this on, the event note just says ONVIF, as the tags say what was detected.
    '
   ),
   'OPTIONS_ONVIF_Alarm_Text' => array(
    'Help' => '
     Text associated with event when alarm is activated.~~
     Several values can be given separated by commas, for example MotionAlarm,DetectedSound.~~
     Some standard values:~~
     - AnalyticsService~~
     - ConfigurationChanged~~
     - Crossed~~
     - DetectedSound~~
     - Face~~
     - FireAlarm~~
     - IPConflict~~
     - Motion~~
     - MotionAlarm (set by default)~~
     - ObjectsInside~~
     - ProfileChanged~~
     - SceneTemperature~~
     - Tamper~~
     For more details, see the instructions for your camera, as well as the specifications at the link:~~https://www.onvif.org/specs/core/ONVIF-Core-Specification.pdf
    '
   ),
  'ZM_OPT_TRAINING' => array(
    'Prompt' => 'Enable custom model training features',
    'Help' => 'Enable annotation tools on the event view for correcting object detection results.~~Corrected annotations are saved in YOLO format for training custom models via pyzm.~~When enabled, an Annotate button appears on the event view toolbar.'
  ),
  'ZM_TRAINING_DATA_DIR' => array(
    'Prompt' => 'Training data directory',
    'Help' => 'Filesystem path where corrected annotation images and YOLO label files are stored.~~The directory will be created automatically if it does not exist.~~Uses Roboflow-compatible YOLO directory layout:~~images/all/ - annotated frame images~~labels/all/ - YOLO format label files~~data.yaml - class definitions'
  ),
  'ZM_TRAINING_DETECT_SCRIPT' => array(
    'Prompt' => 'Object detection script location',
    'Help' => 'Full path to the object detection script (e.g. /var/lib/zmeventnotification/bin/zm_detect.py).~~When set, a Detect button appears in the annotation editor that runs detection on the current frame.~~The script is called as: script -f image -m monitor_id~~Leave empty to disable automatic detection.'
  ),
  'OPTIONS_IMPORTANCE' => array(
    'Help' => 'How much you care about this monitor being available.~~
Normal: problems such as failing to connect to the camera are logged at their usual severity.~~
Less important and Not important: those messages are logged at a lower severity, so a camera that is often switched off or out of range does not fill the log with errors.'
  ),
  'ZM_WEB_HOMEVIEW' => array(
    'Help' => 'The page shown after logging in: the console, events, map, montage, montage review or watch.~~A user\'s own Home View setting overrides this.'
  ),
  'ZM_WEB_NAVBAR_LINKS' => array(
    'Help' => 'Extra links to add to the navigation bar.~~Enter complete HTML a tags separated by commas, for example <a href="https://zoneminder.com">ZoneMinder</a>.'
  ),
  'ZM_OPT_ALS_PORT' => array(
    'Help' => 'The port the alarm server listens on for alarms sent by a camera or other device.'
  ),
  'ZM_OPT_ALS_LOGENTRY' => array(
    'Help' => 'When the alarm server receives a Human Detected alarm, add an entry to the ZoneMinder log.'
  ),
  'ZM_OPT_ALS_ALARM' => array(
    'Help' => 'When the alarm server receives a Human Detected alarm, pass it on to ZoneMinder as an alarm.~~This does not work together with Trigger an event on Human Detected.'
  ),
  'ZM_OPT_ALS_TRIGGEREVENT' => array(
    'Help' => 'When the alarm server receives a Human Detected alarm, trigger an event in ZoneMinder.~~Requires the zmTrigger option to be enabled.'
  ),
  'ZM_TELEMETRY_LAST_UPLOAD' => array(
    'Help' => 'The time of the last telemetry upload, as a Unix timestamp. It is set by ZoneMinder after each upload and cannot be edited.'
  ),
  'MOTION_DETECTION_BACKEND' => array(
    'Help' => 'What compares each frame with the reference image. Vulkan does it on the graphics card, which leaves the CPU free and helps most on high resolution cameras. It works with every kind of zone, check method, filter size, blend rate and analysis image, and gives the same scores as the CPU. If the card cannot be used, motion detection runs on the CPU and the monitor\'s log gives the reason.'
  ),

//    'LANG_DEFAULT' => array(
//        'Prompt' => "This is a new prompt for this option",
//        'Help' => "This is some new help for this option which will be displayed in the window when the ? is clicked"
//    ),
);

?>
