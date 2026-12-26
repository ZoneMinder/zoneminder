<?php
// web/ajax/cloud.php upload_start and upload_image: sending the training dataset to
// ZoneMinder+. Each request runs in a child process against a fake cloud served by
// php -S, which records the manifest and images it receives.
//
// Run as: php tests/php/test_ajax_cloud_upload.php [web root]

namespace ZM {
  function Debug($s) {}
  function Warning($s) {}
  function Error($s) {}
}

namespace {
  const TINY_JPEG = '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=';

  // Child: answer one request and print the outcome.
  if (isset($argv[2])) {
    class AjaxError extends Exception {}
    class AjaxDone extends Exception { public $data; }
    class FakeUser {
      public $denied;
      function __construct($denied) { $this->denied = $denied; }
      function unviewableMonitorIds() { return $this->denied; }
    }
    function ajaxError($m, $c = 0, $r = '') { throw new AjaxError($m); }
    function ajaxResponse($d = array()) { $e = new AjaxDone(); $e->data = $d; throw $e; }
    function canEdit($r) { return $GLOBALS['setup']['canEdit']; }
    function validHtmlStr($v) { return htmlspecialchars($v); }
    function translate($s) { return $s; }

    $setup = unserialize(base64_decode($argv[2]));
    if ($setup['url'] !== null) define('ZM_CLOUD_URL', $setup['url']);
    if ($setup['key'] !== null) define('ZM_CLOUD_API_KEY', $setup['key']);
    define('ZM_TRAINING_DATA_DIR', $setup['dir']);
    define('ZM_VERSION', '1.39.99');
    $user = $setup['denied'] === null ? null : new FakeUser($setup['denied']);
    $_SERVER['REQUEST_METHOD'] = $setup['method'];
    $_REQUEST = $setup['request'];
    try { include $argv[1].'/ajax/cloud.php'; echo "RESULT fell-through\n"; }
    catch (AjaxError $e) { echo 'RESULT error:'.$e->getMessage()."\n"; }
    catch (AjaxDone $e) { echo "RESULT ok\n"; echo 'DATA '.json_encode($e->data)."\n"; }
    exit(0);
  }

  $root = isset($argv[1]) ? $argv[1] : __DIR__.'/../../web';

  $failures = 0;
  function check($name, $got, $want) {
    global $failures;
    if ($got === $want) echo "ok - $name\n";
    else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
  }

  function freePort() {
    $s = stream_socket_server('tcp://127.0.0.1:0');
    $name = stream_socket_get_name($s, false);
    fclose($s);
    return intval(substr($name, strrpos($name, ':') + 1));
  }

  $work = sys_get_temp_dir().'/zm_cloud_upload_test_'.getmypid();
  $dir = $work.'/training';
  mkdir($dir.'/images/all', 0755, true);
  mkdir($dir.'/labels/all', 0755, true);
  mkdir($work.'/received');

  // The training dataset, as ajax/training.php writes it.
  file_put_contents($dir.'/data.yaml', "path: .\ntrain: images/all\nval: images/all\nnames:\n  0: \"person\"\n  1: \"car\"\n  2: \"bad label\"\n");
  $shas = [];
  function sample($stem, $label, $image = 'jpeg') {
    global $dir, $shas;
    file_put_contents($dir.'/labels/all/'.$stem.'.txt', $label);
    if ($image === null) return;
    $bytes = $image === 'jpeg' ? base64_decode(TINY_JPEG).$stem : "\x89PNG\r\n\x1a\n".$stem;
    file_put_contents($dir.'/images/all/'.$stem.'.jpg', $bytes);
    $shas[$stem] = hash('sha256', $bytes);
  }
  sample('event_1_frame_alarm', "0 0.500000 0.500000 0.200000 0.400000\n1 0.100000 0.900000 0.200000 0.200000\n");
  sample('event_2_frame_10', '');                                 // background
  sample('imported', "1 0.5 0.5 1 1\n");                          // not from an event
  sample('event_3_frame_5', "2 0.5 0.5 0.1 0.1\n");               // class name the cloud refuses
  sample('event_4_frame_6', "7 0.5 0.5 0.1 0.1\n");               // class not in data.yaml
  sample('event_5_frame_7', "0 0.95 0.5 0.2 0.1\n");              // box past the edge
  sample('my image', "0 0.5 0.5 0.1 0.1\n");                      // name the cloud refuses
  sample('event_6_frame_8', "0 0.5 0.5 0.1 0.1\n", null);         // no image
  sample('event_7_frame_9', "0 0.5 0.5 0.1 0.1\n", 'png');        // not a JPEG
  sample('event_1234567890123456789_frame_3', '');               // event id past what the cloud takes

  // The fake cloud. control.json says how it answers.
  $log = $work.'/requests.log';
  file_put_contents($work.'/router.php', '<?php
    $work = '.var_export($work, true).';
    $control = json_decode(file_get_contents($work."/control.json"), true);
    $entry = ["uri" => $_SERVER["REQUEST_URI"], "auth" => $_SERVER["HTTP_AUTHORIZATION"] ?? "", "post" => $_POST, "files" => []];
    foreach ($_FILES as $name => $f) {
      $bytes = file_get_contents($f["tmp_name"]);
      $entry["files"][$name] = ["filename" => $f["name"], "type" => $f["type"], "sha256" => hash("sha256", $bytes)];
      if ($name == "manifest") file_put_contents($work."/received/manifest.json", $bytes);
    }
    file_put_contents($work."/requests.log", json_encode($entry)."\n", FILE_APPEND);
    header("Content-Type: text/javascript");
    $mode = $control["mode"];
    if ($mode == "redirect") { http_response_code(302); header("Location: /stolen"); exit; }
    if ($mode == "refuse") { http_response_code(400); echo json_encode(["success" => false, "error" => "invalid_manifest", "message" => "The manifest has no images"]); exit; }
    if ($mode == "html") { http_response_code(500); echo "<html>oops</html>"; exit; }
    if ($_SERVER["REQUEST_URI"] == "/api/v1/datasets.json") {
      $manifest = json_decode(file_get_contents($work."/received/manifest.json"), true);
      $missing = array_slice(array_column($manifest["images"], "sha256"), 1);
      $missing[] = str_repeat("e", 64);
      echo json_encode(["success" => true, "dataset" => ["id" => 42, "name" => $manifest["name"], "status" => "uploading"], "missing" => $missing]);
    } else {
      echo json_encode(["success" => true, "complete" => false, "status" => "uploading"]);
    }
  ');
  function control($mode) { file_put_contents($GLOBALS['work'].'/control.json', json_encode(['mode' => $mode])); }
  control('ok');

  $port = freePort();
  $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:'.$port, $work.'/router.php'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
  for ($i = 0; $i < 50; $i++) {
    $c = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
    if ($c) { fclose($c); break; }
    usleep(100000);
  }
  $key = 'zmp_'.str_repeat('K', 32);

  function req($root, $setup) {
    $setup += ['url' => 'http://127.0.0.1:'.$GLOBALS['port'], 'key' => $GLOBALS['key'], 'dir' => $GLOBALS['dir'],
      'canEdit' => true, 'denied' => null, 'method' => 'POST', 'request' => []];
    $out = shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.escapeshellarg($root).' '
      .escapeshellarg(base64_encode(serialize($setup))).' 2>&1');
    $result = preg_match('/^RESULT (.*)$/m', (string)$out, $m) ? $m[1] : 'no result: '.$out;
    $data = preg_match('/^DATA (.*)$/m', (string)$out, $m) ? json_decode($m[1], true) : null;
    return [$result, $data];
  }
  function requests() {
    $log = $GLOBALS['log'];
    $lines = file_exists($log) ? array_map(function($l) { return json_decode($l, true); }, file($log, FILE_IGNORE_NEW_LINES)) : [];
    @unlink($log);
    return $lines;
  }
  $start = ['action' => 'upload_start', 'name' => 'Driveway'];

  // Refused before anything is sent
  list($r) = req($root, ['request' => $start, 'canEdit' => false]);
  check('without System edit the upload is refused', $r, 'error:Insufficient permissions');
  list($r) = req($root, ['request' => $start, 'method' => 'GET']);
  check('an upload by GET is refused', $r, 'error:Uploads must be POSTed');
  list($r) = req($root, ['request' => $start, 'denied' => [3]]);
  check('a user denied a monitor cannot upload', $r, 'error:CloudUploadAllMonitors');
  list($r) = req($root, ['request' => $start, 'denied' => []]);
  check('a user denied no monitor can upload', $r, 'ok');
  requests();
  list($r) = req($root, ['request' => $start, 'key' => '']);
  check('no key is refused', $r, 'error:CloudNotConfigured');
  list($r) = req($root, ['request' => $start, 'key' => 'zmp_short']);
  check('a malformed key is refused', $r, 'error:CloudMalformedKey');
  list($r) = req($root, ['request' => $start, 'url' => 'ftp://example.com']);
  check('a bad address is refused', $r, 'error:CloudInvalidUrl');
  list($r) = req($root, ['request' => $start, 'dir' => $work.'/nonesuch']);
  check('no training data is refused', $r, 'error:CloudUploadNoData');
  check('nothing is sent when refused', requests(), []);

  // upload_start
  list($r, $d) = req($root, ['request' => $start]);
  check('upload_start succeeds', $r, 'ok');
  $sent = requests();
  check('one request is sent', count($sent), 1);
  check('to the datasets endpoint', $sent[0]['uri'], '/api/v1/datasets.json');
  check('with the key as a Bearer token', $sent[0]['auth'], 'Bearer '.$key);
  check('the manifest is a file part', $sent[0]['files']['manifest']['filename'] ?? null, 'manifest.json');
  $manifest = json_decode(file_get_contents($work.'/received/manifest.json'), true);
  check('manifest format', $manifest['format'], 'zmplus-dataset');
  check('manifest version', $manifest['version'], 1);
  check('manifest name', $manifest['name'], 'Driveway');
  check('not shared unless asked', $manifest['share_for_curation'], false);
  check('manifest says which ZoneMinder', $manifest['source'], ['zoneminder_version' => '1.39.99']);
  $names = array_column($manifest['images'], 'name');
  check('only images the cloud can take are listed', $names,
    ['event_1234567890123456789_frame_3.jpg', 'event_1_frame_alarm.jpg', 'event_2_frame_10.jpg', 'imported.jpg']);
  check('an event id past what the cloud takes is sent without a source', isset($manifest['images'][0]['source']), false);
  $first = $manifest['images'][1];
  check('an image has its sha256', $first['sha256'], $shas['event_1_frame_alarm']);
  check('and its size', [$first['width'], $first['height']], [1, 1]);
  check('boxes name their class', array_column($first['annotations'], 'class'), ['person', 'car']);
  check('boxes keep their YOLO values', $first['annotations'][0]['bbox'], [0.5, 0.5, 0.2, 0.4]);
  check('an event frame says where it came from', $first['source'], ['event_id' => 1, 'frame' => 'alarm']);
  check('a background image has no boxes', $manifest['images'][2]['annotations'], []);
  check('an image not from an event has no source', isset($manifest['images'][3]['source']), false);
  check('the answer has the dataset', $d['dataset'], ['id' => 42, 'name' => 'Driveway', 'status' => 'uploading']);
  check('the answer counts the images', $d['images'], 4);
  check('the answer counts the skipped images', $d['skipped'], 6);
  check('the images still to send, named, without any this server did not offer', $d['missing'], [
    ['sha256' => $shas['event_1_frame_alarm'], 'name' => 'event_1_frame_alarm.jpg'],
    ['sha256' => $shas['event_2_frame_10'], 'name' => 'event_2_frame_10.jpg'],
    ['sha256' => $shas['imported'], 'name' => 'imported.jpg'],
  ]);

  list($r, $d) = req($root, ['request' => ['action' => 'upload_start', 'name' => '  ', 'share' => '1']]);
  requests();
  $manifest = json_decode(file_get_contents($work.'/received/manifest.json'), true);
  check('shared when asked', $manifest['share_for_curation'], true);
  check('a blank name becomes this server and the date', $manifest['name'], 'ZoneMinder '.gethostname().' '.date('Y-m-d'));

  list($r, $d) = req($root, ['request' => ['action' => 'upload_start', 'name' => " Yard\n\tcams ".str_repeat('é', 200), 'share' => 'yes']]);
  requests();
  $manifest = json_decode(file_get_contents($work.'/received/manifest.json'), true);
  check('share must be 1 to share', $manifest['share_for_curation'], false);
  check('spaces in the name are collapsed', substr($manifest['name'], 0, 10), 'Yard cams ');
  check('the name is cut to 100 characters, not bytes', preg_match_all('/./us', $manifest['name']), 100);

  list($r, $d) = req($root, ['request' => ['action' => 'upload_start', 'name' => "Yard\0\x1b[31mcams\u{9b}"]]);
  requests();
  $manifest = json_decode(file_get_contents($work.'/received/manifest.json'), true);
  check('control characters are removed from the name', $manifest['name'], 'Yard[31mcams');

  list($r, $d) = req($root, ['request' => ['action' => 'upload_start', 'name' => "bad \xff name"]]);
  requests();
  $manifest = json_decode(file_get_contents($work.'/received/manifest.json'), true);
  check('a name that is not UTF-8 becomes the default', strpos($manifest['name'], 'ZoneMinder ') === 0, true);

  control('refuse');
  list($r) = req($root, ['request' => $start]);
  check('the cloud\'s refusal is passed on', $r, 'error:The manifest has no images');
  control('html');
  list($r) = req($root, ['request' => $start]);
  check('a server error is not passed through as html', $r, 'error:CloudUnexpectedResponse');
  control('redirect');
  list($r) = req($root, ['request' => $start]);
  check('a redirect is an error', strpos($r, 'error:') === 0, true);
  check('and is not followed', count(requests()), 3);
  control('ok');

  // upload_image
  $image = ['action' => 'upload_image', 'dataset_id' => '42', 'sha256' => $shas['imported'], 'name' => 'imported.jpg'];
  list($r, $d) = req($root, ['request' => $image]);
  check('upload_image succeeds', $r, 'ok');
  check('and says whether the dataset is complete', $d, ['complete' => false, 'status' => 'uploading']);
  $sent = requests();
  check('to the dataset image endpoint', $sent[0]['uri'], '/api/v1/dataset_image.json');
  check('with the key', $sent[0]['auth'], 'Bearer '.$key);
  check('naming the dataset and image', $sent[0]['post'], ['dataset_id' => '42', 'sha256' => $shas['imported']]);
  check('with the image bytes', $sent[0]['files']['image']['sha256'], $shas['imported']);
  check('as a JPEG', $sent[0]['files']['image']['type'], 'image/jpeg');

  foreach ([
    'a path in the name' => ['name' => '../data.yaml'],
    'a name with a space' => ['name' => 'my image.jpg'],
    'a dataset id that is not a number' => ['dataset_id' => '42 OR 1'],
    'a dataset id as a list' => ['dataset_id' => ['42']],
    'a bad sha256' => ['sha256' => 'abc'],
  ] as $what => $change) {
    list($r) = req($root, ['request' => array_merge($image, $change)]);
    check($what.' is refused', $r, 'error:CloudUploadBadRequest');
  }
  list($r) = req($root, ['request' => array_merge($image, ['sha256' => $shas['event_2_frame_10']])]);
  check('an image that no longer matches its sha256 is refused', $r, 'error:CloudUploadImageChanged');
  list($r) = req($root, ['request' => array_merge($image, ['name' => 'gone.jpg'])]);
  check('a missing image is refused', $r, 'error:CloudUploadImageChanged');
  check('nothing is sent for a refused image', requests(), []);

  control('html');
  list($r) = req($root, ['request' => $image]);
  check('an image the cloud fails is an error', $r, 'error:CloudUnexpectedResponse');
  requests();

  proc_terminate($server);
  proc_close($server);
  exec('rm -rf '.escapeshellarg($work));

  echo $failures ? "$failures FAILED\n" : "All passed\n";
  exit($failures ? 1 : 0);
}
