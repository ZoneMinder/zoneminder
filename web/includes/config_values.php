<?php
// Whether every "ZM_A=1;ZM_B=hashed" condition in Requires holds for the values by option name.
function configRequirementsMet($requires, $values) {
  foreach (explode(';', $requires) as $req) {
    if (!preg_match('/^(ZM_\w+)=(.+)$/', trim($req), $match)) return false;
    if (!isset($values[$match[1]]) or $values[$match[1]] != $match[2]) return false;
  }
  return true;
}

// Whether $value can be stored for an option of $type; empty only if its default is empty.
function configValueIsValid($value, $type, $default='') {
  if ($value === '' and $default === '') return true;
  switch ($type) {
  case 'integer':
    return preg_match('/^-?\d+$/', $value) === 1;
  case 'decimal':
    return preg_match('/^-?\d+(\.\d+)?$/', $value) === 1;
  case 'hexadecimal':
    return preg_match('/^(0x)?[0-9a-f]+$/i', $value) === 1;
  case 'boolean':
    // The Options page stores a boolean as 1 or 0.
    return preg_match('/^[01]$/', $value) === 1;
  }
  return true;
}

// Minimum values for options whose value is a number that must not go lower. The
// type check only proves they are numeric: ZM_WATCH_CHECK_INTERVAL=0 makes
// zmwatch loop on sleep(0) and query the database nonstop, and
// ZM_WATCH_MAX_DELAY=0 makes it restart every capture daemon on every pass.
// Shared by the Options page and the REST API so both refuse the same values.
function configOptionMinimum($name) {
  $minimums = array(
    'ZM_WATCH_CHECK_INTERVAL' => 1,
    'ZM_WATCH_MAX_DELAY' => 1,
  );
  return isset($minimums[$name]) ? $minimums[$name] : null;
}

function configSelectChoices($choices, $current) {
  // Keep a saved value that is not among the choices selectable so a save leaves it as is.
  if ($current !== null && $current !== '' && !array_key_exists($current, $choices)) $choices[$current] = $current;
  return $choices;
}
