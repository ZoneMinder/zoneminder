<?php
final class ModernLayout {
  /** @var array */
  private static $config = [];

  /** @var bool */
  private static $janusUsed = false;

  public static function init(array $config) {
    self::$config = $config;
  }

  public static function setJanusUsed(bool $used = true) {
    self::$janusUsed = $used;
  }

  public static function start(string $pageTitle = '', string $pageHeaderActions = '') {
    $cfg = self::$config;
    $skin = $cfg['skin'] ?? 'modern';
    $navbarType = $cfg['navbarType'] ?? (defined('ZM_WEB_NAVBAR_TYPE') ? ZM_WEB_NAVBAR_TYPE : '');
    $cspNonce = self::cspNonce();
    $view = self::currentView();
    $bandwidthOptions = $cfg['bandwidthOptions'] ?? [];
    $user = self::currentUser();
    $bsTheme = $cfg['bsTheme'] ?? 'dark';
    $baseWebPath = $cfg['baseWebPath'] ?? '';
    $isStickyHeader = array_key_exists('isStickyHeader', $cfg) ? !empty($cfg['isStickyHeader']) : (defined('ZM_WEB_NAVBAR_STICKY') && ZM_WEB_NAVBAR_STICKY);

    $title = ($pageTitle !== '') ? $pageTitle : translate('Console');
    $basename = basename($view, '.php');

    $bodyClass = 'zm-modern-body ' . $basename . '-page';
    if ($isStickyHeader) {
      $bodyClass .= ' sticky';
    }

    $isLoggedIn = (!defined('ZM_OPT_USE_AUTH') || !ZM_OPT_USE_AUTH || !empty($user));
    $currentBw = $_COOKIE['zmBandwidth'] ?? 'high';
    $currentBwLabel = $bandwidthOptions[$currentBw] ?? ucfirst($currentBw);

    $faviconHref = (defined('ZM_WEB_FAVICON') && ZM_WEB_FAVICON !== '')
      ? ZM_WEB_FAVICON
      : ($baseWebPath . '/graphics/favicon.ico');

    ob_start();
    self::renderHeadAssets($basename);
    $headAssetsHtml = (string)ob_get_clean();

    $bodyAttrs = 'class="' . validHtmlStr($bodyClass) . '"';
    if ($navbarType !== '') {
      $bodyAttrs .= ' data-navbar-type="' . validHtmlStr($navbarType) . '"';
    }
    if ($navbarType === 'collapsed') {
      $bodyAttrs .= ' data-default-collapsed="1"';
    }

    // getSidebarTopHTML() is inherited from the classic skin and builds asset paths
    // using the active $skin name ("modern"). Buffer its output and rewrite
    // pro-sidebar-template URLs to point to skins/classic/ so bundled images
    // (such as sidebar-bg.jpg) resolve without requiring symlinks in skins/modern/.
    ob_start();
    getSidebarTopHTML();
    $sidebarHtml = str_replace("skins/$skin/assets/pro-sidebar-template/", 'skins/classic/assets/pro-sidebar-template/', ob_get_clean());
    if (!isset($_COOKIE['zmSidebarMainCollapse']) && $navbarType === 'collapsed') {
      $sidebarHtml = preg_replace('/(<aside\b[^>]*\bid="sidebarMain"[^>]*\bclass=")/', '$1collapsed ', $sidebarHtml, 1);
    }

    if ($isLoggedIn) {
      $headerClass = 'zm-header' . ($isStickyHeader ? ' zm-header-sticky' : '');
      $toggleHtml = '<a id="btn-toggle" href="#" class="zm-menu-toggle sidebar-toggler break-point-lg"><i class="material-icons">menu</i></a>';

      $bwItemsHtml = '';
      if (!empty($bandwidthOptions) && is_array($bandwidthOptions)) {
        foreach ($bandwidthOptions as $bwKey => $bwLabel) {
          $activeCls = ($bwKey === $currentBw) ? ' active' : '';
          $bwItemsHtml .= '<li><a class="dropdown-item bwselect' . $activeCls . '" href="#" data-pdsa-dropdown-val="' . validHtmlStr($bwKey) . '">' . validHtmlStr($bwLabel) . '</a></li>' . PHP_EOL;
        }
      }

      $serverStatsHtml = (!defined('ZM_WEB_SHOW_SERVER_STATS') || ZM_WEB_SHOW_SERVER_STATS)
        ? getSysLoadHTML() . getCpuUsageHTML() . getDbConHTML() . getRamHTML()
        : '';

      $reloadItemsHtml = getBandwidthHTML($bandwidthOptions, $user) . $serverStatsHtml . getZMVersionHTML();
    }
    $fullTitle = ZM_WEB_TITLE_PREFIX . ((defined('ZM_WEB_TITLE') && ZM_WEB_TITLE !== '') ? ' - ' . ZM_WEB_TITLE : '') . ' - ' . $title;

    $layoutCfg = [
      'apiBase' => defined('ZM_BASE_URL') ? rtrim(ZM_BASE_URL, '/') . '/api' : '/zm/api',
      'i18n' => [
        'storage' => translate('Storage'),
        'free' => mb_strtolower(translate('Free')),
        'noData' => translate('NoDataToDisplay'),
        'online' => translate('Online'),
        'error' => translate('Error'),
      ],
    ];

    echo self::renderTemplate('layout_start', [
      'bsTheme' => $bsTheme,
      'fullTitle' => $fullTitle,
      'faviconHref' => $faviconHref,
      'headAssetsHtml' => $headAssetsHtml,
      'bodyAttrs' => $bodyAttrs,
      'sidebarHtml' => $sidebarHtml,
      'isLoggedIn' => $isLoggedIn,
      'headerClass' => $headerClass ?? '',
      'toggleHtml' => $toggleHtml ?? '',
      'title' => $title,
      'currentBwLabel' => $currentBwLabel,
      'bwItemsHtml' => $bwItemsHtml ?? '',
      'pageHeaderActions' => $pageHeaderActions,
      'reloadItemsHtml' => $reloadItemsHtml ?? '',
      'cspNonce' => $cspNonce,
      'layoutCfg' => $layoutCfg,
      'basename' => $basename,
      'errorMessage' => $GLOBALS['error_message'] ?? '',
      'infoMessage' => $GLOBALS['info_message'] ?? '',
    ]);
  }

  public static function end(string $pageOffcanvas = '') {
    $view = self::currentView();
    $basename = basename($view, '.php');
    ob_start();
    self::renderFooterScripts($basename);
    $footerScriptsHtml = (string)ob_get_clean();

    echo self::renderTemplate('layout_end', [
      'pageOffcanvas' => $pageOffcanvas,
      'footerScriptsHtml' => $footerScriptsHtml,
    ]);
  }

  public static function initFilter(array $options = []): ZM\Filter {
    if (!function_exists('getFilterSelection')) {
      $monitorFiltersFile = getSkinFile('views/_monitor_filters.php');
      if ($monitorFiltersFile) {
        require_once($monitorFiltersFile);
      }
    }

    $filter = isset($_REQUEST['filter_id'])
      ? new ZM\Filter(validCardinal($_REQUEST['filter_id']))
      : new ZM\Filter();

    if (isset($_REQUEST['filter']) && is_array($_REQUEST['filter'])) {
      $filter->set($_REQUEST['filter']);
    }

    if (!$filter->Id()) {
      $useStored = !isset($_REQUEST['filter']);
      $sharedMonitorId = $useStored && function_exists('getFilterSelection') ? getFilterSelection('MonitorId') : '';
      if (is_array($sharedMonitorId)) {
        $sharedMonitorId = implode(',', $sharedMonitorId);
      }
      $sharedGroupId = $useStored && function_exists('getFilterSelection') ? getFilterSelection('GroupId') : '';
      if (is_array($sharedGroupId)) {
        $sharedGroupId = implode(',', $sharedGroupId);
      }

      if (!$filter->has_term('Monitor')) {
        $filter->addTerm(['cnj' => 'and', 'attr' => 'Monitor', 'op' => '=', 'val' => $sharedMonitorId, 'cookie' => 'zmFilter_MonitorId'], 0);
      }
      if (ZM\Group::find_one() && !$filter->has_term('Group')) {
        $filter->addTerm(['cnj1' => 'and', 'cnj' => 'and', 'attr' => 'Group', 'op' => '=', 'val' => $sharedGroupId, 'cookie' => 'zmFilter_GroupId'], 0);
      }

      if ($options['includeEventTerms'] ?? true) {
        $storedNotes = ($useStored && isset($_COOKIE['eventsNotes'])) ? $_COOKIE['eventsNotes'] : '';
        $storedTags = ($useStored && isset($_COOKIE['eventsTags'])) ? $_COOKIE['eventsTags'] : '';
        $storedArchived = ($useStored && isset($_COOKIE['zmFilterArchived'])) ? $_COOKIE['zmFilterArchived'] : '';
        $storedEndTime = ($useStored && isset($_COOKIE['zmFilter_EndDateTime'])) ? $_COOKIE['zmFilter_EndDateTime'] : '';

        $defaultStartOffset = $options['defaultStartOffset'] ?? null;
        $storedStartTime = '';
        if ($useStored) {
          if (!empty($_COOKIE['zmFilter_StartDateTime'])) {
            $storedStartTime = $_COOKIE['zmFilter_StartDateTime'];
          } elseif ($defaultStartOffset !== null) {
            $storedStartTime = date('Y-m-d H:i:s', time() + (int)$defaultStartOffset);
          }
        }

        if (!$filter->has_term('Notes')) {
          $filter->addTerm(['cnj' => 'and', 'attr' => 'Notes', 'op' => 'LIKE', 'val' => $storedNotes, 'cookie' => 'eventsNotes']);
        }
        if (!$filter->has_term('StartDateTime', '>=')) {
          $filter->addTerm(['attr' => 'StartDateTime', 'op' => '>=', 'val' => $storedStartTime, 'cnj' => 'and', 'cookie' => 'zmFilter_StartDateTime']);
        }
        if (!$filter->has_term('StartDateTime', '<=')) {
          $filter->addTerm(['attr' => 'StartDateTime', 'op' => '<=', 'val' => $storedEndTime, 'cnj1' => 'and', 'cnj' => 'and', 'cookie' => 'zmFilter_EndDateTime']);
        }
        if (!$filter->has_term('Tags')) {
          $filter->addTerm(['attr' => 'Tags', 'op' => '=', 'val' => $storedTags, 'cnj1' => 'and', 'cnj' => 'and', 'cookie' => 'eventsTags']);
        }
        if (!$filter->has_term('Archived')) {
          $filter->addTerm(['attr' => 'Archived', 'op' => '=', 'val' => $storedArchived, 'cnj1' => 'and', 'cnj' => 'and', 'cookie' => 'zmFilterArchived']);
        }
        $filter->sort_terms(['Group', 'Monitor', 'StartDateTime', 'EndDateTime', 'Notes', 'Tags', 'Archived']);
      }
    }

    return $filter;
  }

  public static function getGroupOptions(): array {
    if (method_exists('ZM\Group', 'get_dropdown_options')) {
      return ZM\Group::get_dropdown_options();
    }
    $options = [];
    foreach (ZM\Group::find([], ['order' => 'Name']) as $groupObj) {
      if (!$groupObj->canView()) continue;
      $options[$groupObj->Id()] = $groupObj->Name();
    }
    return $options;
  }

  public static function getMonitorOptions(bool $includeId = true): array {
    $options = [];
    foreach (ZM\Monitor::find(['Deleted' => false], ['order' => 'Sequence ASC, Name ASC']) as $monitorObj) {
      if (!visibleMonitor($monitorObj->Id())) continue;
      $label = $includeId
        ? ($monitorObj->Id() . ' ' . $monitorObj->Name())
        : $monitorObj->Name();
      if ($monitorObj->Capturing() === 'None') {
        $label .= ' (' . translate('Off') . ')';
      }
      $options[$monitorObj->Id()] = $label;
    }
    return $options;
  }

  public static function getStandardMonitorFilterFields(array $extraFields = [], bool $readStored = true): array {
    $readArr = static function (string $paramName, string $cookieKey) use ($readStored): array {
      if (!$readStored) return [];
      $raw = $_REQUEST[$paramName] ?? null;
      if ($raw === null && isset($_COOKIE[$cookieKey]) && $_COOKIE[$cookieKey] !== '') {
        $decoded = json_decode((string)$_COOKIE[$cookieKey], true);
        $raw = ($decoded !== null) ? $decoded : $_COOKIE[$cookieKey];
      }
      if (!is_array($raw)) {
        return ($raw !== null && $raw !== '') ? [(string)$raw] : [];
      }
      return array_map('strval', array_filter($raw, 'is_scalar'));
    };

    $readStr = static function (string $paramName, string $cookieKey) use ($readStored): string {
      if (!$readStored) return '';
      if (isset($_REQUEST[$paramName]) && is_string($_REQUEST[$paramName])) {
        return $_REQUEST[$paramName];
      }
      if (isset($_COOKIE[$cookieKey]) && is_string($_COOKIE[$cookieKey])) {
        $decoded = json_decode($_COOKIE[$cookieKey], true);
        return is_string($decoded) ? $decoded : $_COOKIE[$cookieKey];
      }
      return '';
    };

    $fields = [
      ['type' => 'multiselect', 'id' => 'fGroup', 'name' => 'GroupId[]', 'label' => translate('Group'), 'options' => self::getGroupOptions(), 'selected' => $readArr('GroupId', 'zmFilter_GroupId')],
      ['type' => 'multiselect', 'id' => 'fMonitor', 'name' => 'MonitorId[]', 'label' => translate('Monitor'), 'options' => self::getMonitorOptions(), 'selected' => $readArr('MonitorId', 'zmFilter_MonitorId')],
      ['type' => 'text', 'id' => 'fName', 'name' => 'MonitorName', 'label' => translate('Name'), 'placeholder' => translate('RegexPlaceholder'), 'value' => $readStr('MonitorName', 'zmFilter_MonitorName')],
      ['type' => 'text', 'id' => 'fSource', 'name' => 'Source', 'label' => translate('Source'), 'placeholder' => translate('RegexPlaceholder'), 'value' => $readStr('Source', 'zmFilter_Source')],
      ['type' => 'multiselect', 'id' => 'fCapturing', 'name' => 'Capturing[]', 'label' => translate('Capturing'), 'options' => [
        'None' => translate('None'),
        'Always' => translate('Always'),
        'OnDemand' => translate('On Demand'),
      ], 'selected' => $readArr('Capturing', 'zmFilter_Capturing')],
      ['type' => 'multiselect', 'id' => 'fAnalysing', 'name' => 'Analysing[]', 'label' => translate('Analysing'), 'options' => [
        'None' => translate('None'),
        'Always' => translate('Always'),
      ], 'selected' => $readArr('Analysing', 'zmFilter_Analysing')],
      ['type' => 'multiselect', 'id' => 'fRecording', 'name' => 'Recording[]', 'label' => translate('Recording'), 'options' => [
        'None' => translate('None'),
        'OnMotion' => translate('OnMotion'),
        'Always' => translate('Always'),
      ], 'selected' => $readArr('Recording', 'zmFilter_Recording')],
      ['type' => 'multiselect', 'id' => 'fStorage', 'name' => 'StorageId[]', 'label' => translate('Storage'), 'options' => self::getStorageOptions(), 'selected' => $readArr('StorageId', 'zmFilter_StorageId')],
      ['type' => 'multiselect', 'id' => 'fStatus', 'name' => 'Status[]', 'label' => translate('Status'), 'options' => [
        'Unknown' => translate('StatusUnknown'),
        'NotRunning' => translate('StatusNotRunning'),
        'Running' => translate('StatusRunning'),
        'Connected' => translate('StatusConnected'),
        'Deleted' => translate('StatusDeleted'),
      ], 'selected' => $readArr('Status', 'zmFilter_Status')],
    ];

    foreach ($extraFields as $extra) {
      $fields[] = $extra;
    }

    return $fields;
  }

  public static function monitorFilterOffcanvas(array $options = [], array $extraFields = [], bool $readStored = true): string {
    return self::filterOffcanvas(
      self::getStandardMonitorFilterFields($extraFields, $readStored),
      $options['title'] ?? '',
      $options
    );
  }

  public static function getStorageOptions(): array {
    $options = [];
    foreach (ZM\Storage::find([], ['order' => 'Name']) as $storageObj) {
      $options[$storageObj->Id()] = $storageObj->Name();
    }
    return $options;
  }

  public static function getTagOptions(): array {
    require_once('includes/Tag.php');
    $options = [
      '0' => translate('No Tag'),
      '-1' => translate('Any Tag'),
    ];
    foreach (ZM\Tag::find([], ['order' => 'Name']) as $tagObj) {
      $options[$tagObj->Id()] = $tagObj->Name();
    }
    return $options;
  }

  public static function renderFilterFields(array $fields): string {
    $msBehaviours = [
      'class' => 'form-select form-select-sm',
      'multiple' => 'multiple',
      'data-zm-multiselect' => '1',
      'data-placeholder' => translate('All'),
      'data-search-placeholder' => translate('Search'),
      'data-clear-title' => translate('Clear'),
      'data-empty-text' => translate('NothingFound'),
    ];

    $html = '';
    foreach ($fields as $field) {
      $type = $field['type'] ?? 'text';

      if ($type === 'row') {
        $colsHtml = '';
        foreach (($field['fields'] ?? []) as $subField) {
          $colsHtml .= '<div class="col">' . self::renderFilterFields([$subField]) . '</div>';
        }
        $html .= '<div class="row g-2">' . $colsHtml . '</div>' . PHP_EOL;
        continue;
      }

      $id = $field['id'] ?? '';
      $name = $field['name'] ?? $id;
      $label = $field['label'] ?? '';
      $forAttr = $id !== '' ? ' for="' . validHtmlStr($id) . '"' : '';
      $labelHtml = $label !== ''
        ? '<label class="form-label small mb-1"' . $forAttr . '>' . validHtmlStr($label) . '</label>'
        : '';

      if ($type === 'multiselect') {
        $attrs = array_merge($msBehaviours, $field['attrs'] ?? []);
        if ($id !== '') {
          $attrs['id'] = $id;
        }
        $controlHtml = htmlSelect($name, $field['options'] ?? [], $field['selected'] ?? [], $attrs);
      } elseif ($type === 'select') {
        $attrs = array_merge(['class' => 'form-select form-select-sm'], $field['attrs'] ?? []);
        if ($id !== '') {
          $attrs['id'] = $id;
        }
        $controlHtml = htmlSelect($name, $field['options'] ?? [], $field['selected'] ?? '', $attrs);
      } elseif ($type === 'datetime') {
        $attrs = array_merge(['class' => 'form-control'], $field['attrs'] ?? []);
        if ($id !== '') {
          $attrs['id'] = $id;
        }
        $clearBtn = $id !== ''
          ? '<button type="button" class="btn btn-outline-secondary" data-clear-input="' . validHtmlStr($id) . '" title="' . validHtmlStr(translate('Clear')) . '">&times;</button>'
          : '';
        $controlHtml = '<div class="input-group input-group-sm">'
          . html_input($name, 'datetime-local', $field['value'] ?? '', $attrs)
          . $clearBtn
          . '</div>';
      } else {
        $attrs = array_merge(['class' => 'form-control form-control-sm'], $field['attrs'] ?? []);
        if ($id !== '') {
          $attrs['id'] = $id;
        }
        if (!empty($field['placeholder'])) {
          $attrs['placeholder'] = $field['placeholder'];
        }
        $controlHtml = html_input($name, $type, $field['value'] ?? '', $attrs);
      }

      $afterHtml = $field['afterHtml'] ?? '';
      $html .= '<div>' . $labelHtml . $controlHtml . $afterHtml . '</div>' . PHP_EOL;
    }

    return $html;
  }

  public static function filterToggleButton(?string $label = null, string $targetId = 'filterCanvas', string $badgeId = 'filterCount'): string {
    $text = $label ?? translate('Filters');
    return '<button type="button" class="btn btn-outline-info btn-sm d-inline-flex align-items-center gap-1" data-bs-toggle="offcanvas" data-bs-target="#' . validHtmlStr($targetId) . '">'
      . '<i class="material-icons">tune</i><span>' . validHtmlStr($text) . '</span>'
      . '<span class="badge text-bg-info ms-1" id="' . validHtmlStr($badgeId) . '">0</span>'
      . '</button>';
  }

  // The link that opens a page in the classic skin, unless that skin is off.
  public static function classicButton(string $href): string {
    if (!in_array('classic', enabledSkins(), true)) return '';
    return '<a class="btn btn-outline-secondary btn-sm" href="' . validHtmlStr($href) . '">
    <i class="material-icons">history</i><span>Classic</span>
  </a>';
  }

    public static function searchInputWithRefresh(?string $placeholder = null, string $extraHtml = '', string $wrapperClass = ''): string {
    return self::renderTemplate('search_toolbar', [
      'placeholderText' => $placeholder ?? translate('Search'),
      'classes' => trim('d-flex align-items-center gap-2 ' . $wrapperClass),
      'extraHtml' => $extraHtml,
    ]);
  }

  public static function filterOffcanvas($content = '', string $title = '', array $options = []): string {
    $filterBarHtml = is_array($content) ? self::renderFilterFields($content) : (string)$content;
    if ($filterBarHtml === '') {
      return '';
    }

    $titleText = ($title !== '') ? $title : translate('MonitorFilters');
    $viewName = validHtmlStr(self::currentView());
    $wrapForm = $options['wrapForm'] ?? true;
    $bodyClass = (!$wrapForm || stripos($filterBarHtml, '<form') !== false)
      ? 'offcanvas-body zm-filter-form'
      : 'offcanvas-body';

    return self::renderTemplate('filter_offcanvas', [
      'titleText' => $titleText,
      'bodyClass' => $bodyClass,
      'wrapForm' => $wrapForm,
      'filterBarHtml' => $filterBarHtml,
      'viewName' => $viewName,
      'resetId' => $options['resetId'] ?? '',
      'applyId' => $options['applyId'] ?? '',
    ]);
  }

  private static function renderTemplate(string $templateName, array $vars = []): string {
    $templatePath = __DIR__ . '/../templates/' . $templateName . '.php';
    if (!is_file($templatePath)) {
      return '';
    }
    extract($vars, EXTR_SKIP);
    ob_start();
    require($templatePath);
    return (string)ob_get_clean();
  }
  private static function renderHeadAssets(string $basename) {
    $css = self::$config['css'] ?? 'base';
    $bsTheme = self::$config['bsTheme'] ?? 'dark';
    $cspNonce = self::cspNonce();

    // 1. Preload fonts (no cache_bust)
    $preloadFonts = [
      'fonts/material-icons.woff2',
      'fonts/fontawesome-webfont.woff2?v=4.7.0',
    ];
    echo output_link_if_exists($preloadFonts, false, ['global', 'preload', 'as="font" type="font/woff2" crossorigin']);

    // 2. Global stylesheets in web/js/ (require 'global' flag)
    $globalStylesheets = [
      'js/chosen/chosen.min.css',
      'js/jquery-ui-1.13.2/jquery-ui.structure.min.css',
      'js/jquery-ui-1.13.2/jquery-ui.theme.min.css',
      'js/noUiSlider-15.8.1/dist/nouislider.min.css',
      'js/dateTimePicker/jquery-ui-timepicker-addon.css',
    ];
    echo output_link_if_exists($globalStylesheets, true, ['global', 'stylesheet', 'type="text/css"']);

    // 3. Skin stylesheets in strict cascade order (base -> theme -> view overrides)
    echo output_link_if_exists(['css/base/material-icons.css'], false);

    echo output_link_if_exists(['css/font-awesome.min.css'], true, ['global', 'stylesheet', 'type="text/css"']);

    $skinBeforeBootstrap = [
      'assets/pro-sidebar-template/dist/main.css',
      'css/base/sidebar.css',
    ];
    echo output_link_if_exists($skinBeforeBootstrap, true);
    echo output_link_if_exists(['assets/bootstrap-5.3.9/bootstrap.min.css', 'assets/tabulator-6.7.1/tabulator_bootstrap5.min.css'], true, ['global', 'stylesheet', 'type="text/css"']);

    if (in_array($basename, ['montage', 'workspace'], true)) {
      echo output_link([
        '/assets/gridstack-12.3.3/dist/gridstack.css',
        '/assets/gridstack-12.3.3/dist/gridstack-extra.css',
      ]);
    }

    $skinStylesheets = [
      'css/dark/layout.css',
    ];
    if ($bsTheme !== 'dark') { $skinStylesheets[] = 'css/' . $bsTheme . '/layout.css'; }
    if ($basename === 'watch') {
      $skinStylesheets[] = 'css/base/views/control.css';
      if ($css !== 'base') { $skinStylesheets[] = 'css/' . $css . '/views/control.css'; }
    }
    $viewCss = ($basename === 'postlogin') ? 'login' : $basename;
    $skinStylesheets[] = 'css/dark/views/' . $viewCss . '.css';
    if ($bsTheme !== 'dark') { $skinStylesheets[] = 'css/' . $bsTheme . '/views/' . $viewCss . '.css'; }
    echo output_link_if_exists($skinStylesheets, true);

    // 4. Dynamic PHP stylesheets
    $cssPhpFiles = array_filter([
      getSkinFile('css/base/views/' . $basename . '.css.php'),
      getSkinFile('css/' . $css . '/views/' . $basename . '.css.php'),
    ]);
    if (!empty($cssPhpFiles)) {
      echo '<style>' . PHP_EOL;
      foreach ($cssPhpFiles as $file) {
        require_once($file);
      }
      echo '</style>' . PHP_EOL;
    }

    // 5. Head scripts (must load before body render)
    echo output_script_if_exists(['js/fontfaceobserver.standalone.js']);
?>
  <script nonce="<?php echo validHtmlStr($cspNonce); ?>">
    const fontMaterialIcons = new FontFaceObserver("Material Icons", {weight: 400});
    fontMaterialIcons.load(null, 30000).then(function() {
      //console.log("Material Icons is loaded");
      var _style_ = document.createElement('style');
      _style_.innerHTML = `.material-icons {display: inline-block !important;}`;
      document.querySelector('head').prepend(_style_);
    }, function() {
      console.log("Material Icons is NOT loaded after 30s");
    });
  </script>
<?php
    if (is_file('js/video-stream.js')) {
      echo '<script nonce="' . validHtmlStr($cspNonce) . '" type="module" src="js/video-stream.js"></script>' . PHP_EOL;
    }
  }

  private static function renderFooterScripts(string $basename) {
    $cspNonce = self::cspNonce();
    $view = self::currentView();
    $janusUsed = in_array($basename, ['watch', 'montage', 'workspace'], true) && (self::$janusUsed || !empty($GLOBALS['monitorJanusUsed']));

    if ($janusUsed) {
      echo '<script src="/javascript/janus/janus.js"></script>' . PHP_EOL;
    }

    // 1. Third-party & core libraries (must load before inline skin.js.php)
    $vendorScripts = [
      'js/jquery.min.js',
      'js/luxon-3.4.4.min.js',
      'js/moment.min.js',
      'js/jquery-ui-1.13.2/jquery-ui.min.js',
      'assets/bootstrap-5.3.9/bootstrap.bundle.min.js',
      'js/ajaxQueue.js',
      'js/hls-1.6.13/hls.min.js',
      in_array($basename, ['watch', 'event', 'montage', 'workspace'], true) ? 'assets/jquery.panzoom/dist/jquery.panzoom.js' : null,
      in_array($basename, ['watch', 'event', 'montage', 'workspace'], true) ? 'js/panzoom.js' : null,
      ($janusUsed || in_array($basename, ['montage', 'workspace'], true)) ? 'js/adapter.min.js' : null,
      in_array($basename, ['watch', 'montage', 'workspace'], true) ? 'js/MonitorStream.js' : null,
      in_array($basename, ['montage', 'workspace'], true) ? 'assets/gridstack-12.3.3/dist/gridstack-all.js' : null,
      ($basename === 'events') ? 'js/export.js' : null,
      'js/chosen/chosen.jquery.js',
      'js/noUiSlider-15.8.1/dist/nouislider.min.js',
      'js/dateTimePicker/jquery-ui-timepicker-addon.js',
      'assets/tabulator-6.7.1/tabulator.min.js',
      'js/auth-helpers.js',
      'js/table-helpers.js',
      'js/LevelGraph.js',
      'js/Server.js',
    ];
    echo output_script_if_exists(array_filter($vendorScripts), true);

    // 2. Inline globals & PHP-generated JS configs
    echo '<script nonce="' . validHtmlStr($cspNonce) . '">' . PHP_EOL
       . 'var $j = jQuery.noConflict();' . PHP_EOL
       . 'var DateTime = luxon.DateTime;' . PHP_EOL;
    if ($skinJsPhp = getSkinFile('js/skin.js.php')) {
      require_once($skinJsPhp);
    }
    if ($viewJsPhp = getSkinFile('views/js/' . $basename . '.js.php')) {
      require_once($viewJsPhp);
    }
    echo '</script>' . PHP_EOL;

    // 3. Application, view & UI plugin scripts
    $appScripts = [
      'js/logger.js',
      'js/logpanel.js',
      in_array($basename, ['workspace', 'montage'], true) ? 'js/workspace-timeline.js' : null,
      'views/js/' . $basename . '.js',
      'js/skin.js',
      'js/layout_modern.js',
      'js/multiselect_modern.js',
      'assets/pro-sidebar-template/dist/main.js',
      'assets/mb.extruder/inc/mbExtruder.js',
      'assets/swiped-events/dist/swiped-events.min.js',
    ];
    echo output_script_if_exists(array_filter($appScripts), true);

    // 4. ES module scripts (require type="module" and CSP nonce)
    if (in_array($basename, ['watch', 'montage', 'workspace', 'event', 'monitor'], true) && ($audioMotionFile = getSkinFile('js/audioMotionAnalyzer.js'))) {
      echo '<script nonce="' . validHtmlStr($cspNonce) . '" type="module" src="' . cache_bust($audioMotionFile) . '"></script>' . PHP_EOL;
    }
  }

  private static function cspNonce(): string {
    if (!empty(self::$config['cspNonce'])) {
      return (string)self::$config['cspNonce'];
    }
    return isset($GLOBALS['cspNonce']) ? (string)$GLOBALS['cspNonce'] : '';
  }

  private static ?string $resolvedView = null;

  private static function currentView(): string {
    if (self::$resolvedView !== null) {
      return self::$resolvedView;
    }
    if (isset($GLOBALS['view']) && $GLOBALS['view'] !== '') {
      self::$resolvedView = (string)$GLOBALS['view'];
    } elseif (!empty(self::$config['view'])) {
      self::$resolvedView = (string)self::$config['view'];
    } else {
      self::$resolvedView = function_exists('getHomeView') ? (string)getHomeView() : 'console';
    }
    return self::$resolvedView;
  }

  private static function currentUser() {
    if (array_key_exists('user', $GLOBALS)) {
      return $GLOBALS['user'];
    }
    return self::$config['user'] ?? null;
  }
}
?>
