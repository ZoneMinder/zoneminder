<?php
// Tests buildMenuItem(), which renders every left-sidebar menu entry.
//
// It puts $id, $href and the link class into HTML attributes. Callers used to
// have to escape them first; the Montage Review link did not, and a request
// value ended the href. buildMenuItem() escapes them itself now, and keeps
// entities a caller already wrote, so a pre-escaped href (&amp;) is not
// escaped twice.
//
// Also tests active sidebar item highlighting across watch, cycle, and custom
// menu entries with query parameter matching.
//
// The real skin function library is loaded with the helpers it calls from
// web/includes stubbed, so no database or zm.conf is needed.
//
// Run as: php tests/php/test_build_menu_item.php   (from the repo root)

namespace ZM {
  class MenuItem {
    public static $items = array();
    private $menuKey;
    private $link;
    private $enabled;

    public function __construct($menuKey, $link, $enabled = true) {
      $this->menuKey = $menuKey;
      $this->link = $link;
      $this->enabled = $enabled;
    }

    public static function find($params = array(), $options = array()) {
      return self::$items;
    }

    public function MenuKey() {
      return $this->menuKey;
    }

    public function Enabled() {
      return $this->enabled;
    }

    public function Link() {
      return $this->link;
    }
  }
}

namespace {
  $failures = 0;
  $passes = 0;

  function cache_bust($file) { return $file; }
  function getSkinFile($file) {
    global $skin;
    return 'skins/'.$skin.'/'.$file;
  }

  function check($name, $got, $want) {
    global $failures, $passes;
    if ($got === $want) {
      $passes++;
      echo "  ok $name\n";
    } else {
      $failures++;
      echo "  FAIL $name\n";
      echo "    got:  " . var_export($got, true) . "\n";
      echo "    want: " . var_export($want, true) . "\n";
    }
  }

  function canView($area) { return true; }
  function translate($string) { return $string; }
  // Same as web/includes/functions.php.
  function validHtmlStr($input) {
    if (is_null($input)) return '';
    return htmlspecialchars($input, ENT_QUOTES);
  }

  // Provide an empty includes/MenuItem.php on include_path so getMenuItems()
  // uses our ZM\MenuItem stub without touching the database.
  $tmpIncDir = sys_get_temp_dir().'/zm_menu_item_test_'.getmypid().'_'.mt_rand();
  mkdir($tmpIncDir.'/includes', 0755, true);
  file_put_contents($tmpIncDir.'/includes/MenuItem.php', "<?php\n");
  set_include_path($tmpIncDir.PATH_SEPARATOR.get_include_path());
  register_shutdown_function(function() use ($tmpIncDir) {
    @unlink($tmpIncDir.'/includes/MenuItem.php');
    @rmdir($tmpIncDir.'/includes');
    @rmdir($tmpIncDir);
  });

  $skin = 'classic';
  $view = 'console';
  require_once(__DIR__.'/../../web/skins/classic/includes/functions.php');

  // The <li> and <a> a browser would build from the fragment.
  function parseItem($html) {
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8"><ul>'.$html.'</ul>');
    libxml_clear_errors();
    $li = $doc->getElementsByTagName('li')->item(0);
    $a = $doc->getElementsByTagName('a')->item(0);
    $tags = array();
    foreach ($doc->getElementsByTagName('*') as $el) $tags[$el->nodeName] = true;
    return array(
      'id' => $li ? $li->getAttribute('id') : null,
      'li_class' => $li ? $li->getAttribute('class') : null,
      'href' => $a ? $a->getAttribute('href') : null,
      'class' => $a ? $a->getAttribute('class') : null,
      'tags' => implode(',', array_keys($tags)),
    );
  }

  function isActiveItem($html) {
    $class = (string)parseItem($html)['li_class'];
    return in_array('active', preg_split('/\s+/', trim($class)), true);
  }

  function item($id, $href, $class = '') {
    return parseItem(buildMenuItem('x', $id, 'Label', $href, 'movie', $class, '', true));
  }
  // Sub-process runner for isolated getMenuItems() static cache per menu set.
  function runMenuCase($caseId) {
    global $view, $passes, $failures;

    if ($caseId === 1) {
      // Case 1: view=watch&mid=5, no custom items -> Cycle active
      $view = 'watch';
      $_REQUEST = array('view' => 'watch', 'mid' => '5');
      ZM\MenuItem::$items = array(new ZM\MenuItem('Watch', '?view=watch&cycle=true', true));
      check('watch mid=5 without custom items: Cycle active',
        isActiveItem(buildMenuItem('watch', 'getCycleHTML', 'Cycle', '?view=watch&amp;cycle=true', 'refresh')), true);
    } elseif ($caseId === 2) {
      // Cases 2, 3, 4, 9: custom items mid=1 and mid=2
      ZM\MenuItem::$items = array(
        new ZM\MenuItem('Watch', '?view=watch&cycle=true', true),
        new ZM\MenuItem('custom_1', '?view=watch&mid=1', true),
        new ZM\MenuItem('custom_2', '?view=watch&mid=2', true),
      );

      // Case 2: view=watch&cycle=true -> Cycle active, neither custom active
      $view = 'watch';
      $_REQUEST = array('view' => 'watch', 'cycle' => 'true');
      check('watch cycle=true with custom mid=1/2: Cycle active',
        isActiveItem(buildMenuItem('watch', 'getCycleHTML', 'Cycle', '?view=watch&amp;cycle=true', 'refresh')), true);
      check('watch cycle=true with custom mid=1/2: custom mid=1 inactive',
        isActiveItem(buildMenuItem('customMenu-1', 'menuItem-custom-1', 'Cam 1', '?view=watch&amp;mid=1', 'videocam')), false);
      check('watch cycle=true with custom mid=1/2: custom mid=2 inactive',
        isActiveItem(buildMenuItem('customMenu-2', 'menuItem-custom-2', 'Cam 2', '?view=watch&amp;mid=2', 'videocam')), false);

      // Case 3: view=watch&mid=5 -> Cycle active, neither custom active
      $_REQUEST = array('view' => 'watch', 'mid' => '5');
      check('watch mid=5 with custom mid=1/2: Cycle active',
        isActiveItem(buildMenuItem('watch', 'getCycleHTML', 'Cycle', '?view=watch&amp;cycle=true', 'refresh')), true);
      check('watch mid=5 with custom mid=1/2: custom mid=1 inactive',
        isActiveItem(buildMenuItem('customMenu-1', 'menuItem-custom-1', 'Cam 1', '?view=watch&amp;mid=1', 'videocam')), false);
      check('watch mid=5 with custom mid=1/2: custom mid=2 inactive',
        isActiveItem(buildMenuItem('customMenu-2', 'menuItem-custom-2', 'Cam 2', '?view=watch&amp;mid=2', 'videocam')), false);

      // Case 4: view=watch&mid=1 -> Cycle inactive, mid=1 only active
      $_REQUEST = array('view' => 'watch', 'mid' => '1');
      check('watch mid=1 with custom mid=1/2: Cycle inactive',
        isActiveItem(buildMenuItem('watch', 'getCycleHTML', 'Cycle', '?view=watch&amp;cycle=true', 'refresh')), false);
      check('watch mid=1 with custom mid=1/2: custom mid=1 active',
        isActiveItem(buildMenuItem('customMenu-1', 'menuItem-custom-1', 'Cam 1', '?view=watch&amp;mid=1', 'videocam')), true);
      check('watch mid=1 with custom mid=1/2: custom mid=2 inactive',
        isActiveItem(buildMenuItem('customMenu-2', 'menuItem-custom-2', 'Cam 2', '?view=watch&amp;mid=2', 'videocam')), false);

      // Case 9: view=watch&mid[]=1 (array) -> Cycle active, neither custom active
      $_REQUEST = array('view' => 'watch', 'mid' => array('1'));
      check('watch mid[]=1 array request: Cycle active',
        isActiveItem(buildMenuItem('watch', 'getCycleHTML', 'Cycle', '?view=watch&amp;cycle=true', 'refresh')), true);
      check('watch mid[]=1 array request: custom mid=1 inactive',
        isActiveItem(buildMenuItem('customMenu-1', 'menuItem-custom-1', 'Cam 1', '?view=watch&amp;mid=1', 'videocam')), false);
      check('watch mid[]=1 array request: custom mid=2 inactive',
        isActiveItem(buildMenuItem('customMenu-2', 'menuItem-custom-2', 'Cam 2', '?view=watch&amp;mid=2', 'videocam')), false);
    } elseif ($caseId === 3) {
      // Case 5: view=watch&mid=1 vs ?view=watchlist&mid=1 -> Cycle active, custom inactive
      $view = 'watch';
      $_REQUEST = array('view' => 'watch', 'mid' => '1');
      ZM\MenuItem::$items = array(
        new ZM\MenuItem('Watch', '?view=watch&cycle=true', true),
        new ZM\MenuItem('custom_wl', '?view=watchlist&mid=1', true),
      );
      check('watch mid=1 vs view=watchlist: Cycle active',
        isActiveItem(buildMenuItem('watch', 'getCycleHTML', 'Cycle', '?view=watch&amp;cycle=true', 'refresh')), true);
      check('watch mid=1 vs view=watchlist: custom watchlist inactive',
        isActiveItem(buildMenuItem('customMenu-wl', 'menuItem-custom-wl', 'Watchlist', '?view=watchlist&amp;mid=1', 'list')), false);
    } elseif ($caseId === 4) {
      $view = 'watch';
      $_REQUEST = array('view' => 'watch', 'mid' => '1');
      $extUrl = 'https://ex.com/?view=watch&mid=1';
      ZM\MenuItem::$items = array(
        new ZM\MenuItem('Watch', '?view=watch&cycle=true', true),
        new ZM\MenuItem('custom_ext', $extUrl, true),
      );
      check('watch mid=1 vs external URL: Cycle active',
        isActiveItem(buildMenuItem('watch', 'getCycleHTML', 'Cycle', '?view=watch&amp;cycle=true', 'refresh')), true);
      check('watch mid=1 vs external URL: custom external inactive',
        isActiveItem(buildMenuItem('customMenu-ext', 'menuItem-custom-ext', 'External', $extUrl, 'link')), false);
    } elseif ($caseId === 5) {
      // Case 7: view=watch&mid=1 vs /zm/index.php?view=watch&mid=1 -> Cycle inactive, custom active
      $view = 'watch';
      $_REQUEST = array('view' => 'watch', 'mid' => '1');
      ZM\MenuItem::$items = array(
        new ZM\MenuItem('Watch', '?view=watch&cycle=true', true),
        new ZM\MenuItem('custom_path', '/zm/index.php?view=watch&mid=1', true),
      );
      check('watch mid=1 vs /zm/index.php path: Cycle inactive',
        isActiveItem(buildMenuItem('watch', 'getCycleHTML', 'Cycle', '?view=watch&amp;cycle=true', 'refresh')), false);
      check('watch mid=1 vs /zm/index.php path: custom active',
        isActiveItem(buildMenuItem('customMenu-path', 'menuItem-custom-path', 'Cam 1', '/zm/index.php?view=watch&amp;mid=1', 'videocam')), true);
    } elseif ($caseId === 6) {
      // Case 8: view=events&filter[a]=b vs ?view=events&filter[a]=b -> custom active
      $view = 'events';
      $_REQUEST = array('view' => 'events', 'filter' => array('a' => 'b'));
      ZM\MenuItem::$items = array(
        new ZM\MenuItem('Events', '?view=events', true),
        new ZM\MenuItem('custom_ev', '?view=events&filter[a]=b', true),
      );
      check('events filter[a]=b: custom active',
        isActiveItem(buildMenuItem('customMenu-ev', 'menuItem-custom-ev', 'Filtered Events', '?view=events&amp;filter%5Ba%5D=b', 'event')), true);
    }

    echo "SUB_RESULT:$passes:$failures\n";
    exit($failures ? 1 : 0);
  }

  foreach ($argv as $arg) {
    if (strpos($arg, '--menu-case=') === 0) {
      runMenuCase((int)substr($arg, strlen('--menu-case=')));
    }
  }

  // A constant href, as most callers pass.
  $r = item('getEventsHTML', '?view=events');
  check('plain href unchanged', $r['href'], '?view=events');
  check('plain id unchanged', $r['id'], 'getEventsHTML');

  // Raw values with markup stay inside their attributes.
  $r = item('i"><b x="', 'x"><base href="http://example.invalid"><i x="', 'c" onclick="y');
  check('href kept whole', $r['href'], 'x"><base href="http://example.invalid"><i x="');
  check('id kept whole', $r['id'], 'i"><b x="');
  check('class kept whole', $r['class'], 'c" onclick="y');
  check('no injected elements', $r['tags'], 'html,body,ul,li,a,span,i');
  $r = item('a', "x' onmouseover='y");
  check('single quote stays in the href', $r['href'], "x' onmouseover='y");

  // Raw ampersands are encoded.
  $html = buildMenuItem('x', 'a', 'Label', '?view=a&b=1', 'movie', '', '', true);
  check('raw & is written &amp;', strpos($html, 'href="?view=a&amp;b=1"') !== false, true);

  // Callers that already escape are not escaped twice.
  $html = buildMenuItem('watch', 'getCycleHTML', 'Cycle', '?view=watch&amp;cycle=true', 'repeat', '', '', true);
  check('pre-escaped &amp; not doubled', strpos($html, 'href="?view=watch&amp;cycle=true"') !== false, true);
  check('pre-escaped href reads back', parseItem($html)['href'], '?view=watch&cycle=true');
  $custom = htmlspecialchars('https://example.invalid/a?b=1&c="d"');
  check('htmlspecialchars caller reads back', item('menuItem-custom-3', $custom)['href'], 'https://example.invalid/a?b=1&c="d"');
  $montage = validHtmlStr('?view=montagereview&fit=1&minTime='.urlencode('x"><i').'&maxTime=y&live=0');
  $r = item('getMontageReviewHTML', $montage);
  check('validHtmlStr caller reads back', $r['href'], '?view=montagereview&fit=1&minTime=x%22%3E%3Ci&maxTime=y&live=0');
  check('validHtmlStr caller: no injected elements', $r['tags'], 'html,body,ul,li,a,span,i');

  // The Montage Review sidebar entry end to end.
  $_REQUEST = array('filter' => array('Query' => array('terms' => array(
    'attr' => array('attr' => 'StartDateTime', 'op' => '>=', 'val' => 'x"><base href="http://example.invalid">'),
    0 => array('attr' => 'StartDateTime', 'op' => '<=', 'val' => '2026-10-02 00:00:00'),
  ))));
  $r = parseItem(getMontageReviewHTML('console', true));
  check('montage review sidebar: href', $r['href'],
    '?view=montagereview&fit=1&minTime='.urlencode('x"><base href="http://example.invalid">').'&maxTime='.urlencode('2026-10-02 00:00:00').'&live=0');
  check('montage review sidebar: no injected elements', $r['tags'], 'html,body,ul,li,a,span,i');

  // Active sidebar item highlighting across watch, cycle, and custom menu links.
  $phpBin = defined('PHP_BINARY') && PHP_BINARY ? PHP_BINARY : 'php';
  for ($caseId = 1; $caseId <= 6; $caseId++) {
    $cmd = escapeshellarg($phpBin).' '.escapeshellarg(__FILE__).' --menu-case='.$caseId;
    $out = array();
    $rc = 0;
    exec($cmd, $out, $rc);
    foreach ($out as $line) {
      if (strpos($line, 'SUB_RESULT:') === 0) {
        $parts = explode(':', $line);
        $passes += (int)$parts[1];
        $failures += (int)$parts[2];
      } else {
        echo $line."\n";
      }
    }
    if ($rc !== 0 && empty($out)) {
      $failures++;
      echo "  FAIL menu-case=$caseId exited with code $rc\n";
    }
  }

  echo "\n$passes passed, $failures failed\n";
  exit($failures ? 1 : 0);
}
