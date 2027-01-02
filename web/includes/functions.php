<?php
//
// ZoneMinder web function library, $Date$, $Revision$
// Copyright (C) 2001-2008 Philip Coombes
//
// This program is free software; you can redistribute it and/or
// modify it under the terms of the GNU General Public License
// as published by the Free Software Foundation; either version 2
// of the License, or (at your option) any later version.
//
// This program is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with this program; if not, write to the Free Software
// Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA.
//
//
require_once('Filter.php');
require_once('FilterTerm.php');
require_once('Network.php');

function noCacheHeaders() {
  header('Expires: Mon, 26 Jul 1997 05:00:00 GMT');    // Date in the past
  header('Last-Modified: '.gmdate( 'D, d M Y H:i:s' ).' GMT'); // always modified
  header('Cache-Control: no-store, no-cache, must-revalidate');  // HTTP/1.1
  header('Cache-Control: post-check=0, pre-check=0', false);
  header('Pragma: no-cache');         // HTTP/1.0
}

function CSPHeaders($view, $nonce) {
  global $Servers;

  $additionalScriptSrc = implode(' ', array_map(function($S){return $S->Hostname();}, $Servers));
  switch ($view) {
    case 'login':
      if (defined('ZM_OPT_USE_GOOG_RECAPTCHA')
          && defined('ZM_OPT_GOOG_RECAPTCHA_SITEKEY')
          && defined('ZM_OPT_GOOG_RECAPTCHA_SECRETKEY')
          && ZM_OPT_USE_GOOG_RECAPTCHA && ZM_OPT_GOOG_RECAPTCHA_SITEKEY && ZM_OPT_GOOG_RECAPTCHA_SECRETKEY) {
        $additionalScriptSrc .= ' https://www.google.com';
      }
      // fall through
    default:
      // Enforce script-src on pages where inline scripts and event handlers have been fixed.
      // base-uri: an injected <base> would otherwise re-point the nonced relative script srcs at another host.
      header("Content-Security-Policy: object-src 'self'; base-uri 'self'; worker-src 'self' blob:; script-src 'self' 'nonce-$nonce' $additionalScriptSrc".
        (ZM_CSP_REPORT_URI ? '; report-uri '.ZM_CSP_REPORT_URI : '' )
      );
      break;
  }
}

function CORSHeaders() {
  # An empty Origin cannot match a server and needs no headers, so treat it the
  # same as no Origin at all rather than warning about a value we cannot print.
  if (isset($_SERVER['HTTP_ORIGIN']) and $_SERVER['HTTP_ORIGIN'] !== '') {
    $origin = corsAllowedOrigin();
    if ($origin !== '') {
      ZM\Debug('CORS Setting Access-Control-Allow-Origin from '.$origin);
      header('Access-Control-Allow-Origin: ' . $origin);
      header('Access-Control-Allow-Credentials: true');
      header('Access-Control-Allow-Headers: x-requested-with,x-request');
      return;
    }
    global $Servers;
    # Browsers send Origin on same-origin POST/fetch as well.  Such a request
    # needs no CORS headers, so not finding it in the servers list is normal
    # and not worth warning about -- it only means the Servers table does not
    # happen to list the hostname this install is being reached on.
    if (isset($_SERVER['HTTP_HOST'])
      and preg_replace('/^https?:\/\//i', '', $_SERVER['HTTP_ORIGIN']) === $_SERVER['HTTP_HOST']) {
      ZM\Debug('CORS: same-origin request from '.$_SERVER['HTTP_ORIGIN'].', no headers needed');
    } else if (sizeof($Servers)) {
      ZM\Warning($_SERVER['HTTP_ORIGIN'] . ' is not found in servers list.');
    } else {
      ZM\Debug('CORS: '.$_SERVER['HTTP_ORIGIN'].' is not this host, no headers sent');
    }
  } else {
    ZM\Debug('CORS: NO origin');
  }
}

function getMimeType($file) {
  if (function_exists('mime_content_type')) {
    return mime_content_type($file);
  } else if (function_exists('finfo_file')) {
    $finfo = finfo_open(FILEINFO_MIME);
    $mimeType = finfo_file($finfo, $file);
    finfo_close($finfo);
    return $mimeType;
  }
  return trim(exec('file -bi '.escapeshellarg($file).' 2>/dev/null'));
}

function outputVideoStream($id, $src, $width, $height, $format, $title='') {
  echo getVideoStreamHTML($id, $src, $width, $height, $format, $title);
}

// The media type of a video container or file extension. The short name is not the type:
// "video/mkv", "video/wmv" and "video/3gp" are not media types.
function videoMimeType($format) {
  $types = array(
    '3gp'  => 'video/3gpp',
    'asf'  => 'video/x-ms-asf',
    'avi'  => 'video/x-msvideo',
    'mkv'  => 'video/x-matroska',
    'mov'  => 'video/quicktime',
    'mpeg' => 'video/mpeg',
    'mpg'  => 'video/mpeg',
    'swf'  => 'application/x-shockwave-flash',
    'wmv'  => 'video/x-ms-wmv',
  );
  $format = strtolower((string)$format);
  return $types[$format] ?? 'video/'.$format;
}

function getVideoStreamHTML($id, $src, $width, $height, $format, $title='') {
  $html = '';
  $width = validInt($width);
  $height = validInt($height);
  $title = validHtmlStr($title);

  if ( file_exists($src) ) {
    $mimeType = getMimeType($src);
  } else {
    $mimeType = videoMimeType($format);
  }
  if ( !$mimeType || ($mimeType == 'application/octet-stream') )
    $mimeType = 'video/'.$format;

  switch ($mimeType) {
    case 'video/mp4' :
      global $rates, $cspNonce;
      $playbackRates = implode(',',
        array_map(function(int|string $r){return $r/100;},
          array_filter(
            array_keys($rates),
            function(int|string $r): bool{return $r >= 0 ? true : false;}
          )));
      
      return '<video id="videoobj" class="video-js"
            controls autoplay preload="auto">
          <source src="'. $src.'" type="video/mp4">
          Your browser does not support the video tag.
        </video>
        <script nonce="'.$cspNonce.'">
          document.addEventListener("DOMContentLoaded", function() {
            if (typeof videojs === "undefined") {
              console.error("videojs is not loaded");
              return;
            }
            videojs("videoobj", {
              controls: true,
              autoplay: true,
              preload: "auto",
              fluid: true,
              responsive: true,
              playbackRates: [' . $playbackRates . ']
            });
          });
        </script>';
    default:
    return '<embed'. ( isset($mimeType)?(' type="'.$mimeType.'"'):'' ). '
      src="'.$src.'"
      name="'.$title.'"
      width="'.$width.'"
      height="'.$height.'"
      autostart="1"
      autoplay="1"
      showcontrols="0"
      controller="0">
      </embed>';
  }
}

function outputImageStream( $id, $src, $width, $height, $title='' ) {
  echo getImageStreamHTML( $id, $src, $width, $height, $title );
}

// width and height MUST be valid and include the px
function getImageStreamHTML( $id, $src, $width, $height, $title='' ) {
  if (canStreamIframe()) {
      return '<iframe id="'.$id.'" src="'.$src.'" alt="'. validHtmlStr($title) .'" '.($width? ' width="'. validInt($width).'"' : '').($height?' height="'.validInt($height).'"' : '' ).'/>';
  } else {
    return getImageStill($id, $src, $width, $height, $title);
  }
}

function outputControlStream($src, $width, $height, $monitor, $scale, $target) {
?>
  <form name="ctrlForm" method="post" action="?" target="<?php echo $target ?>">
    <input type="hidden" name="view" value="blank"/>
    <input type="hidden" name="mid" value="<?php echo $monitor['Id'] ?>"/>
    <input type="hidden" name="action" value="control"/>
    <?php
    if ($monitor['CanMoveMap']) {
    ?>
      <input type="hidden" name="control" value="moveMap"/>
    <?php
    } else if ($monitor['CanMoveRel']) {
    ?>
      <input type="hidden" name="control" value="movePseudoMap"/>
    <?php
    } else if ($monitor['CanMoveCon']) {
    ?>
      <input type="hidden" name="control" value="moveConMap"/>
    <?php
    }
    ?>
    <input type="hidden" name="scale" value="<?php echo $scale ?>"/>
    <input type="image" src="<?php echo $src ?>" width="<?php echo $width ?>" height="<?php echo $height ?>">
  </form>
<?php
}

function outputImageStill($id, $src, $width, $height, $title='') {
  echo getImageStill($id, $src, $width, $height, $title='');
}
function getImageStill($id, $src, $width, $height, $title='') {
      return '<img id="'.$id.'" src="'.$src.'" alt="'. validHtmlStr($title) .'" style="'.
      (($width and ($width !='auto')) ?'width:'.$width.';' : '').
      (($height and ($height != 'auto'))?' height:'.$height.';':'').
      '" />';
}

function getWebSiteUrl($id, $src, $width, $height, $title='') {
  # Prevent unsightly warnings when php cannot verify the ssl certificate
  stream_context_set_default( [
    'ssl' => [
      'verify_peer' => false,
      'verify_peer_name' => false,
    ],
  ]);
  # The End User can turn off the following warning under Options -> Web
  if ( ZM_WEB_XFRAME_WARN ) {
    # @: on failure PHP's warning carries the URL, credentials included.
    $header = @get_headers($src, 1);
    # If the target website has set X-Frame-Options, check it for "sameorigin" and warn the end user
    if ( is_array($header) and array_key_exists('X-Frame-Options', $header) ) {
      $header = $header['X-Frame-Options'];
      if ( stripos($header, 'sameorigin') === 0 )
        ZM\Warning('Web site '.ZM\urlForLog($src).' has X-Frame-Options set to sameorigin. An X-Frame-Options browser plugin is required to display this site.');
    }
  }
  return '<object id="'.validHtmlStr($id).'" data="'.validHtmlStr($src).'" alt="'.validHtmlStr($title).'" width="'.validHtmlStr($width).'" height="'.validHtmlStr($height).'"></object>';
}

function outputControlStill($src, $width, $height, $monitor, $scale, $target) {
  ?>
  <form name="ctrlForm" method="post" action="?" target="<?php echo $target ?>">
    <input type="hidden" name="view" value="blank"/>
    <input type="hidden" name="mid" value="<?php echo $monitor['Id'] ?>"/>
    <input type="hidden" name="action" value="control"/>
    <?php
    if ( $monitor['CanMoveMap'] ) {
    ?>
    <input type="hidden" name="control" value="moveMap"/>
    <?php
    } else if ( $monitor['CanMoveRel'] ) {
    ?>
    <input type="hidden" name="control" value="movePseudoMap"/>
    <?php
    } else if ( $monitor['CanMoveCon'] ) {
    ?>
    <input type="hidden" name="control" value="moveConMap"/>
    <?php
    }
    ?>
    <input type="hidden" name="scale" value="<?php echo $scale ?>"/>
    <input type="image" src="<?php echo $src ?>" width="<?php echo $width ?>" height="<?php echo $height ?>"/>
  </form>
  <?php
}

// Incoming args are shell-escaped. This function must escape any further arguments it cannot guarantee.
function getZmuCommand($args) {
  $zmuCommand = escapeshellarg(ZMU_PATH).zmuCredentials();

  $zmuCommand .= $args;

  return $zmuCommand;
}

function getEventDefaultVideoPath($event) {
  $Event = new ZM\Event($event);
  return $Event->getStreamSrc(array('mode'=>'mpeg', 'format'=>'h264'));
}

function deletePath( $path ) {
  ZM\Debug('Deleting '.$path);
  if (is_link($path)) {
    if (!unlink($path)) ZM\Debug("Failed to unlink $path");
  } else if (is_dir($path)) {
    if (false === ($output = system('rm -rf '.escapeshellarg($path)))) {
      ZM\Warning('Failed doing rm -rf '.escapeshellarg($path));
    }
  } else if (file_exists($path)) {
    if (!unlink($path)) ZM\Debug("Failed to delete $path");
  } else {
    ZM\Warning("Path $path does not exist in deletePath()");
  }
}

function deleteEvent($event) {
  if (empty($event)) {
    ZM\Error('Empty event passed to deleteEvent.');
    return false;
  }

  if (!($event instanceof ZM\Event)) {
    # $event could be an eid, so load the event
    $event = new ZM\Event($event);
  }
  if (!$event->Id()) return false;

  if ($event->Archived()) {
    ZM\Info('Cannot delete Archived event.');
    return false;
  } # end if Archived

  # Needs Events edit and access to the event's monitor, not just the global permission.
  if ($event->canEdit()) {
    return (bool)$event->delete();
  }
  ZM\Warning('No permission to delete event '.$event->Id());
  return false;
}

/**
 * $label must be already escaped. It can't be done here since it sometimes contains HTML tags.
 */
function makeLink($url, $label, $condition=1, $options='') {
  $string = '';
  if ($condition) {
    $string .= '<a href="'.$url.'"'.($options?(' '.$options):'').'>';
  }
  $string .= $label;
  if ($condition) {
    $string .= '</a>';
  }
  return $string;
}

//Make it slightly easier to create a link to help text modal
function makeHelpLink($ohndx) {
  return '&nbsp;(<a id="'.$ohndx.'" class="optionhelp">?</a>)';
}

function makeButton($url, $buttonValue, $condition=1, $options='') {
  $string = '<button type="button" data-on-click-this="'.$buttonValue.'"';
  $string .= ' data-url="' .$url. '"';
  if (!$condition) {
    $string .= ' disabled="disabled"';
  }
  $string .= ($options ? (' ' . $options) : '') . '/>'.translate($buttonValue).'</button>'.PHP_EOL;
  return $string;
}

function htmlSelect($name, $contents, $values, $behaviours=false) {
  $behaviourText = '';
  if ( !empty($behaviours) ) {
    if ( is_array($behaviours) ) {
      $behaviourText = htmlAttributes($behaviours);
    } else {
      $behaviourText = ' onchange="'.$behaviours.'"';
    }
  }

  return '<select name="'.$name.'" '.$behaviourText.'>'.PHP_EOL.htmlOptions($contents, $values).'</select>';
}

function htmlOptions($options, $values) {
  $options_html = '';
  $has_selected = false;
  foreach ( $options as $value=>$option ) {
    $disabled = 0;
    $text = $class = $extraAttrs = '';
    if ( is_array($option) ) {

      if ( isset($option['Name']) )
        $text = $option['Name'];
      else if ( isset($option['text']) )
        $text = $option['text'];

      if ( isset($option['disabled']) ) {
        $disabled = $option['disabled'];
      }
      if ( isset($option['class']) ) {
        $class = $option['class'];
      }
      $extraAttrs = htmlAttributes($option, ['Name', 'text', 'disabled', 'class']);
    } else if ( is_object($option) ) {
      $text = $option->Name();
    } else {
      $text = $option;
    }
    $selected = false;
    if ($values !== null) {
      $selected = is_array($values) ? in_array($value, $values) : (!strcmp($value, $values));
      if ( !$has_selected ) 
        $has_selected = $selected;
    }

    $options_html .= '<option value="'.htmlspecialchars($value, ENT_COMPAT | ENT_HTML401, ini_get('default_charset'), false).'"'.
      ($selected?' selected="selected"':'').
      ($disabled?' disabled="disabled"':'').
      ($class?' class="'.htmlspecialchars($class, ENT_COMPAT | ENT_HTML401, ini_get('default_charset'), false).'"':'').
      $extraAttrs.
      '>'.htmlspecialchars($text, ENT_COMPAT | ENT_HTML401, ini_get('default_charset'), false).'</option>'.PHP_EOL;
  } # end foreach options
  if ( $values and ((!is_array($values)) or count($values) ) and ! $has_selected ) {
    $backTrace = debug_backtrace();
    ZM\Warning('Specified value '.print_r($values, true).' not in contents: '.print_r($options, true). ' from ' . print_r($backTrace, true));
  }
  return $options_html;
} # end function htmlOptions

// Build an HTML attribute string from an associative array, supporting boolean attributes and key exclusions
function htmlAttributes($attributes, $exclude=[]) {
  $html = '';
  if ( !is_array($attributes) ) {
    return $html;
  }
  foreach ( $attributes as $key=>$val ) {
    if ( in_array($key, $exclude, true) || $val === null || $val === false ) {
      continue;
    }
    $safeKey = htmlspecialchars($key, ENT_COMPAT | ENT_HTML401, ini_get('default_charset'), false);
    if ( $val === true ) {
      $html .= ' '.$safeKey;
    } else {
      $html .= ' '.$safeKey.'="'.htmlspecialchars((string)$val, ENT_COMPAT | ENT_HTML401, ini_get('default_charset'), false).'"';
    }
  }
  return $html;
} # end function htmlAttributes

function truncText($text, $length, $deslash=1) {
  return preg_replace('/^(.{'.$length.',}?)\b.*$/', '\\1&hellip;', ($deslash?stripslashes($text):$text));
}

function buildSelect($name, $contents, $behaviours=false) {
  $value = '';
  if ( preg_match('/^\s*(\w+)\s*(\[.*\])?\s*$/', $name, $matches) && (count($matches) > 2) ) {
    $arr = $matches[1];
    if ( isset($GLOBALS[$arr]) )
      $value = $GLOBALS[$arr];
    elseif ( isset($_REQUEST[$arr]) )
      $value = $_REQUEST[$arr];
    if ( !preg_match_all('/\[\s*[\'"]?(\w+)["\']?\s*\]/', $matches[2], $matches) ) {
      ZM\Fatal("Can't parse selector '$name'");
    }
    for ( $i = 0; $i < count($matches[1]); $i++ ) {
      $idx = $matches[1][$i];
      $value = $value[$idx] ?? false;
    }
  } else {
    if ( isset($GLOBALS[$name]) )
      $value = $GLOBALS[$name];
    elseif ( isset($_REQUEST[$name]) )
      $value = $_REQUEST[$name];
  }
  ob_start();
  $behaviourText = '';
  if ( !empty($behaviours) ) {
    if ( is_array($behaviours) ) {
      foreach ( $behaviours as $event=>$action ) {
        $behaviourText .= ' '.$event.'="'.$action.'"';
      }
    } else {
      $behaviourText = ' data-on-change-this="'.$behaviours.'"';
    }
  }
  ?>
  <select name="<?php echo $name ?>" id="<?php echo $name ?>"<?php echo $behaviourText ?>>
  <?php
  foreach ( $contents as $contentValue => $contentText ) {
  ?>
    <option value="<?php echo $contentValue ?>"<?php if ( $value == $contentValue ) { ?> selected="selected"<?php } ?>><?php echo validHtmlStr($contentText) ?></option>
  <?php
  }
  ?>
  </select>
  <?php
  $html = ob_get_contents();
  ob_end_clean();

  return $html;
}

function getFormChanges($values, $newValues, $types=false, $columns=false) {
  $changes = array();
  if ( !$types )
    $types = array();

  foreach ( $newValues as $key=>$value ) {
    if ( $columns && !isset($columns[$key]) )
      continue;

    # Validate column name to prevent SQL injection via array keys
    if ( !preg_match('/^[a-zA-Z0-9_]+$/', $key) ) {
      ZM\Warning("Invalid column name rejected in getFormChanges: $key");
      continue;
    }

    if ( !isset($types[$key]) )
      $types[$key] = false;

    switch ( $types[$key] ) {
      case 'set' :
          if ( is_array($newValues[$key]) ) {
            if ( (!isset($values[$key])) or ( join(',',$newValues[$key]) != $values[$key] ) ) {
              $changes[$key] = "`$key` = ".dbEscape(join(',',$newValues[$key]));
            }
          } else if ( (!isset($values[$key])) or $values[$key] ) {
            $changes[$key] = "`$key` = ''";
          }
          break;
      case 'image' :
          if ( is_array( $newValues[$key] ) ) {
            $imageData = getimagesize( $newValues[$key]['tmp_name'] );
            if ( !is_array($imageData) ) {
              ZM\Warning("getimagesize failed for uploaded field '$key'; skipping width/height update.");
            } else {
              $changes[$key.'Width'] = $key.'Width = '.intval($imageData[0]);
              $changes[$key.'Height'] = $key.'Height = '.intval($imageData[1]);
            }
            $changes[$key.'Type'] = $key.'Type = '.dbEscape($newValues[$key]['type']);
            $changes[$key.'Size'] = $key.'Size = '.intval($newValues[$key]['size']);
            ob_start();
            readfile( $newValues[$key]['tmp_name'] );
            $changes[$key] = $key." = ".dbEscape( ob_get_contents() );
            ob_end_clean();
          } else {
            $changes[$key] = "$key = ".dbEscape($value);
          }
          break;
      case 'document' :
          if ( is_array( $newValues[$key] ) ) {
            $changes[$key.'Type'] = $key.'Type = '.dbEscape($newValues[$key]['type']);
            $changes[$key.'Size'] = $key.'Size = '.intval($newValues[$key]['size']);
            ob_start();
            readfile( $newValues[$key]['tmp_name'] );
            $changes[$key] = $key.' = '.dbEscape( ob_get_contents() );
            ob_end_clean();
          } else {
            $changes[$key] = $key . ' = '.dbEscape($value);
          }
          break;
      case 'file' :
          $changes[$key.'Type'] = $key.'Type = '.dbEscape($newValues[$key]['type']);
          $changes[$key.'Size'] = $key.'Size = '.dbEscape($newValues[$key]['size']);
          ob_start();
          readfile( $newValues[$key]['tmp_name'] );
          $changes[$key] = $key.' = \''.dbEscape( ob_get_contents() ).'\'';
          ob_end_clean();
          break;
      case 'raw' :
          if ( !array_key_exists($key, $values) or scalar_values_differ($values[$key], $value) ) {
            $changes[$key] = $key . ' = '.dbEscape($value);
          }
          break;
      case 'toggle' :
        if ( (!isset($values[$key])) or $values[$key] != $value ) {
          if ( empty($value) ) {
            $changes[$key] = $key.' = 0';
          } else {
            $changes[$key] = $key.' = 1';
            //$changes[$key] = $key . ' = '.dbEscape(trim($value));
          }
        }
        break;
      case 'integer' :
        if ( (!isset($values[$key])) or $values[$key] != $value ) {
          $changes[$key] = $key . ' = '.intval($value);
        }
        break;
      default :
          if ( !array_key_exists($key, $values) || scalar_values_differ($values[$key], $value) ) {
            if ( ! isset($value) || $value == '' ) {
              $changes[$key] = "`$key` = NULL";
            } else {
              $changes[$key] = "`$key` = ".dbEscape(trim($value));
            }
          }
          break;
    } // end switch
  } // end foreach newvalues

  foreach ( $values as $key=>$value ) {
    if ( !empty($columns[$key]) ) {
      if ( !empty($types[$key]) ) {
        if ( $types[$key] == 'toggle' ) {
          if ( !isset($newValues[$key]) && !empty($value) ) {
            $changes[$key] = "`$key` = 0";
          }
        } else if ( $types[$key] == 'set' ) {
          $changes[$key] = "`$key` = ''";
        }
      }
    }
  }
  return $changes;
}

function getBrowser(&$browser, &$version) {
  if ( isset($_SESSION['browser']) ) {
    $browser = $_SESSION['browser'];
    $version = $_SESSION['version'];
  } else {
    if (
      ( preg_match('/MSIE (.*?);/', $_SERVER['HTTP_USER_AGENT'], $logVersion))
      ||
      ( preg_match('/.*Trident.*rv:(.*?)(;|\))/', $_SERVER['HTTP_USER_AGENT'], $logVersion))
    ) {
      $version = $logVersion[1];
      $browser = 'ie';
    } else if ( preg_match('/Chrome\/([0-9]+)/', $_SERVER['HTTP_USER_AGENT'], $logVersion) ) {
      // We only care about the major so don't count .
      $version = $logVersion[1];
      // Check for old version of Chrome with bug 5876
      if ( $version < 7 ) {
        $browser = 'oldchrome';
      } else {
        $browser = 'chrome';
      }
    } else if ( preg_match('/Safari\/([0-9.]+)/', $_SERVER['HTTP_USER_AGENT'], $logVersion) ) {
      $version = $logVersion[1];
      $browser = 'safari';
    } else if ( preg_match('/Opera[ \/]([0-9].[0-9]{1,2})/', $_SERVER['HTTP_USER_AGENT'], $logVersion) ) {
      $version = $logVersion[1];
      $browser = 'opera';
    } else if ( preg_match('/Konqueror\/([0-9.]+)/', $_SERVER['HTTP_USER_AGENT'], $logVersion) ) {
      $version = $logVersion[1];
      $browser = 'konqueror';
    } else if ( preg_match('/Mozilla\/([0-9].[0-9]{1,2})/', $_SERVER['HTTP_USER_AGENT'], $logVersion) ) {
      $version = $logVersion[1];
      $browser = 'mozilla';
    } else {
      $version = 0;
      $browser = 'unknown';
    }
    $_SESSION['browser'] = $browser;
    $_SESSION['version'] = $version;
  }
}

function isMozilla() {
  getBrowser($browser, $version);

  return $browser == 'mozilla';
}

function isKonqueror() {
  getBrowser($browser, $version);

  return $browser == 'konqueror';
}

function isInternetExplorer() {
  getBrowser($browser, $version);

  return $browser == 'ie';
}

function isOldChrome() {
  getBrowser($browser, $version);

  return $browser == 'oldchrome';
}

function isChrome() {
  getBrowser($browser, $version);

  return $browser == 'chrome';
}

function isOpera() {
  getBrowser($browser, $version);

  return $browser == 'opera';
}

function isSafari() {
  getBrowser($browser, $version);

  return $browser == 'safari';
}

function isWindows() {
  return preg_match('/Win/', $_SERVER['HTTP_USER_AGENT']);
}

function canStreamIframe() {
  return isKonqueror();
}

function canStreamNative() {
  // Old versions of Chrome can display the stream, but then it blocks everything else (Chrome bug 5876)
  return ( ZM_WEB_CAN_STREAM == 'yes' || ( ZM_WEB_CAN_STREAM == 'auto' && (!isInternetExplorer() && !isOldChrome()) ) );
}

function canStream() {
  return canStreamNative();
}

function packageControl($command) {
  $string = ZM_PATH_BIN.'/zmpkg.pl '.escapeshellarg($command);
  $string .= ' 2>/dev/null >&- <&- >/dev/null';
  exec($string);
  $GLOBALS['daemon_running'] = null;
}

function daemonControl($command, $daemon=false, $args=false) {
  $string = escapeshellarg(ZM_PATH_BIN.'/zmdc.pl').' '.escapeshellarg($command);
  if ( $daemon ) {
    $string .= ' ' . escapeshellarg($daemon);
    if ( $args ) {
      $string .= ' ' . $args; // callers pass already escaped arguments
    }
  }
  #$string .= ' 2>/dev/null >&- <&- >/dev/null';
  ZM\Debug('daemonControl '.$string);
  exec($string);
}

function zmcControl($monitor, $mode=false) {
  $Monitor = new ZM\Monitor($monitor);
  return $Monitor->zmcControl($mode);
}

function initDaemonStatus() {
  global $daemon_status;

  if ( !isset($daemon_status) ) {
    if ( daemonCheck() ) {
      $string = ZM_PATH_BIN.'/zmdc.pl status';
      $daemon_status = shell_exec($string);
    } else {
      $daemon_status = '';
    }
  }
}

function daemonStatus($daemon, $args=false) {
  global $daemon_status;

  initDaemonStatus();

  $string = $daemon;
  if ( $args ) {
    $string .= ' '.(is_array($args) ? join(' ', $args) : $args);
  }
  return ( str_contains($daemon_status, "'$string' running") );
}

function zmcStatus($monitor) {
  // Matched against zmdc.pl's status text, which prints the arguments unquoted.
  if ( $monitor['Type'] == 'Local' ) {
    $zmcArgs = '-d '.$monitor['Device'];
  } else {
    $zmcArgs = '-m '.$monitor['Id'];
  }
  return daemonStatus('zmc', $zmcArgs);
}

function daemonCheck($daemon=false, $args=false) {
  global $daemon_running;
  // Each check starts zmdc.pl, so whether ZoneMinder is running is only asked once a request
  if (!$daemon and isset($daemon_running)) return $daemon_running;

  $string = escapeshellarg(ZM_PATH_BIN.'/zmdc.pl').' check';
  if ( $daemon ) {
    $string .= ' ' . escapeshellarg($daemon);
    if ( $args )
      $string .= ' '. $args; // callers pass already escaped arguments
  }
  $result = preg_match('/running/', exec($string));
  if (!$daemon) $daemon_running = $result;
  return $result;
}

function zmcCheck($monitor) {
  if ( $monitor['Type'] == 'Local' ) {
    $zmcArgs = '-d '.escapeshellarg($monitor['Device']);
  } else {
    $zmcArgs = '-m '.escapeshellarg($monitor['Id']);
  }
  return daemonCheck('zmc', $zmcArgs);
}

function getImageSrc($event, $frame, $scale=SCALE_BASE, $captureOnly=false, $overwrite=false) {
  $Event = new ZM\Event($event);
  return $Event->getImageSrc($frame, $scale, $captureOnly, $overwrite);
}

function viewImagePath($path, $querySep='&amp;') {
  return '?view=image'.$querySep.'path='.$path;
}

function createListThumbnail($event, $overwrite=false) {
  # Load the frame with the highest score to use as a thumbnail
  if ( !($frame = dbFetchOne('SELECT * FROM Frames WHERE EventId=? AND Score=? ORDER BY FrameId LIMIT 1', NULL, array($event['Id'], $event['MaxScore']) )) )
    return false;

  $frameId = $frame['FrameId'];

  if ( ZM_WEB_LIST_THUMB_WIDTH ) {
    $thumbWidth = ZM_WEB_LIST_THUMB_WIDTH;
    $scale = (SCALE_BASE*ZM_WEB_LIST_THUMB_WIDTH)/$event['Width'];
    $thumbHeight = reScale($event['Height'], $scale);
  } elseif ( ZM_WEB_LIST_THUMB_HEIGHT ) {
    $thumbHeight = ZM_WEB_LIST_THUMB_HEIGHT;
    $scale = (SCALE_BASE*ZM_WEB_LIST_THUMB_HEIGHT)/$event['Height'];
    $thumbWidth = reScale($event['Width'], $scale);
  } else {
    ZM\Fatal('No thumbnail width or height specified, please check in Options->Web');
  }

  $imageData = getImageSrc($event, $frame, $scale, false, $overwrite);
  if ( !$imageData ) {
    return false;
  }

  $thumbData = $frame;
  $thumbData['Path'] = $imageData['thumbPath'];
  $thumbData['Width'] = (int)$thumbWidth;
  $thumbData['Height'] = (int)$thumbHeight;

  return $thumbData;
}

# This takes more than one scale amount, so it runs through each and alters dimension.
# I can't imagine why you would want to do that.
function reScale($dimension, $dummy) {
  $new_dimension = $dimension;
  for ( $i = 1; $i < func_num_args(); $i++ ) {
    $scale = func_get_arg($i);
    if ( !empty($scale) && ($scale != '0') && ($scale != 'auto') && ($scale != 'fixed') && ($scale != SCALE_BASE) )
      $new_dimension = (int)(($new_dimension*$scale)/SCALE_BASE);
  }
  return $new_dimension;
}

function deScale($dimension, $dummy) {
  $new_dimension = $dimension;
  for ( $i = 1; $i < func_num_args(); $i++ ) {
    $scale = func_get_arg($i);
    if ( !empty($scale) && $scale != SCALE_BASE )
      $new_dimension = (int)(($new_dimension*SCALE_BASE)/$scale);
  }
  return $new_dimension;
}

function monitorLimitSql() {
  global $user;
  if ( count($user->unviewableMonitorIds()) ) {
    // IN () is a syntax error, so a user who can view no monitor matches nothing
    $viewableMonitorIds = $user->viewableMonitorIds();
    $midSql = ' AND MonitorId IN ('.(count($viewableMonitorIds) ? join(',', $viewableMonitorIds) : '0').')';
  } else {
    $midSql = '';
  }
  return $midSql;
}

function parseSort($saveToSession=false, $querySep='&amp;') {
  global $sortQuery, $sortColumn, $sortOrder, $limitQuery; // Outputs
  if ( isset($_REQUEST['filter']['Query']['sort_field']) ) { //Handle both new and legacy filter passing
    $_REQUEST['sort_field'] = $_REQUEST['filter']['Query']['sort_field'];
  }
  if ( isset($_REQUEST['filter']['Query']['sort_asc']) ) {
    $_REQUEST['sort_asc'] = $_REQUEST['filter']['Query']['sort_asc'];
  }
  if ( isset($_REQUEST['filter']['Query']['limit']) ) {
    $_REQUEST['limit'] = $_REQUEST['filter']['Query']['limit'];
  }
  if ( empty($_REQUEST['sort_field']) ) {
    $_REQUEST['sort_field'] = ZM_WEB_EVENT_SORT_FIELD;
    $_REQUEST['sort_asc'] = (ZM_WEB_EVENT_SORT_ORDER == 'asc');
  }
  switch( $_REQUEST['sort_field'] ) {
    case 'Id' :
      $sortColumn = 'E.Id';
      break;
    case 'MonitorName' :
      $sortColumn = 'M.Name';
      break;
    case 'Name' :
      $sortColumn = 'E.Name';
      break;
    case 'Cause' :
      $sortColumn = 'E.Cause';
      break;
    case 'DateTime' :
      $sortColumn = 'E.StartDateTime';
      $_REQUEST['sort_field'] = 'StartDateTime';
      break;
    case 'DiskSpace' :
      $sortColumn = 'E.DiskSpace';
      break;
    case 'StartTime' :
      # legacy
      $_REQUEST['sort_field'] = 'StartDateTime';
      $sortColumn = 'E.StartDateTime';
      break;
    case 'StartDateTime' :
      $sortColumn = 'E.StartDateTime';
      break;
    case 'EndTime' :
      #legacy
      $_REQUEST['sort_field'] = 'EndDateTime';
      $sortColumn = 'E.EndDateTime';
      break;
    case 'EndDateTime' :
      $sortColumn = 'E.EndDateTime';
      break;
    case 'Length' :
      $sortColumn = 'E.Length';
      break;
    case 'Frames' :
      $sortColumn = 'E.Frames';
      break;
    case 'AlarmFrames' :
      $sortColumn = 'E.AlarmFrames';
      break;
    case 'TotScore' :
      $sortColumn = 'E.TotScore';
      break;
    case 'AvgScore' :
      $sortColumn = 'E.AvgScore';
      break;
    case 'MaxScore' :
      $sortColumn = 'E.MaxScore';
      break;
    case 'FramesFrameId' :
      $sortColumn = 'F.FrameId';
      break;
    case 'FramesType' :
      $sortColumn = 'F.Type';
      break;
    case 'FramesTimeStamp' :
      $sortColumn = 'F.TimeStamp';
      break;
    case 'FramesDelta' :
      $sortColumn = 'F.Delta';
      break;
    case 'FramesScore' :
      $sortColumn = 'F.Score';
      break;
    case 'Notes' :
      $sortColumn = 'E.Notes';
      break;
    default:
      ZM\Warning("Unsupported sort field ".$_REQUEST['sort_field']);
      $sortColumn = 'E.StartDateTime';
      break;
  }
  if ( !isset($_REQUEST['sort_asc']) )
    $_REQUEST['sort_asc'] = 0;
  $sortOrder = $_REQUEST['sort_asc'] ? 'asc' : 'desc';
  $sortQuery = $querySep.'sort_field='.validHtmlStr($_REQUEST['sort_field']).$querySep.'sort_asc='.validHtmlStr($_REQUEST['sort_asc']);
  if ( !isset($_REQUEST['limit']) )
    $_REQUEST['limit'] = '';
  if ( $saveToSession ) {
    $_SESSION['sort_field'] = validHtmlStr($_REQUEST['sort_field']);
    $_SESSION['sort_asc'] = validHtmlStr($_REQUEST['sort_asc']);
  }
  if ($_REQUEST['limit'] != '') {
    $limitQuery = '&limit='.validInt($_REQUEST['limit']);
  }
}

# Historically this function has just modified the passed in filter array.
# This would normally be $_REQUEST['filter'];  We don't like modifying 
# request parameters. For now we will keep this behaviour, but note that we 
# now return the resulting array and other code should by modified to use that.
#
# Please note that I will be removing the savetosession code as well.
function parseFilter(&$filter, $saveToSession=false, $querySep='&amp;') {

  $Filter = ZM\Filter::parse($filter, $querySep);

  if (isset($filter['Id']))
    $filter['Id'] = validCardinal($filter['Id']);
  $filter['sql'] = $Filter->sql();
  $filter['querystring'] = $Filter->querystring('filter', $querySep);
  $filter['hidden_fields'] = $Filter->hidden_fields();
  $filter['pre_sql_conditions'] = $Filter->pre_sql_conditions();
  $filter['post_sql_conditions'] = $Filter->post_sql_conditions();

  if ( $filter['sql'] )
    $filter['sql'] = ' AND ( '.$filter['sql'].' )';

  #if ( 0 ) {
    #// ICON I feel like these should be here, but not yet
  #if ( isset($filter['Query']['sort_field']) ) {
    #$filter['sql'] .= ' ORDER BY ' . $filter['Query']['sort_field'] . (
      #( $filter['Query']['sort_asc'] ? ' ASC' : ' DESC' ) );
  #}
  #}
  return $filter;
} // end function parseFilter(&$filter, $saveToSession=false, $querySep='&amp;')

// Please note that the filter is passed in by copy, so you need to use the return value from this function.
//
function addFilterTerm($filter, $position, $term=false) {
  if ( $position < 0 )
    $position = 0;

  if ( !isset($filter['Query']['terms']) )
    $filter['Query']['terms'] = array();
  else if ( $position > count($filter['Query']['terms']) )
    $position = count($filter['Query']['terms']);

  if ( $term && $position == 0 )
    unset($term['cnj']);
  array_splice($filter['Query']['terms'], $position, 0, array($term ?: array()));

  return $filter;
}

function delFilterTerm($filter, $position) {
  if ( $position < 0 )
    $position = 0;
  else if ( $position >= count($filter['Query']['terms']) )
    $position = count($filter['Query']['terms']);
  array_splice($filter['Query']['terms'], $position, 1);

  return $filter;
}

function getPagination($pages, $page, $maxShortcuts, $query, $querySep='&amp;') {
  global $view;

  $pageText = '';
  if ( $pages > 1 ) {
    if ( $page ) {
      if ( $page < 0 )
        $page = 1;
      if ( $page > $pages )
        $page = $pages;

      if ( $page > 1 ) {
        if ( false && $page > 2 ) {
          $pageText .= '<a href="?view='.$view.$querySep.'page=1'.$query.'">&lt;&lt;</a>';
        }
        $pageText .= '<a href="?view='.$view.$querySep.'page='.($page-1).$query.'">&lt;</a>';

        $newPages = array();
        $pagesUsed = array();
        $lo_exp = max(2,log($page-1)/log($maxShortcuts));
        for ( $i = 0; $i < $maxShortcuts; $i++ ) {
          $newPage = round($page-pow($lo_exp,$i));
          if ( isset($pagesUsed[$newPage]) )
            continue;
          if ( $newPage <= 1 )
            break;
          $pagesUsed[$newPage] = true;
          array_unshift($newPages, $newPage);
        }
        if ( !isset($pagesUsed[1]) )
          array_unshift( $newPages, 1 );

        foreach ( $newPages as $newPage ) {
          $pageText .= '<a href="?view='.$view.$querySep.'page='.$newPage.$query.'">'.$newPage.'</a>&nbsp;';
        }
      } # end if page > 1

      $pageText .= '-&nbsp;'.$page.'&nbsp;-';
      if ( $page < $pages ) {
        $newPages = array();
        $pagesUsed = array();
        $hi_exp = max(2,log($pages-$page)/log($maxShortcuts));
        for ( $i = 0; $i < $maxShortcuts; $i++ ) {
          $newPage = round($page+pow($hi_exp,$i));
          if ( isset($pagesUsed[$newPage]) )
            continue;
          if ( $newPage > $pages )
            break;
          $pagesUsed[$newPage] = true;
          array_push($newPages, $newPage);
        }
        if ( !isset($pagesUsed[$pages]) )
          array_push($newPages, $pages);

        foreach ( $newPages as $newPage ) {
          $pageText .= '&nbsp;<a href="?view='.$view.$querySep.'page='.$newPage.$query.'">'.$newPage.'</a>';
        }
        $pageText .= '<a href="?view='.$view.$querySep.'page='.($page+1).$query.'">&gt;</a>';
        if ( false && $page < ($pages-1) ) {
          $pageText .= '<a href="?view='.$view.$querySep.'page='.$pages.$query.'">&gt;&gt;</a>';
        }
      } # end if $page < $pages
    }
  }
  return $pageText;
}

// parseSort() rewrites these legacy names in $_REQUEST, so compare against the new ones.
function currentSortField($field) {
  $legacy = array('StartTime'=>'StartDateTime', 'DateTime'=>'StartDateTime', 'EndTime'=>'EndDateTime');
  return $legacy[$field] ?? $field;
}

function sortHeader($field, $querySep='&amp;', $extra='') {
  global $view;
  $field = currentSortField($field);
  return implode($querySep, array(
    '?view='.$view,
    'page=1'.((isset($_REQUEST['filter']) and isset($_REQUEST['filter']['query'])) ? validHtmlStr($_REQUEST['filter']['query']) : ''),
    'sort_field='.$field,
    'sort_asc='.( ( isset($_REQUEST['sort_field']) and ( $_REQUEST['sort_field'] == $field ) ) ? !validInt($_REQUEST['sort_asc']) : 0),
    'limit='.(isset($_REQUEST['limit']) ? validInt($_REQUEST['limit']) : ''),
    (isset($_REQUEST['eid']) ? 'eid='.validCardinal($_REQUEST['eid']) : '' ),
    $extra,
  ));
}

function sortTag($field) {
  $field = currentSortField($field);
  if ( isset($_REQUEST['sort_field']) ) {
    if ( $_REQUEST['sort_field'] == $field )
      if ( $_REQUEST['sort_asc'] )
        return '(^)';
      else
        return '(v)';
  }
  return false;
}

function getLoad() {
  $load = sys_getloadavg();
  return $load[0];
}

function getDiskPercent($path = ZM_DIR_EVENTS) {
  $total = disk_total_space($path);
  if ( $total === false ) {
    ZM\Error('disk_total_space returned false. Verify the web account user has access to ' . $path);
    return 0;
  } elseif ( $total == 0 ) {
    ZM\Error('disk_total_space indicates the following path has a filesystem size of zero bytes ' . $path);
    return 100;
  }
  $free = disk_free_space($path);
  if ( $free === false ) {
    ZM\Error('disk_free_space returned false. Verify the web account user has access to ' . $path);
  }
  $space = round((($total - $free) / $total) * 100);
  return $space;
}

function getDiskBlocks($path = ZM_DIR_EVENTS) {
  $df = shell_exec('df '.escapeshellarg($path));
  $space = -1;
  if ( preg_match('/\s(\d+)\s+\d+\s+\d+%/ms', $df, $matches) )
    $space = $matches[1];
  return $space;
}

function systemStats() {
  $load = getLoad();
  $diskPercent = getDiskPercent();
  $pathMapPercent = getDiskPercent(ZM_PATH_MAP);
  $cpus = getcpus();

  $normalized_load = $load / $cpus;

  # Colorize the system load stat
  if ( $normalized_load <= 0.75 ) {
    $htmlLoad = $load;
  } else if ( $normalized_load <= 0.9 ) {
    $htmlLoad = '<span class="warning">'.$load.'</span>';
  } else if ( $normalized_load <= 1.1 ) {
    $htmlLoad = '<span class="error">'.$load.'</span>';
  } else {
    $htmlLoad = '<span class="critical">'.$load.'</span>';
  }

  # Colorize the disk space stat
  if ( $diskPercent < 98 ) {
    $htmlDiskPercent = $diskPercent.'%';
  } else if ( $diskPercent <= 99 ) {
    $htmlDiskPercent = '<span class="warning">'.$diskPercent.'%</span>';
  } else {
    $htmlDiskPercent = '<span class="error">'.$diskPercent.'%</span>';
  }

  # Colorize the PATH_MAP (usually /dev/shm) stat
  if ( $pathMapPercent < 90 ) {
    if ( disk_free_space(ZM_PATH_MAP) > 209715200 ) { # have to always have at least 200MiB free
      $htmlPathMapPercent = $pathMapPercent.'%';
    } else {
      $htmlPathMapPercent = '<span class="warning">'.$pathMapPercent.'%</span>';
    }
  } else if ( $pathMapPercent < 100 ) {
    $htmlPathMapPercent = '<span class="warning">'.$pathMapPercent.'%</span>';
  } else {
    $htmlPathMapPercent = '<span class="critical">'.$pathMapPercent.'%</span>';
  }

  $htmlString = translate('Load').': '.$htmlLoad.' - '.translate('Disk').': '.$htmlDiskPercent.' - '.ZM_PATH_MAP.': '.$htmlPathMapPercent;

  return $htmlString;
}

function getcpus() {
  if ( is_readable('/proc/cpuinfo') ) { # Works on Linux
    preg_match_all('/^processor/m', file_get_contents('/proc/cpuinfo'), $matches);
    $num_cpus = count($matches[0]);
  } else { # Works on BSD
    $matches = explode(':', shell_exec('sysctl hw.ncpu'));
    $num_cpus = trim($matches[1]);
  }

  return $num_cpus;
}

// Function to fix a problem whereby the built in PHP session handling
// features want to put the sid as a hidden field after the form or
// fieldset tag, neither of which will work with strict XHTML Basic.
function sidField() {
  if ( SID ) {
    [$sessname, $sessid] = explode('=', SID);
?>
    <input type="hidden" name="<?php echo $sessname ?>" value="<?php echo $sessid ?>"/>
<?php
  }
}

function verNum($version) {
  $vNum = '';
  $maxFields = 3;
  $vFields = explode('.', $version);
  array_splice($vFields, $maxFields);
  while ( count($vFields) < $maxFields ) {
    $vFields[] = 0;
  }
  foreach ( $vFields as $vField ) {
    $vField = sprintf('%04d', $vField);
    $vNum .= $vField;
  }
  return $vNum;
}

function fixSequences() {
  $sequence = 1;
  $sql = 'SELECT * FROM Monitors ORDER BY Sequence ASC, Id ASC';
  foreach (dbFetchAll($sql) as $monitor) {
    if ($monitor['Sequence'] != $sequence) {
      dbQuery('UPDATE Monitors SET Sequence=? WHERE Id=?', array($sequence, $monitor['Id']));
    }
    $sequence++;
  }
}

function firstSet() {
  foreach (func_get_args() as $arg) {
    if (!empty($arg))
      return $arg;
  }
}

function linesIntersect($line1, $line2) {
  global $debug;

  // Same orientation test as the zone editor's segmentsIntersect(), so the
  // browser and the server agree about a shape. Slope and intercept maths
  // broke on vertical edges and at endpoints.
  $orientation = function($p, $q, $r) {
    return ($q['x'] - $p['x']) * ($r['y'] - $p['y']) - ($q['y'] - $p['y']) * ($r['x'] - $p['x']);
  };
  $within = function($p, $q, $r): bool {
    return min($p['x'], $q['x']) <= $r['x'] && $r['x'] <= max($p['x'], $q['x']) &&
      min($p['y'], $q['y']) <= $r['y'] && $r['y'] <= max($p['y'], $q['y']);
  };

  $a = $line1[0];
  $b = $line1[1];
  $c = $line2[0];
  $d = $line2[1];

  $d1 = $orientation($c, $d, $a);
  $d2 = $orientation($c, $d, $b);
  $d3 = $orientation($a, $b, $c);
  $d4 = $orientation($a, $b, $d);

  if ( (($d1 > 0 && $d2 < 0) || ($d1 < 0 && $d2 > 0)) &&
       (($d3 > 0 && $d4 < 0) || ($d3 < 0 && $d4 > 0)) ) {
    if ( $debug ) echo "Intersecting<br>";
    return true;
  }
  if ( ($d1 == 0 && $within($c, $d, $a)) || ($d2 == 0 && $within($c, $d, $b)) ||
       ($d3 == 0 && $within($a, $b, $c)) || ($d4 == 0 && $within($a, $b, $d)) ) {
    if ( $debug ) echo "Intersecting, touching<br>";
    return true;
  }
  if ( $debug ) echo 'Not intersecting<br>';
  return false;
}

function isSelfIntersecting($points) {
  global $debug;

  $n_coords = count($points);
  $edges = array();
  for ( $j = 0, $i = $n_coords-1; $j < $n_coords; $i = $j++ ) {
    $edges[] = array( $points[$i], $points[$j] );
  }

  for ( $i = 0; $i <= ($n_coords-2); $i++ ) {
    for ( $j = $i+2; $j < $n_coords+min(0,$i-1); $j++ ) {
      if ( $debug ) echo "Checking $i and $j<br>";
      if ( linesIntersect($edges[$i], $edges[$j]) ) {
        if ( $debug ) echo "Lines $i and $j intersect<br>";
        return true;
      }
    }
  }
  return false;
}

function getPolyCentre($points, $area=0) {
  $cx = 0.0;
  $cy = 0.0;
  if ( !$area )
    $area = getPolyArea($points);
  for ( $i = 0, $j = count($points)-1; $i < count($points); $j = $i++ ) {
    $ct = ($points[$i]['x'] * $points[$j]['y']) - ($points[$j]['x'] * $points[$i]['y']);
    $cx += ($points[$i]['x'] + $points[$j]['x']) * $ct;
    $cy += ($points[$i]['y'] + $points[$j]['y']) * $ct;
  }
  $cx = intval(round(abs($cx/(6.0*$area))));
  $cy = intval(round(abs($cy/(6.0*$area))));
  return array('x'=>$cx, 'y'=>$cy);
}

function _CompareXY($a, $b) {
  if ( $a['min_y'] == $b['min_y'] )
    return intval($a['min_x'] - $b['min_x']);
  else
    return intval($a['min_y'] - $b['min_y']);
}

function _CompareX($a, $b) {
  return intval($a['min_x'] - $b['min_x']);
}

function getPolyArea($points) {
  // Shoelace formula - works correctly with both integer and float coordinates
  $n = count($points);
  $area = 0.0;
  for ($i = 0; $i < $n - 1; $i++) {
    $area += ((float)$points[$i]['x'] * (float)$points[$i+1]['y']
            - (float)$points[$i+1]['x'] * (float)$points[$i]['y']);
  }
  $area += ((float)$points[$n-1]['x'] * (float)$points[0]['y']
          - (float)$points[0]['x'] * (float)$points[$n-1]['y']);
  return round(abs($area) / 2.0);
}

function getPolyAreaOld($points) {
  $area = 0.0;
  $edge = 0.0;
  for ( $i = 0, $j = count($points)-1; $i < count($points); $j = $i++ ) {
    $x_diff = ($points[$i]['x'] - $points[$j]['x']);
    $y_diff = ($points[$i]['y'] - $points[$j]['y']);
    $y_sum = ($points[$i]['y'] + $points[$j]['y']);
    $trap_edge = sqrt(pow(abs($x_diff)+1,2) + pow(abs($y_diff)+1,2) );
    $edge += $trap_edge;
    $trap_area = ($x_diff * $y_sum );
    $area += $trap_area;
    printf('%d->%d, %d-%d=%.2f, %d+%d=%.2f(%.2f), %.2f, %.2f<br>',
      $i, $j,
      $points[$i]['x'], $points[$j]['x'],
      $x_diff,
      $points[$i]['y'], $points[$j]['y'],
      $y_sum, $y_diff, $trap_area, $trap_edge);
  }
  $edge = intval(round(abs($edge)));
  $area = intval(round((abs($area)+$edge)/2));
  echo "E:$edge<br>";
  echo "A:$area<br>";
  return $area;
}

function mapCoords($a) {
  return number_format((float)$a['x'], 2, '.', '').','.number_format((float)$a['y'], 2, '.', '');
}

function pointsToCoords($points) {
  return join(' ', array_map('mapCoords', $points));
}

function coordsToPoints($coords) {
  $points = array();
  if ( preg_match_all('/([\d.]+,[\d.]+)+/', $coords, $matches) ) {
    for ( $i = 0; $i < count($matches[1]); $i++ ) {
      if ( preg_match('/([\d.]+),([\d.]+)/', $matches[1][$i], $cmatches) ) {
        $points[] = array('x'=>(float)$cmatches[1], 'y'=>(float)$cmatches[2]);
      } else {
        return false;
      }
    }
  } else {
    return false;
  }
  return $points;
}

function limitPoints(&$points, $min_x, $min_y, $max_x, $max_y) {
  foreach ( $points as &$point ) {
    if ( $point['x'] < $min_x ) {
      ZM\Debug('Limiting point x'.$point['x'].' to min_x '.$min_x);
      $point['x'] = $min_x;
    } else if ( $point['x'] > $max_x ) {
      ZM\Debug('Limiting point x'.$point['x'].' to max_x '.$max_x);
      $point['x'] = $max_x;
    }
    if ( $point['y'] < $min_y ) {
      ZM\Debug('Limiting point y'.$point['y'].' to min_y '.$min_y);
      $point['y'] = $min_y;
    } else if ( $point['y'] > $max_y ) {
      ZM\Debug('Limiting point y'.$point['y'].' to max_y '.$max_y);
      $point['y'] = $max_y;
    }
  } // end foreach point
} // end function limitPoints( $points, $min_x, $min_y, $max_x, $max_y )

// $force is for coordinates known to be pixels (no decimal point, as zmc reads them),
// which cannot be told from percentages by their values when all are 100 or less.
function convertPixelPointsToPercent(&$points, $width, $height, $force=false) {
  if (!$width || !$height) return false;
  $isPixel = $force;
  foreach ($points as $point) {
    if ($point['x'] > 100 || $point['y'] > 100) {
      $isPixel = true;
      break;
    }
  }
  if ($isPixel) {
    foreach ($points as &$point) {
      $point['x'] = round($point['x'] / $width * 100, 2);
      $point['y'] = round($point['y'] / $height * 100, 2);
    }
    unset($point);
  }
  return $isPixel;
}

// Thresholds are shown as percentages of the zone area. Those of a legacy pixel
// zone are pixel counts whatever their size; otherwise a value over 100 is one.
function convertZoneThresholdsToPercent(&$zone, $zonePixelArea, $legacyPixels=false) {
  if ($zonePixelArea <= 0) return;
  foreach (array('MinAlarmPixels', 'MaxAlarmPixels', 'MinFilterPixels', 'MaxFilterPixels', 'MinBlobPixels', 'MaxBlobPixels') as $field) {
    if (isset($zone[$field]) && $zone[$field] !== '' && ($legacyPixels || $zone[$field] > 100)) {
      $zone[$field] = min(100, round($zone[$field] / $zonePixelArea * 100, 2));
    }
  }
}

function scalePoints(&$points, $scale) {
  foreach ( $points as &$point ) {
    $point['x'] = reScale($point['x'], $scale);
    $point['y'] = reScale($point['y'], $scale);
  }
}

// The locale of a web/lang file. Some are named for the country rather than the
// language (dk_dk, se_se, ba_ba), which ICU and bootstrap-table read as another one.
function langLocale($lang) {
  $locales = array(
    'ba_ba' => 'bs_BA',
    'big5_big5' => 'zh_TW',
    'dk_dk' => 'da_DK',
    'es_la' => 'es_419',
    'no_nb' => 'nb_NO',
    'se_se' => 'sv_SE',
  );
  return $locales[$lang] ?? $lang;
}

function getLanguages() {
  $langs = array();
  $getNameLanguage = class_exists('Locale');
  foreach ( glob('lang/*_*.php') as $file ) {
    preg_match('/([^\/]+_.+)\.php/', $file, $matches);
    $lang = $matches[1];
    $locale = langLocale($lang);
    $langs[$lang] = $getNameLanguage ? mb_ucfirst(Locale::getDisplayName($locale, $locale) ?: $lang) : translate($lang);
  }
  // big5_big5 shares the locale of zh_tw: tell the two apart by the code.
  foreach ( array_keys(array_filter(array_count_values($langs), function($n): bool { return $n > 1; })) as $name ) {
    foreach ( array_keys($langs, $name, true) as $lang ) {
      if ( langLocale($lang) !== $lang ) $langs[$lang] .= ' ('.$lang.')';
    }
  }
  return $langs;
}

function trimString($string, $length) {
  return preg_replace('/^(.{'.$length.',}?)\b.*$/', '\\1&hellip;', $string);
}

function monitorIdsToNames($ids) {
  global $mITN_monitors;
  if ( !$mITN_monitors ) {
    $sql = 'SELECT Id, Name FROM Monitors WHERE `Deleted`=false';
    foreach ( dbFetchAll($sql) as $monitor ) {
      $mITN_monitors[$monitor['Id']] = $monitor;
    }
  }
  $names = array();
  if ( ! is_array($ids) ) {
    $ids = preg_split('/\s*,\s*/', $ids);
  }
  foreach ( $ids as $id ) {
    if ( visibleMonitor($id) ) {
      if ( isset($mITN_monitors[$id]) ) {
        $names[] = $mITN_monitors[$id]['Name'];
      }
    }
  }
  $name_string = join(', ', $names);
  return $name_string;
}

function initX10Status() {
  global $x10_status;

  if ( !isset($x10_status) ) {
    $socket = socket_create(AF_UNIX, SOCK_STREAM, 0);
    if ( $socket < 0 ) {
      ZM\Fatal('socket_create() failed: '.socket_strerror($socket));
    }
    $sock_file = ZM_PATH_SOCKS.'/zmx10.sock';
    if ( @socket_connect($socket, $sock_file) ) {
      $command = 'status';
      if ( !socket_write($socket, $command) ) {
        ZM\Fatal('Can\'t write to control socket: '.socket_strerror(socket_last_error($socket)));
      }
      socket_shutdown($socket, 1);
      $x10Output = '';
      while ( $x10Response = socket_read($socket, 256) ) {
        $x10Output .= $x10Response;
      }
      socket_close($socket);
    } else {
      // Can't connect so use script
      $command = ZM_PATH_BIN.'/zmx10.pl --command status';
      //$command .= " 2>/dev/null >&- <&- >/dev/null";

      $x10Output = exec(escapeshellcmd($command));
    }
    foreach ( explode("\n", $x10Output) as $x10Response ) {
      if ( preg_match('/^(\d+)\s+(.+)$/', $x10Response, $matches) ) {
        $x10_status[$matches[1]] = $matches[2];
      }
    }
  }
}

function getDeviceStatusX10($key) {
  global $x10_status;

  initX10Status();

  if ( empty($x10_status[$key]) || !($status = $x10_status[$key]) )
    $status = 'unknown';
  return $status;
}

function setDeviceStatusX10($key, $status) {
  # The socket message is "status;key", so a ';' in either would add fields to it.
  if (!is_scalar($key) or !is_scalar($status) or preg_match('/[;\x00-\x1f]/', $key.$status)) {
    ZM\Warning('Refused X10 command, key and command may not contain ; or control characters');
    return 'unknown';
  }
  $socket = socket_create(AF_UNIX, SOCK_STREAM, 0);
  if ( $socket < 0 ) {
    ZM\Fatal('socket_create() failed: '.socket_strerror($socket));
  }
  $sock_file = ZM_PATH_SOCKS.'/zmx10.sock';
  if ( @socket_connect($socket, $sock_file) ) {
    $command = "$status;$key";
    if ( !socket_write($socket, $command) ) {
      ZM\Fatal('Can\'t write to control socket: '.socket_strerror(socket_last_error($socket)));
    }
    socket_shutdown($socket, 1);
    $x10Response = socket_read($socket, 256);
    socket_close($socket);
  } else {
    // Can't connect so use script
    $command = ZM_PATH_BIN.'/zmx10.pl --command '.escapeshellarg($status);
    $command .= ' --unit-code '.escapeshellarg( $key );
    //$command .= " 2>/dev/null >&- <&- >/dev/null";
    $x10Response = exec($command);
  }
  if ( preg_match('/^'.preg_quote($key, '/').'\s+(.*)/', $x10Response, $matches) )
    $status = $matches[1];
  else
    $status = 'unknown';
  return $status;
}

function logState() {
  $state = 'ok';

  $levelCounts = array(
      ZM\Logger::FATAL => array( ZM_LOG_ALERT_FAT_COUNT, ZM_LOG_ALARM_FAT_COUNT ),
      ZM\Logger::ERROR => array( ZM_LOG_ALERT_ERR_COUNT, ZM_LOG_ALARM_ERR_COUNT ),
      ZM\Logger::WARNING => array( ZM_LOG_ALERT_WAR_COUNT, ZM_LOG_ALARM_WAR_COUNT ),
      );

  # Counting stops at the larger threshold for each level, as more rows cannot change the state.
  # Level >= PANIC excludes AUDIT and below, which are not error conditions
  $selects = array();
  foreach ( array(ZM\Logger::PANIC => ZM\Logger::FATAL, ZM\Logger::FATAL => ZM\Logger::FATAL, ZM\Logger::ERROR => ZM\Logger::ERROR, ZM\Logger::WARNING => ZM\Logger::WARNING) as $level => $group ) {
    $limit = (int)max($levelCounts[$group]);
    if ( $limit < 1 ) continue;
    $selects[] = '(SELECT '.(int)$level.' AS Level, COUNT(*) AS LevelCount FROM (SELECT 1 FROM Logs WHERE Level = '.(int)$level.' AND TimeKey > unix_timestamp(now() - interval '.ZM_LOG_CHECK_PERIOD.' second) LIMIT '.$limit.') AS capped)';
  }
  $counts = $selects ? dbFetchAll(implode(' UNION ALL ', $selects)) : array();
  if ( $counts ) {
    foreach ( $counts as $count ) {
      if ( $count['Level'] <= ZM\Logger::PANIC )
        $count['Level'] = ZM\Logger::FATAL;
      if ( !($levelCount = $levelCounts[$count['Level']]) ) {
        ZM\Error('Unexpected Log level '.$count['Level']);
        next;
      }
      if ( $levelCount[1] && $count['LevelCount'] >= $levelCount[1] ) {
        $state = 'alarm';
        break;
      } elseif ( $levelCount[0] && $count['LevelCount'] >= $levelCount[0] ) {
        $state = 'alert';
      }
    }
  }
  return $state;
}

function isVector(&$array) {
  $next_key = 0;
  foreach ( array_keys($array) as $key ) {
    if ( !is_int($key) )
      return false;
    if ( $key != $next_key++ )
      return false;
  }
  return true;
}

function checkJsonError($value) {
  if ( function_exists('json_last_error') ) {
    if ( json_last_error() === JSON_ERROR_NONE ) return;
    $value = var_export($value, true);
    switch ( json_last_error() ) {
      case JSON_ERROR_DEPTH :
        $message = "Unable to decode JSON string '$value', maximum stack depth exceeded";
        ZM\Error($message);
        $backTrace = debug_backtrace();
        ZM\Debug($message.' from '.print_r($backTrace, true));
        break;
      case JSON_ERROR_CTRL_CHAR :
        $message = "Unable to decode JSON string '$value', unexpected control character found";
        ZM\Error($message);
        $backTrace = debug_backtrace();
        ZM\Debug($message.' from '.print_r($backTrace, true));
        break;
      case JSON_ERROR_STATE_MISMATCH :
        $message = "Unable to decode JSON string '$value', invalid or malformed JSON";
        ZM\Error($message);
        $backTrace = debug_backtrace();
        ZM\Debug($message.' from '.print_r($backTrace, true));
        break;
      case JSON_ERROR_SYNTAX :
        $message = "Unable to decode JSON string '$value', syntax error";
        ZM\Error($message);
        $backTrace = debug_backtrace();
        ZM\Debug($message.' from '.print_r($backTrace, true));
        break;
      default :
        $message = "Unable to decode JSON string '$value', unexpected error ".json_last_error();
        ZM\Error($message);
        $backTrace = debug_backtrace();
        ZM\Debug($message.' from '.print_r($backTrace, true));
        break;
      case JSON_ERROR_NONE:
        break;
    }
  }
}

function jsonEncode(&$value) {
  if ( function_exists('json_encode') ) {
    $string = json_encode( $value );
    checkJsonError($value);
    return $string;
  }

  switch ( gettype($value) ) {
    case 'double':
    case 'integer':
      return $value;
    case 'boolean':
      return $value ? 'true' : 'false';
    case 'string':
      return '"'.preg_replace("/\r?\n/", '\\n', addcslashes($value,'"\\/')).'"';
    case 'NULL':
      return 'null';
    case 'object':
      return '"Object '.addcslashes(get_class($value),'"\\/').'"';
    case 'array':
      if ( isVector( $value ) )
        return '['.join(',', array_map('jsonEncode', $value)).']';
      else {
        $result = '{';
        foreach ($value as $subkey => $subvalue ) {
          if ( $result != '{' )
            $result .= ',';
          $result .= '"'.$subkey.'":'.jsonEncode($subvalue);
        }
        return $result.'}';
      }
    default:
      return '"'.addcslashes(gettype($value),'"\\/').'"';
  }
}

function jsonDecode($value) {
  if ( function_exists('json_decode') ) {
    $object = json_decode($value, true);
    checkJsonError($value);
    return $object;
  }

  $comment = false;
  $unescape = false;
  $out = '$result=';
  for ( $i = 0; $i < strlen($value); $i++ ) {
    if ( !$comment ) {
      if ( ($value[$i] == '{') || ($value[$i] == '[') ) {
        $out .= ' array(';
      } else if ( ($value[$i] == '}') || ($value[$i] == ']') ) {
        $out .= ')';
      } else if ( $value[$i] == ':' ) {
        $out .= '=>';
      } else {
        $out .= $value[$i];
      }
    } else if ( !$unescape ) {
      if ( $value[$i] == '\\' )
        $unescape = true;
      else
        $out .= $value[$i];
    } else {
      if ( $value[$i] != '/' )
        $out .= '\\';
      $out .= $value[$i];
      $unescape = false;
    }
    if ( $value[$i] == '"' ) {
      $comment = !$comment;
    }
  }
  eval($out.';');
  return $result;
}

define('HTTP_STATUS_OK', 200);
define('HTTP_STATUS_BAD_REQUEST', 400);
define('HTTP_STATUS_FORBIDDEN', 403);

/* $reason is an optional machine-readable classification of the failure, for
 * callers that need to react differently to different errors instead of
 * parsing $message.  It is named $reason rather than $code because $code is
 * already taken by the HTTP status.  Included in the response only when set,
 * so existing callers and their clients are unaffected.
 */
function ajaxError($message, $code=HTTP_STATUS_OK, $reason=null) {
  $backTrace = debug_backtrace();
  ZM\Debug($message.' from '.print_r($backTrace, true));
  if ( function_exists('ajaxCleanup') )
    ajaxCleanup();
  if ( $code == HTTP_STATUS_OK ) {
    $response = array('result'=>'Error', 'message'=>$message);
    if ($reason !== null) $response['reason'] = $reason;
    header('Content-type: application/json');
    exit(jsonEncode($response));
  }
  header("HTTP/1.0 $code $message");
  exit();
}

function ajaxResponse($result=false) {
  if ( function_exists('ajaxCleanup') )
    ajaxCleanup();
  $response = array('result'=>'Ok');
  if ( is_array($result) ) {
    $response = array_merge($response, $result);
  } else if ( !empty($result) ) {
    $response['message'] = $result;
  }
  header('Content-type: application/json');
  exit(jsonEncode($response));
}

function generateConnKey() {
  return rand(1, 999999);
}

// The unix socket and lock names zms uses for a stream (StreamBase::openComms()
// in src/zm_stream.cpp). The owner is the id of the user zms authenticated (0
// without authentication), so a connkey reaches only that user's streams.
function zmsSocketPath($connkey, $owner, $suffix) {
  return ZM_PATH_SOCKS.'/zms-'.sprintf('%06d', $connkey).'-'.intval($owner).$suffix;
}

function detaintPathAllowAbsolute($path) {
  if (!is_scalar($path)) return '';
  // Strip out :// because php:// is a way to inject code apparently.
  // This must loop: a single pass lets the removal re-form the sequence it
  // just removed, so '::////' collapses back into '://'.
  do {
    $path = str_replace('://', '', $path, $count);
  } while($count);
  // Remove any absolute paths, or relative ones that want to go up
  do {
    $path = str_replace('../', '', $path, $count);
  } while($count);
  return $path;
}

// A redirect target taken from the request ($url) if it stays on this server, else $fallback.
// Accepts a query-only URL (?view=...) or an absolute http(s) URL whose host and port are the
// ones this request was made to; refuses anything a browser could resolve to another site:
// another host, //host, backslashes, user@host, other schemes, and control characters.
function localRedirectUrl($url, $fallback) {
  if (!is_string($url) or $url === '' or preg_match('/[\x00-\x1f\x7f\\\\]/', $url)) return $fallback;
  if ($url[0] == '?') return $url;
  $parts = parse_url($url);
  if (!$parts or !isset($parts['scheme']) or !isset($parts['host']) or isset($parts['user'])) return $fallback;
  if (!in_array(strtolower($parts['scheme']), array('http', 'https'), true)) return $fallback;
  if (!isset($_SERVER['HTTP_HOST'])) return $fallback;
  $host = $parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
  return strcasecmp($host, $_SERVER['HTTP_HOST']) ? $fallback : $url;
}

function detaintPath($path) {
  if (!is_scalar($path)) return '';

  // Strip out :// because php:// is a way to inject code apparently.
  // This must loop: a single pass lets the removal re-form the sequence it
  // just removed, so '::////' collapses back into '://'.
  do {
    $path = str_replace('://', '', $path, $count);
  } while($count);
  // Remove any absolute paths, or relative ones that want to go up
  do {
    $path = str_replace('../', '', $path, $count);
  } while($count);
  $path = ltrim($path, '/');
  return $path;
}

function cache_bust($file) {
  // Use the last modified timestamp to create a link that gets a different filename. To defeat caching.
  $parts = pathinfo($file);
  global $css;
  $dirname = str_replace('/', '_', $parts['dirname']);
  $srcPath = ZM_PATH_WEB.'/'.$file;
  $cacheFile = $dirname.'_'.$parts['filename'].'-'.$css.'-'.filemtime($srcPath).'.'.$parts['extension'];
  $dstPath = ZM_DIR_CACHE.'/'.$cacheFile;

  if (file_exists($dstPath)) {
    return 'cache/'.$cacheFile;
  }

  $ext = strtolower($parts['extension'] ?? '');
  if (($ext === 'js' || $ext === 'css') && is_file($srcPath)) {
    $content = @file_get_contents($srcPath);
    if ($content !== false && str_contains($content, 'sourceMappingURL=')) {
      $pattern = '/[ \t]*\/(?:\*[#@]\s*sourceMappingURL=\s*([^\s*]+)\s*\*\/|\/[#@]\s*sourceMappingURL=\s*(\S+)[^\r\n]*(?:\r?\n)?)/m';
      $webRoot = realpath(ZM_PATH_WEB);
      $webPrefix = $webRoot !== false ? rtrim($webRoot, '/').'/' : false;
      $stripped = preg_replace_callback($pattern, function($matches) use ($srcPath, $webPrefix): string {
        $mapRef = trim($matches[1] !== '' ? $matches[1] : ($matches[2] ?? ''));
        if ($mapRef === '' || str_starts_with($mapRef, 'data:')) {
          return $matches[0];
        }
        $mapClean = strtok($mapRef, '?#');
        $mapBase = basename($mapClean);
        $mapSrcPath = realpath(dirname($srcPath).'/'.$mapClean);
        if (
          dirname($mapClean) === '.' &&
          $mapBase !== '' &&
          $mapSrcPath !== false &&
          $webPrefix !== false &&
          str_starts_with($mapSrcPath, $webPrefix) &&
          is_file($mapSrcPath)
        ) {
          $mapDstPath = ZM_DIR_CACHE.'/'.$mapBase;
          if (is_link($mapDstPath) && !file_exists($mapDstPath)) {
            @unlink($mapDstPath);
          }
          if (!file_exists($mapDstPath) && !is_link($mapDstPath)) {
            @symlink($mapSrcPath, $mapDstPath);
          }
          if (is_link($mapDstPath) && @readlink($mapDstPath) === $mapSrcPath) {
            return $matches[0];
          }
        }
        return '';
      }, $content);

      if ($stripped !== null && $stripped !== $content) {
        $tmpFile = @tempnam(ZM_DIR_CACHE, 'cb_');
        if ($tmpFile !== false) {
          $written = @file_put_contents($tmpFile, $stripped);
          if ($written === strlen($stripped) && @chmod($tmpFile, 0644) && @rename($tmpFile, $dstPath)) {
            return 'cache/'.$cacheFile;
          }
          @unlink($tmpFile);
        }
      }
    }
  }

  if (is_link($dstPath) && !file_exists($dstPath)) {
    @unlink($dstPath);
  }
  if (@symlink($srcPath, $dstPath) or file_exists($dstPath)) {
    return 'cache/'.$cacheFile;
  } else {
    ZM\Warning('Failed linking '.$srcPath.' to '.$dstPath);
  }
  return $file;
}

function getSkinFile($file) {
  global $skinBase;
  $skinFile = false;
  foreach ( $skinBase as $skin ) {
    $tempSkinFile = detaintPath('skins/'.$skin.'/'.$file);
    if ( file_exists($tempSkinFile) )
      $skinFile = $tempSkinFile;
  }
  return $skinFile;
}

function getSkinIncludes($file, $includeBase=false, $asOverride=false) {
  global $skinBase;
  $skinFile = false;
  foreach ( $skinBase as $skin ) {
    $tempSkinFile = detaintPath('skins/'.$skin.'/'.$file);
    if ( file_exists($tempSkinFile) )
      $skinFile = $tempSkinFile;
  }
  $includeFiles = array();
  if ( $asOverride ) {
    if ( $skinFile )
      $includeFiles[] = $skinFile;
    else if ( $includeBase )
      $includeFiles[] = $file;
  } else {
    if ( $includeBase )
      $includeFiles[] = $file;
    if ( $skinFile )
      $includeFiles[] = $skinFile;
  }
  return $includeFiles;
}

function requestVar($name, $default='') {
  return isset($_REQUEST[$name]) ? validHtmlStr($_REQUEST[$name]) : $default;
}

// For numbers etc in javascript or tags etc
// Request values can be arrays (id[]=1, id[Id]=1). preg_replace() returns an
// array as it is, and ZM_Object's constructor takes an array as the object's
// row, so new ZM\Event(validInt($_REQUEST['id'])) built an event from the
// request whose Id and MonitorId the sender chose, and the permission checks
// then looked at those. Anything that isn't a single value is no number.
function validInt($input) {
  if (!is_scalar($input)) return '';
  return preg_replace('/[^\-\d]/', '', $input);
}

// Like validInt(), and for the same reason gives '' for an array.
function validCardinal($input) {
  if (!is_scalar($input)) return '';
  return preg_replace('/\D/', '', $input);
}

function validNum( $input ) {
  if (!is_scalar($input)) return '';
  return preg_replace('/[^\d.-]/', '', $input);
}

// Monitor form fields a browser leaves out of the post when they are unticked
// or have nothing selected, with the value that absence means.
function monitorFormUncheckedDefaults() {
  $types = array(
      'Triggers' => array(),
      'Controllable' => 0,
      'TrackMotion' => 0,
      'ModectDuringPTZ' =>  0,
      'RTSP2WebEnabled' => 0,
      'Go2RTCEnabled' => 0,
      'Go2RTCDisableBackChannel' => 0,
      'JanusEnabled' => 0,
      'JanusAudioEnabled' => 0,
      'Restream' => 0,
      'Exif' => 0,
      'V4LMultiBuffer'  => '',
      'WallClockTimestamps' => 0,
      'RecordAudio' => 0,
      'AudioDetection' => 0,
      'Method' => 'raw',
      'GroupIds'  =>  array(),
      'LinkedMonitors'  => array(),
      'MQTT_Enabled'  =>  0,
      'RTSPServer' => 0,
      'SectionLengthWarn' => 0,
      'SOAP_wsa_compl' => 0,
      'ONVIF_Event_Tags' => 0,
      'CPUAffinity' => 0
      );

  # The Control tab is only drawn with ZM_OPT_CONTROL and View permission on
  # Control. Without it these checkboxes are absent, not unchecked.
  if (!ZM_OPT_CONTROL or !canView('Control')) {
    unset($types['Controllable'], $types['TrackMotion'], $types['ModectDuringPTZ']);
  }
  return $types;
}

// For a monitor form posted back to the view to redraw it: a checkbox or
// multiple select left empty is missing from the post, so give those the off
// value rather than letting the stored one show through.
function monitorFillUncheckedFields($posted) {
  foreach (monitorFormUncheckedDefaults() as $field => $value) {
    # Method and V4LMultiBuffer have values of their own, not an off state.
    if (!is_array($value) and $value !== 0) continue;
    if (!isset($posted[$field])) $posted[$field] = $value;
  }
  return $posted;
}

// For device path strings - must be a valid Unix device path
function validDevicePath($input) {
  if (is_null($input) || $input === '') return '';
  // Only allow typical device paths: /dev/video0, /dev/v4l/by-id/..., etc.
  // Reject any shell metacharacters
  if (!preg_match('#^/dev/[\w/.\-]+$#', $input)) {
    ZM\Warning("Invalid device path rejected: ".validHtmlStr($input));
    return '';
  }
  return $input;
}

// For general strings
function validStr($input) {
  if (is_null($input) or is_array($input)) return '';
  return strip_tags($input);
}

// The bandwidth profiles a skin is expected to have settings for. The classic
// skin defines its whole ZM_WEB_* constant set by switching on this value, so
// anything outside this list leaves those constants undefined and every page
// fatals on the first one it reaches. Nothing may reach the zmBandwidth cookie
// without passing this.
function isValidBandwidth($input) {
  return in_array($input, array('high', 'medium', 'low'), true);
}

// For strings in javascript or tags etc, expected to be in quotes so further quotes escaped rather than converted
function validJsStr($input) {
  if (is_null($input) or is_array($input)) return '';
  return strip_tags(addslashes($input));
}

// $value as a JavaScript literal, for printing into a <script> block (a views/js/*.js.php).
// Prints its own quotes. No <, >, &, ' or " of the value is left as is, so a string in it
// cannot end the script block, and invalid UTF-8 is substituted instead of printing nothing.
function jsonForScript($value) {
  return json_encode($value, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE);
}

// For general text in pages outside of tags or quotes so quotes converted to entities
function validHtmlStr($input) {
  if (is_null($input) or is_array($input)) return '';
  return htmlspecialchars($input, ENT_QUOTES);
}

/* options['width'] is the desired view width not necessarily the image width requested.
 * It can be % in which case we us it to set the scale
 * It can be px in which case we can use it to calculate the scale
 * Same width height.  If both are set we should calculate the smaller resulting scale
 */
function getStreamHTML($monitor, $options = array()) {
  return $monitor->getStreamHTML($options);
} // end function getStreamHTML

function getStreamMode( ) {
  $streamMode = '';
  if ( (ZM_WEB_STREAM_METHOD == 'mpeg') && ZM_MPEG_LIVE_FORMAT ) {
    $streamMode = 'mpeg';
  } elseif ( canStream() ) {
    $streamMode = 'jpeg';
  } else {
    $streamMode = 'single';
    ZM\Info('The system has fallen back to single jpeg mode for streaming. Consider enabling Cambozola or upgrading the client browser.');
  }
  return $streamMode;
} // end function getStreamMode

function folder_size($dir) {
  $size = 0;
  foreach (glob(rtrim($dir, '/').'/*', GLOB_NOSORT) as $each) {
    $size += is_file($each) ? filesize($each) : folder_size($each);
  }
  return $size;
} // end function folder_size

function human_filesize($size, $precision = 2) {
  if ($size === null) {
    return 'null';
  }
  $units = array('B ','kB','MB','GB','TB','PB','EB','ZB','YB');
  $step = 1024;
  $i = 0;
  while (($size / $step) > 0.9) {
    $size = $size / $step;
    $i++;
  }
  # The idea is that we can right align this and have the digits columns line up nicely.
  return sprintf('%.'.$precision.'f', round($size, $precision)).$units[$i];
}

function csrf_startup() {
  csrf_conf('rewrite-js', 'includes/csrf/csrf-magic.js');
}

function check_timezone() {
  $now = new DateTime();

  $sys_tzoffset = trim(shell_exec('date "+%z"'));
  $php_tzoffset = trim($now->format('O'));
  $mysql_tzoffset = trim(dbFetchOne(
    'SELECT TIME_FORMAT(TIMEDIFF(NOW(), UTC_TIMESTAMP),\'%H%i\');',
    'TIME_FORMAT(TIMEDIFF(NOW(), UTC_TIMESTAMP),\'%H%i\')'
  ));

  #Debug("System timezone offset determine to be: $sys_tzoffset,\x20
                 #PHP timezone offset determine to be: $php_tzoffset,\x20
                 #Mysql timezone offset determine to be: $mysql_tzoffset
               #");

  if ( $sys_tzoffset != $php_tzoffset )
    ZM\Error("ZoneMinder is not configured properly: php's date.timezone $php_tzoffset does not match the system timezone $sys_tzoffset! Please check Options->System->Timezone.");

  if ( $sys_tzoffset != $mysql_tzoffset )
    ZM\Error('ZoneMinder is not configured properly: mysql\'s timezone does not match the system timezone! Event lists will display incorrect times.');

  if (!ini_get('date.timezone') || !date_default_timezone_set(ini_get('date.timezone')))
    ZM\Error('ZoneMinder is not configured properly: php\'s date.timezone is not set to a valid timezone. Please check Options->System->Timezone');

}

function unparse_url($parsed_url, $substitutions = array() ) {
  $fields = array('scheme','host','port','user','pass','path','query','fragment');

  foreach ( $fields as $field ) {
    if ( isset( $substitutions[$field] ) ) {
      $parsed_url[$field] = $substitutions[$field];
    }
  }
  $scheme   = isset($parsed_url['scheme']) ? $parsed_url['scheme'] . '://' : '';
  $host     = $parsed_url['host'] ?? '';
  $port     = isset($parsed_url['port']) ? ':' . $parsed_url['port'] : '';
  $user     = $parsed_url['user'] ?? '';
  $pass     = isset($parsed_url['pass']) ? ':' . $parsed_url['pass']  : '';
  $pass     = ($user || $pass) ? $pass.'@' : '';
  $path     = $parsed_url['path'] ?? '';
  $query    = isset($parsed_url['query']) ? '?' . $parsed_url['query'] : '';
  $fragment = isset($parsed_url['fragment']) ? '#' . $parsed_url['fragment'] : '';
  return $scheme.$user.$pass.$host.$port.$path.$query.$fragment;
}

// PP - POST request handler for PHP which does not need extensions
// credit: http://wezfurlong.org/blog/2006/nov/http-post-from-php-without-curl/

function do_request($method, $url, $data=array(), $optional_headers = null) {
  global $php_errormsg;

  $params = array('http' => array(
        'method' => $method,
        'content' => $data
        ));
  if ( $optional_headers !== null ) {
    $params['http']['header'] = $optional_headers;
  }
  $ctx = stream_context_create($params);
  $fp = @fopen($url, 'rb', false, $ctx);
  if ( !$fp ) {
    throw new Exception("Problem with $url, $php_errormsg");
  }
  $response = @stream_get_contents($fp);
  if ( $response === false ) {
    throw new Exception("Problem reading data from $url, $php_errormsg");
  }
  return $response;
}

function do_post_request($url, $data, $optional_headers = null) {
  $params = array('http' => array(
        'method' => 'POST',
        'content' => $data
        ));
  if ( $optional_headers !== null ) {
    $params['http']['header'] = $optional_headers;
  }
  $ctx = stream_context_create($params);
  $fp = @fopen($url, 'rb', false, $ctx);
  if ( !$fp ) {
    throw new Exception('Problem with '.$url.', '
      .print_r(error_get_last(),true));
  }
  $response = @stream_get_contents($fp);
  if ( $response === false ) {
    throw new Exception('Problem reading data from '.$url.', data: '.print_r($params,true)
      .print_r(error_get_last(),true));
  }
  return $response;
}

// The following works around php not being built with semaphore functions.
if ( !function_exists('sem_get') ) {
  function sem_get($key) {
    return fopen(__FILE__ . '.sem.' . $key, 'w+');
  }
  function sem_acquire($sem_id) {
    return flock($sem_id, LOCK_EX);
  }
  function sem_release($sem_id) {
    return flock($sem_id, LOCK_UN);
  }
}

if ( !function_exists('ftok') ) {
  function ftok($filename = '', $proj = '') {
    if ( empty($filename) || !file_exists($filename) ) {
      return -1;
    } else {
      $filename = $filename . (string) $proj;
      for($key = array(); sizeof($key) < strlen($filename); $key[] = ord(substr($filename, sizeof($key), 1)));
      return dechex(array_sum($key));
    }
  }
}

function getAffectedIds( $name ) {
  $names = $name.'s';
  $ids = array();
	if ( isset($_REQUEST[$names]) ) {
		if ( is_array($_REQUEST[$names]) ) {
			$ids = $_REQUEST[$names];
		} else {
			$ids = array($_REQUEST[$names]);
		}
	} else if ( isset($_REQUEST[$name]) ) {
		if ( is_array($_REQUEST[$name]) ) {
			$ids = $_REQUEST[$name];
		} else {
			$ids = array($_REQUEST[$name]);
		}
	}
	// These ids feed new ZM\Event($id) / new ZM\Monitor($id) etc. in the callers.
	// An element that is itself an array would be taken as a forged DB row rather
	// than an id, bypassing per-id permission and path checks, so reduce every
	// element to a plain integer id and drop anything that is not one
	// (refs GHSA-6h8f-gx4m-qqw4).
	foreach ($ids as &$id) {
		$id = is_scalar($id) ? validCardinal($id) : '';
	}
	unset($id);
	return array_values(array_filter($ids, function($id): bool { return $id !== ''; }));
}

function format_duration($time, $separator=':') {
  return sprintf('%02d%s%02d%s%02d', floor($time/3600), $separator, ($time/60)%60, $separator, $time%60);
}

function scalar_values_differ($old, $new) {
  if (is_array($old) or is_array($new)) {
    return $old != $new;
  }
  if (is_bool($old)) $old = (int)$old;
  if (is_bool($new)) $new = (int)$new;
  return (string)($old ?? '') !== (string)($new ?? '');
}

function array_recursive_diff($aArray1, $aArray2) {
  $aReturn = array();
  if ( ! (is_array($aArray1) and is_array($aArray2) ) ) {
    $backTrace = debug_backtrace();
    ZM\Warning('Bad arrays passed 1:' . print_r($aArray1,true) . PHP_EOL.'2: '.print_r($aArray2,true).PHP_EOL.' from: '.print_r($backTrace,true));
    return;
  }

  foreach ( $aArray1 as $mKey => $mValue ) {
    if ( array_key_exists($mKey, $aArray2) ) {
      if ( is_array($mValue) ) {
        if ( is_array($aArray2[$mKey]) ) {
          $aRecursiveDiff = array_recursive_diff($mValue, $aArray2[$mKey]);
          if ( count($aRecursiveDiff) ) {
            $aReturn[$mKey] = $aRecursiveDiff;
          }
        } else {
          $aReturn[$mKey] = $mValue;
        }
      } else {
        if ( scalar_values_differ($mValue, $aArray2[$mKey]) ) {
          $aReturn[$mKey] = $mValue;
        }
      }
    } else {
      $aReturn[$mKey] = $mValue;
    }
  }
  # Now check for keys in array2 that are not in array1
  foreach ($aArray2 as $mKey => $mValue) {
    if ( array_key_exists($mKey, $aArray1) ) {
      # Already checked it... I think.
      #if ( is_array($mValue) ) {
        #$aRecursiveDiff = array_recursive_diff($mValue, $aArray2[$mKey]);
        #if ( count($aRecursiveDiff) ) {
          #$aReturn[$mKey] = $aRecursiveDiff;
        #}
      #} else {
        #if ( $mValue != $aArray2[$mKey] ) {
          #$aReturn[$mKey] = $mValue;
        #}
      #}
    } else {
      $aReturn[$mKey] = $mValue;
    }
  }

  return $aReturn;
}

function html_input($name, $type='text', $value='', $options=array()) {
  $html = '<input ';
  $attributes = [];
  $options = array_merge($options, ['name'=>$name, 'value'=>$value, 'type'=>$type]);

  foreach (array_keys($options) as $k) {
    $attributes[] = $k.'="'.validHtmlStr($options[$k]).'"';
  }
  $html .= join(' ', $attributes);
  $html .= '/>';
  return $html;
}

function html_radio($name, $values, $selected=null, $options=array(), $attrs=array()) {

  $html = '';
  if ( isset($options['default']) and ( $selected == null ) ) {
    $selected = $options['default'];
  } # end if

  foreach ( $values as $value => $label ) {
    if ( isset($options['container']) ) {
      $html .= $options['container'][0];
    }
    $attributes = array_map(
          function($attr, $value): string{return $attr.'="'.$value.'"';},
          array_keys($attrs),
          array_values($attrs)
        );
    $attributes_string = implode(' ', $attributes);

    $html .= sprintf('
      <div class="form-check%7$s">
        <label class="form-check-label radio%7$s" for="%1$s%6$s%2$s">
        <input class="form-check-input" type="radio" name="%1$s" value="%2$s" id="%1$s%6$s%2$s" %4$s%5$s />
        %3$s</label></div>
        ', $name, $value, $label, ($value==$selected?' checked="checked"':''),
        $attributes_string,
        ($options['id'] ?? ''),
        ( ( (!isset($options['inline'])) or $options['inline'] ) ? '-inline' : '')
      );
    if ( isset($options['container']) ) {
      $html .= $options['container'][1];
    }
  } # end foreach value
  return $html;
} # end sub html_radio


function random_colour() {
  return '#'.
    str_pad( dechex( mt_rand(0, 255) ), 2, '0', STR_PAD_LEFT).
    str_pad( dechex( mt_rand(0, 255) ), 2, '0', STR_PAD_LEFT).
    str_pad( dechex( mt_rand(0, 255) ), 2, '0', STR_PAD_LEFT);
}

function zm_random_bytes($length = 32) {
  if ( !isset($length) || intval($length) <= 8 ) {
    $length = 32;
  }
  return random_bytes($length);
}

function i18n() {
  global $user;
  $lang = ZM_LANG_DEFAULT;
  # Follow the language the page was translated into, see loadLanguage()
  if ($user and $user->Language()) {
    $userLang = preg_replace('/[^[:alnum:]_]+/', '', $user->Language());
    if (file_exists('lang/'.$userLang.'.php')) $lang = $userLang;
  }
  $string = explode('_', langLocale($lang), 2);
  $string[1] = isset($string[1]) ? strtoupper($string[1]) : '';

  return implode('-', array_filter($string));
}

function get_networks() {
  $interfaces = array();

  if (defined('ZM_PATH_IP') and ZM_PATH_IP and file_exists(ZM_PATH_IP)) {
	  exec(ZM_PATH_IP.' link', $output, $status);
	  if ( $status ) {
	    $html_output = implode('<br/>', $output);
	    ZM\Error("Unable to list network interfaces, status is '$status'. Output was:<br/><br/>$html_output");
	  } else {
	    foreach ( $output as $line ) {
	      if ( preg_match('/^\d+: ([^\s:@]+)[:@]/', $line, $matches ) ) {
          if ( $matches[1] != 'lo' ) {
            $interfaces[$matches[1]] = $matches[1];
          } else {
            ZM\Debug("No match for $line");
          }
        }
	    }
	  }
	  $routes = array();
	  $output = array();
	  exec(ZM_PATH_IP.' route', $output, $status);
	  if ($status) {
	    $html_output = implode('<br/>', $output);
	    ZM\Error("Unable to list network interfaces, status is '$status'. Output was:<br/><br/>$html_output");
	  } else {
	    foreach ($output as $line) {
	      if ( preg_match('/^default via [.[:digit:]]+ dev (\S+)/', $line, $matches) ) {
          $interfaces['default'] = $matches[1];
	      } else if ( preg_match('/^([.[:digit:]]+\/[[:digit:]]+) dev (\S+)/', $line, $matches) ) {
          if (isset($interfaces[$matches[2]])) {
            $interfaces[$matches[2]] .= ' ' . $matches[1];
            ZM\Debug("Matched $line: $matches[2] .= $matches[1]");
          }
        } else {
          ZM\Debug("Didn't match $line");
        }
      } # end foreach line of output
	  }
  } else if (defined('ZM_PATH_IFCONFIG') and ZM_PATH_IFCONFIG and file_exists(ZM_PATH_IFCONFIG)) {
	  exec(ZM_PATH_IFCONFIG, $output, $status);
	  if ($status) {
	    $html_output = implode("\n", $output);
	    ZM\Error("Unable to list network interfaces, status is '$status'. Output was:$html_output");
	  } else {
		  preg_match("/^([eth|enp][A-z0-9]*)\s+Link\s+encap:([A-z]*)\s+HWaddr\s+([A-z0-9:]*).*".
			"inet addr:([0-9.]+).*Bcast:([0-9.]+).*Mask:([0-9.]+).*".
			"MTU:([0-9.]+).*Metric:([0-9.]+).*".
			"RX packets:([0-9.]+).*errors:([0-9.]+).*dropped:([0-9.]+).*overruns:([0-9.]+).*frame:([0-9.]+).*".
			"TX packets:([0-9.]+).*errors:([0-9.]+).*dropped:([0-9.]+).*overruns:([0-9.]+).*carrier:([0-9.]+).*".
			"RX bytes:([0-9.]+).*\((.*)\).*TX bytes:([0-9.]+).*\((.*)\)".
			"/ims", implode("\n", $output), $regex);

		  ZM\Debug(print_r( $regex,true));
	  }
  }
  return $interfaces;
}

# Returns an array of subnets like 192.168.1.0/24 for a given interface.
# Will ignore mdns networks.

function get_subnets($interface) {
  $subnets = array();
  if (defined('ZM_PATH_IP') and ZM_PATH_IP and file_exists(ZM_PATH_IP)) {
    exec(ZM_PATH_IP.' route', $output, $status);
    if ( $status ) {
      $html_output = implode('<br/>', $output); 
      ZM\Error("Unable to list network interfaces, status is '$status'. Output was:<br/><br/>$html_output");
    } else {
      foreach ($output as $line) {
        if (preg_match('/^([.[:digit:]]+\/[[:digit:]]+) dev (\S+)/', $line, $matches)) {
          if ($matches[1] == '169.254.0.0/16') {
            # Ignore mdns
          } else if ($matches[2] == $interface) {
            $subnets[] = $matches[1];
          } else {
            ZM\Debug("Wrong interface $matches[1] != $interface");
          }
        } else {
          ZM\Debug("Didn't match $line");
        }
      } # end foreach line of output
    }
  }
  return $subnets;
} # end function get_subnets($interface)

function extract_auth_values_from_url($url, &$authEnd = null) {
  $protocolPrefixPos = strpos($url, '://');
  if ($protocolPrefixPos === false)
    return array();

  $start = $protocolPrefixPos+3;
  $segmentEnd = $start + strcspn($url, '/?#', $start);
  $segment = substr($url, $start, $segmentEnd-$start);

  $at = strrpos($segment, '@');
  if ($at !== false) {
    // Credentials end at the last @ of the authority (a raw @ in the password works).
    $authSeparatorPos = $start + $at;
  } else {
    // No @ in the authority. Raw / ? # in a password (user:pa#ss@host) put the @
    // after the first delimiter, so accept it only if the authority looks like
    // user:pass and not host:port, [ipv6] or a bare host. That keeps an @ in the
    // path or query (rtsp://h:554/live?token=a@b) from being read as credentials.
    if ($segment === '' || $segment[0] === '[')
      return array();
    $colon = strpos($segment, ':');
    if ($colon === false)
      return array();
    $afterColon = substr($segment, $colon+1);
    if ($afterColon === '' || ctype_digit($afterColon))
      return array();
    $authSeparatorPos = strpos($url, '@', $segmentEnd);
    if ($authSeparatorPos === false)
      return array();
  }

  $fieldsSeparatorPos = strpos($url, ':', $start);
  if ($fieldsSeparatorPos === false || $authSeparatorPos < $fieldsSeparatorPos)
    return array();

  $username = substr( $url, $protocolPrefixPos+3, $fieldsSeparatorPos-($protocolPrefixPos+3) );
  $password = substr( $url, $fieldsSeparatorPos+1, $authSeparatorPos-$fieldsSeparatorPos-1 );

  // URL decode the credentials since they may contain encoded special characters
  // from ONVIF probe or manual URL entry. rawurldecode keeps a literal + as +.
  $username = rawurldecode($username);
  $password = rawurldecode($password);

  $authEnd = $authSeparatorPos;
  return array( $username, $password );
}

function output_file($path, $chunkSize=1024) {
  if (connection_status() != 0)
    return false;
  $parts = pathinfo($path);
  $file = $parts['basename'];

  $contentType = getMimeType($path);

  header('Cache-Control: public');
  header('Content-Transfer-Encoding: binary');
  header("Content-Type: $contentType");

  $contentDisposition = 'inline';
  if (strstr($_SERVER['HTTP_USER_AGENT'], 'MSIE')) {
    $file = preg_replace('/\./', '%2e', $file, substr_count($file, '.') - 1);
  }
  header("Content-Disposition: $contentDisposition;filename=\"$file\"");

  header('Accept-Ranges: bytes');
  $size = filesize($path);
  $start = 0;
  $end = $size - 1;

  if (isset($_SERVER['HTTP_RANGE'])) {
    # RFC 7233: bytes=start-end | bytes=start- | bytes=-suffix
    if (preg_match('/^bytes=(\d*)-(\d*)$/', trim($_SERVER['HTTP_RANGE']), $m)
        and ($m[1] !== '' or $m[2] !== '')) {
      if ($m[1] === '') {
        # Suffix range: last N bytes
        $suffix = (int)$m[2];
        if ($suffix > $size) $suffix = $size;
        $start = $size - $suffix;
      } else {
        $start = (int)$m[1];
        if ($m[2] !== '') $end = (int)$m[2];
      }
      if ($end > $size - 1) $end = $size - 1;
    }
    if ($start > $end or $start >= $size) {
      header('HTTP/1.1 416 Range Not Satisfiable');
      header("Content-Range: bytes */$size");
      return false;
    }
    $length = $end - $start + 1;
    header('HTTP/1.1 206 Partial Content');
    header("Content-Length: $length");
    header("Content-Range: bytes $start-$end/$size");
  } else {
    $length = $size;
    header("Content-Range: bytes 0-$end/$size");
    header("Content-Length: $size");
  }

  if ($size == 0) {
    \ZM\Error('Zero byte file! Aborting download');
  }
  @ini_set('magic_quotes_runtime', 0);
  $fp = fopen($path, 'rb');

  fseek($fp, $start);

  $remaining = $length;
  $buffer = 1024 * $chunkSize;
  while ($remaining > 0 and !feof($fp) and (connection_status() == 0)) {
    set_time_limit(0);
    $data = @fread($fp, min($buffer, $remaining));
    if ($data === false or $data === '') break;
    print($data);
    flush();
    if (ob_get_level() > 0) ob_flush();
    $remaining -= strlen($data);
  }
  fclose($fp);

  return ((connection_status() == 0) and !connection_aborted());
} # end function output_file

function array_to_hash_by_key($key, $array) {
  $results = array();
  foreach ($array as $a) { 
    if (is_array($a)) {
      $results[$a[$key]] = $a;
    } else {
      $results[$a->$key()] = $a;
    }
  }
  return $results;
}

function check_datetime($x) {
  return (date('Y-m-d H:i:s', strtotime($x)) == $x);
}

// A view switched off by an option cannot be the home view, or every login would
// land on its error page.
function homeViewDisabled($view) {
  return ($view == 'map') and !(defined('ZM_OPT_USE_GEOLOCATION') and ZM_OPT_USE_GEOLOCATION);
}

function getHomeView() {
  global $user;
  if ($user and is_object($user) and $user->HomeView()) {
    $view = detaintPath($user->HomeView());
    if (preg_match('/^(\w+)([\w&=]*)$/', $view, $matches)) {
      if (getSkinFile('views/'.$matches[1].'.php')) { # the skin's own or one it inherits
        if (!homeViewDisabled($matches[1])) return $view;
      } else {
        ZM\Warning('Invalid view '.$user->HomeView().' in HomeView for user '.$user->Username().' does not exist');
      }
    } else {
      ZM\Warning('Invalid view '.$user->HomeView().' in HomeView for user '.$user->Username().' does not match regexp');
    }
  }
  if (defined('ZM_WEB_HOMEVIEW') and ZM_WEB_HOMEVIEW) {
    $view = detaintPath(ZM_WEB_HOMEVIEW);
    if (preg_match('/^(\w+)([\w&=]*)$/', $view, $matches)) {
      if (getSkinFile('views/'.$matches[1].'.php')) { # the skin's own or one it inherits
        if (!homeViewDisabled($matches[1])) return $view;
      } else {
        ZM\Warning('Invalid view '.ZM_WEB_HOMEVIEW.' in ZM_WEB_HOMEVIEW does not exist');
      }
    } else {
      ZM\Warning('Invalid view '.ZM_WEB_HOMEVIEW.' in ZM_WEB_HOMEVIEW does not match regexp');
    }
  }
  return 'console';
}

function systemd_isactive($service) {
  $output = shell_exec("systemctl is-active $service");
  return (trim($output) == 'active');
}

function to_string($thing) {
  if (empty($thing)) return '';
  if (is_array($thing)) return implode(', ', $thing);
  return strval($thing);
}

if (!function_exists('mb_ucfirst')) { // Available in PHP >= 8.4
  function mb_ucfirst($str, $encoding='UTF-8') {
    if (extension_loaded('mbstring')) {
      $result = mb_strtoupper(mb_substr($str, 0, 1, $encoding), $encoding) . mb_substr($str, 1, null, $encoding);
    } else {
      $result = (ucfirst($str));
    }
    return $result;
  }
}

if (!function_exists('mb_lcfirst')) { // Available in PHP >= 8.4
  function mb_lcfirst($str, $encoding='UTF-8') {
    if (extension_loaded('mbstring')) {
      $result = mb_strtolower(mb_substr($str, 0, 1, $encoding), $encoding) . mb_substr($str, 1, null, $encoding);
    } else {
      $result = (lcfirst($str));
    }
    return $result;
  }
}

function findVideoEventFile ($Event, $ext="*") {
  $dir = $Event->Path();
  # Path() is '' when the event's path can't be built; every lookup below would be in /.
  if ($dir === '') return '';
  $eventDefaultVideo = to_string($Event->DefaultVideo());
  $path = '';
  if ($eventDefaultVideo !== '' &&
    !str_ends_with($eventDefaultVideo, '.m3u8') &&
    ($ext === "*" || str_ends_with(strtolower($eventDefaultVideo), '.' . $ext))) {
      $path = $dir.'/'.$eventDefaultVideo;
  }
  if (!is_file($path)) $path = ''; # So we don't return a reference to a non-existent file.

  if ($path === '') {
    # By default, we search for files with any extension, such as mp4, mkv, or webm.
    # Look for the final renamed first, then incomplete.
    # Incomplete files may exist as either incomplete.<container> or incomplete.<codec>.<container>.
    $candidates = glob($dir.'/'.$Event->Id().'-video.*.'.$ext);
    if (!$candidates) $candidates = glob($dir.'/incomplete.'.$ext);
    if (!$candidates) $candidates = glob($dir.'/incomplete.*.'.$ext);
    if ($candidates) {
      $path = $candidates[0];
    }
  }
  return $path;
}

# Builds the dnsmasq configuration text from the posted config[] array.
# Returns false when a directive or value could run a program, include another file or start a new line.
function dnsmasqConfText($config) {
  if (!is_array($config)) return false;
  $denied = [
    'dhcp-script', 'conf-script', 'dumpfile', 'dhcp-luascript', 'conf-file', 'conf-dir', 'servers-file', 'addn-hosts',
    'hostsdir', 'dhcp-hostsfile', 'dhcp-optsfile', 'dhcp-hostsdir', 'dhcp-optsdir', 'dhcp-leasefile',
    'user', 'group', 'pid-file', 'log-facility', 'tftp-root',
  ];
  $unsafe = function($text): int|false { return preg_match('/[\r\n\0]/', (string)$text); };
  foreach ($config as $name=>$value) {
    # D: without it $ also matches before a final newline, and "dhcp-script\n" is not in $denied.
    if (!preg_match('/^[a-z0-9-]+$/D', (string)$name) or in_array($name, $denied)) return false;
    if (is_array($value)) {
      foreach ($value as $k=>$v) {
        if ($unsafe($k) or (is_array($v) ? true : $unsafe($v))) return false;
      }
    } else if ($unsafe($value)) {
      return false;
    }
  }
  $conf = '';
  foreach ($config as $name=>$value) {
    if ($name == 'dhcp-host') {
      foreach ($value as $mac=>$ip) {
        $conf .= $name.'='.$mac.','.$ip.PHP_EOL;
      }
    } else if ($name == 'dhcp-option') {
      foreach ($value as $option_name=>$option_value) {
        $conf .= $name.'='.$option_name.','.$option_value.PHP_EOL;
      }
    } else if (
        ($name == 'bind-interfaces')
        or
        ($name == 'dhcp-authoritative')
        ) {
      if ($value=='yes') {
        $conf .= $name.PHP_EOL;
      }
    } else if ($name == 'dhcp-range') {
      $conf .= $name.'='.$value['min'].','.$value['max'].','.$value['expires'].PHP_EOL;
    } else {
      if (is_array($value)) {
        foreach ($value as $v) {
        }
      } else if ($value === '') {
        # an option without a value, e.g. no-resolv
        $conf .= $name.PHP_EOL;
      } else {
        $conf .= $name.'='.$value.PHP_EOL;
      }
    }
  }
  return $conf;
}

function installedSkins(): array {
  return array_map('basename', glob('skins/*', GLOB_ONLYDIR) ?: array());
}

// The names in a ZM_SKINS_ENABLED value, which are separated by commas.
function skinNames(string $list): array {
  return array_filter(array_map('trim', explode(',', $list)), 'strlen');
}

// Why $list can't be saved as ZM_SKINS_ENABLED next to the default skin $default, or ''.
// A misspelt name would leave that skin off without a word.
function skinsEnabledError(string $list, string $default): string {
  $names = skinNames($list);
  if (!$names) return '';
  $unknown = array_diff($names, installedSkins());
  if ($unknown) return 'these skins are not installed: '.implode(', ', $unknown);
  if (!in_array($default, $names, true)) return 'it leaves out the default skin. Keep '.$default.' in the list until ZM_SKIN_DEFAULT is changed';
  return '';
}

// The skins a visitor can use: the installed ones that ZM_SKINS_ENABLED names, or all of them
// when it is empty. A list that names no installed skin gives classic, so a typing mistake
// can't lock everyone out. ZM_FORCE_SKIN_DEFAULT is set by the system owner in a file and wins
// over the list.
function enabledSkins(): array {
  $installed = installedSkins();
  if (defined('ZM_FORCE_SKIN_DEFAULT') and in_array(ZM_FORCE_SKIN_DEFAULT, $installed, true)) {
    return array(ZM_FORCE_SKIN_DEFAULT);
  }
  $names = skinNames(defined('ZM_SKINS_ENABLED') ? ZM_SKINS_ENABLED : '');
  if (!$names) return $installed;
  $enabled = array_values(array_intersect($installed, $names));
  if ($enabled) return $enabled;
  return in_array('classic', $installed, true) ? array('classic') : $installed;
}

// ZM_SKIN_DEFAULT, or another enabled skin when that one is not enabled: classic if it can be.
function defaultSkin(): string {
  $skins = enabledSkins();
  foreach (array(defined('ZM_SKIN_DEFAULT') ? ZM_SKIN_DEFAULT : '', 'classic') as $name) {
    if (in_array($name, $skins, true)) return $name;
  }
  return $skins[0];
}

function getSkinCssMap(?string $skinsPath = null, ?string $forcedCss = null): array {
  $skinsPath ??= defined('ZM_PATH_WEB') ? ZM_PATH_WEB . '/skins' : 'skins';
  $map = array();

  if (!is_dir($skinsPath)) {
    return $map;
  }

  foreach (scandir($skinsPath) as $skin) {
    if ($skin === '.' || $skin === '..' || !is_dir($skinsPath . '/' . $skin)) {
      continue;
    }
    if ($forcedCss !== null) {
      $map[$skin] = array($forcedCss);
      continue;
    }
    $cssPath = $skinsPath . '/' . $skin . '/css';
    $styles = array();
    if (is_dir($cssPath)) {
      foreach (scandir($cssPath) as $style) {
        if ($style !== '.' && $style !== '..' && is_dir($cssPath . '/' . $style)) {
          $styles[] = $style;
        }
      }
    }
    $map[$skin] = $styles;
  }
  return $map;
}
?>
