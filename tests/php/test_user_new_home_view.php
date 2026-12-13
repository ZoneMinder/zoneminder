<?php
// The new user form pre-selected Console as the Home View because ZM\User started a new object
// with HomeView = 'console', while the column default and the $defaults entry are ''. Saving the
// form untouched stored 'console', so the site-wide ZM_WEB_HOMEVIEW never applied to the account.
// Drives the real ZM\User (new, loaded and saved) with the database calls stubbed.
//
// Run as: php tests/php/test_user_new_home_view.php

namespace ZM;

$stubdir = sys_get_temp_dir().'/zm_user_new_home_view_stubs_'.getmypid();
@mkdir($stubdir, 0700, true);
foreach (array('database.php', 'Group_Permission.php', 'Monitor_Permission.php', 'User_Preference.php') as $stub) {
  file_put_contents($stubdir.'/'.$stub, "<?php\n");
}
set_include_path($stubdir.PATH_SEPARATOR.__DIR__.'/../../web/includes'.PATH_SEPARATOR.get_include_path());

function Warning($s) {}
function Error($s) {}
function Debug($s) {}
function Info($s) {}
function dbQuery($sql, $values = null) { $GLOBALS['queries'][] = array($sql, $values); return true; }
function dbInsertId() { return 99; }
function scalar_values_differ($old, $new) {
  return (string)($old === null ? '' : $old) !== (string)($new === null ? '' : $new);
}

require_once __DIR__.'/../../web/includes/User.php';

$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) {
    echo "ok - $name\n";
  } else {
    $failures++;
    echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n";
  }
}

// Saves a new user the way actions/user.php does for the posted fields, and returns the
// HomeView value the INSERT carried.
function inserted_home_view(array $posted) {
  $GLOBALS['queries'] = array();
  $dbUser = new User();
  $dbUser->save($dbUser->changes($posted));
  list($sql, $values) = $GLOBALS['queries'][0];
  preg_match('/^INSERT INTO `Users` \((.*?)\) VALUES/', $sql, $m);
  $columns = array_map(function($c) { return trim($c, ' `'); }, explode(',', $m[1]));
  return $values[array_search('HomeView', $columns)];
}

// What the Home View list on views/user.php shows selected for a new user.
$shown = (new User())->HomeView();
check('a new user form shows Default as the Home View', $shown, '');

check('the untouched form stores the column default',
  inserted_home_view(array('Username' => 'bob', 'HomeView' => $shown)), '');
check('a form that sends no Home View stores the column default',
  inserted_home_view(array('Username' => 'bob')), '');
check('picking Default stores the empty value',
  inserted_home_view(array('Username' => 'bob', 'HomeView' => '')), '');
foreach (array('console', 'montage', 'watch&mid=3') as $view) {
  check("picking '$view' stores it", inserted_home_view(array('Username' => 'bob', 'HomeView' => $view)), $view);
}

check('a loaded user with no Home View', (new User(array('Id' => 5, 'HomeView' => '')))->HomeView(), '');
check('a loaded user with a Home View', (new User(array('Id' => 6, 'HomeView' => 'montage')))->HomeView(), 'montage');

exit($failures ? 1 : 0);
