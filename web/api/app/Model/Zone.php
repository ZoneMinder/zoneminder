<?php
App::uses('AppModel', 'Model');
/**
 * Zone Model
 *
 * @property Monitor $Monitor
 */
class Zone extends AppModel {

  // Set by beforeSave(), so a null sent for them is not refused.
  public $serverSetColumns = array('NumCoords', 'Area');

/**
 * @var mixed False or table name
 */
	public $useTable = 'Zones';

/**
 * Primary key field
 *
 * @var string
 */
	public $primaryKey = 'Id';

/**
 * @var string
 */
	public $displayField = 'Name';

	public $recursive = -1;

  /**
 * Validation rules
 *
 * @var array
 */
  public $validate = array(
    'MonitorId' => array(
      'rule' => 'checkMonitorId',
      //array('naturalNumber'),
      'message' => 'Zones must have a valid MonitorId',
      'allowEmpty' => false,
        //'last' => false, // Stop validation after this rule
        //'on' => 'create', // Limit validation to 'create' or 'update' operations
    ),
    // The column has no default, so a zone added without it is refused by MySQL.
    'Coords' => array(
      'required' => array(
        'rule'       => 'notBlank',
        'required'   => 'create',
        'message'    => 'Zone Coords must be specified for creation',
      ),
      'format' => array(
        'rule'       => 'validCoords',
        'message'    => 'Zone Coords must be at least 3 points written x,y x,y x,y',
      ),
      // Zones.NumCoords is a tinyint unsigned.
      'count' => array(
        'rule'       => 'maxCoords',
        'message'    => 'Zone Coords can have at most 255 points',
      ),
      // The web editor refuses these too (includes/actions/zone.php).
      'simple' => array(
        'rule'       => 'simplePolygon',
        'message'    => 'Zone Coords must not have edges that cross',
      ),
    ),
    'Name' => array(
       'required' => array(
         'rule'       => 'notBlank',
         'required'   => 'create',
         'message'    => 'Zone Name must be specified for creation',
       ),
     )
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
			//'conditions' => '',
			//'fields' => '',
			//'order' => ''
		)
	);

  public function validCoords($check) {
    $value = reset($check);
    if ($value === null or $value === '') {
      return true;
    }
    if (!is_string($value)) {
      return false;
    }
    $number = '-?\d+(?:\.\d+)?';
    return (bool)preg_match('/^\s*'.$number.','.$number.'(?:\s+'.$number.','.$number.'){2,}\s*$/', $value);
  }

  // True unless two edges of the polygon intersect, tested as the web editor does.
  public function simplePolygon($check) {
    $value = reset($check);
    if (!is_string($value) or !$this->validCoords(array($value))
        or preg_match_all('/(-?\d+(?:\.\d+)?),(-?\d+(?:\.\d+)?)/', $value, $m, PREG_SET_ORDER) < 3) {
      return true;
    }
    $n = count($m);
    $orientation = function($p, $q, $r) {
      return ($q[1] - $p[1]) * ($r[2] - $p[2]) - ($q[2] - $p[2]) * ($r[1] - $p[1]);
    };
    $within = function($p, $q, $r) {
      return min($p[1], $q[1]) <= $r[1] && $r[1] <= max($p[1], $q[1])
        && min($p[2], $q[2]) <= $r[2] && $r[2] <= max($p[2], $q[2]);
    };
    $edges = array();
    for ($j = 0, $i = $n - 1; $j < $n; $i = $j++) {
      $edges[] = array($m[$i], $m[$j]);
    }
    for ($i = 0; $i <= $n - 2; $i++) {
      for ($j = $i + 2; $j < $n + min(0, $i - 1); $j++) {
        list($a, $b) = $edges[$i];
        list($c, $d) = $edges[$j];
        $d1 = $orientation($c, $d, $a);
        $d2 = $orientation($c, $d, $b);
        $d3 = $orientation($a, $b, $c);
        $d4 = $orientation($a, $b, $d);
        if ((($d1 > 0 && $d2 < 0) || ($d1 < 0 && $d2 > 0)) && (($d3 > 0 && $d4 < 0) || ($d3 < 0 && $d4 > 0))) {
          return false;
        }
        if (($d1 == 0 && $within($c, $d, $a)) || ($d2 == 0 && $within($c, $d, $b))
            || ($d3 == 0 && $within($a, $b, $c)) || ($d4 == 0 && $within($a, $b, $d))) {
          return false;
        }
      }
    }
    return true;
  }

  public function maxCoords($check) {
    $value = reset($check);
    if (!is_string($value) or trim($value) === '') {
      return true;
    }
    return count(preg_split('/\s+/', trim($value))) <= 255;
  }

  // zmc reads coordinates with a decimal point as percentages and the rest as pixels, whatever
  // Units says, so percentages are written with decimals.
  public function beforeSave($options = array()) {
    $data =& $this->data[$this->alias];
    $units = isset($data['Units']) ? $data['Units'] : ($this->id ? $this->field('Units') : 'Percent');
    if (isset($data['Coords']) and $units == 'Percent'
        and is_string($data['Coords']) and strpos($data['Coords'], '.') === false and $this->validCoords(array($data['Coords']))) {
      $data['Coords'] = preg_replace_callback('/-?\d+/', function($m) { return $m[0].'.00'; }, $data['Coords']);
    }
    // The web editor (includes/actions/zone.php) keeps NumCoords and Area in step with Coords
    // and stores thresholds as a percentage of the zone, so do the same here.
    if (isset($data['Coords']) and is_string($data['Coords']) and $this->validCoords(array($data['Coords']))
        and preg_match_all('/(-?\d+(?:\.\d+)?),(-?\d+(?:\.\d+)?)/', $data['Coords'], $m, PREG_SET_ORDER) >= 3) {
      $n = count($m);
      $sum = 0.0;
      for ($i = 0; $i < $n; $i++) {
        $next = $m[($i + 1) % $n];
        $sum += (float)$m[$i][1] * (float)$next[2] - (float)$next[1] * (float)$m[$i][2];
      }
      $data['NumCoords'] = $n;
      $data['Area'] = round(abs($sum) / 2.0);
    }
    // zmc reads thresholds as a percentage of the zone when Coords have decimals. A value
    // over 100 is a pixel count, so convert it with the zone's size in pixels. An edit that
    // sends no Coords is measured against the zone's stored Coords and Area.
    $fields = array('MinAlarmPixels', 'MaxAlarmPixels', 'MinFilterPixels', 'MaxFilterPixels', 'MinBlobPixels', 'MaxBlobPixels');
    $pixelCounts = array_filter($fields, function($field) use ($data) {
      return isset($data[$field]) and is_numeric($data[$field]) and floatval($data[$field]) > 100;
    });
    if (count($pixelCounts)) {
      if (isset($data['Coords'])) {
        $coords = $data['Coords'];
        $area = isset($data['Area']) ? $data['Area'] : 0;
      } else {
        $coords = $this->id ? $this->field('Coords') : null;
        $area = $this->id ? $this->field('Area') : 0;
      }
      if (is_string($coords) and strpos($coords, '.') !== false and $area > 0) {
        $monitorId = isset($data['MonitorId']) ? $data['MonitorId'] : ($this->id ? $this->field('MonitorId') : null);
        $monitor = $monitorId ? $this->Monitor->find('first', array('conditions' => array('Id' => $monitorId))) : null;
        $row = $monitor ? $monitor['Monitor'] : array();
        // Without a typed size the picture is the last one zmc saw
        $size = (empty($row['Width']) or empty($row['Height'])) ? array('LastWidth', 'LastHeight') : array('Width', 'Height');
        if (!empty($row[$size[0]]) and !empty($row[$size[1]])) {
          $pixels = $area / 10000.0 * $row[$size[0]] * $row[$size[1]];
          foreach ($pixelCounts as $field) {
            $data[$field] = min(100, round(floatval($data[$field]) / $pixels * 100, 2));
          }
        }
      }
    }
    return true;
  }

  public function checkMonitorId($data) {
    if ( !$this->Monitor->find('first', array('conditions'=>array('Id'=>$data['MonitorId']))) ) {
      //$this->invalidate('MonitorId', 'Invalid Monitor Id');
      return false;
    }
    return true;
  }
}
