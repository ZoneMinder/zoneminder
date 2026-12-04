var tableControlCaps;
var addNewBtnControlCaps;
var editBtnControlCaps;
var cloneBtnControlCaps;
var deleteBtnControlCaps;

// Manage the Add New Control button
function addNewControl(el) {
  url = el.getAttribute('data-url');
  window.location.assign(url);
}

// Manage the Edit Control button
function editControl(el) {
  var selection = getIdSelections();

  url = el.getAttribute('data-url');
  window.location.assign(url+selection);
}

// Manage the Clone Control button
function cloneControl(el) {
  var selection = getIdSelections();

  url = el.getAttribute('data-url');
  window.location.assign(url+selection);
}

// Returns the event id's of the selected rows
function getIdSelections() {
  return $j.map(tableControlCaps.bootstrapTable('getSelections'), function(row) {
    return strip_html(row.Id); // strip the html from the element before sending
  });
}

// Manage the DELETE CONFIRMATION modal button
function manageDelConfirmModalBtns() {
  if ( ! canEdit.Control ) {
    enoperm();
    return;
  }

  var selections = getIdSelections();

  $j.getJSON(thisUrl + '?request=controlcaps&action=delete&cids[]='+selections.join('&cids[]='))
      .done( function(data) {
        if (data.result == 'Error') alert(data.message);
        tableControlCaps.bootstrapTable('refresh');
        window.location.reload(true);
      })
      .fail(logAjaxFail);
}

function initPageControlCaps() {
  // enable or disable buttons based on current selection and user rights.
  // The table drops its selection on every reload without an uncheck event, so
  // the buttons are re-evaluated after each load as well as on selection changes.
  tableControlCaps.on('check.bs.table uncheck.bs.table ' +
  'check-all.bs.table uncheck-all.bs.table post-body.bs.table',
  function() {
    selections = tableControlCaps.bootstrapTable('getSelections');

    addNewBtnControlCaps.prop('disabled', (selections.length || !canEdit.Control));
    editBtnControlCaps.prop('disabled', !((selections.length == 1) && canEdit.Control));
    cloneBtnControlCaps.prop('disabled', !((selections.length == 1) && canEdit.Control));
    deleteBtnControlCaps.prop('disabled', !(selections.length && canEdit.Control));
  });

  // Init the bootstrap-table
  tableControlCaps.bootstrapTable({icons: icons});

  // Manage the BACK button
  document.getElementById("backBtn").addEventListener("click", function onBackClick(evt) {
    evt.preventDefault();
    window.history.back();
  });

  // Disable the back button if there is nothing to go back to
  $j('#backBtn').prop('disabled', !document.referrer.length);

  // Manage the REFRESH Button
  document.getElementById("refreshBtn").addEventListener("click", function onRefreshClick(evt) {
    evt.preventDefault();
    window.location.reload(true);
  });

  // Manage the DELETE button
  document.getElementById("deleteBtn").addEventListener("click", function onDeleteClick(evt) {
    if ( ! canEdit.Control ) {
      enoperm();
      return;
    }

    getDelConfirmModal('ConfirmDeleteControl');
  });

  // Hide these columns on first run when no cookie is saved
  if ( !getCookie("zmControlTable.bs.table.columns") ) {
    tableControlCaps.bootstrapTable('hideColumn', 'Id');
  }
}

document.addEventListener("DOMContentLoaded", () => {
//$j(document).ready(function() {
  tableControlCaps = $j('#controlTable');
  addNewBtnControlCaps = $j('#addNewBtn');
  editBtnControlCaps = $j('#editBtn');
  cloneBtnControlCaps = $j('#cloneBtn');
  deleteBtnControlCaps = $j('#deleteBtn');

  initPageControlCaps();
});
