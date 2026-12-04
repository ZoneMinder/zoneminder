<?php
  require_once('includes/Filter.php');

  // Build the filter up front so we can authorize against it. This modal
  // exposes the MySQL EXPLAIN for a filter's query, so restrict it to users
  // allowed to view that specific filter (owner or System viewer) rather than
  // any authenticated user. refs GHSA-28mv-hqxw-qw84
  $fid = isset($_REQUEST['fid']) ? validInt($_REQUEST['fid']) : 0;

  // Authorize before applying any request input to the filter. refs GHSA-vvx7-ghpv-jq98
  if (!canView('Events')) {
    $view = 'error';
    return;
  }

  $filter = null;
  if ($fid) {
    $filter = new ZM\Filter($fid);
  } else if (isset($_REQUEST['filter'])) {
    $filter = new ZM\Filter();
    $filter->set($_REQUEST['filter']);
  }

  if (!$filter or !$filter->canView()) {
    $view = 'error';
    return;
  }
?>
<div class="modal fade" id="filterdebugModal" data-backdrop="static" data-keyboard="false" tabindex="-1" aria-labelledby="staticBackdropLabel" aria-hidden="true">
  <div class="modal-dialog">
    <div class="modal-content">
     <div class="modal-header">
     <h5 class="modal-title"><?php echo translate('FilterDebug') ?></h5>
       <button type="button" class="close" data-dismiss="modal" aria-label="Close">
         <span aria-hidden="true">&times;</span>
       </button>
     </div>
     <div class="modal-body">
<?php
  if ($fid and !$filter->Id()) {
    echo '<div class="error">Filter not found for id '.$fid.'</div>';
  }
?>
       <form name="contentForm" id="filterdebugForm" method="post" action="?">
<?php 
            // We have to manually insert the csrf key into the form when using a modal generated via ajax call
            echo getCSRFinputHTML();
?>
          <p><label>SQL</label>
<?php
  $sql = $filter->debugSql();
  $explain_sql = $sql;

  // EXPLAIN's Rows column is only an estimate. Count the filter's own query so
  // the modal can say how many events match right now. Remove the listing
  // LIMIT first: a Limit caps how many events the filter acts on, it does not
  // change how many match. ORDER BY is left alone; it does not change a count.
  // Leave out deleted monitors, as the Events list the filter opens does.
  $count_sql = preg_replace('/\s+LIMIT\s+\d+\s*$/i', '', $filter->debugSql(array('M.Deleted = false')));
  $count_sql = 'SELECT COUNT(*) AS Total FROM ('.$count_sql.') AS FilterMatches';

  echo preg_replace('/\n/', '<br/>', validHtmlStr($sql));
?></p>
<p>
<?php
  // The count is answered to the requester, so it only counts events on
  // monitors they can view; the SQL above stays what zmfilter runs.
  $match_count = dbFetchOne($count_sql.' WHERE 1'.monitorLimitSql(), 'Total');
  if ($match_count === false) {
    echo 'Matching events: unavailable';
  } else {
    echo 'Matching events: '.(int)$match_count;
    if ($filter->limit()) {
      echo ' <span class="filterdebug-limit">(filter Limit '.(int)$filter->limit().' applies)</span>';
    }
  }
?>
</p>
<p><label>MySQL Explanation</label>
<?php
  echo '
<table>
  <thead>
    <tr>
      <th>Select Type</th>
      <th>Table</th>
      <th>Partitions</th>
      <th>Type</th>
      <th>Possible Keys</th>
      <th>Key</th>
      <th>Key Length</th>
      <th>Ref</th>
      <th>Rows</th>
      <th>Filtered</th>
      <th>Extra</th>
    </tr>
  </thead>
  <tbody>
';
  $result = dbFetchAll('EXPLAIN '.$explain_sql);
  foreach ($result as $row) {
    echo '<tr>'.PHP_EOL.
  '<td>'.$row['select_type'].'</td>'.
  '<td>'.$row['table'].'</td>'.
  '<td>'.$row['partitions'].'</td>'.
  '<td>'.$row['type'].'</td>'.
  '<td>'.$row['possible_keys'].'</td>'.
  '<td>'.$row['key'].'</td>'.
  '<td>'.$row['key_len'].'</td>'.
  '<td>'.$row['ref'].'</td>'.
  '<td>'.$row['rows'].'</td>'.
  '<td>'.$row['filtered'].'</td>'.
  '<td>'.$row['Extra'].'</td>';
    echo '</tr>';
  }
    echo '</tbody></table>';

?>
</p>
         <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-dismiss="modal"><?php echo translate('Close')?> </button>
        </div>
      </form>
    </div>
  </div>
</div>
