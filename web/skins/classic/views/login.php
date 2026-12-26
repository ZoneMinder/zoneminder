<?php
// First run (firstRunAccount() in auth.php): ask whether to require a login
// instead of showing the login form. The form's nonce goes in the session
// before any output, since the visitor may have no session cookie yet.
$loginPrepareOnly = true;
require __DIR__ . '/../../../includes/views/login_content.php';
unset($loginPrepareOnly);

xhtmlHeaders(__FILE__, translate('Login'));
getBodyTopHTML();
echo getNavBarHTML();
// Render the shared login markup using the state prepared before output.
require __DIR__ . '/../../../includes/views/login_content.php';
xhtmlFooter();
?>
