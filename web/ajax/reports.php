<?php
ini_set('display_errors', '');
$message = '';
$data = array();

//
// INITIALIZE AND CHECK SANITY
//

if (!canView('Events'))
  $message = 'Insufficient permissions for user '.$user->Username().'<br/>';

if (empty($_REQUEST['task'])) {
  $message = 'Must specify a task<br/>';
} else {
  $task = $_REQUEST['task'];
}

if (empty($_REQUEST['ids'])) {
  if (isset($_REQUEST['task']) && $_REQUEST['task'] != 'query')
    $message = 'No id(s) supplied<br/>';
} else {
  $ids = (array)$_REQUEST['ids'];
}

if ($message) {
  ajaxError($message);
  return;
}

require_once('includes/Filter.php');
require_once('includes/Report.php');

// Search contains a user entered string to search on
$search = (isset($_REQUEST['search']) and is_string($_REQUEST['search'])) ? $_REQUEST['search'] : '';

// Advanced search contains an array of "column name" => "search text" pairs
// Bootstrap table sends json_ecoded array, which we must decode
$advsearch = (isset($_REQUEST['advsearch']) and is_string($_REQUEST['advsearch'])) ? json_decode($_REQUEST['advsearch'], JSON_OBJECT_AS_ARRAY) : array();

$order = 'ASC';
// Order specifies the sort direction, either asc or desc
if (isset($_REQUEST['order']) and is_string($_REQUEST['order'])) {
  if (strtolower($_REQUEST['order']) == 'asc') {
    $order = 'ASC';
  } else if (strtolower($_REQUEST['order']) == 'desc') {
    $order = 'DESC';
  } else {
    \ZM\Warning('Invalid value for order ' . $_REQUEST['order']);
  }
}

// Sort specifies the name of the column to sort on
$sort = (isset($_REQUEST['sort']) and is_string($_REQUEST['sort'])) ? $_REQUEST['sort'] : '';

// Offset specifies the starting row to return, used for pagination
$offset = 0;
if (isset($_REQUEST['offset'])) {
  if (!is_scalar($_REQUEST['offset']) or (!is_int($_REQUEST['offset']) and !ctype_digit((string)$_REQUEST['offset']))) {
    ZM\Error('Invalid value for offset: ' . (is_scalar($_REQUEST['offset']) ? $_REQUEST['offset'] : gettype($_REQUEST['offset'])));
  } else {
    $offset = $_REQUEST['offset'];
  }
}

// Limit specifies the number of rows to return
// Set the default to 0 for reports view, to prevent an issue with ALL pagination
$limit = 0;
if (isset($_REQUEST['limit'])) {
  if (!is_scalar($_REQUEST['limit']) or (!is_int($_REQUEST['limit']) and !ctype_digit((string)$_REQUEST['limit']))) {
    ZM\Error('Invalid value for limit: ' . (is_scalar($_REQUEST['limit']) ? $_REQUEST['limit'] : gettype($_REQUEST['limit'])));
  } else {
    $limit = $_REQUEST['limit'];
  }
}

//
// MAIN LOOP
//

switch ($task) {
  case 'delete' :
		if (!canEdit('Events'))  {
			ajaxError('Insufficient permissions for user '.validHtmlStr($user->Username()));
			return;
		}
    $messages = array();
    foreach ($ids as $id) {
      $messages = array_merge($messages, deleteRequest($id));
    }
    $data = array('message' => $messages);
    break;
  case 'query' :
    $data = queryRequest($search, $advsearch, $sort, $offset, $order, $limit);
    break;
  default :
    ajaxError("Unrecognised task '".validHtmlStr($task)."'");
} // end switch task

ajaxResponse($data);

//
// FUNCTION DEFINITIONS
//

function deleteRequest($id) {
  $message = array();
  $id = validCardinal($id);
  if ($id === '') {
    return array('Report not found.');
  }
  $report = new ZM\Report($id);
  if ( !$report->Id() ) {
    $message[] = 'Report not found.';
  } else if (!$report->canEdit()) {
    $message[] = 'You do not have permission to delete report '.$report->Id();
  } else if ( !$report->delete() ) {
    $message[] = 'Report '.$id.' could not be deleted.';
  }
  
  return $message;
}

function queryRequest($search, $advsearch, $sort, $offset, $order, $limit) {
  global $dateTimeFormatter;
  $data = array(
    'total'   =>  0,
    'totalNotFiltered' => 0,
    'rows'    =>  array(),
    'updated' =>  $dateTimeFormatter->format(time())
  );

  // Put server pagination code here
  // The table we want our data from
  $table = 'Reports';

  // The names of the dB columns in the reports table we are interested in
  $columns = array('Id', 'Name', 'FilterId', 'StartDateTime', 'EndDateTime', 'Interval');

  if ($sort != '') {
    if (!in_array($sort, $columns)) {
      ZM\Error('Invalid sort field: ' . $sort);
      $sort = '';
    } else if ($sort == 'EndDateTime') {
      $sort = ($order == 'ASC') ? 'EndDateTime IS NULL ASC, EndDateTime' : 'EndDateTime IS NOT NULL ASC, EndDateTime';
    } else {
      $sort = '`'.$sort.'`';
    }
  }

  $values = array();
  $likes = array();
  $where = '';

  if ($search != '') {
    $where = ' WHERE `Name` LIKE ?';
    $values[] = '%'.$search.'%';
  }

  $col_str = '*';
  // Reports sharing a value in the sorted column are ordered by Id, or paging can repeat or skip them.
  $sql = 'SELECT ' .$col_str. ' FROM `Reports` '.$where.($sort?' ORDER BY '.$sort.' '.$order.($sort != '`Id`' ? ', Id' : ''):'');
  if ($limit) $sql .= ' LIMIT '.$offset.','.$limit;

  $unfiltered_rows = array();
  $ids = array();

  ZM\Debug('Calling the following sql query: ' .$sql);
  $query = dbQuery($sql, $values);
  if (!$query) {
    ZM\Error(dbError($sql));
    ajaxError('Database query failed');
    return;
  }
  while ($row = dbFetchNext($query)) {
    $request = new ZM\Report($row);
    $request->remove_from_cache();
    $ids[] = $request->Id();
    $unfiltered_rows[] = $row;
  } # end foreach row

  $filtered_rows = $unfiltered_rows;

  $returned_rows = array();
  foreach ($filtered_rows as $row) {
    $report = new ZM\Report($row);

    $row['Name'] = validHtmlStr($row['Name']);
    $row['StartDateTime'] = $row['StartDateTime'] ? $dateTimeFormatter->format(strtotime($row['StartDateTime'])) : null;
    $row['EndDateTime'] = $row['EndDateTime'] ? $dateTimeFormatter->format(strtotime($row['EndDateTime'])) : null;
    $returned_rows[] = $row;
  } # end foreach row matching search

  $data['rows'] = $returned_rows;

  # totalNotFiltered must equal total, except when either search bar has been used
  $data['totalNotFiltered'] = dbFetchOne('SELECT COUNT(*) AS Total FROM `Reports`', 'Total');
  if ( $search != '' ) {
    $data['total'] = dbFetchOne('SELECT COUNT(*) AS Total FROM `Reports`'.$where, 'Total', $values);
  } else {
    $data['total'] = $data['totalNotFiltered'];
  }

  return $data;
}
?>
