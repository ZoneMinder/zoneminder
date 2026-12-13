function setButtonStates() {
  const form = document.getElementById('filesForm');
  let disabled = true;

  if (canEdit.System) {
    let files = form.elements['files[]'];
    if (files) {
      if (!('length' in files)) files = [files];
      for (let i=0, len=files.length; i<len; i++) {
        if (files[i].checked) {
          disabled = false;
          break;
        }
      }
    }
  }
  document.getElementById('btnDeleteFiles').disabled = disabled;
  // The header toggle describes every row, so reconcile it after any change.
  const header = form.querySelector('input[name="toggleCheck"]');
  if (header) syncFormCheckboxHeader(header);
}

function deleteFiles() {
  const form = document.getElementById('filesForm');
  let input = form.querySelector('input[name="action"]');
  if (!input) {
    input = document.createElement('input');
    input.type = 'hidden';
    input.name = 'action';
    form.appendChild(input);
  }
  input.value = 'delete';
  getDelConfirmModal('ConfirmDeleteFiles', 'Delete', 'filesForm');
}

function initPage() {
  setButtonStates();
  document.querySelectorAll('input[name="files[]"]').forEach(function(el) {
    el.onclick=setButtonStates;
  });
}
$j(document).ready(initPage );
