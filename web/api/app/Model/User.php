<?php
App::uses('AppModel', 'Model');
/**
 * User Model
 *
 */
class User extends AppModel {

  // Set by beforeSave(), so a null sent for them is not refused.
  public $serverSetColumns = array('TokenMinExpiry');

    public $validate = array(
        'Username' => array(
            'required' => array(
                'rule' => array('notBlank'),
                'required' => 'create',
                'message' => 'A username is required'
            ),
            'unique' => array(
                'rule' => array('uniqueUsername'),
                'message' => 'This username is already in use'
            ),
            'length' => array(
                'rule' => array('maxLength', 64),
                'message' => 'A username is at most 64 characters'
            )
        ),
        'Password' => array(
            'required' => array(
                'rule' => array('notBlank'),
                'required' => 'create',
                'message' => 'A password is required'
            ),
            'acceptable' => array(
                'rule' => array('acceptablePassword')
            )
        ),
        'RoleId' => array(
            'exists' => array(
                'rule' => array('roleExists'),
                'message' => 'RoleId does not match a role'
            )
        )
    );

    # Users.RoleId is a foreign key to User_Roles, so a role that does not exist is refused here
    # instead of by MySQL as a 500. Empty and null mean no role.
    public function roleExists($check) {
      $value = reset($check);
      if ($value === null or $value === '') return true;
      // AppModel::beforeValidate() already refuses a non-empty array.
      if (!is_scalar($value)) return true;
      return (bool)$this->Role->find('first', array('conditions' => array('Role.Id' => $value), 'recursive' => -1));
    }

    # Login compares usernames with LOWER() when ZM_CASE_INSENSITIVE_USERNAMES is on, so the API
    # must refuse a name that differs from an existing one only by case. With the option off the
    # column comparison is kept exactly as it was.
    public function uniqueUsername($check) {
      if (!defined('ZM_CASE_INSENSITIVE_USERNAMES') or !ZM_CASE_INSENSITIVE_USERNAMES) {
        return $this->isUnique($check);
      }
      $username = reset($check);
      if (!is_scalar($username)) return true;
      $rows = $this->query('SELECT Id FROM Users WHERE LOWER(Username) = LOWER(?) AND Id != ? LIMIT 1',
        array($username, $this->id ? $this->id : 0));
      return !$rows;
    }

    # The same check as the web interface (passwordProblem() in includes/auth.php):
    # true, or the reason as the validation message.
    public function acceptablePassword($check) {
      $problem = passwordProblem(reset($check));
      return ($problem === null) ? true : passwordProblemText($problem);
    }

    # beforeSave() stores a hash, which fits the column whatever the length of the password, so the
    # password is left out of AppModel's check of the column length.
    public function beforeValidate($options = array()) {
      if (!isset($this->data[$this->alias]['Password']) or !is_string($this->data[$this->alias]['Password'])) {
        return parent::beforeValidate($options);
      }
      $password = $this->data[$this->alias]['Password'];
      $this->data[$this->alias]['Password'] = '';
      $result = parent::beforeValidate($options);
      $this->data[$this->alias]['Password'] = $password;
      return $result;
    }

    function beforeFind($query) {
      if ( empty($query['fields']) ) {
        $schema = $this->schema();
        unset($schema['Password']);

        foreach (array_keys($schema) as $field) {
          $query['fields'][] = $this->alias . '.' . $field;
        }
        # A field list leaves out joined models unless they are named, so the Role went missing.
        $recursive = isset($query['recursive']) ? $query['recursive'] : $this->recursive;
        if ($recursive >= 0) {
          foreach (array_keys($this->belongsTo) as $assoc) {
            foreach (array_keys($this->{$assoc}->schema()) as $field) {
              $query['fields'][] = $assoc . '.' . $field;
            }
          }
        }
        return $query;
      }
      return parent::beforeFind($query);
    }

    public function beforeSave($options = array()) {
      $password = isset($this->data['User']['Password']) ? $this->data['User']['Password'] : null;
      if (is_string($password) and ($password !== '')) {
        $this->data['User']['Password'] = password_hash($password, PASSWORD_BCRYPT);
        # A password change revokes the user's existing API tokens: any token
        # issued before TokenMinExpiry is rejected by validateToken(), the same
        # mechanism the options page's revoke action uses. Without this a pre-
        # change access or refresh token keeps working after the password is
        # changed (refs GHSA-5w6w-qp25-2qqh).
        $this->data['User']['TokenMinExpiry'] = time();
      }
      return true;
    }  # end function beforeSave

/**
 * Use table
 *
 * @var mixed False or table name
 */
	public $useTable = 'Users';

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
	public $displayField = 'Username';


	//The Associations below have been created with all possible keys, those that are not needed can be removed

/**
 * belongsTo associations
 *
 * @var array
 */
	public $belongsTo = array(
    'Role' => array(
      'className' => 'Role',
      'foreignKey' => 'RoleId',
    ),
	);

/**
 * hasMany associations
 *
 * @var array
 */
	public $hasMany = array(
	);

}
