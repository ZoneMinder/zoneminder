<?php
require_once __DIR__ .'/../../../includes/Event.php';

App::uses('AppModel', 'Model');
/**
 * Event Model
 *
 * @property Monitor $Monitor
 * @property Frame $Frame
 */
class Event extends AppModel {

  // Set by beforeSave(), so a null sent for them is not refused.
  public $serverSetColumns = array('StateId');

/**
 * Use table
 *
 * @var mixed False or table name
 */
	public $useTable = 'Events';

/**
 * Primary key field
 *
 * @var string
 */
	public $primaryKey = 'Id';

/**
 * Display field
 *
 * @var string
 */
	public $displayField = 'Name';

  // DefaultVideo is joined onto the event directory by readers, so it must be
  // a bare filename: no path separators, NUL, or . / ..
  public $validate = array(
    'DefaultVideo' => array(
      'rule' => array('custom', '/^(?!\.\.?$)[^\/\\\\\x00]+$/D'),
      'allowEmpty' => true,
      'message' => 'DefaultVideo must be a filename without a path',
    ),
  );

  // For events that never wrote EndDateTime (zmc killed/crashed mid-event),
  // fall back to StartDateTime + Length (Length is flushed to the DB every few
  // seconds during recording, so it reflects the actual recorded duration).
  // Only fall back to NOW() if Length is also 0 (event has no recorded data
  // yet, e.g. just started). This prevents montagereview and other consumers
  // from painting an event bar across hours/days of no real recording.
  public $virtualFields = array(
    'StartTimeSecs' => 'UNIX_TIMESTAMP(StartDateTime)',
    'EndTimeSecs' => '(CASE WHEN Event.EndDateTime IS NOT NULL THEN UNIX_TIMESTAMP(Event.EndDateTime) WHEN Event.Length > 0 THEN UNIX_TIMESTAMP(Event.StartDateTime) + Event.Length ELSE UNIX_TIMESTAMP(Event.StartDateTime) END)',
    'StartTime' => 'StartDateTime',
    'EndTime' => '(CASE WHEN Event.EndDateTime IS NOT NULL THEN Event.EndDateTime WHEN Event.Length > 0 THEN DATE_ADD(Event.StartDateTime, INTERVAL FLOOR(Event.Length) SECOND) ELSE Event.StartDateTime END)'
  );

	//The Associations below have been created with all possible keys, those that are not needed can be removed

/**
 * belongsTo associations
 *
 * @var array
 */
	public $belongsTo = array(
		'Monitor' => array(
			'className' => 'Monitor',
			'foreignKey' => 'MonitorId',
			'conditions' => '',
			'fields' => '',
			'order' => ''
		),
    'Storage' =>  array(
      'className' => 'Storage',
      'joinTable' => 'Storage',
      'foreignKey' => 'StorageId',
      'conditions' => '',
      'fields' => '',
      'order' => ''
      )
	);

/**
 * hasMany associations
 *
 * @var array
 */
	public $hasMany = array(
		'Frame' => array(
			'className' => 'Frame',
			'foreignKey' => 'EventId',
			'dependent' => true,
			'conditions' => '',
			'fields' => '',
			'order' => '',
			'limit' => '',
			'offset' => '',
			'exclusive' => 'true',
			'finderQuery' => '',
			'counterQuery' => ''
		)
	);

   /**
    *     *  * hasMany associations
    *         *   *
    *             *    * @var array
    *                 *     */
  public $hasAndBelongsToMany = array(
    'Group' => array(
      'className' => 'Group',
      'joinTable' =>  'Groups_Monitors',
      'foreignKey' => 'MonitorId',
      'associationForeignKey' => 'MonitorId',
      'unique'      =>  true,
      'dependent' => false,
      'conditions' => '',
      'fields' => '',
      'order' => '',
      'limit' => '',
      'offset' => '',
      'exclusive' => '',
      'finderQuery' => '',
      'counterQuery' => ''
    ),
    'Tag' => array(
      'className' => 'Tag',
      'joinTable' =>  'Events_Tags',
      'foreignKey' => 'EventId',
      'associationForeignKey' => 'TagId',
      'unique'      =>  'keepExisting',
      'dependent' => false,
      'conditions' => '',
      'fields' => '',
      'order' => '',
      'limit' => '',
      'offset' => '',
      'exclusive' => '',
      'finderQuery' => '',
      'counterQuery' => ''
    ),
  );

  public $actsAs = array(
    'Containable',
    'CakePHP-Enum-Behavior.Enum' => array(
      'Orientation'     => array('ROTATE_0','ROTATE_90','ROTATE_180','ROTATE_270','FLIP_HORI','FLIP_VERT'),
      'Scheme'          => array('Deep','Medium','Shallow')
    )
  );

  public function Relative_Path() {
    $Event = ZM\Event::find_one(['Id'=>$this->id]);
    return $Event ? $Event->Relative_Path() : '';
  } // end function Relative_Path()

  public function Path() {
    $Event = ZM\Event::find_one(['Id'=>$this->id]);
    return $Event ? $Event->Path() : '';
  }

  public function Link_Path() {
    $Event = ZM\Event::find_one(['Id'=>$this->id]);
    return $Event ? $Event->Link_Path() : '';
  }

  public function fileExists($event) {
    if ($event['DefaultVideo']) {
      if (file_exists($this->Path().'/'.basename($event['DefaultVideo']))) {
        return 1;
      }

      // While an event is recording its DefaultVideo is incomplete.mp4. When
      // the event closes the file is renamed to <Id>-video.* and the DB row is
      // updated. If we still see incomplete.mp4 the model is likely stale, so
      // reload the event from the database and re-check the new DefaultVideo.
      if (preg_match('/^incomplete\./', basename($event['DefaultVideo']))) {
        ZM\Event::clear_cache();
        $Event = ZM\Event::find_one(array('Id'=>$this->id));
        if ($Event and $Event->DefaultVideo() and $Event->DefaultVideo() != $event['DefaultVideo']
            and file_exists($Event->Path().'/'.$Event->DefaultVideo())) {
          return 1;
        }
      }

      ZM\Warning('File does not exist at ' . $this->Path().'/'.$event['DefaultVideo'] );
    }
    return 0;
  } // end function fileExists($event)

  public function fileSize($event) {
    if (!$event['DefaultVideo']) return 0;
    $path = $this->Path().'/'.basename($event['DefaultVideo']);
    return file_exists($path) ? filesize($path) : 0;
  }

  // Events.StateId has no default, so MySQL refuses a new event without one. zmc records the
  // active run state there.
  public function beforeSave($options = array()) {
    if (!$this->id and !isset($this->data[$this->alias]['StateId'])) {
      $state = ClassRegistry::init('State')->find('first', array(
        'fields' => array('Id'),
        'conditions' => array('IsActive' => 1),
        'recursive' => -1,
      ));
      $this->data[$this->alias]['StateId'] = $state ? $state['State']['Id'] : 0;
    }
    return true;
  }

  // A save replaces the event's tags with the Tag list. An id that is no tag is a foreign key
  // error, and an entry that is not an id is skipped, leaving the event with no tags.
  public function beforeValidate($options = array()) {
    if (isset($this->data['Tag']) and is_array($this->data['Tag'])) {
      $rows = array_key_exists('Tag', $this->data['Tag']) ? $this->data['Tag']['Tag'] : $this->data['Tag'];
      if ($rows === '' or $rows === null) $rows = array();
      $ids = array();
      foreach ((array)$rows as $row) {
        if (is_array($row)) {
          $row = isset($row['TagId']) ? $row['TagId'] : (isset($row['EventsTag']['TagId']) ? $row['EventsTag']['TagId'] : null);
        }
        if (is_numeric($row) and $row >= 0 and $row <= 4294967295 and $row == (int)$row) {
          $ids[(int)$row] = (int)$row;
        } else {
          $ids = null;
          break;
        }
      }
      if ($ids === null or ($ids and ClassRegistry::init('Tag')->find('count', array('conditions' => array('Tag.Id' => array_values($ids)), 'recursive' => -1)) != count($ids))) {
        $this->invalidate('Tag', 'Tag must be a list of existing tag ids');
      }
    }
    return parent::beforeValidate($options);
  }

  public function beforeDelete($cascade=true) {
    $Event = ZM\Event::find_one(['Id'=>$this->id]);
    if ($Event) $Event->delete();
    // Event->delete() will do it all, so cake doesn't have to do anything.
    return false;
  } // end function afterDelete
}
