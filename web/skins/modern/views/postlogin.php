<?php
ModernLayout::start(translate('LoggingIn'));
$out = '<div class="d-flex justify-content-center align-items-center py-5">'
  . '<div class="zm-auth-card card w-100 p-4">';
echo $out;
require __DIR__ . '/../../../includes/views/postlogin_content.php';
$out = '</div></div>';
echo $out;
ModernLayout::end();
?>