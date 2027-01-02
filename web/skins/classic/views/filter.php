<?php
//
// ZoneMinder web filter view file
// Copyright (C) 2001-2008 Philip Coombes
//
// This program is free software; you can redistribute it and/or
// modify it under the terms of the GNU General Public License
// as published by the Free Software Foundation; either version 2
// of the License, or (at your option) any later version.
//
// This program is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with this program; if not, write to the Free Software
// Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA.
//

if ( !canView('Events') ) {
  $view = 'error';
  return;
}
require_once('includes/Object.php');
require_once('includes/Storage.php');
require_once('includes/Filter.php');
require_once('includes/FilterTerm.php');
require_once('includes/Monitor.php');
require_once('includes/Zone.php');
require_once('includes/User.php');
require_once(getSkinFile('includes/logpanel.php'));
parseSort();

$filterNames = array(''=>translate('ChooseFilter'));

# Get filter ID from request
$fid = 0;
# Normalise the nested id even when the top-level one is given, as filter[...] is
# applied to the filter object below.
if (isset($_REQUEST['filter']['Id'])) {
  $fid = $_REQUEST['filter']['Id'] = validInt($_REQUEST['filter']['Id']);
}
if (isset($_REQUEST['Id']) and $_REQUEST['Id']) {
  $fid = validInt($_REQUEST['Id']);
  if (isset($_REQUEST['filter']['Id'])) $_REQUEST['filter']['Id'] = $fid;
}

# Build filter names list for dropdown
foreach (ZM\Filter::find(null, array('order'=>'lower(Name)')) as $Filter) {
  # Another user's filter, with its command and email address, is not for this user to see.
  if (!$Filter->canView()) continue;
  $filterNames[$Filter->Id()] = (defined('ZM_WEB_ID_ON_FILTER') and ZM_WEB_ID_ON_FILTER) ? $Filter->Id() . ' ' . $Filter->Name() : $Filter->Name();
  if ($Filter->Background()) $filterNames[$Filter->Id()] .= '*';
  if ($Filter->Concurrent()) $filterNames[$Filter->Id()] .= '&';
}

# Determine how to populate the filter:
# - If we have Query data in request (e.g. from back button), use that instead of DB
# - Otherwise load from DB if we have a matching ID
# - Otherwise create empty filter with default term
$have_query_params = isset($_REQUEST['filter']['Query']);

if ($have_query_params) {
  ZM\Debug('Populating filter from query params');
  $filter = new ZM\Filter();
  $filter->set($_REQUEST['filter']);
  // Keep the saved filter's id, or Save after going back would create a copy.
  if ($fid and isset($filterNames[$fid])) $filter->Id($fid);
} else if ($fid and isset($filterNames[$fid])) {
  ZM\Debug("Loading filter $fid from database");
  $filter = ZM\Filter::find_one(array('Id'=>$fid));
} else if ($fid) {
  // A filter deleted since the link was made, or not this user's to see. The
  // blank form shown here before would have been saved as a new filter.
  ZM\Warning("Filter $fid not found");
  $view = 'error';
  return;
} else {
  ZM\Debug('Creating new empty filter');
  $filter = new ZM\Filter();
  $filter->addTerm(array('cnj'=>'and', 'attr'=>'Id', 'op'=>'=', 'val'=>''));
}

ZM\Debug('filter: ' . print_r($filter, true));

$conjunctionTypes = ZM\getFilterQueryConjunctionTypes();

if (count($filter->terms()) > 0) {
  $terms = $filter->terms();
} else {
  $terms[] = array();
}

$obracketTypes = array();
$cbracketTypes = array();
if ( count($terms) ) {
  for ( $i = 0; $i <= count($terms)-2; $i++ ) {
    $obracketTypes[$i] = str_repeat('(', $i);
    $cbracketTypes[$i] = str_repeat(')', $i);
  }
}

$attrTypes = ZM\Filter::attrTypes();

$opTypes = ZM\Filter::opTypes();
$tags_opTypes = ZM\Filter::tags_opTypes();
$is_isnot_opTypes = ZM\Filter::is_isnot_opTypes();

$archiveTypes = array(
  '0' => translate('ArchUnarchived'),
  '1' => translate('ArchArchived')
);

$booleanValues = ZM\Filter::booleanValues();
$stateTypes = ZM\Filter::stateTypes();

// Set by the execute action's redirect.
if (isset($_REQUEST['executed'])) {
  if ($_REQUEST['executed'] === '1') {
    $info_message = translate('FilterExecuted');
  } else {
    $error_message .= translate('FilterExecuteFailed').'<br/>';
  }
}

$focusWindow = true;

// $storageareas also fills the StorageId term values (js/filter.js), where events on a
// disabled area must stay findable. Only the Copy To and Move To actions skip those.
$storageareas = array('' => array('Name'=>'NULL Unspecified'), '0' => array('Name'=>'Zero')) + ZM\ZM_Object::Objects_Indexed_By_Id('ZM\Storage');
$actionStorageAreas = array('' => array('Name'=>'NULL Unspecified'), '0' => array('Name'=>'Zero')) + ZM\ZM_Object::Objects_Indexed_By_Id('ZM\Storage', array('Enabled'=>true));
// Keep a disabled area the filter already uses selectable.
foreach ( array($filter->AutoCopyTo(), $filter->AutoMoveTo()) as $storage_id ) {
  if ( $storage_id and !isset($actionStorageAreas[$storage_id]) ) {
    $storage = ZM\Storage::find_one(array('Id'=>$storage_id));
    if ( $storage ) $actionStorageAreas[$storage_id] = $storage;
  }
}

// Tags the AutoTag action can add; htmlSelect escapes the names
$autoTagOptions = array();
foreach (dbFetchAll('SELECT Id, Name FROM Tags ORDER BY lower(Name)') as $tag) {
  $autoTagOptions[$tag['Id']] = $tag['Name'];
}
$autoTagId = isset($autoTagOptions[$filter->AutoTagId()]) ? $filter->AutoTagId() : null;

$weekdays = array();
for ( $i = 0; $i < 7; $i++ ) {
  $weekdays[$i] = date('D', mktime(12, 0, 0, 1, $i+1, 2001));
}
$states = array();
foreach ( dbFetchAll('SELECT `Id`, `Name` FROM `States` ORDER BY lower(`Name`) ASC') as $state_row ) {
  $states[$state_row['Id']] = validHtmlStr($state_row['Name']);
}
$servers = array();
$servers['ZM_SERVER_ID'] = 'Current Server';
$servers['NULL'] = 'No Server';
foreach ( dbFetchAll('SELECT `Id`, `Name` FROM `Servers` ORDER BY lower(`Name`) ASC') as $server ) {
  $servers[$server['Id']] = validHtmlStr($server['Name']);
}
$monitors = array();
$monitor_names = array();
foreach ( ZM\Monitor::find(['Deleted'=>0], ['order'=>'lower(`Name`) ASC']) as $monitor) {
  if ($monitor->canView()) {
    $monitors[$monitor->Id()] = $monitor;
		$monitor_names[] = validHtmlStr($monitor->Name());
  }
}
$zones = array();
foreach (ZM\Zone::find([], ['order'=>'lower(`Name`) ASC']) as $zone ) {
  if (isset($monitors[$zone->MonitorId()])) {
    $zone->Name(validHtmlStr($monitors[$zone->MonitorId()]->Name().': '.$zone->Name()));
    $zones[$zone->Id()] = $zone;
  } else {
    ZM\Debug('Zone '.$zone->Monitor()->Name().' '.$zone->Name().' is not visible');
  }
}

$availableTags = array(['Id'=>'0', 'Name'=>translate('No Tag')], ['Id'=>'-1', 'Name'=>translate('Any Tag')]);
foreach ( dbFetchAll('SELECT Id, Name FROM Tags ORDER BY lower(Name)') AS $tag ) {
  // filter.js escapes tag names when rendering options via escapeHTML()
  $availableTags[] = ['Id'=>$tag['Id'] , 'Name'=>$tag['Name']];
}

xhtmlHeaders(__FILE__, translate('EventFilter'));
echo getBodyTopHTML();
echo $navbar = getNavBarHTML();
?>
  <div id="page">
    <div id="content">
      <form name="selectForm" id="selectForm" method="get" action="?">
        <input type="hidden" name="view" value="filter"/>
        <div id="filterSelector"><label for="Id"><?php echo translate('UseFilter') ?></label>
          <?php
if ( count($filterNames) > 1 ) {
   echo htmlSelect('Id', $filterNames, $filter->Id(), ['id'=>'Id', 'data-on-change-this'=>'selectFilter', 'class'=>'chosen']);
} else {
?><select id="Id" disabled="disabled"><option><?php echo translate('NoSavedFilters') ?></option></select>
<?php
}
if ( (null !== $filter->Background()) and $filter->Background() ) 
  echo '['.strtolower(translate('Background')).']';
if ( (null !== $filter->Concurrent()) and $filter->Concurrent() ) 
  echo '['.strtolower(translate('Concurrent')).']';
?>
        </div>
      </form>
      <form name="contentForm" id="contentForm" method="post" class="validateFormOnSubmit" action="?view=filter&Id=<?php echo validHtmlStr($filter->Id()) ?>">
        <input type="hidden" name="action"/>
        <input type="hidden" name="object" value="filter"/>

<?php if ( $filter->Id() ) { ?>
        <p class="Id"><label><?php echo translate('Id') ?></label><?php echo validHtmlStr($filter->Id()) ?></p>
<?php } ?>
        <p class="Name">
          <label for="filter[Name]"><?php echo translate('Name') ?></label>
          <input type="text" id="filter[Name]" name="filter[Name]" value="<?php echo validHtmlStr($filter->Name()) ?>" maxlength="64" data-on-input-this="updateButtons"/>
        </p>
<?php
if (ZM_OPT_USE_AUTH) {
  echo '<p><label for="filter[UserId]">'.translate('FilterUser').'</label>'.PHP_EOL;
  global $user;
  echo htmlSelect('filter[UserId]',
    ZM\User::Indexed_By_Id(),
    $filter->UserId() ?: $user->Id(),
  ['Id'=>'filter[UserId]', 'class'=>'chosen', 'data-on-change-this'=>'updateButtons']
  );
  echo '</p>'.PHP_EOL;
}
?>
        <fieldset id="QueryOptions"><legend><?php echo translate('Query') ?></legend>
<?php
echo $filter->widget();
?>
        <table id="sortTable" class="filterTable">
          <tbody>
            <tr>
              <td>
                <label for="filter[Query][sort_field]"><?php echo translate('SortBy') ?></label>
                <?php
# Note: The keys need to be actual column names
$sort_fields = array(
    ''              => translate('None'),
    'Id'            => translate('AttrId'),
    'Name'          => translate('AttrName'),
    'Cause'         => translate('AttrCause'),
    'Tags'          => translate('Tags'),
    'DiskSpace'     => translate('AttrDiskSpace'),
    'Notes'         => translate('AttrNotes'),
    'MonitorName'   => translate('AttrMonitorName'),
    'StartDateTime' => translate('AttrStartDateTime'),
    'EndDateTime'   => translate('AttrEndDateTime'),
    'Length'        => translate('AttrDuration'),
    'Frames'        => translate('AttrFrames'),
    'AlarmFrames'   => translate('AttrAlarmFrames'),
    'TotScore'      => translate('AttrTotalScore'),
    'AvgScore'      => translate('AttrAvgScore'),
    'MaxScore'      => translate('AttrMaxScore'),
    );
echo htmlSelect('filter[Query][sort_field]', $sort_fields, $filter->sort_field(), ['Id'=>'filter[Query][sort_field]', 'class'=>'chosen']);
$sort_dirns = array(
  '1' => translate('SortAsc'),
  '0'  => translate('SortDesc')
);
echo htmlSelect('filter[Query][sort_asc]', $sort_dirns, $filter->sort_asc(), ['class'=>'chosen']);
?>
              </td>
              <td>
                <label for="filter[Query][skip_locked]"><?php echo translate('Skip Locked') ?></label>
<?php
// No longer gated on the server supporting SELECT ... SKIP LOCKED: filters
// claim events in the Events_Lock table, which works on any version.
echo htmlSelect('filter[Query][skip_locked]',
  array('0'=>translate('No'), '1'=>translate('Yes')),
  $filter->skip_locked(),
  ['Id'=>'filter[Query][skip_locked]', 'class'=>'chosen',
    'title'=>'Leave out events another filter is already working on. Requires Lock Rows.']
);

?>
              </td>
              <td>  
                <label for="filter[Query][limit]"><?php echo translate('LimitResultsPre') ?></label>
                <input type="number" id="filter[Query][limit]" name="filter[Query][limit]" value="<?php echo (null !== $filter->limit())?validInt($filter->limit()):'' ?>" min="0" step="1"/>
                <?php echo translate('LimitResultsPost') ?>
              </td>
            </tr>
          </tbody>
        </table>
        </fieldset>
<div id="ActionsAndOptions">
        <div id="actionsTable" class="filterTable">
          <fieldset><legend><?php echo translate('Actions') ?></legend>
            <p>
              <label for="filter[AutoArchive]"><?php echo translate('FilterArchiveEvents') ?></label>
              <input type="checkbox" id="filter[AutoArchive]" name="filter[AutoArchive]" value="1"<?php if ( $filter->AutoArchive() ) { ?> checked="checked"<?php } ?> data-on-click-this="updateButtons"/>
            </p>
            <p>
              <label for="filter[AutoUnarchive]"><?php echo translate('FilterUnarchiveEvents') ?></label>
              <input type="checkbox" id="filter[AutoUnarchive]" name="filter[AutoUnarchive]" value="1"<?php if ( $filter->AutoUnarchive() ) { ?> checked="checked"<?php } ?> data-on-click-this="updateButtons"/>
            </p>
            <p><label for="filter[UpdateDiskSpace]"><?php echo translate('FilterUpdateDiskSpace') ?></label>
              <input type="checkbox" id="filter[UpdateDiskSpace]" name="filter[UpdateDiskSpace]" value="1"<?php echo !$filter->UpdateDiskSpace() ? '' : ' checked="checked"' ?> data-on-click-this="updateButtons"/>
            </p>
<?php
if ( ZM_OPT_FFMPEG ) {
?>
            <p>
              <label for="filter[AutoVideo]"><?php echo translate('FilterVideoEvents') ?></label>
              <input type="checkbox" id="filter[AutoVideo]" name="filter[AutoVideo]" value="1"<?php if ( $filter->AutoVideo() ) { ?> checked="checked"<?php } ?> data-on-click-this="updateButtons"/>
            </p>
<?php
}
if ( ZM_OPT_UPLOAD ) {
?>
            <p>
              <label for="filter[AutoUpload]"><?php echo translate('FilterUploadEvents') ?></label>
              <input type="checkbox" id="filter[AutoUpload]" name="filter[AutoUpload]" value="1"<?php if ( $filter->AutoUpload() ) { ?> checked="checked"<?php } ?> data-on-click-this="updateButtons"/>
            </p>
<?php
}
if ( ZM_OPT_EMAIL ) {
?>
            <p>
              <label for="filter[AutoEmail]"><?php echo translate('FilterEmailEvents') ?></label>
              <input type="checkbox" id="filter[AutoEmail]" name="filter[AutoEmail]" value="1"<?php if ( $filter->AutoEmail() ) { ?> checked="checked"<?php } ?> data-on-click-this="click_AutoEmail"/>
            </p>
<?php
}
if ( ZM_OPT_MESSAGE ) {
?>
            <p>
              <label for="filter[AutoMessage]"><?php echo translate('FilterMessageEvents') ?></label>
              <input type="checkbox" id="filter[AutoMessage]" name="filter[AutoMessage]" value="1"<?php if ( $filter->AutoMessage() ) { ?> checked="checked"<?php } ?> data-on-click-this="updateButtons"/>
            </p>
<?php
}
// AutoExecuteCmd is run verbatim as an OS command by zmfilter.pl, so it is
// restricted to System editors. Other users get hidden inputs that preserve
// any existing values so saving unrelated fields does not silently alter them.
if ( canEdit('System') ) {
?>
            <p>
              <label for="filter[AutoExecute]"><?php echo translate('FilterExecuteEvents') ?></label>
              <input type="checkbox" id="filter[AutoExecute]" name="filter[AutoExecute]" value="1"<?php if ( $filter->AutoExecute() ) { ?> checked="checked"<?php } ?> data-on-click-this="updateButtons"/>
              <input type="text" name="filter[AutoExecuteCmd]" value="<?php echo (null !==$filter->AutoExecuteCmd())?validHtmlStr($filter->AutoExecuteCmd()):'' ?>" maxlength="255" data-on-change-this="updateButtons"/>
            </p>
<?php
} else {
?>
            <input type="hidden" name="filter[AutoExecute]" value="<?php echo $filter->AutoExecute() ? 1 : 0 ?>"/>
            <input type="hidden" name="filter[AutoExecuteCmd]" value="<?php echo validHtmlStr($filter->AutoExecuteCmd()) ?>"/>
<?php
}
?>
            <p>
              <label for="filter[AutoDelete]"><?php echo translate('FilterDeleteEvents') ?></label>
              <input type="checkbox" id="filter[AutoDelete]" name="filter[AutoDelete]" value="1"<?php if ( $filter->AutoDelete() ) { ?> checked="checked"<?php } ?> data-on-click-this="updateButtons"/>
            </p>
            <p>
              <label for="filter[AutoCopy]"><?php echo translate('FilterCopyEvents') ?></label>
              <input type="checkbox" id="filter[AutoCopy]" name="filter[AutoCopy]" value="1"<?php if ( $filter->AutoCopy() ) { ?> checked="checked"<?php } ?> data-on-click-this="click_autocopy"/>
              <?php echo htmlSelect('filter[AutoCopyTo]', $actionStorageAreas, $filter->AutoCopyTo(), $filter->AutoCopy() ? null : array('style'=>'display:none;')); ?>
            </p>
<?php if (count($autoTagOptions)) { ?>
            <p>
              <label for="filter[AutoTag]"><?php echo translate('FilterTagEvents') ?></label>
              <input type="checkbox" id="filter[AutoTag]" name="filter[AutoTag]" value="1"<?php if ( $filter->AutoTag() ) { ?> checked="checked"<?php } ?> data-on-click-this="click_autotag"/>
              <?php echo htmlSelect('filter[AutoTagId]', $autoTagOptions, $autoTagId, $filter->AutoTag() ? null : array('style'=>'display:none;')); ?>
            </p>
<?php } ?>
            <p>
              <label for="filter[AutoMove]"><?php echo translate('FilterMoveEvents') ?></label>
              <input type="checkbox" id="filter[AutoMove]" name="filter[AutoMove]" value="1"<?php if ( $filter->AutoMove() ) { ?> checked="checked"<?php } ?> data-on-click-this="click_automove"/>
              <?php echo htmlSelect('filter[AutoMoveTo]', $actionStorageAreas, $filter->AutoMoveTo(), $filter->AutoMove() ? null : array('style'=>'display:none;')); ?>
            </p>
          </fieldset>
        </div>
        <div id="optionsTable" class="filterTable">
          <fieldset><legend><?php echo translate('Options') ?></legend>
            <p>
              <label for="filter[Background]"><?php echo translate('BackgroundFilter') ?></label>
              <input type="checkbox" id="filter[Background]" name="filter[Background]" value="1"<?php if ( $filter->Background() ) { ?> checked="checked"<?php } ?> data-on-click-this="updateButtons"/>
            </p>
            <p>
              <label for="filter[ExecuteInterval]"><?php echo translate('Execute Interval') ?></label>
              <input type="number" id="filter[ExecuteInterval]" name="filter[ExecuteInterval]" min="1" step="1" value="<?php echo validHtmlStr($filter->ExecuteInterval()) ?>" /> <?php echo translate('seconds'); ?>
            </p>
            <p>
              <label for="filter[Concurrent]"><?php echo translate('ConcurrentFilter') ?></label>
              <input type="checkbox" id="filter[Concurrent]" name="filter[Concurrent]" value="1"<?php if ( $filter->Concurrent() ) { ?> checked="checked"<?php } ?> data-on-click-this="updateButtons"/>
            </p>
            <p>
              <label for="filter[LockRows]"><?php echo translate('FilterLockRows') ?></label>
              <input type="checkbox" id="filter[LockRows]" name="filter[LockRows]" value="1"<?php if ( $filter->LockRows() ) { ?> checked="checked"<?php } ?> data-on-click-this="updateButtons"/>
            </p>
<?php
if ( ZM_OPT_EMAIL ) {
?>
            <div id="EmailOptions"<?php echo $filter->AutoEmail() ? '' : ' style="display:none;"' ?>>
              <p>
                <label for="filter[EmailTo]"><?php echo translate('FilterEmailTo') ?></label>
                <input type="email" id="filter[EmailTo]" name="filter[EmailTo]" value="<?php echo validHtmlStr($filter->EmailTo()) ?>" multiple/>
              </p>
              <p>
                <label for="filter[EmailSubject]"><?php echo translate('FilterEmailSubject') ?></label>
                <input type="text" id="filter[EmailSubject]" name="filter[EmailSubject]" value="<?php echo validHtmlStr($filter->EmailSubject()) ?>"/>
              </p>
              <p>
                <label for="filter[EmailBody]"><?php echo translate('FilterEmailBody') ?></label>
                <textarea id="filter[EmailBody]" name="filter[EmailBody]" rows="<?php echo count(explode("\n", $filter->EmailBody())) ?>"><?php echo validHtmlStr($filter->EmailBody()) ?></textarea>
              </p>
              <div class="EmailFormat">
                <label for="filter[EmailFormat]Individual"><?php echo translate('Email Format') ?></label>
<?php echo html_radio(
  'filter[EmailFormat]',
  ['Individual'=>translate('Individual'), 'Summary'=>translate('Summary')],
  $filter->EmailFormat()); ?>
              </div>
              <p>
                <label for="filter[EmailServer]"><?php echo translate('FilterEmailServer') ?></label>
<?php
# zmfilter.pl falls back to ZM_EMAIL_HOST when the filter names no server, so
# show that as the placeholder rather than leaving the field looking unset.
$default_email_server = (defined('ZM_EMAIL_HOST') and ZM_EMAIL_HOST) ? ZM_EMAIL_HOST : 'localhost';
?>
                <input type="text" id="filter[EmailServer]" name="filter[EmailServer]" value="<?php echo validHtmlStr($filter->EmailServer()) ?>" placeholder="<?php echo validHtmlStr($default_email_server) ?>"/>
              </p>
              
            </div>
<?php
}
?>
          </fieldset>
        </div>
</div><!--ActionsAndOptions-->
        <div id="contentButtons">
          <button type="button" data-on-click-this="submitToEvents"><?php echo translate('ListMatches') ?></button>
          <button type="button" data-on-click-this="submitToMontageReview"><?php echo translate('ViewMatches') ?></button>
          <button type="button" data-on-click-this="submitToExport"><?php echo translate('ExportMatches') ?></button>
          <button type="button" data-on-click-this="submitAction" value="execute" id="executeButton"><?php echo translate('Execute') ?></button>
<?php
$canEdit = (canEdit('System') or ($filter->UserId() == $user->Id()));
$canSave = !$filter->Id() or $canEdit;
$canDelete = $filter->Id() and $canEdit;
?>
          <button type="button" data-on-click-this="submitAction" value="Save" id="Save"<?php echo $canSave ? '' : ' disabled="disabled"' ?>><?php echo translate('Save') ?></button>
          <button type="button" data-on-click-this="submitAction" value="SaveAs" id="SaveAs"<?php echo $canSave ? '' : ' disabled="disabled"' ?>><?php echo translate('SaveAs') ?></button>
          <button type="button" value="delete" data-on-click-this="deleteFilter" id="Delete"<?php echo $canDelete ? '' : ' disabled="disabled"' ?>><?php echo translate('Delete') ?></button>
          <button type="button" value="Debug" data-on-click-this="debugFilter"><?php echo translate('Debug') ?></button>
          <button type="button" value="Reset" data-on-click-this="resetFilter"><?php echo translate('Reset') ?></button>
        </div>
      </form>
<?php
# Both the background daemons (zmpkg starts one per background filter) and the
# Execute button run "zmfilter.pl --filter_id=N", and zmfilter.pl calls
# logInit(id => 'zmfilter_N'), so that component is exactly this filter's log.
if ($filter->Id() and canView('System')) {
?>
      <fieldset id="FilterLog">
        <legend><?php echo translate('FilterLog') ?></legend>
<?php
  echo getLogPanelHTML(array(
    'id' => 'filterLog',
    'components' => array('zmfilter_'.$filter->Id()),
    'page_size' => 10,
    'nav_buttons' => false,
  ));
?>
      </fieldset>
<?php
} # end if filter has an Id and we may read the log
?>
    </div><!--content-->
  </div><!--page-->
<?php xhtmlFooter() ?>
