const backBtn = $j('#backBtn');
const exportBtn = $j('#exportBtn');
const deleteBtn = $j('#deleteBtn');
const table = $j('#snapshotTable');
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
  if (ajax) ajax.abort();

  if ( params.data && params.data.filter ) {
    params.data.advsearch = params.data.filter;
    delete params.data.filter;
  }
  ajax = $j.ajax({
    url: thisUrl + '?view=request&request=snapshots&task=query',
    data: params.data,
    timeout: 0
  })
      .done(function(data) {
        ajax = null;
        if (data.result == 'Error') {
          table.bootstrapTable('hideLoading');
          alert(data.message);
          return;
        }
        var rows = processRows(data.rows);
        // rearrange the result into what bootstrap-table expects
        params.success({total: data.total, totalNotFiltered: data.totalNotFiltered, rows: rows});
      })
      .fail(function(jqXHR) {
        // Every reload aborts the request in flight, so those are not failures.
        if (jqXHR.statusText == 'abort') return;
        // A dead session returns 401 here; go to login rather than leave a dead table.
        if (typeof authFailureAction === 'function' && authFailureAction(jqXHR.status) == 'login') {
          goToLogin();
          return;
        }
        ajax = null;
        // Refreshing here would re-run the failing request without end.
        table.bootstrapTable('hideLoading');
        logAjaxFail(jqXHR);
      });
}

function processRows(rows) {
  $j.each(rows, function(ndx, row) {
    var id = row.Id;
    row.Id = '<a href="?view=snapshot&amp;id=' + id + '">' + id + '</a>';
    row.Name = '<a href="?view=snapshot&amp;id=' + id + '">' + row.Name + '</a>';
    row.Description = '<a href="?view=snapshot&amp;id=' + id + '">' + row.Description + '</a>';

    if (WEB_LIST_THUMBS) row.Thumbnail = '<a href="?view=snapshot&amp;id=' + id +'">' + row.imgHtml + '</a>';
  });

  return rows;
}

// Returns the event id's of the selected rows
function getIdSelections() {
  var table = $j('#snapshotTable');

  return $j.map(table.bootstrapTable('getSelections'), function(row) {
    // row.Id looks like <a href="?view=snapshot&amp;id=70">70</a> but sadly is not a dom element.
    return strip_html(row.Id); // strip the html from the element before sending
  });
}

// Returns a boolen to indicate at least one selected row is archived
function getArchivedSelections() {
  var table = $j('#snapshotTable');
  var selection = $j.map(table.bootstrapTable('getSelections'), function(row) {
    return row.Archived;
  });
  return selection.includes("Yes");
}

// Manage the DELETE CONFIRMATION modal button
function manageDelConfirmModalBtns() {
  if (!canEdit.Snapshots) {
    enoperm();
    return;
  }

  var selections = getIdSelections();

  $j.getJSON(thisUrl + '?request=snapshots&task=delete&ids[]='+selections.join('&ids[]='))
      .done( function(data) {
        if (data.result == 'Error') {
          alert(data.message);
        } else if (Array.isArray(data.message) && data.message.length) {
          alert(data.message.join("\n"));
        }
        $j('#snapshotTable').bootstrapTable('refresh');
      })
      .fail( function(jqxhr) {
        logAjaxFail(jqxhr);
        $j('#snapshotTable').bootstrapTable('refresh');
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
      .fail(logAjaxFail);
}

function getObjdetectModal(eid) {
  $j.getJSON(thisUrl + '?request=modal&modal=objdetect&eid=' + eid)
      .done(function(data) {
        insertModalHtml('objdetectModal', data.html);
        $j('#objdetectModal').modal('show');
      })
      .fail(logAjaxFail);
}

function initPage() {
  // Remove the thumbnail column from the DOM if thumbnails are off globally
  if ( !WEB_LIST_THUMBS ) $j('th[data-field="Thumbnail"]').remove();

  // Init the bootstrap-table
  table.bootstrapTable({icons: icons});

  // enable or disable buttons based on current selection and user rights. The table
  // drops its selection on every reload without an uncheck event, so check after each render too.
  table.on('check.bs.table uncheck.bs.table ' +
  'check-all.bs.table uncheck-all.bs.table post-body.bs.table',
  function() {
    selections = table.bootstrapTable('getSelections');

    //exportBtn.prop('disabled', !(selections.length && canView.Events));
    //downloadBtn.prop('disabled', !(selections.length && canView.Events));
    deleteBtn.prop('disabled', !(selections.length && canEdit.Snapshots));
  });

  // Don't enable the back button if there is no previous zm page to go back to
  backBtn.prop('disabled', !document.referrer.length);

  // Setup the thumbnail video animation
  //initThumbAnimation();

  // Some toolbar events break the thumbnail animation, so re-init eventlistener
  //table.on('all.bs.table', initThumbAnimation);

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

  /*
  // Manage the ARCHIVE button
  document.getElementById("archiveBtn").addEventListener("click", function onArchiveClick(evt) {
    var selections = getIdSelections();

    evt.preventDefault();
    $j.getJSON(thisUrl + '?request=events&task=archive&eids[]='+selections.join('&eids[]='))
        .done( function(data) {
          $j('#snapshotTable').bootstrapTable('refresh');
        })
        .fail(logAjaxFail);
  });

  // Manage the UNARCHIVE button
  document.getElementById("unarchiveBtn").addEventListener("click", function onUnarchiveClick(evt) {
    if ( ! canEdit.Snapshots ) {
      enoperm();
      return;
    }

    var selections = getIdSelections();
    //console.log(selections);

    evt.preventDefault();
    $j.getJSON(thisUrl + '?request=events&task=unarchive&eids[]='+selections.join('&eids[]='))
        .done( function(data) {
          $j('#snapshotTable').bootstrapTable('refresh');
        })
        .fail(logAjaxFail);
  });

  // Manage the EDIT button
  document.getElementById("editBtn").addEventListener("click", function onEditClick(evt) {
    if ( ! canEdit.Snapshots ) {
      enoperm();
      return;
    }

    var selections = getIdSelections();

    evt.preventDefault();
    $j.getJSON(thisUrl + '?request=modal&modal=eventdetail&eids[]='+selections.join('&eids[]='))
        .done(function(data) {
          insertModalHtml('eventDetailModal', data.html);
          $j('#eventDetailModal').modal('show');
          // Manage the Save button
          $j('#eventDetailSaveBtn').click(function(evt) {
            evt.preventDefault();
            $j('#eventDetailForm').submit();
          });
        })
        .fail(logAjaxFail);
  });

  // Manage the EXPORT button
  document.getElementById("exportBtn").addEventListener("click", function onExportClick(evt) {
    var selections = getIdSelections();

    evt.preventDefault();
    window.location.assign('?view=export&eids[]='+selections.join('&eids[]='));
  });

  // Manage the DOWNLOAD VIDEO button
  document.getElementById("downloadBtn").addEventListener("click", function onDownloadClick(evt) {
    var selections = getIdSelections();

    evt.preventDefault();
    $j.getJSON(thisUrl + '?request=modal&modal=download&eids[]='+selections.join('&eids[]='))
        .done(function(data) {
          insertModalHtml('downloadModal', data.html);
          $j('#downloadModal').modal('show');
          // Manage the GENERATE DOWNLOAD button
          $j('#exportButton').click(exportEvent);
        })
        .fail(logAjaxFail);
  });
  */
  // Manage the DELETE button
  document.getElementById("deleteBtn").addEventListener("click", function onDeleteClick(evt) {
    if ( ! canEdit.Snapshots ) {
      enoperm();
      return;
    }

    getDelConfirmModal('ConfirmDeleteSnapshots');
  });

  // Update table links each time after new data is loaded
  table.on('post-body.bs.table', function(data) {
    var thumb_ndx = $j('#snapshotTable tr th[data-field="Thumbnail"]').index();
    table.find("tr td:nth-child(" + (thumb_ndx+1) + ")").addClass('colThumbnail');
  });

  // Drop a search text restored from the cookie. resetSearch also sets the page
  // to 1 and stores that, so it is skipped when there is nothing to clear and the
  // page the cookie remembers is kept when coming back from the snapshot view.
  if (table.bootstrapTable('getOptions').searchText) table.bootstrapTable('resetSearch');
  // The table is initially given a hidden style, so now that we are done rendering, show it
  table.show();
} // initPage

$j(document).ready(function() {
  initPage();
});
