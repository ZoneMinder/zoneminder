<?php
namespace ZM;
require_once('database.php');
require_once('Object.php');
require_once('Control.php');
require_once('Group.php');
require_once('Manufacturer.php');
require_once('Model.php');
require_once('Server.php');
require_once('Storage.php');
require_once('Zone.php');

class Monitor extends ZM_Object {
  protected static $setters = array('User', 'ViewWidth', 'ViewHeight', 'Storage', 'Groups', 'connKey', 'Model', 'Manufacturer');
  private $shm_id = null;
  private $connected = false;
  // The Id each cached Control, Server and Storage object was loaded for, so a
  // later change to ControlId, ServerId or StorageId does not keep serving the old one.
  private $loaded_ids = array();

  // These offsets are the REAL (naturally-aligned) byte offsets of the C++
  // SharedData/TriggerData structs, not the packed-layout ideal implied by the
  // struct's /* +N */ comments. The C++ struct is not packed, so the compiler
  // inserts a 4-byte pad before capture_fps (after state) and another before
  // the startup_time union (after audio_channels); every field from capture_fps
  // onward therefore sits 4 or 8 bytes later than the naive packed offset. With
  // the analysis image ring counters appended, SharedData is 888 bytes and
  // TriggerData starts at 888. The authoritative source is the same alignment
  // computation ZoneMinder::Memory (Memory.pm) performs; a
  // sizeof(SharedData)==888 static_assert in zm_monitor.h guards the layout.
  private $shm_offsets = ['SharedData' => [
    'size'             => [ 'type'=>'uint32', 'offset'=>0, 'size'=>4 ],
    'last_write_index' => [ 'type'=>'int32', 'offset'=>4, 'size'=>4 ],
    'last_read_index'  => [ 'type'=>'int32', 'offset'=>8, 'size'=>4 ],
    'image_count'      => [ 'type'=>'int32', 'offset'=>12, 'size'=>4 ],
    'state'            => [ 'type'=>'uint32', 'offset'=>16, 'size'=>4 ],
    'capture_fps'      => [ 'type'=>'double', 'offset'=>24, 'size'=>8 ],
    'analysis_fps'     => [ 'type'=>'double', 'offset'=>32, 'size'=>8 ],
    'latitude'         => [ 'type'=>'double', 'offset'=>40, 'size'=>8 ],
    'longitude'        => [ 'type'=>'double', 'offset'=>48, 'size'=>8 ],
    'last_event'       => [ 'type'=>'uint64', 'offset'=>56, 'size'=>8 ],
    'action'           => [ 'type'=>'uint32', 'offset'=>64, 'size'=>4 ],
    'brightness'       => [ 'type'=>'int32', 'offset'=>68, 'size'=>4 ],
    'hue'              => [ 'type'=>'int32', 'offset'=>72, 'size'=>4 ],
    'colour'           => [ 'type'=>'int32', 'offset'=>76, 'size'=>4 ],
    'contrast'         => [ 'type'=>'int32', 'offset'=>80, 'size'=>4 ],
    'alarm_x'          => [ 'type'=>'int32', 'offset'=>84, 'size'=>4 ],
    'alarm_y'          => [ 'type'=>'int32', 'offset'=>88, 'size'=>4 ],
    'valid'            => [ 'type'=>'uint8', 'offset'=>92, 'size'=>1 ],
    'capturing'        => [ 'type'=>'uint8', 'offset'=>93, 'size'=>1 ],
    'analysing'        => [ 'type'=>'uint8', 'offset'=>94, 'size'=>1 ],
    'recording'        => [ 'type'=>'uint8', 'offset'=>95, 'size'=>1 ],
    'signal'           => [ 'type'=>'uint8', 'offset'=>96, 'size'=>1 ],
    'format'           => [ 'type'=>'uint8', 'offset'=>97, 'size'=>1 ],
    'audio_level'      => [ 'type'=>'uint8', 'offset'=>98, 'size'=>1 ],
    'audio_alarm'      => [ 'type'=>'uint8', 'offset'=>99, 'size'=>1 ],
    'imagesize'        => [ 'type'=>'uint32', 'offset'=>100, 'size'=>4 ],
    'last_frame_score' => [ 'type'=>'uint32', 'offset'=>104, 'size'=>4 ],
    'audio_frequency'  => [ 'type'=>'uint32', 'offset'=>108, 'size'=>4 ],
    'audio_channels'   => [ 'type'=>'uint32', 'offset'=>112, 'size'=>4 ],
    'startup_time'     => [ 'type'=>'time_t64', 'offset'=>120, 'size'=>8 ],
    'heartbeat_time'   => [ 'type'=>'time_t64', 'offset'=>128, 'size'=>8 ],
    'last_write_time'  => [ 'type'=>'time_t64', 'offset'=>136, 'size'=>8 ],
    'last_read_time'   => [ 'type'=>'time_t64', 'offset'=>144, 'size'=>8 ],
    'last_viewed_time' => [ 'type'=>'time_t64', 'offset'=>152, 'size'=>8 ],
    'last_analysis_viewed_time' => [ 'type'=>'time_t64', 'offset'=>160, 'size'=>8 ],
    'control_state'    => [ 'type'=>'uint8[256]', 'offset'=>168, 'size'=>256 ],
    'alarm_cause'      => [ 'type'=>'int8[256]', 'offset'=>424, 'size'=>256 ],
    'stream_socket_path' => [ 'type'=>'int8[64]', 'offset'=>680, 'size'=>64 ], // was video_fifo; now the media stream socket path
    // The camera's actual size and format, in the first 16 bytes of the retired audio_fifo slot
    'width'            => [ 'type'=>'uint32', 'offset'=>744, 'size'=>4 ],
    'height'           => [ 'type'=>'uint32', 'offset'=>748, 'size'=>4 ],
    'imagePixFormat'   => [ 'type'=>'int32', 'offset'=>752, 'size'=>4 ],
    'reserved3'        => [ 'type'=>'uint32', 'offset'=>756, 'size'=>4 ],
    'reserved_path2'   => [ 'type'=>'int8[48]', 'offset'=>760, 'size'=>48 ],
    'janus_pin'        => [ 'type'=>'int8[64]', 'offset'=>808, 'size'=>64 ],
    // Analysis image ring counters, appended at the end of SharedData followed
    // by 8 bytes of padding (kept for the 16-byte-multiple layout invariant),
    // so SharedData is now 888 bytes and TriggerData starts at 888.
    'last_analysis_index'  => [ 'type'=>'int32', 'offset'=>872, 'size'=>4 ],
    'analysis_image_count' => [ 'type'=>'int32', 'offset'=>876, 'size'=>4 ],
    'audio_level_until' => [ 'type'=>'uint32', 'offset'=>880, 'size'=>4 ],
    'onvif_status' => [ 'type'=>'uint32', 'offset'=>884, 'size'=>4 ], // 0 not in use, 1 not subscribed, 2 subscribed
  ],
  'TriggerData' => [
    'size'     => [ 'type'=>'uint32', 'offset'=>888, 'size'=>4 ],
    'state'    => [ 'type'=>'uint32', 'offset'=>892, 'size'=>4 ],
    'score'    => [ 'type'=>'uint32', 'offset'=>896, 'size'=>4 ],
    'padding'  => [ 'type'=>'uint32', 'offset'=>900, 'size'=>4 ],
    'cause'    => [ 'type'=>'int8[32]', 'offset'=>904, 'size'=>32 ],
    'text'     => [ 'type'=>'int8[256]', 'offset'=>936, 'size'=>256 ],
    'showtext' => [ 'type'=>'int8[256]', 'offset'=>1192, 'size'=>256 ],
    // 1448
  ]
  ];


  protected static $CapturingOptions = null;
  public static function getCapturingOptions() {
    if (!isset($CapturingOptions)) {
      $CapturingOptions = array(
        'None'=>translate('None'),
        'Ondemand'  =>  translate('On Demand'),
        'Always'    =>  translate('Always'),
      );
    }
    return $CapturingOptions;
  }

  protected static $AnalysingOptions = null;
  public static function getAnalysingOptions() {
    if (!isset($AnalysingOptions)) {
      $AnalysingOptions = array(
        'None'   => translate('None'),
        'Always' => translate('Always'),
      );
    }
    return $AnalysingOptions;
  }
  public static function getAnalysingString($option) {
    $options = Monitor::getAnalysingOptions();
    return $options[$option];
  }

  protected static $AnalysisSourceOptions = null;
  public static function getAnalysisSourceOptions() {
    if (!isset($AnalysisSourceOptions)) {
      $AnalysisSourceOptions = array(
        'Primary'   => translate('Primary'),
        'Secondary' => translate('Secondary'),
      );
    }
    return $AnalysisSourceOptions;
  }

  protected static $AnalysisImageOptions = null;
  public static function getAnalysisImageOptions() {
    if (!isset($AnalysisImageOptions)) {
      $AnalysisImageOptions = array(
        'FullColour'   => translate('Full Colour'),
        'YChannel' => translate('Y-Channel (Greyscale)'),
      );
    }
    return $AnalysisImageOptions;
  }

  protected static $RecordingOptions = null;
  public static function getRecordingOptions() {
    if (!isset($RecordingOptions)) {
      $RecordingOptions = array(
        'None'     => translate('None'),
        'OnMotion' => translate('On Motion / Trigger / etc'),
        'Always'   => translate('Always'),
      );
    }
    return $RecordingOptions;
  }

  public static function getRecordingString($option) {
    $options = Monitor::getRecordingOptions();
    return $options[$option];
  }

  protected static $RecordingSourceOptions = null;
  public static function getRecordingSourceOptions() {
    if (!isset($RecordingSourceOptions)) {
      $RecordingSourceOptions = array(
        'Primary'   => translate('Primary'),
        'Secondary' => translate('Secondary'),
        'Both'      => translate('Both'),
      );
    }
    return $RecordingSourceOptions;
  }

  protected static $DecodingOptions = null;
  public static function getDecodingOptions() {
    if (!isset($DecodingOptions)) {
      $DecodingOptions = array(
        'None'      =>  translate('None'),
        'Ondemand'  =>  translate('On Demand'),
        'KeyFrames' =>  translate('KeyFrames Only'),
        'KeyFrames+Ondemand' => translate('Keyframes + Ondemand'),
        'Always'    =>  translate('Always'),
      );
    }
    return $DecodingOptions;
  }

  protected static $Statuses = null;
  public static function getStatuses() {
    if (!isset($Statuses)) {
      $Statuses = array(
        0 => 'Unknown',
        1 => 'Idle',
        2 => 'PreAlarm',
        3 => 'Alarm',
        4 => 'Alert',
      );
    }
    return $Statuses;
  }

  public static function getStateString($option) {
    $statuses = Monitor::getStatuses();
    return $statuses[$option];
  }

  protected static $table = 'Monitors';

  protected static $StreamChannelOptions = null;
  public static function getStreamChannelOptions() {
    if (!isset($StreamChannelOptions)) {
      $StreamChannelOptions = array(
        'Restream' => translate('Restream'),
        'CameraDirectPrimary' => translate('Camera Direct Primary'),
        'CameraDirectSecondary' => translate('Camera Direct Secondary')
      );
    }
    return $StreamChannelOptions;
  }

  protected $defaults = array(
    'Id' => null,
    'Name' => array('type'=>'text','filter_regexp'=>'/[^\w\p{L}\p{M}\p{N}\-\.\(\)\:\/ ]/u', 'default'=>'Monitor'),
    'Deleted' => 0,
    'Notes' => '',
    'ServerId' => 0,
    'StorageId' => 0,
    'ManufacturerId'  => null,
    'ModelId'         => null,
    'Type'      => 'Ffmpeg',
    'DeviceClass' => 'Camera',
    'Capturing' => 'Always',
    'Analysing' => 'Always',
    'Recording' => 'Always',
    'RecordingSource' => 'Primary',
    'AnalysisSource' => 'Primary',
    'AnalysisImage' => 'FullColour',
    'Enabled'   => array('type'=>'boolean','default'=>1),
    'Decoding'  => 'Always',
    'WhatDisplay'   => 'OnlyVideo',
    'RTSP2WebEnabled'   => array('type'=>'integer','default'=>0),
    'DefaultPlayer' => '',
    'StreamChannel'   => 'Restream',
    'Go2RTCEnabled'   => array('type'=>'integer','default'=>0),
    'Go2RTCDisableBackChannel'   => array('type'=>'boolean','default'=>1),
    'CPUAffinity'   => array('type'=>'boolean','default'=>0),
    'JanusEnabled'   => array('type'=>'boolean','default'=>0),
    'JanusAudioEnabled'   => array('type'=>'boolean','default'=>0),
    'Janus_Profile_Override'   => '',
    'Restream'   => array('type'=>'boolean','default'=>0),
    'RTSP_User'           => null,
    'Janus_RTSP_Session_Timeout'  => array('type'=>'integer','default'=>0),
    'LinkedMonitors' => array('type'=>'set', 'default'=>null),
    'Triggers'  =>  array('type'=>'set','default'=>''),
    'EventStartCommand' => '',
    'EventEndCommand' => '',
    'ONVIF_URL' =>  '',
    'ONVIF_Events_Path' =>  '/Events',
    'ONVIF_Username'  =>  '',
    'ONVIF_Password'  =>  '',
    'ONVIF_Options'   =>  '',
    'ONVIF_Alarm_Text'   =>  'MotionAlarm',
    'ONVIF_Event_Listener'  =>  '0',
    'ONVIF_Event_Tags'  =>  array('type'=>'boolean', 'default'=>0),
    'use_Amcrest_API'  =>  '0',
    'Device'  =>  '',
    'Channel' =>  0,
    'Format'  =>  '0',
    'V4LMultiBuffer'  =>  null,
    'V4LCapturesPerFrame' =>  1,
    'Protocol'  =>  null,
    'Method'  =>  '',
    'Host'  =>  null,
    'Port'  =>  '',
    'SubPath' =>  '',
    'Path'  =>  null,
    'SecondPath'  =>  null,
    'Options' =>  null,
    'User'  =>  null,
    'Pass'  =>  null,
    // These are NOT NULL default 0 in the db, but 0 is not a valid value. FIXME
    'Width' => null,
    'Height' => null,
    'Colours' => 4,
    'Palette' =>  '0',
    'Orientation' => 'ROTATE_0',
    'Deinterlacing' =>  0,
    'Decoder'  =>  '',
    'DecoderHWAccelName'  =>  null,
    'DecoderHWAccelDevice'  =>  null,
    'SaveJPEGs' =>  0,
    'VideoWriter' =>  '2',
    'OutputCodecName' =>  'auto',
    'Encoder'     =>  'auto',
    'EncoderHWAccelName'  =>  null,
    'EncoderHWAccelDevice'  =>  null,
    'OutputContainer' => null,
    'EncoderParameters' => '',
    'WallClockTimestamps' => array('type'=>'boolean', 'default'=>0),
    'RecordAudio' =>  array('type'=>'boolean', 'default'=>0),
    'AudioDetection' => array('type'=>'boolean', 'default'=>0),
    'AudioThreshold' => array('type'=>'integer', 'default'=>0),
    'AudioAlarmScore' => array('type'=>'integer', 'default'=>9),
    #'OutputSourceStream'  => 'Primary',
    'Brightness'  =>  -1,
    'Contrast'    =>  -1,
    'Hue'         =>  -1,
    'Colour'      =>  -1,
    'EventPrefix' =>  'Event-',
    'LabelFormat' => '',
    'LabelX'      =>  0,
    'LabelY'      =>  0,
    'LabelSize'   =>  2,
    'ImageBufferCount'  =>  3,
    'MaxImageBufferCount'  =>  121,
    'WarmupCount' =>  0,
    'PreEventCount' =>  5,
    'PostEventCount'  =>  5,
    'StreamReplayBuffer'  => 0,
    'AlarmFrameCount'     =>  1,
    'SectionLength'       =>  600,
    'SectionLengthWarn'   =>  true,
    'MinSectionLength'    =>  10,
    'EventCloseMode'    => 'system',
    'MotionFrameSkip'     =>  0,
    'AnalysisFPSLimit'  =>  [ 'default'=>null, 'initial_default'=>2, 'type'=>'float' ],
    'AnalysisUpdateDelay'  =>  0,
    'MaxFPS' => null,
    'AlarmMaxFPS' => null,
    'FPSReportInterval'  =>  100,
    'RefBlendPerc'        =>  6,
    'AlarmRefBlendPerc'   =>  6,
    'Controllable'        =>  array('type'=>'boolean','default'=>0),
    'ControlId' =>  null,
    'ControlDevice' =>  null,
    'ControlAddress'  =>  null,
    'AutoStopTimeout' => null,
    'TrackMotion'     =>  array('type'=>'boolean','default'=>0),
    'TrackDelay'      =>  null,
    'ReturnLocation'  =>  -1,
    'ReturnDelay'     =>  null,
    'ModectDuringPTZ' =>  array('type'=>'boolean','default'=>0),
    'DefaultRate' =>  100,
    'DefaultScale'  =>  0,
    'SignalCheckPoints' =>  0,
    'SignalCheckColour' =>  '#0000BE',
    'WebColour'   =>  '#ff0000',
    'Exif'    =>  array('type'=>'boolean', 'default'=>0),
    'Sequence'  =>  null,
    'ZoneCount' =>  0,
    'Refresh' => null,
    'DefaultCodec'  => 'auto',
    'GroupIds'    => array('default'=>array(), 'do_not_update'=>1),
    'Latitude'  =>  null,
    'Longitude' =>  null,
    'RTSPServer' => array('type'=>'boolean', 'default'=>0),
    'RTSPStreamName'  => '',
    'SOAP_wsa_compl' => array('type'=>'boolean', 'default'=>0), 
    'Importance'      =>  'Normal',
    'MQTT_Enabled'   => array('type'=>'boolean','default'=>0),
    'MQTT_Subscriptions'  =>  '',
    'StartupDelay' => 0,
    'initial_scale' => array('default'=>100, 'do_not_update'=>1),
  );
  private $status_fields = array(
    'Status'  =>  null,
    'AnalysisFPS' => null,
    'CaptureFPS' => null,
    'CaptureBandwidth' => null,
    'CaptureWidth' => null,
    'CaptureHeight' => null,
    'Capturing' => 0,
    'Analysing' => 0,
    'State'     => 0,
    'LastEventId' =>  null,
    'EventId'     =>  null,
  );
  private $summary_fields = array(
    'TotalEvents' =>  array('type'=>'integer', 'default'=>null, 'do_not_update'=>1),
    'TotalEventDiskSpace' =>  array('type'=>'integer', 'default'=>null, 'do_not_update'=>1),
    'HourEvents' =>  array('type'=>'integer', 'default'=>null, 'do_not_update'=>1),
    'HourEventDiskSpace' =>  array('type'=>'integer', 'default'=>null, 'do_not_update'=>1),
    'DayEvents' =>  array('type'=>'integer', 'default'=>null, 'do_not_update'=>1),
    'DayEventDiskSpace' =>  array('type'=>'integer', 'default'=>null, 'do_not_update'=>1),
    'WeekEvents' =>  array('type'=>'integer', 'default'=>null, 'do_not_update'=>1),
    'WeekEventDiskSpace' =>  array('type'=>'integer', 'default'=>null, 'do_not_update'=>1),
    'MonthEvents' =>  array('type'=>'integer', 'default'=>null, 'do_not_update'=>1),
    'MonthEventDiskSpace' =>  array('type'=>'integer', 'default'=>null, 'do_not_update'=>1),
    'ArchivedEvents' =>  array('type'=>'integer', 'default'=>null, 'do_not_update'=>1),
    'ArchivedEventDiskSpace' =>  array('type'=>'integer', 'default'=>null, 'do_not_update'=>1),
  );

  public $Id;

  public function getDefaults() {
    return $this->defaults;
  }

  public function save($data = null) {
    if ($data) $this->set($data);
    if ($this->Manufacturer() and $this->Manufacturer()->Name() and ! $this->Manufacturer->Id()) {
      if ($this->Manufacturer()->save()) {
        $this->ManufacturerId = $this->Manufacturer()->Id();
      }
    }
    if ($this->Model() and $this->Model()->Name() and ! $this->Model->Id()) {
      if ($this->Model()->save(['ManufacturerId'=>$this->ManufacturerId])) {
        $this->ModelId = $this->Model()->Id();
      }
    }
    return parent::save();
  }

  // janus_pin is a NUL terminated string in a 64 byte SharedData field
  public static function decodeJanusPin($raw) {
    if (!is_string($raw)) return '';
    $nul = strpos($raw, "\0");
    return ($nul === false) ? $raw : substr($raw, 0, $nul);
  }

  // The rule zmu --janus-pin applied (ValidateAccess): Stream view and access to the monitor
  public function mayReadJanusPin() {
    return canView('Stream', $this->{'Id'});
  }

  public function Janus_Pin() {
    if (!$this->{'JanusEnabled'}) return '';

    if ((!defined('ZM_SERVER_ID')) or ( property_exists($this, 'ServerId') and (ZM_SERVER_ID==$this->{'ServerId'}) )) {
      // null when there is no pin, as from zmu printing nothing
      if (!$this->mayReadJanusPin() or !$this->connect()) return null;
      $pin = self::decodeJanusPin($this->shared_read('SharedData', 'janus_pin'));
      return ($pin === '') ? null : $pin;
    } else if ($this->ServerId()) {
      $result = $this->Server()->SendToApi('/monitors/'.$this->{'Id'}.'.json');
      $json = json_decode($result, true);
      return ((isset($json['monitor']) and isset($json['monitor']['Monitor']) and isset($json['monitor']['Monitor']['Janus_Pin'])) ? $json['monitor']['Monitor']['Janus_Pin'] : '');
    } else {
      Error('Server not assigned to Monitor in a multi-server setup. Please assign a server to the Monitor.');
    }
  }

  // Forget a cached related object when the Id it was loaded for no longer matches.
  private function dropStale($name, $id) {
    if (array_key_exists($name, $this->loaded_ids) and ($this->loaded_ids[$name] != $id)) {
      unset($this->{$name});
    }
    $this->loaded_ids[$name] = $id;
  }

  public function Control() {
    $this->dropStale('Control', $this->ControlId());
    if (!property_exists($this, 'Control')) {
      if ($this->ControlId())
        $this->{'Control'} = Control::find_one(array('Id'=>$this->{'ControlId'}));

      if (!(property_exists($this, 'Control') and $this->{'Control'}))
        $this->{'Control'} = new Control();
    }
    return $this->{'Control'};
  }

  public function Server() {
    $this->dropStale('Server', $this->ServerId());
    if (!property_exists($this, 'Server')) {
      if ($this->ServerId()) {
        $this->{'Server'} = Server::find_one(array('Id'=>$this->{'ServerId'}));
        if (!$this->{'Server'}) {
          $this->{'Server'} = new Server();
        }
      }
      if (!property_exists($this, 'Server')) {
        $this->{'Server'} = new Server();
      }
    }
    return $this->{'Server'};
  }

  public function Path($new=null) {
    // set the new value if requested
    if ($new !== null) {
      $this->{'Path'} = $new;
    }
    // empty value or old auth values terminate
    if (!isset($this->{'Path'}) or ($this->{'Path'}==''))
      return '';

    // extract the authentication part from the path given
    $authEnd = null;
    $values = extract_auth_values_from_url($this->{'Path'}, $authEnd);

    // If no values for User and Pass fields are present then terminate
    if (count($values) !== 2) {
      return $this->{'Path'};
    }

    $old_us = isset($this->{'User'}) ? $this->{'User'} : '';
    $old_ps = isset($this->{'Pass'}) ? $this->{'Pass'} : '';
    $us = $values[0];
    $ps = $values[1];

    // Update the auth fields if they were empty and remove them from the path
    // or if they are equal between the path and field
    if ( (!$old_us && !$old_ps) || ($us == $old_us && $ps == $old_ps) ) {
      // Cut the credentials out by position: $us and $ps are URL-decoded, so they do not match a percent-encoded password in the path.
      $authStart = strpos($this->{'Path'}, '://') + 3;
      $this->{'Path'} = substr($this->{'Path'}, 0, $authStart) . substr($this->{'Path'}, $authEnd + 1);
      $this->{'User'} = $us;
      $this->{'Pass'} = $ps;
    }
    return $this->{'Path'};
  }

  public function User($new=null) {
    if ($new !== null) {
      // no url check if the update has different value
      $this->{'User'} = $new;
    }

    if (isset($this->{'User'}) and $this->{'User'} != '')
      return $this->{'User'};

    // Only try to update from path if the field is empty
    $values = extract_auth_values_from_url($this->Path());
    $this->{'User'} = count($values) == 2 ? $values[0] : '';
    return $this->{'User'};
  }

  public function Pass($new=null) {
    if ($new !== null) {
      // no url check if the update has different value
      $this->{'Pass'} = $new;
    }

    if (isset($this->{'Pass'}) and $this->{'Pass'} != '')
      return $this->{'Pass'};

    // Only try to update from path if the field is empty
    $values = extract_auth_values_from_url($this->Path());
    $this->{'Pass'} = count($values) == 2 ? $values[1] : '';
    return $this->{'Pass'};
  }

  public function __call($fn, array $args) {
    if (count($args)) {
      if (is_array($this->defaults[$fn]) and isset($this->defaults[$fn]['type']) and $this->defaults[$fn]['type'] == 'set') {
        $this->{$fn} = is_array($args[0]) ? implode(',', $args[0]) : $args[0];
      } else {
        $this->{$fn} = $args[0];
      }
    }
    if (property_exists($this, $fn)) {
      return $this->{$fn};
    } else if (array_key_exists($fn, $this->defaults)) {
      if ( is_array($this->defaults[$fn]) ) {
        return $this->defaults[$fn]['default'];
      }
      return $this->defaults[$fn];
    } else if (array_key_exists($fn, $this->status_fields)) {
      if ($this->Id()) {
        $row = $this->Monitor_Status();
        if ($row) return $row[$fn];
      } # end if this->Id
      return null;
    } else if (array_key_exists($fn, $this->summary_fields)) {
      $sql = 'SELECT * FROM `Event_Summaries` WHERE `MonitorId`=?';
      $row = dbFetchOne($sql, NULL, array($this->{'Id'}));
      if (!$row) {
        Warning('Unable to load Event Summary record for Id='.$this->{'Id'}.' using '.$sql);
        return null;
      } else {
        foreach ($row as $k => $v) {
          $this->{$k} = $v;
        }
      }
      return $this->{$fn};
    } else {
      $backTrace = debug_backtrace();
      $file = $backTrace[1]['file'];
      $line = $backTrace[1]['line'];
      Warning("Unknown function call Monitor->$fn from $file:$line");
    }
  }

  public function Monitor_Status() {
    if (!property_exists($this, 'Monitor_Status')) {
      $sql = 'SELECT * FROM `Monitor_Status` WHERE `MonitorId`=?';
      $row = $this->{'Monitor_Status'} = dbFetchOne($sql, NULL, array($this->{'Id'}));
      if (!$row) Debug('Unable to load Monitor status record for Id='.$this->{'Id'}.' using '.$sql);
    }
    return $this->{'Monitor_Status'};
  }

  public function getStreamSrc($args, $querySep='&amp;') {
    $streamSrc = $this->Server()->UrlToZMS(ZM_MIN_STREAMING_PORT ? ZM_MIN_STREAMING_PORT+$this->{'Id'} : null);

    $args['monitor'] = $this->{'Id'};

    if (ZM_OPT_USE_AUTH) {
      if (ZM_AUTH_RELAY == 'hashed') {
        $args['auth'] = generateAuthHash(ZM_AUTH_HASH_IPS);
        // Include username so zms can filter by indexed Username column
        // instead of iterating all users to validate the auth hash
        if (!empty($_SESSION['username'])) $args['user'] = $_SESSION['username'];
      } elseif ( ZM_AUTH_RELAY == 'plain' ) {
        $args['user'] = isset($_SESSION['username']) ? $_SESSION['username'] : '';
        $args['pass'] = isset($_SESSION['password']) ? $_SESSION['password'] : '';
      } elseif ( ZM_AUTH_RELAY == 'none' ) {
        $args['user'] = $_SESSION['username'] ?? '';
      }
    }
    if (ZM_RAND_STREAM) {
      $args['rand'] = time();
    }

    # zms doesn't support width & height, so if no scale is set, default it
    if (!isset($args['scale'])) {
      if (isset($args['width']) and intval($args['width']) and $this->ViewWidth() > 0) {
        $args['scale'] = intval((100*intval($args['width']))/$this->ViewWidth());
      } else if (isset($args['height']) and intval($args['height']) and $this->ViewHeight() > 0) {
        $args['scale'] = intval((100*intval($args['height']))/$this->ViewHeight());
      }
    }
    if ($args['scale'] <= 0) {
      $args['scale'] = 100;
    }
    if (isset($args['width']))
      unset($args['width']);
    if (isset($args['height']))
      unset($args['height']);

    unset($args['state']);
    unset($args['zones']);

    $streamSrc .= '?'.http_build_query($args, '', $querySep);
    $this->streamSrc = $streamSrc;
    return $streamSrc;
  } // end function getStreamSrc

	public function isPortrait() {
		return $this->ViewWidth() > $this->ViewHeight();
	}
	public function isLandscape() {
		return $this->ViewWidth() < $this->ViewHeight();
	}

  public function ViewWidth($new = null) {
    if ($new)
      $this->{'Width'} = $new;

    $field = ( $this->Orientation() == 'ROTATE_90' or $this->Orientation() == 'ROTATE_270' ) ? 'Height' : 'Width';
    $val = property_exists($this, $field) ? $this->{$field} : $this->defaults[$field];
    if ($val) return $val;
    // Phase 2 auto-detect: Monitors.Width/Height are 0. Fall back to
    // what zmc published into Monitor_Status.CaptureWidth/Height after
    // the camera opened. Those values are already post-rotation (zmc
    // applied the orientation swap before writing) so we return them
    // straight without the swap above.
    $status = $this->Monitor_Status();
    if ($status && !empty($status['CaptureWidth'])) return intval($status['CaptureWidth']);
    return 0;
  } // end function ViewWidth

  public function ViewHeight($new=null) {
    if ($new)
      $this->{'Height'} = $new;

    $field = ( $this->Orientation() == 'ROTATE_90' or $this->Orientation() == 'ROTATE_270' ) ?  'Width' : 'Height';
    $val = property_exists($this, $field) ? $this->{$field} : $this->defaults[$field];
    if ($val) return $val;
    $status = $this->Monitor_Status();
    if ($status && !empty($status['CaptureHeight'])) return intval($status['CaptureHeight']);
    return 0;
  } // end function ViewHeight

  public function SignalCheckColour($new=null) {
    $field = 'SignalCheckColour';
    if ($new) {
      $this->{$field} = $new;
    }

    // Validate that it's a valid colour (we seem to allow color names, not just hex).
    // This also helps prevent XSS.
    if (property_exists($this, $field) && preg_match('/^[#0-9a-zA-Z]+$/', $this->{$field})) {
      return $this->{$field};
    }
    return $this->defaults[$field];
  } // end function SignalCheckColour

  public static function find($parameters = array(), $options = array()) {
    return ZM_Object::_find(self::class, $parameters, $options);
  }

  public static function find_one($parameters = array(), $options = array()) {
    return ZM_Object::_find_one(self::class, $parameters, $options);
  }

  function zmcControl($mode=false) {
    if (!(property_exists($this,'Id') and $this->{'Id'})) {
      Warning('Attempt to control a monitor with no Id');
      return;
    }
    if ($mode != 'stop' and $this->Deleted()) {
      Warning('Attempt to control deleted monitor '.$this->{'Id'});
      return;
    }
    if ((!defined('ZM_SERVER_ID')) or ( property_exists($this, 'ServerId') and (ZM_SERVER_ID==$this->{'ServerId'}) )) {
      if ($this->Type() == 'Local') {
        $zmcArgs = '-d '.escapeshellarg($this->{'Device'});
      } else {
        $zmcArgs = '-m '.escapeshellarg($this->{'Id'});
      }

      if ($mode == 'stop') {
        daemonControl('stop', 'zmc', $zmcArgs);
      } else if ($mode == 'reload') {
        daemonControl('reload', 'zmc', $zmcArgs);
      } else {
        if ($mode == 'restart') {
          daemonControl('stop', 'zmc', $zmcArgs);
        }
        if ($this->Capturing() != 'None') {
          daemonControl('start', 'zmc', $zmcArgs);
        }
      }
    } else if ($this->ServerId()) {
      $result = $this->Server()->SendToApi('/monitors/daemonControl/'.$this->{'Id'}.'/'.$mode.'/zmc.json');
    } else {
      Error('Server not assigned to Monitor '.$this->{'Id'}.' in a multi-server setup. Please assign a server to the Monitor.');
    }
  } // end function zmcControl

  // zmtrack.pl aims the camera at motion. zmpkg.pl starts it only for a
  // controllable monitor that is capturing, analysing and has TrackMotion set,
  // so start under those same conditions and stop otherwise.
  public function zmtrackControl($mode=false) {
    if (!(property_exists($this,'Id') and $this->{'Id'})) {
      Warning('Attempt to control a monitor with no Id');
      return;
    }
    if (($mode != 'stop') and (
        (!defined('ZM_OPT_CONTROL') or !ZM_OPT_CONTROL)
        or ($this->Type() == 'WebSite')
        or ($this->Capturing() == 'None')
        or !$this->Controllable()
        or !$this->TrackMotion()
        or ($this->Analysing() == 'None'))) {
      $mode = 'stop';
    }
    if ((!defined('ZM_SERVER_ID')) or ( property_exists($this, 'ServerId') and (ZM_SERVER_ID==$this->{'ServerId'}) )) {
      // Most monitors do not track motion, so zmdc.pl would log "Can't find
      // process" on every save/delete if we asked it to stop something that was
      // never started. Only stop a local zmtrack.pl that is actually running.
      if (($mode == 'stop') and !daemonStatus('zmtrack.pl', '-m '.$this->{'Id'})) {
        return;
      }
      daemonControl($mode, 'zmtrack.pl', '-m '.$this->{'Id'});
    } else if ($this->ServerId()) {
      $result = $this->Server()->SendToApi('/monitors/daemonControl/'.$this->{'Id'}.'/'.$mode.'/zmtrack.pl.json');
    } else {
      Error('Server not assigned to Monitor '.$this->{'Id'}.' in a multi-server setup. Please assign a server to the Monitor.');
    }
  } // end function zmtrackControl

  public function GroupIds($new='') {
    if ($new != '') {
      if (!is_array($new)) {
        $this->{'GroupIds'} = array($new);
      } else {
        $this->{'GroupIds'} = $new;
      }
    }

    if (!property_exists($this, 'GroupIds')) {
      if ($this->Id()) {
        $this->{'GroupIds'} = dbFetchAll('SELECT `GroupId` FROM `Groups_Monitors` WHERE `MonitorId`=?', 'GroupId', [$this->Id()]);
        if (!$this->{'GroupIds'})
          $this->{'GroupIds'} = array();
      } else {
        $this->{'GroupIds'} = array();
      }
    }
    return $this->{'GroupIds'};
  }

  public function delete() {
    if ($this->Type() != 'WebSite') {
      $this->zmcControl('stop');
      if ($this->Controllable()) {
        $this->sendControlCommand('stop');
      }
      $this->zmtrackControl('stop');
    }
    // Hand back whether it actually saved. This is a soft delete, so a failing
    // UPDATE (an out of range Importance, for one) leaves the monitor in place,
    // and the caller has no other way to notice. See #4215. A crontab that
    // cannot be rebuilt does not undo the delete, so it is only recorded in
    // get_last_error() for the caller to show.
    $saved = $this->save(['Deleted'=>true]);
    if ($saved) {
      require_once('CronTab.php');
      if (cronRebuild() === false) {
        $this->_last_error = 'The monitor was deleted, but the crontab could not be updated.';
        Error('Monitor '.$this->{'Id'}.': '.$this->_last_error);
      }
    }
    return $saved;
  }
  public function destroy() {
    if (!$this->{'Id'}) {
      Warning('Attempt to destroy a monitor without id.');
      return;
    }
    $this->zmcControl('stop');
    if ($this->Controllable()) {
      $this->sendControlCommand('stop');
    }
    $this->zmtrackControl('stop');

    // With lots of events this step may well time out before completing, in
    // which case zmaudit will still tidy up
    $markEids = dbFetchAll('SELECT Id FROM Events WHERE MonitorId=?', 'Id', array($this->{'Id'}));
    foreach ($markEids as $markEid)
      deleteEvent($markEid);

    if ($this->{'Name'})
      deletePath(ZM_DIR_EVENTS.'/'.basename($this->{'Name'}));
    deletePath(ZM_DIR_EVENTS.'/'.$this->{'Id'});
    $Storage = $this->Storage();
    if ($Storage->Path() != ZM_DIR_EVENTS) {
      if ($this->{'Name'})
        deletePath($Storage->Path().'/'.basename($this->{'Name'}));
      deletePath($Storage->Path().'/'.$this->{'Id'});
    }

    // This is the important stuff
    dbQuery('DELETE FROM Zones WHERE MonitorId = ?', array($this->{'Id'}));
    dbQuery('DELETE FROM MonitorActions WHERE MonitorId=? OR TargetMonitorId=?', array($this->{'Id'}, $this->{'Id'}));
    if ( ZM_OPT_X10 )
      dbQuery('DELETE FROM TriggersX10 WHERE MonitorId=?', array($this->{'Id'}));
    dbQuery('DELETE FROM Monitor_Status WHERE MonitorId = ?', array($this->{'Id'}));
    dbQuery('DELETE FROM Event_Summaries WHERE MonitorId = ?', array($this->{'Id'}));
    dbQuery('DELETE FROM Monitors WHERE Id = ?', array($this->{'Id'}));
    require_once('CronTab.php');
    if (cronRebuild() === false) {
      $this->_last_error = 'The monitor was destroyed, but the crontab could not be updated.';
      Error('Monitor '.$this->{'Id'}.': '.$this->_last_error);
      return false;
    }
    return true;
  } // end function destroy

  public function Storage($new = null) {
    if ($new) {
      $this->{'Storage'} = $new;
      $this->loaded_ids['Storage'] = $this->{'StorageId'} ?? null;
    }
    $this->dropStale('Storage', $this->{'StorageId'} ?? null);
    if (!(property_exists($this, 'Storage') and $this->{'Storage'})) {
      $this->{'Storage'} = isset($this->{'StorageId'}) ?
        Storage::find_one(array('Id'=>$this->{'StorageId'})) :
          new Storage(NULL);
      if (!$this->{'Storage'})
        $this->{'Storage'} = new Storage(NULL);
    }
    return $this->{'Storage'};
  }

  public function Source( ) {
    $source = '';
    if ($this->{'Type'} == 'Local') {
      $source = $this->{'Device'}.' ('.$this->{'Channel'}.')';
    } else if ($this->{'Type'} == 'Remote') {
      $source = preg_replace('/^.*@/', '', $this->{'Host'});
      if ($this->{'Port'} != '80' and $this->{'Port'} != '554') {
        $source .= ':'.$this->{'Port'};
      }
    } else if ($this->{'Type'} == 'VNC') {
      $source = preg_replace( '/^.*@/', '', $this->{'Host'} );
      if ($this->{'Port'} != '5900') {
        $source .= ':'.$this->{'Port'};
      }
    } else if ($this->{'Type'} == 'File' || $this->{'Type'} == 'cURL') {
      $source = preg_replace('/^.*\//', '', (string)$this->{'Path'});
    } else if ($this->{'Type'} == 'Ffmpeg' || $this->{'Type'} == 'WebSite') {
      if ($this->{'Path'}) {
        $url_parts = parse_url($this->{'Path'});
        if (ZM_WEB_FILTER_SOURCE == 'Hostname') {
          # Filter out everything but the hostname
          if (isset($url_parts['host'])) {
            $source = $url_parts['host'];
          } else {
            $source = $this->{'Path'};
          }
        } else if (ZM_WEB_FILTER_SOURCE == 'NoCredentials') {
          # Filter out sensitive and common items
          unset($url_parts['user']);
          unset($url_parts['pass']);
          #unset($url_parts['scheme']);
          unset($url_parts['query']);
          #unset($url_parts['path']);
          if (isset($url_parts['port']) and ($url_parts['port'] == '80' or $url_parts['port'] == '554'))
            unset($url_parts['port']);
          $source = unparse_url($url_parts);
        } else { # Don't filter anything
          $source = $this->{'Path'};
        }
      } # end if Path
    }
    if ($source == '') {
      $source = 'Monitor ' . $this->{'Id'};
    }
    return $source;
  } // end function Source

  public function UrlToZMS($port=null) {
    return $this->Server()->UrlToZMS($port).'?monitor='.$this->Id();
  }

  public function UrlToIndex($port=null) {
    return $this->Server()->UrlToIndex($port);
  }

  public function sendControlCommand($command) {
    // command is generally a command option list like --command=blah but might be just the word quit

    $options = array();
    # Convert from a command line params to an option array
    foreach (explode(' ', $command) as $option) {
      if (preg_match('/--([^=]+)(?:=(.+))?/', $option, $matches)) {
        $options[$matches[1]] = isset($matches[2]) ? $matches[2] : 1;
      } else if ($option != '' and $option != 'quit' and $option != 'start' and $option != 'stop') {
        Warning("Ignored command for zmcontrol $option in $command");
      }
    }
    if (!count($options)) {
      if ($command == 'quit' or $command == 'start' or $command == 'stop') {
        # These are special as we now run zmcontrol as a daemon through zmdc.
        $status = daemonStatus('zmcontrol.pl', array('--id', $this->{'Id'}));
        Debug("Current status $status");
        if ($status or ((!defined('ZM_SERVER_ID')) or (property_exists($this, 'ServerId') and (ZM_SERVER_ID==$this->{'ServerId'})))) {
          daemonControl($command, 'zmcontrol.pl', '--id '.$this->{'Id'});
          return;
        }
        $options['command'] = $command;
      } else {
        Warning('No commands to send to zmcontrol from '.$command);
        return false;
      }
    }

    if ((!defined('ZM_SERVER_ID')) or (property_exists($this, 'ServerId') and (ZM_SERVER_ID==$this->{'ServerId'}))) {
      # Local
      Debug('Trying to send options ' . print_r($options, true));

      $optionString = jsonEncode($options);
      Debug('Trying to send options '.$optionString);
      // Either connects to running zmcontrol.pl or runs zmcontrol.pl to send the command.
      $socket = socket_create(AF_UNIX, SOCK_STREAM, 0);
      if ($socket < 0) {
        Error('socket_create() failed: '.socket_strerror($socket));
        return false;
      }
      $sockFile = ZM_PATH_SOCKS.'/zmcontrol-'.$this->{'Id'}.'.sock';
      if (@socket_connect($socket, $sockFile)) {
        if (!socket_write($socket, $optionString)) {
          Error('Can\'t write to control socket: '.socket_strerror(socket_last_error($socket)));
          socket_close($socket);
          return false;
        }
      } else if ($command != 'quit') {
        $command = ZM_PATH_BIN.'/zmcontrol.pl '.$command.' --id '.$this->{'Id'};

        // Can't connect so use script
        exec(escapeshellcmd($command), $output, $rc);
        if ($rc != 0) {
          socket_close($socket);
          Error('zmcontrol.pl exited with status '.$rc.' for command: '.$command);
          return false;
        }
      }
      socket_close($socket);
    } else if ($this->ServerId()) {
      # The API only starts and stops zmcontrol.pl there; a camera command has to
      # go to that server's web request (ajax/control.php forwards those).
      if (!in_array($command, array('quit', 'start', 'stop'))) {
        Error('Control command for monitor '.$this->{'Id'}.' not sent: it is recorded by server '.$this->{'ServerId'});
        return false;
      }
      $result = $this->Server()->SendToApi('/monitors/daemonControl/'.$this->{'Id'}.'/'.$command.'/zmcontrol.pl.json');
      return $result;
    } else {
      Error('Server not assigned to Monitor in a multi-server setup. Please assign a server to the Monitor.');
      return false;
    } // end if we are on the recording server
    return true;
  } // end function sendControlCommand($mid, $command)

  // Send an opt-in query command to the local zmcontrol daemon and return the
  // decoded 'result' it writes back (e.g. a light status). Returns null if no
  // running daemon, a remote server, or no reply. Fire-and-forget commands are
  // unaffected; only this path sets wants_response so zmcontrol replies.
  public function sendControlCommandWithResponse($command) {
    $options = array();
    foreach (explode(' ', $command) as $option) {
      if (preg_match('/--([^=]+)(?:=(.+))?/', $option, $matches)) {
        $options[$matches[1]] = isset($matches[2]) ? $matches[2] : 1;
      }
    }
    if (!count($options))
      return null;
    $options['wants_response'] = 1;

    # Live status is only available from the local recording server's daemon.
    if (defined('ZM_SERVER_ID') and property_exists($this, 'ServerId') and ZM_SERVER_ID != $this->{'ServerId'})
      return null;

    $sockFile = ZM_PATH_SOCKS.'/zmcontrol-'.$this->{'Id'}.'.sock';
    $socket = socket_create(AF_UNIX, SOCK_STREAM, 0);
    if ($socket < 0) {
      Error('socket_create() failed: '.socket_strerror($socket));
      return null;
    }
    if (!@socket_connect($socket, $sockFile)) {
      # No running control daemon to answer.
      socket_close($socket);
      return null;
    }
    socket_set_option($socket, SOL_SOCKET, SO_RCVTIMEO, array('sec'=>5, 'usec'=>0));
    if (!socket_write($socket, jsonEncode($options))) {
      Error('Cannot write to control socket: '.socket_strerror(socket_last_error($socket)));
      socket_close($socket);
      return null;
    }
    # Signal end-of-write so zmcontrol's readline completes, but keep reading.
    socket_shutdown($socket, 1);
    $response = '';
    while (($chunk = @socket_read($socket, 4096)) !== false and $chunk !== '') {
      $response .= $chunk;
    }
    socket_close($socket);
    if ($response === '')
      return null;
    $decoded = json_decode($response, true);
    return (is_array($decoded) and array_key_exists('result', $decoded)) ? $decoded['result'] : null;
  } // end function sendControlCommandWithResponse($command)

  function Groups($new='') {
    if ($new != '')
      $this->Groups = $new;
    if (!property_exists($this, 'Groups')) {
      $this->Groups = Group::find(array('Id'=>$this->GroupIds()));
    }
    return $this->Groups;
  }

  function connKey($new='') {
    if ($new)
      $this->connKey = $new;
    if (!isset($this->connKey)) {
      if (!empty($GLOBALS['connkey'])) {
        $this->connKey = $GLOBALS['connkey'];
      } else {
        $this->connKey = generateConnKey();
      }
    }
    return $this->connKey;
  }

  // Fields whose value zmc runs as a command. Setting one is equivalent to shell access
  // on the server, so it needs System=Edit, not just edit on this monitor, the same rule
  // Filter::canEdit() applies to AutoExecuteCmd. refs GHSA-vcrj-35c6-g97c
  public static $commandFields = array('EventStartCommand', 'EventEndCommand');

  // The command fields $data would change on this monitor that the user may not set.
  // Submitting the current value is not a change, since the monitor form always posts it.
  public function commandFieldChangesNotAllowed($data, $u=null) {
    global $user;
    if (!$u) $u = $user;
    if (!$u or $u->canEdit('System')) return array();
    $refused = array();
    foreach (self::$commandFields as $field) {
      if (!array_key_exists($field, $data)) continue;
      if ((string)$data[$field] !== (string)$this->{$field}()) $refused[] = $field;
    }
    return $refused;
  }

  function canEdit($u=null) {
    global $user;
    if ($u===null or $u->Id() == $user->Id())
      return editableMonitor($this->{'Id'});

    $monitor_permission = $u->Monitor_Permission($this->{'Id'});
    if ($monitor_permission and
      ($monitor_permission->Permission() == 'None' or $monitor_permission->Permission() == 'View')) {
      Debug("Can't edit monitor ".$this->{'Id'}." because of monitor permission ".$monitor_permission->Permission());
      return false;
    }

    $group_permissions = $u->Group_Permissions();

    # If denied in any group, then can't edit it.
    $group_edit = false;
    foreach ($group_permissions as $permission) {
      $value = $permission->MonitorPermission($this->{'Id'});
      if ($value == 'None') {
        Debug("Can't edit monitor ".$this->{'Id'}.' because of group '.$permission->Group()->Name().' '.$value);
        return false;
      }
      if ($value == 'Edit') $group_edit = true;
    }
    if ($group_edit) return true;
    return ($u['Monitors'] == 'Edit' || $u['Monitors'] == 'Create');
  }

  function canView($u=null) {
    global $user;
    if (($u === null) or ($u->Id() == $user->Id()))
      return visibleMonitor($this->Id());

    $monitor_permission = $u->Monitor_Permission($this->{'Id'});
    if ($monitor_permission and ($monitor_permission->Permission() == 'None')) {
      Debug('Can\'t view monitor '.$this->{'Id'}.' because of monitor permission '.$monitor_permission->Permission());
      return false;
    }
    # The user's own View or Edit on this monitor decides before groups and role, as visibleMonitor() does.
    if ($monitor_permission and in_array($monitor_permission->Permission(), array('View', 'Edit'))) return true;

    $group_permissions = $u->Group_Permissions();

    # If denied view in any group, then can't view it.
    $group_permission_value = 'Inherit';
    foreach ($group_permissions as $permission) {
      $value = $permission->MonitorPermission($this->Id());
      if ($value == 'None') {
        Debug('Can\'t view monitor '.$this->{'Id'}.' because of group '.$permission->Group()->Name().' '.$permission->Permission());
        return false;
      }
      if ($value == 'Edit' or $value == 'View') {
        $group_permission_value = $value;
      }
    }
    if ($group_permission_value != 'Inherit') return true;

    # Check role permissions if user has a role
    $role = $u->Role();
    if ($role) {
      $role_monitor_permissions = $role->Monitor_Permissions();
      foreach ($role_monitor_permissions as $rmp) {
        if ($rmp->MonitorId() == $this->Id()) {
          $permission = $rmp->Permission();
          if ($permission != 'Inherit') {
            return ($permission != 'None');
          }
        }
      }

      $role_group_permissions = $role->Group_Permissions();
      $role_group_permission_value = 'Inherit';
      foreach ($role_group_permissions as $permission) {
        $value = $permission->MonitorPermission($this->Id());
        if ($value == 'None') {
          Debug('Can\'t view monitor '.$this->{'Id'}.' because of role group '.$permission->Group()->Name().' '.$permission->Permission());
          return false;
        }
        if ($value == 'Edit' or $value == 'View') {
          $role_group_permission_value = $value;
        }
      }
      if ($role_group_permission_value != 'Inherit') return true;

      if ($u->Monitors() == 'None' and $role->Monitors() != 'None') {
        return true;
      }
    }

    return ($u->Monitors() != 'None');
  } # end function canView

  function AlarmCommand($cmd) {
    if ((!defined('ZM_SERVER_ID')) or (property_exists($this, 'ServerId') and (ZM_SERVER_ID==$this->{'ServerId'}))) {
      switch ($cmd) {
      case 'on' : $cmd = ' -a'; break;
      case 'off': $cmd = ' -c'; break;
      case 'disable': $cmd = ' -n'; break;
      case 'status': $cmd = ' -s'; break;
      default:
        Warning("Invalid command $cmd in AlarmCommand");
        return false;
      }

      $cmd = getZmuCommand($cmd.' -m '.validCardinal($this->{'Id'}));
      $output = shell_exec($cmd);
      Debug("Running $cmd output: $output");
      return $output;
    }
    
    if ($this->ServerId()) {
      $result = $this->Server()->SendToApi('/monitors/alarm/id:'.$this->{'Id'}.'/command:'.$cmd.'.json');

      if ($result === FALSE) { /* Handle error */
        Error('Error sending alarm command '.$cmd.' for monitor '.$this->{'Id'}.' to server '.$this->{'ServerId'});
        return false;
      }
      $json = json_decode($result, true);
      return $json['status'];
    } // end if we are on the recording server
    Error('Server not assigned to Monitor in a multi-server setup. Please assign a server to the Monitor.');
    return false;
  }

  function TriggerOn() {
    $output = $this->AlarmCommand('on');
    if ($output and preg_match('/Alarmed event id: (\d+)$/', $output, $matches)) {
      return $matches[1];
    }
    Warning('No event returned from TriggerOn');
  }
  function TriggerOff() {
    $output = $this->AlarmCommand('off');
  }
  function DisableAlarms() {
    $output = $this->AlarmCommand('disable');
  }
  function Model($new=-1) {
    if ($new != -1) {
      Debug("New model $new");
      $model = Model::find_one(['Name'=>$new]);
      if (!$model) {
        $model = new Model();
        $model->set(['Name'=>$new, 'ManufacturerId'=>$this->ManufacturerId()]);
        $this->Model = $model;
        if (property_exists($this, 'ModelId') and $this->ModelId) $this->ModelId = null;
        Debug("model: " . $model->Name() . ' ' . $model->Id() . ' ' . $this->ModelId());
      } else {
        $this->ModelId = $model->Id();
        Debug("Foud model: " . $model->Name() . ' ' . $model->Id() . ' ' . $this->ModelId());
      }
    }
    if (!property_exists($this, 'Model')) {
      if (property_exists($this, 'ModelId') and $this->{'ModelId'}) {
        $this->{'Model'} = Model::find_one(array('Id'=>$this->ModelId()));
        if (!$this->{'Model'})
          $this->{'Model'} = new Model();
      } else {
        $this->{'Model'} = new Model();
      }
    }
    return $this->{'Model'};
  }
  function Manufacturer($new=-1) {
    if ($new != -1) {
      $manufacturer = Manufacturer::find_one(array('Name'=>$new));
      if (!$manufacturer) {
        $manufacturer = new Manufacturer();
        $manufacturer->set(['Name'=>$new]);
        $this->Manufacturer = $manufacturer;
        if ($this->ManufacturerId)
          $this->ManufacturerId = null;
      } else {
        $this->ManufacturerId = $manufacturer->Id();
      }
    }

    if (!property_exists($this, 'Manufacturer')) {
      if (property_exists($this, 'ManufacturerId') and $this->{'ManufacturerId'}) {
        $this->{'Manufacturer'} = Manufacturer::find_one(array('Id'=>$this->ManufacturerId()));
        if (!$this->{'Manufacturer'})
          $this->{'Manufacturer'} = new Manufacturer();
      } else {
          $this->{'Manufacturer'} = new Manufacturer();
      }
    }
    return $this->{'Manufacturer'};
  }

  function getMonitorStateHTML() {
    $html = '
<div id="monitorStatus'.$this->Id().'" class="monitorStatus">
  <div class="stream-info">
    <div class="stream-info-status-track"></div>
    <div class="stream-info-status"></div>
    <div class="stream-info-mode"></div>
  </div>
<span class="MonitorName">'.$this->Name().' (id='.$this->Id().')</span>
  <div id="monitorState'.$this->Id().'" class="monitorState">
    <span>'.translate('State').':<span id="stateValue'.$this->Id().'">'.$this->Status().'</span></span>
    <span class="viewingFPS" id="viewingFPS'.$this->Id().'" title="'.translate('Viewing FPS').'"><span id="viewingFPSValue'.$this->Id().'"></span> fps</span>
    <span class="captureFPS" id="captureFPS'.$this->Id().'" title="'.translate('Capturing FPS').'"><span id="captureFPSValue'.$this->Id().'"></span> fps</span>
';
    if ($this->Analysing() != 'None') {
      $html .= '<span class="analysisFPS" id="analysisFPS'.$this->Id().'" title="'.translate('Analysis FPS').'"><span id="analysisFPSValue'.$this->Id().'"></span> fps</span>
      ';
    }
    $html .= '
    <span id="rate'.$this->Id().'" class="rate hidden">'.translate('Rate').': <span id="rateValue'.$this->Id().'"></span>x</span>
    <span id="delay'.$this->Id().'" class="delay hidden">'.translate('Delay').': <span id="delayValue'.$this->Id().'"></span>s</span>
    <span id="level'.$this->Id().'" class="buffer hidden">'.translate('Buffer').': <span id="levelValue'.$this->Id().'"></span>%</span>
    <span class="zoom hidden" id="zoom'.$this->Id().'">'. translate('Zoom').': <span id="zoomValue'.$this->Id().'"></span>x</span>
  </div>
</div>
';
    return $html;
  }

/* options['width'] is the desired view width not necessarily the image width requested.
 * It can be % in which case we us it to set the scale
 * It can be px in which case we can use it to calculate the scale
 * Same width height.  If both are set we should calculate the smaller resulting scale
 */
  function getStreamHTML($options) {
    global $basename;
    global $view;

    $whatDisplay = null;
    if (defined('AUDIO_MOTION_ENABLED') && AUDIO_MOTION_ENABLED) {
      $whatDisplay = (isset($_COOKIE["zmWhatDisplay"])) ? strtolower($_COOKIE["zmWhatDisplay"]) : 'default';
    } else {
      $whatDisplay = 'OnlyVideo';
    }
    $dataNotDisplayVideo = 'false';

    if (false !== strpos($whatDisplay, 'default')) { // Default monitor settings
      if (false === (strpos(strtolower($this->WhatDisplay()), 'video'))) $dataNotDisplayVideo = 'true';
    } else {
      if (false === (strpos(strtolower($whatDisplay), 'video'))) $dataNotDisplayVideo = 'true';
    }

    if (isset($options['scale']) and $options['scale'] != '' and $options['scale'] != 'fixed') {
      if ($options['scale'] != 'auto' && $options['scale'] != '0') {
        $options['width'] = reScale($this->ViewWidth(), $options['scale']).'px';
        $options['height'] = reScale($this->ViewHeight(), $options['scale']).'px';
      } else if (!(isset($options['width']) or isset($options['height']))) {
        $options['width'] = '100%';
        $options['height'] = 'auto';
      }
    } else {
      $options['scale'] = 100;
      # scale is empty or 100
      # There may be a fixed width applied though, in which case we need to leave the height empty
      if (!(isset($options['width']) and $options['width']) or ($options['width']=='auto')) {
        # Havn't specified width.  If we specified height, then we should
        # use a width that keeps the aspect ratio, otherwise no scaling, 
        # no dimensions, so assume the dimensions of the Monitor

        if (!(isset($options['height']) and $options['height'])) {
          # If we havn't specified any scale or dimensions, then we must be using CSS to scale it in a dynamic way. Can't make any assumptions.
        }
      } else {
        if (preg_match('/^(\d+)px$/', $options['width'], $matches)) {
          if ($this->ViewWidth() > 0) {
            $scale = intval(100*$matches[1]/$this->ViewWidth());
            if ($scale < $options['scale'])
              $options['scale'] = $scale;
          }
        } else if (preg_match('/^(\d+)%$/', $options['width'], $matches)) {
          $scale = intval($matches[1]);
          if ($scale < $options['scale'])
            $options['scale'] = $scale;
        } else {
          $backTrace = debug_backtrace();
          Warning('Invalid value for width: '.$options['width']. ' from '.print_r($backTrace, true));
        }
      }
    }
    if (!isset($options['mode'])) {
      $options['mode'] = 'stream';
    }
    if (!isset($options['width']) or $options['width'] == 'auto')
      $options['width'] = 0;
    if (!isset($options['height']) or $options['height'] == 'auto')
      $options['height'] = 0;

    if (!isset($options['maxfps'])) {
      $options['maxfps'] = ZM_WEB_VIDEO_MAXFPS;
    }
    if ($this->StreamReplayBuffer())
      $options['buffer'] = $this->StreamReplayBuffer();

    //Warning("width: " . $options['width'] . ' height: ' . $options['height']. ' scale: ' . $options['scale'] );

    $blockRatioControl = ($basename == "montage") ? '<div id="ratioControl'.$this->Id().'" class="ratioControl hidden"><select name="ratio'.$this->Id().'" id="ratio'.$this->Id().'" class="select-ratio chosen" data-on-change="changeRatio">
</select></div>' : '';
    $html = '
      <div id="m'. $this->Id() . '" class="grid-monitor grid-stack-item" gs-id="'. $this->Id() . '" gs-w="12" gs-auto-position="true">
        ' . $blockRatioControl . '
        <div class="grid-stack-item-content">
          <div id="monitor'. $this->Id() . '" data-id="'.$this->Id().'" class="monitor"
            title="Shift+Click to Zoom, Click+Drag to Pan &#013;Ctrl+Click to Zoom out, Ctrl+Shift+Click to Zoom out completely"
            >
            <div
              id="imageFeed'. $this->Id() .'"
              class="monitorStream imageFeed"
              data-monitor-id="'. $this->Id() .'"'.
              // Auto-detect monitors (DB Width/Height=0): omit these
              // data-* attrs entirely rather than emit `data-width="0"`,
              // which the JS player would multiply against scale and end
              // up sizing the image element to 0x0.
              ($this->ViewWidth() ? ' data-width="'.$this->ViewWidth().'"' : '').
              ($this->ViewHeight() ? ' data-height="'.$this->ViewHeight().'"' : '').'
              data-not-display-video="'. $dataNotDisplayVideo .'" style="'.
#(($options['width'] and ($options['width'] != '0px')) ? 'width: '.$options['width'].';' : '').
#(($options['height'] and ($options['height'] != '0px')) ? 'height: '.$options['height'].';' : '').
            '">';
              $html .= '
                <div id="button_zoom'.$this->Id().'" class="button_zoom hidden">
                  <button id="btn-zoom-in'.$this->Id().'" class="btn btn-zoom-in hidden" data-on-click="panZoomIn" title="'.translate('Zoom IN').'"><span class="material-icons md-36">add</span></button>
                  <button id="btn-zoom-out'.$this->Id().'" class="btn btn-zoom-out hidden" data-on-click="panZoomOut" title="'.translate('Zoom OUT').'"><span class="material-icons md-36">remove</span></button>
                  <div class="block-button-center">
                    <button id="btn-fullscreen'.$this->Id().'" class="btn btn-fullscreen" title="'.translate('Open full screen').'"><span class="material-icons md-30">fullscreen</span></button>
                    <button id="btn-view-watch'.$this->Id().'" class="btn btn-view-watch" title="'.translate('Open watch page').'"><span class="material-icons md-30">open_in_new</span></button>'.
                    ($this->canEdit() ? '<button id="btn-edit-monitor'.$this->Id().'" class="btn btn-edit-monitor" title="'.translate('Edit monitor').'"><span class="material-icons md-30">edit</span></button>' : '').'
                  </div>
                </div>
                <div class="zoompan">';

    $player = isset($options['player']) ? $options['player'] : $this->DefaultPlayer();

    if ($this->Type() == 'WebSite') {
      $html .= getWebSiteUrl(
        'liveStream'.$this->Id(), $this->canEdit() ? $this->Path() : removeUserinfo($this->Path()),
        ( isset($options['width']) ? $options['width'] : NULL ),
        ( isset($options['height']) ? $options['height'] : NULL ),
        $this->Name()
      );
      //FIXME, the width and height of the image need to be scaled.
    } else if ((ZM_WEB_STREAM_METHOD == 'mpeg') && ZM_MPEG_LIVE_FORMAT) {
      $streamSrc = $this->getStreamSrc( array(
        'mode'   => 'mpeg',
        'scale'  => (isset($options['scale'])?$options['scale']:100),
        'bitrate'=> ZM_WEB_VIDEO_BITRATE,
        'maxfps' => ZM_WEB_VIDEO_MAXFPS,
        'format' => ZM_MPEG_LIVE_FORMAT
      ) );
      $html .= getVideoStreamHTML( 'liveStream'.$this->Id(), $streamSrc, $options['width'], $options['height'], ZM_MPEG_LIVE_FORMAT, $this->Name() );
    } else if ($player == 'zms') {
      if ( $options['mode'] == 'stream' and canStream() ) {
        $options['mode'] = 'jpeg';
      }
      $streamSrc = $this->getStreamSrc($options);
      $html .= getImageStreamHTML('liveStream'.$this->Id(), $streamSrc, $options['width'], $options['height'], $this->Name());
    } else if ($this->JanusEnabled() or ($this->RTSP2WebEnabled() and ZM_RTSP2WEB_PATH) or ($this->Go2RTCEnabled() and ZM_GO2RTC_PATH)) {
      $html .= '<video id="liveStream'.$this->Id().'" style="'.
        ((isset($options['width']) and $options['width'] and $options['width'] != '0')?'width:'.validInt($options['width']).'px;':'').
        ((isset($options['height']) and $options['height'] and $options['height'] != '0')?'height:'.validInt($options['height']).'px;':'').
        '" autoplay muted playsinline=""></video>';
    } else if (($options['mode'] == 'stream' or $options['mode'] == 'paused') and canStream() ) {
      $options['mode'] = 'jpeg';
      $streamSrc = $this->getStreamSrc($options);
      $html .= getImageStreamHTML('liveStream'.$this->Id(), $streamSrc, $options['width'], $options['height'], $this->Name());
    } else if ( $options['mode'] == 'single' and canStream() ) {
      $streamSrc = $this->getStreamSrc($options);
      $html .= getImageStreamHTML('liveStream'.$this->Id(), $streamSrc, $options['width'], $options['height'], $this->Name());
    } else {
      if ($options['mode'] == 'stream') {
        Info('The system has fallen back to single jpeg mode for streaming. Consider enabling Cambozola or upgrading the client browser.');
      }
      Warning("Using deprecated single stream mode {$options['mode']}");
      $options['mode'] = 'single';
      $streamSrc = $this->getStreamSrc($options);
      $html .= getImageStill('liveStream'.$this->Id(), $streamSrc,
        (isset($options['width']) ? $options['width'] : null),
        (isset($options['height']) ? $options['height'] : null),
        $this->Name());
    }

    if (isset($options['zones']) and $options['zones']) {
      $html .= '<svg class="zones" id="zones'.$this->Id().'" viewBox="0 0 100 100" preserveAspectRatio="none">'.PHP_EOL;
      if (is_array($options['zones'])) {
        // Render specific zone IDs only
        foreach ($options['zones'] as $zone_id) {
          $zone = new Zone($zone_id);
          if ($zone->Id() and $zone->MonitorId() == $this->Id()) {
            $html .= $zone->svg_polygon($this->ViewWidth(), $this->ViewHeight());
          }
        }
      } else {
        // true: render all zones for this monitor
        foreach (Zone::find(array('MonitorId'=>$this->Id()), array('order'=>'Area DESC')) as $zone) {
          $html .= $zone->svg_polygon($this->ViewWidth(), $this->ViewHeight());
        }
      }
      if (isset($options['zones_extra'])) {
        $html .= $options['zones_extra'];
      }
      $html .= '
  Sorry, your browser does not support inline SVG
</svg>
';
    } # end if showZones
    $html .= PHP_EOL.'</div><!--.zoompan--></div><!--monitorStream-->'.PHP_EOL;
    if (isset($options['state']) and $options['state']) {
    //if ((!ZM_WEB_COMPACT_MONTAGE) && ($this->Type() != 'WebSite')) {
      $html .= $this->getMonitorStateHTML();
    }
    $htmlAudioMotion = '
      <audio-motion id="audioVisualization'.$this->Id().'" class="hidden audio-visualization">
    '.PHP_EOL;
    if ($view == 'montage') {
      $htmlAudioMotion .= '
        <div id="audioControlPanel'.$this->Id().'" class="audio-control-panel">
          <div id="volumeControls'.$this->Id().'" class="disabled volume">
            <div id="volumeSlider'.$this->Id().'" data-volume="50" data-muted="true" class="volumeSlider noUi-horizontal noUi-base noUi-round"></div>
            <i id="controlMute'.$this->Id().'" class="audio-control-mute material-icons md-22"></i>
          </div>
        </div>
      '.PHP_EOL;
    }
    $htmlAudioMotion .= '
        <canvas></canvas>
      </audio-motion>'.PHP_EOL;
    if (defined('AUDIO_MOTION_ENABLED') && AUDIO_MOTION_ENABLED) $html .= $htmlAudioMotion;
    $html .= PHP_EOL.'</div></div><!--.grid-stack-item-content--></div><!--.grid-stack-item-->'.PHP_EOL;
    return $html;
  } // end getStreamHTML
 
  public function effectivePermission($u=null) {
    if ($u === null) {
      global $user;
      $u = $user;
    }
    $monitor_permission = $u->Monitor_Permission($this->Id());
    if ($monitor_permission->Permission() != 'Inherit') {
      return $monitor_permission->Permission();
    }
    $gp_permissions = array();
    foreach ($u->Group_Permissions() as $gp) {
      if (false === array_search($this->Id(), $gp->Group()->MonitorIds())) {
        continue;
      }
      if ($gp->Permission() == 'None') {
        return $gp->Permission();
      }
      $gp_permissions[$gp->Permission()] = 1;
    }
    if (isset($gp_permissions['Edit'])) return 'Edit';
    if (isset($gp_permissions['View'])) return 'View';

    // Same order as visibleMonitor() and editableMonitor(): the role's monitor permission,
    // its groups, then the higher of the user's and the role's Monitors permission.
    $role = $u->Role();
    if ($role) {
      $role_permission = $role->Monitor_Permission($this->Id())->Permission();
      if ($role_permission != 'Inherit') return $role_permission;
      $role_gp_permissions = array();
      foreach ($role->Group_Permissions() as $gp) {
        if (false === array_search($this->Id(), $gp->Group()->MonitorIds())) {
          continue;
        }
        if ($gp->Permission() == 'None') {
          return $gp->Permission();
        }
        $role_gp_permissions[$gp->Permission()] = 1;
      }
      if (isset($role_gp_permissions['Edit'])) return 'Edit';
      if (isset($role_gp_permissions['View'])) return 'View';
      $levels = array('None'=>0, 'View'=>1, 'Edit'=>2, 'Create'=>3);
      return ($levels[$role->Monitors()] > $levels[$u->Monitors()]) ? $role->Monitors() : $u->Monitors();
    }
    return $u->Monitors();
  }

  public function link_to($text='') {
    return '<a href="?view=monitor&mid='.$this->Id().'">'.($text ? $text : $this->Name()).'</a>';
  }

  public function connect() {
    if ($this->connected()) return true;
    $mmap_file = ZM_PATH_MAP.'/zm.mmap.'.$this->Id;
    if (!file_exists($mmap_file)) {
      Debug( "Memory map file '$mmap_file' does not exist.  zmc might not be running.");
      return false;
    }
    $mmap_file_size = filesize($mmap_file);
    if (!$mmap_file_size) {
      Debug( "Memory map file '$mmap_file' has no size.  zmc might not be running.");
      return false;
    }

    $valid = false;
    $this->shm_id = fopen($mmap_file, 'r+');
    if ($this->shm_id) {
      #$this->mmap = mmap($this->shm_id);
      $valid = $this->shared_read('SharedData', 'valid');
      if (!$valid) {
        Error('Shared data not valid for monitor '.$this->Id);
      }
      $size = $this->shared_read('SharedData', 'size');
      Debug("Shm is $valid $size");
    }

    return $this->connected = $this->shm_id && $valid;
  }
  public function disconnect() {
    if ($this->shm_id) {
      fclose($this->shm_id);
      $this->connected = false;
      $this->shm_id = false;
    }
  }

  public function shared_read($section, $var) {
    if (!isset($this->shm_offsets[$section])) {
      Error("Invalid shared mem section $section");
      return false;
    }
    if (!isset($this->shm_offsets[$section][$var])) {
      Error("Invalid shared mem variable $var");
      return false;
    }

    fseek($this->shm_id, $this->shm_offsets[$section][$var]['offset']);
    $value = fread($this->shm_id, $this->shm_offsets[$section][$var]['size']);
    $unpacked_value = $value;
    if ($this->shm_offsets[$section][$var]['type'] == 'int8') {
      $unpacked_value = unpack('c', $value);
    } else if ($this->shm_offsets[$section][$var]['type'] == 'uint8') {
      $unpacked_value = unpack('C', $value);
    } else if ($this->shm_offsets[$section][$var]['type'] == 'int32') {
      $unpacked_value = unpack('l', $value);
    } else if ($this->shm_offsets[$section][$var]['type'] == 'uint32') {
      $unpacked_value = unpack('L', $value);
    } else if ($this->shm_offsets[$section][$var]['type'] == 'int64') {
      $unpacked_value = unpack('q', $value);
    } else if ($this->shm_offsets[$section][$var]['type'] == 'uint64') {
      $unpacked_value = unpack('Q', $value);
    }
    $unpacked_value = is_array($unpacked_value) ? $unpacked_value[1] : $unpacked_value;
    Debug("Value for $section::$var is $value=>$unpacked_value from ".$this->shm_offsets[$section][$var]['offset']);
    return $unpacked_value;

    #return substr($this->mmap,
      #$this->shm_offsets[$section][$var]['offset'],
      #$this->shm_offsets[$section][$var]['size'],
    #);

    return shmop_read($this->shm_id,
      $this->shm_offsets[$section][$var]['offset'], 
      $this->shm_offsets[$section][$var]['size']
    );
  }

  public function shared_write($section, $var, $value) {
    if (!isset($this->shm_offsets[$section])) {
      Error("Invalid shared mem section $section");
      return false;
    }
    if (!isset($this->shm_offsets[$section][$var])) {
      Error("Invalid shared mem variable $var");
      return false;
    }

    $packed_value = $value;
    if ($this->shm_offsets[$section][$var]['type'] == 'int8') {
      $packed_value = pack('c', $value);
    } else if ($this->shm_offsets[$section][$var]['type'] == 'uint8') {
      $packed_value = pack('C', $value);
    } else if ($this->shm_offsets[$section][$var]['type'] == 'int32') {
      $packed_value = pack('l', $value);
    } else if ($this->shm_offsets[$section][$var]['type'] == 'uint32') {
      $packed_value = pack('L', $value);
    } else if ($this->shm_offsets[$section][$var]['type'] == 'int64') {
      $packed_value = pack('q', $value);
    } else if ($this->shm_offsets[$section][$var]['type'] == 'uint64') {
      $packed_value = pack('Q', $value);
    } else if (preg_match('/^u?int8\[(\d+)\]$/', $this->shm_offsets[$section][$var]['type'], $matches)) {
      // A C string field: always NUL terminated and padded, so a short value
      // replaces the old one instead of overwriting its first bytes.
      $packed_value = str_pad(substr((string)$value, 0, $matches[1] - 1), $matches[1], "\0");
    }
    Debug("Writing $value=>$packed_value at ".$this->shm_offsets[$section][$var]['offset']);
    fseek($this->shm_id, $this->shm_offsets[$section][$var]['offset']);
    return fwrite($this->shm_id, $packed_value, $this->shm_offsets[$section][$var]['size']);
  }
  
  // How long zmc keeps measuring after one request. Long enough that a poll
  // every couple of seconds never lets it lapse mid-session, short enough
  // that closing the editor stops the decoding promptly.
  const AUDIO_LEVEL_REQUEST_SECONDS = 10;

  // Ask the capture thread to measure the audio level even though this
  // monitor does not score on audio, so the editor can show a live reading
  // while a threshold is being chosen. Has to be repeated to stay in effect.
  public function requestAudioLevel() {
    if (!$this->connect()) return false;
    return false !== $this->shared_write('SharedData', 'audio_level_until',
      time() + self::AUDIO_LEVEL_REQUEST_SECONDS);
  }

  // The reading zmc last published, or null when there is no shared memory to
  // read (zmc not running). 0 is a real answer: silence, or nothing measured.
  public function audioLevel() {
    if (!$this->connect()) return null;
    return $this->shared_read('SharedData', 'audio_level');
  }

  // State of the ONVIF event subscription as zmc last published it: 0 not in
  // use, 1 enabled but not subscribed, 2 subscribed. Null when there is no
  // shared memory to read (zmc not running).
  public function OnvifStatus() {
    if (!$this->connect()) return null;
    return intval($this->shared_read('SharedData', 'onvif_status'));
  }

  public function audioAlarm() {
    if (!$this->connect()) return null;
    return $this->shared_read('SharedData', 'audio_alarm') ? true : false;
  }

  public function enable() {
    if (!$this->connect()) return false;
    $action = $this->shared_read('SharedData', 'action');
    $action |= TRIGGER_ACTION_RESUME;
    $this->shared_write('SharedData', 'action', $action);
    return true;
  }

  public function disable() {
    if (!$this->connect()) return false;
    $action = $this->shared_read('SharedData', 'action');
    $action |= TRIGGER_ACTION_SUSPEND;
    $this->shared_write('SharedData', 'action', $action);
    return true;
  }

  public function TriggerEventOn($score, $cause, $text, $showtext='') {
    if (!$this->connect()) return false;
    Debug("Trigger size is ".$this->shared_read('TriggerData','size'));
    $this->shared_write('TriggerData', 'score', $score);
    $this->shared_write('TriggerData', 'cause', $cause);
    if ($text) $this->shared_write('TriggerData', 'text', $text);
    if ($showtext) $this->shared_write('TriggerData', 'showtext', $showtext);
    $this->shared_write('TriggerData', 'state', TRIGGER_ON);
    Debug("Trigger cause is ".$this->shared_read('TriggerData','cause'));
    return true;
  }

  public function  TriggerEventOff () {
    if (!$this->connect()) return false;
    $this->shared_write('TriggerData', 'score', 0);
    $this->shared_write('TriggerData', 'cause', '');
    $this->shared_write('TriggerData', 'text', '');
    $this->shared_write('TriggerData', 'showtext', '');
    $this->shared_write('TriggerData', 'state', TRIGGER_OFF);
  }

  public function TriggerEventCancel() {
    if (!$this->connect()) return false;
    $this->shared_write('TriggerData', 'score', 0);
    $this->shared_write('TriggerData', 'cause', '');
    $this->shared_write('TriggerData', 'text', '');
    $this->shared_write('TriggerData', 'showtext', '');
    $this->shared_write('TriggerData', 'state', TRIGGER_CANCEL);
  }
  public function TriggerShowtext($showtext) {
    $this->shared_write('TriggerData', 'showtext', $showtext);
  }

  public function GetState() {
    if (!$this->connect()) return false;
    return $this->shared_read('SharedData', 'state');
  }

  public function InAlarm() {
    if (!$this->connect()) return false;
    $state = $this->GetState();
    return( $state == STATE_ALARM || $state == STATE_ALERT );
  }

  public function GetLastEventId() {
    if (!$this->connect()) return false;
    return $this->shared_read('SharedData', 'last_event');
  }

  public function getStreamMode() {
    $streamMode = getStreamMode(); # from includs/functions.php
    return $streamMode;
  }

} // end class Monitor
?>
