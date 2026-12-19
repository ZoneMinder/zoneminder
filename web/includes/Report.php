<?php
namespace ZM;
require_once('database.php');
require_once('Object.php');

class Report extends ZM_Object {
  protected static $table = 'Reports';

	protected $defaults = array(
			'Id'            => null,
			'Name'          => '',
      'FilterId'      => null,
      'StartDateTime' => null,
      'EndDateTime'   => null,
      'Interval'      => '86400',
			);

  public static function find( $parameters = array(), $options = array() ) {
    return ZM_Object::_find(self::class, $parameters, $options);
  }

  public static function find_one( $parameters = array(), $options = array() ) {
    return ZM_Object::_find_one(self::class, $parameters, $options);
  }
  // Reports have no owner on this branch, so they are shared by everyone who may edit
  // events, as the save and delete actions require.
  public function canEdit($u=null) {
    global $user;
    if (!$u) $u = $user;
    return $u ? $u->canEdit('Events') : false;
  }
} # end class Report
?>
