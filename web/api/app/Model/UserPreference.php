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
	);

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
