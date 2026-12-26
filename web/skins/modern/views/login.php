<?php
// First run (firstRunAccount() in auth.php): ask whether to require a login
// instead of showing the login form. The form's nonce goes in the session
// before any output, since the visitor may have no session cookie yet.
$loginPrepareOnly = true;
require __DIR__ . '/../../../includes/views/login_content.php';
unset($loginPrepareOnly);

ModernLayout::start(translate('Login'));
$out = '<div class="d-flex justify-content-center align-items-center py-5">'
  . '<div class="zm-auth-card card w-100 p-4">';
echo $out;
// Render the shared login markup using the state prepared before output.
require __DIR__ . '/../../../includes/views/login_content.php';
$out = '</div></div>';
echo $out;
ModernLayout::end();
?>
