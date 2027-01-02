<?php
// jsonForScript() as web/includes/functions.php defines it, for a test that evaluates a
// views/js/*.js.php without loading the rest of functions.php.
preg_match('/^function jsonForScript\(.*?^}/ms',
  file_get_contents(__DIR__.'/../../../web/includes/functions.php'), $json_for_script);
eval($json_for_script[0]);
unset($json_for_script);
