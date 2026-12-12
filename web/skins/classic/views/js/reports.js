var backBtn = $j('#backBtn');
var viewBtn = $j('#viewBtn');
var editBtn = $j('#editBtn');
var deleteBtn = $j('#deleteBtn');
var table = $j('#reportsTable');
var ajax = null;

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
  // A late reply to an older request must not replace the newest rows.
  if (ajax) ajax.abort();
  if (params.data && params.data.filter) {
    params.data.advsearch = params.data.filter;
    delete params.data.filter;
  }
  ajax = $j.getJSON(thisUrl + '?view=request&request=reports&task=query', params.data)
      .done(function(data) {
        ajax = null;
        if (data.result == 'Error') {
          // Returning without params.success() would leave the table loading.
          table.bootstrapTable('hideLoading');
          alert(data.message);
          return;
        }
        var rows = processRows(data.rows);
        // rearrange the result into what bootstrap-table expects
        params.success({total: data.total, totalNotFiltered: data.totalNotFiltered, rows: rows});
      })
      .fail(function(jqXHR, textStatus, errorThrown) {
        // A superseded request is aborted; a newer request owns the loading overlay.
        if (jqXHR.statusText == 'abort') return;
        // A dead session returns 401 here; go to login rather than leave a dead table.
        if (typeof authFailureAction === 'function' && authFailureAction(jqXHR.status) == 'login') {
          goToLogin();
          return;
        }
        ajax = null;
        // Refreshing here would re-run the failing request without end.
        table.bootstrapTable('hideLoading');
        logAjaxFail(jqXHR, textStatus, errorThrown);
      });
}

function processRows(rows) {
  $j.each(rows, function(ndx, row) {
    const id = row.Id;

    row.Id = '<a href="?view=report&amp;id=' + id + '&amp;page=1">' + id + '</a>';
    row.Name = '<a href="?view=report&amp;id=' + id + '&amp;page=1">' + row.Name + '</a>';
  });

  return rows;
}

// Returns the event id's of the selected rows
function getIdSelections() {
  var table = $j('#reportsTable');

  return $j.map(table.bootstrapTable('getSelections'), function(row) {
    return strip_html(row.Id);
  });
}


// Manage the DELETE CONFIRMATION modal button
function manageDelConfirmModalBtns() {
  if ( ! canEdit.Events ) {
    enoperm();
    return;
  }

  const selections = getIdSelections();
  if (!selections.length) {
    alert('Please select reports to delete.');
  } else {
    deleteReports(selections);
  }
}

function deleteReports(ids) {
  const ticker = document.getElementById('deleteProgressTicker');
  const chunk = ids.splice(0, 10);
  console.log("Deleting " + chunk.length + " selections.  " + ids.length);

  $j.getJSON(thisUrl + '?request=reports&task=delete&ids[]='+chunk.join('&ids[]='))
      .done( function(data) {
        if (data.result == 'Error') {
          alert(data.message);
          $j('#reportsTable').bootstrapTable('refresh');
          return;
        }
        if (Array.isArray(data.message) && data.message.length) {
          alert(data.message.join("\n"));
        }
        if (!ids.length) {
          $j('#reportsTable').bootstrapTable('refresh');
        } else {
          if (ticker.innerHTML.length < 1 || ticker.innerHTML.length > 10) {
            ticker.innerHTML = '.';
          } else {
            ticker.innerHTML = ticker.innerHTML + '.';
          }
          deleteReports(ids);
        }
      })
      .fail( function(jqxhr) {
        logAjaxFail(jqxhr);
        $j('#reportsTable').bootstrapTable('refresh');
      });
}

// Enable or disable buttons based on current selection and user rights
function updateToolbarButtons() {
  const selections = table.bootstrapTable('getSelections');

  viewBtn.prop('disabled', !(selections.length && canView.Events));
  deleteBtn.prop('disabled', !(selections.length && canEdit.Events));
}

function initPage() {
  // Init the bootstrap-table
  table.bootstrapTable({icons: icons});

  // The table drops its selection on every reload without any uncheck event, so
  // the buttons are re-evaluated after each load as well as on selection changes.
  table.on('check.bs.table uncheck.bs.table ' +
  'check-all.bs.table uncheck-all.bs.table post-body.bs.table', updateToolbarButtons);

  // Don't enable the back button if there is no previous zm page to go back to
  backBtn.prop('disabled', !document.referrer.length);

  // Manage the BACK button
  document.getElementById("backBtn").addEventListener('click', function onBackClick(evt) {
    evt.preventDefault();
    window.history.back();
  });

  // Manage the REFRESH Button
  document.getElementById("refreshBtn").addEventListener('click', function onRefreshClick(evt) {
    evt.preventDefault();
    window.location.reload(true);
  });

  document.getElementById("newBtn").addEventListener('click', function onNewClick(evt) {
    evt.preventDefault();
    window.location = '?view=report';
  });

  // Manage the DELETE button
  document.getElementById("deleteBtn").addEventListener('click', function onDeleteClick(evt) {
    if (!canEdit.Events) {
      enoperm();
      return;
    }

    getDelConfirmModal('ConfirmDeleteReport');
  });

  // Drop a search text restored from the cookie. resetSearch also sets the page
  // to 1 and stores that, so it is skipped when there is nothing to clear and the
  // page the cookie remembers is kept when coming back from the report view.
  if (table.bootstrapTable('getOptions').searchText) table.bootstrapTable('resetSearch');
  // The table is initially given a hidden style, so now that we are done rendering, show it
  table.show();
}

$j(document).ready(function() {
  initPage();
});
