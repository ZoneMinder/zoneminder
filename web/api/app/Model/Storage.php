<?php
App::uses('AppModel', 'Model');
/**
 * Storage Model
 *
 * @property Event $Event
 * @property Zone $Zone
 */
class Storage extends AppModel {

/**
 * Use table
 *
 * @var mixed False or table name
 */
	public $useTable = 'Storage';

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
		// Only the characters the web console keeps in a storage Name and Path.
		'Name' => array(
			'notBlank' => array(
				'rule' => array('notBlank'),
				'required' => 'create',
				'message' => 'Storage area Name is required',
			),
			'characters' => array(
				'rule' => array('custom', '/^[\w\-\.\(\)\:\/ ]*$/uD'),
				'message' => 'Name may only hold letters, digits, space and - . ( ) : /',
			),
		),
		'ServerId' => array(
			'exists' => array(
				'rule' => array('serverExists'),
				'message' => 'ServerId does not match a server',
			),
		),
		'Path' => array(
			'notBlank' => array(
				'rule' => array('notBlank'),
				'required' => 'create',
				'message' => 'Storage area Path is required',
			),
			'characters' => array(
				'rule' => array('custom', '/^[\w\-\.\(\)\:\/ ]*$/uD'),
				'message' => 'Path may only hold letters, digits, space and - . ( ) : /',
			),
		),
	);

	//The Associations below have been created with all possible keys, those that are not needed can be removed

	// Storage.ServerId has no foreign key, so an id that matches no server was saved, and loading the storage area
	// then logs "No Server record found". Empty and 0 mean no server, as for a monitor's ServerId.
	public function serverExists($check) {
		$value = reset($check);
		// AppModel::beforeValidate() already refuses a non-empty array.
		if ($value === null or $value === '' or !is_scalar($value) or $value == 0) return true;
		// An edit that sends back the value the row already holds changes nothing.
		if ($this->id and (string)$this->field('ServerId') === (string)$value) return true;
		return (bool)$this->Server->find('first', array('conditions' => array('Server.Id' => $value), 'recursive' => -1));
	}

/**
 * hasMany associations
 *
 * @var array
 */
	public $belongsTo = array(
		'Server' => array(
			'className' => 'Server',
			'foreignKey' => 'ServerId',
			'dependent' => false,
			'conditions' => '',
			'fields' => '',
			'order' => '',
		)
	);
}
