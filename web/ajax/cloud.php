<?php
// ZoneMinder+ (cloud.zoneminder.com) connection. The status action asks the cloud
// what account and subscription ZM_CLOUD_API_KEY belongs to, for Options > ZoneMinder+.

// The key is a credential only those who can change the options may use.
if (!canEdit('System')) {
  ajaxError('Insufficient permissions');
  return;
}

const CLOUD_KEY_PATTERN = '/^zmp_[A-Za-z0-9_-]{32}$/';
const CLOUD_TIMEOUT = 10;

/**
 * The account endpoint under a ZoneMinder+ base address, or null when the address
 * is not an http or https URL with a host.
 */
function cloudAccountUrl($base) {
  $base = is_string($base) ? trim($base) : '';
  $parts = parse_url($base);
  if (!$parts || empty($parts['host']) || !isset($parts['scheme'])
    || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
    return null;
  }
  return rtrim($base, '/').'/api/v1/account.json';
}

/**
 * GET $url with the key as a Bearer token. Returns [http status (0 when there was
 * no answer), body, error text]. Redirects are not followed, so the key is never
 * sent anywhere but $url.
 */
function cloudGet($url, $key) {
  $context = stream_context_create(['http' => [
    'method' => 'GET',
    'header' => 'Authorization: Bearer '.$key."\r\n".
      "Accept: application/json\r\n".
      'User-Agent: ZoneMinder/'.(defined('ZM_VERSION') ? ZM_VERSION : 'unknown')."\r\n",
    'timeout' => CLOUD_TIMEOUT,
    'ignore_errors' => true,
    'follow_location' => 0,
  ]]);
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

$action = (isset($_REQUEST['action']) && is_string($_REQUEST['action'])) ? $_REQUEST['action'] : '';
switch ($action) {
case 'status' :
  ajaxResponse(getCloudStatus(
    defined('ZM_CLOUD_URL') ? ZM_CLOUD_URL : '',
    defined('ZM_CLOUD_API_KEY') ? ZM_CLOUD_API_KEY : ''
  ));
  break;
default :
  ajaxError('Unknown action '.validHtmlStr($action));
}
