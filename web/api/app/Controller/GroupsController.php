<?php
App::uses('AppController', 'Controller');
/**
 * Groups Controller
 *
 * @property Group $Group
 * @property PaginatorComponent $Paginator
 */
class GroupsController extends AppController {
/**
 * Components
 *
 * @var array
 */
	public $components = array('Paginator', 'RequestHandler');

  public function beforeFilter() {
    parent::beforeFilter();
    global $user;
    # We already tested for auth in appController, so we just need to test for specific permission
    $canView = (!$user) || $user->canView('Groups');
    if ( !$canView ) {
      throw new UnauthorizedException(__('Insufficient Privileges'));
      return;
    }
    require_once __DIR__ .'/../../../includes/Group.php';
  }

  # Group membership decides per-monitor access, so require edit on every monitor moved.
  # Groups_Monitors has a foreign key to Monitors, so a monitor id that matches no row is
  # refused here instead of by MySQL as a 500.
  private function requireMembershipEdit($monitorIds) {
    $monitorIds = array_unique(array_map('intval', $monitorIds));
    if (!ZM\Group::canEditMembership($monitorIds)) {
      throw new UnauthorizedException(__('Insufficient Privileges'));
    }
    if ($monitorIds and $this->Group->Monitor->find('count', array(
        'conditions' => array('Monitor.Id' => $monitorIds), 'recursive' => -1)) != count($monitorIds)) {
      throw new NotFoundException(__('Invalid monitor'));
    }
  }

  # The web UI hides a group none of whose monitors the user may view
  # (ZM\Group::canView); the API does the same.
  private function canViewGroup($groupId) {
    global $user;
    if (!$user) return true;
    $group = new ZM\Group($groupId);
    return $group->canView($user);
  }

  private function viewableGroups($groups) {
    $viewable = array();
    foreach ($groups as $group) {
      if ($this->canViewGroup($group['Group']['Id'])) $viewable[] = $group;
    }
    return $viewable;
  }

  # Drop monitors the user may not view from each group's Monitor list.
  private function filterGroupMonitors($groups) {
    $condition = $this->viewableMonitorCondition('Monitor.Id');
    $allowed = count($condition) ? $condition['Monitor.Id'] : null;
    $deleted = $this->Group->Monitor->find('list', array(
      'fields' => array('Id', 'Id'),
      'conditions' => array('Monitor.Deleted' => 1),
    ));
    foreach ($groups as &$group) {
      if (!isset($group['Monitor'])) continue;
      $group['Monitor'] = array_values(array_filter($group['Monitor'], function($m) use ($allowed, $deleted) {
        return !isset($deleted[$m['Id']]) and ($allowed === null or in_array($m['Id'], $allowed));
      }));
      foreach ($group['Monitor'] as $key => $m) {
        $group['Monitor'][$key] = $this->hideRowCredentials($m);
      }
    }
    return $groups;
  }

/**
 * index method
 *
 * @return void
 */
	public function index() {
		$this->Group->recursive = 0;

    if ( $this->request->params['named'] ) {
      $this->FilterComponent = $this->Components->load('Filter');
      // Groups_Monitors is joined below and has an Id column too, so write Group.Id.
      $named = $this->FilterComponent->qualifyFields($this->request->params['named'], array('Group' => array_keys($this->Group->schema())));
      $conditions = $this->FilterComponent->buildFilter($named, array_keys($this->Group->schema()));
    } else {
      $conditions = array();
    }

    $find_array = array(
      'conditions' => &$conditions,
      'contain'    => array('Monitor'),
      'joins'      => array(
        array(
          'table' => 'Groups_Monitors',
          'type'  => 'left',
          'conditions' => array(
            'Groups_Monitors.GroupId = Group.Id',
          ),
        ),
      ),
      'group' => '`Group`.`Id`',
    );

		$groups = $this->filterGroupMonitors($this->viewableGroups($this->Group->find('all', $find_array)));
		$this->set(array(
			'groups' => $groups,
			'_serialize' => array('groups')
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
		$this->Group->recursive = -1;
		if (!$this->Group->exists($id)) {
			throw new NotFoundException(__('Invalid group'));
		}
		$options = array('conditions' => array('Group.' . $this->Group->primaryKey => $id));
		$group = $this->Group->find('first', $options);
		if (!$this->canViewGroup($id)) {
			throw new NotFoundException(__('Invalid group'));
		}
		$this->set(array(
			'group' => $group,
			'_serialize' => array('group')
		));
	}

/**
 * add method
 *
 * @return void
 */
	public function add() {
		if ( !$this->request->is('post') ) {
			throw new BadRequestException(__('Invalid method. Should be post'));
			return;
		}
		if ( $this->request->is('post') ) {

      global $user;
      # We already tested for auth in appController,
      # so we just need to test for specific permission
      $canEdit = (!$user) || $user->canEdit('Groups');
      if ( !$canEdit ) {
        throw new UnauthorizedException(__('Insufficient Privileges'));
        return;
      }

      $monitorIds = $this->requestField('Group', 'MonitorIds');
      if ( is_array($monitorIds) ) $monitorIds = implode(',', array_filter($monitorIds, 'is_numeric'));
      if ( is_string($monitorIds) and $monitorIds !== '' and ! isset($this->request->data['Monitor']) ) {
        $this->request->data['Monitor'] = explode(',', $monitorIds);
        unset($this->request->data['MonitorIds']);
        if ( isset($this->request->data['Group']) and is_array($this->request->data['Group']) ) unset($this->request->data['Group']['MonitorIds']);
      }
      $monitorIds = $this->requestAssociatedIds('Group', 'Monitor');
      if ($monitorIds) $this->requireMembershipEdit($monitorIds);
      $this->pinRequestId($this->Group, null);
			$this->Group->create();

      if ( $this->Group->saveAssociated($this->request->data, array('atomic'=>true)) ) {
        $this->set(array(
          'message' => 'Saved',
          'id' => $this->Group->id,
          '_serialize' => array('message', 'id')
        ));
        return;
      } else {
        ZM\Error("Failed to save Group");
        $this->response->statusCode(400);
        $this->set(array(
          'message' => $this->Group->validationErrors ? $this->Group->validationErrors : 'Error',
          'id' => null,
          '_serialize' => array('message', 'id')
        ));
        return;
      }
    } # end if post
	} # end add

/**
 * edit method
 *
 * @throws NotFoundException
 * @param string $id
 * @return void
 */
	public function edit( $id = null ) {
		if ( !$this->Group->exists($id) ) {
			throw new NotFoundException(__('Invalid group'));
		}
		$this->request->allowMethod('post', 'put');
    $message = '';
		if ( $this->request->is(array('post', 'put'))) {
      global $user;
      # We already tested for auth in appController,
      # so we just need to test for specific permission
      $canEdit = (!$user) || $user->canEdit('Groups');
      if ( !$canEdit ) {
        throw new UnauthorizedException(__('Insufficient Privileges'));
        return;
      }
      $this->pinRequestId($this->Group, $id);
      $group = new ZM\Group($id);
      $moved = array();
      $monitorIds = $this->requestField('Group', 'MonitorIds');
      if ( (is_array($monitorIds) or (is_string($monitorIds) and $monitorIds !== '')) and !isset($this->request->data['Monitor']) ) {
        $this->request->data['Monitor'] = is_array($monitorIds) ? $monitorIds : explode(',', $monitorIds);
        unset($this->request->data['MonitorIds']);
        if ( isset($this->request->data['Group']) and is_array($this->request->data['Group']) ) unset($this->request->data['Group']['MonitorIds']);
      }
      $newIds = $this->requestAssociatedIds('Group', 'Monitor', true);
      if ($newIds !== null) {
        $oldIds = dbFetchAll('SELECT `MonitorId` FROM `Groups_Monitors` WHERE `GroupId`=?', 'MonitorId', array($id));
        $moved = array_merge(array_diff($oldIds, $newIds), array_diff($newIds, $oldIds));
      }
      $parentId = $this->requestField('Group', 'ParentId');
      # A parent loop makes the group code recurse forever.
      for ($ancestor = (is_scalar($parentId) ? $parentId : null), $seen = array(); $ancestor and !isset($seen[$ancestor]); $ancestor = $this->Group->field('ParentId', array('Group.Id' => $ancestor))) {
        if ($ancestor == $id) {
          throw new BadRequestException(__('A group cannot be placed under itself or one of its own groups'));
        }
        $seen[$ancestor] = true;
      }
      # Re-parenting moves every monitor of this group and its children between ancestors.
      # A ParentId of null is a move too: it takes the group to the top level, out from
      # under a parent whose permissions covered its monitors. refs GHSA-92wc-2pcv-rvxw
      if ($this->requestHasField('Group', 'ParentId') and ($parentId != $group->ParentId())) {
        $moved = array_merge($moved, $group->MonitorIds());
      }
      $this->requireMembershipEdit($moved);
			if ( $this->Group->save($this->request->data) ) {
        $message = 'Saved';
      } else {
        $message = $this->Group->validationErrors ? $this->Group->validationErrors : 'Error';
        $this->response->statusCode(400);
			}
		} # end if post/put

		$group = $this->Group->findById($id);
		$this->set(array(
			'message' => $message,
			'group' => $group,
			'_serialize' => array('message', 'group')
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
		$this->Group->id = $id;
		if ( !$this->Group->exists() ) {
			throw new NotFoundException(__('Invalid group'));
		}
		$this->request->allowMethod('post', 'delete');

    global $user;
    # We already tested for auth in appController,
    # so we just need to test for specific permission
    $canEdit = (!$user) || $user->canEdit('Groups');
    if ( !$canEdit ) {
      throw new UnauthorizedException(__('Insufficient Privileges'));
      return;
    }
    # Deleting a group removes its monitors from it, which can lift a deny on them.
    $group = new ZM\Group($id);
    $this->requireMembershipEdit($group->MonitorIds());
    # Children move up to this group's parent, as deleting one in the web ui does.
    $ds = $this->Group->getDataSource();
    $ds->begin();
    $this->Group->query('UPDATE `Groups` SET `ParentId`=? WHERE `ParentId`=?', array($group->ParentId(), $id));

		if ( $this->Group->delete() ) {
      $ds->commit();
      $this->set(array(
        'message' => 'Deleted',
        '_serialize' => array('message'),
      ));
      return;
		} else {
      $ds->rollback();
      throw new InternalErrorException(__('The group could not be deleted.'));
		}
  } // end function delete
  
  // returns monitor associations
  public function associations() {
    $this->Group->recursive = -1;
    $groups = $this->Group->find('all', array(
                                        'contain'=> array(
                                          'Monitor' => array(
                                            'fields'=>array('Id','Name')
                                          )
                                        )
                                      )
                                );
            $groups = $this->filterGroupMonitors($this->viewableGroups($groups));
            $this->set(array(
                    'groups' => $groups,
                    '_serialize' => array('groups')
            ));
  } // end associations

} // end class GroupController
