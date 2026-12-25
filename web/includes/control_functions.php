<?php

require_once('logger.php');

// In a multi-server setup only the server that records a monitor can drive its
// camera: zmcontrol.pl runs there. When that is another server, returns the URL
// that hands it this same control request, or null to handle it here. The other
// server checks the permissions and builds the command itself. A request that
// was forwarded once is handled where it lands, so two servers that disagree
// about the monitor's server don't pass it back and forth.
function remoteControlUrl($monitor, $request) {
  if ( !defined('ZM_SERVER_ID') or !ZM_SERVER_ID ) return null;
  if ( !$monitor->ServerId() or ($monitor->ServerId() == ZM_SERVER_ID) ) return null;
  if ( !empty($request['forwarded']) ) return null;

  $server = $monitor->Server();
  if ( !$server->Id() ) return null;

  // Forward only the known control parameters, rebuilt as a fresh request. An
  // allowlist rather than a denylist, so nothing else the caller sent -- the
  // credentials this request came with (the other server learns who is asking
  // from the auth relay below), a stray key, a value PHP folded in from a
  // cookie -- rides along to the other server.
  $params = array('view'=>'request', 'request'=>'control');
  foreach ( array('id', 'control', 'xge', 'yge', 'x', 'y', 'scale', 'preset', 'newLabel', 'action', 'aid', 'response') as $name ) {
    if ( isset($request[$name]) ) $params[$name] = $request[$name];
  }
  $params['forwarded'] = 1;
  $url = $server->UrlToIndex().'?'.http_build_query($params);
  $auth_relay = get_auth_relay();
  if ( $auth_relay ) $url .= '&'.$auth_relay;
  return $url;
}

// Sends a control request to the server that records the monitor and returns
// its reply, or false when that server can't be reached or answers with an
// error status. A control click is interactive, so cap the wait rather than
// letting an unreachable server hang the request for default_socket_timeout.
function forwardControlRequest($url) {
  $context = stream_context_create(array(
    'ssl'=>array('verify_peer'=>false, 'verify_peer_name'=>false),
    'http'=>array('timeout'=>15, 'ignore_errors'=>true),
  ));
  // $http_response_header is deprecated since PHP 8.5, so read the status line from the stream.
  $fp = @fopen($url, 'r', false, $context);
  $reply = $fp ? stream_get_contents($fp) : false;
  if ( $reply === false ) {
    if ( $fp ) fclose($fp);
    ZM\Error('Could not forward the control request to '.strtok($url, '?'));
    return false;
  }
  $meta = stream_get_meta_data($fp);
  fclose($fp);
  $status = isset($meta['wrapper_data'][0]) ? $meta['wrapper_data'][0] : null;
  // ignore_errors=true returns the body even on a 4xx/5xx; treat anything but a
  // 2xx (e.g. a login redirect's HTML when the auth relay was rejected) as a
  // failure rather than relaying it to the browser as a control reply.
  if ( is_string($status) && !preg_match('#^HTTP/\S+\s+2\d\d#', $status) ) {
    ZM\Error('Control request to '.strtok($url, '?').' answered '.$status);
    return false;
  }
  return $reply;
}

function buildControlCommand($monitor) {
  $ctrlCommand = '';
  $control = $monitor->Control();

  // control names the control module method zmcontrol calls, and the options are parsed back
  // out of this string by spaces, so refuse anything that is not a plain method name.
  // refs GHSA-qcm7-vq92-f86f
  if ( !isset($_REQUEST['control']) or !preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $_REQUEST['control']) ) {
    ZM\Warning('Invalid control command');
    return '';
  }

  if ( isset($_REQUEST['xge']) || isset($_REQUEST['yge']) ) {
    $slow = 0.9; // Threshold for slow speed/timeouts
    $turbo = 0.9; // Threshold for turbo speed
    $speed = 0;
    $xFactor = empty($_REQUEST['xge'])?0:$_REQUEST['xge']/100;
    $yFactor = empty($_REQUEST['yge'])?0:$_REQUEST['yge']/100;

    if ( preg_match('/^([a-z]+)([A-Z][a-z]+)([A-Za-z]+)+$/', $_REQUEST['control'], $matches) ) {
      $command = $matches[1];
      $mode = $matches[2];
      $dirn = $matches[3];

      switch ($command) {
      case 'focus' :
        if ($control->HasFocusSpeed()) {
          $speed = intval(round($control->MinFocusSpeed()+(($control->MaxFocusSpeed()-$control->MinFocusSpeed())*$yFactor)));
          $ctrlCommand .= ' --speed='.$speed;
        }
        switch ($mode) {
          case 'Abs' :
          case 'Rel' :
            $step = intval(round($control->MinFocusStep()+(($control->MaxFocusStep()-$control->MinFocusStep())*$yFactor)));
            $ctrlCommand .= ' --step='.$step;
            break;
          case 'Con' :
            if ( $monitor->AutoStopTimeout() ) {
              $slowSpeed = intval(round($control->MinFocusSpeed()+(($control->MaxFocusSpeed()-$control->MinFocusSpeed())*$slow)));
              if ( !$control->HasFocusSpeed() || $speed < $slowSpeed ) $ctrlCommand .= ' --autostop';
            }
            break;
         }
        break;
      case 'zoom' :
        if ($control->HasZoomSpeed()) {
          $speed = intval(round($control->MinZoomSpeed()+(($control->MaxZoomSpeed()-$control->MinZoomSpeed())*$yFactor)));
          $ctrlCommand .= ' --speed='.$speed;
        }
        switch ($mode) {
        case 'Abs' :
        case 'Rel' :
          $step = intval(round($control->MinZoomStep()+(($control->MaxZoomStep()-$control->MinZoomStep())*$yFactor)));
          $ctrlCommand .= ' --step='.$step;
          break;
        case 'Con' :
          if ( $monitor->AutoStopTimeout() ) {
            $slowSpeed = intval(round($control->MinZoomSpeed()+(($control->MaxZoomSpeed()-$control->MinZoomSpeed())*$slow)));
            if ( !$control->HasZoomSpeed() || $speed < $slowSpeed ) $ctrlCommand .= ' --autostop';
          }
          break;
        }
        break;
      case 'iris' :
        if ($control->HasIrisSpeed()) {
          $speed = intval(round($control->MinIrisSpeed()+(($control->MaxIrisSpeed()-$control->MinIrisSpeed())*$yFactor)));
          $ctrlCommand .= ' --speed='.$speed;
        }
        switch ($mode) {
        case 'Abs' :
        case 'Rel' :
          $step = intval(round($control->MinIrisStep()+(($control->MaxIrisStep()-$control->MinIrisStep())*$yFactor)));
          $ctrlCommand .= ' --step='.$step;
          break;
        }
        break;
      case 'white' :
        if ($control->HasWhiteSpeed()) {
          $speed = intval(round($control->MinWhiteSpeed()+(($control->MaxWhiteSpeed()-$control->MinWhiteSpeed())*$yFactor)));
          $ctrlCommand .= ' --speed='.$speed;
        }
        switch ($mode) {
        case 'Abs' :
        case 'Rel' :
          $step = intval(round($control->MinWhiteStep()+(($control->MaxWhiteStep()-$control->MinWhiteStep())*$yFactor)));
          $ctrlCommand .= ' --step='.$step;
          break;
        }
        break;
      case 'gain' :
        if ($control->HasGainSpeed()) {
          $speed = intval(round($control->MinGainSpeed()+(($control->MaxGainSpeed()-$control->MinGainSpeed())*$yFactor)));
          $ctrlCommand .= ' --speed='.$speed;
        }
        switch ($mode) {
        case 'Abs' :
        case 'Rel' :
          $step = intval(round($control->MinGainStep()+(($control->MaxGainStep()-$control->MinGainStep())*$yFactor)));
          $ctrlCommand .= ' --step='.$step;
          break;
        }
        break;
      case 'move' :
        if ( $monitor->Orientation() != 'ROTATE_0' ) {
          $conversions = array(
            'ROTATE_90' => array(
              'Up' => 'Left',
              'Down' => 'Right',
              'Left' => 'Down',
              'Right' => 'Up',
              'UpLeft' => 'DownLeft',
              'UpRight' => 'UpLeft',
              'DownLeft' => 'DownRight',
              'DownRight' => 'UpRight',
            ),
            'ROTATE_180' => array(
              'Up' => 'Down',
              'Down' => 'Up',
              'Left' => 'Right',
              'Right' => 'Left',
              'UpLeft' => 'DownRight',
              'UpRight' => 'DownLeft',
              'DownLeft' => 'UpRight',
              'DownRight' => 'UpLeft',
            ),
            'ROTATE_270' => array(
              'Up' => 'Right',
              'Down' => 'Left',
              'Left' => 'Up',
              'Right' => 'Down',
              'UpLeft' => 'UpRight',
              'UpRight' => 'DownRight',
              'DownLeft' => 'UpLeft',
              'DownRight' => 'DownLeft',
            ),
            'FLIP_HORI' => array(
              'Up' => 'Up',
              'Down' => 'Down',
              'Left' => 'Right',
              'Right' => 'Left',
              'UpLeft' => 'UpRight',
              'UpRight' => 'UpLeft',
              'DownLeft' => 'DownRight',
              'DownRight' => 'DownLeft',
            ),
            'FLIP_VERT' => array(
              'Up' => 'Down',
              'Down' => 'Up',
              'Left' => 'Left',
              'Right' => 'Right',
              'UpLeft' => 'DownLeft',
              'UpRight' => 'DownRight',
              'DownLeft' => 'UpLeft',
              'DownRight' => 'UpRight',
            ),
          );
          // Only direction names are in the table; a stop command is left as it is.
          if ( isset($conversions[$monitor->Orientation()][$dirn]) ) {
            $new_dirn = $conversions[$monitor->Orientation()][$dirn];
            $_REQUEST['control'] = preg_replace( "/$dirn\$/", "$new_dirn", $_REQUEST['control'] );
            $dirn = $new_dirn;
          }
        }

        if ( $control->HasPanSpeed() && $xFactor ) {
          if ( $control->HasTurboPan() ) {
            if ( $xFactor >= $turbo ) {
              $panSpeed = $control->TurboPanSpeed();
            } else {
              $panSpeed = intval(round($control->MinPanSpeed()+(($control->MaxPanSpeed()-$control->MinPanSpeed())*($xFactor/$turbo))));
            }
          } else {
            $panSpeed = intval(round($control->MinPanSpeed()+(($control->MaxPanSpeed()-$control->MinPanSpeed())*$xFactor)));
          }
          $ctrlCommand .= ' --panspeed='.$panSpeed;
        }
        if ( $control->HasTiltSpeed() && $yFactor ) {
          if ( $control->HasTurboTilt() ) {
            if ( $yFactor >= $turbo ) {
              $tiltSpeed = $control->TurboTiltSpeed();
            } else {
              $tiltSpeed = intval(round($control->MinTiltSpeed()+(($control->MaxTiltSpeed()-$control->MinTiltSpeed())*($yFactor/$turbo))));
            }
          } else {
            $tiltSpeed = intval(round($control->MinTiltSpeed()+(($control->MaxTiltSpeed()-$control->MinTiltSpeed())*$yFactor)));
          }
          $ctrlCommand .= ' --tiltspeed='.$tiltSpeed;
        }
        switch( $mode ) {
        case 'Rel' :
        case 'Abs' :
          if ( preg_match( '/(Left|Right)$/', $dirn ) ) {
            $panStep = intval(round($control->MinPanStep()+(($control->MaxPanStep()-$control->MinPanStep())*$xFactor)));
            $ctrlCommand .= ' --panstep='.$panStep;
          }
          if ( preg_match( '/^(Up|Down)/', $dirn ) ) {
            $tiltStep = intval(round($control->MinTiltStep()+(($control->MaxTiltStep()-$control->MinTiltStep())*$yFactor)));
            $ctrlCommand .= ' --tiltstep='.$tiltStep;
          }
          break;
        case 'Con' :
          if ( $monitor->AutoStopTimeout() ) {
            $slowPanSpeed = intval(round($control->MinPanSpeed()+(($control->MaxPanSpeed()-$control->MinPanSpeed())*$slow)));
            $slowTiltSpeed = intval(round($control->MinTiltSpeed()+(($control->MaxTiltSpeed()-$control->MinTiltSpeed())*$slow)));
            if ( (!isset($panSpeed) || ($panSpeed < $slowPanSpeed)) && (!isset($tiltSpeed) || ($tiltSpeed < $slowTiltSpeed)) ) {
              $ctrlCommand .= ' --autostop';
            }
          }
          break;
        }
      }
    } else {
      ZM\Error('Invalid control parameter: ' . $_REQUEST['control'] );
    }
  } elseif ( isset($_REQUEST['x']) && isset($_REQUEST['y']) ) {
    if ( $_REQUEST['control'] == 'moveMap' ) {
      $x = deScale( intval($_REQUEST['x']), $_REQUEST['scale'] );
      $y = deScale( intval($_REQUEST['y']), $_REQUEST['scale'] );
      switch ( $monitor->Orientation() ) {
      case 'ROTATE_0' :
      case 'ROTATE_180' :
      case 'FLIP_HORI' :
      case 'FLIP_VERT' :
        $width = $monitor->Width();
        $height = $monitor->Height();
        break;
      case 'ROTATE_90' :
      case 'ROTATE_270' :
        $width = $monitor->Height();
        $height = $monitor->Width();
        break;
      }
      switch ( $monitor->Orientation() ) {
      case 'ROTATE_90' :
        $tempY = $y;
        $y = $width - $x;
        $x = $tempY;
        break;
      case 'ROTATE_180' :
        $x = $width - $x;
        $y = $height - $y;
        break;
      case 'ROTATE_270' :
        $tempX = $x;
        $x = $height - $y;
        $y = $tempX;
        break;
      case 'FLIP_HORI' :
        $x = $width - $x;
        break;
      case 'FLIP_VERT' :
        $y = $height - $y;
        break;
      }
      //$ctrlCommand .= " --xcoord=$x --ycoord=$y --width=$width --height=$height";
      $ctrlCommand .= " --xcoord=$x --ycoord=$y";
    } elseif ( $_REQUEST['control'] == 'movePseudoMap' ) {
      $x = deScale( intval($_REQUEST['x']), $_REQUEST['scale'] );
      $y = deScale( intval($_REQUEST['y']), $_REQUEST['scale'] );

      $halfWidth = $monitor->ViewWidth() / 2;
      $halfHeight = $monitor->ViewHeight() / 2;
      if ( !$halfWidth or !$halfHeight ) {
        ZM\Error('Cannot map a click on a monitor with no width or height');
        return '';
      }
      $xFactor = ($x - $halfWidth)/$halfWidth;
      $yFactor = ($y - $halfHeight)/$halfHeight;

      switch ( $monitor->Orientation() ) {
      case 'ROTATE_90' :
        $tempYFactor = $yFactor;
        $yFactor = -$xFactor;
        $xFactor = $tempYFactor;
        break;
      case 'ROTATE_180' :
        $xFactor = -$xFactor;
        $yFactor = -$yFactor;
        break;
      case 'ROTATE_270' :
        $tempXFactor = $xFactor;
        $xFactor = -$yFactor;
        $yFactor = $tempXFactor;
        break;
      case 'FLIP_HORI' :
        $xFactor = -$xFactor;
        break;
      case 'FLIP_VERT' :
        $yFactor = -$yFactor;
        break;
      }

      $turbo = 0.9; // Threshold for turbo speed
      $blind = 0.1; // Threshold for blind spot

      $panControl = '';
      $tiltControl = '';
      if ( $xFactor > $blind ) {
        $panControl = 'Right';
      } elseif ( $xFactor < -$blind ) {
        $panControl = 'Left';
      }
      if ( $yFactor > $blind ) {
        $tiltControl = 'Down';
      } elseif ( $yFactor < -$blind ) {
        $tiltControl = 'Up';
      }

      $dirn = $tiltControl.$panControl;
      if ( !$dirn ) {
        // No command, probably in blind spot in middle
        $_REQUEST['control'] = 'null';
        return( false );
      } else {
        $_REQUEST['control'] = 'moveRel'.$dirn;
        $xFactor = abs($xFactor);
        $yFactor = abs($yFactor);

        if ( $control->HasPanSpeed() && $xFactor ) {
          if ( $control->HasTurboPan() ) {
            if ( $xFactor >= $turbo ) {
              $panSpeed = $control->TurboPanSpeed();
            } else {
              $panSpeed = intval(round($control->MinPanSpeed()+(($control->MaxPanSpeed()-$control->MinPanSpeed())*($xFactor/$turbo))));
            }
          } else {
            $panSpeed = intval(round($control->MinPanSpeed()+(($control->MaxPanSpeed()-$control->MinPanSpeed())*$xFactor)));
          }
        }
        if ( $control->HasTiltSpeed() && $yFactor ) {
          if ( $control->HasTurboTilt() ) {
            if ( $yFactor >= $turbo ) {
              $tiltSpeed = $control->TurboTiltSpeed();
            } else {
              $tiltSpeed = intval(round($control->MinTiltSpeed()+(($control->MaxTiltSpeed()-$control->MinTiltSpeed())*($yFactor/$turbo))));
            }
          } else {
            $tiltSpeed = intval(round($control->MinTiltSpeed()+(($control->MaxTiltSpeed()-$control->MinTiltSpeed())*$yFactor)));
          }
        }
        if ( preg_match( '/(Left|Right)$/', $dirn ) ) {
          $panStep = intval(round($control->MinPanStep()+(($control->MaxPanStep()-$control->MinPanStep())*$xFactor)));
          $ctrlCommand .= ' --panstep='.$panStep;
          if ( $control->HasPanSpeed() && isset($panSpeed) ) {
            $ctrlCommand .= ' --panspeed='.$panSpeed;
          }
        }
        if ( preg_match( '/^(Up|Down)/', $dirn ) ) {
          $tiltStep = intval(round($control->MinTiltStep()+(($control->MaxTiltStep()-$control->MinTiltStep())*$yFactor)));
          $ctrlCommand .= ' --tiltstep='.$tiltStep;
          if ( $control->HasTiltSpeed() && isset($tiltSpeed) ) {
            $ctrlCommand .= ' --tiltspeed='.$tiltSpeed;
          }
        }
      }
    } elseif ( $_REQUEST['control'] == 'moveConMap' ) {
      $x = deScale( intval($_REQUEST['x']), $_REQUEST['scale'] );
      $y = deScale( intval($_REQUEST['y']), $_REQUEST['scale'] );

      $halfWidth = $monitor->ViewWidth() / 2;
      $halfHeight = $monitor->ViewHeight() / 2;
      if ( !$halfWidth or !$halfHeight ) {
        ZM\Error('Cannot map a click on a monitor with no width or height');
        return '';
      }
      $xFactor = ($x - $halfWidth)/$halfWidth;
      $yFactor = ($y - $halfHeight)/$halfHeight;

      switch ( $monitor->Orientation() ) {
      case 'ROTATE_90' :
        $tempYFactor = $yFactor;
        $yFactor = -$xFactor;
        $xFactor = $tempYFactor;
        break;
      case 'ROTATE_180' :
        $xFactor = -$xFactor;
        $yFactor = -$yFactor;
        break;
      case 'ROTATE_270' :
        $tempXFactor = $xFactor;
        $xFactor = -$yFactor;
        $yFactor = $tempXFactor;
        break;
      case 'FLIP_HORI' :
        $xFactor = -$xFactor;
        break;
      case 'FLIP_VERT' :
        $yFactor = -$yFactor;
        break;
      }

      $slow = 0.9; // Threshold for slow speed/timeouts
      $turbo = 0.9; // Threshold for turbo speed
      $blind = 0.1; // Threshold for blind spot

      $panControl = '';
      $tiltControl = '';
      if ( $xFactor > $blind ) {
        $panControl = 'Right';
      } elseif ( $xFactor < -$blind ) {
        $panControl = 'Left';
      }
      if ( $yFactor > $blind ) {
        $tiltControl = 'Down';
      } elseif ( $yFactor < -$blind ) {
        $tiltControl = 'Up';
      }

      $dirn = $tiltControl.$panControl;
      if ( !$dirn ) {
        // No command, probably in blind spot in middle
        $_REQUEST['control'] = 'moveStop';
      } else {
        $_REQUEST['control'] = 'moveCon'.$dirn;
        $xFactor = abs($xFactor);
        $yFactor = abs($yFactor);

        if ( $control->HasPanSpeed() && $xFactor ) {
          if ( $control->HasTurboPan() ) {
            if ( $xFactor >= $turbo ) {
              $panSpeed = $control->TurboPanSpeed();
            } else {
              $panSpeed = intval(round($control->MinPanSpeed()+(($control->MaxPanSpeed()-$control->MinPanSpeed())*($xFactor/$turbo))));
            }
          } else {
            $panSpeed = intval(round($control->MinPanSpeed()+(($control->MaxPanSpeed()-$control->MinPanSpeed())*$xFactor)));
          }
        }
        if ( $control->HasTiltSpeed() && $yFactor ) {
          if ( $control->HasTurboTilt() ) {
            if ( $yFactor >= $turbo ) {
              $tiltSpeed = $control->TurboTiltSpeed();
            } else {
              $tiltSpeed = intval(round($control->MinTiltSpeed()+(($control->MaxTiltSpeed()-$control->MinTiltSpeed())*($yFactor/$turbo))));
            }
          } else {
            $tiltSpeed = intval(round($control->MinTiltSpeed()+(($control->MaxTiltSpeed()-$control->MinTiltSpeed())*$yFactor)));
          }
        }
        if ( preg_match( '/(Left|Right)$/', $dirn ) ) {
          if ( $control->HasPanSpeed() && isset($panSpeed) ) {
            $ctrlCommand .= ' --panspeed='.$panSpeed;
          }
        }
        if ( preg_match( '/^(Up|Down)/', $dirn ) ) {
          if ( $control->HasTiltSpeed() && isset($tiltSpeed) ) {
            $ctrlCommand .= ' --tiltspeed='.$tiltSpeed;
          }
        }
        if ( $monitor->AutoStopTimeout() ) {
          $slowPanSpeed = intval(round($control->MinPanSpeed()+(($control->MaxPanSpeed()-$control->MinPanSpeed())*$slow)));
          $slowTiltSpeed = intval(round($control->MinTiltSpeed()+(($control->MaxTiltSpeed()-$control->MinTiltSpeed())*$slow)));
          if ( (!isset($panSpeed) || ($panSpeed < $slowPanSpeed)) && (!isset($tiltSpeed) || ($tiltSpeed < $slowTiltSpeed)) ) {
            $ctrlCommand .= ' --autostop';
          }
        }
      }
    } else {
      $x = intval($_REQUEST['x']);
      $y = intval($_REQUEST['y']);
      $slow = 0.9; // Threshold for slow speed/timeouts
      $turbo = 0.9; // Threshold for turbo speed
      $long_y = 48;
      $short_x = 32;
      $short_y = 32;

      if ( preg_match( '/^([a-z]+)([A-Z][a-z]+)([A-Z][a-z]+)$/', $_REQUEST['control'], $matches ) ) {
        $command = $matches[1];
        $mode = $matches[2];
        $dirn = $matches[3];

        switch( $command ) {
        case 'focus' :
          switch( $dirn ) {
          case 'Near' :
            $factor = ($long_y-($y+1))/$long_y;
            break;
          case 'Far' :
            $factor = ($y+1)/$long_y;
            break;
          }
          if ( $control->HasFocusSpeed() ) {
            $speed = intval(round($control->MinFocusSpeed()+(($control->MaxFocusSpeed()-$control->MinFocusSpeed())*$factor)));
            $ctrlCommand .= ' --speed='.$speed;
          }
          switch( $mode ) {
          case 'Abs' :
          case 'Rel' :
            $step = intval(round($control->MinFocusStep()+(($control->MaxFocusStep()-$control->MinFocusStep())*$factor)));
            $ctrlCommand .= ' --step='.$step;
            break;
          case 'Con' :
            if ( $monitor->AutoStopTimeout() ) {
              $slowSpeed = intval(round($control->MinFocusSpeed()+(($control->MaxFocusSpeed()-$control->MinFocusSpeed())*$slow)));
              if ( !$control->HasFocusSpeed() || $speed < $slowSpeed ) {
                $ctrlCommand .= ' --autostop';
              }
            }
            break;
          }
          break;
        case 'zoom' :
          switch( $dirn ) {
          case 'Tele' :
            $factor = ($long_y-($y+1))/$long_y;
            break;
          case 'Wide' :
            $factor = ($y+1)/$long_y;
            break;
          }
          if ( $control->HasZoomSpeed() ) {
            $speed = intval(round($control->MinZoomSpeed()+(($control->MaxZoomSpeed()-$control->MinZoomSpeed())*$factor)));
            $ctrlCommand .= ' --speed='.$speed;
          }
          switch( $mode ) {
          case 'Abs' :
          case 'Rel' :
            $step = intval(round($control->MinZoomStep()+(($control->MaxZoomStep()-$control->MinZoomStep())*$factor)));
            $ctrlCommand .= ' --step='.$step;
            break;
          case 'Con' :
            if ( $monitor->AutoStopTimeout() ) {
              $slowSpeed = intval(round($control->MinZoomSpeed()+(($control->MaxZoomSpeed()-$control->MinZoomSpeed())*$slow)));
              if ( !$control->HasZoomSpeed() || $speed < $slowSpeed ) {
                $ctrlCommand .= ' --autostop';
              }
            }
            break;
          }
          break;
        case 'iris' :
          switch( $dirn ) {
          case 'Open' :
            $factor = ($long_y-($y+1))/$long_y;
            break;
          case 'Close' :
            $factor = ($y+1)/$long_y;
            break;
          }
          if ( $control->HasIrisSpeed() ) {
            $speed = intval(round($control->MinIrisSpeed()+(($control->MaxIrisSpeed()-$control->MinIrisSpeed())*$factor)));
            $ctrlCommand .= ' --speed='.$speed;
          }
          switch( $mode ) {
          case 'Abs' :
          case 'Rel' :
            $step = intval(round($control->MinIrisStep()+(($control->MaxIrisStep()-$control->MinIrisStep())*$factor)));
            $ctrlCommand .= ' --step='.$step;
            break;
          }
          break;
        case 'white' :
          switch( $dirn ) {
          case 'In' :
            $factor = ($long_y-($y+1))/$long_y;
            break;
          case 'Out' :
            $factor = ($y+1)/$long_y;
            break;
          }
          if ( $control->HasWhiteSpeed() ) {
            $speed = intval(round($control->MinWhiteSpeed()+(($control->MaxWhiteSpeed()-$control->MinWhiteSpeed())*$factor)));
            $ctrlCommand .= ' --speed='.$speed;
          }
          switch( $mode ) {
          case 'Abs' :
          case 'Rel' :
            $step = intval(round($control->MinWhiteStep()+(($control->MaxWhiteStep()-$control->MinWhiteStep())*$factor)));
            $ctrlCommand .= ' --step='.$step;
            break;
          }
          break;
        case 'gain' :
          switch( $dirn ) {
          case 'Up' :
            $factor = ($long_y-($y+1))/$long_y;
            break;
          case 'Down' :
            $factor = ($y+1)/$long_y;
            break;
          }
          if ( $control->HasGainSpeed() ) {
            $speed = intval(round($control->MinGainSpeed()+(($control->MaxGainSpeed()-$control->MinGainSpeed())*$factor)));
            $ctrlCommand .= ' --speed='.$speed;
          }
          switch( $mode ) {
          case 'Abs' :
          case 'Rel' :
            $step = intval(round($control->MinGainStep()+(($control->MaxGainStep()-$control->MinGainStep())*$factor)));
            $ctrlCommand .= ' --step='.$step;
            break;
          }
          break;
        case 'move' :
          $xFactor = 0;
          $yFactor = 0;

          if ( preg_match( '/^Up/', $dirn ) ) {
            $yFactor = ($short_y-($y+1))/$short_y;
          } elseif ( preg_match( '/^Down/', $dirn ) ) {
            $yFactor = ($y+1)/$short_y;
          }
          if ( preg_match( '/Left$/', $dirn ) ) {
            $xFactor = ($short_x-($x+1))/$short_x;
          } elseif ( preg_match( '/Right$/', $dirn ) ) {
            $xFactor = ($x+1)/$short_x;
          }

          if ( $monitor->Orientation() != 'ROTATE_0' ) {
            $conversions = array(
              'ROTATE_90' => array(
                'Up' => 'Left',
                'Down' => 'Right',
                'Left' => 'Down',
                'Right' => 'Up',
                'UpLeft' => 'DownLeft',
                'UpRight' => 'UpLeft',
                'DownLeft' => 'DownRight',
                'DownRight' => 'UpRight',
              ),
              'ROTATE_180' => array(
                'Up' => 'Down',
                'Down' => 'Up',
                'Left' => 'Right',
                'Right' => 'Left',
                'UpLeft' => 'DownRight',
                'UpRight' => 'DownLeft',
                'DownLeft' => 'UpRight',
                'DownRight' => 'UpLeft',
              ),
              'ROTATE_270' => array(
                'Up' => 'Right',
                'Down' => 'Left',
                'Left' => 'Up',
                'Right' => 'Down',
                'UpLeft' => 'UpRight',
                'UpRight' => 'DownRight',
                'DownLeft' => 'UpLeft',
                'DownRight' => 'DownLeft',
              ),
              'FLIP_HORI' => array(
                'Up' => 'Up',
                'Down' => 'Down',
                'Left' => 'Right',
                'Right' => 'Left',
                'UpLeft' => 'UpRight',
                'UpRight' => 'UpLeft',
                'DownLeft' => 'DownRight',
                'DownRight' => 'DownLeft',
              ),
              'FLIP_VERT' => array(
                'Up' => 'Down',
                'Down' => 'Up',
                'Left' => 'Left',
                'Right' => 'Right',
                'UpLeft' => 'DownLeft',
                'UpRight' => 'DownRight',
                'DownLeft' => 'UpLeft',
                'DownRight' => 'UpRight',
              ),
            );
            // Only direction names are in the table; a stop command is left as it is.
            if ( isset($conversions[$monitor->Orientation()][$dirn]) ) {
              $new_dirn = $conversions[$monitor->Orientation()][$dirn];
              $_REQUEST['control'] = preg_replace( "/$dirn\$/", "$new_dirn", $_REQUEST['control'] );
              $dirn = $new_dirn;
            }
          }

          if ( $control->HasPanSpeed() && $xFactor ) {
            if ( $control->HasTurboPan() ) {
              if ( $xFactor >= $turbo ) {
                $panSpeed = $control->TurboPanSpeed();
              } else {
                $panSpeed = intval(round($control->MinPanSpeed()+(($control->MaxPanSpeed()-$control->MinPanSpeed())*($xFactor/$turbo))));
              }
            } else {
              $panSpeed = intval(round($control->MinPanSpeed()+(($control->MaxPanSpeed()-$control->MinPanSpeed())*$xFactor)));
            }
            $ctrlCommand .= ' --panspeed='.$panSpeed;
          }
          if ( $control->HasTiltSpeed() && $yFactor ) {
            if ( $control->HasTurboTilt() ) {
              if ( $yFactor >= $turbo ) {
                $tiltSpeed = $control->TurboTiltSpeed();
              } else {
                $tiltSpeed = intval(round($control->MinTiltSpeed()+(($control->MaxTiltSpeed()-$control->MinTiltSpeed())*($yFactor/$turbo))));
              }
            } else {
              $tiltSpeed = intval(round($control->MinTiltSpeed()+(($control->MaxTiltSpeed()-$control->MinTiltSpeed())*$yFactor)));
            }
            $ctrlCommand .= ' --tiltspeed='.$tiltSpeed;
          }
          switch( $mode ) {
          case 'Rel' :
          case 'Abs' :
            if ( preg_match( '/(Left|Right)$/', $dirn ) ) {
              $panStep = intval(round($control->MinPanStep()+(($control->MaxPanStep()-$control->MinPanStep())*$xFactor)));
              $ctrlCommand .= ' --panstep='.$panStep;
            }
            if ( preg_match( '/^(Up|Down)/', $dirn ) ) {
              $tiltStep = intval(round($control->MinTiltStep()+(($control->MaxTiltStep()-$control->MinTiltStep())*$yFactor)));
              $ctrlCommand .= ' --tiltstep='.$tiltStep;
            }
            break;
          case 'Con' :
            if ( $monitor->AutoStopTimeout() ) {
              $slowPanSpeed = intval(round($control->MinPanSpeed()+(($control->MaxPanSpeed()-$control->MinPanSpeed())*$slow)));
              $slowTiltSpeed = intval(round($control->MinTiltSpeed()+(($control->MaxTiltSpeed()-$control->MinTiltSpeed())*$slow)));
              if ( (!isset($panSpeed) || ($panSpeed < $slowPanSpeed)) && (!isset($tiltSpeed) || ($tiltSpeed < $slowTiltSpeed)) ) {
                $ctrlCommand .= ' --autostop';
              }
            }
            break;
          }
        }
      }
    }
  } else {
    if ( preg_match( '/^audioPlay(\d+)$/', $_REQUEST['control'], $matches ) ) {
      // The sound to play is carried in the command name, as presets are,
      // because a control button has no way to send a separate parameter.
      $_REQUEST['control'] = 'audioPlay';
      $ctrlCommand .= ' --file='.$matches[1];
    } elseif ( preg_match( '/^presetGoto(\d+)$/', $_REQUEST['control'], $matches ) ) {
      $_REQUEST['control'] = 'presetGoto';
      $ctrlCommand .= ' --preset='.$matches[1];
    } elseif ( $_REQUEST['control'] == 'presetGoto' && isset($_REQUEST['preset']) && $_REQUEST['preset'] !== '' ) {
      // Control modules look the preset up in SQL and send it to the camera.
      if ( !ctype_digit((string)$_REQUEST['preset']) ) {
        ZM\Warning('Invalid preset');
        return '';
      }
      $ctrlCommand .= ' --preset='.$_REQUEST['preset'];
    } elseif ( $_REQUEST['control'] == 'presetSet' ) {
      // Saving a preset overwrites the one stored on the camera, which a user who may
      // only view Control must not do.
      if ( !canEdit('Control') ) {
        ZM\Warning('Saving a preset requires Control edit permission');
        return '';
      }
      $preset = validInt($_REQUEST['preset']);
      if ( canEdit( 'Control' ) ) {
        // Stored as typed: it is escaped where it is output, and the query is prepared.
        $newLabel = (isset($_REQUEST['newLabel']) and is_string($_REQUEST['newLabel'])) ? $_REQUEST['newLabel'] : '';
        $row = dbFetchOne(
          'SELECT * FROM `ControlPresets` WHERE `MonitorId` = ? AND `Preset`=?',
          NULL, array($monitor->Id(), $preset));
        if ( $newLabel != ($row ? $row['Label'] : '') ) {
          if ( $newLabel ) {
            dbQuery('REPLACE INTO `ControlPresets` (`MonitorId`, `Preset`, `Label`) VALUES ( ?, ?, ? )',
              array($monitor->Id(), $preset, $newLabel));
          } else {
            dbQuery('DELETE FROM `ControlPresets` WHERE `MonitorId`=? AND `Preset`=?',
              array($monitor->Id(), $preset));
          }
        }
      }
      $ctrlCommand .= ' --preset='.$preset;
    } elseif ( $_REQUEST['control'] == 'moveMap' ) {
      // moveMap with both x and y is handled above.
      ZM\Warning('moveMap needs x and y');
      return '';
    }
  }
  $ctrlCommand .= ' --command='.$_REQUEST['control'];
  return $ctrlCommand;
}

