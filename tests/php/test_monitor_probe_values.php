<?php
/*
 * Applying a probe to the monitor form must not URL decode the payload a second
 * time. probeCameras()/probeProfiles() already decoded what they needed; only
 * the credentials in Path are deliberately encoded twice (onvifprobe.php) so
 * that the monitor form can split them from the path.
 *
 * Run: php tests/php/test_monitor_probe_values.php [root]
 * Pass a worktree root as the first argument to run against another copy.
 */
namespace {
  $root = isset($argv[1]) ? rtrim($argv[1], '/') : dirname(__DIR__, 2);
  $viewFile = $root.'/web/skins/classic/views/monitor.php';
  $functionsFile = $root.'/web/includes/functions.php';

  $tests = 0;
  $failures = 0;
  function check($label, $got, $want) {
    global $tests, $failures;
    $tests++;
    if ($got === $want) {
      echo "  ok  - $label\n";
      return;
    }
    $failures++;
    echo "  FAIL - $label\n    got:  ".var_export($got, true)."\n    want: ".var_export($want, true)."\n";
  }

  function extract_function($src, $name) {
    $sig = strpos($src, 'function '.$name.'(');
    if ($sig === false) return null;
    $brace = strpos($src, '{', $sig);
    $depth = 0;
    for ($i = $brace; $i < strlen($src); $i++) {
      if ($src[$i] === '{') $depth++;
      elseif ($src[$i] === '}') {
        $depth--;
        if ($depth === 0) return substr($src, $sig, $i - $sig + 1);
      }
    }
    return null;
  }

  // The probe block uses this to locate the credentials in Path.
  $fnSource = file_get_contents($functionsFile);
  $authFn = extract_function($fnSource, 'extract_auth_values_from_url');
  if ($authFn === null) {
    echo "  FAIL - extract_auth_values_from_url() not found\n";
    exit(1);
  }
  eval($authFn);

  class ProbeMonitor {
    public $values = array();
    public function __set($name, $value) {
      $this->values[$name] = $value;
    }
  }

  $source = file_get_contents($viewFile);
  $startMarker = "if (!empty(\$_REQUEST['probe']) and is_string(\$_REQUEST['probe'])) {";
  $endMarker = '} # end if apply probe settings';
  $start = strpos($source, $startMarker);
  $end = $start === false ? false : strpos($source, $endMarker, $start);
  if ($start === false || $end === false) {
    echo "  FAIL - could not locate the probe block in $viewFile\n";
    exit(1);
  }
  $block = substr($source, $start, $end + strlen($endMarker) - $start);

  define('ZM_HAS_V4L2', false);

  function applyProbe($block, $probe) {
    $_REQUEST = array('probe' => base64_encode(json_encode($probe)));
    $monitor = new ProbeMonitor();
    eval($block);
    return $monitor->values;
  }

  // (a) An ONVIF profile: the camera name holds a literal +, a note holds a
  // literal percent sequence, and the path has its own escapes. Only the
  // deliberately double encoded credentials are decoded, once.
  $username = 'u/ser';
  $password = 'p@ss/word';
  $path = 'rtsp://'.rawurlencode(rawurlencode($username)).':'.rawurlencode(rawurlencode($password))
    .'@10.0.0.5/stream%2Fone?token=%26%3D';
  $values = applyProbe($block, array(
    'Function' => 'Monitor',
    'Type'     => 'Ffmpeg',
    'Host'     => '10.0.0.5',
    'Name'     => 'Cam+V1',
    'Notes'    => "location/city=A%20B\n",
    'Path'     => $path,
  ));
  check('a literal + in the name is kept', $values['Name'], 'Cam+V1');
  check('a literal percent sequence in the notes is kept', $values['Notes'], "location/city=A%20B\n");
  check('the host is kept', $values['Host'], '10.0.0.5');
  check('the credentials are decoded once and the rest of the path is kept',
    $values['Path'], 'rtsp://u%2Fser:p%40ss%2Fword@10.0.0.5/stream%2Fone?token=%26%3D');

  // (b) A path with no credentials keeps every escape the camera sent.
  $values = applyProbe($block, array(
    'Type' => 'Ffmpeg',
    'Path' => 'rtsp://10.0.0.5/live%2Fmain?x=%26%3D',
  ));
  check('a path with no credentials is not decoded', $values['Path'], 'rtsp://10.0.0.5/live%2Fmain?x=%26%3D');

  // (c) The classic probe path already carries raw credentials; leaving it
  // alone keeps a literal + in the password.
  $values = applyProbe($block, array(
    'Type' => 'Ffmpeg',
    'Path' => 'rtsp://admin:a+b@10.0.0.5/s0',
  ));
  check('raw credentials with a + are kept', $values['Path'], 'rtsp://admin:a+b@10.0.0.5/s0');

  echo "\n$tests tests, $failures failures\n";
  exit($failures ? 1 : 0);
}
