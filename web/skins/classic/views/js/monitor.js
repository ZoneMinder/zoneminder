
var map = null;
var marker = null;
var sourceFormMonitor = null;

function updateMonitorDimensions(element) {
  var form = element.form;
  if ( element.type == 'number' ) {
    // either width or height

    var widthFactor = parseInt(defaultAspectRatio.replace(/:.*$/, ''));
    var heightFactor = parseInt(defaultAspectRatio.replace(/^.*:/, ''));

    var monitorWidth = parseInt(form.elements['newMonitor[Width]'].value);
    var monitorHeight = parseInt(form.elements['newMonitor[Height]'].value);

    // The WebSite monitor type renders Width/Height without a preserveAspectRatio checkbox.
    if ( form.elements['preserveAspectRatio'] && form.elements['preserveAspectRatio'].checked ) {
      switch ( element.name ) {
        case 'newMonitor[Width]':
          if ( monitorWidth >= 0 ) {
            form.elements['newMonitor[Height]'].value = Math.round((monitorWidth * heightFactor) / widthFactor);
          } else {
            form.elements['newMonitor[Height]'].value = '';
          }
          monitorHeight = parseInt(form.elements['newMonitor[Height]'].value);
          break;
        case 'newMonitor[Height]':
          if ( monitorHeight >= 0 ) {
            form.elements['newMonitor[Width]'].value = Math.round((monitorHeight * widthFactor) / heightFactor);
          } else {
            form.elements['newMonitor[Width]'].value = '';
          }
          monitorWidth = parseInt(form.elements['newMonitor[Width]'].value);
          break;
      }
    }
    // If we find a matching option in the dropdown, select it or select custom

    var option = $j('select[name="dimensions_select"] option[value="'+monitorWidth+'x'+monitorHeight+'"]');
    if ( !option.length ) {
      $j('select[name="dimensions_select"]').val('');
    } else {
      $j('select[name="dimensions_select"]').val(monitorWidth+'x'+monitorHeight);
    }
  } else {
    // For some reason we get passed the first option instead of the select
    element = form.elements['dimensions_select'];

    var value = element.options[element.selectedIndex].value;
    if ( value != '' ) { // custom dimensions
      var dimensions = value.split('x');
      form.elements['newMonitor[Width]'].value = dimensions[0];
      form.elements['newMonitor[Height]'].value = dimensions[1];
    }
  }
  update_estimated_ram_use();
  return false;
} // function updateMonitorDimensions(element)

function loadLocations( element ) {
  var form = element.form;
  var controlIdSelect = form.elements['newMonitor[ControlId]'];
  var returnLocationSelect = form.elements['newMonitor[ReturnLocation]'];

  returnLocationSelect.options.length = 1;
  //returnLocationSelect.options[0] = new Option( noneString, -1 );

  // controlOptions is keyed by control Id, not by position in the dropdown.
  var returnLocationOptions = controlOptions[controlIdSelect.value];
  if ( returnLocationOptions ) {
    for ( let i = 0; i < returnLocationOptions.length; i++ ) {
      // null is a control with no Home preset
      if ( returnLocationOptions[i] === null ) continue;
      returnLocationSelect.options[returnLocationSelect.options.length] = new Option( returnLocationOptions[i], i );
    }
  }
}

function Restream_onclick(e) {
  const Restream = $j('[name="newMonitor[Restream]"]');
  if (Restream.length) {
    const RTSP_User = $j('#RTSP_User');
    // The user list only means something when authentication is on.
    if (Restream[0].checked && useAuth) {
      RTSP_User.show();
    } else {
      RTSP_User.hide();
    }
  } else {
    console.log("Didn't find newMonitor[Restream]");
  }
}

function updateRestreamVisibility() {
  const form = document.getElementById('contentForm');
  const rtspServer = form.elements['newMonitor[RTSPServer]'];
  const janusEnabled = form.elements['newMonitor[JanusEnabled]'];
  const go2rtcEnabled = form.elements['newMonitor[Go2RTCEnabled]'];
  const rtsp2webEnabled = form.elements['newMonitor[RTSP2WebEnabled]'];

  const anyStreamingEnabled =
    (janusEnabled && janusEnabled.checked) ||
    (go2rtcEnabled && go2rtcEnabled.checked) ||
    (rtsp2webEnabled && rtsp2webEnabled.checked);

  const showRestream = rtspServer && rtspServer.checked && anyStreamingEnabled;

  const restreamEl = document.getElementById('FunctionRestream');
  if (restreamEl) restreamEl.hidden = !showRestream;

  // Hide RTSP_User if restream not visible or restream not checked
  const rtspUser = document.getElementById('RTSP_User');
  if (rtspUser) {
    const restream = form.elements['newMonitor[Restream]'];
    if (!useAuth || !showRestream || !restream || !restream.checked) {
      rtspUser.style.display = 'none';
    } else {
      rtspUser.style.display = '';
    }
  }
}

function initPage() {
  var backBtn = $j('#backBtn');
  var onvifBtn = $j('#onvifBtn');

  document.querySelectorAll('input[name="newMonitor[SignalCheckColour]"]').forEach(function(el) {
    el.oninput = function(event) {
      $j('#SignalCheckSwatch').css('background-color', event.target.value);
    };
  });
  document.querySelectorAll('input[name="newMonitor[WebColour]"]').forEach(function(el) {
    el.oninput = function(event) {
      $j('#WebSwatch').css('background-color', event.target.value);
    };
  });
  $j('#contentForm').submit(function(event) {
    // Clear password field values before any native form submission so
    // Chrome doesn't offer to save them.  The values are already in the
    // database and will be repopulated when the page reloads.
    this.querySelectorAll('input[type="password"]').forEach(function(el) {
      el.value = '';
    });
    if (validateForm(this)) {
      $j('#contentButtons').hide();
      return true;
    } else {
      return false;
    };
  });

  // Disable form submit on enter
  $j('#contentForm input').on('keyup keypress', function(e) {
    var keyCode = e.keyCode || e.which;
    if ( keyCode == 13 ) {
      e.preventDefault();
      return false;
    }
  });

  document.querySelectorAll('input[name="newMonitor[MaxFPS]"]').forEach(function(el) {
    el.oninput = el.onclick = function(e) {
      if ( e.target.value ) {
        $j('#newMonitor\\[MaxFPS\\]').show();
      } else {
        $j('#newMonitor\\[MaxFPS\\]').hide();
      }
    };
  });
  document.querySelectorAll('input[name="newMonitor[AlarmMaxFPS]"]').forEach(function(el) {
    el.oninput = el.onclick = function(e) {
      if (e.target.value) {
        $j('#newMonitor\\[AlarmMaxFPS\\]').show();
      } else {
        $j('#newMonitor\\[AlarmMaxFPS\\]').hide();
      }
    };
  });
  document.querySelectorAll('select[name="newMonitor[Devices]"]').forEach(function(el) {
    el.onchange = window['devices_onchange'].bind(el, el);
  });
  // Width/Height also get a buffer_setting_oninput listener below, so use
  // addEventListener rather than oninput= to avoid one clobbering the other.
  document.querySelectorAll('input[name="newMonitor[Width]"],input[name="newMonitor[Height]"]').forEach(function(el) {
    el.addEventListener('input', window['updateMonitorDimensions'].bind(el, el));
  });
  document.querySelectorAll('select[name="dimensions_select"]').forEach(function(el) {
    el.onchange = window['updateMonitorDimensions'].bind(el, el);
  });
  document.querySelectorAll('select[name="newMonitor[ControlId]"]').forEach(function(el) {
    el.onchange = window['loadLocations'].bind(el, el);
  });
  document.querySelectorAll('input[name="newMonitor[WebColour]"]').forEach(function(el) {
    el.onchange = window['change_WebColour'].bind(el);
  });
  document.querySelectorAll('select[name="newMonitor[Type]"]').forEach(function(el) {
    el.onchange = function() {
      // Reload the form to render the type-specific fields WITHOUT saving. The
      // monitor view repopulates from the posted newMonitor values, so the
      // selected Type and anything already entered are preserved. Saving here
      // would fail for a brand-new monitor whose Width/Height are not set yet
      // (both are NOT NULL), leaving the type change unpersisted. A plain
      // submit posts no action=save, matching the Method field's submitTab.
      const form = document.getElementById('contentForm');
      form.tab.value = 'general';
      form.submit();
    };
  });
  document.querySelectorAll('input[name="newMonitor[ImageBufferCount]"],input[name="newMonitor[MaxImageBufferCount]"],input[name="newMonitor[Width]"],input[name="newMonitor[Height]"],input[name="newMonitor[PreEventCount]"]').forEach(function(el) {
    el.addEventListener('input', window['buffer_setting_oninput'].bind(el));
  });
  // The maximum and the pre event count are only checked against each other
  // once a value is entered
  document.querySelectorAll('input[name="newMonitor[MaxImageBufferCount]"],input[name="newMonitor[PreEventCount]"]').forEach(function(el) {
    el.addEventListener('change', window['buffer_setting_oninput'].bind(el));
  });
  document.querySelectorAll('input[name="autoResolution"]').forEach(function(el) {
    el.addEventListener('change', updateAutoResolution);
  });
  updateAutoResolution();

  document.querySelectorAll('select[name="newMonitor[VideoWriter]"]').forEach(function(el) {
    el.onchange = function() {
      if (this.value == 1 /* Encode */) {
        $j('.OutputCodec').show();
        $j('.WallClockTimeStamps').hide();
        $j('.Encoder').show();
      } else {
        $j('.WallClockTimeStamps').show();
        $j('.OutputCodec').hide();
        $j('.Encoder').hide();
      }
    };
    el.onchange();
  });
  document.querySelectorAll('select[name="newMonitor[OutputCodecName]"]').forEach(function(el) {
    el.onchange = function() {
      const encoder_dropdown = document.querySelector('select[name="newMonitor[Encoder]"]');
      if (!encoder_dropdown) return;
      let reset = false;
      for (const option of encoder_dropdown.options) {
        option.disabled = !ZM_EncoderTemplates.encoderMatchesCodec(this.value, option.value);
        if (option.disabled && option.selected) {
          encoder_dropdown.selectedIndex = 0;
          reset = true;
        }
      }
      if (reset) encoder_dropdown.dispatchEvent(new Event('change'));
    };
    el.onchange();
  });

  // Don't enable the back button if there is no previous zm page to go back to
  backBtn.prop('disabled', !document.referrer.length);

  // Manage the BACK button
  document.getElementById("backBtn").addEventListener("click", function onBackClick(evt) {
    evt.preventDefault();
    window.history.back();
  });

  // Manage the REFRESH Button
  document.getElementById("refreshBtn").addEventListener("click", function onRefreshClick(evt) {
    evt.preventDefault();
    window.location.reload(true);
  });

  // Manage the PROBE button
  $j('#probeBtn').click(function(evt) {
    var mid = evt.currentTarget.getAttribute("data-mid");
    evt.preventDefault();

    //FIX-ME: MAKE THIS A MODAL
    //$j('#modalFunction-'+mid).modal('show');
    window.location.assign('?view=monitorprobe&mid='+mid);
  });

  // Manage the ONVIF button
  $j('#onvifBtn').click(function(evt) {
    var mid = evt.currentTarget.getAttribute("data-mid");
    evt.preventDefault();

    //FIX-ME: MAKE THIS A MODAL
    //$j('#modalFunction-'+mid).modal('show');
    window.location.assign('?view=onvifprobe&mid='+mid);
  });

  // Don't enable the onvif button if there is no previous zm page to go back to
  onvifBtn.prop('disabled', !hasOnvif);

  // Manage the PRESET button
  $j('#presetBtn').click(function(evt) {
    var mid = evt.currentTarget.getAttribute("data-mid");
    evt.preventDefault();

    //FIX-ME: MAKE THIS A MODAL
    //$j('#modalFunction-'+mid).modal('show');
    window.location.assign('?view=monitorpreset&mid='+mid);
  });

  // Manage the CANCEL Button
  document.getElementById("cancelBtn").addEventListener("click", function onCancelClick(evt) {
    evt.preventDefault();
    window.location.assign('?view=console');
  });

  sourceFormMonitor = $j('#contentForm').serialize();
  // Manage the ZONES Button
  const zonesTab = document.getElementById("zones-tab");
  if (zonesTab) {
    zonesTab.addEventListener("click", function onZonesClick(evt) {
      if ($j('#contentForm').serialize() !== sourceFormMonitor) {
        evt.preventDefault();
        const data = {
          request: "modal",
          modal: "saveconfirm",
          key: messageSavingDataWhenLeavingPage
        };

        if (!document.getElementById('saveConfirm')) {
          // Load the save confirmation modal into the DOM
          $j.getJSON(thisUrl, data)
              .done(function(data) {
                insertModalHtml('saveConfirm', data.html);
                manageSaveConfirmModalBtns();
                $j('#saveConfirm').modal('show');
              })
              .fail(function(jqXHR) {
                console.log('error getting saveconfirm', jqXHR);
                logAjaxFail(jqXHR);
              });
          return;
        } else {
          document.getElementById('saveConfirmBtn').disabled = false; // re-enable the button
          $j('#saveConfirm').modal('show');
        }
      } else {
        const href = '?view=zones&mid='+mid;
        window.location.assign(href);
      }
    });
  }

  // Manage the SAVE CONFIRMATION modal button
  function manageSaveConfirmModalBtns() {
    const href = '?view=zones&mid='+mid;
    document.getElementById('saveConfirmBtn').addEventListener('click', function onSaveConfirmClick(evt) {
      evt.preventDefault();
      saveMonitorDataPrepare(document.getElementById('contentForm'), true, href, this);
    });

    // Manage the Don't SAVE modal button
    document.getElementById('dontSaveBtn').addEventListener('click', function onSaveConfirmClick(evt) {
      evt.preventDefault();
      window.location.assign(href);
    });

    // Manage the CANCEL modal button
    document.getElementById('saveCancelBtn').addEventListener('click', function onSaveCancelClick(evt) {
      $j('#saveConfirm').modal('hide');
    });
  }

  // Manage the SAVE Button
  document.getElementById("saveBtn").addEventListener("click", function onSaveClick(evt) {
    saveMonitorDataPrepare(document.getElementById('contentForm'), true, null, this);
  });

  // Manage the SAVE AND CLOSE Button - use AJAX instead of native form
  // submit so Chrome doesn't trigger its "save password" prompt.
  document.getElementById("saveAndCloseBtn").addEventListener("click", function onSaveAndCloseClick(evt) {
    saveMonitorDataPrepare(document.getElementById('contentForm'), true, '?view=console', this);
  });

  /*
  * href - Link to follow after saving
  * saveButton - the button that started the save, held until the save is done
  */
  function saveMonitorDataPrepare(form, formValidation, href = null, saveButton = null) {
    // A second click lands while the first name check or save is still in
    // flight, and used to insert the monitor again.
    if (saveButton && saveButton.disabled) return;
    if (saveButton) saveButton.disabled = true;

    function saveFailed() {
      if (saveButton) saveButton.disabled = false;
    }

    $j.getJSON(thisUrl, {
      request: "monitor",
      action: "validateName",
      mid: mid,
      monitorName: form.elements['newMonitor[Name]'].value
    })
        .done(function(data) {
          if (data.response === false) {
            saveFailed();
            alert(data.messageBadNameChars.replace(/~~/, '\r\n'));
          } else if (data.result === 'Error') {
            saveFailed();
            alert(data.message);
          } else {
            const successfulFormValidation = (formValidation) ? validateForm(form) : true;
            if (successfulFormValidation) {
              let request;
              if (!href || href === '') {
                request = saveMonitorData();
              } else {
                $j('#contentButtons').hide();
                request = saveMonitorData(href);
              }
              if (request && request.always) request.always(saveFailed);
            } else {
              saveFailed();
            }
          }
        })
        .fail(function() {
          saveFailed();
          logAjaxFail.apply(this, arguments);
        });
  }

  const form = document.getElementById('contentForm');

  //manage the Janus settings div

  const janusEnabled = form.elements['newMonitor[JanusEnabled]'];
  if (janusEnabled) {
    janusEnabled.onclick = update_players;
    if (janusEnabled.checked) {
      document.getElementById("FunctionJanusAudioEnabled").hidden = false;
      document.getElementById("FunctionJanusProfileOverride").hidden = false;
      document.getElementById("FunctionJanusRTSPSessionTimeout").hidden = false;
    } else {
      document.getElementById("FunctionJanusAudioEnabled").hidden = true;
      document.getElementById("FunctionJanusProfileOverride").hidden = true;
      document.getElementById("FunctionJanusRTSPSessionTimeout").hidden = true;
    }

    janusEnabled.addEventListener('change', function() {
      if (this.checked) {
        document.getElementById("FunctionJanusAudioEnabled").hidden = false;
        document.getElementById("FunctionJanusProfileOverride").hidden = false;
        document.getElementById("FunctionJanusRTSPSessionTimeout").hidden = false;
      } else {
        document.getElementById("FunctionJanusAudioEnabled").hidden = true;
        document.getElementById("FunctionJanusProfileOverride").hidden = true;
        document.getElementById("FunctionJanusRTSPSessionTimeout").hidden = true;
      }
      updateRestreamVisibility();
    });
  }

  // Manage the Restream checkbox (visible when RTSPServer enabled AND any streaming option)
  const Restream = form.elements['newMonitor[Restream]'];
  if (Restream) {
    Restream.onclick = Restream_onclick;
  }

  // Add event listeners for RTSPServer and streaming options to update Restream visibility
  const rtspServer = form.elements['newMonitor[RTSPServer]'];
  if (rtspServer) {
    rtspServer.addEventListener('change', updateRestreamVisibility);
  }

  //Manage the RTSP2Web settings div
  const RTSP2WebEnabled = form.elements['newMonitor[RTSP2WebEnabled]'];
  const Go2RTCEnabled = form.elements['newMonitor[Go2RTCEnabled]'];
  if (Go2RTCEnabled) Go2RTCEnabled.onclick = update_players;
  if (RTSP2WebEnabled) RTSP2WebEnabled.onclick = update_players;

  if (RTSP2WebEnabled || Go2RTCEnabled) {
    if (Go2RTCEnabled.checked || RTSP2WebEnabled.checked) {
      document.getElementById("StreamChannel").hidden = false;
    } else {
      document.getElementById("StreamChannel").hidden = true;
    }

    Go2RTCEnabled.addEventListener('change', function() {
      if (this.checked || RTSP2WebEnabled.checked) {
        document.getElementById("StreamChannel").hidden = false;
      } else {
        document.getElementById("StreamChannel").hidden = true;
      }
      updateRestreamVisibility();
    });

    RTSP2WebEnabled.addEventListener('change', function() {
      if (this.checked || Go2RTCEnabled.checked) {
        document.getElementById("StreamChannel").hidden = false;
      } else {
        document.getElementById("StreamChannel").hidden = true;
      }
      updateRestreamVisibility();
    });
  }
  update_players();

  // Initialize restream visibility on page load
  updateRestreamVisibility();

  const monitorPath = document.getElementsByName("newMonitor[Path]")[0];
  if (monitorPath) {
    monitorPath.addEventListener('keyup', change_Path); // on edit sync path -> user & pass
    monitorPath.addEventListener('blur', change_Path); // remove fields from path if user & pass equal on end of edit

    const monitorUser = document.getElementsByName("newMonitor[User]");
    if ( monitorUser.length > 0 ) {
      monitorUser[0].addEventListener('blur', change_Path); // remove fields from path if user & pass equal
    }

    const monitorPass = document.getElementsByName("newMonitor[Pass]");
    if ( monitorPass.length > 0 ) {
      monitorPass[0].addEventListener('blur', change_Path); // remove fields from path if user & pass equal
    }
  }

  if (form.elements['newMonitor[Type]'].value == 'WebSite') return;

  if (parseInt(ZM_OPT_USE_GEOLOCATION)) {
    if (window.L) {
      const latitude = form.elements['newMonitor[Latitude]'].value;
      const longitude = form.elements['newMonitor[Longitude]'].value;
      map = L.map('LocationMap', {
        center: L.latLng(latitude, longitude),
        zoom: 8,
        onclick: function() {
          alert('click');
        }
      });
      L.tileLayer(ZM_OPT_GEOLOCATION_TILE_PROVIDER, {
        attribution: 'Map data &copy; <a href="https://www.openstreetmap.org/">OpenStreetMap</a> contributors, <a href="https://creativecommons.org/licenses/by-sa/2.0/">CC-BY-SA</a>, Imagery © <a href="https://www.mapbox.com/">Mapbox</a>',
        maxZoom: 18,
        id: 'mapbox/streets-v11',
        tileSize: 512,
        zoomOffset: -1,
        accessToken: ZM_OPT_GEOLOCATION_ACCESS_TOKEN,
      }).addTo(map);
      marker = L.marker([latitude, longitude], {draggable: 'true'});
      marker.addTo(map);
      marker.on('dragend', function(event) {
        const marker = event.target;
        const position = marker.getLatLng();
        const form = document.getElementById('contentForm');
        form.elements['newMonitor[Latitude]'].value = position.lat;
        ll2dms(form.elements['newMonitor[Latitude]']);
        form.elements['newMonitor[Longitude]'].value = position.lng;
        ll2dms(form.elements['newMonitor[Longitude]']);
      });
      map.invalidateSize();
      $j("a[href='#pills-location']").on('shown.bs.tab', function(e) {
        map.invalidateSize();
      });
    } else {
      console.log('Location turned on but leaflet not installed.');
    }
    ll2dms(form.elements['newMonitor[Latitude]']);
    ll2dms(form.elements['newMonitor[Longitude]']);
  } // end if ZM_OPT_USE_GEOLOCATION

  updateLinkedMonitorsUI();

  // Setup the thumbnail video animation
  if (!isMobile()) initThumbAnimation();

  manageChannelStream();
  checkVerAudioMotion();

  // Reflect the current Motion Detection (Analysing) setting on load.
  if (form.elements['newMonitor[Analysing]']) {
    Analysing_onChange(form.elements['newMonitor[Analysing]']); // eslint-disable-line new-cap
  } else if (form.elements['newMonitor[AudioDetection]']) {
    // Analysis tab not rendered with a select; still reflect audio detection.
    AudioDetection_onChange(form.elements['newMonitor[AudioDetection]']); // eslint-disable-line new-cap
  }
  startAudioLevelMeter();
  startOnvifStatus();
  rememberSelectedTab();
} // end function initPage()

/**
 * Keep the url in step with the tab on screen, so a reload comes back to it.
 *
 * The view already honours ?tab=<name> on the way in: it marks that pill
 * active and renders its pane shown. What was missing is the other half.
 * The pills are switched client side, so the url kept saying whatever it said
 * when the page loaded, and a reload -- or a shared link, or the browser
 * restoring the page -- dropped you back on General.
 *
 * replaceState rather than pushState, as elsewhere in the skin: switching
 * tabs in a settings form is not navigation, and making Back walk back
 * through it would be actively unhelpful on a form holding unsaved edits.
 */
function rememberSelectedTab() {
  $j('#pills-tab a[data-toggle="pill"]').on('shown.bs.tab', function(evt) {
    const href = evt.target.getAttribute('href');
    // The panes are #pills-<name>. The Zones pill is href="#" and leaves the
    // page rather than showing a pane, so it never reaches here.
    if (!href || !href.startsWith('#pills-')) return;
    const name = href.substring('#pills-'.length);

    // Only the tab changes. The url carries mid, and may carry a good deal
    // more, none of which this has any business rewriting.
    const params = new URLSearchParams(window.location.search);
    if (params.get('tab') === name) return;
    params.set('tab', name);
    history.replaceState(null, '', '?' + params.toString());

    // The same answer again, for the form rather than the url. A submit that
    // is not a save re-renders the view -- changing Type or Method does this
    // to draw the fields that type needs -- and the hidden tab field is what
    // tells it where to come back to. Php writes it once, with the tab the
    // page loaded on, so without this that submit also lands you back on
    // whichever tab you arrived on rather than the one you were working in.
    const form = document.getElementById('contentForm');
    if (form && form.tab) form.tab.value = name;
  });
}

async function checkVerAudioMotion() {
  const result = await waitUntil(() => window.CURRENT_AUDIO_MOTION_ANALYZER_VERSION, 20000);
  if (result === false) {
    console.warn("Unable to obtain the current version number of audio motion analyzer.");
    return;
  }
  const whatDisplayInfo = document.getElementById("WhatDisplayInfo");
  whatDisplayInfo.classList.remove("text-success");
  whatDisplayInfo.classList.remove("text-info");
  whatDisplayInfo.classList.remove("text-danger");

  if (window.SUPPORTED_AUDIO_MOTION_ANALYZER_VERSION === window.CURRENT_AUDIO_MOTION_ANALYZER_VERSION) {
    whatDisplayInfo.innerHTML = applyTemplateAudioMotionTranslation(audioMotionVersionOK);
    whatDisplayInfo.classList.add("text-success");
  } else if (window.CURRENT_AUDIO_MOTION_ANALYZER_VERSION === "NotInstalled") {
    whatDisplayInfo.innerHTML = applyTemplateAudioMotionTranslation(audioMotionVersionNotInstalled);
    whatDisplayInfo.classList.add("text-info");
  } else { //The versions do not match
    whatDisplayInfo.innerHTML = applyTemplateAudioMotionTranslation(audioMotionVersionWrongVersion);
    whatDisplayInfo.classList.add("text-danger");
  }
}

function applyTemplateAudioMotionTranslation(str) {
  str = str.replaceAll('{AudioMotionVersionInstalled}', window.CURRENT_AUDIO_MOTION_ANALYZER_VERSION);
  str = str.replaceAll('{AudioMotionVersionRequired}', window.SUPPORTED_AUDIO_MOTION_ANALYZER_VERSION);
  return createClickableLink(replaceDoubleTildeToBR(str));
}

function saveMonitorData(href = '') {
  const alertBlock = $j("#alertSaveMonitorData");
  const form_data = $j("#contentForm").serializeArray();
  alertBlock.fadeIn({duration: 'fast'});
  form_data.push({name: "action", value: "save"});
  const request = $j.ajax({
    type: "POST",
    url: "?view=monitor",
    data: form_data,
    success: function(data) {
      alertBlock.fadeOut({duration: 'fast'});
      const errorDiv = (typeof data === 'string') ?
        new DOMParser().parseFromString(data, 'text/html').getElementById('error') : null;
      if (errorDiv && errorDiv.textContent.trim()) {
        $j('#contentButtons').show();
        alert(errorDiv.textContent.trim());
        return;
      }
      sourceFormMonitor = $j('#contentForm').serialize();
      if (href) {
        if (href == 'reload') {
          window.location.reload();
        } else {
          window.location.assign(href);
        }
      }
      //document.getElementById('zones-tab').classList.remove("disabled");
    },
    error: function() {
      alertBlock.fadeOut({duration: 'fast'});
      // Save and Close hid the buttons; bring them back so the user can retry.
      $j('#contentButtons').show();
      alert('An error occurred while saving data.'); /* Proper formatting required! */
    }
  });
  $j('#saveConfirm').modal('hide');
  return request;
}

function ll2dms() {
  const latitude = document.getElementById('newMonitor[Latitude]');
  if (latitude.value === '') return;
  if (latitude.value < -90) latitude.value=-90;
  if (latitude.value > 90) latitude.value=90;

  const longitude = document.getElementById('newMonitor[Longitude]');
  if (longitude.value === '') return;
  if (longitude.value < -180) longitude.value=-180;
  if (longitude.value > 180) longitude.value=180;
  const dmsCoords = new DmsCoordinates(parseFloat(latitude.value), parseFloat(longitude.value));

  // Both are needed to convert, so fill both: when the second coordinate is
  // entered, the first one's DMS box was left empty.
  document.getElementById('LatitudeDMS').value = dmsCoords.latitude.toString(2);
  document.getElementById('LongitudeDMS').value = dmsCoords.longitude.toString(2);
  updateMarker();
}

function dms2ll(input) {
  const latitude = document.getElementById('newMonitor[Latitude]');
  const longitude = document.getElementById('newMonitor[Longitude]');
  const dms = parseDms(input.value);
  if (isNaN(dms)) return;

  if (input.id == 'LatitudeDMS') {
    latitude.value = dms.toFixed(8);
  } else if (input.id == 'LongitudeDMS') {
    longitude.value = dms.toFixed(8);
  } else {
    console.log('Unknown input in dms2ll');
  }
  updateMarker();
}

function change_Path(event) {
  const pathInput = document.getElementsByName("newMonitor[Path]")[0];

  const protoPrefixPos = pathInput.value.indexOf('://');
  if ( protoPrefixPos == -1 ) {
    return;
  }

  // Credentials live in the authority: the text after "://" up to the first
  // "/", "?" or "#". An "@" in the path or query is not an auth separator.
  const authorityStart = protoPrefixPos+3;
  const authorityEnd = pathInput.value.slice(authorityStart).search(/[/?#]/);
  const authority = authorityEnd == -1 ?
    pathInput.value.slice(authorityStart) :
    pathInput.value.slice(authorityStart, authorityStart+authorityEnd);

  // check the formatting of the url
  const atPos = authority.lastIndexOf('@');
  let authSeparatorPos;
  if ( atPos != -1 ) {
    // A raw @ in the password is fine: the last @ of the authority ends it.
    authSeparatorPos = authorityStart + atPos;
  } else {
    // No @ in the authority. Raw / ? # in a password (user:pa#ss@host) put the
    // @ after the first delimiter, so accept it only if the authority looks
    // like user:pass and not host:port, [ipv6] or a bare host. That keeps an @
    // in the path or query (rtsp://h:554/live?token=a@b) from being read as
    // credentials.
    const colonPos = authority.indexOf(':');
    const afterColon = colonPos == -1 ? '' : authority.slice(colonPos+1);
    if ( authority == '' || authority[0] == '[' || colonPos == -1 ||
         afterColon == '' || /^\d+$/.test(afterColon) ) {
      console.log('ignoring URL without "@" in the authority');
      return;
    }
    authSeparatorPos = authorityEnd == -1 ? -1 :
      pathInput.value.indexOf('@', authorityStart+authorityEnd);
    if ( authSeparatorPos == -1 ) {
      return;
    }
  }

  const fieldsSeparatorPos = pathInput.value.indexOf( ':', protoPrefixPos+3 );
  if ( fieldsSeparatorPos == -1 || fieldsSeparatorPos >= authSeparatorPos ) {
    console.warn('ignoring URL incorrectly formatted, missing ":"');
    return;
  }

  // The User and Pass fields hold the decoded values (the server decodes them
  // the same way), so a %40 in the URL must not end up in them literally.
  const decodeCredential = function(value) {
    try {
      return decodeURIComponent(value);
    } catch {
      return value; // a lone % that is not an escape
    }
  };
  const usernameValue = decodeCredential(pathInput.value.substring( protoPrefixPos+3, fieldsSeparatorPos ));
  const passwordValue = decodeCredential(pathInput.value.substring( fieldsSeparatorPos+1, authSeparatorPos ));
  if ( usernameValue.length == 0 || passwordValue.length == 0 ) {
    console.warn('ignoring URL incorrectly formatted, empty username or password');
    return;
  }

  // get the username / password inputs
  const userInput = document.getElementsByName("newMonitor[User]");
  const passInput = document.getElementsByName("newMonitor[Pass]");

  if (userInput.length != 1 || passInput.length != 1) {
    // If we didn't find the inputs
    return;
  }

  // on editing update the fields only if they are empty or a prefix of the new value
  if (event.type != 'blur') {
    userInput[0].value = usernameValue;
    passInput[0].value = passwordValue;
    return;
  }

  // on leaving the input sync the values and remove it from the url
  // only if they already match (to not overwrite already present values)
  if ( userInput[0].value == usernameValue && passInput[0].value == passwordValue ) {
    pathInput.value = pathInput.value.substring(0, protoPrefixPos+3) + pathInput.value.substring(authSeparatorPos+1, pathInput.value.length);
  }
}

function change_WebColour() {
  $j('#WebSwatch').css(
      'backgroundColor',
      $j('input[name="newMonitor[WebColour]"]').val()
  );
}

function getRandomColour() {
  var letters = '0123456789ABCDEF';
  var colour = '#';
  for (let i = 0; i < 6; i++) {
    colour += letters[Math.floor(Math.random() * 16)];
  }
  return colour;
}

function random_WebColour() {
  var new_colour = getRandomColour();
  $j('input[name="newMonitor[WebColour]"]').val(new_colour);
  $j('#WebSwatch').css(
      'backgroundColor', new_colour
  );
}

function buffer_setting_oninput(e) {
  const max_image_buffer_count = document.getElementById('newMonitor[MaxImageBufferCount]');
  const pre_event_count = document.getElementById('newMonitor[PreEventCount]');
  // Typing either buffer count passes through smaller numbers, so reconcile
  // them only once a value is committed, not on every keystroke.
  const typing_buffer = e && (e.type == 'input') &&
    (this.id == 'newMonitor[MaxImageBufferCount]' || this.id == 'newMonitor[PreEventCount]');
  if (!typing_buffer
    &&
    parseInt(max_image_buffer_count.value)
    &&
    (parseInt(pre_event_count.value) > parseInt(max_image_buffer_count.value))
  ) {
    if (this.id == 'newMonitor[PreEventCount]') {
      max_image_buffer_count.value = pre_event_count.value;
    } else {
      pre_event_count.value = max_image_buffer_count.value;
    }
  }
  update_estimated_ram_use();
}

// Whether the size comes from the camera. Only types that support it have the box.
function autoResolution(form) {
  const box = form.elements['autoResolution'];
  return !!box && box.checked;
}

// Automatic is saved as no size, so ticking the box empties the size fields. They
// show the last size the camera sent, and start from it when the box is unticked.
function updateAutoResolution() {
  const form = document.getElementById('contentForm');
  if (form.elements['autoResolution']) {
    const auto = autoResolution(form);
    const fields = [form.elements['newMonitor[Width]'], form.elements['newMonitor[Height]']];
    for (const field of fields) {
      const last = field.dataset.last > 0 ? field.dataset.last : '';
      if (auto) {
        if (field.value) field.dataset.typed = field.value;
        field.value = '';
      } else if (!field.value) {
        field.value = field.dataset.typed || last;
      }
      field.readOnly = auto;
      field.placeholder = auto ? (last || resolutionPlaceholder) : '';
    }
    const dimensions = form.elements['dimensions_select'];
    dimensions.disabled = auto;
    dimensions.value = fields[0].value + 'x' + fields[1].value;
    if (dimensions.selectedIndex == -1) dimensions.value = '';
  }
  update_estimated_ram_use();
}

function update_estimated_ram_use() {
  const form = document.getElementById('contentForm');
  if (form.elements['newMonitor[Type]'].value == 'WebSite') return;

  const auto = autoResolution(form);
  const widthField = form.elements['newMonitor[Width]'];
  const heightField = form.elements['newMonitor[Height]'];
  const width = auto ? widthField.dataset.last : widthField.value;
  const height = auto ? heightField.dataset.last : heightField.value;
  const colours = document.querySelectorAll('select[name="newMonitor[Colours]"]')[0].value;

  if (auto && !(width > 0 && height > 0)) {
    document.getElementById('estimated_ram_use').innerHTML = ramAfterDetection;
    return;
  }

  let min_buffer_count = parseInt(document.querySelectorAll('input[name="newMonitor[ImageBufferCount]"]')[0].value);
  min_buffer_count += parseInt(document.getElementById('newMonitor[PreEventCount]').value);
  const min_buffer_size = min_buffer_count * width * height * colours;
  document.getElementById('estimated_ram_use').innerHTML = 'Min: ' + human_filesize(min_buffer_size);

  const max_buffer_count = parseInt(document.getElementById('newMonitor[MaxImageBufferCount]').value);
  if (max_buffer_count) {
    const max_buffer_size = (min_buffer_count + max_buffer_count) * width * height * colours;
    document.getElementById('estimated_ram_use').innerHTML += ' Max: ' + human_filesize(max_buffer_size);
  } else {
    document.getElementById('estimated_ram_use').innerHTML += ' Max: Unlimited';
  }
}

function updateMarker() {
  const latitude = document.getElementById('newMonitor[Latitude]').value;
  const longitude = document.getElementById('newMonitor[Longitude]').value;
  if (typeof L !== 'undefined') {
    const latlng = new L.LatLng(latitude, longitude);
    marker.setLatLng(latlng);
    map.setView(latlng, 8, {animation: true});
    setTimeout(function() {
      map.invalidateSize(true);
    }, 100);
  } else {
    console.log('You must install leaflet');
  }
}

function updateLatitudeAndLongitude(latitude, longitude) {
  var form = document.getElementById('contentForm');
  form.elements['newMonitor[Latitude]'].value = latitude;
  form.elements['newMonitor[Longitude]'].value = longitude;
  ll2dms(form.elements['newMonitor[Latitude]']);
  ll2dms(form.elements['newMonitor[Longitude]']);
}

function getLocation() {
  if ('geolocation' in navigator) {
    navigator.geolocation.getCurrentPosition((position) => {
      updateLatitudeAndLongitude(position.coords.latitude, position.coords.longitude);
    });
  } else {
    console.log("Geolocation not available");
  }
}

function Capturing_onChange(e) {
}

function Analysing_onChange(e) {
  // When motion detection is None there is no analysis, so hide the
  // analysis image, analysis fps and ref/alarm blend fields.
  const show = (e.value != 'None');
  $j('#MotionDetectionBackend, #AnalysisImage, li.AnalysisFPS, li.RefBlendPerc, li.AlarmRefBlendPerc, li.AlarmRefImageBlendPct').toggle(show);
  // Audio detection is scored by the same analysis pass, so it cannot fire
  // either. Hiding it stops the settings looking configured but inert.
  $j('li.AudioDetection, li.settingsGroup.AudioGroup').toggle(show);
  AudioDetection_onChange(document.getElementById('contentForm').elements['newMonitor[AudioDetection]']); // eslint-disable-line new-cap
}

function AudioDetection_onChange(e) {
  // The threshold and the score only mean anything while detection is on.
  // The rows are hidden rather than the inputs disabled, because a disabled
  // input is not submitted and the value would silently fail to save.
  //
  // This asks the Analysing setting, not whether the row is currently on
  // screen. The tabs are switched client side, so when the editor first loads
  // the Analysis pane is hidden and every row in it reports as not visible.
  // Testing visibility here set display:none on both rows during initPage, and
  // opening the tab did not undo it - they stayed hidden until something else
  // re-ran this.
  const form = document.getElementById('contentForm');
  const analysing = form ? form.elements['newMonitor[Analysing]'] : null;
  const analysisOn = !analysing || (analysing.value != 'None');
  const show = analysisOn && !!(e && e.checked);
  $j('li.AudioThreshold, li.AudioAlarmScore').toggle(show);
}

// --- Live audio level meter -------------------------------------------------
//
// zmc only measures the audio level when something asks for it, so polling
// this is not just reading a value: each request pushes the deadline in shared
// memory forward a few seconds, and when the polling stops the decoding stops
// with it. That is why the interval skips the request whenever the meter is
// off screen rather than just hiding the result.

var audioLevelTimer = null;
var audioLevelInFlight = false;

function pollAudioLevel() {
  const meter = document.getElementById('audioLevelMeter');
  // Not on this monitor's form at all, or the Analysis tab is not showing.
  if (!meter || !$j(meter).is(':visible')) return;
  // A slow reply must not stack up requests behind it.
  if (audioLevelInFlight) return;

  audioLevelInFlight = true;
  $j.getJSON(thisUrl, {request: 'monitor', action: 'audioLevel', mid: meter.dataset.mid})
      .done(function(data) {
        if (data.result === 'Error') {
          showAudioLevel(null, data.message);
          return;
        }
        showAudioLevel(data.level, null, data.alarm);
      })
      .fail(function() {
        showAudioLevel(null, 'unavailable');
      })
      .always(function() {
        audioLevelInFlight = false;
      });
}

function showAudioLevel(level, message, alarm) {
  const fill = document.getElementById('audioLevelFill');
  const value = document.getElementById('audioLevelValue');
  if (!fill || !value) return;

  // levelMeterState is shared with the event graph so both agree about the
  // 0-100 scale, and it is what decides that a missing reading says so
  // instead of showing a confident zero.
  const state = levelMeterState(level, alarm, message);
  fill.style.width = state.percent + '%';
  value.textContent = state.text;
  value.classList.toggle('alarm', state.alarm);
}

// The threshold is drawn on the meter so the reading can be compared against
// it while it is being typed, without saving first.
function updateAudioThresholdMark() {
  const mark = document.getElementById('audioLevelThresholdMark');
  if (!mark) return;
  const form = document.getElementById('contentForm');
  const input = form ? form.elements['newMonitor[AudioThreshold]'] : null;
  const percent = levelThresholdPercent(input ? input.value : null);

  if (percent === null) {
    mark.style.display = 'none';
    return;
  }
  mark.style.display = 'block';
  mark.style.left = percent + '%';
}

function startAudioLevelMeter() {
  if (!document.getElementById('audioLevelMeter')) return;
  updateAudioThresholdMark();
  $j('input[name="newMonitor[AudioThreshold]"]').on('input', updateAudioThresholdMark);

  if (audioLevelTimer) clearInterval(audioLevelTimer);
  // One second is responsive enough to watch a voice move the bar, and is ten
  // times inside the request's lifetime in zmc, so a dropped poll or two does
  // not make the measurement lapse and the bar stall.
  audioLevelTimer = setInterval(pollAudioLevel, 1000);
  pollAudioLevel();
}

// Shows whether zmc holds an ONVIF event subscription for this monitor, so a
// failing subscription no longer has to be found in the logs.
var onvifStatusTimer = null;

function pollOnvifStatus() {
  const el = document.getElementById('onvifStatus');
  if (!el || !$j(el).is(':visible')) return;
  $j.getJSON(thisUrl, {request: 'monitor', action: 'onvifStatus', mid: el.dataset.mid})
      .done(function(data) {
        el.textContent = (data.result !== 'Error' && data.status !== null && onvifStatusLabels[data.status]) ?
          onvifStatusLabels[data.status] : onvifStatusUnavailable;
      })
      .fail(function() {
        el.textContent = onvifStatusUnavailable;
      });
}

function startOnvifStatus() {
  if (!document.getElementById('onvifStatus')) return;
  if (onvifStatusTimer) clearInterval(onvifStatusTimer);
  onvifStatusTimer = setInterval(pollOnvifStatus, 5000);
  pollOnvifStatus();
}

function Recording_onChange(e) {
}

function SecondPath_onChange(e) {
  if (e.value) {
    $j('#AnalysisSource').show();
    $j('#RecordingSource').show();
  } else {
    $j('#AnalysisSource').hide();
    $j('#RecordingSource').hide();
  }
}

function update_players() {
  const dropdown = $j('[name="newMonitor[DefaultPlayer]"]');
  if (!dropdown.length) {
    console.log("No element found for DefaultPlayer");
    return;
  }
  const form = dropdown[0].form;
  const selected_value = dropdown.val() || '';
  const go2rtc_enabled = form.elements['newMonitor[Go2RTCEnabled]'] && form.elements['newMonitor[Go2RTCEnabled]'].checked;
  const rtsp2web_enabled = form.elements['newMonitor[RTSP2WebEnabled]'] && form.elements['newMonitor[RTSP2WebEnabled]'].checked;
  const janus_enabled = form.elements['newMonitor[JanusEnabled]'] && form.elements['newMonitor[JanusEnabled]'].checked;

  dropdown.empty();
  $j.each(players, function(key, entry) {
    if (
      ((-1 != key.indexOf('go2rtc')) && !go2rtc_enabled)
      ||
      ((-1 != key.indexOf('rtsp2web')) && !rtsp2web_enabled)
      ||
      ((-1 != key.indexOf('janus')) && !janus_enabled)
    ) {
      console.log("not adding ", key, go2rtc_enabled, rtsp2web_enabled, janus_enabled);
    } else {
      dropdown.append($j('<option></option>').attr('value', key).text(entry));
    }
  });
  //dropdown.chosen("destroy");
  //dropdown.chosen();
  dropdown.val(selected_value);
  if (dropdown[0].selectedIndex==-1) dropdown[0].selectedIndex = 0;

  manageGo2RTCDisableBackChannel(false);
}

function changeDeviceClass() {
  manageGo2RTCDisableBackChannel(true);
}

function manageGo2RTCDisableBackChannel(setDefaultGo2RTCDisableBackChannel = false) {
  const go2rtc_enabled = document.querySelector('[name="newMonitor[Go2RTCEnabled]"]')?.checked ?? false;
  const deviceClassValue = document.querySelector('[name="newMonitor[DeviceClass]"]')?.value ?? '';
  const Go2RTCDisableBackChannel = document.querySelector('[name="newMonitor[Go2RTCDisableBackChannel]"]');
  const Go2RTCDisableBackChannelElement = document.getElementById('Go2RTCDisableBackChannel');
  if (Go2RTCDisableBackChannel) {
    if (deviceClassValue == "Camera") {
      Go2RTCDisableBackChannel.removeAttribute('disabled');
      if (setDefaultGo2RTCDisableBackChannel) Go2RTCDisableBackChannel.checked = true;
    } else {
      Go2RTCDisableBackChannel.setAttribute('disabled', '');
      Go2RTCDisableBackChannel.checked = false;
    }
  }
  if (Go2RTCDisableBackChannelElement) {
    if (go2rtc_enabled) {
      Go2RTCDisableBackChannelElement.hidden = false;
    } else {
      Go2RTCDisableBackChannelElement.hidden = true;
    }
  }
}

// Counts model list requests so a reply for a manufacturer that is no longer chosen is dropped.
var modelsRequestId = 0;

function populate_models(ManufacturerId) {
  const requestId = ++modelsRequestId;
  const dropdown = $j('[name="newMonitor[ModelId]"]');
  if (!dropdown.length) {
    console.log("No element found for ModelId");
    return;
  }

  dropdown.empty();
  dropdown.append('<option value="" selected="true">Unknown</option>');
  dropdown.prop('selectedIndex', 0);
  // With the model back at Unknown, the name box is how one is entered.
  $j('[name="newMonitor[Model]"]').show().prop('disabled', false);

  if (ManufacturerId) {
    // Populate dropdown with list of provinces
    $j.getJSON(thisUrl+'?request=models&ManufacturerId='+ManufacturerId, function(data) {
      if (requestId !== modelsRequestId) return;
      if (data.result == 'Ok') {
        $j.each(data.models, function(key, entry) {
          dropdown.append($j('<option></option>').attr('value', entry.Id).text(entry.Name));
        });
        dropdown.chosen("destroy");
        dropdown.chosen();
      } else {
        alert(data.result);
      }
    });
  }
  dropdown.chosen("destroy");
  dropdown.chosen();
}

function ManufacturerId_onchange(ManufacturerId_select) {
  if (ManufacturerId_select.value) {
    ManufacturerId_select.form.elements['newMonitor[Manufacturer]'].style['display'] = 'none';
    ManufacturerId_select.form.elements['newMonitor[Manufacturer]'].disabled = true;
    populate_models(ManufacturerId_select.value);
  } else {
    modelsRequestId++;
    ManufacturerId_select.form.elements['newMonitor[Manufacturer]'].style['display'] = '';
    ManufacturerId_select.form.elements['newMonitor[Manufacturer]'].disabled = false;
    // Set models dropdown to Unknown, text area visible
    const ModelId_dropdown = $j('[name="newMonitor[ModelId]"]');
    ModelId_dropdown.empty();
    ModelId_dropdown.append('<option value="" selected="true">Unknown</option>');
    ModelId_dropdown.prop('selectedIndex', 0);
    // A disabled input is not submitted, so enable it as well as show it.
    $j('[name="newMonitor[Model]"]').show().prop('disabled', false);
  }
}

function select_by_value_case_insensitive(dropdown, value) {
  const test_value = value.toLowerCase();
  for (i=1; i < dropdown.options.length; i++) {
    if (dropdown.options[i].text.toLowerCase() == test_value) {
      dropdown.selectedIndex = i;
      dropdown.options[i].selected = true;
      $j(dropdown).chosen("destroy").chosen();
      return;
    }
  }
  if (dropdown.selectedIndex != 0) {
    dropdown.selectedIndex = 0;
    $j(dropdown).chosen("destroy").chosen();
  }
}

function Manufacturer_onchange(input) {
  if (!input.value) {
    return;
  }
  ManufacturerId_select = input.form.elements['newMonitor[ManufacturerId]'];
  select_by_value_case_insensitive(ManufacturerId_select, input.value);
  populate_models(ManufacturerId_select.value);
}

function ModelId_onchange(ModelId_select) {
  if (parseInt(ModelId_select.value)) {
    $j('[name="newMonitor[Model]"]').hide().prop('disabled', true);
  } else {
    $j('[name="newMonitor[Model]"]').show().prop('disabled', false);
  }
}

function Model_onchange(input) {
  select_by_value_case_insensitive(input.form.elements['newMonitor[ModelId]'], input.value);
}

function updateLinkedMonitorsUI() {
  expr_to_ui($j('[name="newMonitor[LinkedMonitors]"]').val(), $j('#LinkedMonitorsUI'));
}

function devices_onchange(devices) {
  const selected = $j(devices).val();
  const device = devices.form.elements['newMonitor[Device]'];
  if (selected !== '') {
    device.value = selected;
    device.style['display'] = 'none';
  } else {
    device.style['display'] = 'inline';
  }
}
function ControlId_onChange(ddm) {
  const ControlEditButton = document.getElementById('ControlEdit');
  if (ControlEditButton) ControlEditButton.disabled = !ddm.value;
}

function ControlEdit_onClick() {
  const ControlId = document.getElementById('ControlId');
  if (ControlId) {
    const cid = parseInt(ControlId.value, 10);
    if (Number.isInteger(cid) && cid > 0) {
      window.location = '?view=controlcap&cid=' + cid;
    }
  }
}

function ControlList_onClick() {
  window.location = '?view=options&tab=control';
}

window.addEventListener('DOMContentLoaded', initPage);

// Clear password field values when navigating away from the page so
// Chrome doesn't offer to save/update credentials.  These are camera
// credentials, not user login credentials.
window.addEventListener('pagehide', function() {
  document.querySelectorAll('#contentForm input[type="password"]').forEach(function(el) {
    el.value = '';
  });
});

/**
 * Rebuild one action row's type list and file input to match the device it
 * targets, so the editor only ever offers what that device supports. The
 * server re-checks this on save; this is convenience, not enforcement.
 * @param {HTMLElement} row the tr holding the action's inputs
 */
function updateMonitorActionRow(row) {
  const target = row.querySelector('select[name*="[TargetMonitorId]"]');
  const type = row.querySelector('select[name*="[ActionType]"]');
  const file = row.querySelector('input[name*="[AudioFile]"]');
  if (!target || !type || !file) return;

  // A schedule only means anything for the time-based trigger. Hidden rather
  // than removed so a row that is switched back to "At a time" still has
  // whatever was typed, and so the field is still submitted: the server
  // clears it for the other triggers rather than trusting the browser to.
  const trigger = row.querySelector('select[name*="[TriggerOn]"]');
  const scheduleCell = row.querySelector('td.actionScheduleCell');
  if (trigger && scheduleCell) {
    scheduleCell.style.visibility = (trigger.value == 'Schedule') ? 'visible' : 'hidden';
  }

  const caps = (typeof monitorActionCapabilities !== 'undefined') ?
    monitorActionCapabilities[target.value] : null;
  const labels = (typeof monitorActionTypeLabels !== 'undefined') ?
    monitorActionTypeLabels : {};

  const wanted = type.value;
  const constrained = !!(caps && caps.Types && caps.Types.length);
  // With no target chosen there is nothing to constrain the list to. Show the
  // full set rather than emptying the control: a blank dropdown reads as a
  // broken page, and the spare row at the bottom of the table always starts
  // with no target.
  const available = constrained ? caps.Types : Object.keys(labels);
  type.innerHTML = '';
  available.forEach(function(t) {
    const option = document.createElement('option');
    option.value = t;
    option.textContent = labels[t] ? labels[t] : t;
    if (t == wanted) option.selected = true;
    type.appendChild(option);
  });
  type.disabled = !constrained;

  // Only a sound takes a file, and only within the range that device accepts.
  const takesFile = (type.value == 'AudioPlay');
  file.style.visibility = takesFile ? 'visible' : 'hidden';
  if (takesFile && caps) {
    if (caps.MinAudioFile !== null) file.min = caps.MinAudioFile;
    if (caps.MaxAudioFile !== null) file.max = caps.MaxAudioFile;
    if (file.value === '' && caps.MinAudioFile !== null) file.value = caps.MinAudioFile;
  }
}

window.addEventListener('DOMContentLoaded', function initMonitorActions() {
  document.querySelectorAll('tr.monitorActionRow').forEach(function(row) {
    updateMonitorActionRow(row);
    row.querySelectorAll('select').forEach(function(el) {
      el.addEventListener('change', function() {
        updateMonitorActionRow(row);
      });
    });
  });
});
