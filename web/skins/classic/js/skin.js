//
// ZoneMinder base static javascript file, $Date$, $Revision$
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
// This file should only contain static JavaScript and no php.
// Use skin.js.php for JavaScript that need pre-processing
//

var panZoomEnabled = true; //Add it to settings in the future
var expiredTap; //Time between touch screen clicks. Used to analyze double clicks
var shifted = false;
var ctrled = false;
var alted = false;
var mainContent = document.getElementById('content');
var timeOutExtruderChange;
var lightbox;

const showExtruderPanelOnMouseHover = false;
const NAVBAR_RELOAD = document.getElementById('reload'); // Top panel with statistics
// Set by a view that reloads itself in place of navigating (the event view moving to the next
// event), so the page-leave roll-up in addListenerGlobalBeforeunload() is skipped.
var skipPageLeaveAnimation = false;
const BTN_COLLAPSE = document.getElementById('btn-collapse'); // Button to switch the menu view collapsed/expanded
const SIDEBAR_MAIN = document.getElementById('sidebarMain'); // Left Sidebar with Menu
const SIDEBAR_MAIN_EXTRUDER = document.getElementById('extruderLeft'); // Sliding extruder panel from the left Sidebar
const PLACEHOLDER_IMAGE = "data:image/gif;base64,R0lGODlhAQABAAAAACH5BAEAAAAALAAAAAABAAEAAAI="; // Transparent GIF 1 pixel

function checkSize() {
  if ( 0 ) {
    if (window.outerHeight) {
      let w = window.outerWidth;
      const prevW = w;
      let h = window.outerHeight;
      const prevH = h;
      if (h > screen.availHeight) {
        h = screen.availHeight;
      }
      if (w > screen.availWidth) {
        w = screen.availWidth;
      }
      if (w != prevW || h != prevH) {
        window.resizeTo(w, h);
      }
    }
  }
}

// Polyfill for NodeList.prototype.forEach on IE.
if (window.NodeList && !NodeList.prototype.forEach) {
  NodeList.prototype.forEach = Array.prototype.forEach;
}

window.addEventListener("DOMContentLoaded", function onSkinDCL() {
  document.querySelectorAll("form.validateFormOnSubmit").forEach(function(el) {
    el.addEventListener("submit", function onSubmit(evt) {
      if (!validateForm(this)) {
        evt.preventDefault();
      }
    });
  });

  document.querySelectorAll(".zmlink").forEach(function(el) {
    el.addEventListener("click", function onClick(evt) {
      const element = this;
      let url;
      if ( element.hasAttribute("href") ) {
        // <a>
        url = element.getAttribute("href");
      } else {
        // buttons
        url = element.getAttribute("data-url");
      }
      evt.preventDefault();
      // Only navigate to safe schemes; block javascript:/data:/vbscript: URLs
      // in href/data-url so a crafted attribute cannot run script on click.
      try {
        const parsed = new URL(String(url), document.baseURI);
        const proto = parsed.protocol.toLowerCase();
        if (proto === 'http:' || proto === 'https:') {
          window.location.assign(parsed.href);
        }
      } catch {
        // Ignore invalid URLs
      }
    });
  });

  document.querySelectorAll(".pillList a").forEach(function addOnClick(el) {
    el.addEventListener("click", submitTab);
  });

  dataOnClickThis();
  dataOnClick();
  dataOnClickTrue();
  dataOnChangeThis();
  dataOnChange();
  dataOnInput();
  dataOnInputThis();
});

// 'data-on-click-this' calls the global function in the attribute value with the element when a click happens.
function dataOnClickThis() {
  document.querySelectorAll("a[data-on-click-this], button[data-on-click-this], input[data-on-click-this], span[data-on-click-this]").forEach(function attachOnClick(el) {
    var fnName = el.getAttribute("data-on-click-this");
    if ( !window[fnName] ) {
      console.error("Nothing found to bind to " + fnName + " on element " + el.name);
      return;
    }
    el.onclick = window[fnName].bind(el, el);
  });
}

// 'data-on-click' calls the global function in the attribute value with no arguments when a click happens.
function dataOnClick() {
  document.querySelectorAll("i[data-on-click], a[data-on-click], button[data-on-click], input[data-on-click]").forEach(function attachOnClick(el) {
    var fnName = el.getAttribute("data-on-click");
    if ( !window[fnName] ) {
      console.error("Nothing found to bind to " + fnName + " on element " + el.name);
      return;
    }

    el.onclick = function(ev) {
      window[fnName](ev);
    };
  });
  document.querySelectorAll("button[data-on-mousedown]").forEach(function(el) {
    var fnName = el.getAttribute("data-on-mousedown");
    if ( !window[fnName] ) {
      console.error("Nothing found to bind to " + fnName + " on element " + el.name);
      return;
    }

    el.onmousedown = function(ev) {
      window[fnName](ev);
    };
  });
  document.querySelectorAll("button[data-on-mouseup]").forEach(function(el) {
    var fnName = el.getAttribute("data-on-mouseup");
    if ( !window[fnName] ) {
      console.error("Nothing found to bind to " + fnName + " on element " + el.name);
      return;
    }

    el.onmouseup = function(ev) {
      window[fnName](ev);
    };
  });
}

// 'data-on-click-true' calls the global function in the attribute value with no arguments when a click happens.
function dataOnClickTrue() {
  document.querySelectorAll("a[data-on-click-true], button[data-on-click-true], input[data-on-click-true]").forEach(function attachOnClick(el) {
    var fnName = el.getAttribute("data-on-click-true");
    if ( !window[fnName] ) {
      console.error("Nothing found to bind to " + fnName);
      return;
    }
    el.onclick = function() {
      window[fnName](true);
    };
  });
}

// 'data-on-change-this' calls the global function in the attribute value with the element when a change happens.
function dataOnChangeThis() {
  document.querySelectorAll("select[data-on-change-this], input[data-on-change-this]").forEach(function attachOnChangeThis(el) {
    var fnName = el.getAttribute("data-on-change-this");
    if ( !window[fnName] ) {
      console.error("Nothing found to bind to " + fnName);
      return;
    }
    el.onchange = window[fnName].bind(el, el);
  });
}

// 'data-on-change' adds an event listener for the global function in the attribute value when a change happens.
function dataOnChange() {
  document.querySelectorAll("select[data-on-change], input[data-on-change]").forEach(function attachOnChange(el) {
    var fnName = el.getAttribute("data-on-change");
    if ( !window[fnName] ) {
      console.error("Nothing found to bind to " + fnName);
      return;
    }
    el.onchange = window[fnName];
  });
}

// 'data-on-input' adds an event listener for the global function in the attribute value when an input happens.
function dataOnInput() {
  document.querySelectorAll("input[data-on-input]").forEach(function(el) {
    var fnName = el.getAttribute("data-on-input");
    if ( !window[fnName] ) {
      console.error("Nothing found to bind to " + fnName);
      return;
    }
    el.oninput = window[fnName];
  });
}

// 'data-on-input-this' calls the global function in the attribute value with the element when an input happens.
function dataOnInputThis() {
  document.querySelectorAll("input[data-on-input-this]").forEach(function(el) {
    var fnName = el.getAttribute("data-on-input-this");
    if ( !window[fnName] ) {
      console.error("Nothing found to bind to " + fnName);
      return;
    }
    el.oninput = window[fnName].bind(el, el);
  });
}

function openEvent( eventId, eventFilter ) {
  var url = '?view=event&eid='+eventId;
  if ( eventFilter ) {
    url += eventFilter;
  }
  window.location.assign(url);
}

function openFrames( eventId ) {
  var url = '?view=frames&eid='+eventId;
  window.location.assign(url);
}

function openFrame( eventId, frameId, width, height ) {
  var url = '?view=frame&eid='+eventId+'&fid='+frameId;
  window.location.assign(url);
}

function windowToFront() {
  top.window.focus();
}

function closeWindow() {
  top.window.close();
}

function refreshWindow() {
  window.location.reload( true );
}
function backWindow() {
  window.history.back();
}

function refreshParentWindow() {
  if ( refreshParent ) {
    if ( window.opener ) {
      if ( refreshParent == true ) {
        window.opener.location.reload( true );
      } else {
        window.opener.location.href = refreshParent;
      }
    }
  }
}

if ( currentView != 'none' && currentView != 'login' ) {
  const t = "AJAX execution error: ";
  $j.ajaxSetup({
    timeout: AJAX_TIMEOUT, //sets timeout for all getJSON.
    error: function(jqXHR, exception) {
      if (exception === 'parsererror') {
        console.trace(t + '"Requested JSON parse failed."');
      } else if (exception === 'timeout') {
        console.trace(t + '"Time out error."');
      } else if (jqXHR.status === 0 && exception !== 'timeout') {
        console.trace(t + '"Not connection Verify Network."');
      } else if (jqXHR.status == 404) {
        console.trace(t + '"Requested page not found [404]."');
      } else if (jqXHR.status == 500) {
        console.trace(t + '"Internal Server Error [500]."');
      } else {
        console.trace(t + '"Uncaught Error."');
        console.log('jqXHR.responseText:', jqXHR.responseText);
        console.log('exception:', exception);
      }
    }
  });

  $j(document).ready(function() {
    // List of functions that are allowed to be called via the value of an object's DOM attribute.
    const safeFunc = {
      drawGraph: function() {
        if (typeof drawGraph !== 'undefined' && $j.isFunction(drawGraph)) drawGraph();
      },
      refreshWindow: function() {
        if (typeof refreshWindow !== 'undefined' && $j.isFunction(refreshWindow)) refreshWindow();
      },
      changeScale: function() {
        if (typeof changeScale !== 'undefined' && $j.isFunction(changeScale)) changeScale();
      },
      applyChosen: function() {
        if (typeof applyChosen !== 'undefined' && $j.isFunction(applyChosen)) applyChosen();
      }
    };

    // Load the Logout and State modals into the dom
    $j('#logoutButton').click(clickLogout);
    if ( canEdit.System ) $j('#stateModalBtn').click(getStateModal);

    // Trigger autorefresh of the widget bar stats on the navbar. A refresh
    // time of 0 means off; setInterval would treat it as "as fast as possible".
    if ( $j('.navbar').length && navBarRefresh > 0 ) {
      setInterval(getNavBar, navBarRefresh);
    }
    // Update zmBandwidth cookie when the user makes a selection from the dropdown
    bwClickFunction();
    // Update update reminders when the user makes a selection from the dropdown
    reminderClickFunction();
    // Manage the widget bar minimize chevron
    $j("#flip").click(navbarTwoFlip);
    $j("#flipNarrow").click(navbarTwoFlip);

    function navbarTwoFlip() {
      const navbarTwo = $j("#navbar-two");
      navbarTwo.slideToggle("slow");
      const flip = $j("#flip");
      if ( flip.html() == 'keyboard_arrow_down' ) {
        flip.html('keyboard_arrow_right');
        setCookie('zmHeaderFlip', 'hidden');
      } else {
        flip.html('keyboard_arrow_down');
        setCookie('zmHeaderFlip', 'shown');
      }
    }

    // Manage visible object & control button (when pressing a button)
    $j("[data-flip-control-object]").click(function() {
      const _this_ = $j(this);
      const objIconButton = _this_.find("i");
      const obj = $j(_this_.attr('data-flip-control-object'));

      changeButtonIcon(_this_, objIconButton);

      const nameFuncBefore = _this_.attr('data-flip-control-run-before-func') ? _this_.attr('data-flip-control-run-before-func') : null;
      const nameFuncAfter = _this_.attr('data-flip-control-run-after-func') ? _this_.attr('data-flip-control-run-after-func') : null;
      const nameFuncAfterComplet = _this_.attr('data-flip-control-run-after-complet-func') ? _this_.attr('data-flip-control-run-after-complet-func') : null;

      if (nameFuncBefore) {
        $j.each(nameFuncBefore.split(' '), function(i, nameFunc) {
          if (typeof safeFunc[nameFunc] === 'function') safeFunc[nameFunc]();
        });
      }
      if (!_this_.attr('data-on-click-true')) {
        obj.slideToggle("fast", function() {
          if (nameFuncAfterComplet) {
            $j.each(nameFuncAfterComplet.split(' '), function(i, nameFunc) {
              if (typeof safeFunc[nameFunc] === 'function') safeFunc[nameFunc]();
            });
          }
        });
      }
      if (nameFuncAfter) {
        $j.each(nameFuncAfter.split(' '), function(i, nameFunc) {
          if (typeof safeFunc[nameFunc] === 'function') safeFunc[nameFunc]();
        });
      }
    });

    // Manage visible filter bar & control button (after document ready)
    $j("[data-flip-control-object]").each(function() { //let's go through all objects (buttons) and set icons
      const _this_ = $j(this);
      const cookie = getCookie('zmFilterBarFlip'+_this_.attr('data-flip-control-object'));
      const initialStateIcon = _this_.attr('data-initial-state-icon'); //"visible"=Opened block , "hidden"=Closed block or "undefined"=use cookie
      const objIconButton = _this_.find("i");
      const obj = $j(_this_.attr('data-flip-control-object'));

      if (obj.parent().css('display') != 'block') {
        obj.wrap('<div style="display: block"></div>');
      }

      // initialStateIcon takes priority. If there is no cookie, we assume that it is 'visible'
      const stateIcon = (initialStateIcon) ? initialStateIcon : ((cookie == 'hidden') ? 'hidden' : 'visible');
      if (objIconButton.is('[class~="material-icons"]')) { // use material-icons
        if (stateIcon == 'hidden') {
          objIconButton.html(objIconButton.attr('data-icon-hidden'));
          obj.addClass('hidden-shift'); //To prevent jerking when running the "Chosen" script, it is necessary to make the block visible to JS, but invisible to humans!
        } else {
          objIconButton.html(objIconButton.attr('data-icon-visible'));
          obj.removeClass('hidden-shift');
        }
      } else if (objIconButton.is('[class*="fa-"]')) { //use Font Awesome
        if (stateIcon == 'hidden') {
          objIconButton.addClass(objIconButton.attr('data-icon-hidden'));
          obj.addClass('hidden-shift'); //To prevent jerking when running the "Chosen" script, it is necessary to make the block visible to JS, but invisible to humans!
        } else {
          objIconButton.addClass(objIconButton.attr('data-icon-visible'));
          obj.removeClass('hidden-shift');
        }
      }
    });

    // Autoclose the hamburger button if the end user clicks outside the button
    $j(document).click(function(event) {
      var target = $j(event.target);
      var _mobileMenuOpen = $j("#main-header-nav").hasClass("show");
      if (_mobileMenuOpen === true && !target.hasClass("navbar-toggler")) {
        $j("button.navbar-toggler").click();
      }
    });
    // Manage the optionhelp links
    $j(".optionhelp").click(function(evt) {
      $j.getJSON(thisUrl + '?request=modal&modal=optionhelp&ohndx=' + evt.target.id)
          .done(optionhelpModal)
          .fail(logAjaxFail);
    });

    applyChosen();
  });

  /*
  * params{visibility: null "visible" or "hidden"} - state of the panel before pressing button
  */
  function changeButtonIcon(pressedBtn, target, params) {
    const visibility = (!params) ? null : params.visibility;
    const objIconButton = pressedBtn.find("i");
    const obj = $j(pressedBtn.attr('data-flip-control-object'));
    if ((visibility == "visible") || (obj.is(":visible") && !obj.hasClass("hidden-shift"))) {
      if (objIconButton.is('[class~="material-icons"]')) { // use material-icons
        objIconButton.html(objIconButton.attr('data-icon-hidden'));
      } else if (objIconButton.is('[class*="fa-"]')) { //use Font Awesome
        objIconButton.removeClass(objIconButton.attr('data-icon-visible')).addClass(objIconButton.attr('data-icon-hidden'));
      }
      setCookie('zmFilterBarFlip'+pressedBtn.attr('data-flip-control-object'), 'hidden');
    } else { //hidden
      obj.removeClass('hidden-shift').addClass('hidden'); //It is necessary to make the block invisible both for JS and for humans
      if (objIconButton.is('[class~="material-icons"]')) { // use material-icons
        objIconButton.html(objIconButton.attr('data-icon-visible'));
      } else if (objIconButton.is('[class*="fa-"]')) { //use Font Awesome
        objIconButton.removeClass(objIconButton.attr('data-icon-hidden')).addClass(objIconButton.attr('data-icon-visible'));
      }
      setCookie('zmFilterBarFlip'+pressedBtn.attr('data-flip-control-object'), 'visible');
    }
  }

  // After retieving modal html via Ajax, this will insert it into the DOM
  function insertModalHtml(name, html) {
    if (!html) {
      console.error('No html received for modal ' + name);
      return $j('#' + name);
    }
    let modal = $j('#' + name);

    if (modal.length) {
      modal.replaceWith(html);
    } else {
      $j('body').append(html);
      modal = $j('#' + name);
    }
    return modal;
  }

  // Show the server's message when a modal request comes back as an error
  function modalReplyFailed(evt, jqxhr, settings) {
    if (!settings || !settings.url || settings.url.indexOf('request=modal') === -1) return;
    const reply = jqxhr && jqxhr.responseJSON;
    if (reply && reply.result == 'Error') {
      alert(reply.message || 'Unable to load the dialog.');
    }
  }
  $j(document).ajaxSuccess(modalReplyFailed);

  // Manage the modal html we received after user clicks help link
  function optionhelpModal(data) {
    insertModalHtml('optionhelp', data.html);
    $j('#optionhelp').modal('show');

    // Manage the CLOSE optionhelp modal button
    document.getElementById("ohCloseBtn").addEventListener("click", function onOhCloseClick(evt) {
      $j('#optionhelp').modal('hide');
    });
  }

  function getNavBar() {
    $j.getJSON(zmAuth.appendTo(thisUrl + '?view=request&request=status&entity=navBar'))
        .done(setNavBar)
        .fail(function(jqxhr, textStatus, error) {
          console.log("Request Failed: " + textStatus + ", " + error);
          // A dead session/hash returns 401; go straight to login rather than
          // reloading in a loop. Transient errors (network/timeout) are left to
          // the next poll.
          if (authFailureAction(jqxhr.status) == 'login') {
            goToLogin();
          }
        });
  }

  function setNavBar(data) {
    if (!data) {
      console.error("No data in setNavBar");
      return;
    }
    zmAuth.update(data);
    // The remaining keys are navbar widgets; drop the credential so the loop
    // below doesn't go looking for elements named after it.
    delete data.auth;
    delete data.auth_relay;
    // iterate through all the keys then update each element id with the same name
    for (const key of Object.keys(data)) {
      if ( $j('#'+key).hasClass("show") ) continue; // don't update if the user has the dropdown open
      if (key == 'getLogStatusHTML') {
        const getLogHTML = [];
        const logState = data[key];
        const _class = (logState == 'ok') ? 'text-success' : (logState == 'alert' ? 'text-warning' : ((logState == 'alarm' ? 'text-danger' : '')));
        getLogHTML.push(document.querySelector('#getLogHTML a'));
        getLogHTML.push(document.querySelector('#getLogIconHTML a span')); // Navbar Type = Collapsed
        getLogHTML.push(document.querySelector('#logState')); // Log page
        for (let i = 0; i < getLogHTML.length; i++) {
          if (getLogHTML[i] === null) continue;
          getLogHTML[i].classList.remove('text-success', 'text-warning', 'text-danger');
          getLogHTML[i].classList.add(_class);
        }
        continue;
      }
      if ( $j('#'+key).length ) $j('#'+key).replaceWith(data[key]);
      if ( key == 'getBandwidthHTML' ) bwClickFunction();
    }
  }

  // Re-validate auth when the tab becomes visible again after being hidden or
  // slept; onAuthVisible (auth-helpers.js) refreshes the hash and repaints, or
  // redirects to login on a dead session. Wired here so it only runs for the
  // authenticated views. pageshow covers bfcache restores (Firefox/Chromium/
  // Android) and refocus.
  document.addEventListener('visibilitychange', onAuthVisible);
  window.addEventListener('pageshow', onAuthVisible);
} // end if ( currentView != 'none' && currentView != 'login' )

//Shows a message if there is an error in the streamObj or the stream doesn't exist.  Returns true if error, false otherwise.
function checkStreamForErrors(funcName, streamObj) {
  if ( !streamObj ) {
    zmError(funcName+': stream object was null');
    return true;
  }
  if ( streamObj.responseJSON ) {
    if (streamObj.responseJSON.result == "Error") {
      zmError(funcName+' stream error: '+streamObj.responseJSON.message);
      return true;
    }
  } else if ( streamObj.result == "Error" ) {
    zmError(funcName+' stream error: '+streamObj.message);
    return true;
  }
  return false;
}

function formatSeconds(seconds, round='') {
  let timeSecs = '';
  if ( seconds < 10 ) {
    timeSecs = '0'+ ((round) ? seconds.toFixed(round) : seconds.toString().substr( 0, 4 ));
  } else {
    timeSecs = (round) ? seconds.toFixed(round) : seconds.toString().substr( 0, 5 );
  }
  return timeSecs;
}

function secsToTime(seconds, round='') {
  let timeString = "--";
  // Round before splitting into minutes and seconds, otherwise 119.97 at one
  // decimal place becomes "1:60.0" and 69.996 at two becomes "1:010.00".
  if (round) seconds = Number(seconds.toFixed(round));
  if ( seconds < 60 ) {
    timeString = (round) ? seconds.toFixed(round) : seconds.toString(10);
  } else if ( seconds < 60*60 ) {
    const timeMins = parseInt(seconds/60);
    const timeSecs = formatSeconds(seconds%60, round);
    timeString = timeMins+":"+timeSecs;
  } else {
    const timeHours = parseInt(seconds/3600);
    var timeMins = parseInt((seconds%3600)/60);
    const timeSecs = formatSeconds(seconds%60, round);
    if ( timeMins < 10 ) {
      timeMins = '0'+timeMins;
    }
    timeString = timeHours+":"+timeMins+":"+timeSecs;
  }
  return timeString;
}

// Timeline/epoch helpers. ZoneMinder stores and displays times in the server's
// timezone (matching how events are recorded), not the browser's. Formatting
// epoch seconds in the browser timezone shows the wrong wall clock time when the
// two differ, so anchor to the server timezone here. refs #4977
// Requires luxon's DateTime (loaded globally as `DateTime`), the ZM_TIMEZONE
// constant (from skin.js.php) and, as a fallback, server_utc_offset (from the
// montagereview view).
function serverTimeZone() {
  if (typeof ZM_TIMEZONE !== 'undefined' && ZM_TIMEZONE) return ZM_TIMEZONE;
  // ZM_TIMEZONE not configured: fall back to the fixed offset the server
  // reported at page load (does not follow DST, but keeps display consistent).
  if (typeof server_utc_offset !== 'undefined') {
    const sign = server_utc_offset < 0 ? '-' : '+';
    const abs = Math.abs(server_utc_offset);
    const hh = ('0' + Math.floor(abs / 3600)).slice(-2);
    const mm = ('0' + Math.floor((abs % 3600) / 60)).slice(-2);
    return 'UTC' + sign + hh + ':' + mm;
  }
  return 'local';
}

// Parse a 'yyyy-MM-dd HH:mm:ss' string (server-local wall clock) into a luxon
// DateTime anchored to the server timezone.
function inputstr2dt(str) {
  return DateTime.fromFormat(str, 'yyyy-MM-dd HH:mm:ss', {zone: serverTimeZone()});
}

// Format epoch seconds as 'yyyy-MM-ddTHH:mm:ss' in the server timezone.
function secs2inputstr(s) {
  if (!parseInt(s)) {
    console.warn("Invalid value for " + s + " seconds");
    return '';
  }
  const dt = DateTime.fromSeconds(parseInt(s), {zone: serverTimeZone()});
  if (!dt.isValid) {
    console.warn("No valid date for " + s + " seconds");
    return '';
  }
  return dt.toFormat("yyyy-MM-dd'T'HH:mm:ss");
}

// Format epoch seconds as 'yyyy-MM-dd HH:mm:ss' in the server timezone.
function secs2dbstr(s) {
  if (!parseInt(s)) {
    console.warn("Invalid value for " + s + " seconds");
    return '';
  }
  const dt = DateTime.fromSeconds(parseInt(s), {zone: serverTimeZone()});
  if (!dt.isValid) {
    console.warn("No valid date for " + s + " seconds");
    return '';
  }
  return dt.toFormat('yyyy-MM-dd HH:mm:ss');
}

// Resubmit contentForm without saving, so the view re-renders for a value that
// changes which fields it should show. The monitor view's Method select is the
// only thing that uses it.
//
// The tab to come back on travels in contentForm's hidden "tab" field, which
// is what the view reads out of $_REQUEST. This used to do
// form.attr('tab', tab), which set an attribute named "tab" on the <form>
// element and had no effect whatever: an attribute on a form is not a
// submitted value.
//
// It is not written here at all now, rather than written correctly, because
// the value it was being given is the wrong one. data-tab-name holds the tab
// the page loaded on, while the hidden field holds the tab that is on screen:
// the view writes it, and on the monitor view the pill handler keeps it in
// step as tabs are clicked. Assigning the attribute's value would have undone
// that tracking and sent anyone who had switched tabs back to the one they
// arrived on -- the bug this looks like it would fix.
//
// It went unnoticed for the same reason it was harmless: until something
// tracked tab changes, the two always agreed.
//
// $j(...).submit() rather than the element's own submit(), so contentForm's
// submit handler still runs -- it validates the form and blanks the password
// fields, and a native submit skips both.
function submitTab(evt) {
  var form = $j('#contentForm');
  form.attr('action', '');
  form.submit();
  evt.preventDefault();
}

// Called by 'data-on-change=submitThisForm' for Select and in Montage page when date/time changes
function submitThisForm(param = null) {
  var form = this.form;
  var filter = null; // The filter that we previously moved to the left sidebar menu
  if (!form && param && typeof param === 'object' && 'tagName' in param) {
    if (param.tagName == 'FORM') { // A form can be passed as a parameter.
      form = param;
    } else if (param.form) {
      form = param.form;
    }
  }
  if (navbar_type == 'left' && filter_settings_position != 'inline' && !form) {
    if (currentView == 'console') {
      // We get the form that we process
      form = document.getElementById('monitorFiltersForm');
      // We get a filter
      filter = document.getElementById('fbpanel');
    } else if (currentView == 'montage') {
      form = document.getElementById('monitorFiltersForm');
      // Filter is inside the form.
    } else if (currentView == 'montagereview') {
      form = document.getElementById('montagereview_form');
      filter = document.getElementById('filterMontagereview');
    } else if (currentView == 'watch') {
      form = document.querySelector('#wrapperFilter form');
    }
  }

  if ( ! form ) {
    console.log("No this.form.  element with onchange is not in a form", this, param);
    return;
  }
  if (filter && navbar_type == 'left') {
    // Let's hide the old filter so that it doesn't appear during the transfer...
    filter.style.display = 'none';
    // We return the filter to its place in the form, since in the left side menu the filter should always be inside the form.
    // Skip if filter is already an ancestor of form (e.g. console: #fbpanel > #monitorFiltersForm), which would cause HierarchyRequestError.
    if (!filter.contains(form)) {
      form.prepend(filter);
    }
  }
  if (param && typeof param === 'string') { //ON WATCH PAGE WHEN SELECTING A MONITOR, the object is transferred as PARAM!!!
    var uri = "?" + $j(form).serialize() + param;
    window.location = uri;
  } else {
    if (form.id == 'montagereview_form' && typeof carryDisplayStateInForm === 'function') {
      carryDisplayStateInForm(form);
    }
    form.submit();
  }
}

/**
 * Keep a select-all checkbox in line with the rows it describes.
 * @param {Element} headerCheckbox The select all/none checkbox.
 */
function syncFormCheckboxHeader( headerCheckbox ) {
  const name = headerCheckbox.getAttribute("data-checkbox-name");
  const form = headerCheckbox.form;
  let count = 0;
  let checked = 0;
  for (let i = 0, len=form.elements.length; i < len; i++) {
    if (form.elements[i].name.indexOf(name) == 0) {
      count++;
      if (form.elements[i].checked) checked++;
    }
  }
  headerCheckbox.checked = count > 0 && checked == count;
  headerCheckbox.indeterminate = checked > 0 && checked < count;
}

/**
 * @param {Element} headerCheckbox The select all/none checkbox that was just toggled.
 * @param {DOMString} name The name of the checkboxes to toggle.
 */
function updateFormCheckboxesByName( headerCheckbox ) {
  const name = headerCheckbox.getAttribute("data-checkbox-name");
  const form = headerCheckbox.form;
  const checked = headerCheckbox.checked;
  // Rows are only actionable for a user allowed to delete them.
  if (typeof canEdit == 'undefined' || canEdit.System) {
    for (let i = 0, len=form.elements.length; i < len; i++) {
      if (form.elements[i].name.indexOf(name) == 0) {
        form.elements[i].checked = checked;
      }
    }
  }
  setButtonStates(headerCheckbox);
}

// Enable or disable the form's Delete button from the Mark checkboxes. A null
// name means the table has no rows left to mark, so the button is disabled.
function updateDeleteButton( form, name ) {
  var checked = false;
  if ( form && name ) {
    for ( let i = 0; i < form.elements.length; i++ ) {
      if ( form.elements[i].name == name && form.elements[i].checked ) {
        checked = true;
        break;
      }
    }
  }
  let btn = form ? form.deleteBtn : null;
  if (!btn) btn = document.getElementById('deleteBtn');
  if (btn) btn.disabled = !checked;
}

function configureDeleteButton( element ) {
  updateDeleteButton(element.form, element.name);
}

// bootstrap-table rebuilds the tbody from the row data it cached at init when
// it sorts or a column is toggled. That data holds the cells' HTML, so the Mark
// checkboxes return unchecked and without the onclick dataOnClickThis()
// attached at page load, while the Delete button keeps its old enabled state.
// Re-attach the handlers and reconcile the button with the rebuilt rows.
function refreshMarkedTable( table ) {
  dataOnClickThis();
  if ( !table ) return;
  const mark = table.querySelector('input[data-on-click-this="configureDeleteButton"]');
  updateDeleteButton(table.closest('form'), mark ? mark.name : null);
}

function confirmDelete( message ) {
  return ( confirm( message?message:'Are you sure you wish to delete?' ) );
}

// Load the Delete Confirmation Modal HTML via Ajax call
function getDelConfirmModal(key, title, formName=null) {
  $j.getJSON(thisUrl, {
    request: 'modal',
    modal: 'delconfirm',
    key: key,
    title: title
  })
      .done(function(data) {
        insertModalHtml('deleteConfirm', data.html);
        $j('#deleteConfirm').modal('show');
        document.getElementById("delConfirmBtn").addEventListener("click", function onDelConfirmClick(evt) {
          $j('#deleteConfirm').modal('hide');
          if (!formName) {
            if (typeof manageDelConfirmModalBtns === "function") {
              manageDelConfirmModalBtns();
            }
          } else {
            const form = document.querySelector('form[name="'+formName+'"]');
            if (form) {
              if (currentView == 'groups') form.elements['action'].value = 'delete';
              submitThisForm(form);
            } else {
              console.warn(`Form with name=${formName} not found.`);
            }
          }
        }, {once: true});
      })
      .fail(logAjaxFail);
}

window.addEventListener( 'DOMContentLoaded', checkSize );

// Render a monitor's label format, a strftime pattern such as "%N - %d/%m/%y %H:%M:%S", for a luxon
// DateTime the way zmc draws it on the frame. Each %X is formatted on its own and everything else is
// copied as is, so letters and apostrophes in the literal text or the monitor name are never read as
// luxon tokens (luxon 3.4 has no way to print an apostrophe from a format string).
function formatLabel(LabelFormat, monitorName, dt) {
  const tokens = {
    'a': 'ccc',
    'A': 'cccc',
    'b': 'LLL',
    'B': 'LLLL',
    'd': 'dd',
    'e': 'd',
    'F': 'yyyy-MM-dd',
    'H': 'HH',
    'I': 'hh',
    'j': 'ooo',
    'k': 'H',
    'l': 'h',
    'm': 'MM',
    'M': 'mm',
    'p': 'a',
    'r': 'hh:mm:ss a',
    'S': 'ss',
    'u': 'E',
    'W': 'WW',
    'y': 'yy',
    'Y': 'yyyy',
    'z': 'ZZZ',
    'Z': 'ZZZZ'};
  return LabelFormat.replace(/%(.)|%$/g, (m, k) => {
    if (k === 'N') return monitorName;
    if (k === '%') return '%';
    // zmc fills %Q with the trigger show text, which the event page does not
    // have; leave it out rather than printing the code into the caption.
    if (k === 'Q') return '';
    // strftime counts Sunday as 0, luxon as 7
    if (k === 'w') return String(dt.weekday % 7);
    // zmc's %f is hundredths of a second
    if (k === 'f') return String(Math.floor(dt.millisecond / 10)).padStart(2, '0');
    return tokens[k] !== undefined ? dt.toFormat(tokens[k]) : m;
  });
}

function addVideoTimingTrack(video, LabelFormat, monitorName, duration, startTime) {
  // Updated for Video.js 8.x API
  if (!vid || !vid.textTracks || !vid.textTracks().length) {
    console.warn('addVideoTimingTrack: No text tracks available');
    return;
  }

  var track = vid.textTracks()[0];
  if (!track) {
    console.warn('addVideoTimingTrack: Text track not found');
    return;
  }

  // StartDateTime is the server's wall clock as 'yyyy-MM-dd HH:mm:ss'. English names match the label zmc
  // draws on the frame.
  const opts = {zone: serverTimeZone(), locale: 'en-US'};
  let cueTime = DateTime.fromSQL(startTime, opts);
  if (!cueTime.isValid) cueTime = DateTime.fromISO(startTime, opts);

  // In Video.js 8, we need to add cues using the addCue method
  for (let i = 0; i <= duration; i++) {
    var cue = new VTTCue(i, i + 1, formatLabel(LabelFormat, monitorName, cueTime));
    cue.id = i;
    try {
      track.addCue(cue);
    } catch (e) {
      console.warn('Failed to add cue:', e);
    }
    cueTime = cueTime.plus({seconds: 1});
  }
}

var resizeTimer;

function endOfResize(e) {
  clearTimeout(resizeTimer);
  resizeTimer = setTimeout(function() {
    setCookie('zmBrowserSizes', JSON.stringify({
      innerWidth: window.innerWidth,
      innerHeight: window.innerHeight,
      outerWidth: window.outerWidth,
      outerHeight: window.outerHeight,
    }));
    if (typeof changeScale !== 'undefined' && $j.isFunction(changeScale)) {
      //Only for scaleToFit
      changeScale();
    }
    isNavbarOverflown();
  }, 250);
}
window.onresize = endOfResize;

/* scaleToFit
 *
 * Tries to figure out the available space to fit an image into
 * Uses the #content element
 * figures out where bottomEl is in the viewport
 * does calculations
 * scaleEl is the thing to be scaled, should be a jquery object and should have height
 * */
function scaleToFit(baseWidth, baseHeight, scaleEl, bottomEl, container, panZoomScale = 1) {
  //$j(window).on('resize', endOfResize); //set delayed scaling when Scale to Fit is selected
  if (!container || !container.length) container = $j('#content');
  if (!container.length) {
    console.error("No container found");
    return;
  }

  const ratio = baseWidth / baseHeight;
  const viewPort = $j(window);
  // jquery does not provide a bottom offset, and offset does not include margins.  outerHeight true minus false gives total vertical margins.
  var bottomLoc = 0;
  const content = $j("#content");
  const scrollTop = (content.length > 0) ? content.scrollTop() : 0; // Watch page may have Scroll when Stream changes
  if (bottomEl !== false) {
    if (!bottomEl || !bottomEl.length) {
      if (container[0] && container[0].lastElementChild) {
        bottomEl = $j(container[0].lastElementChild);
      } else {
        bottomEl = false;
      }
    }
    if (bottomEl && bottomEl.length) {
      bottomLoc = bottomEl.offset().top + (bottomEl.outerHeight(true) - bottomEl.outerHeight()) + bottomEl.outerHeight(true) + scrollTop;
      console.log("bottomLoc: " + bottomEl.offset().top + " + (" + bottomEl.outerHeight(true) + ' - ' + bottomEl.outerHeight() +') + '+bottomEl.outerHeight(true) + '='+bottomLoc);
    }
  }
  let newHeight = viewPort.height() - (bottomLoc - scaleEl.outerHeight(true));
  let newWidth = ratio * newHeight;

  if (newHeight < 0 || newWidth > container.width()) {
    // Doesn't fit on screen anyways?
    newWidth = container.width();
    newHeight = newWidth / ratio;
  }
  let autoScale = Math.round(newWidth / baseWidth * SCALE_BASE * panZoomScale);
  // Floor to nearest value % 5. THe 5 is somewhat arbitrary.  The point is that scaling by 88% is not better than 85%. Perhaps it should be to the nearest 10.  Or 25 even.
  autoScale = 5 * Math.floor(autoScale / 5);
  if (autoScale < 10) autoScale = 10;
  console.log(`container.height=${container.height()}, newWidth=${newWidth}, newHeight=${newHeight}, container width=${container.width()}, autoScale=${autoScale}`);
  return {width: Math.floor(newWidth), height: Math.floor(newHeight), autoScale: autoScale};
}

function setButtonState(element_id, btnClass) {
  var element = document.getElementById(element_id);
  if ( element ) {
    element.className = btnClass;
    if (btnClass == 'unavail' || (btnClass == 'active' && (element.id == 'pauseBtn' || element.id == 'playBtn'))) {
      element.disabled = true;
    } else {
      element.disabled = false;
    }
  } else {
    console.log('Element was null or not found in setButtonState. id:'+element_id);
  }
}

function isJSON(str) {
  if (typeof str !== 'string') return false;
  try {
    const result = JSON.parse(str);
    const type = Object.prototype.toString.call(result);
    return type === '[object Object]' || type === '[object Array]'; // We only pass objects and arrays
  } catch {
    return false; // This is also not JSON
  }
}

// Cookies holding an absolute date range. They are shared between the events
// list and montage review (refs #4976), but do not age well: kept for decades by
// the default below, a window picked months ago is restored on a bare page load
// and the view opens on a range with no events. Session scope keeps the sharing
// and lets a new session fall back to the last hour.
const sessionCookies = ['zmFilter_StartDateTime', 'zmFilter_EndDateTime'];

function setCookie(name, value, seconds) {
  var newValue = (typeof value === 'string' || typeof value === 'boolean') ? value : JSON.stringify(value);
  let expires = "";
  if (seconds) {
    const date = new Date();
    date.setTime(date.getTime() + (seconds*1000));
    expires = "; expires=" + date.toUTCString();
  } else if (sessionCookies.includes(name)) {
    expires = "";
  } else {
    // Max-Age is a duration in seconds counted from now, not an absolute date
    // (RFC 6265 section 5.2.2), so this is roughly 68 years out rather than the
    // January 2038 this comment used to claim. 2^31 - 1 is the largest value
    // that cannot overflow a signed 32bit int in a client that converts it.
    expires = "; max-age=2147483647";
  }
  // Encoded so a ';' or '%' in a typed filter value is not cut off or decoded
  // twice; PHP decodes $_COOKIE and getCookie() below decodes it again.
  // Secure matches zm_setcookie(), which adds it on the same https request, so
  // JS does not downgrade a web cookie the server set with the flag.
  const secure = (typeof window !== 'undefined' && window.location && window.location.protocol === 'https:') ? '; secure' : '';
  document.cookie = name + "=" + encodeURIComponent(newValue || "") + expires + "; path=/; samesite=strict" + secure;
}

/*
* If JSON is stored in cookies, the function will return an array or object of values.
*/
// Select value in a <select>, adding an option for it when the list has none.
// With no matching option jQuery leaves nothing selected and val() is null.
function setSelectValue(select, value, text) {
  select.val(value);
  if (select.val() === null) {
    select.append($j('<option></option>').val(value).text(text === undefined ? value : text));
    select.val(value);
  }
}

function getCookie(name) {
  var nameEQ = name + "=";
  var result = null;
  var ca = document.cookie.split(';');
  for (let i=0; i < ca.length; i++) {
    if (result) break;
    var c = ca[i];
    while (c.charAt(0)==' ') c = c.substring(1, c.length);
    if (c.indexOf(nameEQ) == 0) {
      result = c.substring(nameEQ.length, c.length);
      try {
        result = decodeURIComponent(result);
      } catch {
        // Written before values were encoded and holding a bare '%': keep it as is
      }
      break;
    }
  }
  if (isJSON(result)) result = JSON.parse(result);

  return result;
}

function delCookie(name) {
  document.cookie = name + '=; expires=Thu, 01 Jan 1970 00:00:01 GMT;';
}

// Preview rate for thumbnail hover overlay. Cookie stores value as hundredths (e.g., 500 = 5x speed).
function getPreviewRate() {
  const rate = getCookie('zmPreviewRate');
  return rate ? parseInt(rate, 10) / 100 : 5;
}

function changePreviewRate() {
  const select = document.getElementById('previewRate');
  if (select) {
    setCookie('zmPreviewRate', select.value);
  }
}

function bwClickFunction() {
  $j('.bwselect').click(function() {
    var bwval = $j(this).data('pdsa-dropdown-val');
    setCookie("zmBandwidth", bwval);
    getNavBar();
  });
}

function reminderClickFunction() {
  $j("#dropdown_reminder + .dropdown-menu a").click(function() {
    var option = $j(this).data('pdsa-dropdown-val');
    // The version view has no page, so the response is HTML, not JSON.
    // index.php only runs actions sent by POST; csrf-magic adds the token to it.
    $j.post(thisUrl + '?view=version', {action: 'version', option: option})
        .done(function() {
          window.location.reload(true); // Do a full refresh to update ZM_DYN_LAST_VERSION
        })
        .fail(logAjaxFail);
  });
}

// Load then show the "You No Permission" error modal
function enoperm() {
  $j.getJSON(thisUrl + '?request=modal&modal=enoperm')
      .done(function(data) {
        insertModalHtml('ENoPerm', data.html);
        $j('#ENoPerm').modal('show');

        // Manage the CLOSE optionhelp modal button
        document.getElementById("enpCloseBtn").addEventListener("click", function onENPCloseClick(evt) {
          $j('#ENoPerm').modal('hide');
        });
      })
      .fail(logAjaxFail);
}

function getLogoutModal() {
  $j.getJSON(thisUrl + '?request=modal&modal=logout')
      .done(function(data) {
        if (data['result'] != 'Ok') {
          alert('Failed to load logout modal. See javascript console for details.');
          console.log(data);
        } else {
          insertModalHtml('modalLogout', data.html);
          manageModalBtns('modalLogout');
          clickLogout();
        }
      })
      .fail(logAjaxFail);
}
function clickLogout() {
  const modalLogout = $j('#modalLogout');

  if (!modalLogout.length) {
    getLogoutModal();
    return;
  }
  modalLogout.modal('show');
}

function getStateModal() {
  $j.getJSON(thisUrl + '?request=modal&modal=state')
      .done(function(data) {
        insertModalHtml('modalState', data.html);
        $j('#modalState').modal('show');
        manageStateModalBtns();
      })
      .fail(logAjaxFail);
}

function manageStateModalBtns() {
  // Enable or disable the Delete button depending on the selected run state
  $j("#runState").change(function() {
    var runstate = $j(this).val();

    if ( (runstate == 'stop') || (runstate == 'restart') || (runstate == 'start') || (runstate == 'default') ) {
      $j("#btnDelete").prop("disabled", true);
    } else {
      $j("#btnDelete").prop("disabled", false);
    }
  });

  // Enable or disable the Save button when entering a new state
  $j("#newState").keyup(function() {
    var length = $j(this).val().length;
    if ( length < 1 ) {
      $j("#btnSave").prop("disabled", true);
    } else {
      $j("#btnSave").prop("disabled", false);
    }
  });


  // Delete a state
  $j("#btnDelete").click(function() {
    stateStuff('delete', $j("#runState").val());
  });


  // Save a new state
  $j("#btnSave").click(function() {
    stateStuff('save', undefined, $j("#newState").val());
  });

  // Change state
  $j("#btnApply").click(function() {
    stateStuff('state', $j("#runState").val());
  });
}

function stateStuff(action, runState, newState) {
  // the state action will redirect to console
  var formData = {
    'view': 'state',
    'action': action,
    'apply': 1,
    'runState': runState,
    'newState': newState
  };

  $j("#pleasewait").toggleClass("hidden");

  $j.ajax({
    type: 'POST',
    url: thisUrl,
    data: formData,
    dataType: 'html',
    timeout: 0
  }).done(function(data) {
    // A refused save renders its message in the returned console page. Show it
    // in the modal rather than reloading, which would drop it.
    var error = null;
    if (data && data.indexOf('id="error"') !== -1) {
      var doc = new DOMParser().parseFromString(String(data), 'text/html');
      error = doc.getElementById('error');
    }
    if (error) {
      $j('#pleasewait').addClass('hidden');
      $j('#stateError').text(error.textContent || '').removeClass('hidden');
      return;
    }
    location.reload();
  }).fail(function(jqxhr, textStatus, error) {
    // Put the modal back so the user can see it failed and try again.
    $j('#pleasewait').addClass('hidden');
    logAjaxFail(jqxhr, textStatus, error);
  });
}

function strip_html(string) {
  // Parse as HTML and return only the text content. Regex tag-stripping is
  // an incomplete sanitizer (e.g. nested/overlapping tags) and can backtrack;
  // letting the parser extract textContent is both correct and linear.
  const doc = new DOMParser().parseFromString(String(string), 'text/html');
  return doc.body.textContent || '';
}

function escapeHTML(text) {
  if (!text) return text;
  return text.toString()
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
}

function logAjaxFail(jqxhr, textStatus, error) {
  if (jqxhr.statusText == 'abort') {
    console.log('request aborted');
    return;
  }
  if (!jqxhr.responseText) {
    console.log("Ajax request failed.  No responseText.  jqxhr follows:\n", jqxhr);
    return;
  }
  console.log("Request Failed: " + textStatus + ", " + error);
  // Icon: Why strip html and whitespace?  We are just debugging it... it might get sent back to be logged in db etc.. but...
  // we might lose a lot of content here.
  //var responseText = strip_html(jqxhr.responseText).trim(); // strip any html or whitespace from the response
  const responseText = jqxhr.responseText;
  if ( responseText ) console.log("Response Text: " + responseText);
}

// Load the Modal HTML via Ajax call
function getModal(id, parameters, buttonconfig=null) {
  $j.getJSON(thisUrl + '?request=modal&modal='+id+'&'+parameters)
      .done(function(data) {
        if ( !data ) {
          console.error("Get modal returned no data");
          return;
        }

        insertModalHtml(id + 'Modal', data.html);
        buttonconfig ? buttonconfig() : manageModalBtns(id);
        var modal = $j('#'+id+'Modal');
        if ( ! modal.length ) {
          console.log('No modal found');
        }
        $j('#'+id+'Modal').modal('show');
      })
      .fail(logAjaxFail);
}

function showModal(id, buttonconfig=null) {
  var div = $j('#'+id+'Modal');
  if ( ! div.length ) {
    getModal(id, buttonconfig);
  }
  div.modal('show');
}

function manageModalBtns(id) {
  // Manage the CANCEL modal button, note data-dismiss="modal" would work better
  var cancelBtn = document.getElementById(id+"CancelBtn");
  if ( cancelBtn ) {
    document.getElementById(id+"CancelBtn").addEventListener('click', function onCancelClick(evt) {
      $j('#'+id).modal('hide');
    });
  }

  // 'data-on-click-this' calls the global function in the attribute value with the element when a click happens.
  document.querySelectorAll('#'+id+'Modal button[data-on-click]').forEach(function attachOnClick(el) {
    var fnName = el.getAttribute('data-on-click');
    if ( !window[fnName] ) {
      console.error('Nothing found to bind to ' + fnName + ' on element ' + el.name);
      return;
    } else {
      console.log("Setting onclick for " + el.name);
    }
    el.onclick = window[fnName].bind(el, el);
  });
}

function bindButton(selector, action, data, func) {
  var elements = $j(selector);
  if ( !elements.length ) {
    console.log("Nothing found for " + selector);
    return;
  }
  elements.on(action, data, func);
}


function human_filesize(size, precision = 2) {
  var units = Array('B', 'kB', 'MB', 'GB', 'TB', 'PB', 'EB', 'ZB', 'YB');
  var step = 1024;
  var i = 0;
  // NaN (a blank field) would print "NaNB" and Infinity would loop for ever.
  if (!Number.isFinite(size)) return 'n/a';
  while ((size / step) > 0.9 && i < units.length - 1) {
    size = size / step;
    i++;
  }
  var factor = Math.pow(10, precision);
  return (Math.round(size * factor) / factor) + units[i];
}


// Loads the shutdown modal
function getShutdownModal() {
  $j.getJSON(thisUrl + '?request=modal&modal=shutdown')
      .done(function(data) {
        insertModalHtml('shutdownModal', data.html);
        dataOnClickThis();
        $j('#shutdownModal').modal('show');
      })
      .fail(logAjaxFail);
}

function manageShutdownBtns(element) {
  var cmd = element.getAttribute('data-command');
  var when = $j('#when1min').is(':checked') ? '1min' : 'now';
  var respText = $j('#respText');

  $j.getJSON(thisUrl + '?request=shutdown&when=' + when + '&command=' + cmd)
      .done(function(data) {
        respText.removeClass('invisible');
        if ( data.result == 'Error' ) {
          respText.html('<h2>Error</h2>' + data.message);
        } else if ( data.rc ) {
          const lines = [].concat(data.output || []).map(escapeHTML);
          respText.html('<h2>Error</h2>' + lines.join('<br/>'));
        } else {
          $j('#cancelBtn').prop('disabled', cmd == 'cancel');
          if ( cmd == 'cancel' ) {
            respText.html('<h2>Success</h2>Event has been cancelled');
          } else {
            respText.html('<h2>Success</h2>You may cancel this shutdown by clicking ' + cancelString);
          }
        }
      })
      .fail(logAjaxFail);
}

/* Controls the availability of options for selection*/
function manageChannelStream() {
  let select = null;
  let primaryPath_ = null;
  let secondPath_ = null;
  let restream = null;

  if (currentView == 'watch') {
    if (typeof monitorData !== 'undefined') {
      const monitor = monitorData.find((o) => {
        return parseInt(o["id"]) === monitorId;
      });
      if (monitor) {
        primaryPath_ = monitor['Path'];
        secondPath_ = monitor['SecondPath'];
        restream = monitor['Restream'];
      }
      select = document.querySelector('select[name="streamChannel"]');
    } else {
      console.error("No monitorData in watch view");
    }
  } else if (currentView == 'monitor') {
    // Local source doesn't have second path
    const PathInput = document.querySelector('input[name="newMonitor[Path]"]');
    if (PathInput) {
      primaryPath_ = PathInput.value;
    }
    const SecondPathInput = document.querySelector('input[name="newMonitor[SecondPath]"]');
    if (SecondPathInput) {
      secondPath_ = SecondPathInput.value;
    }
    const RestreamInput = document.querySelector('input[name="newMonitor[Restream]"]');
    if (RestreamInput) {
      restream = RestreamInput.checked;
    }
    select = document.querySelector('select[name="newMonitor[StreamChannel]"]');
  }
  if (select) {
    select.querySelectorAll("option").forEach(function(el) {
      if (el.value == 'Secondary' || el.value == 'CameraDirectSecondary') {
        el.disabled = !secondPath_;
      } else if (el.value == 'Restream' || el.value == 'ZoneMinderPrimary') {
        el.disabled = !restream;
      } else if (el.value == 'CameraDirectPrimary') {
        el.disabled = !primaryPath_;
      }
    });

    // If current selection is disabled, auto-select first available option
    const selectedOption = select.options[select.selectedIndex];
    if (selectedOption && selectedOption.disabled) {
      // Prefer CameraDirectPrimary, then first enabled option
      const cameraDirectPrimary = select.querySelector('option[value="CameraDirectPrimary"]:not([disabled])');
      if (cameraDirectPrimary) {
        select.value = 'CameraDirectPrimary';
      } else {
        const firstEnabled = select.querySelector('option:not([disabled])');
        if (firstEnabled) {
          select.value = firstEnabled.value;
        }
      }
    }
    applyChosen(select);
  }
}

// Lazy-load the video-stream custom element for go2rtc overlay support
var _videoStreamLoaded = null;
function ensureVideoStreamLoaded() {
  if (_videoStreamLoaded) return _videoStreamLoaded;

  if (customElements.get('video-stream')) {
    _videoStreamLoaded = Promise.resolve();
  } else {
    _videoStreamLoaded = import('../js/video-stream.js').catch(function(e) {
      console.warn('Failed to load video-stream module:', e);
      _videoStreamLoaded = null;
    });
  }
  return _videoStreamLoaded;
}

// Lazy-load HLS.js for RTSP2Web HLS streaming
var _hlsLoaded = null;
function ensureHlsLoaded() {
  if (_hlsLoaded) return _hlsLoaded;

  if (typeof Hls !== 'undefined') {
    _hlsLoaded = Promise.resolve();
  } else {
    _hlsLoaded = new Promise(function(resolve, reject) {
      const script = document.createElement('script');
      script.src = '../js/hls-1.6.13/hls.min.js';
      script.onload = resolve;
      script.onerror = function() {
        _hlsLoaded = null;
        reject(new Error('Failed to load HLS.js'));
      };
      document.head.appendChild(script);
    });
  }
  return _hlsLoaded;
}

var thumbnail_timeout;

function thumbnail_onmouseover(event) {
  const img = event.target;
  const streamType = img.dataset.streamType;
  const monitorId = img.dataset.monitorId;

  // Legacy go2rtc attributes for backwards compatibility
  const go2rtcSrc = img.getAttribute('go2rtc_src') || img.dataset.go2rtcSrc;
  const go2rtcMid = img.getAttribute('go2rtc_mid') || monitorId;
  const useGo2rtc = streamType === 'go2rtc' || (!streamType && go2rtcSrc && go2rtcMid);

  thumbnail_timeout = setTimeout(function() {
    // Pre-load required modules
    const isLiveStream = Boolean((streamType && monitorId) || useGo2rtc);
    const m3u8Exists = (!isLiveStream) ? checkM3u8File(img.dataset.videoHlsSrc) : false;
    if (useGo2rtc) {
      ensureVideoStreamLoaded();
    } else if (streamType === 'rtsp2web' || m3u8Exists) {
      ensureHlsLoaded();
    }

    // Determine overlay source (priority: live stream > HLS video > mp4 video > MJPEG/still)
    const overlaySrc = determineOverlaySrc(img, streamType, monitorId, useGo2rtc, m3u8Exists);
    if (!overlaySrc) return;

    const overlayDimensions = calculateOverlayDimensions(img);
    if (!overlayDimensions) return;

    createThumbnailOverlay(img, overlaySrc, overlayDimensions, streamType, monitorId, go2rtcSrc, go2rtcMid, useGo2rtc, m3u8Exists);
  }, 250);
}

function determineOverlaySrc(img, streamType, monitorId, useGo2rtc, m3u8Exists) {
  const useLiveStream = streamType && monitorId;
  if (useLiveStream || useGo2rtc) return 'live';

  if (m3u8Exists && currentView !== 'frames') {
    return img.dataset.videoHlsSrc;
  }

  const videoSrc = img.getAttribute('video_src');
  if (videoSrc && currentView !== 'frames') return videoSrc;

  if (currentView === 'frames') return img.getAttribute('full_img_src');

  const streamSrc = img.getAttribute('stream_src');
  return streamSrc;
}

/*
* obj - an object of type VIDEO or IMG. VIDEO takes precedence.
*/
function calculateOverlayDimensions(obj) {
  const imgWidth = obj.videoWidth || obj.naturalWidth || obj.width;
  const imgHeight = obj.videoHeight || obj.naturalHeight || obj.height;

  if (!imgWidth || !imgHeight) return null;

  const aspectRatio = imgWidth / imgHeight;
  const maxWidth = window.innerWidth * 0.6;
  const maxHeight = window.innerHeight * 0.7;

  let width = maxWidth;
  let height = width / aspectRatio;
  if (height > maxHeight) {
    height = maxHeight;
    width = height * aspectRatio;
  }

  return {width: Math.round(width), height: Math.round(height)};
}

function calculateOverlayScale(img, overlayWidth) {
  const monitorWidth = parseInt(img.dataset.monitorWidth);
  if (!monitorWidth || monitorWidth <= 0) return 100;
  const scale = Math.round(100 * overlayWidth / monitorWidth);
  return Math.max(5, Math.min(100, scale));
}

function createThumbnailOverlay(img, overlaySrc, dimensions, streamType, monitorId, go2rtcSrc, go2rtcMid, useGo2rtc, m3u8Exists) {
  const existing = document.getElementById('thumb-overlay');
  if (existing) existing.remove();

  const overlay = document.createElement('div');
  overlay.id = 'thumb-overlay';

  // Wrapper contains video container and status bar
  const wrapper = document.createElement('div');
  wrapper.className = 'thumb-overlay-wrapper';

  // Container uses cached still image as background while stream loads
  const container = document.createElement('div');
  container.id = 'monitor-thumb-overlay'; // video-stream.js expects parent with id starting with "monitor"
  container.className = 'thumb-overlay-img';
  container.style.width = dimensions.width + 'px';
  container.style.height = dimensions.height + 'px';
  container.style.backgroundImage = 'url("' + img.src + '")';

  const fallbackToMjpeg = function() {
    console.log('fallback');
    const streamSrc = img.getAttribute('stream_src');
    if (streamSrc) {
      const fallbackImg = document.createElement('img');
      const scale = calculateOverlayScale(img, dimensions.width);
      fallbackImg.src = streamSrc.replace(/scale=\d+/, 'scale=' + scale);
      container.appendChild(fallbackImg);
    }
    const infoStatusBar = document.getElementById("info-status-bar");
    if (infoStatusBar) infoStatusBar.innerHTML = ' [MJPEG] ';
  };

  // Determine if this is a live stream or recorded video
  const isLive = (overlaySrc === 'live');
  const eventStart = img.dataset.eventStart;

  // Create status bar (only if there's content to show)
  let statusBar = null;
  if (isLive || eventStart) {
    statusBar = document.createElement('div');
    statusBar.className = 'thumb-overlay-status';

    if (isLive) {
      // Live indicator with pulsing dot
      statusBar.innerHTML = '<span class="live-indicator"><span class="live-dot"></span>LIVE<span id="info-status-bar"></span></span>';
    } else if (eventStart) {
      // Wall clock time for recorded video with clock icon
      statusBar.innerHTML = '<span class="time-indicator"><i class="fa fa-clock-o"></i><span class="time-display">' +
        formatDateTime(new Date(String(eventStart).replace(' ', 'T'))) + '</span><span id="info-status-bar"></span></span>';
    }
  }

  if (isLive && useGo2rtc) {
    createGo2rtcStream(container, img, go2rtcSrc, monitorId || go2rtcMid, fallbackToMjpeg);
  } else if (streamType === 'rtsp2web') {
    createRtsp2webStream(container, img, monitorId, fallbackToMjpeg, eventStart, statusBar);
  } else if (m3u8Exists && currentView !== 'frames') {
    playEventHLS(container, img, monitorId, fallbackToMjpeg, statusBar, eventStart);
  } else if (streamType === 'janus') {
    // Janus requires complex initialization; fall back to MJPEG
    fallbackToMjpeg();
  } else if (!isLive && img.getAttribute('video_src') && currentView !== 'frames') {
    const video = createVideoElement(container, overlaySrc, eventStart, statusBar);
    thumbnailVideoPlay(video, 'MP4', eventStart, statusBar);
  } else {
    const overlayImg = document.createElement('img');
    const scale = calculateOverlayScale(img, dimensions.width);
    overlaySrc = overlaySrc.replace(/scale=\d+/, 'scale=' + scale);
    overlayImg.src = overlaySrc;
    container.appendChild(overlayImg);
  }

  wrapper.appendChild(container);
  if (statusBar) wrapper.appendChild(statusBar);
  overlay.appendChild(wrapper);
  document.body.appendChild(overlay);
}

// Format date/time for display in status bar
function formatDateTime(date) {
  if (!(date instanceof Date) || isNaN(date)) return '';
  const options = {
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
    hour12: false
  };
  return date.toLocaleString(undefined, options);
}

// The go2rtc API base for a ZM_GO2RTC_PATH, as a URL. go2rtc serves its API, and
// the /ws websocket under it, at /api, but the natural thing to enter is the server
// address, so "http://host:1984" and "http://host:1984/api" both work.
function go2rtcApiUrl(path) {
  // A password may hold characters that end a URL's authority (#, ?, / or \), which
  // new URL() rejects or reads as the start of the path, query or fragment. Credentials
  // come before the last "@", so split them off and let the URL setters encode them.
  // Trade-off: an "@" after the authority (in a path or query) is read as the end of
  // the credentials, which is unlikely for an API base and ambiguous with a "/" in a password.
  const scheme = /^[a-z][a-z0-9+.-]*:\/\//i.exec(path);
  let credentials = null;
  if (scheme) {
    const rest = path.slice(scheme[0].length);
    const at = rest.lastIndexOf('@');
    if (at !== -1) {
      credentials = rest.slice(0, at);
      path = scheme[0] + rest.slice(at + 1);
    }
  }
  const url = new URL(path);
  if (credentials !== null) {
    const colon = credentials.indexOf(':');
    url.username = colon === -1 ? credentials : credentials.slice(0, colon);
    url.password = colon === -1 ? '' : credentials.slice(colon + 1);
  }
  // Build the path in one go: a URL's pathname is never empty, so stripping the
  // slash from "/" and appending to it would give "//api".
  let pathname = url.pathname.replace(/\/+$/, '');
  if (!pathname.endsWith('/api')) pathname += '/api';
  url.pathname = pathname;
  return url;
}

// The RTSP2Web URL for a ZM_RTSP2WEB_PATH plus a suffix such as
// "/stream/1/channel/0/webrtc". ZM_RTSP2WEB_PATH may include a path prefix when
// RTSP2Web is behind a reverse proxy, so the suffix is appended to the base path
// rather than replacing it, the way zmc talks to RTSP2Web.
function rtsp2webUrl(base, suffix) {
  // The credentials are dropped below. A password may hold characters (#, ? or /) that
  // new URL() rejects, so cut them off before parsing. They end at the last "@".
  const scheme = /^[a-z][a-z0-9+.-]*:\/\//i.exec(base);
  if (scheme) {
    const rest = base.slice(scheme[0].length);
    base = scheme[0] + rest.slice(rest.lastIndexOf('@') + 1);
  }
  const url = new URL(base);
  // Build the path in one go: a URL's pathname is never empty, so stripping the
  // slash from "/" and appending to it would give "//stream".
  let pathname = url.pathname.replace(/\/+$/, '');
  pathname += suffix.startsWith('/') ? suffix : '/' + suffix;
  url.pathname = pathname;
  // Credentials in the configured path are for zmc, not for the browser.
  url.username = '';
  url.password = '';
  return url;
}

// The go2rtc stream a console hover preview asks for. The direct channels keep
// their names, which Go2RTCManager only registers when the monitor has a Path.
// Everything else uses the bare monitor id: go2rtc registers it for the restream
// or the camera path, so it also exists for a local camera with no Path.
function go2rtcStreamName(mid, streamChannel) {
  const channel = (streamChannel || '').toLowerCase();
  return (channel.indexOf('direct') !== -1) ? mid + '_' + streamChannel : String(mid);
}

function createGo2rtcStream(container, img, src, mid, fallbackToMjpeg) {
  ensureVideoStreamLoaded().then(function() {
    if (!document.getElementById('thumb-overlay')) return;

    const url = go2rtcApiUrl(src);
    url.protocol = (url.protocol === 'https:') ? 'wss:' : 'ws:';
    url.pathname += '/ws';
    url.search = 'src=' + go2rtcStreamName(mid, img.dataset.streamChannel);

    const stream = document.createElement('video-stream');
    stream.handlerEventListener = {};
    stream.style.cssText = 'width: 100%; height: 100%; display: block;';
    stream.background = true;
    stream.muted = getCookie('zmWatchMuted') !== 'false';
    stream.src = url.href;
    container.appendChild(stream);

    stream.handlerEventListener['go2rtc.events.error'] = manageEventListener.addEventListener(stream, 'go2rtc.events.error',
        (e) => {
          console.debug('Go2RTC playback error:', e.detail);
          const innerVideo = stream.querySelector('video');
          if (innerVideo && !innerVideo.paused && innerVideo.readyState >= 2) {
            // A player mode we aren't using reported an error (eg the webrtc
            // watchdog while MSE carries playback). Video is running, keep it.
            return;
          }
          clearTimeout(stream._fallbackTimer);
          manageEventListener.removeEventListener(stream.handlerEventListener['go2rtc.events.error']);
          disconnectVideoStream(stream);
          stream.remove();
          fallbackToMjpeg();
        }
    );

    const attachPlayListener = function() {
      const innerVideo = stream.querySelector('video');
      if (!innerVideo) return false;
      innerVideo.addEventListener('play', function() {
        const subMode = stream.getAttribute('current-mode') || '';
        const infoStatusBar = document.getElementById('info-status-bar');
        if (infoStatusBar) infoStatusBar.textContent = ' [Go2RTC_' + subMode + '] ';
      });
      return true;
    };

    if (!attachPlayListener()) {
      const observer = new MutationObserver(function(_mutations, obs) {
        if (attachPlayListener()) obs.disconnect();
      });
      observer.observe(stream, {childList: true});
    }

    // Fallback if go2rtc doesn't produce video within 3s
    stream._fallbackTimer = setTimeout(function() {
      const innerVideo = stream.querySelector('video');
      if (!innerVideo || innerVideo.readyState < 2) {
        disconnectVideoStream(stream);
        stream.remove();
        fallbackToMjpeg();
      }
    }, 3000);
  }).catch(function(e) {
    console.error(e);
    fallbackToMjpeg();
  });
}

function createRtsp2webStream(container, img, monitorId, fallbackToMjpeg, eventStart, statusBar) {
  const rtsp2webSrc = img.dataset.rtsp2webSrc;
  const channel = (img.dataset.streamChannel && img.dataset.streamChannel.toLowerCase().indexOf("secondary") !== -1 ) ? 1 : 0;

  ensureHlsLoaded().then(function() {
    if (!document.getElementById('thumb-overlay')) return;

    const hlsUrl = rtsp2webUrl(rtsp2webSrc, '/stream/' + monitorId + '/channel/' + channel + '/hls/live/index.m3u8').href;

    const video = document.createElement('video');
    video.removeAttribute('controls');
    video.style.cssText = 'width: 100%; height: 100%;';
    video.autoplay = false;
    video.muted = getCookie('zmWatchMuted') !== 'false';
    video.playsInline = true;
    container.appendChild(video);
    video.streamType = 'rtsp2web';

    // Fallback after 5s if video hasn't loaded
    video._fallbackTimer = setTimeout(function() {
      if (video.readyState < 2) {
        hlsDestroy(video);
        video.remove();
        fallbackToMjpeg();
      }
    }, 5000);

    if (Hls.isSupported()) {
      const hls = new Hls();
      video._hls = hls;
      hls.loadSource(hlsUrl);
      hls.attachMedia(video);

      const infoStatusBar = statusBar.querySelector("#info-status-bar");
      hls.on(Hls.Events.MEDIA_ATTACHED, () => {
        if (infoStatusBar) infoStatusBar.innerHTML = ' [RTSP2Web Loading] ';
        thumbnailVideoPlay(video, 'RTSP2Web', eventStart, statusBar);
        console.debug("HLS Event = MEDIA_ATTACHED");
        clearTimeout(video._fallbackTimer);
      });
      hls.on(Hls.Events.FRAG_LOADED, () => {
        console.debug("HLS Event = FRAG_LOADED");
      });
      hls.on(Hls.Events.MANIFEST_PARSED, () => {
        console.debug("HLS Event = MANIFEST_PARSED");
      });
      hls.on(Hls.Events.BUFFER_APPENDED, () => {
        console.debug("HLS Event = BUFFER_APPENDED");
      });
      hls.on(Hls.Events.BUFFER_EOS, () => {
        console.debug("HLS Event = BUFFER_EOS");
      });
      hls.on(Hls.Events.ERROR, function(event, data) {
        console.warn("HLS Event = ERROR", "\n", "event:", event, "\n", "errorType:", data.type, "\n", "errorDetails:", data.details, "\n", "errorFatal:", data.fatal);
        if (!data || !data.fatal) return;
        hlsDestroy(video);
        clearTimeout(video._fallbackTimer);
        video.remove();
        fallbackToMjpeg();
      });
    } else if (video.canPlayType('application/vnd.apple.mpegurl')) {
      // Native HLS support (Safari)
      video.src = hlsUrl;
      thumbnailVideoPlay(video, 'RTSP2Web', eventStart, statusBar);
      video.addEventListener('error', function() {
        video.remove();
        clearTimeout(video._fallbackTimer);
        fallbackToMjpeg();
        return;
      });
    } else {
      video.remove();
      clearTimeout(video._fallbackTimer);
      fallbackToMjpeg();
      return;
    }
  }).catch(function(e) {
    console.error(e);
    fallbackToMjpeg();
  });
}

/*
* obj - can be either an HLS instance or an object containing an HLS instance in its property.
*/
const hlsDestroy = function(obj) {
  if (typeof Hls === 'undefined') {
    console.warn("The hls.js library is not loaded.");
    return;
  }
  if (!obj) {
    console.warn("No object was passed as an argument to the hlsDestroy() function.");
    return;
  }
  let hls = null;
  let propertyName = null;
  if (obj instanceof Hls) {
    hls = obj;
  } else if ('hls' in obj) {
    hls = obj.hls;
    propertyName = 'hls';
  } else if ('_hls' in obj) {
    hls = obj._hls;
    propertyName = '_hls';
  }

  if (!hls || !(hls instanceof Hls)) {
    for (const key of Object.keys(obj)) {
      const value = obj[key];
      if (value instanceof Hls) {
        hls = value;
        propertyName = key;
        break;
      }
    }
  }

  if (hls) {
    hls.off();
    hls.destroy();
    hls = null;
    // If propertyName is null, it means an HLS instance was passed to the function.
    if (propertyName) obj[propertyName] = null;
  } else {
    console.warn(`Hls for object`, obj, `cannot be destroyed because it is not loaded.`);
  }
};

function thumbnailVideoPlay(video, currentMode, eventStart, statusBar) {
  const infoStatusBar = (statusBar) ? statusBar.querySelector("#info-status-bar") : null;
  video.play().then(() => {
    if (currentMode == 'RTSP2Web') {
      const container = document.getElementById('monitor-thumb-overlay');
      if (container) {
        const dimensions = calculateOverlayDimensions(video);
        if (dimensions) {
          container.style.width = dimensions.width+'px';
          container.style.height = dimensions.height+'px';
        }
      }
    }
    if (infoStatusBar && currentMode) infoStatusBar.innerHTML = ' [' + currentMode + '] ';
    console.debug(currentMode + " video player started playing");
    if (eventStart && statusBar) updateTimeWallClock(video, eventStart, statusBar);
  })
      .catch((er) => {
        if (er.name === 'NotAllowedError' && !video.muted) {
          video.muted = true;
          video.play().then(() => {
            if (infoStatusBar && currentMode) infoStatusBar.innerHTML = ' [' + currentMode + '] ';
            console.debug(currentMode + " video player started playing after muting");
            if (eventStart && statusBar) updateTimeWallClock(video, eventStart, statusBar);
          })
              .catch((retryError) => {
                console.warn(retryError);
              });
        } else {
          console.warn(er);
        }
      });
}

function updateTimeWallClock(video, eventStart, statusBar) {
  // Update wall clock time as video plays
  if (eventStart && statusBar) {
    const startTime = new Date(String(eventStart).replace(' ', 'T')).getTime();
    const timeDisplay = statusBar.querySelector('.time-display');
    if (timeDisplay && !isNaN(startTime)) {
      video.addEventListener('timeupdate', function() {
        const currentTime = startTime + (video.currentTime * 1000);
        timeDisplay.textContent = formatDateTime(new Date(currentTime));
      });
    }
  }
}

function checkM3u8File(hlsUrl) {
  if (!hlsUrl || currentView === 'frames') return false;

  try {
    const xhr = new XMLHttpRequest();
    xhr.open("GET", hlsUrl, false);
    xhr.send();
    return (xhr.readyState === 4 && xhr.status === 200);
  } catch (err) {
    console.warn('Failed to check M3U8 file:', err);
    return false;
  }
}

function tryPlayMp4(container, img, monitorId, fallbackToMjpeg, statusBar) {
  let video = null;
  const videoSrc = img.getAttribute('video_src');
  const durationSecs = parseFloat(img.dataset.videoDurationSecs);
  if (videoSrc && currentView !== 'frames' && Number.isFinite(durationSecs) && durationSecs > 0 && durationSecs < 60) {
    const eventStart = img.dataset.eventStart;
    if (eventStart) {
      // Wall clock time for recorded video with clock icon
      if (statusBar) {
        statusBar.innerHTML = '<span class="time-indicator"><i class="fa fa-clock-o"></i><span class="time-display">' +
          formatDateTime(new Date(String(eventStart).replace(' ', 'T'))) + '</span><span id="info-status-bar"> [MP4] </span></span>';
      }
    }
    video = createVideoElement(container, videoSrc, eventStart, statusBar);
    thumbnailVideoPlay(video, 'MP4', eventStart, statusBar);
  } else {
    fallbackToMjpeg();
    return;
  }

  if (video) {
    const clearVideoFallbackTimers = function() {
      if (video._fallbackTimer) {
        clearTimeout(video._fallbackTimer);
        video._fallbackTimer = null;
      }
      if (video._fallbackTimerTime) {
        clearInterval(video._fallbackTimerTime);
        video._fallbackTimerTime = null;
      }
    };

    video.addEventListener('ended', function() {
      clearVideoFallbackTimers();
    });

    // Fallback after 5s if video hasn't loaded
    video._fallbackTimer = setTimeout(function() {
      if (video.readyState < 2) {
        clearVideoFallbackTimers();
        video.remove();
        fallbackToMjpeg();
      } else {
        // A defective video may simply stop or freeze.
        let curTime = video.currentTime;
        video._fallbackTimerTime = setInterval(function() {
          if (video.ended) {
            clearVideoFallbackTimers();
            return;
          }

          if (curTime == video.currentTime) {
            console.log("MP4 video does not play, fallback to MJPEG.");
            clearVideoFallbackTimers();
            video.remove();
            fallbackToMjpeg();
          } else {
            curTime = video.currentTime;
          }
        }, 1000);
      }
    }, 5000);
  }
}

function playEventHLS(container, img, monitorId, fallbackToMjpeg, statusBar, eventStart) {
  const hlsUrl = img.dataset.videoHlsSrc;

  ensureHlsLoaded().then(function() {
    if (!document.getElementById('thumb-overlay')) return;
    const video = document.createElement('video');
    video.addEventListener("ended", (event) => {
      const infoStatusBar = document.getElementById("info-status-bar");
      if (infoStatusBar) infoStatusBar.innerHTML = ' [END] ';
    });
    video.removeAttribute('controls');
    video.style.cssText = 'width: 100%; height: 100%;';
    video.autoplay = false;
    video.muted = getCookie('zmWatchMuted') !== 'false';
    video.playsInline = true;
    container.appendChild(video);

    if (Hls.isSupported()) {
      const hls = new Hls({
        maxBufferLength: 20,
        maxMaxBufferLength: 30,
        backBufferLength: 5,
        //debug: true,
      });
      hls.loadSource(hlsUrl);
      hls.attachMedia(video);
      thumbnailVideoPlay(video, 'HLS', eventStart, statusBar);
      video._fallbackTimer = setTimeout(function() {
        // If the index.m3u8 manifest is bad, playback may not start, although there will be no errors.
        if (video.readyState < 2) {
          hlsDestroy(video);
          video.remove();
          tryPlayMp4(container, img, monitorId, fallbackToMjpeg, statusBar);
        }
      }, 2000);

      hls.on(Hls.Events.FRAG_LOADED, () => {
        console.debug("HLS Event = FRAG_LOADED");
      });
      hls.on(Hls.Events.MANIFEST_PARSED, () => {
        console.debug("HLS Event = MANIFEST_PARSED");
      });
      hls.on(Hls.Events.BUFFER_APPENDED, () => {
        console.debug("HLS Event = BUFFER_APPENDED");
      });
      hls.on(Hls.Events.BUFFER_EOS, () => {
        console.debug("HLS Event = BUFFER_EOS");
      });
      hls.on(Hls.Events.ERROR, function(event, data) {
        console.warn("HLS Event = ERROR", "\n", "event:", event, "\n", "errorType:", data.type, "\n", "errorDetails:", data.details, "\n", "errorFatal:", data.fatal);
        if (!data || !data.fatal) return;
        hlsDestroy(video);
        video.remove();
        clearTimeout(video._fallbackTimer);
        tryPlayMp4(container, img, monitorId, fallbackToMjpeg, statusBar);
      });
      video._hls = hls;
    } else if (video.canPlayType('application/vnd.apple.mpegurl')) {
      // Native HLS support (Safari)
      video.src = hlsUrl;
      video.addEventListener('error', function(e) {
        console.error(e);
        video.remove();
        clearTimeout(video._fallbackTimer);
        tryPlayMp4(container, img, monitorId, fallbackToMjpeg, statusBar);
      });
      thumbnailVideoPlay(video, 'Native HLS', eventStart, statusBar);
      video._fallbackTimer = setTimeout(function() {
        if (video.readyState < 2) {
          video.remove();
          tryPlayMp4(container, img, monitorId, fallbackToMjpeg, statusBar);
        }
      }, 2000);
    } else {
      video.remove();
      tryPlayMp4(container, img, monitorId, fallbackToMjpeg, statusBar);
    }
  }).catch(function(e) {
    console.error(e);
    tryPlayMp4(container, img, monitorId, fallbackToMjpeg, statusBar);
  });
}

function createVideoElement(container, src, eventStart, statusBar) {
  const video = document.createElement('video');
  const previewRate = getPreviewRate();
  video.src = src;
  video.autoplay = false;
  video.muted = getCookie('zmWatchMuted') !== 'false';
  video.playsInline = true;
  video.playbackRate = previewRate;
  video.addEventListener("loadeddata", () => {
    console.debug("Change video.readyState to: ", video.readyState);
  });
  video.addEventListener('loadedmetadata', function() {
    this.playbackRate = previewRate; // Some browsers reset playbackRate on metadata load
  });
  video.addEventListener("ended", (event) => {
    const infoStatusBar = document.getElementById("info-status-bar");
    if (infoStatusBar) infoStatusBar.innerHTML = ' [END] ';
  });

  container.appendChild(video);
  return video;
}

function thumbnail_onmouseout(event) {
  clearTimeout(thumbnail_timeout);
  const overlay = document.getElementById('thumb-overlay');
  if (!overlay) return;

  cleanupVideoStream(overlay.querySelector('video-stream'));
  cleanupVideoElement(overlay.querySelector('video'));

  const streamImg = overlay.querySelector('.thumb-overlay-img > img');
  if (streamImg) streamImg.src = '';
  overlay.remove();
}

function cleanupVideoStream(videoStream) {
  if (!videoStream) return;
  manageEventListener.removeEventListener(videoStream.handlerEventListener['go2rtc.events.error']);
  if (videoStream._fallbackTimer) clearTimeout(videoStream._fallbackTimer);
  disconnectVideoStream(videoStream);
  videoStream.close();
}

// video-stream elements in the hover overlay run with background=true, so
// disconnectedCallback() won't tear anything down when we remove them. Without
// this the websocket and RTCPeerConnection stay open for the life of the page
// and every hover leaves another consumer on the camera.
function disconnectVideoStream(videoStream) {
  if (videoStream.wsState === WebSocket.CLOSED && videoStream.pcState === WebSocket.CLOSED) return;
  try {
    videoStream.ondisconnect();
  } catch (e) {
    console.warn(e);
  }
}

function cleanupVideoElement(video) {
  if (!video) return;
  if (video._fallbackTimer) clearTimeout(video._fallbackTimer);
  clearInterval(video._fallbackTimerTime);
  if (video._hls) hlsDestroy(video);
  video.pause();
  video.src = '';
  video.load();
}

function initThumbAnimation() {
  if (ANIMATE_THUMBS) {
    let hasGo2rtc = false;
    $j('.colThumbnail img').each(function() {
      this.addEventListener('mouseenter', thumbnail_onmouseover, false);
      this.addEventListener('mouseleave', thumbnail_onmouseout, false);
      if (this.getAttribute('go2rtc_src')) hasGo2rtc = true;
    });
    // Preload the video-stream module so it's ready when the user hovers
    if (hasGo2rtc) ensureVideoStreamLoaded();
  }
}

function addOrUpdateRandParam(src) {
  const rand = Date.now();
  if (/[?&]rand=\d+/i.test(src)) {
    return src.replace(/([?&])rand=\d+/i, '$1rand=' + rand);
  }
  return src + (src.includes('?') ? '&' : '?') + 'rand=' + rand;
}

function refreshStreamSrc(stream, src) {
  src = addOrUpdateRandParam(src);
  stream.src = '';
  stream.src = src;
}

/* View in fullscreen */
function openFullscreen(elem) {
  if (elem.requestFullscreen) {
    elem.requestFullscreen();
  } else if (elem.webkitRequestFullscreen) {
    /* Safari */
    elem.webkitRequestFullscreen();
  } else if (elem.msRequestFullscreen) {
    /* IE11 */
    elem.msRequestFullscreen();
  }
}

/* Close fullscreen */
function closeFullscreen() {
  if (document.exitFullscreen) {
    document.exitFullscreen();
  } else if (document.webkitExitFullscreen) {
    /* Safari */
    document.webkitExitFullscreen();
  } else if (document.msExitFullscreen) {
    /* IE11 */
    document.msExitFullscreen();
  }
}

function toggle_password_visibility(element) {
  const input = document.getElementById(element.getAttribute('data-password-input'));
  if (!input) {
    console.log("Input not found! " + element.getAttribute('data-password-input'));
    return;
  }
  if (element.innerHTML=='visibility') {
    if (input.classList.contains('masked-input')) {
      input.classList.add('unmasked');
    } else {
      input.type = 'text';
    }
    element.innerHTML = 'visibility_off';
  } else {
    if (input.classList.contains('masked-input')) {
      input.classList.remove('unmasked');
    } else {
      input.type = 'password';
    }
    element.innerHTML='visibility';
  }
}

/**
 * sends a request to the specified url from a form. this will change the window location.
 * @param {string} path the path to send the post request to
 * @param {object} params the parameters to add to the url
 * @param {string} [method=post] the method to use on the form
 */

function post(path, params, method='post') {
  // The rest of this code assumes you are not using a library.
  // It can be made less verbose if you use one.
  const form = document.createElement('form');
  form.method = method;
  form.action = path;
  if (ZM_ENABLE_CSRF_MAGIC === '1') {
    const csrfField = document.createElement('input');
    csrfField.type = 'hidden';
    csrfField.name = csrfMagicName;
    csrfField.value = csrfMagicToken;
    form.appendChild(csrfField);
  }

  for (const key in params) {
    if (params.hasOwnProperty(key)) {
      if (Array.isArray(params[key])) {
        for (let i=0, len=params[key].length; i<len; i++) {
          const hiddenField = document.createElement('input');
          hiddenField.type = 'hidden';
          hiddenField.name = key;
          hiddenField.value = params[key][i];
          form.appendChild(hiddenField);
        }
      } else {
        const hiddenField = document.createElement('input');
        hiddenField.type = 'hidden';
        hiddenField.name = key;
        hiddenField.value = params[key];
        form.appendChild(hiddenField);
      }
    } // end if hasOwnProperty(key)
  }
  document.body.appendChild(form);
  form.submit();
}

function isMobile() {
  var result = false;
  // device detection
  if (/(android|bb\d+|meego).+mobile|avantgo|bada\/|blackberry|blazer|compal|elaine|fennec|hiptop|iemobile|ip(hone|od)|ipad|iris|kindle|Android|Silk|lge |maemo|midp|mmp|netfront|opera m(ob|in)i|palm( os)?|phone|p(ixi|re)\/|plucker|pocket|psp|series(4|6)0|symbian|treo|up\.(browser|link)|vodafone|wap|windows (ce|phone)|xda|xiino/i.test(navigator.userAgent) || /1207|6310|6590|3gso|4thp|50[1-6]i|770s|802s|a wa|abac|ac(er|oo|s\-)|ai(ko|rn)|al(av|ca|co)|amoi|an(ex|ny|yw)|aptu|ar(ch|go)|as(te|us)|attw|au(di|\-m|r |s )|avan|be(ck|ll|nq)|bi(lb|rd)|bl(ac|az)|br(e|v)w|bumb|bw\-(n|u)|c55\/|capi|ccwa|cdm\-|cell|chtm|cldc|cmd\-|co(mp|nd)|craw|da(it|ll|ng)|dbte|dc\-s|devi|dica|dmob|do(c|p)o|ds(12|\-d)|el(49|ai)|em(l2|ul)|er(ic|k0)|esl8|ez([4-7]0|os|wa|ze)|fetc|fly(\-|_)|g1 u|g560|gene|gf\-5|g\-mo|go(\.w|od)|gr(ad|un)|haie|hcit|hd\-(m|p|t)|hei\-|hi(pt|ta)|hp( i|ip)|hs\-c|ht(c(\-| |_|a|g|p|s|t)|tp)|hu(aw|tc)|i\-(20|go|ma)|i230|iac( |\-|\/)|ibro|idea|ig01|ikom|im1k|inno|ipaq|iris|ja(t|v)a|jbro|jemu|jigs|kddi|keji|kgt( |\/)|klon|kpt |kwc\-|kyo(c|k)|le(no|xi)|lg( g|\/(k|l|u)|50|54|\-[a-w])|libw|lynx|m1\-w|m3ga|m50\/|ma(te|ui|xo)|mc(01|21|ca)|m\-cr|me(rc|ri)|mi(o8|oa|ts)|mmef|mo(01|02|bi|de|do|t(\-| |o|v)|zz)|mt(50|p1|v )|mwbp|mywa|n10[0-2]|n20[2-3]|n30(0|2)|n50(0|2|5)|n7(0(0|1)|10)|ne((c|m)\-|on|tf|wf|wg|wt)|nok(6|i)|nzph|o2im|op(ti|wv)|oran|owg1|p800|pan(a|d|t)|pdxg|pg(13|\-([1-8]|c))|phil|pire|pl(ay|uc)|pn\-2|po(ck|rt|se)|prox|psio|pt\-g|qa\-a|qc(07|12|21|32|60|\-[2-7]|i\-)|qtek|r380|r600|raks|rim9|ro(ve|zo)|s55\/|sa(ge|ma|mm|ms|ny|va)|sc(01|h\-|oo|p\-)|sdk\/|se(c(\-|0|1)|47|mc|nd|ri)|sgh\-|shar|sie(\-|m)|sk\-0|sl(45|id)|sm(al|ar|b3|it|t5)|so(ft|ny)|sp(01|h\-|v\-|v )|sy(01|mb)|t2(18|50)|t6(00|10|18)|ta(gt|lk)|tcl\-|tdg\-|tel(i|m)|tim\-|t\-mo|to(pl|sh)|ts(70|m\-|m3|m5)|tx\-9|up(\.b|g1|si)|utst|v400|v750|veri|vi(rg|te)|vk(40|5[0-3]|\-v)|vm40|voda|vulc|vx(52|53|60|61|70|80|81|83|85|98)|w3c(\-| )|webc|whit|wi(g |nc|nw)|wmlb|wonu|x700|yas\-|your|zeto|zte\-/i.test(navigator.userAgent.substring(0, 4))) {
    result = true;
  }
  return result;
}

function isTouchDevice() {
  return !!(('ontouchstart' in window) || window.DocumentTouch && document instanceof window.DocumentTouch);
}

function destroyChosen(selector = '') {
  if (typeof selector === 'string') {
    $j(selector + '.chosen').chosen('destroy');
  } else {
    if ($j(selector).hasClass('chosen')) {
      $j(selector).chosen('destroy');
    }
  }
}

function applyChosen(selector = '') {
  const limit_search_threshold = 10;
  var obj_1;
  var obj_2;
  var obj_3;
  destroyChosen(selector);
  if (typeof selector === 'string') {
    obj_1 = $j(selector + '.chosen').not('.hidden, .hidden-shift, .chosen-full-width, .chosen-auto-width');
    obj_2 = $j(selector + '.chosen.chosen-full-width').not('.hidden, .hidden-shift');
    obj_3 = $j(selector + '.chosen.chosen-auto-width').not('.hidden, .hidden-shift');
  } else {
    if (!$j(selector).hasClass('chosen')) return;
    obj_1 = $j(selector).not('.hidden, .hidden-shift, .chosen-full-width, .chosen-auto-width');
    obj_2 = $j(selector).not('.hidden, .hidden-shift').hasClass('chosen-full-width') ? $j(selector) : '';
    obj_3 = $j(selector).not('.hidden, .hidden-shift').hasClass('chosen-auto-width') ? $j(selector) : '';
  }
  if (obj_1) {
    obj_1.chosen({allow_single_deselect: true, disable_search_threshold: limit_search_threshold, search_contains: true});
  }
  if (obj_2) {
    obj_2.chosen({allow_single_deselect: true, disable_search_threshold: limit_search_threshold, search_contains: true, width: "100%"});
  }
  if (obj_3) {
    obj_3.chosen({allow_single_deselect: true, disable_search_threshold: limit_search_threshold, search_contains: true, width: "auto"});
  }
}

function stringToNumber(str) {
  return parseInt(String(str).replace(/\D/g, ''));
}

function thisClickOnStreamObject(clickObj) {
  if (clickObj.id) {
    if (clickObj.id.indexOf('evtStream') != -1 || clickObj.id.indexOf('liveStream') != -1) {
      return true;
    } else if (clickObj.id.indexOf('monitorStatus') != -1) {
      return document.getElementById('monitor'+stringToNumber(clickObj.id));
    } else if (clickObj.id.indexOf('videoobj') != -1) {
      return document.getElementById('eventVideo');
    } else return false;
  } else {
    // When using go2rtc there will be a <video> element with no ID wrapped in a <video-stream> with an ID of !
    // Also, the ".zoompan" object does not have an ID, but we need to ensure that it contains a stream.
    if (clickObj.closest('video-stream') || clickObj.querySelector('video[id^="liveStream"], video-stream[id^="liveStream"]')) return true;
  }
  return false;
}

/* For mobile device Not implemented yet. */
function thisClickOnTimeline(clickObj) {
  return false;
}

var doubleTouchExecute = function(event, touchEvent) {
//  if (touchEvent.target.id &&
//    (touchEvent.target.id.indexOf('evtStream') != -1 || touchEvent.target.id.indexOf('liveStream') != -1 || touchEvent.target.id.indexOf('monitorStatus') != -1)) {
  if (thisClickOnStreamObject(touchEvent.target)) {
    doubleClickOnStream(event, touchEvent);
  } else if (thisClickOnTimeline(touchEvent.target)) {
    doubleTouchOnTimeline(event, touchEvent);
  }
};

var doubleClickOnStream = function(event, touchEvent) {
  if (shifted || ctrled || alted) {
    console.log("Shift or Ctrl or Alt button was pressed, double-click event was not processed.");
    return;
  }
  let target = null;
  if (event.target) {// Click NOT on touch screen, use THIS
    //Process only double clicks directly on the image, excluding clicks,
    //for example, on zoom buttons and other elements located in the image area.
    const fullScreenObject = thisClickOnStreamObject(event.target);
    if (fullScreenObject === true) {
      target = this;
    } else if (fullScreenObject !== false) {
      target = fullScreenObject;
    }
  } else {// Click on touch screen, use EVENT
    //if (touchEvent.target.id &&
    //  (touchEvent.target.id.indexOf('evtStream') != -1 || touchEvent.target.id.indexOf('liveStream') != -1)) {
    target = event;
    //}
  }

  if (target) {
    if (document.fullscreenElement) {
      if (getCookie('zmEventStats') && typeof eventStats !== "undefined") {
        //Event page
        eventStats.toggle(true);
        showEventStats(eventStatsDetails.is(':visible'));
        changeScale();
      } else if (getCookie('zmCycleShow') && typeof sidebarView !== "undefined") {
        //Watch page
        sidebarView.toggle(true);
        monitorsSetScale(monitorId);
      }
      closeFullscreen();
    } else {
      if (getCookie('zmEventStats') && typeof eventStats !== "undefined") {
        //Event page
        eventStats.toggle(false);
        wrapperEventVideo.removeClass('col-sm-9').addClass('col-sm-12');
        changeScale();
      } else if (getCookie('zmCycleShow') && typeof sidebarView !== "undefined") {
        //Watch page
        sidebarView.toggle(false);
        monitorsSetScale(monitorId);
      }
      openFullscreen(target);
    }
    if (isMobile()) {
      setTimeout(function() {
        //For some mobile devices resizing does not work. You need to set a delay and re-call the 'resize' event
        window.dispatchEvent(new Event('resize'));
      }, 500);
    }
  }
};

var doubleTouch = function(e) {
  if (e.touches.length === 1) {
    if (!expiredTap) {
      expiredTap = e.timeStamp + 300;
    } else if (e.timeStamp <= expiredTap) {
      // remove the default of this event ( Zoom )
      e.preventDefault();
      //doubleClickOnStream(this, e);
      doubleTouchExecute(this, e);
      // then reset the variable for other "double Touches" event
      expiredTap = null;
    } else {
      // if the second touch was expired, make it as it's the first
      expiredTap = e.timeStamp + 300;
    }
  }
};

function setButtonSizeOnStream() {
  const elStream = document.querySelectorAll('[id ^= "liveStream"], [id ^= "evtStream"], [id = "videoobj"]');
  Array.prototype.forEach.call(elStream, (el) => {
    //It is necessary to calculate the size for each Stream, because on the Montage page they can be of different sizes.
    const w = el.offsetWidth;
    // #videoFeedStream - on Event page
    const monitorId = (stringToNumber(el.id)) ? stringToNumber(el.id) : stringToNumber(el.closest('[id ^= "videoFeedStream"]').id);
    const buttonsBlock = document.getElementById('button_zoom' + monitorId);
    if (!buttonsBlock) return;
    const buttons = buttonsBlock.querySelectorAll(`
      button.btn.btn-zoom-out span,
      button.btn.btn-zoom-in span,
      button.btn.btn-view-watch span,
      button.btn.btn-fullscreen span,
      button.btn.btn-edit-monitor span`
    );
    Array.prototype.forEach.call(buttons, (btn) => {
      const btnWeight = (w/10 < 100) ? w/10 : 100;
      btn.style.fontSize = btnWeight + "px";
      btn.style.margin = -btnWeight/20 + "px";
    });
  });
}

function calcTextSizeOnInfoBlock(el) {
  const w = el.offsetWidth;
  const textLength = el.innerText.length;
  if (textLength === 0) return false;
  const d = (w/400 > 1) ? 1 : w/400/0.8; // If the block width is less than 400px, the text will take up more than 40% of the width, otherwise it will be difficult to read.
  return parseInt((w/textLength) * 0.6 / d); // ~40% of the block width
}

function setTextSizeOnInfoBlocks() {
  const block = document.querySelectorAll('[id ^= "stream-info-block"]');
  Array.prototype.forEach.call(block, (el) => {
    setTextSizeOnInfoBlock(el);
  });
}

function setTextSizeOnInfoBlock(el) {
  if (el.innerText.length == 0) return;
  const fontSize = calcTextSizeOnInfoBlock(el);
  el.style.fontSize = fontSize + "px";
  el.classList.remove("text-3d-mini", "text-3d");
  const blockClass = (fontSize !== fontSize || fontSize < 50) ? 'text-3d-mini' : 'text-3d';
  el.classList.add(blockClass);
}

/*
* date - object type Date()
* shift.offset - number (can be negative)
* shift.period - (Date, Month, Day, Hour, Minute, Sec, MilliSec)
* highPrecision - accuracy up to thousandths of a second
*/
function dateTimeToISOLocal(date, shift={}, highPrecision = false) {
  var d = date;
  if (shift.offset && shift.period) {
    if (shift.period == 'Date') {
      d = new Date(date.setDate(date.getDate() + shift.offset)); //Day
    } else if (shift.period == 'Month') {
      d = new Date(date.setMonth(date.getMonth() + shift.offset)); //Month
    } else if (shift.period == 'Day') {
      d = new Date(date.setHours(date.getHours() + shift.offset*24)); //24 hours
    } else if (shift.period == 'Hour') {
      d = new Date(date.setHours(date.getHours() + shift.offset)); //Hour
    } else if (shift.period == 'Minute') {
      d = new Date(date.setMinutes(date.getMinutes() + shift.offset)); //Minute
    } else if (shift.period == 'Sec') {
      d = new Date(date.setSeconds(date.getSeconds() + shift.offset)); //Second
    } else if (shift.period == 'MilliSec') {
      d = new Date(date.setMilliseconds(date.getMilliseconds() + shift.offset)); //Millisecond
    }
  }

  //const z = n => ('0' + n).slice(-2);
  //let off = d.getTimezoneOffset();
  //const sign = off < 0 ? '+' : '-';
  //off = Math.abs(off);
  if (highPrecision) {
    return new Date(d.getTime() - (d.getTimezoneOffset() * 60000))
        .toISOString();
  } else {
    return new Date(d.getTime() - (d.getTimezoneOffset() * 60000))
        .toISOString()
        //.slice(0, -1) + sign + z(off / 60 | 0) + ':' + z(off % 60);
        .slice(0, -1)
        .split('.')[0].replace(/[T]/g, ' '); //Transformation from "2024-06-20T15:12:13.145" to "2024-06-20 15:12:13"
  }
}

function canPlayCodec(filename) {
  const re = /\.(\w+)\.(\w+)$/i;
  const matches = re.exec(filename);
  if (matches && matches.length) {
    const video = document.createElement('video');
    if (matches[1] == 'av1') matches[1] = 'av01.0.01M.08';
    else if (matches[1] == 'h264') matches[1] = 'avc1.42E01E';
    else if (matches[1] == 'hevc') matches[1] = 'hvc1.1.6.L93.B0';
    else {
      console.log('matches didnt match'+matches[1]);
    }
    video.muted = true;

    // Probe the recording's own container: a browser can play a codec in MP4 but
    // not in Matroska (Safari and HEVC .mkv).
    const containers = {mp4: 'video/mp4', mkv: 'video/x-matroska', webm: 'video/webm'};
    const mime = containers[matches[2].toLowerCase()];
    if (!mime) {
      console.log('unknown container '+matches[2]);
      return false;
    }
    const can = video.canPlayType(mime+'; codecs="'+matches[1]+'"');
    if (can == "probably") {
      console.log("can probably play "+matches[1]);
      return true;
    } else if (can == "maybe") {
      console.log("can maybe play "+matches[1]);
      return true;
    }
    console.log("cannot play "+matches[1]);
    return false;
  } else {
    console.log("Failed to match re on ", filename);
  }
  return false;
}

/*
* Top bar with statistics
* This function is necessary because
* .dropdown-menu cannot extend beyond #reload container if #reload overflow == auto
* overflow == auto for #reload is needed to scroll #reload on narrow screen.
* Now on a wide screen we have a beautiful .dropdown-menu, on a narrow screen it is less beautiful.
*/
function isNavbarOverflown() {
  if (!NAVBAR_RELOAD) return; // For example, when you log in, nothing will happen...
  // If it doesn't fit, turn on overflow
  if (NAVBAR_RELOAD.scrollWidth > NAVBAR_RELOAD.clientWidth) {
    NAVBAR_RELOAD.style.overflowX = 'auto';
    document.querySelectorAll("#panel .dropdown-menu").forEach(function(el) {
      el.classList.add('overflown');
    });
  } else {
    NAVBAR_RELOAD.style.overflowX = 'visible';
    document.querySelectorAll("#panel .dropdown-menu").forEach(function(el) {
      el.classList.remove('overflown');
    });
  }
}

function changeAttrTitle(collapsed = null) {
  if (!SIDEBAR_MAIN) return;
  if (collapsed === null) collapsed = SIDEBAR_MAIN.classList.contains('collapsed');
  // First level menu
  // Let's create (for collapsed, to make it clearer or if the title doesn't fit) or remove (for expanded, so as not to irritate) the "Title" attribute
  SIDEBAR_MAIN.querySelectorAll("nav>ul>li.menu-item>a").forEach(function(el) {
    const titleEl = el.querySelector("span.menu-title");
    if (collapsed || titleEl.scrollWidth > titleEl.clientWidth) {
      el.setAttribute('title', el.querySelector("span.menu-title").textContent);
    } else {
      el.setAttribute('title', '');
    }
  });

  // For submenu we will add only if the title does not fit in the visible area in width...
  SIDEBAR_MAIN.querySelectorAll("nav>ul>li.menu-item.sub-menu .sub-menu-list>ul>li.menu-item a").forEach(function(el) {
    const titleEl = el.querySelector("span");
    if (titleEl.scrollWidth > titleEl.clientWidth) {
      el.setAttribute('title', el.querySelector("span.menu-title").textContent);
    } else {
      el.setAttribute('title', '');
    }
  });
}

/* We create a retractable extruder block with filter settings (we move filters from the top panel) and a button in the left Sidebar menu */
function insertControlModuleMenu() {
  if (filter_settings_position == 'inline') return;

  var filter = null;
  if (currentView == 'console') {
    destroyChosen(); // It is required to be performed BEFORE receiving the object and only for those pages on which we transfer the filter
    filter = document.querySelector('#fbpanel');
  } else if (currentView == 'montage') {
    destroyChosen();
    filter = document.querySelector('#monitorFiltersForm');
  } else if (currentView == 'montagereview') {
    destroyChosen();
    filter = document.createElement('div');
    filter.setAttribute("id", "filterMontagereview");

    // Named precisely: #fieldsTable also carries .controlHeader, so a looser
    // '#mfbpanel .controlHeader' silently matches it instead when the monitor
    // filter bar is absent, which hides the fact that the attribute filters
    // never made it into the extruder.
    const filterOne = document.querySelector('#monitorFilterBar .controlHeader');
    const filterTwo = document.querySelector('#fieldsTable');
    // Either can be absent - a filter with no terms renders no #fieldsTable -
    // and prepend() stringifies null into a literal 'null' text node.
    if (filterTwo) filter.prepend(filterTwo);
    if (filterOne) filter.prepend(filterOne);
  } else if (currentView == 'watch') {
    destroyChosen();
    filter = document.querySelector('.controlHeader form');
  } else if (currentView == 'report_event_audit') {
    destroyChosen();
    filter = document.querySelector('#content form');
  } else if (currentView == 'events') {
    destroyChosen();
    filter = document.querySelector('#fieldsTable');
    // We change the layout to remove the resulting void.
    const toolbar = document.querySelector('#toolbar');
    // The first div that is "col-sm-1"
    const divFirst = toolbar.querySelector('.col-sm-1');
    if (divFirst) {
      divFirst.classList.remove('col-sm-1');
      divFirst.classList.add('col-sm-4');
    }
    // The second div, which is "col-sm-9"
    const divSecond = toolbar.querySelector('.col-sm-9');
    if (divSecond) {
      divSecond.style.display = 'none';
    }
    // The third div, which is "col-sm-2"
    const divThird = toolbar.querySelector('.col-sm-2');
    if (divThird) {
      divThird.classList.remove('col-sm-2');
      divThird.classList.add('col-sm-8');
    }
  }

  if (!filter) return;
  filter.classList.add('filter-block');

  // Restore visibility. If the block was hidden
  filter.classList.remove('hidden-shift');
  filter.style.display = '';

  //Create a button to open/hide the filter settings control
  var el = document.createElement('div');
  el.setAttribute("class", "menu-item");
  el.innerHTML = `
    <a href="#" class="text-success" title="Filter settings">
      <span class="bg-light menu-icon"><i class="material-icons">tune</i></span>
      <span class="menu-title">Filter settings</span>
    </a>
  `;

  const menuControlModule = $j(document.querySelector('#menuControlModule'));
  const containerExtruderLeft = $j(document.querySelector('#contextExtruderLeft'));
  menuControlModule.prepend(el); // Menu line

  // Let's create a wrapper for the filter, since the filter can start with a <span> tag or something similar.
  var wrapper = document.createElement('div');
  wrapper.setAttribute("id", "wrapperFilter");
  // Let's add a filter to wrapper
  wrapper.prepend(filter);
  // We will create a button to close extruder panel, which is relevant for narrow screens
  var btnClose = document.createElement('span');
  btnClose.setAttribute("class", "btn");
  btnClose.setAttribute("id", "wrapperBtnCloseExtruder");
  //btnClose.style.position = "absolute";
  //btnClose.style.top = "0";
  //btnClose.style.right = "0";
  btnClose.innerHTML = `<i id="btnCloseExtruder" class="material-icons">close</i>`;
  wrapper.prepend(btnClose);
  // Let's place the filter itself
  containerExtruderLeft.replaceWith(wrapper);

  $j(SIDEBAR_MAIN_EXTRUDER).buildMbExtruder({
    attachToParentSide: "right", // Bind to right side of parent
    bindToButtonByHeight: document.querySelector('#menuControlModule'), // Bind vertical position to button. Relevant when the button moves vertically, so that the extruder follows it.
    position: "left",
    selectorResponsiveBlock: '.filter-block',
    extruderParentElement: document.getElementById('sidebarMain'),
    noFlap: true,
    width: 400,
    topBlock: 300,
    topFlap: 100,
    extruderOpacity: .9,
    //zIndex: 100,
    onExtOpen: function() {},
    onExtContentLoad: function() {},
    onExtClose: function() {}
  });

  // Assign to Show/hide button
  menuControlModule.on("click", function() {
    if (!SIDEBAR_MAIN_EXTRUDER.classList.contains('isOpened')) {
      clearTimeout(timeOutExtruderChange);
      $j(SIDEBAR_MAIN_EXTRUDER).openMbExtruder();
    } else {
      closeMbExtruder(true);
    }
  });

  // NECESSARY BECAUSE DOM HAS BEEN REBUILDED!
  dataOnClickThis();
  dataOnClick();
  dataOnClickTrue();
  dataOnChangeThis();
  dataOnChange();
  dataOnInput();
  dataOnInputThis();
  applyChosen();
  initDatepicker();
  if (getCookie('zmVisibleMbExtruder')) {
    // The extruder panel was open when the previous page was closed. Perhaps the filter settings were changed before the previous page was closed.
    $j(SIDEBAR_MAIN_EXTRUDER).openMbExtruder();
  }

  /* Need to change overflow for extruder sidebar
  * If the "chosen" drop-down list fits vertically into the browser window, then overflow = 'visible' is for beauty.
  * That is, the list will be on top of the block, and the block will not increase in height. Otherwise, we will set overflow = 'auto' for the panel so that the "chosen" drop-down list is fully accessible.
  * We listen to ".chosen-container" for ".chosen-container-active" to be added or removed.
  */
  document.querySelectorAll(".chosen-container").forEach(function(el) {
    const ob = new MutationObserver(function() {
      const parent = SIDEBAR_MAIN_EXTRUDER.querySelector('.filter-block');
      if (!parent) return; // Page closing moment
      if (el.classList.contains("chosen-container-active")) {
        const chosenDropBlock = el.querySelector('.chosen-drop');
        //const [leftDropBlock, topDropBlock] = findPos(chosenDropBlock); // Eslint complains about not using leftDropBlock
        const topDropBlock = findPos(chosenDropBlock)[1];

        if (chosenDropBlock.clientHeight + topDropBlock > window.innerHeight ) { // There is not enough space at the bottom
          parent.style.overflow = 'auto';
        } else {
          parent.style.overflow = 'visible';
        }
      } else {
        //parent.style.overflow = 'visible';
      }
    });
    ob.observe(el, {
      attributes: true,
      attributeFilter: ["class"]
    });
  });
}

// Get the position of an element. Relevant for nested position == fixed&absolute
function findPos(obj, foundScrollLeft, foundScrollTop) {
  var curleft = 0;
  var curtop = 0;
  if (obj.offsetLeft) curleft += parseInt(obj.offsetLeft);
  if (obj.offsetTop) curtop += parseInt(obj.offsetTop);
  if (obj.scrollTop && obj.scrollTop > 0) {
    curtop -= parseInt(obj.scrollTop);
    foundScrollTop = true;
  }
  if (obj.scrollLeft && obj.scrollLeft > 0) {
    curleft -= parseInt(obj.scrollLeft);
    foundScrollLeft = true;
  }
  if (obj.offsetParent) {
    const pos = findPos(obj.offsetParent, foundScrollLeft, foundScrollTop);
    curleft += pos[0];
    curtop += pos[1];
  } else if (obj.ownerDocument) {
    let thewindow = obj.ownerDocument.defaultView;
    if (!thewindow && obj.ownerDocument.parentWindow) thewindow = obj.ownerDocument.parentWindow;
    if (thewindow) {
      if (!foundScrollTop && thewindow.scrollY && thewindow.scrollY > 0) curtop -= parseInt(thewindow.scrollY);
      if (!foundScrollLeft && thewindow.scrollX && thewindow.scrollX > 0) curleft -= parseInt(thewindow.scrollX);
      if (thewindow.frameElement) {
        const pos = findPos(thewindow.frameElement);
        curleft += pos[0];
        curtop += pos[1];
      }
    }
  }

  return [curleft, curtop];
}

/* Handling <input> change */
function handleChangeInputTag(evt) {
  // Managing availability of channel stream selection
  manageChannelStream();
}

/* Handling a mouse click */
function handleClickGeneral(evt) {
  const target = evt.target;
  if (navbar_type == 'left') {
    if (SIDEBAR_MAIN_EXTRUDER.contains(target)) {
      // Click on any element inside the extruder panel from the Sidebar
    } else {
      // Click outside the extruder panel
      if (!SIDEBAR_MAIN.contains(target) &&
          //"datepicker" changes the DOM very quickly when the month changes. Closest does not have time to go through all the parents, but only manages to get to the first parent. It is necessary to additionally analyze '.ui-datepicker-prev' and '.ui-datepicker-next'
          !target.closest('.ui-datepicker') &&
          !target.closest('.ui-datepicker-prev') &&
          !target.closest('.ui-datepicker-next') &&
          !target.matches('button[name="deleteBtn"]')) { // Multi select clear button
        // Click outside the extruder panel Sidebar (except clicking on "datepicker"). Close the extruder panel
        closeMbExtruder();
      }
    }
    // Collapse or expand the menu.
    if (BTN_COLLAPSE && BTN_COLLAPSE.contains(target)) {
      setTimeout(function() {
        // Call only after finishing expanding or collapsing. Otherwise the dimensions will be incorrect.
        const collapsed = SIDEBAR_MAIN.classList.contains('collapsed');
        setCookie('zmSidebarMainCollapse', collapsed);
        changeAttrTitle(collapsed);
      }, 500);
    }
    // Extruder panel close button with filters. Appears on narrow screens
    if ('btnCloseExtruder' == target.id && SIDEBAR_MAIN_EXTRUDER) {
      closeMbExtruder();
    }
  }

  // Click on <input> to open the "datepicker" window
  // For ui-datepicker we track the change of style "display" and to front
  // This is necessary because some blocks, such as "extruder" always push themselves to the foreground. At the same time, "datepicker" should ALWAYS be displayed on top of all blocks. "z-index: XXX !important will not help in this case!
  if (target.classList.contains('hasDatepicker')) {
    const datepicker = document.getElementById('ui-datepicker-div');
    if (datepicker) {
      datepicker.style.removeProperty('z-index'); // Without this, problems are possible.
      datepicker.style.setProperty('z-index', '1000000', 'important'); //Now "datepicker" will always be displayed on top of other blocks.
    }
  }

  const controlMuteEl = (target.id && target.id.startsWith('controlMute'))
    ? target
    : target.closest('[id ^= "controlMute"]');
  if (controlMuteEl) {
    let mid = stringToNumber(controlMuteEl.id);
    if (isNaN(mid)) { // Global mute control (e.g., on Montage / multi-stream pages)
      // You can't call it with MODE='switch' here, as some monitors may have the volume on, while others may have the volume off. You need to get the current state of the MUTED icon!!!
      const setStateMuted = (controlMuteEl.textContent.trim() == 'volume_off') ? 'off' : 'on';
      controlMute(null, setStateMuted);
      document.querySelectorAll('[id ^= "controlMute"]').forEach(function(el) {
        // Let's specify the button state for each monitor on the page.
        mid = stringToNumber(el.id);
        if (isNaN(mid)) return; // Skip the global control
        const currentMonitor = getMonitorStream(mid);
        if (currentMonitor && typeof currentMonitor.controlMute === 'function') {
          currentMonitor.controlMute(setStateMuted);
        } else {
          controlMute(mid, setStateMuted);
        }
      });
    } else {
      const currentMonitor = getMonitorStream(mid);
      if (currentMonitor && typeof currentMonitor.controlMute === 'function') {
        currentMonitor.controlMute('switch');
      } else {
        controlMute(mid, 'switch');
      }
    }
  }
}

/* Handle any action on the touch screen */
function handleTouchActionGeneral(action, evt) {
  //https://developer.mozilla.org/en-US/docs/Web/API/Touch_events
  if (action == 'touchstart') {
    managePanZoomButton(evt);
  } else if (action == 'touchend') {
  } else if (action == 'touchcancel') {
  } else if (action == 'touchmove') {
    //evt.preventDefault();
  }
}

/* Processing any key press */
function handleKeydownGeneral(evt) {
  if (isLightboxOpen()) return;
  const target = evt.target;
  const key = evt.key;
  // Controls pressing "Enter" inside the sliding panel from Sidebar. Used to submit the form to the Console page.
  if (navbar_type == 'left' && key == 'Enter') {
    if (SIDEBAR_MAIN_EXTRUDER.contains(target)) {
      if (target.getAttribute('data-on-change')) {
        return;
      } else {
        const chosenContainer = target.closest('.chosen-container');
        if (chosenContainer && chosenContainer.previousElementSibling.getAttribute('data-on-change') == 'submitThisForm') {
          return;
        }
      }
      submitThisForm();
    }
  }

  // Handle Left/Right arrow navigation for visible replay controls in zone view
  if (currentView == 'zone') {
    if (evt.code === "ArrowRight" || evt.code === "ArrowLeft") {
      if (['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName) || target.isContentEditable) return;
      const controls = document.getElementById('replayControls');
      if (controls && isElementReallyVisible(controls)) {
        evt.preventDefault();
        zoneObjectSize_stepReplay(evt.code === "ArrowRight" ? 1 : -1);
      }
    }
  }
}

//Checks whether an element is visually rendered and at least partially within the viewport.
function isElementReallyVisible(el) {
  if (!el) return false;

  // 1. Check CSS visibility (display: none, visibility: hidden, opacity: 0)
  if (typeof el.checkVisibility === 'function') {
    if (!el.checkVisibility({checkOpacity: true, checkVisibilityCSS: true})) {
      return false;
    }
  }

  // 2. Check element dimensions and viewport intersection
  const rect = el.getBoundingClientRect();

  // Element has zero width or height
  if (rect.width === 0 || rect.height === 0) {
    return false;
  }

  // Check if the element is completely outside the viewport
  const windowHeight = window.innerHeight || document.documentElement.clientHeight;
  const windowWidth = window.innerWidth || document.documentElement.clientWidth;

  const isInViewport = (
    rect.top < windowHeight &&
    rect.bottom > 0 &&
    rect.left < windowWidth &&
    rect.right > 0
  );

  return isInViewport;
}

function handleMouseover(evt) {
  manageVisibilityVideoPlayerControlPanel(evt, 'show');

  if (navbar_type == 'left') {
    manageVisibilitySidebarExtruderPanel(evt, 'show');
  }
}

function handleMouseout(evt) {
  manageVisibilityVideoPlayerControlPanel(evt, 'hide');
  if (navbar_type == 'left') {
    manageVisibilitySidebarExtruderPanel(evt, 'hide');
  }
}

function isLightboxOpen() {
  return $j('body').hasClass('glightbox-open');
}

function manageVisibilitySidebarExtruderPanel(evt, action) {
  if (!showExtruderPanelOnMouseHover) return;
  if (evt.target.closest('#menuControlModule') &&
  // Avoid false positives when moving mouse inside '#menuControlModule'
      (evt.relatedTarget && evt.relatedTarget.closest('#menuControlModule') != evt.target.closest('#menuControlModule'))) {
    if (action == 'show') {
      $j(SIDEBAR_MAIN_EXTRUDER).openMbExtruder();
    } else if (action == 'hide') {
      // We don't do anything yet, because now the block closes either when you click on the button or anywhere on the page
    }
  }
}

function manageVisibilityVideoPlayerControlPanel(evt, action) {
  if (thisClickOnStreamObject(evt.target)) {
    let video = evt.target.querySelector('video');
    if (!video) {
      video = evt.target.tagName == 'VIDEO' ? evt.target : null;
    }
    if (!video) {
      video = evt.target.getAttribute('tagName');
    }
    if (video && !video.closest('#videoobj') && !video.closest('#thumb-overlay')) {
      // We do not touch the video.js object or thumbnail overlay videos, since they have their own controls.
      if (action == 'hide') {
        video.removeAttribute('controls');
      } else if (action == 'show') {
        video.setAttribute('controls', '');
      }
    }
  }
}

function initDatepicker() {
  if (currentView == 'events') {
    initDatepickerEventsPage();
  } else if (currentView == 'montagereview') {
    initDatepickerMontageReviewPage();
  } else if (currentView == 'report_event_audit') {
    initDatepickerReportEventAuditPage();
  }

  // When hiding the "datepicker" you need to clear the 'z-index' property so that it does not affect other elements
  document.querySelectorAll(".ui-datepicker").forEach(function(el) {
    const ob = new MutationObserver(function(mutations) {
      mutations.forEach(function(mutation) {
        if (mutation.attributeName === 'style' && mutation.target.style.display === 'none' && mutation.target.style.zIndex) {
          console.log(">>zIndex>", mutation.target.style.zIndex);
          mutation.target.style.removeProperty('z-index');
        }
      });
    });
    ob.observe(el, {
      attributes: true,
      attributeFilter: ["style"]
    });
  });
}

function managePanZoomButton(evt) {
  var url = "";
  if (panZoomEnabled) {
    const target = evt.target.closest('[id^="imageFeed"], [id^="videoFeedStream"], [id^="videoFeed"]');
    if (!target) {
      // Click was outside imageFeed & videoFeedStream
      $j('[id^="button_zoom"]').addClass('hidden');
      return;
    }
    let mid = stringToNumber(target.id);
    if (Number.isNaN(mid)) {
      // For example, MJPEG on Event page
      mid = stringToNumber(target.querySelector('[id^="imageFeed"], [id^="videoFeedStream"]')?.id);
    }
    if (Number.isNaN(mid)) {
      console.log("Unable to get monitor ID for the clicked object", evt.target);
      return;
    }
    const buttonClicked = evt.target.closest('button, .btn');
    $j('#button_zoom' + mid).removeClass('hidden');

    if (buttonClicked) {
      if (buttonClicked.className.includes('btn-view-watch')) {
        url = '?view=watch&mid='+mid;
      } else if (buttonClicked.className.includes('btn-edit-monitor')) {
        url = '?view=monitor&mid='+mid;
      } else if (buttonClicked.className.includes('btn-fullscreen')) {
        if (document.fullscreenElement) {
          closeFullscreen();
        } else {
          openFullscreen(document.getElementById('monitor'+mid));
        }
      }
    }
    if (url) {
      if (evt.ctrlKey) {
        window.open(url, '_blank');
      } else {
        window.location.assign(url);
      }
    }

    // On Montage page with mode==EDITING it is forbidden to use PanZoom
    if (currentView == 'montage' && mode == EDITING) return;
    if (thisClickOnStreamObject(evt.target)) {
      // Zoom by mouse click
      zmPanZoom.click(mid);
    }
  }
}

function closeMbExtruder(updateCookie = false) {
  if (!SIDEBAR_MAIN_EXTRUDER) return;
  if (updateCookie) {
    // We will save the panel visibility in cookies so that we can restore the state after opening a new page.
    // If the panel was open, it means that the filter was most likely adjusted.
    // It is probably worth analyzing whether a new page will be opened or the old one but with different parameters.
    setCookie('zmVisibleMbExtruder', !!SIDEBAR_MAIN_EXTRUDER.classList.contains('isOpened'));
  }
  $j(SIDEBAR_MAIN_EXTRUDER).closeMbExtruder();
  timeOutExtruderChange = setTimeout(function() {
    // Prevent premature reset of z-index, as Extruder does not disappear immediately
    SIDEBAR_MAIN_EXTRUDER.style.zIndex = 'unset';
  }, 300);
}

/*
* The call is configured in \www\skins\classic\views\_monitor_filters.php
* If many options were selected in the filter, then deleting them one by one takes a long time; it is easier to delete everything with one button.
*/
function resetSelectElement(el) {
  const selectElement = $j('select[name="'+el.getAttribute('data-select-target')+'"]');
  if (!selectElement.length) {
    console.log('No element found for select[name="'+el.getAttribute('data-select-target')+'"]');
    return;
  }
  selectElement.val('');
  applyChosen(selectElement);
  selectElement.change();
}

function getMonitorStream(mid) { // RENAME to getStream(), but it is already in montage.js, so merge!!!
  let liveStreamObj = null;
  const hasMonitorsArray = (typeof monitors !== 'undefined' && monitors && typeof monitors.find === 'function');
  if (hasMonitorsArray) {
    // Multi-stream and zone setup pages using a `monitors` array (e.g., montage, zones, zone)
    liveStreamObj = monitors.find((o) => parseInt(o['id'], 10) === parseInt(mid, 10)) || null;
  } else if (typeof monitorStream !== 'undefined' && monitorStream) {
    // Single-stream live view pages using a single `monitorStream` instance (e.g., watch)
    liveStreamObj = monitorStream;
  }

  // Recorded event playback container for this monitor (supports both single-event and multi-stream pages)
  const hasMid = (mid !== undefined && mid !== null && mid !== '');
  let recordedStreamEl = hasMid ? document.getElementById('videoFeedStream' + mid) : null;
  if (!recordedStreamEl && !hasMonitorsArray && !(typeof monitorStream !== 'undefined' && monitorStream)) {
    recordedStreamEl = document.querySelector('[id ^= "videoFeedStream"]');
  }

  if (recordedStreamEl && (!liveStreamObj || (liveStreamObj.started === false && !liveStreamObj.starting && typeof recordedStreamEl.querySelector === 'function' && recordedStreamEl.querySelector('video, img')))) {
    return recordedStreamEl;
  }
  return liveStreamObj || recordedStreamEl;
}

function initPageGeneral() {
  $j(document).on('keyup.global keydown.global', function handleKey(e) {
    shifted = e.shiftKey ? e.shiftKey : e.shift;
    ctrled = e.ctrlKey;
    alted = e.altKey;
  });

  if (navbar_type == 'left') {
    if ((!isTouchDevice() || !isMobile()) && NAVBAR_RELOAD) {
      // Increase the width of the scrollbar for NON-mobile or NON-touch devices
      NAVBAR_RELOAD.classList.add('high-scroll-bar');
    }
    changeAttrTitle();
    setTimeout(function() {
      // It takes time for all DOM actions to complete, especially with regard to block visibility.
      insertControlModuleMenu();
      isNavbarOverflown();
    }, 200);

    // Swipe support, configurable via "data-swipe" in \skins\classic\includes\functions.php
    document.addEventListener('swiped', function addListenerGlobalSwiped(e) {
      //console.log(e.detail); // see event data below
      if (e.detail.dir == 'right') {
        if (e.detail.xStart < 80) {
          // SideBar Management
          if (SIDEBAR_MAIN.classList.contains('toggled')) { // The menu is already visible, but you can expand it wider
            SIDEBAR_MAIN.classList.remove('collapsed');
          } else {
            SIDEBAR_MAIN.classList.add('toggled');
          }
        }
      } else if (e.detail.dir == 'left') {
        if ((e.detail.xStart < 80) || ((e.detail.xStart < 250) && (!SIDEBAR_MAIN.classList.contains('collapsed') && SIDEBAR_MAIN.classList.contains('toggled')))) {
          // SideBar Management
          if (!SIDEBAR_MAIN.classList.contains('collapsed') && SIDEBAR_MAIN.classList.contains('toggled')) { // Fully expanded
            SIDEBAR_MAIN.classList.add('collapsed');
          } else {
            SIDEBAR_MAIN.classList.remove('toggled');
          }
        }
      } else if (e.detail.dir == 'down') {
      } else if (e.detail.dir == 'up') {
      }
    });
  }

  // The stats panel can wrap to another line, which moves everything below the navbar, so
  // rescale then. Only a change of height matters: a ResizeObserver also reports the size it
  // starts with, and the figures change width on every refresh, and rescaling for either
  // resized the video on the event and watch views for nothing.
  // The left navbar can be collapsed and expanded, which will change the space available for displaying the stream.
  let navbarReloadHeight = null;
  var observerNavbarReload = new window.ResizeObserver((entries) => {
    const height = entries[entries.length - 1].contentRect.height;
    if ((navbarReloadHeight !== null && height != navbarReloadHeight) || navbar_type == 'left') endOfResize();
    navbarReloadHeight = height;
  });
  if (NAVBAR_RELOAD) {
    observerNavbarReload.observe(NAVBAR_RELOAD);
  }

  if (['montage', 'watch', 'devices', 'reports', 'monitorpreset', 'monitorprobe', 'onvifprobe', 'timeline'].includes(currentView)) {
    mainContent = document.getElementById('page');
  } else if (currentView == 'options') {
    mainContent = document.getElementById('optionsContainer');
  }
  var mainContentJ = $j(mainContent);

  /* Assigning global handlers!
  ** IMPORTANT! It will not be possible to remove assigned handlers using the removeEventListener method, since the functions are anonymous
  */
  document.body.addEventListener('input', function addListenerGlobalInputTag(event) {
    handleChangeInputTag(event);
  });
  document.body.addEventListener('click', function addListenerGlobalClick(event) {
    handleClickGeneral(event);
  });
  document.body.addEventListener('keydown', function addListenerGlobalKeydown(event) {
    handleKeydownGeneral(event);
  });

  document.body.addEventListener('mouseover', function addListenerGlobalMouseover(event) {
    handleMouseover(event);
  });
  document.body.addEventListener('mouseout', function addListenerGlobalMouseout(event) {
    handleMouseout(event);
  });

  // Support for touch devices.
  ['touchstart', 'touchend', 'touchcancel', 'touchmove'].forEach(function(action) {
    document.addEventListener(action, function addListenerGlobalTouchAction(event) {
      handleTouchActionGeneral(action, event);
    }, {passive: false}); // false - to avoid an error "Unable to preventDefault inside passive event listener due to target being treated as passive."
  });

  // Remove the 'controls' attribute in all 'video' tags to be controlled using 'manageVisibilityVideoPlayerControlPanel'
  setTimeout(function() {
    // Delay required for DOM rendering
    document.querySelectorAll("video").forEach(function removeControlsAttributeFromVideoTags(el) {
      el.removeAttribute('controls');
    });
  }, 200);

  // https://web.dev/articles/bfcache Firefox has a peculiar behavior of caching the previous page.
  // The problem also occurs on some Linux (Chromium) and Android (Chrome) devices.
  window.addEventListener('pageshow', (event) => {
    if (event.persisted) {
      // Do any checks and updates to the page
      window.location.reload( true );
    }
  });

  function addListenerGlobalBeforeunload(event) {
    /* Due to bfcache etc, we should really limit any changes we might make.  We will have to undo them if we then get a back button click */
    //window.removeEventListener('beforeunload', addListenerGlobalBeforeunload);
    //event.preventDefault();
    if (navbar_type == 'left') {
      closeMbExtruder(true);
    }

    const href = event.target.activeElement.href;
    if (href && (href.indexOf('view=archive') != -1 || href.indexOf('view=download') != -1)
      || event.target.activeElement.id == 'exportButton') {
      // Clicked on the link to download the generated file in the modal window
      // on the Events page or when automatic download of generated files was enabled
      return;
    }

    if (mainContent && !skipPageLeaveAnimation) {
      if (mainContentJ.css('display') == 'flex') {
        // If flex-grow is set to a value > 0 then "height" will be ignored!
        mainContentJ.css({flex: "0 1 auto"});
      }
      if (typeof ZM_WEB_ANIMATIONS === 'undefined' || !ZM_WEB_ANIMATIONS) {
        // mainContentJ.css({display: "none"});
      } else {
        mainContentJ.animate({height: 0}, 300, function rollupBeforeunloadPage() {
          mainContentJ.css({display: "none"});
        });
      }
    }
    //event.returnValue = '';
  }
  window.addEventListener('beforeunload', addListenerGlobalBeforeunload);

  // Opens images in a zoomable GLightbox viewer.
  // GLightbox inserts data-title as HTML. Use only trusted, fixed titles;
  // never pass event or monitor text (Name, Cause, Notes).
  if (typeof GLightbox === 'function') {
    // Otherwise, GLightbox will not be able to determine the type of object being returned by the PHP script.
    document.querySelectorAll('a.glightbox').forEach((link) => {
      if (link.href.includes('view=image')) link.dataset.type = 'image';

      // Prefer data-title, falling back to the link's title and then the nested image's title.
      const title = link.dataset.title ||
        link.getAttribute('title') ||
        link.querySelector('img')?.title;

      if (title) {
        // Escape HTML special characters to ensure the title is displayed as plain text by GLightbox.
        link.dataset.title = escapeHTML(title);
      }
    });

    try {
      // eslint-disable-next-line new-cap
      lightbox = GLightbox({
        touchNavigation: true,
        loop: true
      });
      if (lightbox && typeof lightbox.on === 'function') {
        document.dispatchEvent(new CustomEvent('zm:lightboxReady', {
          detail: lightbox
        }));
      }
    } catch (error) {
      console.error('Failed to initialize GLightbox:', error);
    }
  }
}

// Called when monitor filters change - refreshes table via AJAX instead of full page reload
function monitorFilterOnChange(element) {
  // Save filter values to cookies for persistence
  var form = (element && element.form) ? element.form : document.forms['monitorFiltersForm'];
  if (form) {
    // Define filter fields to save (using var names without [] suffix for consistency)
    var filterFields = [
      {name: 'GroupId[]', cookieName: 'GroupId'},
      {name: 'ServerId[]', cookieName: 'ServerId'},
      {name: 'StorageId[]', cookieName: 'StorageId'},
      {name: 'Status[]', cookieName: 'Status'},
      {name: 'Capturing[]', cookieName: 'Capturing'},
      {name: 'Analysing[]', cookieName: 'Analysing'},
      {name: 'Recording[]', cookieName: 'Recording'},
      {name: 'MonitorId[]', cookieName: 'MonitorId'},
      {name: 'MonitorName', cookieName: 'MonitorName'},
      {name: 'Source', cookieName: 'Source'}
    ];

    filterFields.forEach(function(fieldInfo) {
      var field = form.elements[fieldInfo.name];
      if (field) {
        // Check if it's a multi-value field (ends with [] or is select-multiple)
        var isMultiValue = fieldInfo.name.endsWith('[]') || field.multiple || field.type === 'select-multiple';

        if (isMultiValue) {
          // Handle multi-select dropdowns and array fields
          var selected = $j(field).val();
          if (selected && selected.length > 0) {
            setCookie('zmFilter_' + fieldInfo.cookieName, JSON.stringify(selected));
          } else {
            setCookie('zmFilter_' + fieldInfo.cookieName, '');
          }
        } else if (field.type === 'text') {
          // Handle text inputs
          setCookie('zmFilter_' + fieldInfo.cookieName, field.value);
        }
      }
    });
  }

  // On console view with bootstrap-table, just refresh the table
  if (typeof table !== 'undefined' && table.length) {
    table.bootstrapTable('refresh');
  } else {
    // Fall back to full page reload on other views
    submitThisForm(element);
  }
}

function isEmpty(obj) {
  return obj && typeof obj === 'object' && Object.keys(obj).length === 0;
}

function copyAllAttributesDOMElement(fromEl, toEl) {
  for (const attr of fromEl.attributes) {
    toEl.setAttribute(attr.name, attr.value);
  }
};

function replaceDOMElement(fromEl, toTypeEl) {
  let newEl = fromEl;
  if (fromEl.nodeName != toTypeEl.toUpperCase()) {
    const container = fromEl.parentNode;
    newEl = document.createElement(toTypeEl);
    copyAllAttributesDOMElement(fromEl, newEl);
    fromEl.parentNode.removeChild(fromEl);
    container.appendChild(newEl);
  }
  return newEl;
};

function monitorsSetScale(id=null) {
  id = stringToNumber(id);
  if (!isNaN(id)) {
    let currentMonitor;
    if (typeof monitorStream !== 'undefined' && monitorStream !== false) {
      //monitorStream used on Watch page.
      currentMonitor = monitorStream;
    } else if (typeof monitors !== 'undefined') {
      //used on Montage, Watch & Event page.
      currentMonitor = monitors.find((o) => {
        return parseInt(o["id"]) === id;
      });
    } else {
      console.log("Stream is missing.");
      return;
    }
    _setScale(currentMonitor);
  } else { // Not a specific stream, but all streams.
    for ( let i = 0, length = monitors.length; i < length; i++ ) {
      _setScale(monitors[i]);
    } // end foreach monitor
  }

  function _setScale(currentMonitor) {
    const id = currentMonitor.id;
    if (!(currentMonitor.width > 0 && currentMonitor.height > 0)) {
      console.log("Size of monitor is not known yet, not scaling ", id);
      return;
    }
    const panZoomScale = (panZoomEnabled && typeof zmPanZoom !== 'undefined') ? zmPanZoom.panZoom[id].getScale() : 1;
    let resize = false;
    let width = 'auto';
    let height = 'auto';
    let overrideHW = false;
    let defScale = 0;
    const ratio = currentMonitor.width / currentMonitor.height;
    const landscape = ratio > 1 ? true : false; //Image orientation.
    const liveStream = currentMonitor.getElement();
    const monitor_div = document.getElementById('monitor'+id);
    if (!monitor_div) {
      console.log("No monitor div for ", id);
      return;
    }
    const scale = $j('#scale').val();
    if (scale) {
      if (scale == '0') {
        //Auto, Width is calculated based on the occupied height so that the image and control buttons occupy the visible part of the screen.
      } else if (scale == '100') {
        //Actual, 100% of original size
        width = currentMonitor.width + 'px';
        height = currentMonitor.height + 'px';
        overrideHW = true;
      } else if (scale == 'fit_to_width') {
        //Fit to screen width
        width = parseInt(monitor_div.clientWidth * panZoomScale) + 'px';
        defScale = parseInt(monitor_div.clientWidth / currentMonitor.width * panZoomScale * 100);
        overrideHW = true;
      } else if (scale.indexOf("px") > -1) {
        // If the aspect ratio specified in the monitor settings does not correspond to the actual aspect ratio of the video, then:
        // - For MJPEG player, the video will be displayed according to the specified aspect ratio.
        // - For other players, taking into account the actual video aspect ratio.
        if (landscape) {
          width = scale;
          //height = parseInt(scale) / ratio + 'px';
          defScale = parseInt(Math.min(stringToNumber(scale), window.innerWidth) / currentMonitor.width * panZoomScale * 100);
        } else {
          width = parseInt(parseInt(scale) * ratio) + 'px';
          //height = scale;
          defScale = parseInt(Math.min(stringToNumber(scale), window.innerHeight) / currentMonitor.height * panZoomScale * 100);
        }
        overrideHW = true;
      }
      resize = true;
    } else { // Montage page does not have "scale"
      width = parseInt(liveStream.clientWidth * panZoomScale) + 'px';
      height = parseInt(liveStream.clientHeight * panZoomScale) + 'px';
    }

    currentMonitor.setScale(defScale, width, height, {resizeImg: resize, scaleImg: panZoomScale, streamQuality: $j('#streamQuality').val()});

    if (overrideHW) {
      if (scale == 'fit_to_width') {
        liveStream.style.width = width;
        liveStream.style.height = '';
        liveStream.style.maxWidth = '';
        monitor_div.style.width = 'auto';
        monitor_div.style.height = '';
        monitor_div.style.maxWidth = '';
      } else if (scale.indexOf("px") > -1) {
        liveStream.style.width = '';
        liveStream.style.height = height;
        liveStream.style.maxWidth = '100%';
        monitor_div.style.width = width;
        monitor_div.style.height = '';
        monitor_div.style.maxWidth = '100%';
      } else if (scale == '100') {
        liveStream.style.width = width;
        liveStream.style.height = height;
        liveStream.style.maxWidth = '';
        monitor_div.style.width = 'fit-content';
        monitor_div.style.height = '';
        monitor_div.style.maxWidth = '';
      } else {
        liveStream.style.width = width;
        liveStream.style.height = height;
        liveStream.style.maxWidth = '';
        monitor_div.style.width = '100%';
        monitor_div.style.height = '';
        monitor_div.style.maxWidth = '';
      }
    }

    if (scale == '0') {
      const fillVideo = true; //true = In AUTO mode it will stretch to the full width, but will spoil the proportions if they do not correspond to the actual proportions in the monitor settings!!!
      const tagVideo = (liveStream.tagName == 'VIDEO') ? liveStream : liveStream.querySelector('video');
      if (tagVideo) {
        if (fillVideo) {
          tagVideo.style.width = '';
          tagVideo.objectFit = 'fill';
        } else {
          tagVideo.style.width = 'auto';
          tagVideo.objectFit = '';
        }
      }
    }
  } // End function _setScale
  setButtonSizeOnStream();
  setTextSizeOnInfoBlocks();
} // End function monitorsSetScale

function connectAudioMotion(mid) {
  const selectorWhatDisplay = document.getElementById('whatDisplay');
  const monitorStream = getMonitorStream(mid);
  const defaultWhatDisplay = (typeof eventData !== 'undefined') ? eventData.whatDisplay : (monitorStream) ? monitorStream.whatDisplay : null;

  if (!selectorWhatDisplay || (-1 !== selectorWhatDisplay.value.toLowerCase().indexOf('default'))) { // Default monitor settings
    if (defaultWhatDisplay && (-1 === defaultWhatDisplay.toLowerCase().indexOf('audio'))) return;
  } else {
    if (-1 === selectorWhatDisplay.value.toLowerCase().indexOf('audio')) return;
  }

  const audioMotion = document.querySelector('audio-motion#audioVisualization' + mid);
  if (audioMotion && audioMotion.init) {
    audioMotion.init();
  } else {
    console.log(`connectToMediaStreamSource not possible. 'audio-motion'=`, $j(audioMotion));
  }
};

function hideAudioMotion(mid) {
  const audioMotion = document.querySelector('audio-motion#audioVisualization' + mid);
  if (audioMotion && audioMotion.hide) {
    audioMotion.hide();
  }
};

function destroyAudioMotion(mid) {
  const audioMotion = document.querySelector('audio-motion#audioVisualization' + mid);
  if (audioMotion && audioMotion.destroy) {
    audioMotion.destroy();
  }
};

function pauseAudioMotion(mid) {
  const audioMotion = document.querySelector('audio-motion#audioVisualization' + mid);
  if (audioMotion && audioMotion.pause) {
    audioMotion.pause();
  }
};

/*IMPORTANT DO NOT CALL WITHOUT CONSCIOUS NEED!!!*/
// https://habr.com/ru/companies/timeweb/articles/667148/
async function getTracksFromStream(videoFeedStream) {
  if (!videoFeedStream) {
    console.log(`Unable to get tracks from stream because the stream is missing.`);
    dispatchTracksReceived(videoFeedStream, {
      status: 'failed',
      reason: 'invalid-stream'
    });
    return;
  }
  const mid = (typeof eventData !== 'undefined') ? eventData.MonitorId : (videoFeedStream) ? videoFeedStream.id : null;
  if (!mid) {
    console.log(`getTracksFromStream: Unable to get Monitor.ID for`, videoFeedStream);
    dispatchTracksReceived(videoFeedStream, {
      status: 'failed',
      reason: 'monitor-id-not-found'
    });
    return;
  }
  const playbackSessionId = videoFeedStream.playbackSessionId;

  let el = null;
  if (typeof videoFeedStream.getElement === 'function') {
    el = (-1 !== videoFeedStream.activePlayer.indexOf('go2rtc'))
      ? document.querySelector('[id ^= "liveStream' + videoFeedStream.id + '"] video')
      : videoFeedStream.getElement();
  } else if (typeof videoFeedStream.querySelector === 'function') {
    el = videoFeedStream.querySelector('video');
  }
  videoFeedStream.mediaStream = videoFeedStream.audioTrack = videoFeedStream.videoTrack = null;

  if (!el) {
    console.log(`"Video stream" NOT found for monitor ID=${mid}.`);
    dispatchTracksReceived(videoFeedStream, {
      status: 'failed',
      reason: 'video-element-not-found'
    });
    return;
  }
  let streamCaptureNotSupported = false;
  let stream = null;

  // We should NOT call captureStream again, as there may be problems with capturing the stream!
  let moz = false; // Detecting Firefox
  if ("captureStream" in el) {
    stream = await el.captureStream();
  } else if ("mozCaptureStreamUntilEnded" in el) {
    stream = await el.mozCaptureStreamUntilEnded();
    moz = true;
  } else {
    console.warn(`"captureStream" NOT found in STREAM for monitor ID=${mid} or not supported by the browser.`);
    streamCaptureNotSupported = true; // This will enable the volume control if the browser does not support captureStream (for example, Safari)
  }
  if (!streamSessionActive(videoFeedStream, playbackSessionId)) {
    console.debug(`RACE [${playbackSessionId}] getTracksFromStream() aborted`);
    stopMediaStreamTracks(stream);
    dispatchTracksReceived(videoFeedStream, {
      status: 'aborted',
      reason: 'playback-session-changed'
    });
    return;
  }

  if (stream) {
    const timeoutStreamActive = 20000;
    const startTime = Date.now();
    const streamActive = await waitUntil(() => (stream.active || videoFeedStream.started === false), timeoutStreamActive); // We are waiting for the stream to become active.
    if (!streamSessionActive(videoFeedStream, playbackSessionId)) {
      console.debug(`RACE [${playbackSessionId}] waitUntil() aborted`);
      stopMediaStreamTracks(stream);
      dispatchTracksReceived(videoFeedStream, {
        status: 'aborted',
        reason: 'playback-session-changed'
      });
      return;
    }
    if (streamActive !== false && videoFeedStream.started !== false) {
      console.debug(`Stream for monitor with ID=${mid} became active within ${(streamActive/1000).toFixed(2)} seconds.`);
    } else {
      console.warn(`Within ${((Date.now() - startTime)/1000).toFixed(2)} seconds, the stream for monitor with ID=${mid} did not become active.`);

      // The captured MediaStream never became active.
      // Stop all tracks to release browser resources before returning.
      stopMediaStreamTracks(stream);

      dispatchTracksReceived(videoFeedStream, {
        status: 'failed',
        reason: 'stream-inactive'
      });
      return;
    }

    if (videoFeedStream.started === undefined || videoFeedStream.started) { // Event page || Watch/Montage
      // While we were waiting for Media Stream activity, the video stream may have stopped.
      videoFeedStream.audioTrack = stream.getAudioTracks()[0];
      videoFeedStream.videoTrack = stream.getVideoTracks()[0];
      videoFeedStream.mediaStream = stream;
      if (moz && videoFeedStream.audioTrack) {
        // Fix Firefox https://stackoverflow.com/questions/72401396/usage-of-mozcapturestream-stop-audio-output-of-video-element
        const ctx = new AudioContext();
        const dest = ctx.createMediaStreamSource(stream);
        dest.connect(ctx.destination);
      }
    } else {
      console.debug(`Stream for monitor ID=${mid} is not running. mediaStream is not assigned for a stream.`);
    }
  } else if (!streamCaptureNotSupported) {
    console.warn(`Failed to capture stream for monitor ID=${mid} while receiving tracks.`);
  }

  console.debug(`mediaStream for ID=${mid}:`, videoFeedStream.mediaStream);
  console.debug(`audioTrack for ID=${mid}:`, videoFeedStream.audioTrack);
  // Without captureStream (Safari) the tracks cannot be seen, so there may be audio
  videoFeedStream.audioPossible = !!(videoFeedStream.audioTrack || streamCaptureNotSupported);
  console.debug(`videoTrack for ID=${mid}:`, videoFeedStream.videoTrack);
  if (typeof videoFeedStream.volumeControlsHandler === 'function') {
    videoFeedStream.volumeControlsHandler(videoFeedStream.audioPossible ? 'enable' : 'disable');
  }
  updateMontageGlobalVolumeControls();

  if (videoFeedStream.started === false) {
    console.debug(`RACE [${playbackSessionId}] activePlayer: "${videoFeedStream.activePlayer || "not defined"}" skip tracksReceived because stream for monitor ID=${mid} stopped`);
    return;
  }

  dispatchTracksReceived(videoFeedStream, {
    status: 'success'
  });
};

/**
* status: 'failed', 'aborted', 'success'
*/
const dispatchTracksReceived = function(videoFeedStream, {
  status,
  reason = null
} = {}) {
  const objStream = (videoFeedStream?.dispatchEvent instanceof Function) ? videoFeedStream : videoFeedStream?.element;
  if (objStream) {
    objStream.dispatchEvent(new CustomEvent('zm:tracksReceived', {
      detail: {
        monitorId: (typeof eventData !== 'undefined') ? eventData.MonitorId : videoFeedStream?.id,
        status,
        reason,
        activePlayer: videoFeedStream?.activePlayer ?? null,
        stream: {
          mediaStream: videoFeedStream?.mediaStream ?? null,
          audioTrack: videoFeedStream?.audioTrack ?? null,
          videoTrack: videoFeedStream?.videoTrack ?? null
        }
      }
    }));
  } else {
    console.warn(`No stream found for ${videoFeedStream}. dispatchEvent for 'zm:tracksReceived' will not be added.`);
  }
};

/**
 * Stop all tracks of a MediaStream and release its resources.
 *
 * @param {MediaStream|null|undefined} stream
 */
function stopMediaStreamTracks(stream) {
  if (!(stream instanceof MediaStream)) return;
  stream.getTracks().forEach((track) => track.stop());
}

const waitUntil = (condition, timeout = 0) => {
  const startTime = Date.now();
  let currentTime;

  return new Promise((resolve) => {
    if (condition()) {
      currentTime = Date.now();
      resolve(currentTime - startTime);
    } else {
      const interval = setInterval(() => {
        currentTime = Date.now();
        if (timeout !== 0 && ((currentTime - startTime) > timeout)) {
          clearInterval(interval);
          resolve(false);
        } else {
          if (!condition()) return;
          clearInterval(interval);
          resolve(currentTime - startTime);
        }
      }, 100);
    }
  });
};

const createVolumeSlider = function(volumeSlider, audioStream=null) {
  if (!volumeSlider) return;
  const defaultVolume = (volumeSlider.getAttribute("data-volume") || 50);
  const iconMute = getIconMute(stringToNumber(volumeSlider.id));

  noUiSlider.create(volumeSlider, {
    start: [(defaultVolume) ? defaultVolume : (audioStream) ? audioStream.volume * 100 : 50],
    step: 1,
    //behaviour: 'unconstrained',
    behaviour: 'tap',
    connect: [true, false],
    range: {
      'min': 0,
      'max': 100
    },
    /*tooltips: [
      //true,
      { to: function(value) { return value.toFixed(0) + '%'; } }
    ],*/
  });
  volumeSlider.allowSetValue = true;
  volumeSlider.noUiSlider.on('update', function onUpdateUiSlider(values, handle) {
    const valueSlider = values[0];
    if (audioStream) audioStream.volume = valueSlider/100;
    if (valueSlider > 0 && (!audioStream || (audioStream && !audioStream.muted))) {
      iconMute.innerHTML = 'volume_up';
      volumeSlider.classList.remove('noUi-mute');
    } else {
      iconMute.innerHTML = 'volume_off';
      volumeSlider.classList.add('noUi-mute');
    }
    //console.log("Audio volume slider event: 'update'");
  });
  volumeSlider.noUiSlider.on('end', function onEndUiSlider(values, handle) {
    volumeSlider.allowSetValue = true;
    //console.log("Audio volume slider event: 'end'");
  });
  volumeSlider.noUiSlider.on('start', function onStartUiSlider(values, handle) {
    volumeSlider.allowSetValue = false; // Let's prohibit changing the Value using the "Set" method, otherwise there will be lags and collapse when directly moving the slider with the mouse...
    //console.log("Audio volume slider event: 'start'");
  });
  volumeSlider.noUiSlider.on('set', function onSetUiSlider(values, handle) {
    //console.log("Audio volume slider event: 'set'");
  });
  volumeSlider.noUiSlider.on('slide', function onSlideUiSlider(values, handle) {
    if (audioStream) {
      if (audioStream.volume > 0 && audioStream.muted) {
        iconMute.innerHTML = 'volume_up';
        audioStream.muted = false;
      }
    } else { // For all monitors
      document.querySelectorAll('[id ^= "volumeSlider"]').forEach(function(el) {
        const mid = stringToNumber(el.id);
        if (isNaN(mid)) return;
        const stream = getAVStream(mid);
        const valueSlider = values[0];
        if (stream) stream.volume = valueSlider/100;
        const iconMute = getIconMute(mid);
        if (iconMute) iconMute.innerHTML = (valueSlider > 0) ? 'volume_up' : 'volume_off';
        if (stream) stream.muted = (valueSlider > 0) ? false : true;
      });
    }
    //console.log("Audio volume slider event: 'slide'");
  });
};

const destroyVolumeSlider = function(volumeSlider) {
  if (volumeSlider) {
    if (volumeSlider.noUiSlider) {
      volumeSlider.noUiSlider.destroy();
      volumeSlider.noUiSlider = null;
    }
    const mid = stringToNumber(volumeSlider.id);
    if (!isNaN(mid)) changeStateIconMute(mid, '');
  }
};

const changeStateIconMute = function(mid, volume) {
  //const volumeControls = getVolumeControls(mid);
  //const disabled = (volumeControls) ? volumeControls.classList.contains('disabled') : false;
  const iconMute = getIconMute(mid);
  if (iconMute) {
    iconMute.innerHTML = (volume == 'on') ? 'volume_up' : (volume == 'off') ? 'volume_off' : '';
  }
  return iconMute;
};

const changeVolumeSlider = function(mid, volume) {
  const volumeControls = getVolumeControls(mid);
  const volumeSlider = getVolumeSlider(mid);
  if (volumeSlider) {
    let disabled = false;
    if (volumeControls) {
      disabled = volumeControls.classList.contains('disabled');
    }
    if (volume == 'on') {
      volumeSlider.classList.remove('noUi-mute');
    } else if (volume == 'off') {
      volumeSlider.classList.add('noUi-mute');
    }
    if (volumeSlider.noUiSlider) {
      (disabled) ? volumeSlider.noUiSlider.disable() : volumeSlider.noUiSlider.enable();
    }
  }
  return volumeSlider;
};

const controlMute = function(mid, mode = 'switch') {
  let volumeSlider = getVolumeSlider(mid);
  const audioStream = getAVStream(mid);
  const volumeControls = getVolumeControls(mid);
  const disabled = (volumeControls) ? volumeControls.classList.contains('disabled') : false;

  if (volumeSlider && volumeSlider.noUiSlider) {
    (disabled) ? volumeSlider.noUiSlider.disable() : volumeSlider.noUiSlider.enable();
  }

  if (disabled) {
    console.log(`Volume control is disabled in controlMute for monitor ID=${mid}`);
    return;
  }
  if (mid && !audioStream) {
    console.log(`No audiostream! in controlMute for monitor ID=${mid}`);
    return;
  }

  if (mode=='switch') {
    if (audioStream.muted) {
      changeStateIconMute(mid, 'on');
      volumeSlider = changeVolumeSlider(mid, 'on');
      if (mid) {
        audioStream.muted = false;
        if (volumeSlider && volumeSlider.noUiSlider) {
          audioStream.volume = volumeSlider.noUiSlider.get() / 100;
        }
      } else { // For all monitors

      }
    } else {
      changeStateIconMute(mid, 'off');
      changeVolumeSlider(mid, 'off');
      if (mid) {
        audioStream.muted = true;
      } else { // For all monitors

      }
    }
  } else if (mode=='on') {
    changeStateIconMute(mid, 'off');
    changeVolumeSlider(mid, 'off');
    if (mid) {
      audioStream.muted = true;
    } else { // For all monitors

    }
  } else if (mode=='off') {
    changeStateIconMute(mid, 'on');
    volumeSlider = changeVolumeSlider(mid, 'on');
    if (mid) {
      audioStream.muted = false;
      if (volumeSlider && volumeSlider.noUiSlider) {
        audioStream.volume = volumeSlider.noUiSlider.get() / 100;
      }
    } else { // For all monitors

    }
  }
};

const getVolumeControls = function(mid=null) {
  return (mid && !isNaN(mid)) ? document.getElementById('volumeControls'+mid) : document.getElementById('volumeControls');
};

const getVolumeSlider = function(mid=null) {
  return (mid && !isNaN(mid)) ? document.getElementById('volumeSlider'+mid) : document.getElementById('volumeSlider');
};

const getIconMute = function(mid=null) {
  return (mid && !isNaN(mid)) ? document.getElementById('controlMute'+mid) : document.getElementById('controlMute');
};

/**
 * Resolves the underlying HTML media element (<video>, <img>, or <video-stream>)
 * for the specified monitor ID across both live and recorded playback modes.
 *
 * Player DOM structures:
 * - Go2RTC renders `<video-stream id="liveStreamXX"><video></video></video-stream>`
 * - RTSP2Web renders `<video id="liveStreamXX"></video>`
 * - Recorded event / archive playback renders `#evtStreamXX` or `#videoFeedStreamXX video`
 *
 * Note: `this.getElement()` on MonitorStream may eventually be unified with this helper,
 * though the broader implications across stream lifecycle callers need separate analysis.
 *
 * Algorithm:
 * 1. Locates both the live stream node (`#liveStream<mid> video` or `#liveStream<mid>`)
 *    and the recorded playback node (`#evtStream<mid>` or `#videoFeedStream<mid> video`).
 * 2. Queries `getMonitorStream(mid)` to check which stream context is currently active.
 *    If the active stream corresponds to or wraps the recorded playback node, returns
 *    that recorded element so volume/mute controls bind to the active recording even when
 *    a stopped `#liveStream<mid>` remains in the DOM.
 * 3. Otherwise falls back to the live element, or the recorded element if no live node exists.
 *
 * @param {number|string} mid Monitor ID
 * @return {HTMLElement|null}
 */
const getAVStream = function(mid) {
  const liveEl = document.querySelector('#liveStream' + mid + ' video') || document.getElementById('liveStream' + mid);
  const evtEl = document.getElementById('evtStream' + mid) || document.querySelector('#videoFeedStream' + mid + ' video');
  const activeStream = (typeof getMonitorStream === 'function') ? getMonitorStream(mid) : null;
  if (activeStream && evtEl && (activeStream === evtEl || (typeof activeStream.contains === 'function' && activeStream.contains(evtEl)))) {
    return evtEl;
  }
  return liveEl || evtEl;
};

const setVolumeControlsEnabled = function(mid, enabled) {
  const volumeControls = getVolumeControls(mid);
  if (volumeControls) {
    if (enabled) {
      volumeControls.classList.remove('disabled');
    } else {
      volumeControls.classList.add('disabled');
    }
  }
  const volumeSlider = getVolumeSlider(mid);
  if (volumeSlider && volumeSlider.noUiSlider) {
    if (enabled) {
      volumeSlider.noUiSlider.enable();
    } else {
      volumeSlider.noUiSlider.disable();
    }
  }
};

const updateMontageGlobalVolumeControls = function() {
  if (typeof monitors === 'undefined') return;
  const hasAudio = monitors.some(function(monitor) {
    if (!monitor) return false;
    if (monitor.audioPossible) return true;
    const activeStream = (typeof getMonitorStream === 'function') ? getMonitorStream(monitor.id) : null;
    return !!(activeStream && activeStream.audioPossible);
  });
  const volumeControls = getVolumeControls();
  if (volumeControls && hasAudio && volumeControls.classList.contains('disabled')) {
    // The page starts muted, so show the slider and the icon the same way
    changeStateIconMute(null, 'off');
    changeVolumeSlider(null, 'off');
  }
  setVolumeControlsEnabled(null, hasAudio);
};

const replaceDoubleTildeToBR = function(str) {
  return (str.replaceAll("~~", "<br/>"));
};

const createClickableLink = function(text) {
  const text1=text.replace(/(\b(https?|ftp|file):\/\/[-A-Z0-9+&@#\/%?=~_|!:,.;]*[-A-Z0-9+&@#\/%=~_|])/ig, '<a target="_blank" href="$1">$1</a>');
  return text1.replace(/(^|[^\/])(www\.[\S]+(\b|$))/gim, '$1<a target="_blank" href="http://$2">$2</a>');
};

const zmAlert = function(message, title = "") {
  const visibleBlocks = document.querySelectorAll('[id^="modalInfoMessageBlock"]');
  const numberVisibleBlocks = (visibleBlocks) ? visibleBlocks.length : 0;
  if (numberVisibleBlocks >= 5) {
    console.warn("The number of visible information blocks has exceeded 5. New blocks are not displayed.");
    if (title !== '') console.log("TITLE: ", title);
    console.log("MESSAGE: ", message);
    return;
  }
  const rnd = (Math.floor((Math.random() * 999999) + 1)); // Required for displaying multiple blocks simultaneously.
  const idModalInfoMessageBlock = 'modalInfoMessageBlock'; // This is stated in ajax/modals/infoMessageBlock.php
  const currentIdModalInfoMessageBlock = idModalInfoMessageBlock + '_' + rnd.toString();

  $j.getJSON(thisUrl, {
    request: "modal",
    modal: "infoMessageBlock",
    title: title,
    message: message,
  })
      .done(function(data) {
        if (data.result == "Error") {
          console.warn("Error: ", data.message);
          return;
        }
        insertModalHtml(idModalInfoMessageBlock, data.html);
        const modalInfoMessageBlock = document.getElementById(idModalInfoMessageBlock);
        if (!modalInfoMessageBlock) {
          console.warn("Modal information block not found.", data);
          return;
        }
        modalInfoMessageBlock.id = currentIdModalInfoMessageBlock;
        modalInfoMessageBlock.style.top = 20*numberVisibleBlocks + 'px';
        modalInfoMessageBlock.style.left = 20*numberVisibleBlocks + 'px';
        modalInfoMessageBlock.setAttribute("data-date-time-show", Date.now());
        $j(modalInfoMessageBlock).one('shown.bs.modal', modalInfoMessageBlock, function() {
          // Actions after the modal window becomes visible
          const observer = new MutationObserver(function(_mutations, obs) {
            // We don't care what happened; we'll just remove the block from the DOM.
            _mutations[0].target.remove();
            obs.disconnect();
          });
          observer.observe(modalInfoMessageBlock, {
            childList: true,
            subtree: false,
            attributes: true,
            attributeFilter: ['style', 'class']
          });
        });

        $j(modalInfoMessageBlock).on('hidden.bs.modal', function() {
          // We don't need to leave the modal window in the DOM after we've informed the user.
          // Removing Bootstrap settings
          $j(this).removeData('bs.modal');

          // Now we remove the element from the DOM
          $j(this).remove();
        });

        $j(modalInfoMessageBlock).on('hidePrevented.bs.modal', function() {
          // Called when the modal window is hidden by clicking on the page background.
        });

        $j(modalInfoMessageBlock).modal('show');
      })
      .fail(function(data) {
        logAjaxFail(data);
      });
  return currentIdModalInfoMessageBlock;
};

const closeZmAlert = async function(id) {
  // We should wait for the modal window to appear before closing it to avoid problems when we call the modal window and try to close it immediately.
  const promiseModalInfoMessageBlock = await waitUntil(() => (document.querySelector('#'+id+'.show')), 2000);
  const modalInfoMessageBlock = document.getElementById(id);
  if (!promiseModalInfoMessageBlock && !modalInfoMessageBlock) {
    console.log(`modalInfoMessageBlock with ID=${id} not present.`);
    return false;
  }
  // Minimum modal window display time = 2 sec.
  await waitUntil(() => (Date.now() - modalInfoMessageBlock.dataset.dateTimeShow > 2000), 2000);
  $j(modalInfoMessageBlock).modal('hide');
  return true;
};

const stringToLocaleString = function(str) {
  let result = str;
  if (str) {
    const matches = str.match(/([\D]+)+|(\d+)/g);
    if (matches) {
      result = '';
      matches.forEach((match, index) => {
        const num = Number(match);
        // Number(' ') is 0, so whitespace between two numbers must stay as is
        result += (match.trim() !== '' && !isNaN(num)) ? num.toLocaleString() : match;
      });
    }
  }
  return result;
};

// Based on the original implementation: https://stackoverflow.com/a/69273090
// Modified to prevent duplicate event listener registration while remaining
// fully compatible with the original API and method calls.
//
// New feature: use the `replaceId` option to automatically replace
// an existing event listener instead of registering a duplicate:
//
// let id;
// id = addEventListener(element, type, listener, {
//   replaceId: id
// });
class ManageEventListener {
  #listeners = {}; // # in a JS class signifies private
  #idx = 1;

  // add event listener, returns integer ID of new listener
  addEventListener(element, type, listener, options = {}) {
    const id = this.#idx++;
    this.#privateAddEventListener(element, id, type, listener, options);
    return id;
  }

  // add event listener with custom ID
  addEventListenerById(element, id, type, listener, options = {}) {
    this.#privateAddEventListener(element, id, type, listener, options);
    return id;
  }

  #privateAddEventListener(element, id, type, listener, options) {
    let eventOptions = options;

    // Automatically remove previously registered listener
    // before adding the new one.
    if (options && typeof options === 'object' && options.replaceId != null) {
      if (this.#listeners[options.replaceId]) {
        console.warn(
            'Replacing existing event listener:',
            {
              id: options.replaceId,
              type,
              element,
              previous: this.#listeners[options.replaceId]
            }
        );
      }

      this.removeEventListener(options.replaceId);

      // Don't pass our internal option to addEventListener()
      eventOptions = {...options};
      delete eventOptions.replaceId;

      if (!Object.keys(eventOptions).length) {
        eventOptions = undefined;
      }
    }

    if (this.#listeners[id]) {
      throw new Error(`A listener with id ${id} already exists`);
    }

    element.addEventListener(type, listener, eventOptions);

    this.#listeners[id] = {
      element,
      type,
      listener,
      options: eventOptions
    };
  }

  // remove event listener with given ID,
  // returns ID of removed listener or null
  removeEventListener(id) {
    const listen = this.#listeners[id];

    if (listen) {
      listen.element.removeEventListener(
          listen.type,
          listen.listener,
          listen.options
      );
      delete this.#listeners[id];
    }

    return listen ? id : null;
  }

  // returns number of event listeners
  length() {
    return Object.keys(this.#listeners).length;
  }
}
const manageEventListener = new ManageEventListener();
window.manageEventListener = manageEventListener;

/**
 * Generate an RFC4122 version 4 UUID.
 * Uses crypto.randomUUID() when available, which it is not on a page served
 * over plain http, then crypto.getRandomValues(). Either can throw when the
 * browser cannot produce random numbers, so Math.random() is the last resort.
 * Do not use the result as a secret: it only tells one playback from another.
*/
function generateUUID() {
  const bytes = new Uint8Array(16);
  try {
    if (window.crypto?.randomUUID) {
      return window.crypto.randomUUID();
    }
    window.crypto.getRandomValues(bytes);
  } catch (e) {
    console.warn('Web Crypto is not usable, generating a UUID without it:', e);
    for (let i = 0; i < bytes.length; i++) bytes[i] = Math.floor(Math.random() * 256);
  }

  // RFC4122 version 4
  bytes[6] = (bytes[6] & 0x0f) | 0x40;
  bytes[8] = (bytes[8] & 0x3f) | 0x80;

  const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, '0'));

  return (
    hex.slice(0, 4).join('') + '-' +
    hex.slice(4, 6).join('') + '-' +
    hex.slice(6, 8).join('') + '-' +
    hex.slice(8, 10).join('') + '-' +
    hex.slice(10, 16).join('')
  );
}

function isCurrentPlaybackSession(videoFeedStream, playbackSessionId) {
  return playbackSessionId === videoFeedStream.playbackSessionId;
}

function streamSessionActive(stream, playbackSessionId) {
  return (isCurrentPlaybackSession(stream, playbackSessionId) && (("sessionActive" in stream) ? stream.isActive : true));
};

$j( window ).on("load", initPageGeneral);
