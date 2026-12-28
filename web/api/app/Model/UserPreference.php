<?php
App::uses('AppModel', 'Model');
/**
 * UserPreference Model
 *
 * @property User $User
 */
class UserPreference extends AppModel {

/**
 * Use table
 *
 * @var mixed False or table name
 */
	public $useTable = 'User_Preferences';

/**
 * Primary key field
 *
 * @var string
 */
	public $primaryKey = 'Id';

/**
 * Validation rules
 *
 * @var array
 */
	public $validate = array(
		'UserId' => array(
			'exists' => array(
				'rule' => array('userExists'),
				'message' => 'UserId does not match a user',
			),
			'numeric' => array(
				'rule' => array('numeric'),
				//'message' => 'Your custom message here',
				//'allowEmpty' => false,
				//'required' => false,
				//'last' => false, // Stop validation after this rule
				//'on' => 'create', // Limit validation to 'create' or 'update' operations
			),
			//'notEmpty' => array(
				//'rule' => array('notEmpty'),
				//'message' => 'Your custom message here',
				//'allowEmpty' => false,
				//'required' => false,
				//'last' => false, // Stop validation after this rule
				//'on' => 'create', // Limit validation to 'create' or 'update' operations
		),
		'Name' => array(
			'uniquePerUser' => array(
				'rule' => array('nameFreeForUser'),
				'message' => 'Name already used by the same user',
			),
		),
	);

	// User_Preferences is unique on (UserId, Name), so saving a name the user already has is a
	// duplicate key error. Refuse it as a validation error. An edit may leave UserId out when an
	// administrator changes only the name, so take the owner from the stored row.
	public function nameFreeForUser($check) {
		$name = reset($check);
		if (empty($this->data[$this->alias])) return true;
		$data = $this->data[$this->alias];
		$userId = array_key_exists('UserId', $data) ? $data['UserId'] : null;
		$id = array_key_exists($this->primaryKey, $data) ? $data[$this->primaryKey] : $this->id;
		if (($userId === null or $userId === '') and !empty($id)) {
			$row = $this->find('first', array(
				'conditions' => array($this->alias.'.'.$this->primaryKey => $id),
				'recursive' => -1,
			));
			if ($row and isset($row[$this->alias]['UserId'])) $userId = $row[$this->alias]['UserId'];
		}
		if (!is_scalar($name) or $name === '' or !is_scalar($userId) or $userId === '') return true;
		$conditions = array(
			$this->alias.'.UserId' => $userId,
			$this->alias.'.Name' => $name,
		);
		if (!empty($id)) $conditions[$this->alias.'.'.$this->primaryKey.' !='] = $id;
		return $this->find('count', array('conditions' => $conditions, 'recursive' => -1)) === 0;
	}

	// User_Preferences.UserId is a foreign key to Users, so a user that does not exist is refused
	// here instead of by MySQL as a 500. With authentication off the session user has Id 0.
	public function userExists($check) {
		$value = reset($check);
		if ($value === null or $value === '') return true;
		// AppModel::beforeValidate() already refuses a non-empty array.
		if (!is_scalar($value)) return true;
		return (bool)$this->User->find('first', array('conditions' => array('User.Id' => $value), 'recursive' => -1));
	}

	//The Associations below have been created with all possible keys, those that are not needed can be removed

/**
 * belongsTo associations
 *
 * @var array
 */
	public $belongsTo = array(
		'User' => array(
			'className' => 'User',
			'foreignKey' => 'UserId',
			'conditions' => '',
			'fields' => '',
			'order' => ''
		)
	);

	public $recursive = -1;
}
