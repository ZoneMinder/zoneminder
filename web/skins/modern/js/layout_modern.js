window.i18n = Object.assign(window.i18n || {}, (window.ZM_LAYOUT_CFG || {}).i18n || {});

(function($) {
  const origShow = $.fn.show;
  const origHide = $.fn.hide;
  $.fn.show = function(...args) {
    return origShow.apply(args.length ? this : this.removeClass('hidden-shift'), args);
  };
  $.fn.hide = function(...args) {
    return origHide.apply(args.length ? this : this.addClass('hidden-shift'), args);
  };
})(jQuery);

function applyProgressBar(el, percent) {
  if (!el) return;
  const clamped = Math.max(0, Math.min(100, Number(percent) || 0));
  el.style.width = `${clamped}%`;
  el.classList.remove("warn", "crit");
  if (clamped >= 85) el.classList.add("crit");
  else if (clamped >= 60) el.classList.add("warn");
}

function parseFirstFloat(text) {
  const match = String(text || "").match(/(\d+(?:[.,]\d+)?)/);
  return match ? parseFloat(match[1].replace(",", ".")) : null;
}

function syncHeaderStatsFromReload() {
  const reloadBox = document.getElementById("reload");
  if (!reloadBox) return;

  // 1. CPU and Load Average
  const cpuTextRaw = reloadBox.querySelector("#getCpuUsageHTML")?.textContent || "";
  const loadTextRaw = reloadBox.querySelector("#getSysLoadHTML")?.textContent || "";
  const cpuVal = parseFirstFloat(cpuTextRaw);
  const loadVal = parseFirstFloat(loadTextRaw);

  const cpuLabelEl = document.getElementById("statCpuText");
  if (cpuLabelEl) {
    const cpuPart = cpuVal !== null ? `CPU ${cpuVal.toFixed(0)}%` : "CPU —";
    const loadPart = loadVal !== null ? ` · ${loadVal.toFixed(2)}` : "";
    cpuLabelEl.textContent = cpuPart + loadPart;
  }
  applyProgressBar(document.getElementById("statCpuBar"), cpuVal);

  // 2. RAM and Swap
  const ramRaw = reloadBox.querySelector("#getRamHTML")?.textContent || "";
  const ramMatches = [...ramRaw.matchAll(/(\d+(?:[.,]\d+)?)\s*%/g)].map((matchItem) => parseFloat(matchItem[1].replace(",", ".")));
  const ramVal = ramMatches.length > 0 ? ramMatches[0] : null;
  const swapVal = ramMatches.length > 1 ? ramMatches[1] : null;

  const ramLabelEl = document.getElementById("statRamText");
  const swapLabelEl = document.getElementById("statSwapText");

  if (ramLabelEl) {
    ramLabelEl.textContent = ramVal !== null ? `RAM ${ramVal.toFixed(0)}%` : "RAM —";
  }
  applyProgressBar(document.getElementById("statRamBar"), ramVal);

  if (swapLabelEl) {
    swapLabelEl.textContent = swapVal !== null ? `· Swap ${swapVal.toFixed(0)}%` : "";
  }

  // 4. Database connections
  const dbRaw = reloadBox.querySelector("#getDbConHTML")?.textContent || "";
  const dbClean = dbRaw.replace("storage", "").trim();
  const dbEl = document.getElementById("statDbInfo");
  if (dbEl && dbClean) {
    dbEl.textContent = dbClean;
  }

  // 5. Active bandwidth profile
  const bwRaw = reloadBox.querySelector("#getBandwidthHTML > a")?.textContent || "";
  const bwLabel = bwRaw.replace("network_check", "").trim();
  const bwTextEl = document.getElementById("statBwText");
  if (bwTextEl && bwLabel) {
    bwTextEl.textContent = bwLabel;
  }

  // 6. ZoneMinder version
  const verRaw = reloadBox.querySelector("#getZMVersionHTML")?.textContent || "";
  const verClean = verRaw.trim();
  const verEl = document.getElementById("statVersionText");
  if (verEl && verClean) {
    verEl.textContent = verClean;
  }
}

function initLayoutChrome() {
  const sidebarEl = document.getElementById("sidebarMain");
  if (sidebarEl) {
    const savedMatch = document.cookie.match(/(?:^|;\s*)zmSidebarMainCollapse=(true|false)/);
    if (savedMatch) {
      sidebarEl.classList.toggle("collapsed", savedMatch[1] === "true");
    } else if (document.body.dataset.defaultCollapsed === "1") {
      sidebarEl.classList.add("collapsed");
    }

    const sidebarObserver = new MutationObserver(() => {
      const isCollapsed = sidebarEl.classList.contains("collapsed") ? "true" : "false";
      document.cookie = `zmSidebarMainCollapse=${isCollapsed}; path=/; max-age=31536000; SameSite=Lax`;
    });
    sidebarObserver.observe(sidebarEl, {attributes: true, attributeFilter: ["class"]});
  }

  const globalBackBtn = document.getElementById("btnBack");
  if (globalBackBtn) {
    globalBackBtn.disabled = !document.referrer.length;
    globalBackBtn.addEventListener("click", (evt) => {
      evt.preventDefault();
      window.history.back();
    });
  }
  const globalRefreshBtn = document.getElementById("btnRefreshNow");
  if (globalRefreshBtn) {
    globalRefreshBtn.addEventListener("click", (evt) => {
      if (evt.defaultPrevented) return;
      window.location.reload();
    });
  }
  syncHeaderStatsFromReload();

  const reloadBox = document.getElementById("reload");
  if (reloadBox) {
    const observer = new MutationObserver(syncHeaderStatsFromReload);
    observer.observe(reloadBox, {childList: true, subtree: true, characterData: true});
  }

  // Highlight selected bandwidth menu item immediately on click
  document.getElementById("statBwMenu")?.addEventListener("click", (event) => {
    const link = event.target.closest(".bwselect");
    if (!link) return;
    document.querySelectorAll("#statBwMenu .bwselect").forEach((el) => el.classList.remove("active"));
    link.classList.add("active");
    const bwTextEl = document.getElementById("statBwText");
    if (bwTextEl) bwTextEl.textContent = link.textContent.trim();
  });

  document.addEventListener("click", (event) => {
    const dismissBtn = event.target.closest("[data-dismiss='modal']");
    if (!dismissBtn || typeof bootstrap === "undefined") return;
    const modalEl = dismissBtn.closest(".modal");
    if (!modalEl) return;
    event.preventDefault();
    bootstrap.Modal.getOrCreateInstance(modalEl).hide();
  });
}

function zmConfirm(langKey, onConfirm, titleKey = "ConfirmDeleteTitle") {
  if (typeof bootstrap === "undefined") return;

  const showModal = (modalEl) => {
    const modalInstance = bootstrap.Modal.getOrCreateInstance(modalEl);

    modalEl.querySelectorAll('[data-dismiss="modal"]').forEach((closeBtn) => {
      closeBtn.setAttribute("data-bs-dismiss", "modal");
      if (closeBtn.classList.contains("close")) {
        closeBtn.classList.remove("close");
        closeBtn.classList.add("btn-close");
        closeBtn.innerHTML = "";
      }
    });

    const okBtn = document.getElementById("delConfirmBtn");
    if (okBtn) {
      okBtn.onclick = () => {
        modalInstance.hide();
        if (typeof onConfirm === "function") onConfirm();
      };
    }
    modalInstance.show();
  };

  const existingModal = document.getElementById("deleteConfirm");
  if (existingModal) {
    const bodyTextEl = existingModal.querySelector(".modal-body p");
    const titleEl = existingModal.querySelector(".modal-title");
    if (bodyTextEl && i18n[langKey]) bodyTextEl.textContent = i18n[langKey];
    if (titleEl && i18n[titleKey]) titleEl.textContent = i18n[titleKey];
    showModal(existingModal);
    return;
  }

  const baseUrl = (window.ZM_CONSOLE_CFG && window.ZM_CONSOLE_CFG.baseUrl) || "";
  const params = new URLSearchParams({
    view: "request",
    request: "modal",
    modal: "delconfirm",
    key: langKey,
    title: titleKey
  });

  fetch(`${baseUrl}/index.php?${params.toString()}`, {credentials: "include"})
      .then((res) => (res.ok ? res.json() : null))
      .then((data) => {
        if (!data || !data.html) return;
        document.body.insertAdjacentHTML("beforeend", data.html);
        const loadedModal = document.getElementById("deleteConfirm");
        if (loadedModal) showModal(loadedModal);
      })
      .catch((err) => {
        console.error("Failed to load confirmation modal:", err);
      });
};

function zmSetApiStatus(isOk, errMsg) {
  const badge = document.getElementById('apiStatus');
  if (!badge) return;
  const i18n = window.ZM_LAYOUT_CFG?.i18n || {};
  badge.className = 'badge rounded-pill ' + (isOk ? 'text-bg-success' : 'text-bg-danger');
  badge.textContent = isOk
    ? `${i18n.online || 'Online'} · ${new Date().toLocaleTimeString()}`
    : `${i18n.error || 'Error'}: ${errMsg || ''}`;
}

let zmStorageCache = null;
function zmGetApiUrl(endpoint) {
  const base = window.ZM_LAYOUT_CFG?.apiBase || '/zm/api';
  const url = base + endpoint;
  return (typeof zmAuth !== 'undefined' && zmAuth.appendTo) ? zmAuth.appendTo(url) : url;
}

function zmFormatBytes(bytes) {
  const units = ['B', 'KB', 'MB', 'GB', 'TB'];
  let val = Math.max(0, Number(bytes) || 0);
  let i = 0;
  while (val >= 1024 && i < units.length - 1) {
    val /= 1024; i++;
  }
  return `${val.toFixed(i >= 3 ? 2 : 0)} ${units[i]}`;
}

async function zmUpdateStorageStat() {
  if (!document.getElementById('statStorageText') && !document.getElementById('statStorageList')) return [];
  const res = await fetch(zmGetApiUrl('/storage.json'), {credentials: 'include', cache: 'no-store'}).catch(() => null);
  if (!res || !res.ok) return [];
  const data = await res.json();
  zmStorageCache = data.storage || [];
  const i18n = window.ZM_LAYOUT_CFG?.i18n || {};
  const items = zmStorageCache.map(({Storage: s}) => {
    const total = Number(s.DiskTotalSpace) || 0;
    const used = Number(s.DiskUsedSpace) || 0;
    const pct = total > 0 ? Math.min(100, Math.round((used / total) * 100)) : 0;
    const freeStr = total > 0 ? `${zmFormatBytes(Math.max(0, total - used))} ${i18n.free || 'free'}` : '';
    return {name: s.Name, pct, detail: freeStr ? `${pct}% (${freeStr})` : `${pct}%`};
  });
  const maxPct = items.length ? Math.max(...items.map((x) => x.pct)) : null;
  const summaryEl = document.getElementById('statStorageText');
  if (summaryEl) {
    summaryEl.textContent = maxPct !== null ? `${i18n.storage || 'Storage'} ${maxPct}%` : `${i18n.storage || 'Storage'} —`;
  }
  applyProgressBar(document.getElementById('statStorageBar'), maxPct);
  const listEl = document.getElementById('statStorageList');
  if (listEl) {
    listEl.innerHTML = items.length ? items.map((item) => `
      <div class="zm-storage-row">
        <div class="zm-storage-meta"><span>${typeof escapeHTML === "function" ? escapeHTML(item.name) : String(item.name || "").replace(/[&<>"']/g, (ch) => ({"&": "&amp;", "<": "&lt;", ">": "&gt;", "\"": "&quot;", "'": "&#39;"}[ch]))}</span><span class="text-secondary font-monospace">${item.detail}</span></div>
        <div class="zm-storage-track"><span class="zm-stat-fill ${item.pct >= 85 ? 'crit' : (item.pct >= 60 ? 'warn' : '')}" style="width:${item.pct}%"></span></div>
      </div>`).join('') : '—';
  }
  return zmStorageCache || [];
}

const zmMobileMedia = window.matchMedia('(max-width: 767.98px)');
function zmGetTabulatorHeight() {
  const isStickyLayout = document.body.classList.contains('sticky');
  return isStickyLayout && !zmMobileMedia.matches ? '100%' : false;
}

function zmBindTabulatorResponsive(tabulatorInstance) {
  if (!tabulatorInstance) return;
  zmMobileMedia.addEventListener('change', (mediaEvent) => {
    const isStickyLayout = document.body.classList.contains('sticky');
    if (isStickyLayout) {
      tabulatorInstance.setHeight(mediaEvent.matches ? false : '100%');
    }
    if (mediaEvent.matches) {
      tabulatorInstance.getColumns().forEach((column) => {
        column.getElement().style.width = '';
      });
    }
    requestAnimationFrame(() => tabulatorInstance.redraw(true));
  });
}

// Apply Bootstrap button classes to unclassed buttons inside dynamically loaded modals
document.addEventListener('show.bs.modal', (event) => {
  const buttons = event.target.querySelectorAll('button:not(.btn):not(.btn-close)');
  buttons.forEach((btn) => {
    btn.classList.add('btn', btn.type === 'submit' ? 'btn-primary' : 'btn-outline-secondary');
  });
});

function initNonConsoleStatsSync() {
  // Sync header status and storage stats on non-console pages via global status AJAX responses
  if (document.body.classList.contains('console-page')) return;
  if (!document.getElementById('zmStatsBar')) return;
  const checkStatus = () => {
    const isRunning = document.getElementById('stateModalBtn')?.textContent.trim() !== 'Stopped';
    zmSetApiStatus(isRunning, 'Stopped');
  };
  checkStatus();
  $j(document).ajaxComplete((e, xhr, s) => {
    if (s.url?.includes('request=status')) checkStatus();
  });
  zmUpdateStorageStat();
}


const zmFilterStorage = {
  save(storageKey, containerSelector = '#filterCanvas') {
    const containerEl = document.querySelector(containerSelector);
    if (!containerEl) return;

    const payload = {};
    containerEl.querySelectorAll('select[id], input[id], textarea[id]').forEach((fieldEl) => {
      if (fieldEl.closest('.zm-ms-menu')) return;
      if (fieldEl.tagName === 'SELECT' && fieldEl.multiple) {
        const selectedVals = Array.from(fieldEl.selectedOptions)
            .map((optEl) => optEl.value)
            .filter(Boolean);
        if (selectedVals.length) payload[fieldEl.id] = selectedVals;
      } else {
        const rawVal = String(fieldEl.value || '').trim();
        if (rawVal) payload[fieldEl.id] = rawVal;
      }
    });

    try {
      if (Object.keys(payload).length) {
        localStorage.setItem(storageKey, JSON.stringify(payload));
      } else {
        localStorage.removeItem(storageKey);
      }
    } catch {
      // Ignore storage permission/access errors
    }
  },

  restore(storageKey, containerSelector = '#filterCanvas', toggleGuardFn = null) {
    const containerEl = document.querySelector(containerSelector);
    if (!containerEl) return false;

    try {
      const rawJson = localStorage.getItem(storageKey);
      if (!rawJson) return false;
      const savedData = JSON.parse(rawJson);
      if (!savedData || typeof savedData !== 'object') return false;

      if (typeof toggleGuardFn === 'function') toggleGuardFn(true);
      Object.entries(savedData).forEach(([fieldId, savedVal]) => {
        const fieldEl = document.getElementById(fieldId);
        if (!fieldEl || savedVal === undefined || savedVal === null) return;

        if (fieldEl.tagName === 'SELECT' && fieldEl.multiple && Array.isArray(savedVal)) {
          const valSet = new Set(savedVal.map(String));
          Array.from(fieldEl.options).forEach((optEl) => {
            optEl.selected = valSet.has(optEl.value);
          });
          fieldEl.dispatchEvent(new Event('change', {bubbles: true}));
        } else {
          fieldEl.value = String(savedVal);
        }
      });
      if (typeof toggleGuardFn === 'function') toggleGuardFn(false);
      return true;
    } catch {
      if (typeof toggleGuardFn === 'function') toggleGuardFn(false);
      return false;
    }
  },

  clear(storageKey) {
    try {
      localStorage.removeItem(storageKey);
    } catch {
      // Ignore storage permission/access errors
    }
  }
};

function zmGetFieldLabel(fieldEl, fallbackText = '') {
  if (!fieldEl) return fallbackText;
  if (fieldEl.labels && fieldEl.labels.length) {
    return fieldEl.labels[0].textContent.trim();
  }
  const directPrev = fieldEl.previousElementSibling;
  if (directPrev && directPrev.tagName === 'LABEL') {
    return directPrev.textContent.trim();
  }
  const groupWrap = fieldEl.closest('.input-group');
  const groupPrev = groupWrap ? groupWrap.previousElementSibling : null;
  if (groupPrev && groupPrev.tagName === 'LABEL') {
    return groupPrev.textContent.trim();
  }
  const termWrap = fieldEl.closest('.term');
  const termLabel = termWrap ? termWrap.querySelector(':scope > label') : null;
  if (termLabel) {
    return termLabel.textContent.trim();
  }
  return fallbackText;
};

// Parse shared ZoneMinder filter cookie (JSON array or comma-separated scalars)
function zmGetSharedFilterValues(cookieName) {
  const rawVal = typeof getCookie === 'function' ? getCookie(cookieName) : '';
  if (!rawVal) return [];
  try {
    const parsed = JSON.parse(rawVal);
    return Array.isArray(parsed) ? parsed.map(String) : [String(parsed)];
  } catch {
    return String(rawVal).split(',').map((item) => item.trim()).filter(Boolean);
  }
}

// Apply shared Group/Monitor cookies onto form multi-selects so pages stay in sync
function zmSyncSharedMultiSelect(selectId, cookieName) {
  const selectEl = document.getElementById(selectId);
  if (!selectEl) return;
  const valSet = new Set(zmGetSharedFilterValues(cookieName));
  Array.from(selectEl.options).forEach((optEl) => {
    optEl.selected = valSet.has(optEl.value);
  });
  selectEl.dispatchEvent(new Event('change', {bubbles: true}));
}


// Automatically sync #filterCount badge from active controls inside #filterCanvas
function zmUpdateFilterBadge(containerSelector = '#filterCanvas', badgeId = 'filterCount') {
  const containerEl = document.querySelector(containerSelector);
  const badgeEl = document.getElementById(badgeId);
  if (!containerEl || !badgeEl) return;

  let activeCount = 0;
  containerEl.querySelectorAll('select, input:not([type="hidden"]), textarea').forEach((fieldEl) => {
    if (fieldEl.closest('.zm-ms-menu')) return;
    if (fieldEl.tagName === 'SELECT' && fieldEl.multiple) {
      const hasSelected = Array.from(fieldEl.selectedOptions).some((optEl) => optEl.value !== '');
      if (hasSelected) activeCount++;
    } else if (String(fieldEl.value || '').trim() !== '') {
      activeCount++;
    }
  });

  badgeEl.textContent = String(activeCount);
}

// Render active filter tokens with remove buttons for pages using standard #filterCanvas forms
function zmRenderGenericFilterTokens(containerSelector = '#filterCanvas', stripId = 'tokenStrip') {
  const containerEl = document.querySelector(containerSelector);
  const stripEl = document.getElementById(stripId);
  if (!containerEl || !stripEl) return;

  const activeFields = [];
  containerEl.querySelectorAll('select, input:not([type="hidden"]), textarea').forEach((fieldEl) => {
    if (fieldEl.closest('.zm-ms-menu')) return;
    if (fieldEl.tagName === 'SELECT' && fieldEl.multiple) {
      const selectedLabels = Array.from(fieldEl.selectedOptions)
          .filter((optEl) => optEl.value !== '')
          .map((optEl) => optEl.textContent.trim());
      if (selectedLabels.length) {
        activeFields.push({fieldEl, label: zmGetFieldLabel(fieldEl, fieldEl.name), valueText: selectedLabels.join(', ')});
      }
    } else if (fieldEl.tagName === 'SELECT') {
      const selectedOpt = fieldEl.selectedOptions[0];
      if (selectedOpt && selectedOpt.value !== '') {
        activeFields.push({fieldEl, label: zmGetFieldLabel(fieldEl, fieldEl.name), valueText: selectedOpt.textContent.trim()});
      }
    } else {
      const rawVal = String(fieldEl.value || '').trim();
      if (rawVal !== '') {
        activeFields.push({fieldEl, label: zmGetFieldLabel(fieldEl, fieldEl.name), valueText: rawVal.replace('T', ' ')});
      }
    }
  });

  stripEl.innerHTML = '';
  if (!activeFields.length) {
    const emptyEl = document.createElement('span');
    emptyEl.className = 'text-secondary small';
    emptyEl.textContent = stripEl.dataset.emptyText || '';
    stripEl.appendChild(emptyEl);
    return;
  }

  activeFields.forEach(({fieldEl, label, valueText}) => {
    const tokenEl = document.createElement('span');
    tokenEl.className = 'zm-token d-inline-flex align-items-center gap-1';

    const textWrap = document.createElement('span');
    textWrap.textContent = `${label}: `;
    const boldVal = document.createElement('b');
    boldVal.textContent = valueText;
    textWrap.appendChild(boldVal);

    const removeBtn = document.createElement('button');
    removeBtn.type = 'button';
    removeBtn.className = 'btn-close btn-close-white';
    removeBtn.style.fontSize = '9px';
    removeBtn.addEventListener('click', () => {
      if (fieldEl.tagName === 'SELECT' && fieldEl.multiple) {
        Array.from(fieldEl.options).forEach((optEl) => {
          optEl.selected = false;
        });
      } else {
        fieldEl.value = '';
      }
      fieldEl.dispatchEvent(new Event('change', {bubbles: true}));
      if (typeof monitorFilterOnChange === 'function') {
        monitorFilterOnChange(fieldEl);
      } else if (fieldEl.form) {
        fieldEl.form.submit();
      }
    });

    tokenEl.append(textWrap, removeBtn);
    stripEl.appendChild(tokenEl);
  });
}

function initGenericFilterCanvas() {
  const filterCanvasEl = document.getElementById('filterCanvas');
  if (!filterCanvasEl) return;

  const isCustomTablePage = Boolean(document.getElementById('monitorsTable') || document.getElementById('eventsTable'));
  const syncGenericUi = () => {
    zmUpdateFilterBadge();
    if (!isCustomTablePage) {
      zmRenderGenericFilterTokens();
    }
  };

  syncGenericUi();
  filterCanvasEl.addEventListener('change', syncGenericUi);
  filterCanvasEl.addEventListener('input', syncGenericUi);

  if (!isCustomTablePage) {
    const submitGenericForm = () => {
      const formEl = filterCanvasEl.querySelector('form');
      if (typeof monitorFilterOnChange === 'function') {
        monitorFilterOnChange(formEl?.elements?.[0] || null);
      } else if (formEl) {
        formEl.submit();
      }
    };

    const resetBtn = filterCanvasEl.querySelector('[id^="reset"][id$="FiltersBtn"]');
    if (resetBtn) {
      resetBtn.addEventListener('click', () => {
        filterCanvasEl.querySelectorAll('select, input:not([type="hidden"]), textarea').forEach((fieldEl) => {
          if (fieldEl.closest('.zm-ms-menu')) return;
          if (fieldEl.tagName === 'SELECT' && fieldEl.multiple) {
            Array.from(fieldEl.options).forEach((optEl) => {
              optEl.selected = false;
            });
          } else if (fieldEl.type === 'checkbox' || fieldEl.type === 'radio') {
            fieldEl.checked = false;
          } else {
            fieldEl.value = '';
          }
          const savedOnChange = fieldEl.onchange;
          fieldEl.onchange = null;
          fieldEl.dispatchEvent(new Event('change'));
          fieldEl.onchange = savedOnChange;
        });
        syncGenericUi();
        submitGenericForm();
      });
    }

    const applyBtn = filterCanvasEl.querySelector('[id^="apply"][id$="FiltersBtn"]');
    if (applyBtn) {
      applyBtn.addEventListener('click', submitGenericForm);
    }
  }
}

// Unified Tabulator row selection: toggle row only when clicking empty row area
// or the rowSelection checkbox, ignoring links, buttons, badges, and inputs
function zmBindTabulatorRowSelection(tableInstance) {
  if (!tableInstance) return;
  tableInstance.on('rowClick', (event, rowComponent) => {
    const targetEl = event.target;
    if (!targetEl) return;
    if (targetEl.closest('a, button, input, select, textarea, label, [role="button"], .zm-no-row-select')) {
      return;
    }
    rowComponent.toggleSelect();
  });
}


// Shared event row formatters for Tabulator tables (Events, Watch, etc.)
function zmGetEventCauseMeta(causeText) {
  const text = String(causeText || '');
  if (/Alarm|Forced/.test(text)) {
    return {className: 'is-alarm', icon: 'warning_amber'};
  }
  if (/Motion|ONVIF/.test(text)) {
    return {className: 'is-motion', icon: 'directions_run'};
  }
  if (/Continuous/.test(text)) {
    return {className: 'is-continuous', icon: 'all_inclusive'};
  }
  return {className: 'is-neutral', icon: 'fiber_manual_record'};
}

function zmFormatEventCauseHtml(causeText, notesText, eventId, labels = {}) {
  const esc = typeof escapeHTML === 'function'
    ? escapeHTML
    : (val) => String(val ?? '').replace(/[&<>"']/g, (ch) => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[ch]));

  const causeStr = String(causeText || '');
  const notesStr = String(notesText || '');
  const causeMeta = zmGetEventCauseMeta(causeStr);
  const causeLabel = labels.cause || 'Cause';
  const notesLabel = labels.notes || 'Notes';

  let noteMarkup = '';
  if (notesStr.includes('detected:')) {
    noteMarkup = `<div class="zm-cause-note" title="${esc(notesLabel)}"><i class="material-icons">smart_toy</i><a href="#" class="objDetectLink zm-ev-note-link" data-eid="${Number(eventId)}">${esc(notesStr)}</a></div>`;
  } else if (notesStr && notesStr !== 'Forced Web: ') {
    const noteItems = notesStr.split(', ').map((part) => `<div class="zm-ev-note-item">${esc(part)}</div>`).join('');
    noteMarkup = `<div class="zm-cause-note" title="${esc(notesStr)}"><i class="material-icons">subdirectory_arrow_right</i><div class="zm-ev-note-list">${noteItems}</div></div>`;
  }

  return `<div class="zm-ev-stack"><div class="zm-cause-main ${causeMeta.className}" title="${esc(causeLabel)}"><i class="material-icons">${causeMeta.icon}</i><span>${esc(causeStr)}</span></div>${noteMarkup}</div>`;
}

function zmFormatEventStatsHtml(rowData, labels = {}) {
  const esc = typeof escapeHTML === 'function'
    ? escapeHTML
    : (val) => String(val ?? '').replace(/[&<>"']/g, (ch) => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[ch]));

  const eventId = Number(rowData.Id);
  return `<div class="zm-stat-stack">`
    + `<a href="?view=frames&eid=${eventId}" class="zm-stat-row"><span class="zm-stat-name">${esc(labels.frames || 'Frames')}</span><span class="zm-stat-val">${rowData.Frames ?? 0}</span></a>`
    + `<a href="?view=frames&eid=${eventId}&type=Alarm" class="zm-stat-row zm-stat-alarm"><span class="zm-stat-name">${esc(labels.alarm || 'Alarm')}</span><span class="zm-stat-val">${rowData.AlarmFrames ?? 0}</span></a>`
    + `<a href="?view=frame&eid=${eventId}&fid=0" class="zm-stat-row zm-stat-score"><span class="zm-stat-name">${esc(labels.score || 'Score')}</span><span class="zm-stat-val">${rowData.MaxScore ?? 0}</span></a>`
    + `</div>`;
}


// Shared date-range presets and clear-input controls for filter drawers
function zmApplyDatePreset(presetKey, fromId = 'fEventFrom', toId = 'fEventTo') {
  const nowDate = new Date();
  const startDate = new Date(nowDate.getTime());
  const key = String(presetKey || '').replace('_', '');
  if (key === '1h') startDate.setHours(startDate.getHours() - 1);
  else if (key === 'today') startDate.setHours(0, 0, 0, 0);
  else if (key === '24h') startDate.setDate(startDate.getDate() - 1);
  else if (key === '7d') startDate.setDate(startDate.getDate() - 7);

  const pad = (n) => String(n).padStart(2, '0');
  const toIso = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;

  const fromEl = document.getElementById(fromId);
  const toEl = document.getElementById(toId);
  if (fromEl) fromEl.value = toIso(startDate);
  if (toEl) toEl.value = '';
}

function zmBindDateRangeControls(onUpdate, fromId = 'fEventFrom', toId = 'fEventTo') {
  document.querySelectorAll('[data-clear-input]').forEach((btnEl) => {
    btnEl.addEventListener('click', () => {
      const targetInput = document.getElementById(btnEl.dataset.clearInput);
      if (targetInput) targetInput.value = '';
      if (typeof onUpdate === 'function') onUpdate();
    });
  });

  document.querySelectorAll('[data-date-preset]').forEach((btnEl) => {
    btnEl.addEventListener('click', () => {
      zmApplyDatePreset(btnEl.dataset.datePreset, fromId, toId);
      if (typeof onUpdate === 'function') onUpdate();
    });
  });
}

function zmFormatDuration(rawSeconds) {
  const totalSec = Number(rawSeconds);
  if (!Number.isFinite(totalSec) || totalSec < 0) return String(rawSeconds || '');
  const locale = (document.documentElement && document.documentElement.lang) || navigator.language || 'en';
  const i18nMap = window.i18n || {};
  const formatUnit = (val, unit, maxFrac) => {
    try {
      return new Intl.NumberFormat(locale, {
        style: 'unit',
        unit: unit,
        unitDisplay: 'narrow',
        maximumFractionDigits: maxFrac,
      }).format(val);
    } catch {
      const label = i18nMap[unit] || unit;
      return `${val} ${label}`;
    }
  };

  if (totalSec < 60) {
    return formatUnit(Number(totalSec.toFixed(1)), 'second', 1);
  }

  let rem = Math.round(totalSec);
  const units = [
    ['year', 31536000],
    ['month', 2592000],
    ['day', 86400],
    ['hour', 3600],
    ['minute', 60],
    ['second', 1],
  ];
  const parts = [];
  for (const [unitName, unitSec] of units) {
    if (rem >= unitSec) {
      const count = Math.floor(rem / unitSec);
      rem %= unitSec;
      parts.push(formatUnit(count, unitName, 0));
      if (parts.length >= 3) break;
    }
  }
  return parts.length ? parts.join(' ') : formatUnit(0, 'second', 0);
}

function initPageGlobalModern() {
  initLayoutChrome();
  initNonConsoleStatsSync();
  initGenericFilterCanvas();
}

document.addEventListener('DOMContentLoaded', initPageGlobalModern);

const zmScrollRestoreTimers = new WeakMap();

function zmSuppressScrollbarDuringResize(tabulatorInstance, delayMs = 180) {
  const holder = tabulatorInstance?.element?.querySelector('.tabulator-tableholder');
  if (!holder) return;
  if (!holder.classList.contains('zm-resizing-hide-scroll') && holder.dataset.hadScrollbar === '1') {
    return;
  }
  holder.classList.add('zm-resizing-hide-scroll');
  const prevTimer = zmScrollRestoreTimers.get(holder);
  if (prevTimer) clearTimeout(prevTimer);
  const nextTimer = setTimeout(() => {
    requestAnimationFrame(() => {
      holder.classList.remove('zm-resizing-hide-scroll');
      holder.dataset.hadScrollbar = holder.scrollWidth > holder.clientWidth + 1 ? '1' : '0';
      zmScrollRestoreTimers.delete(holder);
    });
  }, delayMs);
  zmScrollRestoreTimers.set(holder, nextTimer);
}

function zmBindTabulatorResize(tabulatorInstance, onResize = null) {
  const tableEl = tabulatorInstance?.element;
  if (!tableEl) return;

  const syncScrollbarState = () => {
    const holder = tableEl.querySelector('.tabulator-tableholder');
    if (holder && !holder.classList.contains('zm-resizing-hide-scroll')) {
      holder.dataset.hadScrollbar = holder.scrollWidth > holder.clientWidth + 1 ? '1' : '0';
    }
  };

  const applyResize = typeof onResize === 'function'
    ? () => onResize(tabulatorInstance)
    : () => tabulatorInstance.redraw();

  tabulatorInstance.on('renderComplete', syncScrollbarState);

  const mainSidebar = document.getElementById('sidebarMain');
  if (window.ResizeObserver) {
    let lastWidth = 0;
    let rafId = null;
    new ResizeObserver(([entry]) => {
      if (mainSidebar && mainSidebar.dataset.zmTransitioning === '1') return;
      const width = Math.round(entry.contentRect.width);
      if (!width || width === lastWidth) return;
      const isShrinking = lastWidth > 0 && width < lastWidth;
      lastWidth = width;
      if (isShrinking) zmSuppressScrollbarDuringResize(tabulatorInstance);
      if (typeof onResize === 'function') applyResize();
      cancelAnimationFrame(rafId);
      rafId = requestAnimationFrame(() => {
        if (mainSidebar && mainSidebar.dataset.zmTransitioning === '1') return;
        if (isShrinking) zmSuppressScrollbarDuringResize(tabulatorInstance);
        applyResize();
        syncScrollbarState();
      });
    }).observe(tableEl);
  }

  if (mainSidebar) {
    mainSidebar.addEventListener('transitionstart', (evt) => {
      if (evt.target === mainSidebar && evt.propertyName === 'width') {
        mainSidebar.dataset.zmTransitioning = '1';
        zmSuppressScrollbarDuringResize(tabulatorInstance);
      }
    });
    mainSidebar.addEventListener('transitionend', (evt) => {
      if (evt.target === mainSidebar && evt.propertyName === 'width') {
        delete mainSidebar.dataset.zmTransitioning;
        zmSuppressScrollbarDuringResize(tabulatorInstance);
        applyResize();
        syncScrollbarState();
      }
    });
  }
}

window.zmSuppressScrollbarDuringResize = zmSuppressScrollbarDuringResize;
window.zmBindTabulatorResize = zmBindTabulatorResize;
