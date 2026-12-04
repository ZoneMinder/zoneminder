<?php
App::uses('AppController', 'Controller');
/**
 * UserPreference Controller
 *
 * @property UserPreference $UserPreference
 */
class UserPreferenceController extends AppController {

/**
 * Components
 *
 * @var array
 */
	public $components = array('RequestHandler');

  # A preference belongs to the user who set it, so ownership is the permission:
  # everyone may manage their own, and nobody else's. Requiring System instead
  # let any System account read and overwrite another user's preferences, and
  # stopped ordinary users saving theirs at all, which is what the montage layout
  # in montage_common.js does through this controller.

/**
 * The authenticated user's id, or null when authentication is off.
 */
  private function currentUserId() {
    global $user;
    return $user ? $user->Id() : null;
  }

/**
 * Restrict a row to the caller. A System Edit account may manage anyone's, so
 * that an administrator can still clear a broken preference.
 *
 * @throws UnauthorizedException
 */
  private function assertOwned($id) {
    global $user;
    if (!$user) return;
    if ($user->System() == 'Edit') return;
    $row = $this->UserPreference->find('first', array(
      'conditions' => array('UserPreference.'.$this->UserPreference->primaryKey => $id)
    ));
    if (!$row or ($row['UserPreference']['UserId'] != $user->Id())) {
      throw new UnauthorizedException(__('Insufficient Privileges'));
    }
  }

/**
 * index method
 *
 * @return void
 */
	public function index() {
		$this->UserPreference->recursive = -1;
    if ( $this->request->params['named'] ) {
      $this->FilterComponent = $this->Components->load('Filter');
      $conditions = $this->FilterComponent->buildFilter($this->request->params['named'], array_keys($this->UserPreference->schema()));
    } else {
      $conditions = array();
    }

    global $user;
    if ($user and ($user->System() != 'Edit')) {
      $conditions['UserPreference.UserId'] = $user->Id();
    }

    $find_array = array(
      'conditions' => &$conditions,
    );
    $user_preferences = $this->UserPreference->find('all', $find_array);
    $this->set(array(
      'user_preferences' => $user_preferences,
      '_serialize' => array('user_preferences')
    ));
	}

/**
 * view method
 *
 * @throws NotFoundException
 * @param string $id
 * @return void
 */
	public function view($id = null) {
		$this->UserPreference->recursive = -1;
		if (!$this->UserPreference->exists($id)) {
			throw new NotFoundException(__('Invalid user preference'));
		}
		$this->assertOwned($id);
		$options = array('conditions' => array('UserPreference.' . $this->UserPreference->primaryKey => $id));
		$user_preference = $this->UserPreference->find('first', $options);
		$this->set(array(
			'user_preference' => $user_preference,
			'_serialize' => array('user_preference')
		));
	}

/**
 * add method
 *
 * @return void
 */
	public function add() {
    $this->request->allowMethod('post');
    $data = $this->request->data;
    if ($this->RequestHandler->requestedWith('json')) {
      $data = $this->request->input('json_decode', true) ;
    }
    $message = '';
		if ($this->request->is('post')) {
      # save() writes the row named by an Id in the data and prefers a nested
      # UserPreference array over the flat fields, so use the flat fields only.
      if (is_array($data) and isset($data['UserPreference']) and is_array($data['UserPreference'])) {
        $data = $data['UserPreference'];
      }
      # The client sends its own UserId; taking it on trust would let anyone
      # write a preference for another account.
      $own = $this->currentUserId();
      if ($own !== null and is_array($data)) $data['UserId'] = $own;
      if (!is_array($data) or !isset($data['UserId']) or !isset($data['Name'])
          or !is_scalar($data['Name']) or !is_scalar($data['UserId'])) {
        throw new BadRequestException(__('UserId and Name are required'));
      }
      # Save only the expected fields: Cake's set() prefers a nested
      # UserPreference entry over the flat keys, and an Id would pick the row.
      $row = array('UserPreference' => array('UserId' => $data['UserId'], 'Name' => $data['Name']));
      if (isset($data['Value']) and is_scalar($data['Value'])) $row['UserPreference']['Value'] = $data['Value'];
      $exists = $this->UserPreference->find('first', ['conditions'=>['UserId'=>$data['UserId'],'Name'=>$data['Name']]]);
      if ($exists) {
        $this->UserPreference->id = $exists['UserPreference']['Id'];
        $rc = $this->UserPreference->save($row);
      } else {
        $this->UserPreference->create();
        $rc = $this->UserPreference->save($row);
      }
      if ($rc) {
        $message = 'Success';
      } else {
        $message = 'Failure';
        ZM\Warning(json_encode($this->UserPreference->validationErrors));
        $this->response->statusCode(400);
      }
    } else {
      throw new BadRequestException(__('POST required'));
    }
    $this->set(array(
      'message' => $message,
      '_serialize' => array('message')
    ));
	}

/**
 * edit method
 *
 * @throws NotFoundException
 * @param string $id
 * @return void
 */
	public function edit($id = null) {
		$this->request->allowMethod('post', 'put');
		if (!$this->UserPreference->exists($id)) {
			throw new NotFoundException(__('Invalid user_preference'));
		}
		$this->assertOwned($id);
		$message = '';
		if ($this->request->is(array('post', 'put'))) {
			$data = $this->request->data;
			if (isset($data['UserPreference'])) {
				$data = $data['UserPreference'];
			}
			if (!is_array($data)) {
				throw new BadRequestException(__('UserPreference must be an object'));
			}
			// Save a row built here: Cake's set() takes a nested UserPreference entry
			// in place of the flat keys, so one left in the body would replace the Id
			// and UserId set here and write somebody else's row.
			$row = array();
			foreach (array('UserId', 'Name', 'Value') as $field) {
				if (array_key_exists($field, $data)) $row[$field] = $data[$field];
			}
			// The row is the one in the URL, whatever Id the body names.
			$row['Id'] = $id;
			global $user;
			if ($user and ($user->System() != 'Edit')) {
				$row['UserId'] = $user->Id();
			}
			if ($this->UserPreference->save($row)) {
				$message = 'Saved';
			} else {
				$this->response->statusCode(400);
				$message = $this->UserPreference->validationErrors ? $this->UserPreference->validationErrors : 'Error';
			}
		} else {
			$options = array('conditions' => array('UserPreference.'.$this->UserPreference->primaryKey => $id));
			$this->request->data = $this->UserPreference->find('first', $options);
		}
		$this->set(array(
			'message' => $message,
			'_serialize' => array('message')
		));
	}

/**
 * delete method
 *
 * @throws NotFoundException
 * @param string $id
 * @return void
 */
	public function delete($id = null) {
		$this->UserPreference->id = $id;
		if (!$this->UserPreference->exists()) {
			throw new NotFoundException(__('Invalid user_preference'));
		}
		$this->assertOwned($id);
		$this->request->allowMethod('post', 'delete');
		if ($this->UserPreference->delete()) {
			$this->set(array(
				'message' => 'Deleted',
				'_serialize' => array('message'),
			));
			return;
		} else {
			throw new InternalErrorException(__('The user_preference could not be deleted.'));
		}
	}
}
