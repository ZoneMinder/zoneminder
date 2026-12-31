<?php
//
// ZoneMinder base javascript file, $Date: 2008-04-21 14:52:05 +0100 (Mon, 21 Apr 2008) $, $Revision: 2391 $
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

//
// This file should only contain JavaScript that needs preprocessing by php.
// Static JavaScript should go in skin.js
//

global $user;
?>
const ZM_WEB_VIEWING_TIMEOUT=<?php echo (ZM_WEB_VIEWING_TIMEOUT==''?'0':ZM_WEB_VIEWING_TIMEOUT)?>;
const AJAX_TIMEOUT = <?php echo ZM_WEB_AJAX_TIMEOUT ?>;
const navBarRefresh = <?php echo 1000*(int)ZM_WEB_REFRESH_NAVBAR ?>;
const currentView = '<?php echo $view ?>';
const homeView = '<?php echo getHomeView() ?>';
const navbar_type = '<?php echo $navbar_type ?>';
const filter_settings_position = '<?php echo defined('ZM_WEB_FILTER_SETTINGS_POSITION') ? ZM_WEB_FILTER_SETTINGS_POSITION : 'sidebar' ?>';

const exportProgressString = '<?php echo addslashes(translate('Exporting')) ?>';
const exportFailedString = '<?php echo translate('ExportFailed') ?>';
const exportSucceededString = '<?php echo translate('ExportSucceeded') ?>';
const cancelString = '<?php echo translate('Cancel') ?>';
const playerDisabledInMonitorSettings = '<?php echo translate('PlayerDisabledInMonitorSettings') ?>';

const deleteString = "<?php echo validJsStr(translate('Delete')) ?>";
const archivedString = "<?php echo validJsStr(translate('Archived')) ?>";
const unarchivedString = "<?php echo validJsStr(translate('Unarchived')) ?>";
const emailedString = "<?php echo validJsStr(translate('Emailed')) ?>";
const yesString = "<?php echo validJsStr(translate('Yes')) ?>";
const noString = "<?php echo validJsStr(translate('No')) ?>";
const confirmDeleteEventsString = "<?php echo validJsStr(translate('ConfirmDeleteEvents')) ?>";

const translate = {};
function zmPrimeTranslations(t) { Object.assign(translate, t); }
zmPrimeTranslations({
  "seconds": "<?php echo validJsStr(translate('seconds')) ?>",
  "Fullscreen": "<?php echo validJsStr(translate('Fullscreen')) ?>",
  "Exit Fullscreen": "<?php echo validJsStr(translate('Exit Fullscreen')) ?>",
  "Showing Analysis": "<?php echo validJsStr(translate('Showing Analysis')) ?>",
  "Show Analysis": "<?php echo validJsStr(translate('Show Analysis')) ?>",
  "Not Showing Analysis": "<?php echo validJsStr(translate('Not Showing Analysis')) ?>",
  "Live": "<?php echo validJsStr(translate('Live')) ?>",
  "Edit": "<?php echo validJsStr(translate('Edit')) ?>",
  "All Events": "<?php echo validJsStr(translate('All Events')) ?>",
  "Info": "<?php echo validJsStr(translate('Info')) ?>",
  "Archived": "<?php echo validJsStr(translate('Archived')) ?>",
  "Emailed": "<?php echo validJsStr(translate('Emailed')) ?>",
  "EnableAlarms": "<?php echo validJsStr(translate('EnableAlarms')) ?>",
  "DisableAlarms": "<?php echo validJsStr(translate('DisableAlarms')) ?>",
  "ForceAlarm": "<?php echo validJsStr(translate('ForceAlarm')) ?>",
  "CancelForcedAlarm": "<?php echo validJsStr(translate('CancelForcedAlarm')) ?>",
});
<?php
/* We can't trust PHP_SELF on a path like /index.php/"%3E%3Cimg src=x onerror=prompt('1');%3E which
   will still load index.php but will include the arbitrary payload after `.php/`. To mitigate this,
   try to avoid using PHP_SELF but here I try to replace everything after '.php'. */ ?>
const thisUrl = '<?php echo preg_replace('/\.php.*$/i', '.php', $_SERVER['PHP_SELF']) ?>';
const skinPath = '<?php echo ZM_SKIN_PATH ?>';
const serverId = <?php echo defined('ZM_SERVER_ID') ? ZM_SERVER_ID : '0' ?>;
const Servers = [];
<?php
// Fall back to get Server paths, etc when no using multi-server mode
$Server = new ZM\Server();
echo 'Servers[0] = new Server(' . $Server->to_json(). ");\n";
global $Servers;
foreach ( $Servers as $Server ) {
  echo 'Servers[' . $Server->Id() . '] = new Server(' . $Server->to_json(). ");\n";
}
?>

const canView = {};
const canEdit = {};
<?php
$perms = array('Stream', 'Events', 'Control', 'Monitors', 'Groups', 'Snapshots', 'System', 'Devices');
foreach ( $perms as $perm ) {
?>
  canView["<?php echo $perm ?>"] = <?php echo canView($perm)?'true':'false' ?>;
  canEdit["<?php echo $perm ?>"] = <?php echo canEdit($perm)?'true':'false' ?>;
<?php
}
?>

const ANIMATE_THUMBS = <?php echo ZM_WEB_ANIMATE_THUMBS?'true':'false' ?>;
const SCALE_BASE = <?php echo SCALE_BASE ?>;

var refreshParent = <?php
if ( ! empty($refreshParent) ) {
  if ( $refreshParent == true ) {
    echo 'true';
  } else if ( $refreshParent ) {
    # This is to tell the parent to refresh to a specific URL
    echo '\''.$refreshParent.'\'';
  } else {
    echo 'false';
  }
} else {
  echo 'false';
}
?>;
var closePopup = <?php
if ( ( ! empty($closePopup) ) and ( $closePopup == true ) ) {
  echo 'true';
} else {
  echo 'false';
}
?>;

var focusWindow = <?php echo !empty($focusWindow)?'true':'false' ?>;

const imagePrefix = '<?php echo '?view=image&eid=' ?>';

// The page's one copy of the authentication credential. ZMAuth derives the bare
// hash from the relay, so the two can never disagree; see web/js/auth-helpers.js.
var zmAuth = new ZMAuth(<?php echo json_encode(get_auth_relay()) ?>);
var user = <?php echo $user ? json_encode($user->expose(['Password'])) : '{}'; ?>;
var running = <?php echo daemonCheck()?'true':'false' ?>;

const STATE_UNKNOWN = <?php echo STATE_UNKNOWN ?>;
const STATE_IDLE = <?php echo STATE_IDLE ?>;
const STATE_PREALARM = <?php echo STATE_PREALARM ?>;
const STATE_ALARM = <?php echo STATE_ALARM ?>;
const STATE_ALERT = <?php echo STATE_ALERT ?>;

const ANALYSING_NONE = <?php echo ANALYSING_NONE ?>;
const ANALYSING_ALWAYS = <?php echo ANALYSING_ALWAYS ?>;

const CMD_ANALYZE_ON = <?php echo CMD_ANALYZE_ON ?>;
const CMD_ANALYZE_OFF = <?php echo CMD_ANALYZE_OFF ?>;
const CMD_NONE = <?php echo CMD_NONE ?>;
const CMD_PAUSE = <?php echo CMD_PAUSE ?>;
const CMD_PLAY = <?php echo CMD_PLAY ?>;
const CMD_VARPLAY = <?php echo CMD_VARPLAY ?>;
const CMD_STOP = <?php echo CMD_STOP ?>;
const CMD_FASTFWD = <?php echo CMD_FASTFWD ?>;
const CMD_SLOWFWD = <?php echo CMD_SLOWFWD ?>;
const CMD_SLOWREV = <?php echo CMD_SLOWREV ?>;
const CMD_FASTREV = <?php echo CMD_FASTREV ?>;
const CMD_ZOOMIN = <?php echo CMD_ZOOMIN ?>;
const CMD_ZOOMOUT = <?php echo CMD_ZOOMOUT ?>;
const CMD_ZOOMSTOP = <?php echo CMD_ZOOMSTOP ?>;
const CMD_PAN = <?php echo CMD_PAN ?>;
const CMD_SCALE = <?php echo CMD_SCALE ?>;
const CMD_PREV = <?php echo CMD_PREV ?>;
const CMD_NEXT = <?php echo CMD_NEXT ?>;
const CMD_SEEK = <?php echo CMD_SEEK ?>;
const CMD_SET_EVENT = <?php echo CMD_SET_EVENT ?>;
const CMD_QUERY = <?php echo CMD_QUERY ?>;
const CMD_QUIT = <?php echo CMD_QUIT ?>;
const CMD_MAXFPS = <?php echo CMD_MAXFPS ?>;
const AUDIO_MOTION_ENABLED = "<?php echo (AUDIO_MOTION_ENABLED) ? 'true' : 'false' ?>";

const stateStrings = new Array();
stateStrings[STATE_UNKNOWN] = "<?php echo translate('Unknown') ?>";
stateStrings[STATE_IDLE] = "<?php echo translate('Idle') ?>";
stateStrings[STATE_PREALARM] = "<?php echo translate('Prealarm') ?>";
stateStrings[STATE_ALARM] = "<?php echo translate('Alarm') ?>";
stateStrings[STATE_ALERT] = "<?php echo translate('Alert') ?>";

const AUDIO_MOTION_MODULE_URL = <?php
  $f = getSkinFile('assets/audioMotion-analyzer/src/audioMotion-analyzer.js');
  echo json_encode($f !== false ? cache_bust($f) : null, JSON_UNESCAPED_SLASHES);
?>;

<?php
global $user;
if ($user) {
  // Only include config if logged in or auth turned off. The login view doesn't require any config.
  global $zm_config;
  foreach ($zm_config as $name=>$c) {
    // A password option is never exported, whatever its Private flag says: a table made
    // from an older zm_create.sql has every flag 0 until zmupdate.pl repairs it.
    if (isset($c['Type']) and ($c['Type'] == 'password')) continue;
    if (empty($c['Private'])) {
      if (empty($c['Value'])) {
        echo 'const '. $name . ' = \'\';'.PHP_EOL;
      } else if (isset($c['Type']) and $c['Type'] == 'integer' and $c['Value'] != '') {
        echo 'const '. $name . ' = '.$c['Value'].';'.PHP_EOL;
      } else {
        // An option that holds a URL (ZM_GO2RTC_PATH, ZM_RTSP2WEB_PATH, ...) may carry
        // user:password@ for the server side (zmc); every logged-in user gets this file,
        // whatever their permissions, so the browser gets the URL without it. The stream
        // servers' URLs lose credentials given as parameters too; other options keep them,
        // because the browser needs the key in ZM_OPT_GEOLOCATION_TILE_PROVIDER.
        $value = $c['Value'];
        if (in_array($name, array('ZM_GO2RTC_PATH', 'ZM_RTSP2WEB_PATH', 'ZM_JANUS_PATH')))
          $value = ZM\configValueWithoutCredentials($value);
        else if (is_string($value) and preg_match('#^[a-z][a-z0-9+.-]*://#i', $value))
          $value = ZM\removeUserinfo($value);
        echo 'const '. $name . ' = '.json_encode($value).';'.PHP_EOL;
      }
    }
  }
}
?>
