<?php
//
// ZoneMinder web ONVIF probe view file, $Date: 2014-07-05 $, $Revision: 1 $
// Copyright (C) Jan M. Hochstein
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

if (!canEdit('Monitors')) {
  $view = 'error';
  return;
}

// Compatibility shim: get_networks() was added to functions.php in a later
// release. Older installations need this fallback so the page renders.
if (!function_exists('get_networks')) {
  function get_networks() {
    // Minimal stub: no interface list available on this ZM version.
    // The manual ONVIF URL entry below works without interface selection.
    return array('default' => '');
  }
}

$cameras = array();
$cameras[0] = translate('ChooseDetectedCamera');

$profiles = array();
$profiles[0] = translate('ChooseDetectedProfile');

// $log_cmd is $cmd as it may be logged: with the camera password replaced.
function execONVIF($cmd, $log_cmd = null) {
  $shell_command = escapeshellarg(ZM_PATH_BIN . '/zmonvif-probe.pl') . ' ' . $cmd;

  exec($shell_command, $output, $status);

  if ($status) {
    $html_output = implode('<br/>', $output);
    $log_command = ($log_cmd === null) ? $shell_command : escapeshellarg(ZM_PATH_BIN . '/zmonvif-probe.pl') . ' ' . $log_cmd;
    ZM\Error("Unable to probe network cameras, status is '$status'. Output was:
        $html_output
        Please run the following command from a command line for more information:
        $log_command"
        );
  } else {
    ZM\Debug('Results from probe: '.implode('<br/>', $output));
  }

  return $output;
}

function probeCameras($localIp) {
  $cameras = array();
  $lines = @execONVIF('probe 1.1,1.2'.((isset($_REQUEST['interface']) and is_string($_REQUEST['interface'])) ? ' '.escapeshellarg($_REQUEST['interface']) : '' ));
  if ($lines) {
    foreach ($lines as $line) {
      $line = rtrim($line);
      if (preg_match('|^(.+),(.+),\s\((.*)\)$|', $line, $matches)) {
        $device_ep = $matches[1];
        $soapversion = trim($matches[2]);
        $camera = array(
            'model'   => 'Unknown ONVIF Camera',
            'monitor' => array(
              'Function' => 'Monitor',
              'Type'     => 'Ffmpeg',
              'Host'     => $device_ep,
              'SOAP'     => $soapversion,
              'ConfigURL' => $device_ep,
              'ConfigOptions' => 'SOAP' . $soapversion,
              'Notes'     =>  '',
              ),
            );
        foreach ( preg_split('|,\s*|', $matches[3]) as $attr_val ) {
          if ( preg_match('|(.+)=\'(.*)\'|', $attr_val, $tokens) ) {
            // Scope values are URI encoded in the WS-Discovery reply (AXIS%20M1065-L).
            $tokens[2] = rawurldecode($tokens[2]);
            if ( $tokens[1] == 'hardware' ) {
              $camera['model'] = $tokens[2];
            } else if ( $tokens[1] == 'name' ) {
              $camera['monitor']['Name'] = $tokens[2];
            } else if ( $tokens[1] == 'type' ) {
            } else if ( $tokens[1] == 'location' or $tokens[1] == 'location/city' or $tokens[1] == 'location/country' ) {
              $camera['monitor']['Notes'] .= $tokens[1].'='.$tokens[2]."\n";
              // $camera['location'] = $tokens[2];
            } else {
              ZM\Debug('Unknown token '.$tokens[1].' = '.$tokens[2]);
            }
          }
        } // end foreach token
        $cameras[] = $camera;
      }
    } // end foreach line
  } // end if results from execOnvif
  return $cameras;
} // end function probeCameras

// Detected cameras by host, the numbers in an address by value: 192.168.1.9 before 192.168.1.10.
function compareCameraHosts($a, $b) {
  return strnatcasecmp(parse_url($a['monitor']['Host'], PHP_URL_HOST) ?: '', parse_url($b['monitor']['Host'], PHP_URL_HOST) ?: '');
}

function probeProfiles($device_ep, $soapversion, $username, $password) {
  $profiles = array();
  $seen = array();
  $args = 'profiles '.escapeshellarg($device_ep).' '.escapeshellarg($soapversion).' '.escapeshellarg($username).' ';
  if ($lines = @execONVIF($args.escapeshellarg($password), $args.escapeshellarg('<password>'))) {
    foreach ($lines as $line) {
      $line = rtrim( $line );

      if ( preg_match('|^([^,]+),\s*(.+?),\s*([^,]+),\s*(\d+),\s*(\d+),\s*(\d+),\s*([^,]+),\s*(.+)\s*$|', $line, $matches) ) {
        $stream_uri = $matches[8];
        // add user@pass to URI
        if ( preg_match('|^(\S+://)(.+)$|', $stream_uri, $tokens) ) {
          // The password could contain a slash(/) or other special
          // characters; so, it must be URL encoded, when it gets
          // stored in a monitor's configuration.  However, the rest
          // of the stream_uri (Path) should *not* be stored URL encoded
          // in the monitor's configuration.
          // When Path is POSTed, the entire stream_uri value will be
          // URL encoded, which is quite appropriate; on the receiving
          // end, the entire value of the Path attribute will be URL
          // decoded, which is also quite appropriate.  However, that
          // also applies to the password sub-field of the Path
          // attribute (and the user name).  So, we must double encode both.
          // rawurlencode, not urlencode: a space would become a + that ffmpeg keeps literally.
          // Without credentials there is no userinfo at all: rtsp://:@host is not a valid URL.
          $userinfo = '';
          // The camera chose this URI. Only send the credentials to the host that
          // was probed, over a scheme that uses them, never to another host.
          $uri_host = parse_url($stream_uri, PHP_URL_HOST);
          $probe_host = parse_url($device_ep, PHP_URL_HOST);
          $send_credentials = in_array(strtolower($tokens[1]), array('rtsp://', 'rtsps://', 'http://', 'https://'))
            && is_string($uri_host) && is_string($probe_host) && strcasecmp($uri_host, $probe_host) == 0;
          if ($send_credentials && ((string)$username !== '' || (string)$password !== '')) {
            $userinfo = rawurlencode(rawurlencode((string)$username)).':'.rawurlencode(rawurlencode((string)$password)).'@';
          }
          $stream_uri = $tokens[1].$userinfo.$tokens[2];
        }
        ZM\Debug(print_r($matches, true));

        $profile = array(  # 'monitor' part of camera
            'Type'        => 'Ffmpeg',
            'Width'       => $matches[4],
            'Height'      => $matches[5],
            'MaxFPS'      => $matches[6],
            'Path'        => $stream_uri,
            // local-only:
            'Profile'     => $matches[1],
            'Name'        => $matches[2],
            'Encoding'    => $matches[3],
            'Transport'	  => $matches[7],
            );
        // The probe tries RTP_unicast and RTP-Unicast (and the multicast pair);
        // a camera that answers to both would be listed twice.
        $key = $profile['Profile'].'|'.$profile['Path'].'|'.(stripos($profile['Transport'], 'multicast') !== false ? 'm' : 'u');
        if (isset($seen[$key])) continue;
        $seen[$key] = true;
        $profiles[] = $profile;
      } else {
        ZM\Debug("Line did not match preg: $line");
      }
    } // end foreach line
  } // end if results from execONVIF
  return $profiles;
} // end function probeProfiles

//==== STEP 1 ============================================================

$focusWindow = true;

xhtmlHeaders(__FILE__, translate('MonitorProbe'));
getBodyTopHTML();
echo getNavBarHTML();
?>
  <div id="page">
<?php
if (!isset($_REQUEST['step']) || ($_REQUEST['step'] == '1')) {
  $monitors = array();
  foreach ( dbFetchAll("SELECT Id, Name, Host FROM Monitors WHERE Type='Remote' AND Deleted=false ORDER BY Host") as $monitor ) {
    if ( preg_match('/^(.+)@(.+)$/', $monitor['Host'], $matches) ) {
      //echo "1: ".$matches[2]." = ".gethostbyname($matches[2])."<br/>";
      $monitors[gethostbyname($matches[2])] = $monitor;
    } else {
      //echo "2: ".$monitor['Host']." = ".gethostbyname($monitor['Host'])."<br/>";
      $monitors[gethostbyname($monitor['Host'])] = $monitor;
    }
  }

  $monitors = dbFetchAll('SELECT Path FROM Monitors WHERE Deleted=false');
  $monitorHosts = [];
  if ($monitors) {
    foreach ($monitors as $monitor) {
      $_host = parse_url($monitor['Path'], PHP_URL_HOST);
      if ($_host) {
        $monitorHosts[] = $_host;
      }
    }
  }
  $monitorHosts = array_unique($monitorHosts);

  $detcameras = probeCameras('');
  usort($detcameras, 'compareCameraHosts');
  foreach ($detcameras as $camera) {
    $host = parse_url($camera['monitor']['Host'], PHP_URL_HOST);
    $sourceDesc = base64_encode(json_encode($camera['monitor']));
    $sourceString = htmlspecialchars($camera['model'].' @ '.$host.' using version '.$camera['monitor']['SOAP']);

    if ($host && in_array($host, $monitorHosts, true)) {
      $cameras[$sourceDesc] = ['Name'=> $sourceString, 'class'=> 'monitor-added'];
    } else {
      $cameras[$sourceDesc] = $sourceString;
    }
  }

  if (count($cameras) <= 1)
    $cameras[0] = translate('NoDetectedCameras');
?>
    <h2><?php echo translate('MonitorProbe') ?></h2>
    <div id="content">
      <form name="contentForm" id="contentForm" method="post" action="?">
        <input type="hidden" name="view" value="none"/>
        <input type="hidden" name="mid" value="<?php echo validNum($_REQUEST['mid']) ?>"/>
        <input type="hidden" name="step" value=""/>
        <p>
          <?php echo translate('OnvifProbeIntro') ?>
        </p>
        <p><label for="interface"><?php echo translate('Interface') ?></label>
<?php
  $interfaces = get_networks();
  $default_interface = isset($interfaces['default']) ? $interfaces['default'] : '';
  unset($interfaces['default']);

  echo htmlSelect('interface', $interfaces,
    (isset($_REQUEST['interface']) ? $_REQUEST['interface'] : $default_interface),
    array('id'=>'interface', 'data-on-change-this'=>'changeInterface', 'class'=>'chosen') );
?>
        </p>
        <div id="DetectedCameras">
          <p>
            <label for="probe"><?php echo translate('DetectedCameras') ?></label>
            <?php echo htmlSelect('probe', $cameras, null, array('data-on-change-this'=>'configureButtons', 'class'=>'chosen')); ?>
          </p>
          <p><?php echo translate('OnvifManualOr') ?></p>
          <p>
            <label for="manual_url"><?php echo translate('OnvifManualLabel') ?></label>
            <input type="text" name="manual_url" id="manual_url"
                   placeholder="<?php echo translate('OnvifManualPlaceholder') ?>"
                   value="<?php echo (isset($_REQUEST['manual_url']) and is_string($_REQUEST['manual_url'])) ? htmlspecialchars($_REQUEST['manual_url']) : '' ?>"
                   data-on-change-this="configureButtons"
                   data-on-input-this="configureButtons"
                   oninput="(function(el){var nb=el.form.elements.namedItem('nextBtn');if(nb)nb.disabled=el.value.trim().length===0;})(this)"
                   onchange="(function(el){var nb=el.form.elements.namedItem('nextBtn');if(nb)nb.disabled=el.value.trim().length===0;})(this)"
                   style="width: 40ch"/>
          </p>
          <p>
            <?php echo translate('OnvifCredentialsIntro') ?>
          </p>
          <p>
            <label for="Username"><?php echo translate('Username') ?></label>
            <input type="text" id="Username" name="Username" data-on-change-this="configureButtons"/>
          </p>
          <p>
            <label for="Password"><?php echo translate('Password') ?></label>
            <input type="password" name="Password" id="Password" data-on-change-this="configureButtons"/>
            <span class="material-icons md-18" data-on-click-this="toggle_password_visibility" data-password-input="Password">visibility</span>
          </p>
        </div>
        <div id="contentButtons">
          <button type="button" data-on-click="backWindow"><?php echo translate('Cancel') ?></button>
          <button type="button" name="nextBtn" data-on-click-this="gotoStep2"
            <?php echo (empty($_REQUEST['manual_url']) ? 'disabled="disabled"' : '') ?>><?php echo translate('Next') ?></button>
        </div>
      </form>
    </div>
  </div>
<?php

//==== STEP 2 ============================================================
} else if ($_REQUEST['step'] == '2') {
  if (empty($_REQUEST['probe'])) 
    ZM\Fatal('No probe passed in request. Please go back and try again.');
    
  $probe = json_decode(base64_decode($_REQUEST['probe']));
  ZM\Debug(print_r(ZM\redactForLog(json_decode(json_encode($probe), true)), true));
  foreach ($probe as $name=>$value) {
    if (isset($value)) {
      $monitor[$name] = $value;
    }
  }
  $camera['monitor'] = $monitor;

  //print $monitor['Host'].", ".$_REQUEST['username'].", ".$_REQUEST['password']."<br/>";

  $detprofiles = probeProfiles($monitor['Host'], $monitor['SOAP'], $_REQUEST['Username'], $_REQUEST['Password']);
  foreach ($detprofiles as $profile) {
    $monitor = $camera['monitor'];

    $sourceString = "{$profile['Name']} : {$profile['Encoding']}" .
      " ({$profile['Width']}x{$profile['Height']} @ {$profile['MaxFPS']}fps {$profile['Transport']})";
    // copy technical details
    $monitor['Width']  = $profile['Width'];
    $monitor['Height'] = $profile['Height'];
    // The ONVIF schema says RTP-Unicast, the Media WSDL text says RTP_unicast.
    if ( strcasecmp($profile['Transport'], 'RTP-Multicast') == 0 or strcasecmp($profile['Transport'], 'RTP_Multicast') == 0 ) {
	    $monitor['Method'] = 'rtpMulti';
    } else if ( strcasecmp($profile['Transport'], 'RTP-Unicast') == 0 or strcasecmp($profile['Transport'], 'RTP_Unicast') == 0 ) {
	    $monitor['Method'] = 'rtpUni';
    } else {
	    $monitor['Method'] = 'rtpRtsp';
    }
    // The maxfps fields do not work for ip streams. Can re-enable if that is fixed.
    //       $monitor['MaxFPS'] = $profile['MaxFPS'];
    //       $monitor['AlarmMaxFPS'] = $profile['AlarmMaxFPS'];
    $monitor['Path'] = $profile['Path'];
    $monitor['ControlDevice'] = $profile['Profile']; # Netcat needs this for ProfileToken
    $sourceDesc = base64_encode(json_encode($monitor));
    $profiles[$sourceDesc] = $sourceString;
  }

  if (count($profiles) <= 1)
    $profiles[0] = translate('NoDetectedProfiles');
?>
    <div id="header">
      <h2><?php echo translate('ProfileProbe') ?></h2>
    </div>
    <div id="content">
      <form name="contentForm" id="contentForm" method="post" action="?">
        <input type="hidden" name="view" value="none"/>
        <input type="hidden" name="mid" value="<?php echo validNum($_REQUEST['mid']) ?>"/>
        <input type="hidden" name="step"/>
        <p>
          <?php echo translate('ProfileProbeIntro') ?>
        </p>
        <p>
          <label for="probe"><?php echo translate('DetectedProfiles') ?></label>
          <?php echo htmlSelect('probe', $profiles, null, array('data-on-change-this'=>'configureButtons', 'class'=>'chosen')); ?>
        </p>
        <div id="contentButtons">
          <button type="button" name="prevBtn" data-on-click-this="gotoStep1"><?php echo translate('Prev') ?></button>
          <button type="button" data-on-click="closeWindow"><?php echo translate('Cancel') ?></button>
          <button type="button" name="saveBtn" data-on-click-this="submitCamera" disabled="disabled"><?php echo translate('Save') ?></button>
        </div>
      </form>
    </div>
  </div>
<?php
} // end if step 1 or 2
?>
<?php xhtmlFooter() ?>
