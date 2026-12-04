<?php
App::uses('AppModel', 'Model');
/**
 * Model CameraModel
 *
 * @property Name $Name
 * @property ManufacturerId $ManufacturerId
 */
class CameraModel extends AppModel {

/**
 * Use table
 *
 * @var mixed False or table name
 */
	public $useTable = 'Models';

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

	public $recursive = -1;

/**
 * Validation rules
 *
 * @var array
 */
	public $validate = array(
		'Name' => array(
			'notBlank' => array(
				'rule' => array('notBlank'),
				// The column has no default, so a model added without a name is refused by MySQL.
				'required' => 'create',
				'message' => 'Name is required',
				'last' => true),
			'unique' => array(
				'rule' => array('isUniquePerManufacturer'),
				'message' => 'That manufacturer already has a model with that name')),
		'ManufacturerId' => array(
			'exists' => array(
				'rule' => array('manufacturerExists'),
				'message' => 'ManufacturerId does not match a manufacturer',
				'last' => true),
			'unique' => array(
				'rule' => array('isUniquePerManufacturer'),
				'message' => 'That manufacturer already has a model with that name')),
		'Id' => array(
			'numeric' => array(
				'rule' => array('numeric'),
				//'message' => 'Your custom message here',
				//'allowEmpty' => false,
				//'required' => false,
				//'last' => false, // Stop validation after this rule
				//'on' => 'create', // Limit validation to 'create' or 'update' operations
			),
		),
	);

	// Models.ManufacturerId has no foreign key, so an id that matches no manufacturer was saved and left a model
	// that no manufacturer lists. Empty means none.
	public function manufacturerExists($check) {
		$value = reset($check);
		// AppModel::beforeValidate() already refuses a non-empty array.
		if ($value === null or $value === '' or !is_scalar($value)) return true;
		// An edit that sends back the value the row already holds changes nothing.
		if ($this->id and (string)$this->field('ManufacturerId') === (string)$value) return true;
		return (bool)$this->Manufacturer->find('first', array('conditions' => array('Manufacturer.Id' => $value), 'recursive' => -1));
	}

	public function isUniquePerManufacturer($check) {
		$row = array();
		foreach (array('Name', 'ManufacturerId') as $field) {
			$row[$field] = array_key_exists($field, $this->data[$this->alias])
				? $this->data[$this->alias][$field]
				: ($this->id ? $this->field($field) : null);
		}
		if ($row['ManufacturerId'] === null or $row['ManufacturerId'] === '') return true;
		// AppModel::beforeValidate() already refuses an array.
		foreach ($row as $value) {
			if ($value !== null and !is_scalar($value)) return true;
		}
		$conditions = array('CameraModel.Name' => $row['Name'], 'CameraModel.ManufacturerId' => $row['ManufacturerId']);
		if ($this->id) $conditions['CameraModel.Id !='] = $this->id;
		return $this->find('count', array('conditions' => $conditions)) === 0;
	}

	//The Associations below have been created with all possible keys, those that are not needed can be removed

/**
 * hasMany associations
 *
 * @var array
 */
	public $belongsTo = array(
		'Manufacturer' => array(
			'className' => 'Manufacturer',
			'foreignKey' => 'ManufacturerId',
		),
  );
  //var $actsAs = array( 'Containable' );
}
