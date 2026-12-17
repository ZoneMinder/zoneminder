<?php
// ZoneMinder+ (cloud.zoneminder.com) connection.
//
// status        asks the cloud what account and subscription ZM_CLOUD_API_KEY belongs
//               to, for Options > ZoneMinder+.
// upload_start  sends the cloud a manifest of the training dataset (each image's
//               sha256, size and boxes, classes by name) and answers with the images
//               the cloud does not have yet.
// upload_image  sends one of those images.
// models        lists the account's datasets and training jobs, and which models are
//               installed here.
// train         asks the cloud to train a model on a dataset.
// cancel        cancels a training job.
// install       downloads a trained model into ZM_CLOUD_MODEL_DIR, where pyzm finds it.

// The key is a credential only those who can change the options may use.
if (!canEdit('System')) {
  ajaxError('Insufficient permissions');
  return;
}

const CLOUD_KEY_PATTERN = '/^zmp_[A-Za-z0-9_-]{32}$/';
const CLOUD_TIMEOUT = 10;
// Uploads carry whole images, so they may take longer than a status check.
const CLOUD_UPLOAD_TIMEOUT = 120;
const CLOUD_SHA256_PATTERN = '/^[0-9a-f]{64}$/';
// Names the cloud accepts for an image: training samples are event_<id>_frame_<frame>.jpg.
const CLOUD_IMAGE_NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/';
const CLOUD_CLASS_PATTERN = '/^[\p{L}\p{M}0-9_-]{1,64}$/u';
const CLOUD_DATASET_NAME_MAX = 100;
const CLOUD_MAX_IMAGES = 20000;
// Largest manifest the cloud reads.
const CLOUD_MAX_MANIFEST_BYTES = 8 * 1024 * 1024;
// Models the cloud trains from.
const CLOUD_BASE_MODELS = ['yolo11n', 'yolo11s', 'yolo11m'];
const CLOUD_MAX_EPOCHS = 300;
// Largest model the cloud makes.
const CLOUD_MAX_MODEL_BYTES = 512 * 1024 * 1024;
// Seconds a model download may go without receiving anything.
const CLOUD_DOWNLOAD_TIMEOUT = 120;
// Seconds a whole model download may take (512 MB at about 300 kB/s).
if (!defined('CLOUD_DOWNLOAD_DEADLINE')) define('CLOUD_DOWNLOAD_DEADLINE', 1800);
const CLOUD_JOB_STATUSES = ['queued', 'running', 'succeeded', 'failed', 'cancelled'];

/**
 * A ZoneMinder+ base address without its trailing slash, or null when it is not an
 * http or https URL with a host.
 */
function cloudBaseUrl($base) {
  $base = is_string($base) ? trim($base) : '';
  $parts = parse_url($base);
  // No user name, password, query or fragment: https://cloud.zoneminder.com@evil/
  // would send the key to evil.
  if (!$parts || empty($parts['host']) || !isset($parts['scheme'])
    || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)
    || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
    || strpbrk($base, '@?#') !== false) {
    return null;
  }
  return rtrim($base, '/');
}

/**
 * The account endpoint under a ZoneMinder+ base address, or null when the address
 * is not usable (see cloudBaseUrl).
 */
function cloudAccountUrl($base) {
  $base = cloudBaseUrl($base);
  return $base === null ? null : $base.'/api/v1/account.json';
}

/**
 * GET $url with the key as a Bearer token. Returns [http status (0 when there was
 * no answer), body, error text]. Redirects are not followed, so the key is never
 * sent anywhere but $url.
 */
function cloudGet($url, $key) {
  return cloudRequest('GET', $url, $key, '', '', CLOUD_TIMEOUT);
}

/**
 * Sends a request with the key as a Bearer token, without following redirects.
 * Returns [http status (0 when there was no answer), body, error text].
 */
function cloudRequest($method, $url, $key, $contentType, $content, $timeout) {
  $header = 'Authorization: Bearer '.$key."\r\n".
    "Accept: application/json\r\n".
    'User-Agent: ZoneMinder/'.(defined('ZM_VERSION') ? ZM_VERSION : 'unknown')."\r\n";
  if ($contentType !== '') $header .= 'Content-Type: '.$contentType."\r\n";
  $http = [
    'method' => $method,
    'header' => $header,
    'timeout' => $timeout,
    'ignore_errors' => true,
    'follow_location' => 0,
  ];
  if ($method !== 'GET') $http['content'] = $content;
  $context = stream_context_create(['http' => $http]);
  $body = @file_get_contents($url, false, $context);
  $headers = function_exists('http_get_last_response_headers')
    ? (http_get_last_response_headers() ?? [])
    : ($http_response_header ?? []);
  $code = 0;
  if (isset($headers[0]) && preg_match('#^HTTP/\S+\s+(\d{3})#', $headers[0], $m)) $code = intval($m[1]);
  $error = '';
  if ($body === false) {
    $last = error_get_last();
    $error = $last ? $last['message'] : 'no response';
    $body = '';
  }
  return [$code, $body, $error];
}

/**
 * Turns the cloud's answer into the status shown to the user: state is one of
 * connected, unauthorized, unreachable or error, with a message, and for connected
 * the account and subscription (null when the account has none).
 */
function cloudStatusFromResponse($code, $body, $error) {
  if ($code == 0) {
    return ['state' => 'unreachable', 'message' => translate('CloudUnreachable').($error !== '' ? ' ('.$error.')' : '')];
  }
  $data = json_decode($body, true);
  if ($code == 401) {
    $message = (is_array($data) && isset($data['message']) && is_string($data['message'])) ? $data['message'] : '';
    return ['state' => 'unauthorized', 'message' => translate('CloudKeyRefused').($message !== '' ? ' ('.$message.')' : '')];
  }
  if ($code != 200 || !is_array($data) || empty($data['success']) || !isset($data['account']) || !is_array($data['account'])) {
    return ['state' => 'error', 'message' => sprintf(translate('CloudUnexpectedResponse'), $code)];
  }
  $account = [
    'name' => isset($data['account']['name']) && is_string($data['account']['name']) ? $data['account']['name'] : '',
    'email' => isset($data['account']['email']) && is_string($data['account']['email']) ? $data['account']['email'] : '',
  ];
  $subscription = null;
  if (isset($data['subscription']) && is_array($data['subscription'])) {
    $s = $data['subscription'];
    $features = (isset($s['features']) && is_array($s['features'])) ? array_values(array_filter($s['features'], 'is_string')) : [];
    $subscription = [
      'plan' => isset($s['plan']) && is_string($s['plan']) ? $s['plan'] : '',
      'status' => isset($s['status']) && is_string($s['status']) ? $s['status'] : '',
      'expires_on' => isset($s['expires_on']) && is_string($s['expires_on']) ? $s['expires_on'] : null,
      'current' => !empty($s['current']),
      'features' => $features,
    ];
  }
  return [
    'state' => 'connected',
    'message' => translate($subscription && $subscription['current'] ? 'CloudConnected' : 'CloudConnectedNoSubscription'),
    'account' => $account,
    'subscription' => $subscription,
  ];
}

/**
 * The ZoneMinder+ status for this base address and key: not_configured or
 * invalid_url / malformed_key without asking the cloud, otherwise what the cloud
 * answered (see cloudStatusFromResponse).
 */
function getCloudStatus($base, $key) {
  $key = is_string($key) ? trim($key) : '';
  if ($key === '') {
    return ['state' => 'not_configured', 'message' => translate('CloudNotConfigured')];
  }
  $url = cloudAccountUrl($base);
  if ($url === null) {
    return ['state' => 'invalid_url', 'message' => translate('CloudInvalidUrl')];
  }
  // Also keeps anything but a key out of the request header.
  if (!preg_match(CLOUD_KEY_PATTERN, $key)) {
    return ['state' => 'malformed_key', 'message' => translate('CloudMalformedKey')];
  }
  list($code, $body, $error) = cloudGet($url, $key);
  if ($code == 0) ZM\Warning('ZoneMinder+: no response from '.$url.': '.$error);
  return cloudStatusFromResponse($code, $body, $error);
}

/**
 * POSTs a multipart form: $fields are name => text, $files are
 * name => [filename, content type, bytes]. Returns what cloudRequest returns.
 */
function cloudPostMultipart($url, $key, $fields, $files) {
  $boundary = '----ZoneMinder'.bin2hex(random_bytes(16));
  $body = '';
  foreach ($fields as $name => $value) {
    $body .= '--'.$boundary."\r\n".'Content-Disposition: form-data; name="'.$name.'"'."\r\n\r\n".$value."\r\n";
  }
  foreach ($files as $name => $file) {
    list($filename, $type, $bytes) = $file;
    $body .= '--'.$boundary."\r\n"
      .'Content-Disposition: form-data; name="'.$name.'"; filename="'.$filename.'"'."\r\n"
      .'Content-Type: '.$type."\r\n\r\n".$bytes."\r\n";
  }
  $body .= '--'.$boundary."--\r\n";
  return cloudRequest('POST', $url, $key, 'multipart/form-data; boundary='.$boundary, $body, CLOUD_UPLOAD_TIMEOUT);
}

/**
 * What to tell the user when the cloud refused or failed a request: the cloud's own
 * message when it sent one, which is shown as text.
 */
function cloudErrorMessage($code, $body, $error) {
  if ($code == 0) return translate('CloudUnreachable').($error !== '' ? ' ('.$error.')' : '');
  $data = json_decode($body, true);
  if (is_array($data) && isset($data['message']) && is_string($data['message']) && $data['message'] !== '') {
    return $data['message'];
  }
  return sprintf(translate('CloudUnexpectedResponse'), $code);
}

/**
 * The base address and key to upload with, or an error message when they are
 * not set up.
 */
function cloudCredentials() {
  $key = defined('ZM_CLOUD_API_KEY') && is_string(ZM_CLOUD_API_KEY) ? trim(ZM_CLOUD_API_KEY) : '';
  if ($key === '') return translate('CloudNotConfigured');
  $base = cloudBaseUrl(defined('ZM_CLOUD_URL') ? ZM_CLOUD_URL : '');
  if ($base === null) return translate('CloudInvalidUrl');
  if (!preg_match(CLOUD_KEY_PATTERN, $key)) return translate('CloudMalformedKey');
  return [$base, $key];
}

/**
 * The training dataset directory, as ajax/training.php finds it.
 */
function cloudTrainingDir() {
  if (defined('ZM_TRAINING_DATA_DIR') && ZM_TRAINING_DATA_DIR != '') return ZM_TRAINING_DATA_DIR;
  if (defined('ZM_DIR_EVENTS') && ZM_DIR_EVENTS != '') return dirname(ZM_DIR_EVENTS).'/training';
  return '';
}

/**
 * The class names of the training dataset's data.yaml by class id, as
 * ajax/training.php writes them.
 */
function cloudTrainingClassNames($dir) {
  $yaml = $dir.'/data.yaml';
  if (!is_file($yaml)) return [];
  $names = [];
  $inNames = false;
  foreach (file($yaml, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    if (preg_match('/^names:\s*$/', $line)) {
      $inNames = true;
      continue;
    }
    if (!$inNames) continue;
    if (!preg_match('/^\s+(\d+):\s*(.+)$/', $line, $m)) break;
    $names[intval($m[1])] = trim(trim($m[2]), '"\'');
  }
  return $names;
}

/**
 * Builds the zmplus-dataset manifest of the training dataset in $dir: every image
 * with a label file, including background images whose label file is empty.
 *
 * Returns ['manifest' => ..., 'names' => sha256 => image name, 'skipped' => count]
 * or an error message. Images are skipped when the cloud could not take them: a
 * name it does not accept, a box of an unknown class or outside the image, or a
 * file that is not a readable JPEG.
 */
function buildCloudManifest($dir, $name, $share) {
  $labelDir = $dir.'/labels/all';
  $imageDir = $dir.'/images/all';
  if ($dir === '' || !is_dir($labelDir) || !is_dir($imageDir)) return translate('CloudUploadNoData');
  $classes = cloudTrainingClassNames($dir);

  $images = [];
  $names = [];
  $skipped = 0;
  $labelFiles = glob($labelDir.'/*.txt') ?: [];
  sort($labelFiles);
  foreach ($labelFiles as $labelFile) {
    $stem = basename($labelFile, '.txt');
    $imageName = $stem.'.jpg';
    $imagePath = $imageDir.'/'.$imageName;
    if (!preg_match(CLOUD_IMAGE_NAME_PATTERN, $imageName) || !is_file($imagePath)) {
      $skipped++;
      continue;
    }
    $size = @getimagesize($imagePath);
    if (!$size || $size[2] != IMAGETYPE_JPEG || $size[0] < 1 || $size[1] < 1) {
      $skipped++;
      continue;
    }
    $annotations = [];
    $usable = true;
    foreach (file($labelFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
      $parts = preg_split('/\s+/', trim($line));
      if (count($parts) < 5 || !ctype_digit($parts[0]) || !isset($classes[intval($parts[0])])) {
        $usable = false;
        break;
      }
      $class = $classes[intval($parts[0])];
      $box = array_map('floatval', array_slice($parts, 1, 4));
      list($cx, $cy, $w, $h) = $box;
      if (!preg_match(CLOUD_CLASS_PATTERN, $class) || $w <= 0 || $h <= 0
        || $cx - $w / 2 < -1e-6 || $cx + $w / 2 > 1 + 1e-6 || $cy - $h / 2 < -1e-6 || $cy + $h / 2 > 1 + 1e-6) {
        $usable = false;
        break;
      }
      $annotations[] = ['class' => $class, 'bbox' => $box];
    }
    if (!$usable) {
      $skipped++;
      continue;
    }
    $sha256 = hash_file('sha256', $imagePath);
    $image = [
      'name' => $imageName,
      'sha256' => $sha256,
      'width' => $size[0],
      'height' => $size[1],
      'annotations' => $annotations,
    ];
    if (preg_match('/^event_([1-9]\d{0,17})_frame_(alarm|snapshot|[1-9]\d{0,8})$/', $stem, $m)) {
      $image['source'] = ['event_id' => intval($m[1]), 'frame' => $m[2]];
    }
    $images[] = $image;
    if (!isset($names[$sha256])) $names[$sha256] = $imageName;
    if (count($images) > CLOUD_MAX_IMAGES) return sprintf(translate('CloudUploadTooMany'), CLOUD_MAX_IMAGES);
  }
  if (!count($images)) return translate('CloudUploadNoData');
  // Deleting a sample renumbers the classes and rewrites the label files, so
  // boxes read across such a change could carry the wrong class names.
  if (cloudTrainingClassNames($dir) !== $classes) return translate('CloudUploadDataChanged');

  $manifest = [
    'format' => 'zmplus-dataset',
    'version' => 1,
    'name' => $name,
    'share_for_curation' => $share,
    'images' => $images,
  ];
  if (defined('ZM_VERSION')) $manifest['source'] = ['zoneminder_version' => ZM_VERSION];
  return ['manifest' => $manifest, 'names' => $names, 'skipped' => $skipped];
}

/**
 * The dataset name the user gave, trimmed with runs of spaces collapsed, or a
 * default naming this server and today when they gave none.
 */
function cloudDatasetName($requested) {
  // preg_replace with /u gives null for text that is not UTF-8.
  $name = is_string($requested) ? (string)preg_replace('/\s+/u', ' ', $requested) : '';
  // The cloud refuses control characters.
  $name = trim((string)preg_replace('/[\x{0}-\x{1f}\x{7f}-\x{9f}]/u', '', $name));
  if ($name === '') $name = 'ZoneMinder '.gethostname().' '.date('Y-m-d');
  preg_match('/^.{0,'.CLOUD_DATASET_NAME_MAX.'}/us', $name, $m);
  return trim($m[0]);
}

/**
 * Sends the training dataset's manifest. Returns the dataset as the cloud describes
 * it, the images it still needs ([sha256, name] each) and how many images were
 * skipped, or an error message.
 */
function startCloudUpload($base, $key, $name, $share) {
  $built = buildCloudManifest(cloudTrainingDir(), $name, $share);
  if (is_string($built)) return $built;

  $manifest = json_encode($built['manifest'], JSON_UNESCAPED_SLASHES);
  if ($manifest === false) return translate('CloudUploadNoData');
  if (strlen($manifest) > CLOUD_MAX_MANIFEST_BYTES) return sprintf(translate('CloudUploadTooMany'), CLOUD_MAX_IMAGES);
  list($code, $body, $error) = cloudPostMultipart($base.'/api/v1/datasets.json', $key, [],
    ['manifest' => ['manifest.json', 'application/json', $manifest]]);
  $data = json_decode($body, true);
  if ($code != 200 || !is_array($data) || empty($data['success'])
    || !isset($data['dataset']['id']) || !isset($data['missing']) || !is_array($data['missing'])) {
    if ($code == 0) ZM\Warning('ZoneMinder+: no response from '.$base.': '.$error);
    return cloudErrorMessage($code, $body, $error);
  }

  $missing = [];
  foreach ($data['missing'] as $sha256) {
    // Only images this server offered are sent, whatever the cloud asks for.
    if (is_string($sha256) && isset($built['names'][$sha256])) {
      $missing[] = ['sha256' => $sha256, 'name' => $built['names'][$sha256]];
    }
  }
  return [
    'dataset' => [
      'id' => intval($data['dataset']['id']),
      'name' => isset($data['dataset']['name']) && is_string($data['dataset']['name']) ? $data['dataset']['name'] : $name,
      'status' => isset($data['dataset']['status']) && is_string($data['dataset']['status']) ? $data['dataset']['status'] : '',
    ],
    'images' => count($built['manifest']['images']),
    'skipped' => $built['skipped'],
    'missing' => $missing,
  ];
}

/**
 * Sends one training image to a dataset upload_start made. The image is read
 * from the training directory by name and must still hash to $sha256. Returns
 * ['complete' => whether the cloud has every image of the dataset, 'status' =>
 * dataset status] or an error message.
 */
function sendCloudImage($base, $key, $datasetId, $sha256, $name) {
  if (!is_string($datasetId) || !ctype_digit($datasetId) || strlen($datasetId) > 9
    || !is_string($sha256) || !preg_match(CLOUD_SHA256_PATTERN, $sha256)
    || !is_string($name) || !preg_match(CLOUD_IMAGE_NAME_PATTERN, $name)) {
    return translate('CloudUploadBadRequest');
  }
  $path = cloudTrainingDir().'/images/all/'.$name;
  $bytes = is_file($path) ? file_get_contents($path) : false;
  if ($bytes === false || hash('sha256', $bytes) !== $sha256) return sprintf(translate('CloudUploadImageChanged'), $name);

  list($code, $body, $error) = cloudPostMultipart($base.'/api/v1/dataset_image.json', $key,
    ['dataset_id' => $datasetId, 'sha256' => $sha256], ['image' => [$name, 'image/jpeg', $bytes]]);
  $data = json_decode($body, true);
  if ($code != 200 || !is_array($data) || empty($data['success']) || !isset($data['complete'])) {
    return cloudErrorMessage($code, $body, $error);
  }
  return [
    'complete' => $data['complete'] === true,
    'status' => isset($data['status']) && is_string($data['status']) ? $data['status'] : '',
  ];
}

/**
 * Where trained models are installed: one directory per model, as pyzm expects.
 */
function cloudModelDir() {
  if (defined('ZM_CLOUD_MODEL_DIR') && is_string(ZM_CLOUD_MODEL_DIR) && trim(ZM_CLOUD_MODEL_DIR) !== '') {
    return rtrim(trim(ZM_CLOUD_MODEL_DIR), '/');
  }
  return '/var/lib/zmeventnotification/models';
}

/**
 * GETs a JSON API page. Returns the decoded answer or an error message.
 */
function cloudGetJson($base, $key, $path) {
  list($code, $body, $error) = cloudRequest('GET', $base.$path, $key, '', '', CLOUD_TIMEOUT);
  $data = json_decode($body, true);
  if ($code != 200 || !is_array($data) || empty($data['success'])) return cloudErrorMessage($code, $body, $error);
  return $data;
}

/**
 * Where job $id's model is installed: [directory, model file, details file].
 */
function cloudModelPaths($modelDir, $id) {
  $dir = $modelDir.'/zmplus_'.$id;
  return [$dir, $dir.'/zmplus_'.$id.'.onnx', $dir.'/zmplus.json'];
}

/**
 * Whether job $id's model, with this sha256, is installed here.
 */
function cloudModelInstalled($modelDir, $id, $sha256) {
  list(, $file, $details) = cloudModelPaths($modelDir, $id);
  if (!is_file($file) || !is_file($details)) return false;
  $info = json_decode((string)@file_get_contents($details), true);
  return is_array($info) && isset($info['sha256']) && $info['sha256'] === $sha256;
}

/**
 * A training job from the cloud, reduced to what the training view shows, with
 * every value checked, or null when it is not a job.
 */
function cloudJobSummary($job, $modelDir) {
  if (!is_array($job) || !isset($job['id']) || !is_int($job['id']) || $job['id'] < 1
    || !isset($job['status']) || !in_array($job['status'], CLOUD_JOB_STATUSES, true)) {
    return null;
  }
  $text = function ($v) { return is_string($v) ? $v : ''; };
  $progress = (isset($job['progress']) && is_array($job['progress'])) ? $job['progress'] : [];
  $metrics = (isset($job['metrics']) && is_array($job['metrics'])) ? $job['metrics'] : [];
  $model = null;
  if ($job['status'] === 'succeeded' && isset($job['model']) && is_array($job['model'])
    && isset($job['model']['sha256']) && is_string($job['model']['sha256'])
    && preg_match(CLOUD_SHA256_PATTERN, $job['model']['sha256'])
    && isset($job['model']['size']) && is_int($job['model']['size'])) {
    $model = ['sha256' => $job['model']['sha256'], 'size' => $job['model']['size']];
  }
  return [
    'id' => $job['id'],
    'dataset_name' => $text($job['dataset_name'] ?? null),
    'status' => $job['status'],
    'base_model' => $text($job['base_model'] ?? null),
    'epochs' => isset($job['epochs']) && is_int($job['epochs']) ? $job['epochs'] : 0,
    'epoch' => isset($progress['epoch']) && is_int($progress['epoch']) ? $progress['epoch'] : null,
    'stopping' => isset($job['cancel_requested']) && $job['cancel_requested'] === true,
    'map50' => isset($metrics['map50']) && (is_float($metrics['map50']) || is_int($metrics['map50'])) ? $metrics['map50'] : null,
    'class_names' => isset($job['class_names']) && is_array($job['class_names'])
      ? array_values(array_filter($job['class_names'], 'is_string')) : [],
    'error' => $text($job['error'] ?? null),
    'model' => $model,
    'installed' => $model !== null && cloudModelInstalled($modelDir, $job['id'], $model['sha256']),
  ];
}

/**
 * The account's training jobs, newest first, as cloudJobSummary gives them, or
 * an error message.
 */
function cloudJobs($base, $key, $modelDir) {
  $data = cloudGetJson($base, $key, '/api/v1/training_jobs.json');
  if (is_string($data)) return $data;
  $jobs = (isset($data['jobs']) && is_array($data['jobs'])) ? $data['jobs'] : [];
  return array_values(array_filter(array_map(function ($job) use ($modelDir) {
    return cloudJobSummary($job, $modelDir);
  }, $jobs)));
}

/**
 * The account's datasets that can be trained on and its training jobs, for the
 * training view. A subscription without annotations lists no datasets and says
 * why. Returns the list or an error message.
 */
function listCloudModels($base, $key) {
  $modelDir = cloudModelDir();
  $jobs = cloudJobs($base, $key, $modelDir);
  if (is_string($jobs)) return $jobs;
  $datasets = [];
  $datasetsError = '';
  $data = cloudGetJson($base, $key, '/api/v1/datasets.json');
  if (is_string($data)) {
    $datasetsError = $data;
  } else {
    foreach ((isset($data['datasets']) && is_array($data['datasets'])) ? $data['datasets'] : [] as $d) {
      if (!is_array($d) || !isset($d['id']) || !is_int($d['id']) || ($d['status'] ?? '') !== 'complete') continue;
      $datasets[] = [
        'id' => $d['id'],
        'name' => isset($d['name']) && is_string($d['name']) ? $d['name'] : '',
        'image_count' => isset($d['image_count']) && is_int($d['image_count']) ? $d['image_count'] : 0,
        'class_names' => isset($d['class_names']) && is_array($d['class_names'])
          ? array_values(array_filter($d['class_names'], 'is_string')) : [],
      ];
    }
  }
  return [
    'datasets' => $datasets,
    'datasets_error' => $datasetsError,
    'jobs' => $jobs,
    'base_models' => CLOUD_BASE_MODELS,
    'model_dir' => $modelDir,
  ];
}

/**
 * Asks the cloud to train a model. Returns ['job' => summary] or an error message.
 */
function requestCloudTraining($base, $key, $datasetId, $baseModel, $epochs) {
  if (!is_string($datasetId) || !ctype_digit($datasetId) || strlen($datasetId) > 9
    || !is_string($baseModel) || !in_array($baseModel, CLOUD_BASE_MODELS, true)
    || !is_string($epochs) || !ctype_digit($epochs) || intval($epochs) < 1 || intval($epochs) > CLOUD_MAX_EPOCHS) {
    return translate('CloudTrainBadRequest');
  }
  list($code, $body, $error) = cloudPostMultipart($base.'/api/v1/training_jobs.json', $key,
    ['dataset_id' => $datasetId, 'base_model' => $baseModel, 'epochs' => $epochs], []);
  $data = json_decode($body, true);
  $job = (is_array($data) && isset($data['job'])) ? cloudJobSummary($data['job'], cloudModelDir()) : null;
  if ($code != 200 || empty($data['success']) || $job === null) return cloudErrorMessage($code, $body, $error);
  return ['job' => $job];
}

/**
 * Cancels a training job. Returns ['job' => summary] or an error message.
 */
function cancelCloudTraining($base, $key, $id) {
  if (!is_string($id) || !ctype_digit($id) || strlen($id) > 9) return translate('CloudTrainBadRequest');
  list($code, $body, $error) = cloudPostMultipart($base.'/api/v1/training_jobs.json', $key,
    ['action' => 'cancel', 'id' => $id], []);
  $data = json_decode($body, true);
  $job = (is_array($data) && isset($data['job'])) ? cloudJobSummary($data['job'], cloudModelDir()) : null;
  if ($code != 200 || empty($data['success']) || $job === null) return cloudErrorMessage($code, $body, $error);
  return ['job' => $job];
}

/**
 * Downloads $url to $dest, sending the key, without following redirects and
 * stopping past $maxBytes. Returns '' or an error message.
 */
function cloudDownload($url, $key, $dest, $maxBytes) {
  $context = stream_context_create(['http' => [
    'method' => 'GET',
    'header' => 'Authorization: Bearer '.$key."\r\n".
      'User-Agent: ZoneMinder/'.(defined('ZM_VERSION') ? ZM_VERSION : 'unknown')."\r\n",
    'timeout' => CLOUD_DOWNLOAD_TIMEOUT,
    'ignore_errors' => true,
    'follow_location' => 0,
  ]]);
  $in = @fopen($url, 'rb', false, $context);
  if ($in === false) {
    $last = error_get_last();
    return translate('CloudUnreachable').($last ? ' ('.$last['message'].')' : '');
  }
  $meta = stream_get_meta_data($in);
  $headers = isset($meta['wrapper_data']) && is_array($meta['wrapper_data']) ? $meta['wrapper_data'] : [];
  $code = (isset($headers[0]) && preg_match('#^HTTP/\S+\s+(\d{3})#', $headers[0], $m)) ? intval($m[1]) : 0;
  if ($code != 200) {
    $body = (string)stream_get_contents($in, 65536);
    fclose($in);
    return cloudErrorMessage($code, $body, '');
  }
  $out = @fopen($dest, 'wb');
  if ($out === false) {
    fclose($in);
    return sprintf(translate('CloudModelDirNotWritable'), dirname($dest));
  }
  $total = 0;
  $error = '';
  // The stream timeout only bounds each read; this bounds the whole download.
  $deadline = microtime(true) + CLOUD_DOWNLOAD_DEADLINE;
  while (!feof($in)) {
    $chunk = fread($in, 1048576);
    // Checked after the read, which can itself take up to the stream timeout.
    if ($chunk === false || microtime(true) > $deadline) {
      $error = translate('CloudModelDownloadFailed');
      break;
    }
    $total += strlen($chunk);
    if ($total > $maxBytes) {
      $error = translate('CloudModelDownloadFailed');
      break;
    }
    if (fwrite($out, $chunk) !== strlen($chunk)) {
      $error = sprintf(translate('CloudModelDirNotWritable'), dirname($dest));
      break;
    }
  }
  fclose($in);
  if (!fclose($out) && $error === '') $error = sprintf(translate('CloudModelDirNotWritable'), dirname($dest));
  return $error;
}

/**
 * Downloads job $id's model into its own directory under ZM_CLOUD_MODEL_DIR, with
 * zmplus.json describing it, after checking it is the model the cloud listed.
 * Returns ['job' => summary, 'path' => model file] or an error message.
 */
function installCloudModel($base, $key, $id) {
  if (!is_string($id) || !ctype_digit($id) || strlen($id) > 9) return translate('CloudTrainBadRequest');
  $modelDir = cloudModelDir();
  $jobs = cloudJobs($base, $key, $modelDir);
  if (is_string($jobs)) return $jobs;
  $job = null;
  foreach ($jobs as $j) {
    if ($j['id'] === intval($id)) $job = $j;
  }
  if ($job === null || $job['model'] === null) return translate('CloudModelNotReady');
  if ($job['model']['size'] > CLOUD_MAX_MODEL_BYTES) return translate('CloudModelDownloadFailed');
  if (!is_dir($modelDir) || !is_writable($modelDir)) return sprintf(translate('CloudModelDirNotWritable'), $modelDir);

  list($dir, $file, $details) = cloudModelPaths($modelDir, $job['id']);
  if (!is_dir($dir) && !@mkdir($dir, 0755)) return sprintf(translate('CloudModelDirNotWritable'), $modelDir);
  // pyzm only looks at .onnx files, so it never sees a partial download. Each
  // install has its own file, so two at once cannot overwrite each other's
  // checked download.
  $partial = $dir.'/.download.'.bin2hex(random_bytes(8)).'.part';
  $error = cloudDownload($base.'/api/v1/model.json?job_id='.$job['id'], $key, $partial, CLOUD_MAX_MODEL_BYTES);
  clearstatcache(true, $partial);
  if ($error === '' && (filesize($partial) !== $job['model']['size'] || hash_file('sha256', $partial) !== $job['model']['sha256'])) {
    $error = translate('CloudModelChanged');
  }
  if ($error !== '') {
    @unlink($partial);
    return $error;
  }
  $info = [
    'source' => 'ZoneMinder+',
    'cloud' => $base,
    'job_id' => $job['id'],
    'dataset' => $job['dataset_name'],
    'base_model' => $job['base_model'],
    'class_names' => $job['class_names'],
    'map50' => $job['map50'],
    'sha256' => $job['model']['sha256'],
    'installed_on' => gmdate('c'),
  ];
  // The description first: once the model is in place pyzm uses it, so it must
  // not be there without its description.
  if (@file_put_contents($details, json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n") === false
    || !@rename($partial, $file)) {
    @unlink($partial);
    if (!is_file($file)) @unlink($details);
    return sprintf(translate('CloudModelDirNotWritable'), $dir);
  }
  $job['installed'] = true;
  return ['job' => $job, 'path' => $file];
}

$action = (isset($_REQUEST['action']) && is_string($_REQUEST['action'])) ? $_REQUEST['action'] : '';
switch ($action) {
case 'status' :
  ajaxResponse(getCloudStatus(
    defined('ZM_CLOUD_URL') ? ZM_CLOUD_URL : '',
    defined('ZM_CLOUD_API_KEY') ? ZM_CLOUD_API_KEY : ''
  ));
  break;
case 'upload_start' :
case 'upload_image' :
  if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    ajaxError('Uploads must be POSTed');
    break;
  }
  // The dataset holds frames of every monitor's events.
  global $user;
  if ($user && count($user->unviewableMonitorIds())) {
    ajaxError(translate('CloudUploadAllMonitors'));
    break;
  }
  $credentials = cloudCredentials();
  if (is_string($credentials)) {
    ajaxError($credentials);
    break;
  }
  list($base, $key) = $credentials;
  if (function_exists('set_time_limit')) set_time_limit(0);
  if ($action == 'upload_start') {
    $result = startCloudUpload($base, $key, cloudDatasetName($_REQUEST['name'] ?? ''),
      isset($_REQUEST['share']) && $_REQUEST['share'] === '1');
  } else {
    $result = sendCloudImage($base, $key, $_REQUEST['dataset_id'] ?? '', $_REQUEST['sha256'] ?? '', $_REQUEST['name'] ?? '');
  }
  if (is_string($result)) {
    ajaxError($result);
  } else {
    ajaxResponse($result);
  }
  break;
case 'models' :
case 'train' :
case 'cancel' :
case 'install' :
  if ($action != 'models' && ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    ajaxError('Changes must be POSTed');
    break;
  }
  $credentials = cloudCredentials();
  if (is_string($credentials)) {
    ajaxError($credentials);
    break;
  }
  list($base, $key) = $credentials;
  if ($action == 'models') {
    $result = listCloudModels($base, $key);
  } else if ($action == 'train') {
    $result = requestCloudTraining($base, $key, $_REQUEST['dataset_id'] ?? '', $_REQUEST['base_model'] ?? '', $_REQUEST['epochs'] ?? '');
  } else if ($action == 'cancel') {
    $result = cancelCloudTraining($base, $key, $_REQUEST['id'] ?? '');
  } else {
    if (function_exists('set_time_limit')) set_time_limit(0);
    $result = installCloudModel($base, $key, $_REQUEST['id'] ?? '');
  }
  if (is_string($result)) {
    ajaxError($result);
  } else {
    ajaxResponse($result);
  }
  break;
default :
  ajaxError('Unknown action '.validHtmlStr($action));
}
