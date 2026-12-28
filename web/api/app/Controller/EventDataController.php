<?php
App::uses('AppController', 'Controller');
require_once __DIR__ .'/../../../includes/Event.php';
/**
 * EventData Controller
 *
 * @property EventData $EventData
 */
class EventDataController extends AppController {

/**
 * Components
 *
 * @var array
 */
	public $components = array('RequestHandler');

  public function beforeFilter() {
    parent::beforeFilter();
    global $user;
    # We already tested for auth in appController, so we just need to test for specific permission
    $canView = (!$user) || ($user->canView('Events'));
    if (!$canView) {
      throw new UnauthorizedException(__('Insufficient Privileges'));
      return;
    }
  }

  # Event_Data mutation requires Events=Edit (beforeFilter only guarantees
  # Events != None) plus the per-monitor ACL on the row being changed, so a
  # user denied a monitor cannot alter that monitor's event data by Id.
  private function requireEventDataEdit($id) {
    global $user;
    if ( $user and (!$user->canEdit('Events')) ) {
      throw new UnauthorizedException(__('Insufficient Privileges'));
    }
    $allowedMonitors = ($user and $user->unviewableMonitorIds()) ? $user->viewableMonitorIds() : null;
    if ( $allowedMonitors !== null ) {
      $this->EventData->recursive = -1;
      $row = $this->EventData->find('first', array(
        'conditions' => array($this->EventData->alias.'.'.$this->EventData->primaryKey => $id),
      ));
      $monitorId = $row ? $row[$this->EventData->alias]['MonitorId'] : null;
      if ( !in_array($monitorId, $allowedMonitors) ) {
        throw new UnauthorizedException(__('Insufficient Privileges'));
      }
    }
  }

  # Event_Data being added or re-pointed names its event and monitor in the request
  # data. Require edit on that event and access to that monitor, or a user could
  # attach data to a denied monitor's event.
  # The ids are read with requestField(), the way save() will read them: an empty
  # EventData makes save() take the top-level fields, so they must be checked too.
  private function requireRequestEventDataEdit($required) {
    $eventId = $this->requestField('EventData', 'EventId');
    $monitorId = $this->requestField('EventData', 'MonitorId');
    if ($eventId === null) {
      if ($required) throw new BadRequestException(__('EventId is required'));
    } else {
      $this->loadModel('Event');
      $this->Event->recursive = -1;
      $event = $this->Event->find('first', array('conditions' => array('Event.Id' => $eventId)));
      if (!$event) {
        throw new NotFoundException(__('Invalid event'));
      }
      $event = new ZM\Event($event['Event']);
      if (!$event->canEdit()) {
        throw new UnauthorizedException(__('Insufficient Privileges'));
      }
    }
    if ($monitorId !== null) {
      global $user;
      $allowedMonitors = ($user and $user->unviewableMonitorIds()) ? $user->viewableMonitorIds() : null;
      if ($allowedMonitors !== null and !in_array($monitorId, $allowedMonitors)) {
        throw new UnauthorizedException(__('Insufficient Privileges'));
      }
    }
  }

/**
 * index method
 *
 * @return void
 */
	public function index() {
		$this->EventData->recursive = -1;
    if ( $this->request->params['named'] ) {
      $this->FilterComponent = $this->Components->load('Filter');
      $conditions = $this->FilterComponent->buildFilter($this->request->params['named'], array_keys($this->EventData->schema()));
    } else {
      $conditions = array();
    }

    # Event_Data carries its own MonitorId, so the per-monitor ACL that
    # EventsController applies via Event.MonitorId can be applied directly here.
    # Without it any user with Events != None reads event data for cameras they
    # are explicitly denied.
    global $user;
    $monitorCondition = $this->viewableMonitorCondition($this->EventData->alias.'.MonitorId');
    if ( count($monitorCondition) ) {
      $conditions[] = $monitorCondition;
    }

    $find_array = array(
      'conditions' => &$conditions,
    );
    $event_data = $this->EventData->find('all', $find_array);
    $this->set(array(
      'event_data' => $event_data,
      '_serialize' => array('event_data')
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
		$this->EventData->recursive = -1;
		if (!$this->EventData->exists($id)) {
			throw new NotFoundException(__('Invalid event data'));
		}
    global $user;
    $conditions = array($this->EventData->alias.'.'.$this->EventData->primaryKey => $id);
    $conditions += $this->viewableMonitorCondition($this->EventData->alias.'.MonitorId');
		$event_data = $this->EventData->find('first', array('conditions' => $conditions));
    if ( !$event_data ) {
      # exists() above proved the row is present, so an empty result here means
      # the per-monitor ACL filtered it out: the caller is denied this monitor.
      throw new UnauthorizedException(__('Insufficient Privileges'));
    }
		$this->set(array(
			'event_data' => $event_data,
			'_serialize' => array('event_data')
		));
	}

/**
 * add method
 *
 * @return void
 */
	public function add() {
		if (!$this->request->is('post')) {
			throw new BadRequestException(__('Invalid method. Should be post'));
		}
		global $user;
		if ($user and (!$user->canEdit('Events'))) {
			throw new UnauthorizedException(__('Insufficient Privileges'));
		}
		$this->requireRequestEventDataEdit(true);
		$this->pinRequestId($this->EventData, null);
		$this->EventData->create();
		if ($this->EventData->save($this->request->data)) {
			$message = 'Saved';
		} else {
			$message = $this->EventData->validationErrors ? $this->EventData->validationErrors : 'Error';
			$this->response->statusCode(400);
		}
		$this->set(array(
			'message' => $message,
			'id' => $this->EventData->id,
			'_serialize' => array('message', 'id')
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
		if (!$this->EventData->exists($id)) {
			throw new NotFoundException(__('Invalid event_data'));
		}
		$this->requireEventDataEdit($id);
		$this->request->allowMethod('post', 'put');
		$this->pinRequestId($this->EventData, $id);
		$this->requireRequestEventDataEdit(false);
		if ($this->EventData->save($this->request->data)) {
			$message = 'Saved';
		} else {
			$message = $this->EventData->validationErrors ? $this->EventData->validationErrors : 'Error';
			$this->response->statusCode(400);
		}
		$this->set(array(
			'message' => $message,
			'event_data' => $this->EventData->findById($id),
			'_serialize' => array('message', 'event_data')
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
		$this->EventData->id = $id;
		if (!$this->EventData->exists()) {
			throw new NotFoundException(__('Invalid event_data'));
		}
		$this->request->allowMethod('post', 'delete');
		$this->requireEventDataEdit($id);
		if ($this->EventData->delete()) {
			$this->set(array(
				'message' => 'Deleted',
				'_serialize' => array('message'),
			));
			return;
		} else {
			throw new InternalErrorException(__('The event_data could not be deleted.'));
		}
	}}
