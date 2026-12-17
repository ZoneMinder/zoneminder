<?php
// web/ajax/cloud.php models, train, cancel and install: training models on
// ZoneMinder+ and installing them. Each request runs in a child process against a
// fake cloud served by php -S, which records what it receives.
//
// Run as: php tests/php/test_ajax_cloud_models.php [web root]

namespace ZM {
  function Debug($s) {}
  function Warning($s) {}
  function Error($s) {}
}

namespace {
  // Child: answer one request and print the outcome.
  if (isset($argv[2])) {
    class AjaxError extends Exception {}
    class AjaxDone extends Exception { public $data; }
    function ajaxError($m, $c = 0, $r = '') { throw new AjaxError($m); }
    function ajaxResponse($d = array()) { $e = new AjaxDone(); $e->data = $d; throw $e; }
    function canEdit($r) { return $GLOBALS['setup']['canEdit']; }
    function validHtmlStr($v) { return htmlspecialchars($v); }
    function translate($s) { return $s; }

    $setup = unserialize(base64_decode($argv[2]));
    define('ZM_CLOUD_URL', $setup['url']);
    define('ZM_CLOUD_API_KEY', $setup['key']);
    if ($setup['modelDir'] !== null) define('ZM_CLOUD_MODEL_DIR', $setup['modelDir']);
    define('ZM_VERSION', '1.39.99');
    if (isset($setup['deadline'])) define('CLOUD_DOWNLOAD_DEADLINE', $setup['deadline']);
    $user = null;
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

  $work = sys_get_temp_dir().'/zm_cloud_models_test_'.getmypid();
  $models = $work.'/models';
  mkdir($models, 0755, true);
  $model = "ONNX model bytes \x00\x01\x02 for job 12";
  $sha = hash('sha256', $model);

  // The fake cloud. control.json holds what it answers.
  file_put_contents($work.'/router.php', '<?php
    $work = '.var_export($work, true).';
    $c = json_decode(file_get_contents($work."/control.json"), true);
    $uri = $_SERVER["REQUEST_URI"];
    $path = parse_url($uri, PHP_URL_PATH);
    file_put_contents($work."/requests.log", json_encode(["method" => $_SERVER["REQUEST_METHOD"], "uri" => $uri,
      "auth" => $_SERVER["HTTP_AUTHORIZATION"] ?? "", "post" => $_POST])."\n", FILE_APPEND);
    $answer = function ($status, $body) { http_response_code($status); header("Content-Type: text/javascript"); echo json_encode($body); exit; };
    if ($path == "/api/v1/training_jobs.json" && $_SERVER["REQUEST_METHOD"] == "GET") {
      if (isset($c["jobs_status"])) $answer($c["jobs_status"], ["success" => false, "message" => "Key revoked"]);
      $answer(200, ["success" => true, "jobs" => $c["jobs"]]);
    }
    if ($path == "/api/v1/training_jobs.json") {
      if (isset($c["post_refusal"])) $answer(429, ["success" => false, "error" => "too_many_jobs", "message" => $c["post_refusal"]]);
      $answer(200, ["success" => true, "job" => $c["jobs"][0]]);
    }
    if ($path == "/api/v1/datasets.json") {
      if (isset($c["datasets_status"])) $answer($c["datasets_status"], ["success" => false, "message" => "Your ZoneMinder+ subscription does not include annotations"]);
      $answer(200, ["success" => true, "datasets" => $c["datasets"]]);
    }
    if ($path == "/api/v1/model.json") {
      if ($c["download"] == "redirect") { http_response_code(302); header("Location: /stolen"); exit; }
      if ($c["download"] == "missing") $answer(502, ["success" => false, "message" => "The model could not be read, try again later"]);
      header("Content-Type: application/octet-stream");
      $bytes = base64_decode($c["model"]);
      if ($c["download"] == "slow") {
        header("Content-Length: ".strlen($bytes));
        echo substr($bytes, 0, 10);
        flush();
        sleep(3);
        echo substr($bytes, 10);
        exit;
      }
      // Tampered: the same size, so only the hash can tell.
      echo $c["download"] == "tampered" ? str_repeat("X", strlen($bytes)) : $bytes;
      exit;
    }
    http_response_code(404);
  ');

  function job($override = []) {
    global $sha, $model;
    return $override + [
      'id' => 12, 'dataset_id' => 5, 'dataset_name' => 'Yard <cams>', 'status' => 'succeeded', 'base_model' => 'yolo11s',
      'epochs' => 50, 'image_size' => 640, 'class_names' => ['car', 'chien_é'], 'cancel_requested' => false,
      'progress' => ['epoch' => 50], 'metrics' => ['map50' => 0.61], 'error' => null,
      'model' => ['sha256' => $sha, 'size' => strlen($model), 'file' => 'zmplus_12.onnx'],
    ];
  }
  function control($override = []) {
    global $work, $model;
    file_put_contents($work.'/control.json', json_encode($override + [
      'jobs' => [job(), job(['id' => 11, 'status' => 'running', 'model' => null, 'progress' => ['epoch' => 3], 'metrics' => []])],
      'datasets' => [
        ['id' => 5, 'name' => 'Yard', 'status' => 'complete', 'image_count' => 40, 'class_names' => ['car']],
        ['id' => 6, 'name' => 'Busy', 'status' => 'uploading', 'image_count' => 2, 'class_names' => []],
      ],
      'download' => 'ok',
      'model' => base64_encode($model),
    ]));
  }
  control();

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
    $setup += ['url' => 'http://127.0.0.1:'.$GLOBALS['port'], 'key' => $GLOBALS['key'], 'modelDir' => $GLOBALS['models'],
      'canEdit' => true, 'method' => 'POST', 'request' => []];
    $out = shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.escapeshellarg($root).' '
      .escapeshellarg(base64_encode(serialize($setup))).' 2>&1');
    $result = preg_match('/^RESULT (.*)$/m', (string)$out, $m) ? $m[1] : 'no result: '.$out;
    $data = preg_match('/^DATA (.*)$/m', (string)$out, $m) ? json_decode($m[1], true) : null;
    return [$result, $data];
  }
  function requests() {
    $log = $GLOBALS['work'].'/requests.log';
    $lines = file_exists($log) ? array_map(function($l) { return json_decode($l, true); }, file($log, FILE_IGNORE_NEW_LINES)) : [];
    @unlink($log);
    return $lines;
  }

  // Refused before anything is sent
  list($r) = req($root, ['request' => ['action' => 'models'], 'canEdit' => false]);
  check('without System edit models are refused', $r, 'error:Insufficient permissions');
  foreach (['train', 'cancel', 'install'] as $action) {
    list($r) = req($root, ['request' => ['action' => $action, 'id' => '12'], 'method' => 'GET']);
    check($action.' by GET is refused', $r, 'error:Changes must be POSTed');
  }
  list($r) = req($root, ['request' => ['action' => 'models'], 'key' => '']);
  check('no key is refused', $r, 'error:CloudNotConfigured');
  check('nothing is sent when refused', requests(), []);

  // models
  list($r, $d) = req($root, ['request' => ['action' => 'models'], 'method' => 'GET']);
  check('models can be listed by GET', $r, 'ok');
  $sent = requests();
  check('jobs and datasets are asked for', array_column($sent, 'uri'), ['/api/v1/training_jobs.json', '/api/v1/datasets.json']);
  check('with the key', $sent[0]['auth'], 'Bearer '.$key);
  check('only complete datasets are offered', $d['datasets'], [['id' => 5, 'name' => 'Yard', 'image_count' => 40, 'class_names' => ['car']]]);
  check('the base models are offered', $d['base_models'], ['yolo11n', 'yolo11s', 'yolo11m']);
  check('the model directory is named', $d['model_dir'], $models);
  check('both jobs are listed', array_column($d['jobs'], 'id'), [12, 11]);
  check('a finished job has its model', $d['jobs'][0]['model'], ['sha256' => $sha, 'size' => strlen($model)]);
  check('and mAP50', $d['jobs'][0]['map50'], 0.61);
  check('not installed yet', $d['jobs'][0]['installed'], false);
  check('a running job has its epoch', [$d['jobs'][1]['epoch'], $d['jobs'][1]['epochs']], [3, 50]);
  check('and no model', $d['jobs'][1]['model'], null);

  control(['jobs' => [job(['status' => 'exploded']), job(['id' => '13']), 'junk',
    job(['id' => 14, 'model' => ['sha256' => '../../etc', 'size' => 5]])]]);
  list($r, $d) = req($root, ['request' => ['action' => 'models']]);
  check('jobs with an unknown status or a string id are dropped', array_column($d['jobs'], 'id'), [14]);
  check('a model with a bad sha256 is not offered', $d['jobs'][0]['model'], null);

  control(['datasets_status' => 403]);
  list($r, $d) = req($root, ['request' => ['action' => 'models']]);
  check('without annotations the jobs are still listed', count($d['jobs']), 2);
  check('with no datasets', $d['datasets'], []);
  check('saying why', $d['datasets_error'], 'Your ZoneMinder+ subscription does not include annotations');
  control(['jobs_status' => 401]);
  list($r) = req($root, ['request' => ['action' => 'models']]);
  check('a refused key is reported', $r, 'error:Key revoked');
  control();
  requests();

  // train
  foreach ([
    'a dataset id with text' => ['dataset_id' => '5x', 'base_model' => 'yolo11s', 'epochs' => '50'],
    'an unknown model' => ['dataset_id' => '5', 'base_model' => 'yolov8x', 'epochs' => '50'],
    'zero epochs' => ['dataset_id' => '5', 'base_model' => 'yolo11s', 'epochs' => '0'],
    'too many epochs' => ['dataset_id' => '5', 'base_model' => 'yolo11s', 'epochs' => '301'],
  ] as $name => $fields) {
    list($r) = req($root, ['request' => ['action' => 'train'] + $fields]);
    check($name.' is refused', $r, 'error:CloudTrainBadRequest');
  }
  check('refused requests send nothing', requests(), []);
  control(['jobs' => [job(['id' => 15, 'status' => 'queued', 'model' => null])]]);
  list($r, $d) = req($root, ['request' => ['action' => 'train', 'dataset_id' => '5', 'base_model' => 'yolo11n', 'epochs' => '20']]);
  check('training is requested', $r, 'ok');
  check('the queued job is answered', [$d['job']['id'], $d['job']['status']], [15, 'queued']);
  $sent = requests();
  check('posted to the training API', [$sent[0]['method'], $sent[0]['uri']], ['POST', '/api/v1/training_jobs.json']);
  check('with the request', $sent[0]['post'], ['dataset_id' => '5', 'base_model' => 'yolo11n', 'epochs' => '20']);
  control(['post_refusal' => 'You can have 2 training jobs queued or running at once']);
  list($r) = req($root, ['request' => ['action' => 'train', 'dataset_id' => '5', 'base_model' => 'yolo11n', 'epochs' => '20']]);
  check('the cloud\'s refusal is passed on', $r, 'error:You can have 2 training jobs queued or running at once');

  // cancel
  control(['jobs' => [job(['id' => 11, 'status' => 'running', 'cancel_requested' => true, 'model' => null])]]);
  requests();
  list($r, $d) = req($root, ['request' => ['action' => 'cancel', 'id' => '11']]);
  check('a job is cancelled', $d['job']['stopping'], true);
  check('by posting action=cancel', requests()[0]['post'], ['action' => 'cancel', 'id' => '11']);
  list($r) = req($root, ['request' => ['action' => 'cancel', 'id' => '../11']]);
  check('a bad job id is refused', $r, 'error:CloudTrainBadRequest');

  // install
  control();
  requests();
  list($r) = req($root, ['request' => ['action' => 'install', 'id' => '11']]);
  check('a job without a model cannot be installed', $r, 'error:CloudModelNotReady');
  list($r) = req($root, ['request' => ['action' => 'install', 'id' => '99']]);
  check('nor can an unknown job', $r, 'error:CloudModelNotReady');
  list($r) = req($root, ['request' => ['action' => 'install', 'id' => '12'], 'modelDir' => $work.'/nonesuch']);
  check('a missing model directory is reported', $r, 'error:CloudModelDirNotWritable');
  check('nothing was downloaded', array_column(requests(), 'uri'), array_fill(0, 3, '/api/v1/training_jobs.json'));

  control(['download' => 'tampered']);
  list($r) = req($root, ['request' => ['action' => 'install', 'id' => '12']]);
  check('a model that does not match the listing is refused', $r, 'error:CloudModelChanged');
  check('and nothing is left installed', glob($models.'/zmplus_12/{,.}*[!.]', GLOB_BRACE), []);
  control(['download' => 'missing']);
  list($r) = req($root, ['request' => ['action' => 'install', 'id' => '12']]);
  check('a download error passes on the cloud\'s message', $r, 'error:The model could not be read, try again later');
  control(['download' => 'redirect']);
  requests();
  list($r) = req($root, ['request' => ['action' => 'install', 'id' => '12']]);
  check('a redirected download fails', $r, 'error:CloudUnexpectedResponse');
  check('without following the redirect', in_array('/stolen', array_column(requests(), 'uri'), true), false);

  control(['download' => 'slow']);
  list($r) = req($root, ['request' => ['action' => 'install', 'id' => '12'], 'deadline' => 1]);
  check('a download past its deadline fails', $r, 'error:CloudModelDownloadFailed');
  check('and nothing is left installed', glob($models.'/zmplus_12/{,.}*[!.]', GLOB_BRACE), []);

  control();
  @mkdir($models.'/zmplus_12/zmplus.json', 0755, true);
  list($r) = req($root, ['request' => ['action' => 'install', 'id' => '12']]);
  check('a model whose description cannot be written is refused', $r, 'error:CloudModelDirNotWritable');
  check('and is not put where pyzm would use it', file_exists($models.'/zmplus_12/zmplus_12.onnx'), false);
  check('nor is its download left behind', glob($models.'/zmplus_12/.download*'), []);
  rmdir($models.'/zmplus_12/zmplus.json');

  list($r, $d) = req($root, ['request' => ['action' => 'install', 'id' => '12']]);
  check('a model is installed', $r, 'ok');
  $file = $models.'/zmplus_12/zmplus_12.onnx';
  check('where pyzm finds it', $d['path'], $file);
  check('with the bytes the cloud listed', @file_get_contents($file), $model);
  $sent = requests();
  check('downloaded with the key', [$sent[1]['uri'], $sent[1]['auth']], ['/api/v1/model.json?job_id=12', 'Bearer '.$key]);
  $info = json_decode(file_get_contents($models.'/zmplus_12/zmplus.json'), true);
  check('described in zmplus.json', [$info['job_id'], $info['sha256'], $info['class_names'], $info['dataset']],
    [12, $sha, ['car', 'chien_é'], 'Yard <cams>']);
  check('only the model and its description are left', array_map('basename', glob($models.'/zmplus_12/{,.}*[!.]', GLOB_BRACE)),
    ['zmplus.json', 'zmplus_12.onnx']);
  check('the answer says installed', $d['job']['installed'], true);
  list($r, $d) = req($root, ['request' => ['action' => 'models']]);
  check('models then lists it as installed', $d['jobs'][0]['installed'], true);
  file_put_contents($file, 'replaced');
  file_put_contents($models.'/zmplus_12/zmplus.json', json_encode(['sha256' => str_repeat('0', 64)]));
  list($r, $d) = req($root, ['request' => ['action' => 'models']]);
  check('a different model in its place is not the installed one', $d['jobs'][0]['installed'], false);
  list($r) = req($root, ['request' => ['action' => 'install', 'id' => '12']]);
  check('installing again replaces it', @file_get_contents($file), $model);

  proc_terminate($server);
  proc_close($server);
  exec('rm -rf '.escapeshellarg($work));

  echo $failures ? "$failures failed\n" : "All passed\n";
  exit($failures ? 1 : 0);
}
