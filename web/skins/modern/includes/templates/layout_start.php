<!DOCTYPE html>
<html lang="<?php echo validHtmlStr(i18n()); ?>" data-bs-theme="<?php echo validHtmlStr($bsTheme); ?>">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?php echo validHtmlStr($fullTitle); ?></title>
  <link rel="icon" type="image/x-icon" href="<?php echo validHtmlStr($faviconHref); ?>">
  <link rel="shortcut icon" href="<?php echo validHtmlStr($faviconHref); ?>">
  <?php echo $headAssetsHtml; ?>
</head>
<body <?php echo $bodyAttrs; ?>>
<?php echo $sidebarHtml; ?>
<?php if ($isLoggedIn) { ?>
<header class="<?php echo $headerClass; ?>">
  <div class="zm-header-top">
  <div class="zm-header-left">
    <?php echo $toggleHtml; ?>
    <h1 class="zm-page-title" title="<?php echo validHtmlStr($title); ?>"><?php echo validHtmlStr($title); ?></h1>
    <span class="badge rounded-pill text-bg-secondary" id="apiStatus"><?php echo translate('TrainingLoading'); ?></span>
  </div>

  <div class="zm-stats-bar" id="zmStatsBar">
    <?php if (canView('System')) { ?>
    <div class="zm-stat-chip" id="chipCpu" title="<?php echo validHtmlStr(translate('CpuAndLoad')); ?>">
      <i class="material-icons">speed</i>
      <span class="zm-stat-text" id="statCpuText">CPU —</span>
      <span class="zm-stat-progress"><span class="zm-stat-fill" id="statCpuBar"></span></span>
    </div>

    <div class="zm-stat-chip" id="chipRam" title="<?php echo validHtmlStr(translate('RamAndSwap')); ?>">
      <i class="material-icons">memory</i>
      <span class="zm-stat-text" id="statRamText">RAM —</span>
      <span class="zm-stat-progress"><span class="zm-stat-fill" id="statRamBar"></span></span>
      <span class="zm-stat-text" id="statSwapText"></span>
    </div>

    <div class="dropdown">
      <button type="button" class="zm-stat-chip zm-stat-btn dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false" id="chipStorage">
        <i class="material-icons">storage</i>
        <span class="zm-stat-text" id="statStorageText"><?php echo translate('Storage'); ?> —</span>
        <span class="zm-stat-progress"><span class="zm-stat-fill" id="statStorageBar"></span></span>
      </button>
      <div class="dropdown-menu dropdown-menu-end zm-stat-popover" id="statStoragePopover">
        <div class="zm-popover-title"><?php echo translate('LoadAndStorage'); ?></div>
        <div id="statStorageList" class="zm-popover-list"><?php echo translate('LoadingData'); ?></div>
        <div class="zm-popover-footer" id="statDbInfo">DB: —</div>
      </div>
    </div>
    <?php } ?>

    <div class="dropdown">
      <button type="button" class="zm-stat-chip zm-stat-btn dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false" id="chipBandwidth">
        <i class="material-icons">network_check</i>
        <span class="zm-stat-text" id="statBwText"><?php echo validHtmlStr($currentBwLabel); ?></span>
      </button>
      <ul class="dropdown-menu dropdown-menu-end zm-bw-menu" id="statBwMenu">
        <?php echo $bwItemsHtml; ?>
      </ul>
    </div>

    <div class="zm-stat-chip zm-stat-ver" id="statVersionText">v<?php echo validHtmlStr(ZM_VERSION); ?></div>
  </div>
  </div>
  <div class="zm-header-actions"><button type="button" class="btn btn-outline-secondary btn-sm" id="btnBack" title="<?php echo validHtmlStr(translate('Back')); ?>" disabled><i class="material-icons">arrow_back</i></button><button type="button" class="btn btn-outline-secondary btn-sm" id="btnRefreshNow" title="<?php echo validHtmlStr(translate('Refresh')); ?>"><i class="material-icons">refresh</i></button><?php echo $pageHeaderActions; ?></div>
</header><div id="reload" hidden>
  <ul>
    <?php echo $reloadItemsHtml; ?>
  </ul>
</div>
<?php } ?>
<script nonce="<?php echo validHtmlStr($cspNonce); ?>">window.ZM_LAYOUT_CFG = <?php echo json_encode($layoutCfg, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); ?>;</script>
<main id="content" class="zm-main">
<?php if ($basename === 'console' && defined('ZM_WEB_CONSOLE_BANNER') && ZM_WEB_CONSOLE_BANNER !== '') { ?>
<div class="alert alert-info zm-console-banner mb-3" role="alert"><?php echo validHtmlStr(ZM_WEB_CONSOLE_BANNER); ?></div>
<?php } ?>

<?php if (!empty($errorMessage)) { ?>
<div id="error" class="alert alert-danger mb-3" role="alert"><?php echo validHtmlStr($errorMessage); ?></div>
<?php } ?>
<?php if (!empty($infoMessage)) { ?>
<div id="info" class="alert alert-info infoText mb-3" role="status"><?php echo validHtmlStr($infoMessage); ?></div>
<?php } ?>

