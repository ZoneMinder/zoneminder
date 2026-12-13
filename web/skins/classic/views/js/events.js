"use strict";
const backButton = $j('#backBtn');
const viewButton = $j('#viewBtn');
const archiveButton = $j('#archiveBtn');
const unarchiveButton = $j('#unarchiveBtn');
const editButton = $j('#editBtn');
const exportButton = $j('#exportBtn');
const downloadButton = $j('#downloadBtn');
const deleteButton = $j('#deleteBtn');
const table = $j('#eventTable');
var ajax = null;
var footerData = {DiskSpace: '', Length: 0};

/*
This is the format of the json object sent by bootstrap-table

var params =
{
"type":"get",
"data":
  {
  "search":"some search text",
  "sort":"StartDateTime",
  "order":"asc",
  "offset":0,
  "limit":25
  "filter":
    {
    "Name":"some advanced search text"
    "StartDateTime":"some more advanced search text"
    }
  },
"cache":true,
"contentType":"application/json",
"dataType":"json"
};
*/

// Called by bootstrap-table to retrieve zm event data
function ajaxRequest(params) {
  if (deferTableRequestWhileHidden(table)) return;
  if (params.data && params.data.filter) {
    params.data.advsearch = params.data.filter;
    delete params.data.filter;
  }
  $j('#fieldsTable input, #fieldsTable select').each(function(index) {
    const el = $j(this);
    params.data[el.attr('name')] = el.val();
  });
  if (ajax) ajax.abort();
  ajax = $j.ajax({
    method: 'POST',
    url: thisUrl + '?view=request&request=events&task=query'+filterQuery,
    data: params.data,
    timeout: 0,
    success: function(data) {
      if (data.result == 'Error') {
        // ajaxError() answers 200 with result=Error for things like a
        // permission failure, so this returns without params.success() and
        // would leave the table loading for ever, same as the error path below.
        table.bootstrapTable('hideLoading');
        alert(data.message);
        return;
      }
      var rows = processRows(data.rows);
      // Store footer totals data
      footerData = data.footerData || {DiskSpace: '', Length: 0};
      // rearrange the result into what bootstrap-table expects
      params.success({total: data.total, totalNotFiltered: data.totalNotFiltered, rows: rows});
    },
    error: function(jqXHR, textStatus, errorThrown) {
      // Every reload aborts the request in flight, so those are not failures.
      if (jqXHR.statusText == 'abort') return;
      // A dead session returns 401 here; go to login rather than leave a dead table.
      if (typeof authFailureAction === 'function' && authFailureAction(jqXHR.status) == 'login') {
        goToLogin();
        return;
      }
      // Without this the table sits on "Loading, please wait" for good, which
      // is what a large result set exhausting the PHP memory limit looks like
      // from here: the request 500s and nothing ever says so. logAjaxFail only
      // writes to the console, and events.php suppresses display_errors, so a
      // memory fatal arrives with an empty body and not even that says
      // anything useful. Hence the alert as well. See #3301.
      table.bootstrapTable('hideLoading');
      zmAlert(translate['Reason'] + ': ' + jqXHR.statusText + '~~' +
        translate['ErrorUpdatingEventTable'], translate['AJAXRequestError']);
      logAjaxFail(jqXHR, textStatus, errorThrown);
    }
  });
}

function processRows(rows) {
  if (!rows) return [];
  $j.each(rows, function(ndx, row) {
    var eid = row.Id;
    var archived = row.Archived == yesString ? archivedString : '';
    var emailed = row.Emailed == yesString ? emailedString : '';

    row.Id = '<a href="?view=event&amp;eid=' + eid + filterQuery + sortQuery + '&amp;page=1">' + eid + '</a>';
    row.Name = '<a href="?view=event&amp;eid=' + eid + filterQuery + sortQuery + '&amp;page=1">' + row.Name + '</a>' +
        '<br/><div class="small text-muted">' + archived + emailed + '</div>';
    if ( typeof canView !== 'undefined' && canView.Events ) row.Monitor = '<a href="?view=event&amp;eid=' + eid + '">' + row.Monitor + '</a>';
    const notes = row.Notes || '';
    const notesTitle = notes.replace(/<br\s*\/?>/gi, '\n');
    if ( canEdit.Events ) row.Cause = '<a href="#" title="' + notesTitle + '" class="eDetailLink" data-eid="' + eid + '">' + row.Cause + '</a>';
    if ( notes.indexOf('detected:') >= 0 ) {
      row.Cause = row.Cause + '<a href="#" class="objDetectLink" data-eid=' +eid+ '><div class="small text-muted"><u>' + notes + '</u></div></div></a>';
    } else if ( notes && notes != 'Forced Web: ' ) {
      row.Cause = row.Cause + '<br/><div class="small text-muted">' + notes + '</div>';
    }
    // Frames, AlarmFrames and MaxScore are null until zmc first updates a new event
    row.Frames = '<a href="?view=frames&amp;eid=' + eid + '">' + (row.Frames ?? 0) + '</a>';
    row.AlarmFrames = '<a href="?view=frames&amp;eid=' + eid + '">' + (row.AlarmFrames ?? 0) + '</a>';
    row.MaxScore = '<a href="?view=frame&amp;eid=' + eid + '&amp;fid=0">' + (row.MaxScore ?? 0) + '</a>';
    row.Location = (parseFloat(row.Latitude) || parseFloat(row.Longitude)) ? row.Latitude+', '+row.Longitude : '';
    row.DiskSpace = '<a href="?view=event&amp;eid=' + eid + filterQuery + sortQuery + '&amp;page=1">' + row.DiskSpace + '</a>';
    row.Storage = '<a href="?view=event&amp;eid=' + eid + filterQuery + sortQuery + '&amp;page=1">' + row.Storage + '</a>';

    // Not a Date: its time of day wraps at 24 hours, and events can run longer.
    const totalSecs = Math.floor(row.Length) || 0;
    row.Length = String(Math.floor(totalSecs / 3600)).padStart(2, '0') + ':' +
        String(Math.floor((totalSecs % 3600) / 60)).padStart(2, '0') + ':' +
        String(totalSecs % 60).padStart(2, '0');
    if (ZM_DATETIME_FORMAT_PATTERN) {
      if (window.DateTime) {
        row.StartDateTime = DateTime.fromSQL(row.StartDateTime)
        //.setZone(ZM_TIMEZONE)
            .toFormat(ZM_DATETIME_FORMAT_PATTERN);
        if (row.EndDateTime) {
          row.EndDateTime = DateTime.fromSQL(row.EndDateTime)
          //.setZone(ZM_TIMEZONE)
              .toFormat(ZM_DATETIME_FORMAT_PATTERN);
        }
      } else {
        console.log("DateTime is not defined");
      }
    } else {
      console.log("No ZM_DATETIME_FORMAT_PATTERN");
    }

    if ( WEB_LIST_THUMBS ) row.Thumbnail = '<div class="thumbnail" style="height: '+row.imgHeight+'px;"><a href="?view=event&amp;eid=' + eid + filterQuery + sortQuery + '&amp;page=1">' + row.imgHtml + '</a></div>';
  });

  return rows;
}

// Returns the event id's of the selected rows
function getIdSelections() {
  const table = $j('#eventTable');

  return $j.map(table.bootstrapTable('getSelections'), function(row) {
    return strip_html(row.Id); // strip the html from the element before sending
  });
}

// Returns a boolen to indicate at least one selected row is archived
function getArchivedSelections() {
  const table = $j('#eventTable');
  const selection = $j.map(table.bootstrapTable('getSelections'), function(row) {
    return row.Archived;
  });
  return selection.includes(yesString);
}

function onDeleteClick(evt) {
  if (!canEdit.Events) {
    enoperm();
    return;
  }
  evt.preventDefault();
  if (evt.shiftKey) {
    const selections = getIdSelections();
    deleteEvents(selections);
  } else {
    if (!document.getElementById('deleteConfirm')) {
      // Load the delete confirmation modal into the DOM
      $j.getJSON(thisUrl + '?request=modal&modal=delconfirm')
          .done(function(data) {
            insertModalHtml('deleteConfirm', data.html);
            manageDelConfirmModalBtns();
            $j('#deleteConfirm').modal('show');
          })
          .fail(function(jqXHR) {
            console.log('error getting delconfirm', jqXHR);
            logAjaxFail(jqXHR);
          });
      return;
    } else {
      document.getElementById('delConfirmBtn').disabled = false; // re-enable the button
      $j('#deleteConfirm').modal('show');
    }
  } // Shift
}

// Manage the DELETE CONFIRMATION modal button
function manageDelConfirmModalBtns() {
  document.getElementById('delConfirmBtn').addEventListener('click', function onDelConfirmClick(evt) {
    if (!canEdit.Events) {
      enoperm();
      return;
    }
    document.getElementById('delConfirmBtn').disabled = true; // prevent double click
    evt.preventDefault();

    const selections = getIdSelections();
    if (!selections.length) {
      alert('Please select events to delete.');
    } else {
      deleteEvents(selections);
    }
  });

  // Manage the CANCEL modal button
  document.getElementById('delCancelBtn').addEventListener('click', function onDelCancelClick(evt) {
    $j('#deleteConfirm').modal('hide');
  });
}

function unarchiveEvents(event_ids) {
  const ticker = document.getElementById('unarchiveProgressTicker');
  const chunk = event_ids.splice(0, 10);
  console.log('unarchive ' + chunk.length + ' selections. ' + event_ids.length);

  $j.ajax({
    method: 'get',
    timeout: 0,
    url: thisUrl + '?request=events&task=unarchive',
    data: {'eids[]': chunk},
    success: function(data) {
      if (data.message) alert(Array.isArray(data.message) ? data.message.join("\n") : data.message);

      if (!event_ids.length) {
        $j('#eventTable').bootstrapTable('refresh');
        $j('#unarchiveConfirm').modal('hide');
      } else {
        // The modal holding the ticker is not loaded when shift-click skips it
        if (ticker) {
          if ( ticker.innerHTML.length < 1 || ticker.innerHTML.length > 10 ) {
            ticker.innerHTML = '.';
          } else {
            ticker.innerHTML = ticker.innerHTML + '.';
          }
        }
        unarchiveEvents(event_ids);
      }
    },
    error: function(jqxhr) {
      logAjaxFail(jqxhr);
      $j('#eventTable').bootstrapTable('refresh');
      $j('#unarchiveConfirm').modal('hide');
    }
  });
}

function deleteEvents(event_ids) {
  const ticker = document.getElementById('deleteProgressTicker');
  const chunk = event_ids.splice(0, 10);
  console.log('Deleting ' + chunk.length + ' selections. ' + event_ids.length);

  $j.ajax({
    method: 'get',
    timeout: 0,
    url: thisUrl + '?request=events&task=delete',
    data: {'eids[]': chunk},
    success: function(data) {
      if (data.message) alert(Array.isArray(data.message) ? data.message.join("\n") : data.message);

      if (!event_ids.length) {
        $j('#eventTable').bootstrapTable('refresh');
        $j('#deleteConfirm').modal('hide');
      } else {
        // The modal holding the ticker is not loaded when shift-click skips it
        if (ticker) {
          if ( ticker.innerHTML.length < 1 || ticker.innerHTML.length > 10 ) {
            ticker.innerHTML = '.';
          } else {
            ticker.innerHTML = ticker.innerHTML + '.';
          }
        }
        deleteEvents(event_ids);
      }
    },
    error: function(jqxhr) {
      logAjaxFail(jqxhr);
      $j('#eventTable').bootstrapTable('refresh');
      $j('#deleteConfirm').modal('hide');
    }
  });
}

function onDownloadClick(evt) {
  evt.preventDefault();
  $j.ajax({
    method: 'POST',
    timeout: 0,
    url: thisUrl + '?request=modal&modal=download',
    data: {'eids[]': getIdSelections()},
    success: function(data) {
      insertModalHtml('downloadModal', data.html);
      $j('#downloadModal').modal('show');
      // Manage the GENERATE DOWNLOAD button
      $j('#exportButton').click(exportEvent);
    },
    error: logAjaxFail,
  });
}

function getEventDetailModal(eid) {
  $j.getJSON(thisUrl + '?request=modal&modal=eventdetail&eids[]=' + eid)
      .done(function(data) {
        insertModalHtml('eventDetailModal', data.html);
        $j('#eventDetailModal').modal('show');
        // Manage the Save button
        $j('#eventDetailSaveBtn').click(function(evt) {
          evt.preventDefault();
          $j('#eventDetailForm').submit();
        });
      })
      .fail(function(jqxhr) {
        console.log("Fail get event details");
        logAjaxFail(jqxhr);
      });
}

function getObjdetectModal(eid) {
  $j.getJSON(thisUrl + '?request=modal&modal=objdetect&eid=' + eid)
      .done(function(data) {
        insertModalHtml('objdetectModal', data.html);
        $j('#objdetectModal').modal('show');
      })
      .fail(function(jqxhr) {
        console.log("Fail get objdetect details");
        logAjaxFail(jqxhr);
      });
}

// Enable or disable buttons based on current selection and user rights
function updateToolbarButtons() {
  const selections = table.bootstrapTable('getSelections');

  viewButton.prop('disabled', !(selections.length && canView.Events));
  archiveButton.prop('disabled', !(selections.length && canEdit.Events));
  if (!(getArchivedSelections() && canEdit.Events)) {
    unarchiveButton.prop('disabled', true);
    if (!getArchivedSelections()) {
      unarchiveButton.prop('title', 'Please select an event that is archived.');
    } else {
      unarchiveButton.prop('title', 'You must have events edit permission to unarchive');
    }
  } else {
    unarchiveButton.prop('disabled', false);
    unarchiveButton.prop('title', unarchiveString);
  }
  editButton.prop('disabled', !(selections.length && canEdit.Events));
  exportButton.prop('disabled', !(selections.length && canView.Events));
  downloadButton.prop('disabled', !(selections.length && canView.Events));
  deleteButton.prop('disabled', !(selections.length && canEdit.Events));
}

function initPage() {
  // Remove the thumbnail column from the DOM if thumbnails are off globally
  if (!WEB_LIST_THUMBS) $j('th[data-field="Thumbnail"]').remove();

  // Init the bootstrap-table
  table.bootstrapTable({icons: icons});

  // Double-clicking a row opens the event, using the same URL as its Id/Name
  // link. Controls inside the row keep their own click behaviour.
  // bootstrap-table triggers dbl-click-row on the table element, so that event
  // does not say what was clicked. This capture listener runs before the
  // table's own cell handlers and notes whether the real target was a control.
  let dblClickOnControl = false;
  table[0].addEventListener('dblclick', function(evt) {
    const target = evt.target;
    dblClickOnControl = !!(target && target.closest &&
      target.closest('a, button, input, select, textarea, label'));
  }, true);
  table.on('dbl-click-row.bs.table', function(evt, row) {
    if (dblClickOnControl) return;
    // row.Id holds the Id link's markup; only its number goes into the URL.
    const eid = parseInt(strip_html(row.Id), 10);
    if (!eid) return;
    window.location.assign('?view=event&eid=' + eid + filterQuery + sortQuery + '&page=1');
  });

  // Hide these columns on first run when no cookie is saved
  if (!getCookie('zmEventsTable.bs.table.hiddenColumns')) {
    // table.bootstrapTable('hideColumn', 'Archived');
    table.bootstrapTable('hideColumn', 'Emailed');
  }

  // The table drops its selection on every reload without any uncheck event, so
  // the buttons are re-evaluated after each load as well as on selection changes.
  table.on('check.bs.table uncheck.bs.table ' +
  'check-all.bs.table uncheck-all.bs.table post-body.bs.table', updateToolbarButtons);

  table.on('sort.bs.table', function(evt, name, order) {
    const sortField = (name == 'Monitor') ? 'MonitorName' : name;
    // Columns the event view has no matching order for keep the previous one
    if (['Id', 'Name', 'Cause', 'MonitorName', 'StartDateTime', 'EndDateTime', 'Length', 'Frames',
      'AlarmFrames', 'TotScore', 'AvgScore', 'MaxScore', 'DiskSpace'].indexOf(sortField) < 0) return;
    const sortAsc = (order == 'asc');
    sortQuery = '&sort_field=' + sortField + '&sort_asc=' + (sortAsc ? '1' : '0');
    // filterQuery carries the Filter's own sort, and event.php gives
    // filter[Query][sort_field] precedence over the top-level sort_field. Keep
    // it on the clicked sort too, or the event view keeps the old one.
    filterQuery = withQuerySort(filterQuery, sortField, sortAsc);
    // A reload comes back to the address bar, so it has to carry the new sort too.
    history.replaceState({filterQuery: filterQuery, sortQuery: sortQuery}, '',
        '?view=events' + filterQuery + sortQuery);
  });

  // Don't enable the back button if there is no previous zm page to go back to
  backButton.prop('disabled', !document.referrer.length);

  // Setup the thumbnail video animation
  if (!isMobile()) initThumbAnimation();

  // Some toolbar events break the thumbnail animation, so re-init eventlistener
  table.on('all.bs.table', initThumbAnimation);

  // Manage the BACK button
  document.getElementById('backBtn').addEventListener('click', function onBackClick(evt) {
    evt.preventDefault();
    window.history.back();
  });

  // Manage the REFRESH Button
  document.getElementById('refreshBtn').addEventListener('click', function onRefreshClick(evt) {
    evt.preventDefault();
    window.location.reload(true);
  });

  // Manage the TIMELINE Button
  document.getElementById('tlineBtn').addEventListener('click', function onTlineClick(evt) {
    evt.preventDefault();
    window.location.assign('?view=timeline'+filterQuery);
  });

  // Manage the TAGS Button
  document.getElementById('tagsBtn').addEventListener('click', function onTagsClick(evt) {
    evt.preventDefault();
    window.location.assign('?view=tags');
  });

  // Manage the FILTER Button
  document.getElementById('filterBtn').addEventListener('click', function onFilterClick(evt) {
    evt.preventDefault();
    window.location.assign('?view=filter'+filterQuery);
  });

  // Manage the VIEW button
  document.getElementById('viewBtn').addEventListener('click', function onViewClick(evt) {
    var selections = getIdSelections();

    evt.preventDefault();
    var filter = '&filter[Query][terms][0][attr]=Id&filter[Query][terms][0][op]=%3D%5B%5D&filter[Query][terms][0][val]='+selections.join('%2C');
    window.location.href = thisUrl+'?view=event&eid='+selections[0]+filter+sortQuery+'&page=1&play=1';
  });

  // Manage the ARCHIVE button
  document.getElementById('archiveBtn').addEventListener('click', function onArchiveClick(evt) {
    const selections = getIdSelections();

    evt.preventDefault();
    $j.ajax({
      method: 'POST',
      timeout: 0,
      url: thisUrl + '?request=events&task=archive',
      data: {'eids[]': selections},
      success: function(data) {
        // ajaxError() answers 200 with result=Error; events that could not
        // be archived come back in message (a list).
        if (data.message && (data.result == 'Error' || data.message.length)) {
          alert(Array.isArray(data.message) ? data.message.join("\n") : data.message);
        }
        $j('#eventTable').bootstrapTable('refresh');
      },
      error: logAjaxFail
    });
  });

  // Manage the UNARCHIVE button
  document.getElementById('unarchiveBtn').addEventListener('click', function onUnarchiveClick(evt) {
    if (!canEdit.Events) {
      enoperm();
      return;
    }

    if (evt.shiftKey) {
      const selections = getIdSelections();
      unarchiveEvents(selections);
      return;
    }

    if (!document.getElementById('unarchiveConfirm')) {
      // Load the unarchive confirmation modal into the DOM
      $j.getJSON(thisUrl + '?request=modal&modal=eventunarchive')
          .done(function(data) {
            insertModalHtml('unarchiveConfirm', data.html);
            document.getElementById('unarchiveConfirmBtn').addEventListener('click', function onUnarchiveConfirmClick(evt) {
              if (!canEdit.Events) {
                enoperm();
                return;
              }
              evt.preventDefault();

              const selections = getIdSelections();
              if (!selections.length) {
                alert('Please select events to Unarchive.');
              } else {
                document.getElementById('unarchiveConfirmBtn').disabled = true; // prevent double click
                unarchiveEvents(selections);
              }
            });

            // Manage the CANCEL modal button
            document.getElementById('unarchiveCancelBtn').addEventListener('click', function onUnarchiveCancelClick(evt) {
              $j('#unarchiveConfirm').modal('hide');
            });

            $j('#unarchiveConfirm').modal('show');
          })
          .fail(function(jqXHR) {
            console.log('error getting unarchiveevent', jqXHR);
            logAjaxFail(jqXHR);
          });
      return;
    } else {
      document.getElementById('unarchiveConfirmBtn').disabled = false; // re-enable the button
      $j('#unarchiveConfirm').modal('show');
    }
  });

  // Manage the EDIT button
  document.getElementById('editBtn').addEventListener('click', function onEditClick(evt) {
    if (!canEdit.Events) {
      enoperm();
      return;
    }

    evt.preventDefault();
    $j.ajax({
      method: 'POST',
      timeout: 0,
      url: thisUrl + '?request=modal&modal=eventdetail',
      data: {'eids[]': getIdSelections()},
      success: function(data) {
        insertModalHtml('eventDetailModal', data.html);
        $j('#eventDetailModal').modal('show');
        // Manage the Save button
        $j('#eventDetailSaveBtn').click(function(evt) {
          evt.preventDefault();
          $j('#eventDetailForm').submit();
        });
      },
      error: logAjaxFail
    });
  });

  // Manage the EXPORT button
  document.getElementById('exportBtn').addEventListener('click', function onExportClick(evt) {
    const selections = getIdSelections();

    // FIXME must be a post if too many eids
    evt.preventDefault();
    window.location.assign('?view=export&eids[]='+selections.join('&eids[]='));
  });

  // Manage the DOWNLOAD VIDEO button
  document.getElementById('downloadBtn').addEventListener('click', onDownloadClick);

  // Manage the DELETE button
  document.getElementById('deleteBtn').addEventListener('click', onDeleteClick);

  // Update table links each time after new data is loaded
  table.on('post-body.bs.table', function(data) {
    // Manage the Object Detection links in the events list
    $j('.objDetectLink').click(function(evt) {
      evt.preventDefault();
      getObjdetectModal($j(this).data('eid'));
    });

    // Manage the eventdetail links in the events list
    $j('.eDetailLink').click(function(evt) {
      evt.preventDefault();
      getEventDetailModal($j(this).data('eid'));
    });

    const thumb_ndx = $j('#eventTable tr th').filter(function() {
      const data_field = $j(this).attr('data-field');
      return data_field && data_field.toLowerCase().trim() == 'thumbnail';
    }).index();
    table.find('tr td:nth-child(' + (thumb_ndx+1) + ')').addClass('colThumbnail');
  });

  if (navbar_type != 'left') {
    // If new menu is used, then Datepicker initialization occurs in main "skin.js"
    // Reinitialization is not allowed because the 'Destroy' method is missing.
    initDatepickerEventsPage();
  }

  window.onpageshow = function(evt) {
    console.log('Refreshing table');
    table.bootstrapTable('refresh');
  };

  // Set initial history state so the first filter change creates a new history entry
  const initialUrl = '?view=events' + filterQuery + sortQuery;
  history.replaceState({filterQuery: filterQuery, sortQuery: sortQuery}, '', initialUrl);

  // Handle browser back/forward navigation
  window.addEventListener('popstate', function(event) {
    if (!event.state) return;

    // Parse URL parameters and update form fields
    const urlParams = new URLSearchParams(window.location.search);
    $j('#fieldsTable input, #fieldsTable select').each(function() {
      const el = $j(this);
      const name = el.attr('name');
      if (urlParams.has(name)) {
        const value = urlParams.get(name);
        // buildFilterQuery joins a multiple select's values with commas
        if (el.prop('multiple')) {
          el.val(value === '' ? [] : value.split(',')).trigger('chosen:updated');
        } else {
          el.val(value);
        }
      }
    });

    // Restore sortQuery from state if available
    if (event.state.sortQuery !== undefined) {
      sortQuery = event.state.sortQuery;
    }

    // Rebuild filterQuery and refresh without pushing another history entry
    filterEvents({}, {skipPushState: true});
  });

  // Drop a search text restored from the cookie. resetSearch also sets the page
  // to 1 and stores that, so it is skipped when there is nothing to clear and the
  // page the cookie remembers is kept when coming back from the event view.
  if (table.bootstrapTable('getOptions').searchText) table.bootstrapTable('resetSearch');
  // The table is initially given a hidden style, so now that we are done rendering, show it
  table.show();
}

function initDatepickerEventsPage() {
  $j('#fieldsTable input, #fieldsTable select').each(function(index) {
    const el = $j(this);
    if (el.hasClass('datetimepicker')) {
      el.datetimepicker({timeFormat: "HH:mm:ss", dateFormat: "yy-mm-dd", maxDate: 0, constrainInput: false, onClose: filterEvents});
    } else if (el.hasClass('datepicker')) {
      el.datepicker({dateFormat: "yy-mm-dd", maxDate: 0, constrainInput: false, onClose: filterEvents});
    } else {
      el.on('change', filterEvents);
    }
  });
}

// Replace the Filter's sort in filterQuery with the sort the table now shows.
// whole param removal keeps it correct whether the page arrived with a sort in
// the Filter or with only the top-level sort_field.
function withQuerySort(query, sortField, sortAsc) {
  return query.replace(/&(?:amp;)?filter(?:%5B|\[)Query(?:%5D|\])(?:%5B|\[)sort_(?:field|asc)(?:%5D|\])=[^&]*/g, '') +
    '&filter%5BQuery%5D%5Bsort_asc%5D=' + (sortAsc ? '1' : '0') +
    '&filter%5BQuery%5D%5Bsort_field%5D=' + encodeURIComponent(sortField);
}

// Build filterQuery string from current form field values
function buildFilterQuery() {
  var query = '';
  $j('#fieldsTable input, #fieldsTable select').each(function() {
    const el = $j(this);
    query += '&' + encodeURIComponent(el.attr('name')) + '=' + encodeURIComponent(el.val());
  });
  return query;
}

// Persist every filter term that carries a data-cookie (Monitor, Group,
// StartDateTime, Notes, Tags, ...) so the selection is shared with the console,
// montage and montage review views. setCookie JSON-encodes arrays, matching how
// getFilterSelection() reads the zmFilter_* cookies. refs #4976
function persistFilterCookies() {
  $j('#fieldsTable [data-cookie]').each(function persistOne() {
    const el = $j(this);
    setCookie(el.attr('data-cookie'), el.val());
  });
}

function filterEvents(clickedElement, options) {
  options = options || {};
  if (clickedElement.target && clickedElement.target.id == 'filterArchived') {
    setCookie('zmFilterArchived', clickedElement.target.value);
  }
  // Don't rewrite cookies when restoring state from a back/forward navigation.
  if (!options.skipPushState) {
    persistFilterCookies();
  }
  filterQuery = buildFilterQuery();

  // Update URL using pushState so filter state can be shared and back/forward works
  if (!options.skipPushState) {
    const newUrl = '?view=events' + filterQuery + sortQuery;
    history.pushState({filterQuery: filterQuery, sortQuery: sortQuery}, '', newUrl);
  }

  table.bootstrapTable('refresh');
}

// Footer formatter for total duration
function totalLengthFormatter(data) {
  if (footerData && footerData.Length) {
    const totalSeconds = Math.floor(footerData.Length);
    const hours = Math.floor(totalSeconds / 3600);
    const minutes = Math.floor((totalSeconds % 3600) / 60);
    const seconds = totalSeconds % 60;
    return String(hours).padStart(2, '0') + ':' +
           String(minutes).padStart(2, '0') + ':' +
           String(seconds).padStart(2, '0');
  }
  return '';
}

// Footer formatter for total disk space
function totalDiskSpaceFormatter(data) {
  return (footerData && footerData.DiskSpace) || '';
}

$j(document).ready(function() {
  initPage();
});
