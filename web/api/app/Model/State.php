<?php
App::uses('AppModel', 'Model');
/**
 * State Model
 *
 */
class State extends AppModel {

/**
 * @var mixed False or table name
 */
	public $useTable = 'States';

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

/**
 * Validation rules. States are keyed by Id; Name is what zmpkg.pl and
 * states/change/<name> use, so it must be set and unique.
 *
 * @var array
 */
	public $validate = array(
		'Name' => array(
			'notBlank' => array(
				'rule' => array('notBlank'),
				'required' => 'create',
				'message' => 'A state needs a name',
			),
			'isUnique' => array(
				'rule' => array('isUnique'),
				'message' => 'A state with this name already exists',
			),
			// zmpkg.pl treats these names as commands, so such a state could never be applied
			'notReserved' => array(
				'rule' => array('custom', '/^(?!(?:start|stop|restart|status|logrot|version)$)/'),
				'message' => 'A run state cannot be named start, stop, restart, status, logrot or version',
			),
		),
		// The column has no default, so a state added without one is refused by MySQL.
		'Definition' => array(
			'required' => array(
				'rule' => array('definitionFits'),
				'required' => 'create',
				'allowEmpty' => true,
				'message' => 'A state needs a Definition',
			),
		),
	);

	// Names are trimmed before the notBlank, reserved and duplicate rules run, as in the web action.
	public function beforeValidate($options = array()) {
		if (isset($this->data[$this->alias]['Name'])) {
			$this->data[$this->alias]['Name'] = is_string($this->data[$this->alias]['Name'])
				? trim($this->data[$this->alias]['Name']) : '';
		}
		return parent::beforeValidate($options);
	}

	// The built-in maxLength rule throws a TypeError for a list; AppModel::beforeValidate() refuses it.
	public function definitionFits($check) {
		$value = reset($check);
		return !is_scalar($value) or mb_strlen((string)$value) <= 65535;
	}

	// Deleting the active state would leave none active, so events would be recorded with no
	// StateId. Fall back to default, as the console and zmpkg.pl do.
	public function afterDelete() {
		if (!$this->find('count', array('conditions' => array('State.IsActive' => 1), 'recursive' => -1))) {
			$this->updateAll(array('State.IsActive' => 1), array('State.Name' => 'default'));
		}
	}

}
