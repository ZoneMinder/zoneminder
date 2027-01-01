<?php
// Delegate MontageLayout Save/Delete actions for workspace view to montage action handler
$montageAction = __DIR__ . '/montage.php';
if (is_file($montageAction)) {
  require_once($montageAction);
}

// Post-Redirect-Get: prevent browser F5 from re-submitting layout POST data
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($error_message) && !headers_sent()) {
  header('Location: ?view=workspace');
  exit;
}
?>