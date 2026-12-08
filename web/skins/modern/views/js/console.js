const CFG = window.ZM_CONSOLE_CFG || {};
const MEDIA_MAP = window.ZM_MEDIA_MAP || {};
const BASE_URL = (CFG.baseUrl || "/zm").replace(/\/+$/, "");
const CAN_EDIT = Boolean(CFG.canEdit);
const CAN_CREATE = Boolean(CFG.canCreate);
const CAN_VIEW_EVENTS = Boolean(CFG.canViewEvents);
const SHOW_THUMBS = Boolean(CFG.listThumbs);
const THUMB_WIDTH = Number(CFG.listThumbWidth) || 160;
const THUMB_HEIGHT = Number(CFG.listThumbHeight) || 0;
const SHOW_ID = Boolean(CFG.showId);
const SHOW_EVENT_DISK_SPACE = CFG.showEventDiskSpace !== false;
const EVENTS_VIEW = CFG.eventsView || "events";
const REFRESH_TIMEOUT = Number(CFG.refreshTimeout) || 10000;
let refreshTimerId = null;

window.i18n = Object.assign(window.i18n || {}, CFG.i18n || {});

let table = null;
let activeFilters = {};
let isProgrammaticFilterReset = false;

const MODE_PRESETS = {
  Modect: {label: `Modect (${i18n.fnModect})`, Capturing: "Always", Analysing: "Always", Recording: "OnMotion"},
  Mocord: {label: `Mocord (${i18n.fnMocord})`, Capturing: "Always", Analysing: "Always", Recording: "Always"},
  Record: {label: `Record (${i18n.fnRecord})`, Capturing: "Always", Analysing: "None", Recording: "Always"},
  Monitor: {label: `Monitor (${i18n.fnMonitor})`, Capturing: "Always", Analysing: "None", Recording: "None"},
  Nodect: {label: `Nodect (${i18n.fnNodect})`, Capturing: "Always", Analysing: "None", Recording: "OnMotion"},
  None: {label: `None (${i18n.fnNone})`, Capturing: "None", Analysing: "None", Recording: "None"}
};

function detectMode(mon) {
  if (mon.Capturing === "None") return "None";
  if (mon.Analysing === "Always" && mon.Recording === "OnMotion") return "Modect";
  if (mon.Analysing === "Always" && mon.Recording === "Always") return "Mocord";
  if (mon.Analysing === "None"   && mon.Recording === "Always") return "Record";
  if (mon.Analysing === "None"   && mon.Recording === "OnMotion") return "Nodect";
  return "Monitor";
}

async function saveMonitorMode(monitorId, modeKey) {
  if (!CAN_EDIT) return;
  const preset = MODE_PRESETS[modeKey];
  if (!preset) return;
  const body = new URLSearchParams({
    "Monitor[Capturing]": preset.Capturing,
    "Monitor[Analysing]": preset.Analysing,
    "Monitor[Recording]": preset.Recording
  });
  await fetch(zmGetApiUrl(`/monitors/${monitorId}.json`), {method: "POST", body, credentials: "include"});
}

function updateReorderLockState() {
  const tableEl = document.getElementById("monitorsTable");
  if (!tableEl || !table) return;
  const hasFilters = table.getFilters().length > 0;
  const sorters = table.getSorters();
  const isCustomSorted = sorters.length > 0 && sorters[0].field !== "sequence";
  tableEl.classList.toggle("zm-reorder-locked", !CAN_EDIT || hasFilters || isCustomSorted);
}

async function persistRowSequence() {
  if (!CAN_EDIT || !table) return;

  const updates = [];
  const rowPatches = [];

  table.getRows().forEach((rowComponent, index) => {
    const newSeq = index + 1;
    const rowData = rowComponent.getData();
    if (rowData.sequence !== newSeq) {
      rowPatches.push({id: rowData.id, sequence: newSeq});
      const body = new URLSearchParams({"Monitor[Sequence]": String(newSeq)});
      updates.push(fetch(zmGetApiUrl(`/monitors/${rowData.id}.json`), {
        method: "POST",
        body,
        credentials: "include"
      }));
    }
  });

  if (!updates.length) return;

  await table.updateData(rowPatches);
  await Promise.all(updates);
}

function formatEventLink(monitorId, count, diskStr, label, extraTerm, isHot = false, extraCls = "", customInner = "") {
  const clsList = ["zm-ev-pill", isHot ? "hot" : "", extraCls].filter(Boolean).join(" ");
  const inner = customInner || `${label}: <b>${count}</b> (${diskStr})`;
  if (!CAN_VIEW_EVENTS) return `<span class="${clsList}">${inner}</span>`;

  const firstIdx = 0;
  const secondIdx = 1;
  const params = new URLSearchParams({
    view: EVENTS_VIEW,
    page: "1"
  });
  params.set(`filter[Query][terms][${firstIdx}][attr]`, "Monitor");
  params.set(`filter[Query][terms][${firstIdx}][op]`, "=");
  params.set(`filter[Query][terms][${firstIdx}][val]`, String(monitorId));

  if (extraTerm) {
    params.set(`filter[Query][terms][${secondIdx}][cnj]`, "and");
    params.set(`filter[Query][terms][${secondIdx}][attr]`, extraTerm.attr);
    params.set(`filter[Query][terms][${secondIdx}][op]`, extraTerm.op);
    params.set(`filter[Query][terms][${secondIdx}][val]`, String(extraTerm.val));
  }

  return `<a class="${clsList} text-decoration-none ${extraCls ? "" : "text-reset"}" href="?${params.toString()}">${inner}</a>`;
}

function initTable() {
  const disabledAttr = CAN_EDIT ? "" : "disabled";
  const addBtn = document.getElementById("btnAddMonitor");
  if (addBtn && !CAN_CREATE) addBtn.disabled = true;

  const isStickyLayout = document.body.classList.contains("sticky");
  const mobileMedia = window.matchMedia("(max-width: 767.98px)");

  const monitorsTableEl = document.getElementById("monitorsTable");
  if (monitorsTableEl) {
    monitorsTableEl.style.setProperty("--zm-list-thumb-width", `${THUMB_WIDTH}px`);
    if (THUMB_HEIGHT > 0) {
      monitorsTableEl.style.setProperty("--zm-list-thumb-height", `${THUMB_HEIGHT}px`);
    }
  }
  table = new Tabulator("#monitorsTable", {
    height: zmGetTabulatorHeight(),
    layout: "fitData",
    // IMPORTANT: Keep autoResize disabled. Enabling autoResize: true causes severe regressions:
    // 1. Triggers expensive synchronous redraws on vertical height changes (e.g., KPI cards collapse
    //    or bulk dock toggle), freezing the UI during CSS transitions.
    // 2. Fires on every animation frame during window resizing, causing layout thrashing and
    //    flickering of live MJPEG/WebRTC monitor thumbnails.
    // 3. Conflicts with our debounced width-only ResizeObserver and mobile breakpoint switching.
    autoResize: false,
    renderVertical: 'basic',
    columnDefaults: {
      resizable: false,
    },
    selectableRows: 'highlight',
    movableRows: CAN_EDIT,
    pagination: true,
    paginationSize: 10,
    paginationSizeSelector: [5, 10, 25, 50, 100, 200, 500, 1000, true],
    langs: {
      default: {
        data: {
          loading: i18n.loading || "Loading...",
          error: i18n.error || "Error",
        },
        pagination: {
          page_size: i18n.pageSize,
          first: "«",
          first_title: i18n.firstPage,
          last: "»",
          last_title: i18n.lastPage,
          prev: "‹",
          prev_title: i18n.prevPage,
          next: "›",
          next_title: i18n.nextPage,
          all: i18n.all,
        },
      },
    },
    initialSort: [{column: "sequence", dir: "asc"}],
    placeholder: i18n.noData,
    columns: [
      {field: "sequence", visible: false, sorter: "number"},
      {rowHandle: true, formatter: () => `<span class="material-icons zm-row-handle text-secondary">drag_indicator</span>`, headerSort: false, width: 34, hozAlign: "center"},
      {formatter: "rowSelection", titleFormatter: "rowSelection", hozAlign: "center", headerSort: false, width: 36},
      {title: "ID", field: "id", minWidth: 50, maxWidth: 150, visible: CFG.showId !== false, hozAlign: "center", formatter: (cell) => `<span class="text-secondary font-monospace">#${cell.getValue()}</span>`},
      {title: i18n.colMonitor, field: "name", minWidth: SHOW_THUMBS ? THUMB_WIDTH + 180 : 220, maxWidth: SHOW_THUMBS ? THUMB_WIDTH + 340 : 400, formatter: (cell) => {
        const row = cell.getRow().getData();
        const media = MEDIA_MAP[row.id];
        let thumb = "";
        if (SHOW_THUMBS && media && row.zmc !== "off") {
          let streamType = "";
          if (media.go2rtc) streamType = "go2rtc";
          else if (media.rtsp2web) streamType = "rtsp2web";
          else if (media.streamSrc) streamType = "mjpeg";

          const attrs = [
            `src="${escapeHTML(media.stillSrc)}"`,
            `loading="lazy"`,
            `data-monitor-id="${row.id}"`,
            `data-monitor-width="${row.width || 0}"`,
            streamType ? `data-stream-type="${streamType}"` : "",
            media.go2rtc ? `data-go2rtc-src="${escapeHTML(media.go2rtc)}"` : "",
            media.rtsp2web ? `data-rtsp2web-src="${escapeHTML(media.rtsp2web)}"` : "",
            media.streamSrc ? `stream_src="${escapeHTML(media.streamSrc)}"` : "",
            media.videoSrc ? `video_src="${escapeHTML(media.videoSrc)}"` : ""
          ].filter(Boolean).join(" ");

          thumb = `<a href="?view=watch&mid=${row.id}" class="zm-thumb-wrap flex-shrink-0"><img ${attrs}></a>`;
        } else if (SHOW_THUMBS) {
          thumb = `<a href="?view=watch&mid=${row.id}" class="zm-thumb-wrap zm-thumb-placeholder flex-shrink-0" title="${escapeHTML(i18n.statusDisabled || 'OFF')}"><i class="material-icons">videocam_off</i><span>OFF</span></a>`;
        }
        const idTag = SHOW_ID ? `<span class="badge bg-secondary-subtle text-secondary-emphasis">#${row.id}</span> ` : "";
        const hostRow = row.displaySource
          ? `<div class="small font-monospace"><a href="?view=monitor&mid=${row.id}" class="text-info text-decoration-none">${escapeHTML(row.displaySource)}</a></div>`
          : "";
        return `<div class="d-flex align-items-center gap-2 zm-monitor-cell">${thumb}<div class="min-w-0 zm-monitor-meta"><a href="?view=watch&mid=${row.id}" class="fw-semibold text-decoration-none text-reset d-block zm-monitor-title">${idTag}${escapeHTML(row.name)}</a><div class="text-secondary small font-monospace">${escapeHTML(row.group)} · ${escapeHTML(row.server)}</div>${hostRow}</div></div>`;
      }},
      {title: i18n.colProcesses, field: "zmc", formatter: (cell) => {
        const row = cell.getRow().getData();
        const clsZmc = row.zmc === "ok" ? "text-bg-success" : (row.zmc === "err" ? "text-bg-danger" : "text-bg-secondary");
        const clsZma = row.zma === "ok" ? "text-bg-success" : "text-bg-secondary";
        return `<div class="d-flex gap-1" title="${escapeHTML(row.statusReason)}"><span class="badge ${clsZmc} font-monospace">zmc:${row.zmc.toUpperCase()}</span><span class="badge ${clsZma} font-monospace">zma:${row.zma.toUpperCase()}</span></div>`;
      }},
      {title: i18n.colFunction, field: "mode", minWidth: 150, headerSort: false, formatter: (cell) => {
        const row = cell.getRow().getData();
        const opts = Object.entries(MODE_PRESETS).map(([key, cfg]) => `<option value="${key}" ${row.mode === key ? "selected" : ""}>${cfg.label}</option>`).join("");
        const firstLine = row.onvifListener
          ? `Use ONVIF '${escapeHTML(row.onvifAlarmText)}'`
          : `Analysing: ${escapeHTML(row.analysing)}`;
        const secondLine = `Recording: ${row.recording}`;
        const currentLabel = MODE_PRESETS[row.mode]?.label || "";
        return `<select class="form-select form-select-sm zm-row-mode" data-id="${row.id}" title="${escapeHTML(currentLabel)}" ${disabledAttr}>${opts}</select>`
          + `<div class="text-secondary small font-monospace mt-1" style="line-height:1.25;">${firstLine}<br>${secondLine}</div>`;
      }},
      {title: i18n.colStream, field: "fps", formatter: (cell) => {
        const row = cell.getRow().getData();
        return `<div class="font-monospace small">${row.fps.toFixed(1)} fps · <span class="text-secondary">${row.bitrate}</span></div><div class="text-secondary small font-monospace">${row.res} · ${row.proto}</div>`;
      }},
      {
        title: i18n.colStorage,
        field: "storage",
        formatter: (cell) => {
          const row = cell.getRow().getData();
          const storageName = String(cell.getValue() || "").trim();
          if (!storageName) return "";
          return `<button type="button" class="badge text-bg-secondary border-0 zm-storage-filter-btn" data-storage-id="${escapeHTML(String(row.storageId || ""))}" data-storage-name="${escapeHTML(storageName)}">${escapeHTML(storageName)}</button>`;
        },
        cellClick: (event) => {
          const btnEl = event.target.closest(".zm-storage-filter-btn");
          if (!btnEl) return;
          event.stopPropagation();
          const targetId = btnEl.dataset.storageId || "";
          const targetName = btnEl.dataset.storageName || "";
          const storageSelectEl = document.getElementById("fStorage");
          if (!storageSelectEl) return;
          const matchedOption = Array.from(storageSelectEl.options).find(
            (optEl) => (targetId && optEl.value === targetId) || (targetName && optEl.textContent.trim() === targetName)
          );
          if (!matchedOption) return;
          Array.from(storageSelectEl.options).forEach((optEl) => {
            optEl.selected = (optEl === matchedOption);
          });
          storageSelectEl.dispatchEvent(new Event("change", {bubbles: true}));
        }
      },
      {title: i18n.colEvents, field: "ev1h", minWidth: 230, formatter: (cell) => {
        const row = cell.getRow().getData();
        const p1 = formatEventLink(row.id, row.ev1h, row.disk1h, i18n.period1h, {attr: "StartDateTime", op: ">=", val: "-1 hour"}, row.ev1h >= 10);
        const p24 = formatEventLink(row.id, row.ev24h, row.disk24h, i18n.period24h, {attr: "StartDateTime", op: ">=", val: "-1 day"});
        const p7 = formatEventLink(row.id, row.ev7d, row.disk7d, i18n.period7d, {attr: "StartDateTime", op: ">=", val: "-7 day"});
        const arch = row.evArchived > 0
          ? formatEventLink(row.id, row.evArchived, row.diskArchived, i18n.archShort, {attr: "Archived", op: "=", val: "1"}, false, "text-info")
          : "";
        const total = formatEventLink(row.id, 0, row.diskTotal, i18n.total, null, false, "zm-ev-total", `${i18n.total}: <b>${row.diskTotal}</b>`);
        return `<div class="d-flex gap-1 mb-1">${p1}${p24}</div><div class="d-flex gap-1 mb-1">${p7}${arch}</div><div>${total}</div>`;
      }},
      {title: i18n.colActions, field: "zm-col-actions", hozAlign: "center", headerSort: false, formatter: (cell) => {
        const id = cell.getRow().getData().id;
        return `
          <div class="d-flex gap-1 zm-row-actions">
            <a class="btn btn-outline-secondary btn-sm py-0 px-2" href="?view=watch&mid=${id}">${escapeHTML(i18n.watch)}</a>
            <a class="btn btn-outline-secondary btn-sm py-0 px-2 zm-btn-zones" href="?view=zones&mid=${id}">${escapeHTML(i18n.zones)}</a>
            <a class="btn btn-outline-secondary btn-sm py-0 px-2" href="?view=monitor&mid=${id}">⚙</a>
          </div>`;
      }},
      /*{title: "", field: "_spacer", headerSort: false, formatter: () => ""}*/
    ]
  });

  zmBindTabulatorRowSelection(table);
  table.on("rowMoved", persistRowSequence);
  table.on("dataFiltered", updateReorderLockState);
  table.on("dataSorted", updateReorderLockState);
  table.on("rowSelectionChanged", (data) => {
    const count = data.length;
    const dock = document.getElementById("bulkDock");
    if (dock) {
      document.getElementById("bulkCount").textContent = `${i18n.selected}: ${count}`;
      dock.classList.toggle("show", count > 0 && CAN_EDIT);
    }
    const cloneBtn = document.getElementById("btnCloneMonitor");
    const editBtn = document.getElementById("btnEditMonitor");
    const delBtn = document.getElementById("btnDeleteMonitor");
    if (cloneBtn) cloneBtn.disabled = !(CAN_CREATE && count === 1);
    if (editBtn) editBtn.disabled = !(CAN_EDIT && count >= 1);
    if (delBtn) delBtn.disabled = !(CAN_EDIT && count >= 1);
  });

  zmBindTabulatorResponsive(table);
}

function setupHoverPreview() {
  const tableEl = document.getElementById("monitorsTable");
  if (!tableEl) return;

  tableEl.addEventListener("mouseover", (event) => {
    const img = event.target.closest(".zm-thumb-wrap img");
    if (!img || (event.relatedTarget && img.contains(event.relatedTarget))) return;
    if (typeof window.thumbnail_onmouseover === "function") {
      window.thumbnail_onmouseover({target: img});
    }
  });

  tableEl.addEventListener("mouseout", (event) => {
    const img = event.target.closest(".zm-thumb-wrap img");
    if (!img || (event.relatedTarget && img.contains(event.relatedTarget))) return;
    if (typeof window.thumbnail_onmouseout === "function") {
      window.thumbnail_onmouseout({target: img});
    } else {
      if (typeof window.thumbnail_timeout !== "undefined") {
        clearTimeout(window.thumbnail_timeout);
      }
      document.querySelectorAll(".thumbnail-overlay").forEach((overlayEl) => {
        overlayEl.remove();
      });
    }
  });
}

function matchesRegexOrText(value, pattern) {
  if (!pattern) return true;
  const text = String(value || "");
  try {
    return new RegExp(pattern, "i").test(text);
  } catch (err) {
    return text.toLowerCase().includes(pattern.toLowerCase());
  }
}

function getSelectedLabelsMap(selectId) {
  const selectEl = document.getElementById(selectId);
  if (!selectEl) return {};
  const map = {};
  Array.from(selectEl.options).forEach((opt) => {
    map[opt.value] = opt.textContent.replace(/^[\s\u00a0]+|[\s\u00a0]+$/g, "");
  });
  return map;
}

function renderTokens() {
  const strip = document.getElementById("tokenStrip");
  if (!strip) return;

  const entries = Object.entries(activeFilters).filter(([, val]) => {
    return Array.isArray(val) ? val.length > 0 : (val !== "" && val !== undefined && val !== null);
  });

  const badge = document.getElementById("filterCount");
  if (badge) badge.textContent = entries.length;

  if (!entries.length) {
    strip.innerHTML = `<span class="text-secondary small">${i18n.noActiveFilters}</span>`;
    return;
  }
  const fieldIds = {
    group: "fGroup", monitor: "fMonitor", name: "fName", source: "fSource",
    capturing: "fCapturing", analysing: "fAnalysing", recording: "fRecording",
    storage: "fStorage", status: "fStatus", mode: "fMode", proto: "fProto",
    zmc: "fZmc", minFps: "fMinFps", minEv1h: "fMinEv1h",
    eventFrom: "fEventFrom", eventTo: "fEventTo"
  };

  strip.innerHTML = entries.map(([key, val]) => {
    const inputEl = document.getElementById(fieldIds[key]);
    const labelText = zmGetFieldLabel(inputEl, key);

    let displayVal = Array.isArray(val)
      ? val.map((itemVal) => getSelectedLabelsMap(fieldIds[key])[itemVal] || itemVal).join(", ")
      : String(val).replace("T", " ");

    return `<span class="zm-token d-inline-flex align-items-center gap-1">`
      + `<span>${escapeHTML(labelText)}: <b>${escapeHTML(displayVal)}</b></span>`
      + `<button type="button" class="btn-close btn-close-white" style="font-size:9px" data-remove="${escapeHTML(key)}"></button>`
      + `</span>`;
  }).join("");
}

function evaluateMonitorHealth(mon, status) {
  if (mon.Capturing === "None") {
    return {zmc: "off", zma: "off", reason: i18n.disabled};
  }
  if (mon.Type === "WebSite") {
    return {zmc: "ok", zma: "off", reason: i18n.connected};
  }

  const nowSec = Math.floor(Date.now() / 1000);
  const tzDiff = (-1 * new Date().getTimezoneOffset() * 60) - Number(CFG.serverUtcOffset || 0);
  const serverNow = nowSec - tzDiff;
  const updatedSec = status.UpdatedOn ? Math.floor(new Date(status.UpdatedOn).getTime() / 1000) : 0;

  if (!updatedSec || updatedSec < serverNow - 90) {
    return {zmc: "err", zma: "off", reason: i18n.reasonNoResponse};
  }
  if (!status.Status || status.Status === "NotRunning") {
    return {zmc: "err", zma: "off", reason: i18n.notRunning};
  }

  const capFps = parseFloat(status.CaptureFPS || 0);
  const anaFps = parseFloat(status.AnalysisFPS || 0);

  if (mon.Capturing !== "Ondemand" && capFps <= 0) {
    return {zmc: "err", zma: "off", reason: i18n.reasonNoFrames};
  }

  const zmaState = mon.Analysing === "None" ? "off" : (anaFps > 0 ? "ok" : "err");
  return {zmc: "ok", zma: zmaState, reason: status.Status || "Connected"};
}

function formatMonitorSource(mon) {
  if (mon.Type === "Local") return mon.Device || "";
  const rawPath = String(mon.Path || mon.Host || "").trim();
  if (!rawPath) return "";

  const withoutProto = rawPath.replace(/^[a-z0-9+.-]+:\/\//i, "");
  const withoutAuth = withoutProto.includes("@")
    ? withoutProto.slice(withoutProto.lastIndexOf("@") + 1)
    : withoutProto;

  return withoutAuth.split(/[/:?#]/)[0] || "";
}

const DEPENDENT_COL_FIELDS = {
  zmc: "name", group: "name", server: "name", displaySource: "name",
  zma: "zmc", statusReason: "zmc",
  onvifListener: "mode", onvifAlarmText: "mode", analysing: "mode", recording: "mode",
  bitrate: "fps", res: "fps", proto: "fps",
  ev24h: "ev1h", ev7d: "ev1h", evArchived: "ev1h",
  disk1h: "ev1h", disk24h: "ev1h", disk7d: "ev1h", diskTotal: "ev1h", diskArchived: "ev1h",
};

function getRowPatch(oldRow, newRow) {
  if (!oldRow) return newRow;

  const patch = {id: newRow.id};
  let hasChanges = false;

  for (const key of Object.keys(newRow)) {
    if (key === "id") continue;
    const oldVal = oldRow[key];
    const newVal = newRow[key];

    if (Array.isArray(newVal) && Array.isArray(oldVal)) {
      if (newVal.length === oldVal.length && newVal.every((item, idx) => item === oldVal[idx])) continue;
    } else if (oldVal === newVal) {
      continue;
    }

    patch[key] = newVal;
    const primaryCol = DEPENDENT_COL_FIELDS[key];
    if (primaryCol) patch[primaryCol] = newRow[primaryCol];
    hasChanges = true;
  }

  return hasChanges ? patch : null;
}

async function loadDashboardData() {
  try {
    const [monRes, loadRes, pools, serversRes] = await Promise.all([
      fetch(zmGetApiUrl("/monitors.json"), {credentials: "include", cache: "no-store"}),
      document.getElementById("statCpuText") ? fetch(zmGetApiUrl("/host/getLoad.json"), {credentials: "include", cache: "no-store"}).catch(() => null) : Promise.resolve(null),
      zmUpdateStorageStat(),
      fetch(zmGetApiUrl("/servers.json"), {credentials: "include", cache: "no-store"}).catch(() => null)
    ]);

    if (!monRes.ok) throw new Error(`HTTP ${monRes.status}`);
    const monJson = await monRes.json();

    const storageMap = {};
    const firstStorageName = pools?.[0]?.Storage?.Name || "";
    (pools || []).forEach((item) => {
      if (item.Storage) storageMap[item.Storage.Id] = item.Storage.Name;
    });

    const serverMap = {};
    if (serversRes && serversRes.ok) {
      const srvData = await serversRes.json();
      (srvData.servers || []).forEach((item) => {serverMap[item.Server.Id] = item.Server.Name;});
    }

    const groupMap = getSelectedLabelsMap("fGroup");
    const rows = (monJson.monitors || [])
      .filter((entry) => entry.Monitor && entry.Monitor.Deleted !== "1" && entry.Monitor.Deleted !== 1)
      .map((entry) => {
        const mon = entry.Monitor;
        const status = entry.Monitor_Status || {};
        const summary = entry.Event_Summary || {};
        const bwNum = (parseFloat(status.CaptureBandwidth || 0) * 8) / 1000000;
        const health = evaluateMonitorHealth(mon, status);
        const groupIds = mon.GroupIds
          ? String(mon.GroupIds).split(",").map((str) => str.trim()).filter(Boolean)
          : [];
        const groupNames = groupIds.map((gid) => groupMap[gid] || `#${gid}`).join(", ");

        let engine = mon.Type || "Ffmpeg";
        if (mon.Go2RTCEnabled === "1" || mon.Go2RTCEnabled === 1) engine = "go2rtc";
        else if (mon.RTSP2WebEnabled === "1" || mon.RTSP2WebEnabled === 1) engine = "rtsp2web";

        return {
          id: Number(mon.Id),
          sequence: Number(mon.Sequence || mon.Id),
          name: mon.Name || `Monitor ${mon.Id}`,
          group: groupNames || i18n.noGroup,
          groupIds,
          server: serverMap[mon.ServerId] || (mon.ServerId ? `Node #${mon.ServerId}` : "Local"),
          width: Number(mon.Width || 0),
          res: `${mon.Width || 0}x${mon.Height || 0}`,
          proto: engine,
          zmc: health.zmc,
          zma: health.zma,
          statusReason: health.reason,
          mode: detectMode(mon),
          fps: Number(parseFloat(status.CaptureFPS || 0).toFixed(1)),
          bitrate: `${bwNum.toFixed(1)} Mbps`,
          bwNum,
          storage: storageMap[mon.StorageId] || (mon.StorageId ? `Storage #${mon.StorageId}` : "Default"),
          ev1h: Number(summary.HourEvents || 0),
          ev24h: Number(summary.DayEvents || 0),
          ev7d: Number(summary.WeekEvents || 0),
          evArchived: Number(summary.ArchivedEvents || 0),
          disk1h: zmFormatBytes(summary.HourEventDiskSpace),
          disk24h: zmFormatBytes(summary.DayEventDiskSpace),
          disk7d: zmFormatBytes(summary.WeekEventDiskSpace),
          diskTotal: zmFormatBytes(summary.TotalEventDiskSpace),
          diskArchived: zmFormatBytes(summary.ArchivedEventDiskSpace),
          rawTotalBytes: Number(summary.TotalEventDiskSpace || 0),
          capturing: mon.Capturing || "None",
          analysing: mon.Analysing || "None",
          recording: mon.Recording || "None",
          onvifListener: mon.ONVIF_Event_Listener === "1" || mon.ONVIF_Event_Listener === 1 || mon.ONVIF_Event_Listener === true,
          onvifAlarmText: (mon.ONVIF_Alarm_Text && String(mon.ONVIF_Alarm_Text).trim() !== "")
            ? String(mon.ONVIF_Alarm_Text).trim()
            : "MotionAlarm",
          storageId: String(mon.StorageId || "1"),
          status: status.Status || "Unknown",
          source: mon.Path || mon.Host || "",
          lastEventTs: summary.LastEventStartDateTime ? Math.floor(new Date(summary.LastEventStartDateTime).getTime() / 1000) : 0,
          displaySource: formatMonitorSource(mon),
        };
      })
      .sort((first, second) => first.sequence - second.sequence);

    const existingRows = table.getRows();

    if (!existingRows.length) {
      await table.setData(rows);
    } else {
      const existingMap = new Map();
      for (const rowComp of existingRows) {
        const data = rowComp.getData();
        existingMap.set(data.id, data);
      }

      const incomingIds = new Set(rows.map((row) => row.id));
      const toDelete = [];
      for (const id of existingMap.keys()) {
        if (!incomingIds.has(id)) toDelete.push(id);
      }

      const patches = [];
      for (const row of rows) {
        const patch = getRowPatch(existingMap.get(row.id), row);
        if (patch) patches.push(patch);
      }

      if (toDelete.length || patches.length) {
        table.blockRedraw();
        try {
          if (toDelete.length) await table.deleteRow(toDelete);
          if (patches.length) await table.updateOrAddData(patches);
        } finally {
          table.restoreRedraw();
        }
      }
    }

    lastDateFilterQueryKey = "";
    applyTableFilters();

    let online = 0, stopped = 0, issues = 0, fpsSum = 0;
    let ev1hSum = 0, ev24hSum = 0, ev7dSum = 0, bwSum = 0, archiveBytesSum = 0;

    for (const row of rows) {
      if (row.zmc === "ok") {
        online++;
        fpsSum += row.fps;
      } else if (row.zmc === "off") {
        stopped++;
      } else if (row.zmc === "err") {
        issues++;
      }
      ev1hSum += row.ev1h;
      ev24hSum += row.ev24h;
      ev7dSum += row.ev7d;
      bwSum += row.bwNum;
      archiveBytesSum += row.rawTotalBytes;
    }

    const avgFps = online > 0 ? (fpsSum / online).toFixed(1) : "0.0";

    document.getElementById("kpiOnline").textContent = `${online} / ${rows.length}`;
    document.getElementById("kpiIssuesSub").textContent = `${i18n.issues}: ${issues} · ${i18n.stopped}: ${stopped}`;
    document.getElementById("kpiEvents").textContent = `${ev1hSum} / ${ev24hSum}`;
    document.getElementById("kpiEvents7d").textContent = `${i18n.for7Days}: ${ev7dSum}`;
    document.getElementById("kpiBandwidth").textContent = `${bwSum.toFixed(1)} Mbps`;
    const storagePrefix = firstStorageName ? `${firstStorageName} · ` : "";
    document.getElementById("kpiStorage").textContent = `${storagePrefix}${i18n.archive}: ${zmFormatBytes(archiveBytesSum)}`;
    document.getElementById("kpiAvgFps").textContent = `${i18n.avgFps}: ${avgFps}`;

    document.getElementById("presetAll").textContent = `${i18n.all} (${rows.length})`;
    document.getElementById("presetRunning").textContent = `${i18n.running} (${online})`;
    document.getElementById("presetStopped").textContent = `${i18n.stopped} (${stopped})`;
    document.getElementById("presetIssues").textContent = `${i18n.issues} (${issues})`;

    if (loadRes && loadRes.ok) {
      const loadData = await loadRes.json();
      if (loadData.load) {
        const loadEl = document.getElementById("kpiLoad");
        if (loadEl) loadEl.textContent = formatLoad(loadData.load);
      }
    }

    zmSetApiStatus(true);
  } catch (err) {
    zmSetApiStatus(false, err.message);
  }
}

// Format Load Average array or string to 2 decimal places
function formatLoad(rawLoad) {
  if (!rawLoad) return '—';
  const parts = Array.isArray(rawLoad) ? rawLoad : String(rawLoad).split(',');
  return parts
    .map((val) => {
      const num = parseFloat(val);
      return Number.isFinite(num) ? num.toFixed(2) : val.trim();
    })
    .join(' / ');
}

function syncPresetButtons() {
  const presetButtons = document.querySelectorAll("[data-preset]");
  if (!presetButtons.length) return;

  const hasExtraFilters = Object.entries(activeFilters).some(([key, val]) => {
    if (key === "zmc") return false;
    return Array.isArray(val) ? val.length > 0 : Boolean(val);
  });

  const zmcList = Array.isArray(activeFilters.zmc) ? activeFilters.zmc : [];
  let targetPreset = null;

  if (!hasExtraFilters) {
    if (zmcList.length === 0) targetPreset = "all";
    else if (zmcList.length === 1 && zmcList[0] === "ok") targetPreset = "running";
    else if (zmcList.length === 1 && zmcList[0] === "off") targetPreset = "stopped";
    else if (zmcList.length === 1 && zmcList[0] === "err") targetPreset = "issues";
  }

  presetButtons.forEach((btn) => {
    btn.classList.toggle("active", btn.dataset.preset === targetPreset);
  });
}

function getMultiSelectValues(selectId) {
  const selectEl = document.getElementById(selectId);
  if (!selectEl) return [];
  return Array.from(selectEl.selectedOptions).map((opt) => opt.value);
}

let dateFilteredMonitorIds = null;
let lastDateFilterQueryKey = "";
let dateFilterAbortController = null;

function formatServerDateTimeParam(localIsoStr) {
  if (!localIsoStr) return "";
  const localMs = new Date(localIsoStr).getTime();
  if (!Number.isFinite(localMs)) return "";
  const tzDiffMs = ((-1 * new Date().getTimezoneOffset() * 60) - Number(CFG.serverUtcOffset || 0)) * 1000;
  const serverDate = new Date(localMs - tzDiffMs);
  const padNum = (num) => String(num).padStart(2, "0");
  return `${serverDate.getFullYear()}-${padNum(serverDate.getMonth() + 1)}-${padNum(serverDate.getDate())} `
    + `${padNum(serverDate.getHours())}:${padNum(serverDate.getMinutes())}:${padNum(serverDate.getSeconds())}`;
}

function fetchDateFilteredMonitors() {
  const fromStr = formatServerDateTimeParam(activeFilters.eventFrom);
  const toStr = formatServerDateTimeParam(activeFilters.eventTo);

  if (!fromStr && !toStr) {
    dateFilteredMonitorIds = null;
    lastDateFilterQueryKey = "";
    return;
  }

  const queryKey = `${fromStr}|${toStr}`;
  if (queryKey === lastDateFilterQueryKey) {
    return;
  }

  lastDateFilterQueryKey = queryKey;
  if (dateFilterAbortController) dateFilterAbortController.abort();
  dateFilterAbortController = new AbortController();

  const params = new URLSearchParams({
    view: "request",
    request: "console",
    task: "monitors_with_events"
  });
  if (fromStr) params.set("from", fromStr);
  if (toStr) params.set("to", toStr);

  fetch(`?${params.toString()}`, {
    credentials: "include",
    cache: "no-store",
    signal: dateFilterAbortController.signal
  })
    .then((res) => {
      if (!res.ok) throw new Error(`HTTP ${res.status}`);
      return res.json();
    })
    .then((json) => {
      const ids = Array.isArray(json.monitorIds) ? json.monitorIds.map((mid) => Number(mid)) : [];
      dateFilteredMonitorIds = new Set(ids);
      applyTableFilters();
    })
    .catch((err) => {
      if (err.name !== "AbortError") {
        console.warn("Failed to filter by event dates:", err);
      }
    });
}

function applyTableFilters() {
  table.clearFilter();

  const searchVal = document.getElementById("quickSearch")?.value.trim().toLowerCase() || "";
  const hasDateFilter = Boolean(activeFilters.eventFrom || activeFilters.eventTo);
  if (hasDateFilter) {
    fetchDateFilteredMonitors();
  } else {
    dateFilteredMonitorIds = null;
    lastDateFilterQueryKey = "";
  }

  table.addFilter((data) => {
    if (searchVal) {
      const cleanId = searchVal.replace(/^#/, "");
      const matchName = String(data.name || "").toLowerCase().includes(searchVal);
      const matchId = cleanId !== "" && String(data.id).includes(cleanId);
      if (!matchName && !matchId) return false;
    }

    if (activeFilters.group?.length && !activeFilters.group.some((gid) => data.groupIds.includes(gid))) return false;
    if (activeFilters.monitor?.length && !activeFilters.monitor.includes(String(data.id))) return false;
    if (activeFilters.name && !matchesRegexOrText(data.name, activeFilters.name)) return false;
    if (activeFilters.source && !matchesRegexOrText(data.displaySource, activeFilters.source)) return false;
    if (activeFilters.capturing?.length && !activeFilters.capturing.includes(data.capturing)) return false;
    if (activeFilters.analysing?.length && !activeFilters.analysing.includes(data.analysing)) return false;
    if (activeFilters.recording?.length && !activeFilters.recording.includes(data.recording)) return false;
    if (activeFilters.storage?.length && !activeFilters.storage.includes(data.storageId)) return false;
    if (activeFilters.status?.length && !activeFilters.status.includes(data.status)) return false;
    if (activeFilters.mode?.length && !activeFilters.mode.includes(data.mode)) return false;
    if (activeFilters.proto?.length && !activeFilters.proto.includes(data.proto)) return false;
    if (activeFilters.zmc?.length && !activeFilters.zmc.includes(data.zmc)) return false;
    if (activeFilters.minFps && data.fps < Number(activeFilters.minFps)) return false;
    if (activeFilters.minEv1h && data.ev1h < Number(activeFilters.minEv1h)) return false;
    if (hasDateFilter && (!dateFilteredMonitorIds || !dateFilteredMonitorIds.has(data.id))) return false;

    return true;
  });
  zmFilterStorage.save("zm_modern_console_filters");
  const groupCookie = activeFilters.group?.length ? JSON.stringify(activeFilters.group) : '';
  const monitorCookie = activeFilters.monitor?.length ? JSON.stringify(activeFilters.monitor) : '';
  setCookie('zmFilter_GroupId', groupCookie, groupCookie ? undefined : -1);
  setCookie('zmFilter_MonitorId', monitorCookie, monitorCookie ? undefined : -1);

  renderTokens();
  syncPresetButtons();
  updateReorderLockState();
}

const FILTER_SELECT_MAP = {
  group: "fGroup", monitor: "fMonitor", capturing: "fCapturing",
  analysing: "fAnalysing", recording: "fRecording", storage: "fStorage",
  status: "fStatus", mode: "fMode", proto: "fProto", zmc: "fZmc"
};

const FILTER_INPUT_MAP = {
  name: "fName", source: "fSource", minFps: "fMinFps",
  minEv1h: "fMinEv1h", eventFrom: "fEventFrom", eventTo: "fEventTo"
};

function clearFilterFormControls() {
  isProgrammaticFilterReset = true;
  Object.values(FILTER_SELECT_MAP).forEach((selectId) => {
    const selectEl = document.getElementById(selectId);
    if (!selectEl) return;
    Array.from(selectEl.options).forEach((opt) => {opt.selected = false;});
    selectEl.dispatchEvent(new Event("change", {bubbles: true}));
  });
  Object.values(FILTER_INPUT_MAP).forEach((inputId) => {
    const inputEl = document.getElementById(inputId);
    if (inputEl) inputEl.value = "";
  });
  isProgrammaticFilterReset = false;
}

function syncFiltersFromForm() {
  activeFilters = {};
  Object.entries(FILTER_SELECT_MAP).forEach(([key, selectId]) => {
    const vals = getMultiSelectValues(selectId);
    if (vals.length) activeFilters[key] = vals;
  });
  Object.entries(FILTER_INPUT_MAP).forEach(([key, inputId]) => {
    const val = document.getElementById(inputId)?.value.trim() || "";
    if (val) activeFilters[key] = val;
  });
  applyTableFilters();
}

function scheduleNextRefresh() {
  clearTimeout(refreshTimerId);
  if (REFRESH_TIMEOUT <= 0) return;

  refreshTimerId = setTimeout(() => {
    const isSelectFocused = document.activeElement?.classList.contains("zm-row-mode");
    if (document.hidden || isSelectFocused) {
      scheduleNextRefresh();
      return;
    }

    Promise.resolve(loadDashboardData()).finally(() => {
      scheduleNextRefresh();
    });
  }, REFRESH_TIMEOUT);
}

function formatLocalDateTimeInput(dateObj) {
  const padNum = (num) => String(num).padStart(2, "0");
  return `${dateObj.getFullYear()}-${padNum(dateObj.getMonth() + 1)}-${padNum(dateObj.getDate())}T${padNum(dateObj.getHours())}:${padNum(dateObj.getMinutes())}`;
}

function bindConsoleEvents() {
  const filterCanvasEl = document.getElementById("filterCanvas");
  if (filterCanvasEl) {
    let filterDebounceTimer = null;

    filterCanvasEl.addEventListener("change", () => {
      if (isProgrammaticFilterReset) return;
      syncFiltersFromForm();
    });

    filterCanvasEl.addEventListener("input", (event) => {
      if (event.target.closest(".zm-ms-menu")) return;
      clearTimeout(filterDebounceTimer);
      filterDebounceTimer = setTimeout(syncFiltersFromForm, 180);
    });

    filterCanvasEl.addEventListener("hide.bs.offcanvas", () => {
      syncFiltersFromForm();
    });
  }

  document.querySelectorAll("[data-preset]").forEach((btn) => {
    btn.addEventListener("click", () => {
      clearFilterFormControls();
      activeFilters = {};
      const presetMap = {running: "ok", stopped: "off", issues: "err"};
      const targetZmc = presetMap[btn.dataset.preset];
      if (targetZmc) {
        activeFilters.zmc = [targetZmc];
        const zmcSelect = document.getElementById("fZmc");
        if (zmcSelect) {
          Array.from(zmcSelect.options).forEach((opt) => {opt.selected = opt.value === targetZmc;});
          isProgrammaticFilterReset = true;
          zmcSelect.dispatchEvent(new Event("change", {bubbles: true}));
          isProgrammaticFilterReset = false;
        }
      }
      applyTableFilters();
    });
  });

  zmBindDateRangeControls(syncFiltersFromForm);

  document.querySelectorAll("[data-date-preset]").forEach((btn) => {
    btn.addEventListener("click", () => {
      const now = new Date();
      const start = new Date(now.getTime());
      const preset = btn.dataset.datePreset;
      if (preset === "1h") start.setHours(start.getHours() - 1);
      else if (preset === "today") start.setHours(0, 0, 0, 0);
      else if (preset === "24h") start.setDate(start.getDate() - 1);
      else if (preset === "7d") start.setDate(start.getDate() - 7);

      const fromInput = document.getElementById("fEventFrom");
      const toInput = document.getElementById("fEventTo");
      if (fromInput) fromInput.value = formatLocalDateTimeInput(start);
      if (toInput) toInput.value = formatLocalDateTimeInput(now);
      syncFiltersFromForm();
    });
  });

  document.getElementById("quickSearch")?.addEventListener("input", applyTableFilters);
  document.getElementById("applyFiltersBtn")?.addEventListener("click", syncFiltersFromForm);

  document.getElementById("resetFiltersBtn")?.addEventListener("click", () => {
    clearFilterFormControls();
    activeFilters = {};
    applyTableFilters();
  });

  document.getElementById("tokenStrip")?.addEventListener("click", (event) => {
    const key = event.target.dataset.remove;
    if (!key) return;
    delete activeFilters[key];
    if (FILTER_SELECT_MAP[key]) {
      const selectEl = document.getElementById(FILTER_SELECT_MAP[key]);
      if (selectEl) {
        Array.from(selectEl.options).forEach((opt) => {opt.selected = false;});
        selectEl.dispatchEvent(new Event("change", {bubbles: true}));
      }
    } else if (FILTER_INPUT_MAP[key]) {
      const inputEl = document.getElementById(FILTER_INPUT_MAP[key]);
      if (inputEl) inputEl.value = "";
    }
    applyTableFilters();
  });

  document.getElementById("monitorsTable")?.addEventListener("change", async (event) => {
    if (event.target.classList.contains("zm-row-mode")) {
      await saveMonitorMode(Number(event.target.dataset.id), event.target.value);
      loadDashboardData();
    }
  });

  document.getElementById("monitorsTable")?.addEventListener("click", (event) => {
    const storageBtn = event.target.closest(".zm-storage-filter-btn");
    if (storageBtn) {
      event.stopPropagation();
      const targetId = storageBtn.dataset.storageId || "";
      const targetName = storageBtn.dataset.storageName || "";
      const storageSelectEl = document.getElementById("fStorage");
      if (!storageSelectEl) return;
      const matchedOption = Array.from(storageSelectEl.options).find(
        (optEl) => (targetId && optEl.value === targetId) || (targetName && optEl.textContent.trim() === targetName)
      );
      if (!matchedOption) return;
      Array.from(storageSelectEl.options).forEach((optEl) => {
        optEl.selected = (optEl === matchedOption);
      });
      storageSelectEl.dispatchEvent(new Event("change", {bubbles: true}));
      return;
    }
    if (!event.target.closest(".tabulator-row")) return;
    const interactiveEl = event.target.closest("a, button, select, input, textarea, label, .tabulator-row-handle");
    if (!interactiveEl) return;

    // Preserve default row-selection checkbox behavior in header and selection cells
    if (interactiveEl.matches('input[type="checkbox"]') && interactiveEl.closest(".tabulator-row-selection")) {
      return;
    }

    event.stopPropagation();
  }, true);

  document.getElementById("applyBulkBtn")?.addEventListener("click", async () => {
    const newMode = document.getElementById("bulkModeSelect").value;
    const selectedRows = table.getSelectedData();
    if (!newMode || !selectedRows.length) return;
    await Promise.all(selectedRows.map((row) => saveMonitorMode(row.id, newMode)));
    loadDashboardData();
  });

  document.getElementById("btnAddMonitor")?.addEventListener("click", () => {
    window.location.assign("?view=monitor");
  });

  document.getElementById("btnScanNetwork")?.addEventListener("click", () => {
    window.location.assign("?view=add_monitors");
  });

  document.getElementById("btnCloneMonitor")?.addEventListener("click", () => {
    const sel = table.getSelectedData();
    if (sel.length === 1) window.location.assign(`?view=monitor&dupId=${sel[0].id}`);
  });

  document.getElementById("btnEditMonitor")?.addEventListener("click", () => {
    const sel = table.getSelectedData();
    if (sel.length === 1) window.location.assign(`?view=monitor&mid=${sel[0].id}`);
    else if (sel.length > 1) window.location.assign("?view=monitors&" + sel.map((row) => `mids[]=${row.id}`).join("&"));
  });

  document.getElementById("btnDeleteMonitor")?.addEventListener("click", () => {
    const selected = table.getSelectedData();
    if (!selected.length) return;
    window.zmConfirm("ConfirmDeleteSelectedMonitors", () => {
      const delBtn = document.getElementById("btnDeleteMonitor");
      if (delBtn) delBtn.disabled = true;
      Promise.all(selected.map((row) => {
        return fetch(zmGetApiUrl(`/monitors/${row.id}.json`), {
          method: "DELETE",
          credentials: "include"
        });
      }))
        .then(() => loadDashboardData())
        .finally(() => {
          if (delBtn) delBtn.disabled = false;
        });
    });
  });

  document.getElementById("btnExportMonitors")?.addEventListener("click", () => {
    window.location.assign("?request=console&task=export");
  });

  document.getElementById("btnTableRefresh")?.addEventListener("click", (event) => {
    event.preventDefault();
    const btn = event.currentTarget;
    const icon = btn.querySelector(".material-icons");
    btn.disabled = true;
    if (icon) icon.classList.add("zm-spin");

    Promise.resolve(loadDashboardData()).finally(() => {
      btn.disabled = false;
      if (icon) icon.classList.remove("zm-spin");
      scheduleNextRefresh();
    });
  });

  const kpiCollapseEl = document.getElementById("kpiCollapse");
  if (kpiCollapseEl) {
    kpiCollapseEl.addEventListener("shown.bs.collapse", () => {
      if (typeof setCookie === "function") setCookie("zmConsoleShowKpi", "1");
    });
    kpiCollapseEl.addEventListener("hidden.bs.collapse", () => {
      if (typeof setCookie === "function") setCookie("zmConsoleShowKpi", "0");
    });
  }

  document.addEventListener("visibilitychange", () => {
    if (!document.hidden) {
      Promise.resolve(loadDashboardData()).finally(() => {
        scheduleNextRefresh();
      });
    }
  });
}


function initPage() {
  bindConsoleEvents();
  initTable();
  setupHoverPreview();
  renderTokens();

  const baseColWidths = new Map();
  let lastWidth = 0;
  let rafId = null;

  function fitTableToContainer() {
    const holder = table?.element?.querySelector(".tabulator-tableholder");
    if (!holder) return;

    const visibleCols = table.getColumns().filter((c) => c.isVisible());
    if (!visibleCols.length) return;

    const header = table?.element?.querySelector(".tabulator-header");
    if (!header || getComputedStyle(header).display === "none") return;

    let totalBase = 0;
    const freeCols = [];

    for (const c of visibleCols) {
      let base = baseColWidths.get(c);
      if (base === undefined) {
        base = c.getWidth();
        baseColWidths.set(c, base);
      }
      totalBase += base;

      const { width, maxWidth } = c.getDefinition();
      if (!width && !maxWidth) freeCols.push(c);
    }

    const extra = Math.max(0, holder.clientWidth - totalBase);
    const share = freeCols.length ? Math.floor(extra / freeCols.length) : 0;
    let remainder = extra - share * freeCols.length;

    table.blockRedraw();
    try {
      for (const c of visibleCols) {
        let targetWidth = baseColWidths.get(c);
        if (extra > 0 && freeCols.includes(c)) {
          targetWidth += share + (remainder-- > 0 ? 1 : 0);
        }
        if (c.getWidth() !== targetWidth) c.setWidth(targetWidth);
      }
    } finally {
      table.restoreRedraw();
    }
  }

  const tableEl = document.getElementById("monitorsTable");
  if (tableEl && window.ResizeObserver) {
    new ResizeObserver(([entry]) => {
      const width = Math.round(entry.contentRect.width);
      if (!width || width === lastWidth) return;
      lastWidth = width;
      cancelAnimationFrame(rafId);
      rafId = requestAnimationFrame(fitTableToContainer);
    }).observe(tableEl);
  }

  table.on("tableBuilt", () => {
    zmFilterStorage.restore("zm_modern_console_filters", "#filterCanvas", (stateFlag) => {
      isProgrammaticFilterReset = stateFlag;
    });
    isProgrammaticFilterReset = true;
    zmSyncSharedMultiSelect("fGroup", "zmFilter_GroupId");
    zmSyncSharedMultiSelect("fMonitor", "zmFilter_MonitorId");
    isProgrammaticFilterReset = false;
    syncFiltersFromForm();
    Promise.resolve(loadDashboardData()).finally(scheduleNextRefresh);
  });

  table.on("dataProcessed", () => {
    baseColWidths.clear();
    requestAnimationFrame(fitTableToContainer);
  });
}

$j(document).ready(initPage);
