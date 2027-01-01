// Load the Server Modal HTML via Ajax call
function getServerModal(sid) {
  $j.getJSON(thisUrl + '?request=modal&modal=server&id=' + sid)
      .done(function(data) {
        insertModalHtml('ServerModal', data.html);
        $j('#ServerModal').modal('show');
        // The modal saves with a native submit, so two clicks inserted two
        // servers. Hold the button and refuse a second submit; action also
        // travels in a hidden field so disabling Save cannot drop it.
        $j('#serverModalForm').submit(function(evt) {
          if (this.dataset.submitting) {
            evt.preventDefault();
            return;
          }
          this.dataset.submitting = '1';
          $j('#serverSubmitBtn').prop('disabled', true);
        });
      })
      .fail(logAjaxFail);
}

function enableServerModal() {
  $j(".serverCol").click(function(evt) {
    evt.preventDefault();
    const sid = $j(this).data('sid');
    getServerModal(sid);
  });
  $j('#NewServerBtn').click(function(evt) {
    evt.preventDefault();
    getServerModal(0);
  });
}

// A DHCP lease IP cell holds an input, so the table's markup text sorter sees
// only empty text. Sort by the input's value, with the numbers in the address
// compared as numbers so 192.168.1.9 comes before 192.168.1.10.
function dnsmasqIpSorter(a, b) {
  function address(cell) {
    const match = String(cell ?? '').match(/<input[^>]*\bvalue="([^"]*)"/i);
    return match ? match[1] : String(cell ?? '');
  }
  return address(a).localeCompare(address(b), undefined, {numeric: true});
}

// Load the Storage Modal HTML via Ajax call
function getStorageModal(sid) {
  $j.getJSON(thisUrl + '?request=modal&modal=storage&id=' + sid)
      .done(function(data) {
        insertModalHtml('storageModal', data.html);
        $j('#storageModal').modal('show');
        // The modal saves with a native submit, so a second click on Save while the
        // first request loads posted it again and inserted a second row.
        $j('#storageModalForm').submit(function(evt) {
          if (this.dataset.submitting) {
            evt.preventDefault();
            return;
          }
          this.dataset.submitting = '1';
        });
      })
      .fail(logAjaxFail);
}

function enableStorageModal() {
  $j(".storageCol").click(function(evt) {
    evt.preventDefault();
    var sid = $j(this).data('sid');
    getStorageModal(sid);
  });
  $j('#NewStorageBtn').click(function(evt) {
    evt.preventDefault();
    getStorageModal(0);
  });
}

// Manage the Add New User button
function AddNewUser(el) {
  url = el.getAttribute('data-url');
  window.location.assign(url);
}

// Manage the Add New Role button
function AddNewRole(el) {
  url = el.getAttribute('data-url');
  window.location.assign(url);
}

// Load the Dataset Modal HTML via Ajax call
function getDatasetModal(did) {
  $j.getJSON(thisUrl + '?request=modal&modal=ai_dataset&id=' + did)
      .done(function(data) {
        insertModalHtml('DatasetModal', data.html);
        $j('#DatasetModal').modal('show');
      })
      .fail(logAjaxFail);
}

function enableDatasetModal() {
  $j(".datasetCol").click(function(evt) {
    evt.preventDefault();
    const did = $j(this).data('did');
    getDatasetModal(did);
  });
  $j('#NewDatasetBtn').click(function(evt) {
    evt.preventDefault();
    getDatasetModal(0);
  });
}

// Load the Model Modal HTML via Ajax call
function getModelModal(mid) {
  $j.getJSON(thisUrl + '?request=modal&modal=ai_model&id=' + mid)
      .done(function(data) {
        insertModalHtml('ModelModal', data.html);
        $j('#ModelModal').modal('show');
      })
      .fail(logAjaxFail);
}

function enableModelModal() {
  $j(".modelCol").click(function(evt) {
    evt.preventDefault();
    const mid = $j(this).data('mid');
    getModelModal(mid);
  });
  $j('#NewModelBtn').click(function(evt) {
    evt.preventDefault();
    getModelModal(0);
  });
}

// Load the Class Modal HTML via Ajax call
function getClassModal(cid) {
  $j.getJSON(thisUrl + '?request=modal&modal=ai_class&id=' + cid)
      .done(function(data) {
        insertModalHtml('ClassModal', data.html);
        initAliasTags();
        $j('#ClassModal').modal('show');
      })
      .fail(logAjaxFail);
}

// A class's aliases are edited as tags, like an event's, and saved in the
// hidden input as the comma list zmc reads.
function initAliasTags() {
  const hidden = $j('#classAliases');
  const input = $j('#classAliasInput');
  const aliases = () => hidden.val().split(',').map((a) => a.trim()).filter((a) => a.length);

  function render() {
    $j('#classAliasTags .tag').remove();
    aliases().forEach(function(alias) {
      const tag = $j('<div>', {class: 'tag'});
      tag.append($j('<span>', {class: 'tag-text', text: alias}));
      tag.append($j('<span>', {class: 'tag-remove', text: '\u00D7'}).click(function() {
        hidden.val(aliases().filter((a) => a !== alias).join(','));
        render();
      }));
      $j('#classAliasTags .tag-dropdown').before(tag);
    });
  }

  function addTyped() {
    const list = aliases();
    input.val().split(/[\s,]+/).forEach(function(alias) {
      if (alias.length && !list.some((a) => a.toLowerCase() == alias.toLowerCase())) list.push(alias);
    });
    hidden.val(list.join(','));
    input.val('');
    render();
  }

  input.on('keydown', function(evt) {
    // Enter would submit the form; it adds the alias instead, as on the event page.
    if (['Enter', ' ', ','].includes(evt.key)) {
      evt.preventDefault();
      addTyped();
    }
  });
  input.on('blur', addTyped); // so an alias typed but not entered is still saved
  render();
}

function enableClassModal() {
  $j(".classCol").click(function(evt) {
    evt.preventDefault();
    const cid = $j(this).data('cid');
    getClassModal(cid);
  });
  $j('#NewClassBtn').click(function(evt) {
    evt.preventDefault();
    getClassModal(0);
  });
}

let newMenuItemIndex = 0;

function addMenuItem() {
  const idx = newMenuItemIndex++;
  const rowId = 'new' + idx;
  const sortOrder = ($j('#menuItemsBody tr').length + 1) * 10;
  const row =
    '<tr id="menuItem-' + rowId + '">' +
      '<td>' +
        '<input type="hidden" name="newItems[' + idx + '][SortOrder]" class="sortOrderInput" value="' + sortOrder + '"/>' +
        '<input type="checkbox" name="newItems[' + idx + '][Enabled]" value="1" checked/>' +
      '</td>' +
      '<td class="text-left">' +
        '<input type="text" name="newItems[' + idx + '][MenuKey]" class="menuKeyInput" maxlength="32" placeholder="' + escapeHTML(menuItemStrings.menuKey) + '" required/>' +
      '</td>' +
      '<td>' +
        '<input type="text" name="newItems[' + idx + '][Label]" maxlength="64" placeholder="' + escapeHTML(menuItemStrings.label) + '"/>' +
      '</td>' +
      '<td class="text-left">' +
        '<input type="text" name="newItems[' + idx + '][Link]" class="linkInput" maxlength="255" placeholder="?view=... or https://..." style="width:220px;"/>' +
      '</td>' +
      '<td class="text-left">' +
        '<div class="d-flex align-items-center" style="gap:6px;">' +
          '<span class="menuIconPreview" id="iconPreview-' + rowId + '"></span>' +
          '<select name="newItems[' + idx + '][IconType]" class="form-control form-control-sm iconTypeSelect" data-item-id="' + rowId + '" style="width:auto;display:inline-block;">' +
            '<option value="material" selected>Material</option>' +
            '<option value="fontawesome">Font Awesome</option>' +
            '<option value="image">Image</option>' +
            '<option value="none">None</option>' +
          '</select>' +
          '<input type="text" name="newItems[' + idx + '][Icon]" class="form-control form-control-sm iconNameInput" id="iconName-' + rowId + '" maxlength="128" placeholder="" style="width:140px;"/>' +
        '</div>' +
      '</td>' +
      '<td class="text-right">' +
        '<button type="button" class="btn btn-sm btn-danger removeMenuItemBtn" title="' + escapeHTML(menuItemStrings.remove) + '"><i class="material-icons">delete</i></button>' +
      '</td>' +
    '</tr>';
  $j('#menuItemsBody').append(row);
}

// Re-render the icon preview cell of a menu row from its current type/name.
function updateMenuIconPreview($row) {
  const $preview = $row.find('.menuIconPreview');
  if (!$preview.length) return;
  const type = $row.find('.iconTypeSelect').val();
  const $input = $row.find('.iconNameInput');
  const val = $input.val().trim();
  if (val === '' && type !== 'none') {
    // Saved without a name, the navbar shows the entry's default material icon
    $preview.html('<i class="material-icons">' + escapeHTML($input.data('default-icon') || 'menu') + '</i>');
  } else if (type === 'fontawesome') {
    $preview.html('<i class="fa ' + escapeHTML(val) + '"></i>');
  } else if (type === 'image') {
    $preview.html(val ? '<img src="' + escapeHTML(val) + '" style="width:24px;height:24px;object-fit:contain;" alt=""/>' : '');
  } else if (type === 'none') {
    $preview.html('');
  } else { // material
    $preview.html('<i class="material-icons">' + escapeHTML(val) + '</i>');
  }
}
function sortMenuItems(button) {
  if (button.classList.contains('btn-success')) {
    $j('#menuItemsBody').sortable('disable');
    // Update hidden sort order fields based on new row positions
    $j('#menuItemsBody tr').each(function(index) {
      $j(this).find('.sortOrderInput').val((index + 1) * 10);
    });
  } else {
    $j('#menuItemsBody').sortable('enable');
  }
  button.classList.toggle('btn-success');
}

// Show what web/ajax/cloud.php reported about the ZoneMinder+ connection. The
// account and plan come from the cloud, so they go in as text, never as HTML.
function renderCloudStatus(container, data) {
  const message = document.createElement('p');
  message.className = 'font-weight-bold ' + (data.state === 'connected' ? 'text-success' : 'text-danger');
  message.textContent = data.message;
  container.replaceChildren(message);
  if (data.state !== 'connected') return;

  const {name, email} = data.account;
  const rows = [[cloudStrings.account, name ? `${name} <${email}>` : email]];
  const subscription = data.subscription;
  if (subscription) {
    rows.push(
        [cloudStrings.plan, subscription.plan],
        [cloudStrings.status, subscription.status],
        [cloudStrings.expires, subscription.expires_on ?? cloudStrings.neverExpires],
        [cloudStrings.features, subscription.features.join(', ')],
    );
  }
  const table = document.createElement('table');
  table.className = 'table table-sm w-auto';
  for (const [label, value] of rows) {
    const row = table.insertRow();
    const th = document.createElement('th');
    th.textContent = label;
    row.append(th);
    row.insertCell().textContent = value;
  }
  container.append(table);
}

function testCloudConnection(button) {
  const container = document.getElementById('cloudStatus');
  button.disabled = true;
  container.textContent = cloudStrings.testing;
  $j.getJSON(thisUrl + '?request=cloud&action=status')
      .done((data) => {
        if (data.result !== 'Ok') {
          container.textContent = data.message;
          return;
        }
        renderCloudStatus(container, data);
      })
      .fail((jqxhr, textStatus, error) => {
        container.textContent = cloudStrings.failed;
        logAjaxFail(jqxhr, textStatus, error);
      })
      .always(() => {
        button.disabled = false;
      });
}

function DeleteUser() {
  getDelConfirmModal('ConfirmDeleteUser', 'ConfirmDeleteUserTitle', 'userForm');
}

function DeleteServer() {
  getDelConfirmModal('ConfirmDeleteServer', 'ConfirmDeleteServerTitle', 'serversForm');
}

function DeleteStorage() {
  getDelConfirmModal('ConfirmDeleteStorage', 'ConfirmDeleteStorageTitle', 'storageForm');
}

function DeleteRole() {
  getDelConfirmModal('ConfirmDeleteRole', 'ConfirmDeleteRoleTitle', 'roleForm');
}

// The Dataset filter only hides the rows of the other datasets. A class marked
// before the filter stays checked but invisible, so Delete would submit it too.
// Clear the marks on the rows being hidden and re-evaluate Delete against what
// is still shown.
function filterAiClassesByDataset(datasetId) {
  $j('#contentTable tbody tr').each(function() {
    const $row = $j(this);
    const visible = (datasetId === '') || ($row.data('dataset-id') == datasetId);
    $row.toggle(visible);
    if (!visible) {
      $row.find('input[name="markIds[]"]').prop('checked', false);
    }
  });
  updateDeleteButton(document.forms.classesForm, 'markIds[]');
}

function initPage() {
  const NewStorageBtn = $j('#NewStorageBtn');
  const NewServerBtn = $j('#NewServerBtn');
  const NewDatasetBtn = $j('#NewDatasetBtn');
  const NewModelBtn = $j('#NewModelBtn');
  const NewClassBtn = $j('#NewClassBtn');

  if ( canEdit.System ) enableStorageModal();
  if ( canEdit.System ) enableServerModal();
  if ( canEdit.System ) enableDatasetModal();
  if ( canEdit.System ) enableModelModal();
  if ( canEdit.System ) enableClassModal();

  NewStorageBtn.prop('disabled', !canEdit.System);
  NewServerBtn.prop('disabled', !canEdit.System);
  NewDatasetBtn.prop('disabled', !canEdit.System);
  NewModelBtn.prop('disabled', !canEdit.System);
  NewClassBtn.prop('disabled', !canEdit.System);

  // Dataset filter functionality for AI Classes tab
  $j('#datasetFilter').change(function() {
    filterAiClassesByDataset($j(this).val());
  });

  $j('.bootstraptable').bootstrapTable({icons: icons}).show();

  // Menu items tab: sortable drag-and-drop and icon type toggle
  if ($j('#menuItemsBody').length) {
    $j('#menuItemsBody').sortable({
      disabled: true,
      axis: 'y',
      cursor: 'move',
      update: function() {
        $j('#menuItemsBody tr').each(function(index) {
          $j(this).find('.sortOrderInput').val((index + 1) * 10);
        });
      }
    });

    // Toggle icon name input visibility and placeholder based on icon type.
    // Delegated so dynamically added rows (Add new entry) are handled too.
    $j('#menuItemsBody').on('change', '.iconTypeSelect', function() {
      const id = $j(this).data('item-id');
      const type = $j(this).val();
      const nameInput = $j('#iconName-' + id);
      if (type === 'none') {
        nameInput.hide();
      } else {
        nameInput.show();
        if (type === 'image') {
          nameInput.attr('placeholder', 'graphics/menu/icon.png').css('width', '200px');
        } else {
          // An empty material icon saves as the entry's default, so hint and preview that
          nameInput.attr('placeholder', type === 'material' ? (nameInput.data('default-icon') || '') : '').css('width', '140px');
        }
      }
      updateMenuIconPreview($j(this).closest('tr'));
    });

    // Live-update the icon preview as the icon name is typed.
    $j('#menuItemsBody').on('input', '.iconNameInput', function() {
      updateMenuIconPreview($j(this).closest('tr'));
    });

    // Show the derived ?view= default in the Link placeholder of a new row
    // as its MenuKey is typed (matches the built-in ?view= rule).
    $j('#menuItemsBody').on('input', '.menuKeyInput', function() {
      const key = $j(this).val().trim();
      $j(this).closest('tr').find('.linkInput')
          .attr('placeholder', key === '' ? '?view=... or https://...' : '?view=' + key);
    });

    // Remove an unsaved new menu entry row.
    $j('#menuItemsBody').on('click', '.removeMenuItemBtn', function() {
      $j(this).closest('tr').remove();
    });

    // Delete a saved menu entry: confirm, then submit the form as a delete.
    $j('#menuItemsBody').on('click', '.deleteMenuItemBtn', function() {
      if (!confirm(menuItemStrings.confirmDelete)) return;
      const id = $j(this).data('id');
      const $form = $j(this).closest('form');
      $form.find('input[name="action"]').val('deletemenuitems');
      $j('<input>', {type: 'hidden', name: 'deleteIds[]', value: id}).appendTo($form);
      $form.submit();
    });
  }

  bindSkinCssSelector('#skin', '#css');
  bindSkinCssSelector('#ZM_SKIN_DEFAULT', '#ZM_CSS_DEFAULT');

  if ($j('#go2rtcPathNotice').length) {
    $j('#ZM_GO2RTC_PATH').on('input', updateGo2rtcPathNotice);
    updateGo2rtcPathNotice();
  }
}

// Browsers don't get the password in ZM_GO2RTC_PATH, so a go2rtc that asks for it and
// that they reach directly doesn't play. A URL on this page's own address is go2rtc behind
// the web server: the password belongs there (zmc uses it) and there is nothing to say.
function updateGo2rtcPathNotice() {
  const input = document.getElementById('ZM_GO2RTC_PATH');
  const notice = document.getElementById('go2rtcPathNotice');
  let direct = false;
  try {
    const url = go2rtcApiUrl(input.value.trim());
    direct = (url.username !== '' || url.password !== '') && url.origin !== window.location.origin;
  } catch {
    // Empty or not a URL.
  }
  notice.hidden = !direct;
}

function bindSkinCssSelector(skinSelector, cssSelector) {
  const $skinSelect = $j('select' + skinSelector);
  const $skinGroup = $j(skinSelector + '_group');
  const $cssSelect = $j('select' + cssSelector);
  const $cssGroup = $j(cssSelector + '_group');

  const hasSkin = $skinSelect.length > 0 || $skinGroup.length > 0;
  const hasCss = $cssSelect.length > 0 || $cssGroup.length > 0;
  if (!hasSkin || !hasCss) {
    return;
  }

  const cssMap = $skinSelect.length ? $skinSelect.data('css-map') : $skinGroup.data('css-map');
  if (!cssMap) {
    return;
  }

  function pickNextCss(availableStyles, previousCss) {
    if (availableStyles.includes(previousCss)) {
      return previousCss;
    }
    if (availableStyles.includes('base')) {
      return 'base';
    }
    return availableStyles.length > 0 ? availableStyles[0] : '';
  }

  function updateCssOptions(selectedSkin) {
    const availableStyles = cssMap[selectedSkin] || [];

    if ($cssSelect.length) {
      const previousCss = $cssSelect.val();
      const nextCss = pickNextCss(availableStyles, previousCss);
      $cssSelect.empty();
      availableStyles.forEach(function(style) {
        $cssSelect.append($j('<option></option>').val(style).text(style));
      });
      if (nextCss) {
        $cssSelect.val(nextCss);
      }
      applyChosen($cssSelect);
      return;
    }

    if ($cssGroup.length) {
      const previousCss = $cssGroup.find('input[type="radio"]:checked').val() || '';
      const nextCss = pickNextCss(availableStyles, previousCss);
      const isDisabled = String($cssGroup.data('disabled') || '') === '1';
      const fieldName = cssSelector.replace(/^#/, '');

      $cssGroup.empty();
      availableStyles.forEach(function(style) {
        const safeId = fieldName + '_' + style.replace(/[^a-zA-Z0-9]/g, '');
        const $label = $j('<label>', {class: 'font-weight-bold form-control-sm'});
        const $radio = $j('<input>', {
          type: 'radio',
          id: safeId,
          name: 'newConfig[' + fieldName + ']',
          value: style,
          checked: style === nextCss,
          disabled: isDisabled
        });
        $label.append($radio).append(document.createTextNode(' ' + style + '\n'));
        $cssGroup.append($label);
      });
    }
  }

  if ($skinSelect.length) {
    $skinSelect.on('change', function() {
      updateCssOptions($skinSelect.val());
    });
  } else {
    $skinGroup.on('change', 'input[type="radio"]', function() {
      updateCssOptions($j(this).val());
    });
  }
}

$j(document).ready(function() {
  initPage();
});
