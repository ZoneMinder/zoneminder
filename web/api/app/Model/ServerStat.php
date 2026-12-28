<?php
App::uses('AppModel', 'Model');
/**
 * Server_Stat Model
 *
 * @property Event $Event
 * @property Zone $Zone
 */
class ServerStat extends AppModel {

/**
 * Use table
 *
 * @var mixed False or table name
 */
	public $useTable = 'Server_Stats';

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
	public $displayField = 'TimeStamp';

	public $recursive = -1;

/**
 * Validation rules
 *
 * @var array
 */
	public $validate = array(
		'ServerId' => array(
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

	// TimeStamp is ON UPDATE CURRENT_TIMESTAMP: an edit that leaves it out would move the row to now.
	public function beforeSave($options = array()) {
		if ($this->id and !isset($this->data[$this->alias]['TimeStamp'])) {
			$row = $this->find('first', array(
				'conditions' => array($this->alias.'.'.$this->primaryKey => $this->id),
				'fields' => array($this->alias.'.TimeStamp'),
				'recursive' => -1,
			));
			if ($row) $this->data[$this->alias]['TimeStamp'] = $row[$this->alias]['TimeStamp'];
		}
		return true;
	}

	//The Associations below have been created with all possible keys, those that are not needed can be removed
}
