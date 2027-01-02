<?php
  global $filterQuery;
  global $sortQuery;
  global $conjunctionTypes;
  global $opTypes;
  global $tags_opTypes;
  global $archiveTypes;
  global $weekdays;
  global $states;
  global $servers;
  global $storageareas;
  global $monitors;
  global $availableTags;
  global $zones;
  global $booleanValues;
  global $stateTypes;
  global $filter;
?>
<?php
// The page script only reads Name. The rows hold camera credentials (monitors) and the s3 key and secret in Url (storage areas).
function filterJsNames($list) {
  $out = array();
  foreach ($list as $id => $item) {
    $out[$id] = array('Name' => is_array($item) ? $item['Name'] : $item->Name());
  }
  return $out;
}
?>
const filterid = '<?php echo validJsStr($filter->Id()) ?>';
const filter = <?php echo jsonForScript($filter) ?>;
const filterQuery = '<?php echo isset($filterQuery) ? validJsStr(htmlspecialchars_decode($filterQuery)) : '' ?>';
const sortQuery = '<?php echo isset($sortQuery) ? validJsStr(htmlspecialchars_decode($sortQuery)) : '' ?>';

const conjTypes = <?php echo isset($conjunctionTypes) ? json_encode($conjunctionTypes) : '' ?>;
const opTypes = <?php echo isset($opTypes) ? json_encode($opTypes) : '' ?>;

const archiveTypes = <?php echo isset($archiveTypes) ? json_encode($archiveTypes) : '' ?>;
const tags_opTypes = <?php echo isset($tags_opTypes) ? json_encode($tags_opTypes) : '' ?>;
const weekdays = <?php echo isset($weekdays) ? json_encode($weekdays) : '' ?>;
const states = <?php echo isset($states) ? json_encode($states) : '{}' ?>;
const servers = <?php echo isset($servers) ? json_encode($servers) : '{}' ?>;
const storageareas = <?php echo isset($storageareas) ? json_encode(filterJsNames($storageareas)) : '{}' ?>;
const monitors = <?php echo isset($monitors) ? json_encode(filterJsNames($monitors)) : '{}' ?>;
const availableTags = <?php echo isset($availableTags) ? json_encode($availableTags) : '[]' ?>;
const sorted_monitor_ids = <?php echo isset($monitors) ? json_encode(array_keys($monitors)) : '[]' ?>;
const zones = <?php echo isset($zones) ? json_encode($zones) : '{}' ?>;
const booleanValues = <?php echo json_encode($booleanValues) ?>;
const stateTypes = <?php echo json_encode($stateTypes) ?>;

const errorBrackets = '<?php echo translate('ErrorBrackets') ?>';
const errorValue = '<?php echo translate('ErrorValidValue') ?>';

const deleteSavedFilterString = "<?php echo translate('DeleteSavedFilter') ?>";
