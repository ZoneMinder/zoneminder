"use strict";
const table = $j('#consoleTable');
// Upper bound for the Columns dropdown height, matching bootstrap-table's own
// stylesheet. There is deliberately no lower bound: the menu scrolls, so a short
// one is still usable, whereas forcing a minimum taller than the room available
// makes Popper shove the menu back up over the clipped area.
const MAX_COLUMNS_MENU_HEIGHT = 300;
const COLUMNS_MENU_GAP = 10;
var ajax = null;
var monitors = {}; // Store monitors by ID for function modal
var lastFooter = null; // Cached footer payload for re-applying after column toggles

// Update footer with dynamic totals
function updateFooter(footer) {
  lastFooter = footer;
  // Target the footer within the bootstrap-table wrapper
  // Bootstrap-table may transform td to th and wrap content in divs
  var footerRow = $j('#consoleTable').closest('.bootstrap-table').find('tfoot tr');
  if (!footerRow.length) {
    footerRow = $j('#consoleTable tfoot tr');
  }

  // Helper function to update cell content (only updates th-inner div)
  function updateCell(selector, content) {
    var cell = footerRow.find(selector);
    if (cell.length) {
      // Only update the th-inner div if it exists
      var innerDiv = cell.find('.th-inner');
      if (innerDiv.length) {
        innerDiv.html(content);
      } else {
        cell.html(content);
      }
    }
  }

  // Update monitor count (in Id column if shown)
  updateCell('td.colId, th.colId', 'Total: ' + footer.monitor_count);

  // Update bandwidth/FPS (in Function column)
  updateCell('td.colFunction, th.colFunction', footer.bandwidth_fps);

  // Update event totals. Target each period by its unique col<Period>Events
  // class rather than by positional index: bootstrap-table drops hidden columns
  // from the tfoot DOM entirely, so an index-based lookup would shift every
  // period after the hidden one into the wrong cell.
  var eventPeriods = ['Total', 'Hour', 'Day', 'Week', 'Month', 'Archived'];
  eventPeriods.forEach(function(period) {
    var sel = 'td.col' + period + 'Events, th.col' + period + 'Events';
    var cell = footerRow.find(sel);
    if (!cell.length) return;

    var innerDiv = cell.find('.th-inner');
    var target = innerDiv.length ? innerDiv : cell;

    var contentHtml = footer[period + 'Events'] + '<br/><div class="small text-nowrap text-muted">' +
                      footer[period + 'EventDiskSpace'] + '</div>';

    if (canView.Events && footer[period + 'FilterQuery']) {
      var link = target.find('a');
      if (link.length) {
        link.attr('href', '?view=' + ZM_WEB_EVENTS_VIEW + footer[period + 'FilterQuery']);
        link.html(contentHtml);
      } else {
        target.html('<a href="?view=' + ZM_WEB_EVENTS_VIEW + footer[period + 'FilterQuery'] + '">' +
                    contentHtml + '</a>');
      }
    } else {
      target.html(contentHtml);
    }
  });

  // Update zone count with link (matching header)
  if (canView.Monitors) {
    updateCell('td.colZones, th.colZones', '<a href="?view=zones">' + footer.total_zones + '</a>');
  } else {
    updateCell('td.colZones, th.colZones', footer.total_zones);
  }
}

// The dot colour per status, as the monitor rows use them: capturing, a daemon
// without frames, no daemon. Deleted (only with that filter) and unknown are grey.
const statusDotClass = {
  Connected: 'infoText',
  Running: 'warnText',
  NotRunning: 'errorText',
};

// Fill the status breakdown in the button row: a dot and a count per status over
// the monitors the filters select, with the label and share in its title.
// Redrawn only when it changes.
function updateStatusBreakdown(statusCounts) {
  const line = $j('.statusBreakdown');
  if (!line.length || !Array.isArray(statusCounts)) return;
  const total = statusCounts.reduce(function(sum, s) {
    return sum + s.count;
  }, 0);
  const entries = statusCounts.map(function(s) {
    const pct = total ? Math.round(1000 * s.count / total) / 10 : 0;
    const tip = s.label + ': ' + s.count + ' (' + pct + '%)';
    return $j('<span class="status"></span>').attr({'data-status': s.status, 'title': tip}).append(
        $j('<i class="material-icons" aria-hidden="true">lens</i>').addClass(statusDotClass[s.status] || 'text-muted'),
        $j('<span class="sr-only"></span>').text(s.label + ' '),
        $j('<span class="count"></span>').text(s.count));
  });
  const html = $j('<div></div>').append(entries).html();
  if (line.html() != html) line.html(html);
}

// Called by bootstrap-table to retrieve monitor data
function ajaxRequest(params) {
  if (deferTableRequestWhileHidden(table)) return;
  if (ajax) ajax.abort();

  // Get filter selections from the form and add to params.data
  var form = document.forms['monitorFiltersForm'];
  if (form) {
    // Ensure params.data is initialized
    if (!params.data) {
      params.data = {};
    }

    // Iterate over form elements instead of using serialize
    for (let i = 0; i < form.elements.length; i++) {
      var element = form.elements[i];
      var name = element.name;

      // Skip elements without names or disabled elements
      if (!name || element.disabled) {
        continue;
      }

      // Get the value(s) for this element
      var value = null;

      if (element.type === 'select-multiple' || (element.multiple && element.tagName === 'SELECT')) {
        // Handle multi-select dropdowns
        var selectedOptions = [];
        for (let j = 0; j < element.options.length; j++) {
          if (element.options[j].selected) {
            selectedOptions.push(element.options[j].value);
          }
        }
        if (selectedOptions.length > 0) {
          value = selectedOptions;
        }
      } else if (element.type === 'checkbox' || element.type === 'radio') {
        // Only include checked checkboxes/radios
        if (element.checked) {
          value = element.value;
        }
      } else {
        // Text inputs, single selects, etc.
        value = element.value;
      }

      // Only add to params.data if value is not empty
      if (value !== null && value !== '' && !(Array.isArray(value) && value.length === 0)) {
        if (params.data[name]) {
          // If field already exists, convert to array or append
          if (!Array.isArray(params.data[name])) {
            params.data[name] = [params.data[name]];
          }
          if (Array.isArray(value)) {
            params.data[name] = params.data[name].concat(value);
          } else {
            params.data[name].push(value);
          }
        } else {
          params.data[name] = value;
        }
      }
    }
  }

  ajax = $j.ajax({
    method: 'POST',
    url: thisUrl + '?view=request&request=console&task=query',
    data: params.data,
    timeout: 0,
    success: function(data) {
      if (data.result == 'Error') {
        // Settle the loading overlay before bailing, otherwise it stays up.
        table.bootstrapTable('hideLoading');
        alert(data.message);
        return;
      }
      var rows = processRows(data.rows);
      // Store monitors for function modal using original ID
      rows.forEach(function(row) {
        monitors[row._id] = row;
      });

      // rearrange the result into what bootstrap-table expects
      params.success({total: data.total, totalNotFiltered: data.totalNotFiltered, rows: rows});

      // Always clear the loading overlay. params.success only hides it for
      // non-silent requests, but a silent request (background refresh /
      // silentSort) can supersede and abort the non-silent request that
      // painted the overlay. Without this the rows load but stay masked
      // behind a stuck spinner, so the table appears not to populate.
      table.bootstrapTable('hideLoading');

      // Update footer with totals from response after table is rendered
      if (data.footer) {
        updateFooter(data.footer);
      }
      updateStatusBreakdown(data.statusCounts);
    },
    error: function(jqXHR) {
      // An aborted request is superseded by a newer one; that newer request
      // owns the loading overlay, so leave it alone here.
      if (jqXHR.statusText == 'abort') return;
      // A dead session returns 401 here; go to login rather than silently
      // leaving stale thumbnails that keep 403ing against zms.
      if (typeof authFailureAction === 'function' && authFailureAction(jqXHR.status) == 'login') {
        goToLogin();
        return;
      }
      // Clear the overlay so a failed load doesn't leave the table masked.
      table.bootstrapTable('hideLoading');
      console.log("error", jqXHR);
    }
  });
}

function processRows(rows) {
  $j.each(rows, function(ndx, row) {
    var mid = row.Id;

    // Store original ID for later use
    row._id = mid;

    // A deleted monitor has no capture daemon, so any fps left on its stale
    // status row does not mean there is a stream to link to.
    var stream_available = !row.Deleted && canView.Stream &&
      (row.Type == 'WebSite' || (row.CaptureFPS && row.Capturing != 'None'));

    // Determine status classes
    var source_class = 'infoText';
    var source_class_reason = '';
    // FPS report interval: 60 seconds base + 30 seconds buffer for FPSReportInterval
    var fps_report_seconds = 90;

    if (row.Deleted) {
      // Only reachable via the Deleted entry in the Status filter. Nothing is
      // running for it, so the fps checks below say nothing useful.
      source_class = 'errorText';
      source_class_reason = 'Deleted';
    } else if ((!row.Status || row.Status == 'NotRunning') && row.Type != 'WebSite') {
      source_class = 'errorText';
      source_class_reason = 'Not Running';
    } else if (row.Capturing != 'Ondemand') {
      // An on-demand monitor only captures while someone is watching, so no fps is normal
      if (row.CaptureFPS == '0.00') {
        source_class = 'errorText';
        source_class_reason = 'No capture FPS';
      } else if (!(parseFloat(row.AnalysisFPS) > 0) && row.Analysing != 'None') {
        source_class = 'warnText';
        source_class_reason = 'No analysis FPS';
      }
    }

    var dot_class = source_class;
    var dot_class_reason = source_class_reason;

    // Format Id column
    if (stream_available) {
      row.Id = '<a href="?view=watch&amp;mid=' + mid + '">' + mid + '</a>';
    } else {
      row.Id = mid;
    }

    // Thumbnail goes in its own column if enabled
    // (row.Thumbnail is already set from AJAX response)

    // Format Name column with status indicator, link, and groups (no thumbnail)
    var nameHtml = '<i class="material-icons ' + dot_class + '" title="' + dot_class_reason + '">lens</i> ';
    if (stream_available) {
      nameHtml += '<a href="?view=watch&amp;mid=' + mid + '">' + row.Name + '</a>';
    } else {
      nameHtml += row.Name;
    }

    if (row.Deleted) {
      nameHtml += ' <span class="errorText">(deleted)</span>';
    }

    // Add groups
    if (row.Groups) {
      nameHtml += '<br/><div class="small text-nowrap text-muted">' + row.Groups + '</div>';
    }

    row.Name = nameHtml;

    // Format Function column with status and FPS info
    var functionHtml = '';
    var date = new Date();
    var now = Math.floor(date.getTime() / 1000);
    var tz_difference = (-1 * date.getTimezoneOffset() * 60) - server_utc_offset;
    now -= tz_difference;

    if (!row.UpdatedOn || (new Date(String(row.UpdatedOn).replace(' ', 'T')).getTime() / 1000 < now - fps_report_seconds)) {
      var last_seen = '';
      if (row.UpdatedOn) {
        var updated = new Date(String(row.UpdatedOn).replace(' ', 'T'));
        var updated_seconds = updated.getTime() / 1000;
        if (!isNaN(updated_seconds)) {
          var age_seconds = now - Math.floor(updated_seconds);
          var age_text;
          if (age_seconds < 3600) {
            age_text = Math.max(1, Math.floor(age_seconds / 60)) + ' min ago';
          } else if (age_seconds < 86400) {
            age_text = Math.floor(age_seconds / 3600) + ' h ago';
          } else {
            age_text = Math.floor(age_seconds / 86400) + ' d ago';
          }
          // Build the age with DOM text/attr so any value is escaped for us.
          last_seen = '<br/>' + $j('<span>')
              .addClass('small text-nowrap text-muted')
              .attr('title', updated.toLocaleString())
              .text(age_text)
              .prop('outerHTML');
        }
      }
      functionHtml = 'Offline' + last_seen + '<br/>';
    } else {
      functionHtml = '';
      if (row.Analysing && row.Analysing != 'None') {
        functionHtml += 'Analysing: ' + row.Analysing + '<br/>';
      }
      if (row.ONVIF_Event_Listener) {
        functionHtml += ' Use ONVIF \'' + row.ONVIF_Event_Listener + '\'<br/>';
      }
      if (row.Recording && row.Recording != 'None') {
        functionHtml += 'Recording: ' + row.Recording + '<br/>';
      }
      functionHtml += '<br/><div class="small text-nowrap text-muted">';

      var fps_string = '';
      if (row.CaptureFPS) {
        fps_string = row.CaptureFPS;
      }
      if (row.AnalysisFPS && row.Analysing != 'None') {
        fps_string += '/' + row.AnalysisFPS;
      }
      if (fps_string) fps_string += ' fps';
      if (row.CaptureBandwidth) {
        fps_string += ' ' + row.CaptureBandwidth;
      }
      functionHtml += fps_string + '</div>';
    }
    row.Function = functionHtml;

    // Format Source column with link and dimensions
    // Apply status class to the cell itself so it doesn't leak into CSV export
    row._Source_class = source_class;
    var sourceHtml = '';
    if (canEdit.Monitors) {
      sourceHtml = '<a href="?view=monitor&amp;mid=' + mid + '">' + row.Source + '</a>';
    } else {
      sourceHtml = row.Source;
    }
    if (row.Width > 0) sourceHtml += '<br/>' + row.Width + 'x' + row.Height;
    row.Source = sourceHtml;

    // Format event count columns
    var eventPeriods = ['Total', 'Hour', 'Day', 'Week', 'Month', 'Archived'];
    eventPeriods.forEach(function(period) {
      if (canView.Events) {
        // Use filter querystring if available, otherwise fall back to MonitorId filter
        var filterQuery = row[period + 'FilterQuery'] ? row[period + 'FilterQuery'] : '&amp;MonitorId=' + mid;
        row[period + 'Events'] = '<a href="?view=' + ZM_WEB_EVENTS_VIEW + filterQuery + '">' +
          row[period + 'Events'] + '</a><br/><div class="small text-nowrap text-muted">' +
          row[period + 'EventDiskSpace'] + '</div>';
      } else {
        row[period + 'Events'] = row[period + 'Events'] + '<br/><div class="small text-nowrap text-muted">' +
          row[period + 'EventDiskSpace'] + '</div>';
      }
    });

    // Format Zones column
    if (canView.Monitors) {
      row.ZoneCount = '<a href="?view=zones&amp;mid=' + mid + '">' + row.ZoneCount + '</a>';
    }
  });

  return rows;
}

function setButtonStates() {
  const selections = table.bootstrapTable('getSelections');
  const form = document.forms['monitorForm'];
  if (!form) return;
  const any = selections && selections.length > 0;
  form.editBtn.disabled = !any;
  form.deleteBtn.disabled = !any;
  form.selectBtn.disabled = !any;
  form.restartBtn.disabled = !any;
  // Clone copies a single monitor, so it needs exactly one selected row.
  form.cloneBtn.disabled = !(selections && selections.length == 1);
}

function scanNetwork(element) {
  window.location.assign('?view=add_monitors');
}
function addMonitor(element) {
  if (user.Monitors == 'Create') {
    window.location.assign('?view=monitor');
  } else {
    alert('Need create monitors privilege');
  }
}

function cloneMonitor(element) {
  if (user.Monitors != 'Create') {
    alert('Need create monitors privilege');
    return;
  }
  const selections = table.bootstrapTable('getSelections');
  if (selections.length > 0) {
    var monitorId = selections[0]._id;
    window.location.assign('?view=monitor&dupId=' + monitorId);
  } else {
    alert('Please select a monitor to clone');
  }
}

function editMonitor(element) {
  const selections = table.bootstrapTable('getSelections');
  if (selections.length == 0) return;

  var monitorIds = selections.map(function(sel) {
    return sel._id;
  });

  if (monitorIds.length == 1) {
    window.location.assign('?view=monitor&mid=' + monitorIds[0]);
  } else if (monitorIds.length > 1) {
    window.location.assign('?view=monitors&' + (monitorIds.map(function(mid) {
      return 'mids[]=' + mid;
    }).join('&')));
  }
}

function deleteMonitor(element) {
  if (confirm('Deleting a monitor only marks it as deleted.  Events will age out. If you want them to be immediately removed, please delete them first.\nAre you sure you wish to delete?')) {
    const form = element.form;
    form.elements['action'].value = 'delete';

    // Get selected monitor IDs and add them to the form
    const selections = table.bootstrapTable('getSelections');
    selections.forEach(function(sel) {
      var input = document.createElement('input');
      input.type = 'hidden';
      input.name = 'markMids[]';
      input.value = sel._id;
      form.appendChild(input);
    });

    form.submit();
  }
}

function restartMonitor(element) {
  const selections = table.bootstrapTable('getSelections');
  if (!selections || selections.length == 0) return;

  const form = element.form;
  form.elements['action'].value = 'restart';
  selections.forEach(function(sel) {
    var input = document.createElement('input');
    input.type = 'hidden';
    input.name = 'markMids[]';
    input.value = sel._id;
    form.appendChild(input);
  });

  form.submit();
}

function selectMonitor(element) {
  const selections = table.bootstrapTable('getSelections');
  var url = thisUrl + '?view=console';

  selections.forEach(function(sel) {
    url += '&MonitorId[]=' + sel._id;
  });

  window.location.replace(url);
}

function reloadWindow() {
  // Use table refresh instead of full page reload
  if (table && table.length) {
    table.bootstrapTable('refresh', {silent: true, reinit: false});
  } else {
    window.location.replace(thisUrl);
  }
}

function exportMonitors() {
  var link = document.createElement('a');
  link.href = thisUrl + '?request=console&task=export';
  link.download = 'zm_monitors_export.json';
  document.body.appendChild(link);
  link.click();
  document.body.removeChild(link);
}

function resetSort() {
  table.bootstrapTable('deleteCookie', 'sortName');
  table.bootstrapTable('deleteCookie', 'sortOrder');
  table.bootstrapTable('deleteCookie', 'sortPriority');
  var options = table.bootstrapTable('getOptions');
  options.sortName = 'Sequence';
  options.sortOrder = 'asc';
  table.bootstrapTable('refresh');
}

function initPage() {
  // Init the bootstrap-table
  table.bootstrapTable({
    icons: icons,
    buttons: function() {
      return {
        exportMonitors: {
          text: 'Export',
          icon: 'fa-download',
          event: exportMonitors,
          attributes: {
            'aria-label': 'Export monitors as JSON',
            'title': 'Export monitors as JSON'
          }
        },
        resetSort: {
          text: 'Default Sort',
          icon: 'fa-sort',
          event: resetSort,
          attributes: {
            'aria-label': 'Reset to default sort order',
            'title': 'Reset to default sort order (Sequence)'
          }
        }
      };
    }
  });
  // Hide these columns on first run when no cookie is saved
  if (!getCookie('zmConsoleTable.bs.table.hiddenColumns')) {
    // table.bootstrapTable('hideColumn', 'Archived');
    table.bootstrapTable('hideColumn', 'Sequence');
    table.bootstrapTable('hideColumn', 'Manufacturer');
    table.bootstrapTable('hideColumn', 'Model');
  }

  // Enable or disable buttons based on current selection and user rights
  table.on('check.bs.table uncheck.bs.table check-all.bs.table uncheck-all.bs.table check-some.bs.table uncheck-some.bs.table load-success.bs.table', setButtonStates);

  // Setup automatic refresh with table refresh instead of page reload
  if (consoleRefreshTimeout > 0) {
    setInterval(reloadWindow, consoleRefreshTimeout);
  }

  if ( showDonatePopup ) {
    $j.getJSON(thisUrl + '?request=modal&modal=donate')
        .done(function(data) {
          insertModalHtml('donate', data.html);
          $j('#donate').modal('show');
          // Manage the Apply button
          $j('#donateApplyBtn').click(function(evt) {
            evt.preventDefault();
            $j('#donateForm').submit();
          });
        })
        .fail(logAjaxFail);
  }

  // Setup the thumbnail video animation after table loads
  table.on('post-body.bs.table', function() {
    if (!isMobile()) initThumbAnimation();
  });

  // Re-apply cached footer totals when columns are toggled, because
  // bootstrap-table rebuilds tfoot on column-switch and clears our content.
  table.on('column-switch.bs.table column-switch-all.bs.table', function() {
    if (lastFooter) updateFooter(lastFooter);
  });

  // Makes table sortable - disabled by default, enabled by Sort button
  // Note: This may need adjustment for bootstrap-table compatibility
  $j('#consoleTableBody').sortable({
    disabled: true,
    update: applySort,
    axis: 'Y'} );

  // Make the table visible after initialization
  table.show();

  // Add icons to column headers after bootstrap-table init so they don't
  // leak into the Columns dropdown (which uses the plain text title).
  var headerIcons = {Name: 'videocam', Source: 'settings'};
  table.find('thead th').each(function() {
    var field = $j(this).data('field');
    var inner = $j(this).find('.th-inner');
    if (!inner.length) return;
    if (headerIcons[field]) {
      inner.prepend('<i class="material-icons">' + headerIcons[field] + '</i>&nbsp;');
    }
    if (field === 'ZoneCount') {
      var text = inner.text();
      inner.html('<a href="?view=zones">' + text + '</a>');
    }
  });

  constrainColumnsDropdown();
} // end function initPage

// #monitorList and its .bootstrap-table are overflow:hidden so the table body
// scrolls on its own, which means anything Popper moves above the toolbar gets
// clipped. In a short window Popper would flip the Columns menu up, or shift it
// up to keep its full 300px inside the viewport, hiding the first entries. Keep
// it anchored below the button and only ever as tall as the room beneath it.
function constrainColumnsDropdown() {
  var toggle = $j('#monitorList .fixed-table-toolbar .columns button.dropdown-toggle');
  if (!toggle.length) return;

  toggle.attr('data-flip', 'false');

  // The show class lands on .keep-open, the toggle's parent, not on .columns.
  toggle.parent().on('show.bs.dropdown', function() {
    sizeColumnsMenu(toggle);
  });

  // Popper repositions an open menu on resize but keeps the max-height it was
  // given when it opened, so a window dragged shorter pulls the menu back over
  // the clipped area. Re-measure whenever the menu is open as the window changes.
  $j(window).on('resize', function() {
    if (!toggle.parent().hasClass('show')) return;
    sizeColumnsMenu(toggle);
  });
}

function sizeColumnsMenu(toggle) {
  var menu = toggle.parent().find('.dropdown-menu');
  if (!menu.length) return;
  // Leave a small gap so the menu never sits flush against the window edge.
  var available = window.innerHeight - toggle[0].getBoundingClientRect().bottom - COLUMNS_MENU_GAP;
  menu.css('max-height', Math.max(0, Math.min(MAX_COLUMNS_MENU_HEIGHT, available)) + 'px');
  // Let Popper re-place the menu against the height we just set. On first open
  // Popper does not exist yet, and positions itself correctly straight after.
  var dropdown = toggle.data('bs.dropdown');
  if (dropdown && dropdown._popper) dropdown._popper.scheduleUpdate();
}

function sortMonitors(button) {
  if (button.classList.contains('btn-success')) {
    $j( "#consoleTableBody" ).sortable('disable');
  } else {
    $j( "#consoleTableBody" ).sortable('enable');
  }
  button.classList.toggle('btn-success');
}

function applySort(event, ui) {
  var monitor_ids = $j(this).sortable('toArray');
  // The server assigns ascending Sequence in posted order, so reverse when sorted desc.
  var options = table.bootstrapTable('getOptions');
  if (options.sortName == 'Sequence' && options.sortOrder == 'desc') monitor_ids.reverse();
  var data = {monitor_ids: monitor_ids, action: 'sort'};

  // The server saves nothing and answers 200 with result=Error when it cannot
  // store the order; a saved order answers with an empty body.
  $j.post(thisUrl + '?request=console', data, function(response) {
    if (response && response.result == 'Error') {
      alert(response.message);
      table.bootstrapTable('refresh');
    }
  }).fail(logAjaxFail);
} // end function applySort(event,ui)

$j(document).ready(initPage);
