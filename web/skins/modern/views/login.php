<?php
// First run (firstRunAccount() in auth.php): ask whether to require a login
// instead of showing the login form. The form's nonce goes in the session
// before any output, since the visitor may have no session cookie yet.
$firstRunAccount = (ZM_OPT_USE_AUTH and empty($defaultPasswordChange)) ? firstRunAccount() : null;
if ($firstRunAccount) $firstRunNonce = firstRunNonce();

ModernLayout::start(translate('Login'));
?>
    <div class="container d-flex justify-content-center align-items-center py-5">
<?php
if ( defined('ZM_OPT_USE_AUTH') and ZM_OPT_USE_AUTH ) {
  // Check for postLoginQuery in both $_GET (URL parameter) and $_SESSION
  // Give priority to URL parameter as it's more immediate
  $postLoginQuery = '';
  if (isset($_GET['postLoginQuery'])) {
    $postLoginQuery = validStr($_GET['postLoginQuery']);
  } else if (isset($_SESSION['postLoginQuery'])) {
    $postLoginQuery = validStr($_SESSION['postLoginQuery']);
  }
  if ($firstRunAccount) {
?>
    <div class="card shadow-sm w-100 zm-auth-card" id="firstRun">
      <div class="card-body p-4" id="loginform">
        <h1 class="h4 mb-3 d-flex align-items-center gap-2"><i class="material-icons md-24">settings</i> <?php echo translate('FirstRunTitle') ?></h1>
        <p class="text-body-secondary small"><?php echo translate('FirstRunIntro') ?></p>
<?php if (!empty($firstRunProblem)) { ?>
        <div id="firstRunProblem" class="alert alert-danger py-2 small" role="alert"><?php echo passwordProblemText($firstRunProblem) ?></div>
<?php } ?>
        <form name="firstRunAuthOnForm" id="firstRunAuthOn" method="post" action="?view=login">
          <input type="hidden" name="action" value="setup"/>
          <input type="hidden" name="first_run_auth" value="on"/>
          <input type="hidden" name="first_run_nonce" value="<?php echo validHtmlStr($firstRunNonce) ?>"/>
          <input type="hidden" name="username" value="<?php echo validHtmlStr($firstRunAccount->Username()) ?>" autocomplete="username"/>
          <h2 class="h6 mt-3"><?php echo translate('FirstRunAuthOn') ?></h2>
          <p class="small text-body-secondary"><?php echo translate('FirstRunAuthOnText') ?></p>
          <p class="small mb-2"><?php echo translate('Username').': <strong>'.validHtmlStr($firstRunAccount->Username()).'</strong>' ?></p>
          <div class="mb-2">
            <label for="inputNewPassword" class="form-label small mb-1"><?php echo translate('NewPassword') ?></label>
            <input type="password" id="inputNewPassword" name="new_password" minlength="<?php echo passwordMinLength() ?>" class="form-control" placeholder="<?php echo translate('NewPassword') ?>" required autofocus autocomplete="new-password"/>
          </div>
          <div class="mb-3">
            <label for="inputNewPasswordConfirm" class="form-label small mb-1"><?php echo translate('ConfirmPassword') ?></label>
            <input type="password" id="inputNewPasswordConfirm" name="new_password_confirm" class="form-control" placeholder="<?php echo translate('ConfirmPassword') ?>" required autocomplete="new-password"/>
          </div>
          <button class="btn btn-primary w-100" type="submit"><?php echo translate('FirstRunSetPassword') ?></button>
        </form>
<?php if (authSetInConfigFile()) { ?>
        <p class="mt-3 mb-0 small text-body-secondary" id="firstRunAuthFixed"><?php echo translate('FirstRunAuthFixed') ?></p>
<?php } else { ?>
        <hr class="my-3"/>
        <form name="firstRunAuthOffForm" id="firstRunAuthOff" method="post" action="?view=login">
          <input type="hidden" name="action" value="setup"/>
          <input type="hidden" name="first_run_auth" value="off"/>
          <input type="hidden" name="first_run_nonce" value="<?php echo validHtmlStr($firstRunNonce) ?>"/>
          <h2 class="h6"><?php echo translate('FirstRunAuthOff') ?></h2>
          <p class="small text-body-secondary"><?php echo translate('FirstRunAuthOffText') ?></p>
          <button class="btn btn-outline-secondary w-100" type="submit"><?php echo translate('FirstRunContinue') ?></button>
        </form>
<?php } ?>
      </div>
    </div>
<?php
  } else if (!empty($defaultPasswordChange)) {
    // The password was right but is the default one (auth.php,
    // replaceDefaultPassword()): ask for a new one before logging in.
?>
    <form class="card shadow-sm w-100 zm-auth-card" name="loginForm" id="loginForm" method="post" action="?view=login">
      <input type="hidden" name="action" value="login"/>
      <input type="hidden" name="postLoginQuery" value="<?php echo validHtmlStr($postLoginQuery); ?>" />
      <input type="hidden" name="password_change_nonce" value="<?php echo validHtmlStr($defaultPasswordChange['nonce']) ?>"/>
      <input type="hidden" name="username" value="<?php echo validHtmlStr($defaultPasswordChange['username']) ?>"/>

      <div class="card-body p-4" id="loginform">
        <h1 class="h4 mb-3 d-flex align-items-center gap-2"><i class="material-icons md-24">account_circle</i> <?php echo validHtmlStr(ZM_WEB_TITLE) . ' ' . translate('Login') ?></h1>
        <div id="passwordChangeRequired" class="alert alert-warning py-2 small" role="alert"><?php echo translate('DefaultPasswordChange') ?></div>
<?php if ($defaultPasswordChange['problem']) { ?>
        <div id="passwordChangeProblem" class="alert alert-danger py-2 small" role="alert"><?php echo passwordProblemText($defaultPasswordChange['problem']) ?></div>
<?php } ?>
        <p class="small mb-2"><?php echo translate('Username').': <strong>'.validHtmlStr($defaultPasswordChange['username']).'</strong>' ?></p>

        <div class="mb-2">
          <label for="inputPassword" class="form-label small mb-1"><?php echo translate('Password') ?></label>
          <input type="password" id="inputPassword" name="password" class="form-control" placeholder="<?php echo translate('Password') ?>" required autocomplete="current-password"/>
        </div>
        <div class="mb-2">
          <label for="inputNewPassword" class="form-label small mb-1"><?php echo translate('NewPassword') ?></label>
          <input type="password" id="inputNewPassword" name="new_password" minlength="<?php echo passwordMinLength() ?>" class="form-control" placeholder="<?php echo translate('NewPassword') ?>" required autofocus autocomplete="new-password"/>
        </div>
        <div class="mb-3">
          <label for="inputNewPasswordConfirm" class="form-label small mb-1"><?php echo translate('ConfirmPassword') ?></label>
          <input type="password" id="inputNewPasswordConfirm" name="new_password_confirm" class="form-control" placeholder="<?php echo translate('ConfirmPassword') ?>" required autocomplete="new-password"/>
        </div>
        <button class="btn btn-primary w-100" type="submit"><?php echo translate('Save') ?></button>
      </div>
    </form>
<?php
  } else {
?>
    <form class="card shadow-sm w-100 zm-auth-card" name="loginForm" id="loginForm" method="post" action="?view=login">
      <input type="hidden" name="action" value="login"/>
      <input type="hidden" name="postLoginQuery" value="<?php echo validHtmlStr($postLoginQuery); ?>" />

      <div class="card-body p-4" id="loginform">
        <div id="loginError" class="hidden alert alert-danger py-2 small align-items-center gap-2" role="alert">
          <i class="material-icons md-18" aria-hidden="true">error_outline</i>
          <span>Invalid username or password.</span>
        </div>

        <h1 class="h4 mb-3 d-flex align-items-center gap-2"><i class="material-icons md-24">account_circle</i> <?php echo validHtmlStr(ZM_WEB_TITLE) . ' ' . translate('Login') ?></h1>
<?php
// Optional site notice. Escaped rather than interpreted: this page is served
// before anyone has authenticated, so it is not a place to emit raw markup.
// nl2br runs after escaping so that the only tags in the output are the ones
// we added, and a multi-line message still renders as multiple lines.
if (defined('ZM_WEB_LOGIN_MESSAGE') and trim(ZM_WEB_LOGIN_MESSAGE) !== '') {
?>
        <div id="loginMessage" class="alert alert-info py-2 small"><?php echo nl2br(validHtmlStr(trim(ZM_WEB_LOGIN_MESSAGE))) ?></div>
<?php
}
?>
        <div class="mb-3">
          <label for="inputUsername" class="visually-hidden"><?php echo translate('Username') ?></label>
          <input type="text" id="inputUsername" name="username" class="form-control" autocapitalize="none" placeholder="<?php echo translate('Username') ?>" required autofocus autocomplete="username"/>
        </div>

        <div class="mb-3">
          <label for="inputPassword" class="visually-hidden"><?php echo translate('Password') ?></label>
          <div class="input-group">
            <input type="password" id="inputPassword" name="password" class="form-control" placeholder="<?php echo translate('Password') ?>" required autocomplete="current-password"/>
            <span class="input-group-text material-icons md-18" role="button" data-on-click-this="toggle_password_visibility" data-password-input="inputPassword" title="<?php echo translate('Password') ?>">visibility</span>
          </div>
        </div>
<?php
if (defined('ZM_OPT_USE_REMEMBER_ME') && ZM_OPT_USE_REMEMBER_ME != 'None' && ZM_OPT_USE_REMEMBER_ME != '' && ZM_OPT_USE_REMEMBER_ME != '0') {
  $checked = (ZM_OPT_USE_REMEMBER_ME == 'Yes') ? ' checked="checked"' : '';
?>
        <div class="form-check mb-3">
          <input type="checkbox" class="form-check-input" id="inputRememberMe" name="remember_me" value="1"<?php echo $checked ?>/>
          <label class="form-check-label small" for="inputRememberMe"><?php echo translate('RememberMe') ?></label>
        </div>
<?php
}
if (
  defined('ZM_OPT_USE_GOOG_RECAPTCHA') 
  && defined('ZM_OPT_GOOG_RECAPTCHA_SITEKEY') 
  && defined('ZM_OPT_GOOG_RECAPTCHA_SECRETKEY')
  && ZM_OPT_USE_GOOG_RECAPTCHA && ZM_OPT_GOOG_RECAPTCHA_SITEKEY && ZM_OPT_GOOG_RECAPTCHA_SECRETKEY
) {
  echo '<div class="g-recaptcha mb-3" data-sitekey="'.validHtmlStr(ZM_OPT_GOOG_RECAPTCHA_SITEKEY).'"></div>'.PHP_EOL;
  echo '<script src="https://www.google.com/recaptcha/api.js" async defer></script>'.PHP_EOL;
}
?>
        <button class="btn btn-primary w-100" type="submit"><?php echo translate('Login') ?></button>
      </div>
    </form>
<?php
  } # end if default password change
} else {
?>
    <div id="authDisabled" class="alert alert-warning" role="alert" data-redirect-view="<?php echo validHtmlStr($homeView ?? 'console') ?>">
      User Authentication is not turned on. You cannot log in.
    </div>
<?php
} # end if ZM_OPT_AUTH
?>
  </div>
<?php ModernLayout::end(); ?>
