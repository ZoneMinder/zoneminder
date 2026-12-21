class WorkspaceTimeline {
  constructor(options = {}) {
    this.panelEl = document.getElementById(options.panelId || 'workspaceTimelinePanel');
    this.scrubberEl = document.getElementById(options.scrubberId || 'workspaceTimelineScrubber');
    this.playBtn = document.getElementById(options.playBtnId || 'archivePlayPauseBtn');
    this.dtInput = document.getElementById(options.dtInputId || 'archiveDateTimeInput');
    this.speedSelect = document.getElementById(options.speedSelectId || 'archiveSpeedSelect');
    this.tsLabelEl = document.getElementById(options.tsLabelId || 'archiveCurrentTimestamp');

    this.onSeek = typeof options.onSeek === 'function' ? options.onSeek : () => {};
    this.rawOnRangeChange = typeof options.onRangeChange === 'function' ? options.onRangeChange : () => {};
    this.rangeTimer = null;
    this.onRangeChange = (s, e) => {
      clearTimeout(this.rangeTimer);
      this.rangeTimer = setTimeout(() => this.rawOnRangeChange(s, e), 220);
    };
    this.onJumpBoundary = typeof options.onJumpBoundary === 'function' ? options.onJumpBoundary : null;
    this.onPlayToggle = typeof options.onPlayToggle === 'function' ? options.onPlayToggle : () => {};
    this.onSpeedChange = typeof options.onSpeedChange === 'function' ? options.onSpeedChange : () => {};

    const nowSec = Math.floor(Date.now() / 1000);
    this.currentTs = nowSec - 3600;
    this.spanSec = 86400;
    this.minSpanSec = 300;
    this.maxSpanSec = 366 * 86400;
    this.startTs = this.currentTs - Math.floor(this.spanSec / 2);
    this.endTs = this.startTs + this.spanSec;

    this.events = [];
    this.eventsByMid = new Map();
    this.renderRafId = null;
    this.selectedMonitors = new Set();
    this.focusedMonitorId = null;
    this.alarmFilter = 'all';
    this.multiTrackExpanded = true;
    this.jumpToEventStart = true;
    this.autoCenterOnCursor = (options.autoCenterOnCursor !== undefined) ? Boolean(options.autoCenterOnCursor) : false;
    this.isPlaying = false;
    this.speed = 1;

    this.isDragging = false;
    this.dragMoved = false;
    this.dragStartX = 0;
    this.dragStartWindowStart = 0;

    this.initDOM();
    this.bindEvents();
    this.render();
  }

  initDOM() {
    if (!this.panelEl || !this.scrubberEl) return;
    this.panelEl.classList.add('ws-tl-compact', 'ws-tl-multitrack');

    const controlsRow = this.panelEl.querySelector('.workspace-timeline-controls');
    if (controlsRow && !controlsRow.querySelector('.ws-tl-alarm-nav')) {
      const alarmNav = document.createElement('div');
      alarmNav.className = 'ws-tl-alarm-nav';
      alarmNav.innerHTML =
        '<button type="button" class="btn btn-outline-danger btn-sm ws-tl-btn" id="wsTlPrevAlarmBtn" data-tl-act="prev-alarm" data-on-click-this="wsTlActionClick" title="Previous Alarm"><i class="material-icons">skip_previous</i></button>' +
        '<span id="wsTlTotalBadge" class="badge text-bg-primary ws-tl-total-badge" title="Total events in view">0</span><span id="wsTlAlarmBadge" class="badge text-bg-danger ws-tl-alarm-badge" title="Alarm events in view">0</span>' +
        '<button type="button" class="btn btn-outline-secondary btn-sm px-1 ws-tl-jump-mode" id="wsTlJumpModeBtn" data-tl-act="toggle-jump-mode" data-on-click-this="wsTlActionClick" title="Jump target: Event start (with pre-event) / Exact alarm frame" style="font-size:10px;height:26px;">Event</button>' +
        '<button type="button" class="btn btn-outline-danger btn-sm ws-tl-btn" id="wsTlNextAlarmBtn" data-tl-act="next-alarm" data-on-click-this="wsTlActionClick" title="Next Alarm"><i class="material-icons">skip_next</i></button>';
      if (this.playBtn && this.playBtn.nextSibling) {
        controlsRow.insertBefore(alarmNav, this.playBtn.nextSibling);
      } else {
        controlsRow.appendChild(alarmNav);
      }
      this.totalBadgeEl = alarmNav.querySelector('.ws-tl-total-badge');
      this.alarmBadgeEl = alarmNav.querySelector('.ws-tl-alarm-badge');
    }

    if (controlsRow && !controlsRow.querySelector('.ws-tl-nav-group')) {
      const navWrap = document.createElement('div');
      navWrap.className = 'ws-tl-nav-group';
      const t = (typeof workspaceConfig !== 'undefined' && workspaceConfig.i18n) ? workspaceConfig.i18n : {};
      const mLbl = t.minShort || 'm';
      const hLbl = t.hourShort || 'h';
      const dLbl = t.dayShort || 'd';
      navWrap.innerHTML =
        '<button type="button" class="btn btn-outline-secondary btn-sm ws-tl-btn" id="wsTlToggleTracksBtn" data-tl-act="toggle-tracks" data-on-click-this="wsTlActionClick" title="Toggle per-camera tracks"><i class="material-icons">view_stream</i></button>' +
        '<button type="button" class="btn btn-outline-secondary btn-sm ws-tl-btn" id="wsTlPanLeftBtn" data-tl-act="pan-left" data-on-click-this="wsTlActionClick" title="' + (t.panLeft || 'Pan Left') + '"><i class="material-icons">chevron_left</i></button>' +
        '<button type="button" class="btn btn-outline-secondary btn-sm ws-tl-btn" id="wsTlZoomInBtn" data-tl-act="zoom-in" data-on-click-this="wsTlActionClick" title="' + (t.zoomIn || 'Zoom In') + '"><i class="material-icons">zoom_in</i></button>' +
        '<button type="button" class="btn btn-outline-secondary btn-sm ws-tl-btn" id="wsTlZoomOutBtn" data-tl-act="zoom-out" data-on-click-this="wsTlActionClick" title="' + (t.zoomOut || 'Zoom Out') + '"><i class="material-icons">zoom_out</i></button>' +
        '<button type="button" class="btn btn-outline-secondary btn-sm ws-tl-btn" id="wsTlPanRightBtn" data-tl-act="pan-right" data-on-click-this="wsTlActionClick" title="' + (t.panRight || 'Pan Right') + '"><i class="material-icons">chevron_right</i></button>' +
        '<select id="wsTlAlarmFilterSelect" class="form-select form-select-sm ws-tl-alarm-filter" data-on-change-this="wsTlAlarmFilterChange" title="Events filter"><option value="all" selected>' + (t.all || 'All') + '</option><option value="alarm">' + (t.alarm || 'Alarm') + '</option><option value="no_alarm">' + (t.noAlarm || 'No alarm') + '</option></select>' +
        '<select id="wsTlSpanSelect" class="form-select form-select-sm ws-tl-span-select" data-on-change-this="wsTlSpanChange" title="' + (t.interval || 'Interval') + '">' +
          '<option value="900">15 ' + mLbl + '</option>' +
          '<option value="3600">1 ' + hLbl + '</option>' +
          '<option value="21600">6 ' + hLbl + '</option>' +
          '<option value="86400" selected>24 ' + hLbl + '</option>' +
          '<option value="259200">3 ' + dLbl + '</option>' +
          '<option value="604800">7 ' + dLbl + '</option>' +
          '<option value="2592000">30 ' + dLbl + '</option>' +
          '<option value="31536000">365 ' + dLbl + '</option>' +
        '</select>';
      controlsRow.appendChild(navWrap);
      this.spanSelect = navWrap.querySelector('.ws-tl-span-select');
    }

    this.scrubberEl.innerHTML =
      '<div class="workspace-timeline-ticks"></div>' +
      '<div class="workspace-timeline-tracks"></div>' +
      '<div class="workspace-timeline-hover-tip"></div>' +
      '<div class="workspace-timeline-cursor"></div>';

    this.ticksEl = this.scrubberEl.querySelector('.workspace-timeline-ticks');
    this.tracksEl = this.scrubberEl.querySelector('.workspace-timeline-tracks');
    this.hoverTipEl = this.scrubberEl.querySelector('.workspace-timeline-hover-tip');
    this.cursorEl = this.scrubberEl.querySelector('.workspace-timeline-cursor');
  }

  matchesAlarmFilter(ev) {
    if (!ev) return false;
    if (this.alarmFilter === 'alarm') return Boolean(ev.hasAlarm || ev.alarm);
    if (this.alarmFilter === 'no_alarm') return !Boolean(ev.hasAlarm || ev.alarm);
    return true;
  }
  getTrackRatioFromClientX(clientX) {
    const laneEl = this.scrubberEl.querySelector('.ws-tl-lane') || this.scrubberEl;
    const rect = laneEl.getBoundingClientRect();
    return Math.max(0, Math.min(1, (clientX - rect.left) / Math.max(1, rect.width)));
  }

  jumpToAlarm(direction) {
    const rawAlarms = this.events
        .filter((ev) => (this.alarmFilter === 'no_alarm' ? !Boolean(ev.hasAlarm || ev.alarm) : Boolean(ev.alarm)) && this.selectedMonitors.has(ev.mid) && (!this.focusedMonitorId || ev.mid === this.focusedMonitorId))
        .sort((a, b) => a.start - b.start);

    if (!rawAlarms.length) {
      if (this.onJumpBoundary) this.onJumpBoundary(direction, this.currentTs);
      return;
    }

    const alarmStarts = [];
    for (let i = 0; i < rawAlarms.length; i++) {
      const s = (this.jumpToEventStart && rawAlarms[i].evStart) ? rawAlarms[i].evStart : rawAlarms[i].start;
      if (alarmStarts.length === 0 || s > alarmStarts[alarmStarts.length - 1]) {
        alarmStarts.push(s);
      }
    }

    let targetTs = null;
    if (direction > 0) {
      for (let i = 0; i < alarmStarts.length; i++) {
        if (alarmStarts[i] > this.currentTs) {
          targetTs = alarmStarts[i];
          break;
        }
      }
      if (targetTs === null) {
        if (this.onJumpBoundary) {
          this.onJumpBoundary(direction, this.currentTs); return;
        }
        targetTs = alarmStarts[0];
      }
    } else {
      for (let i = alarmStarts.length - 1; i >= 0; i--) {
        if (alarmStarts[i] < this.currentTs) {
          targetTs = alarmStarts[i];
          break;
        }
      }
      if (targetTs === null) {
        if (this.onJumpBoundary) {
          this.onJumpBoundary(direction, this.currentTs); return;
        }
        targetTs = alarmStarts[alarmStarts.length - 1];
      }
    }

    if (targetTs !== null) {
      this.syncDateInput(targetTs);
      if (targetTs < this.startTs || targetTs > this.endTs) {
        this.centerOn(targetTs, true);
      } else {
        this.setCurrentTimestamp(targetTs);
      }
      this.onSeek(targetTs, false);
    }
  }
  bindEvents() {
    if (this.dtInput) {
      this.syncDateInput(this.currentTs);
      this.dtInput.setAttribute('data-on-change-this', 'wsTlDateChange');
    }
    if (this.speedSelect) {
      this.speedSelect.setAttribute('data-on-change-this', 'wsTlSpeedChange');
    }
    if (this.playBtn) {
      this.playBtn.setAttribute('data-on-click-this', 'wsTlPlayToggleClick');
    }
    if (typeof dataOnClickThis === 'function') dataOnClickThis();
    if (typeof dataOnChangeThis === 'function') dataOnChangeThis();
    if (this.scrubberEl) {
      this.scrubberEl.addEventListener('wheel', (evt) => {
        if (evt.target && evt.target.closest && evt.target.closest('.ws-tl-label')) {
          return;
        }
        evt.preventDefault();
        const ratio = this.getTrackRatioFromClientX(evt.clientX);
        const anchorTs = Math.floor(this.startTs + ratio * this.spanSec);
        this.zoomBy(evt.deltaY < 0 ? 0.65 : 1.5, anchorTs);
      }, {passive: false});

      this.scrubberEl.addEventListener('dblclick', (evt) => {
        if (evt.button !== 0 || evt.target.closest('[data-focus-mid]')) return;
        const ratio = this.getTrackRatioFromClientX(evt.clientX);
        let targetTs = Math.floor(this.startTs + ratio * this.spanSec);
        targetTs = this.snapToNearestIfEmpty(targetTs);
        this.setCurrentTimestamp(targetTs);
        this.onSeek(targetTs, false);
        if (!this.isPlaying) {
          this.onPlayToggle();
        }
      });

      this.scrubberEl.addEventListener('mousedown', (evt) => {
        if (evt.button !== 0 || evt.target.closest('[data-focus-mid]')) return;
        this.isDragging = true;
        this.dragMoved = false;
        this.dragStartX = evt.clientX;
        this.dragStartWindowStart = this.startTs;
        this.scrubberEl.classList.add('is-dragging');
      });

      window.addEventListener('mousemove', (evt) => {
        if (!this.isDragging) return;
        const dx = evt.clientX - this.dragStartX;
        if (Math.abs(dx) > 4) this.dragMoved = true;
        if (this.dragMoved) {
          const laneEl = this.scrubberEl.querySelector('.ws-tl-lane') || this.scrubberEl;
          const rect = laneEl.getBoundingClientRect();
          const deltaSec = Math.round((dx / Math.max(1, rect.width)) * this.spanSec);
          this.startTs = this.dragStartWindowStart - deltaSec;
          this.endTs = this.startTs + this.spanSec;
          this.scheduleRender();
        }
      });

      window.addEventListener('mouseup', () => {
        if (!this.isDragging) return;
        this.isDragging = false;
        this.scrubberEl.classList.remove('is-dragging');
        if (this.dragMoved) this.onRangeChange(this.startTs, this.endTs);
      });

      this.scrubberEl.addEventListener('mousemove', (evt) => {
        if (!this.hoverTipEl) return;
        const laneEl = this.scrubberEl.querySelector('.ws-tl-lane') || this.scrubberEl;
        const laneRect = laneEl.getBoundingClientRect();
        const scrubRect = this.scrubberEl.getBoundingClientRect();
        const ratio = Math.max(0, Math.min(1, (evt.clientX - laneRect.left) / Math.max(1, laneRect.width)));
        const hoverTs = Math.floor(this.startTs + ratio * this.spanSec);
        const hd = new Date(hoverTs * 1000);
        const segEl = evt.target.closest('.workspace-timeline-seg');
        const extraTitle = segEl && segEl.dataset.tip ? (' — ' + segEl.dataset.tip) : '';
        this.hoverTipEl.textContent =
          String(hd.getDate()).padStart(2, '0') + '.' + String(hd.getMonth() + 1).padStart(2, '0') + ' ' + hd.toLocaleTimeString() + extraTitle;
        const leftPx = Math.max(50, Math.min(scrubRect.width - 50, evt.clientX - scrubRect.left));
        this.hoverTipEl.style.left = leftPx + 'px';
        this.hoverTipEl.style.opacity = '1';
      });

      this.scrubberEl.addEventListener('mouseleave', () => {
        if (this.hoverTipEl) this.hoverTipEl.style.opacity = '0';
      });

      this.scrubberEl.addEventListener('click', (evt) => {
        if (evt.target.closest('[data-focus-mid]')) return;
        if (this.dragMoved) {
          this.dragMoved = false;
          return;
        }
        const ratio = this.getTrackRatioFromClientX(evt.clientX);
        let targetTs = Math.floor(this.startTs + ratio * this.spanSec);
        targetTs = this.snapToNearestIfEmpty(targetTs);
        this.setCurrentTimestamp(targetTs);
        this.onSeek(targetTs, false);
      });
    }
  }
  snapToNearestIfEmpty(targetTs) {
    const activeEvents = this.events.filter((ev) => this.selectedMonitors.has(ev.mid) && this.matchesAlarmFilter(ev));
    if (!activeEvents.length) return targetTs;
    const hit = activeEvents.some((ev) => targetTs >= ev.start && targetTs <= ev.end);
    if (hit) return targetTs;
    let nearest = null;
    let bestDist = Infinity;
    for (let i = 0; i < activeEvents.length; i++) {
      const ev = activeEvents[i];
      const dist = Math.min(Math.abs(ev.start - targetTs), Math.abs(ev.end - targetTs));
      if (dist < bestDist) {
        bestDist = dist;
        nearest = ev;
      }
    }
    return nearest ? nearest.start : targetTs;
  }

  setSpan(newSpanSec, anchorTs = this.currentTs) {
    const clamped = Math.max(this.minSpanSec, Math.min(this.maxSpanSec, Math.round(newSpanSec)));
    const ratio = (anchorTs - this.startTs) / Math.max(1, this.spanSec);
    const safeRatio = (ratio >= 0 && ratio <= 1) ? ratio : 0.5;
    this.spanSec = clamped;
    if (this.spanSelect) {
      const opt = Array.from(this.spanSelect.options).find((o) => parseInt(o.value, 10) === clamped);
      if (opt) this.spanSelect.value = String(clamped);
    }
    this.startTs = Math.floor(anchorTs - safeRatio * this.spanSec);
    this.endTs = this.startTs + this.spanSec;
    this.render();
    this.onRangeChange(this.startTs, this.endTs);
  }

  zoomBy(factor, anchorTs = this.currentTs) {
    this.setSpan(this.spanSec * factor, anchorTs);
  }
  panBy(fraction) {
    const shift = Math.round(this.spanSec * fraction);
    this.startTs += shift;
    this.endTs += shift;
    this.render();
    this.onRangeChange(this.startTs, this.endTs);
  }

  centerOn(ts, notifyRange = false) {
    this.currentTs = ts;
    this.startTs = ts - Math.floor(this.spanSec / 2);
    this.endTs = this.startTs + this.spanSec;
    this.syncDateInput(ts);
    this.render();
    if (notifyRange) this.onRangeChange(this.startTs, this.endTs);
  }

  updateCursorOnly() {
    const dCurr = new Date(this.currentTs * 1000);
    if (this.tsLabelEl) {
      this.tsLabelEl.textContent = dCurr.toLocaleDateString() + ' ' + dCurr.toLocaleTimeString();
    }
    if (typeof this.syncDateInput === 'function') {
      this.syncDateInput(this.currentTs);
    }
    if (this.cursorEl && this.scrubberEl) {
      const totalSpan = Math.max(60, this.endTs - this.startTs);
      const cursorPct = (this.currentTs - this.startTs) / totalSpan;
      if (cursorPct >= 0 && cursorPct <= 1) {
        const laneEl = this.scrubberEl.querySelector('.ws-tl-lane');
        const scrubRect = this.scrubberEl.getBoundingClientRect();
        const laneRect = laneEl ? laneEl.getBoundingClientRect() : scrubRect;
        const laneOffsetPx = Math.max(0, laneRect.left - scrubRect.left);
        const laneWidthPx = Math.max(1, laneRect.width);
        this.cursorEl.style.display = 'block';
        this.cursorEl.style.left = (laneOffsetPx + cursorPct * laneWidthPx).toFixed(1) + 'px';
      } else {
        this.cursorEl.style.display = 'none';
      }
    }
  }

  setCurrentTimestamp(ts, allowAutoCenter = this.autoCenterOnCursor) {
    this.currentTs = ts;
    if ((allowAutoCenter || this.isPlaying) && (ts < this.startTs || ts > this.endTs)) {
      this.startTs = ts - Math.floor(this.spanSec * 0.15);
      this.endTs = this.startTs + this.spanSec;
      this.onRangeChange(this.startTs, this.endTs);
    } else {
      this.updateCursorOnly();
      return;
    }
    this.render();
  }

  setPlaying(playing) {
    this.isPlaying = Boolean(playing);
    const icon = this.playBtn ? this.playBtn.querySelector('.material-icons') : null;
    if (icon) icon.textContent = this.isPlaying ? 'pause' : 'play_arrow';
  }

  setEvents(events) {
    this.events = Array.isArray(events) ? events : [];
    this.events.sort((a, b) => a.start - b.start);
    this.eventsByMid = new Map();
    for (let i = 0; i < this.events.length; i++) {
      const ev = this.events[i];
      let arr = this.eventsByMid.get(ev.mid);
      if (!arr) {
        arr = [];
        this.eventsByMid.set(ev.mid, arr);
      }
      arr.push(ev);
    }
    this.scheduleRender();
  }
  scheduleRender() {
    if (this.renderRafId !== null) return;
    this.renderRafId = requestAnimationFrame(() => {
      this.renderRafId = null;
      this.render();
    });
  }
  setSelectedMonitors(selectedSet) {
    const prevKey = Array.from(this.selectedMonitors).sort().join(',');
    const nextKey = Array.from(selectedSet).sort().join(',');
    this.selectedMonitors = new Set(selectedSet);
    if (this.focusedMonitorId && !this.selectedMonitors.has(this.focusedMonitorId)) {
      this.focusedMonitorId = null;
      this.alarmFilter = 'all';
    }
    if (prevKey !== nextKey) {
      this.render();
    }
  }

  syncDateInput(ts) {
    if (!this.dtInput) return;
    const d = new Date(ts * 1000);
    this.dtInput.value = new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
  }

  chooseTickStep() {
    const laneEl = this.scrubberEl ? (this.scrubberEl.querySelector('.ws-tl-lane') || this.scrubberEl) : null;
    const widthPx = (laneEl && laneEl.clientWidth > 0) ? laneEl.clientWidth : 800;
    const maxTicks = Math.max(2, Math.floor(widthPx / 92));
    const minStep = Math.ceil(this.spanSec / maxTicks);
    const niceSteps = [60, 120, 300, 600, 900, 1800, 3600, 7200, 10800, 21600, 43200, 86400, 259200, 604800, 1296000, 2592000, 5184000, 7776000, 15552000, 31536000];
    for (let i = 0; i < niceSteps.length; i++) {
      if (niceSteps[i] >= minStep) return niceSteps[i];
    }
    return niceSteps[niceSteps.length - 1];
  }

  coalesceTrackEvents(eventsList, totalSpan, isAlarmLayer) {
    const laneEl = this.scrubberEl ? (this.scrubberEl.querySelector('.ws-tl-lane') || this.scrubberEl) : null;
    const laneWidthPx = (laneEl && laneEl.clientWidth > 0) ? laneEl.clientWidth : 900;
    const secPerPx = totalSpan / Math.max(100, laneWidthPx);
    const mergeGapSec = Math.max(2, secPerPx * 2.5);

    const filtered = [];
    for (let i = 0; i < eventsList.length; i++) {
      const ev = eventsList[i];
      if (Boolean(ev.alarm) !== isAlarmLayer) continue;
      if (ev.end <= this.startTs || ev.start >= this.endTs) continue;
      filtered.push({
        start: Math.max(this.startTs, ev.start),
        end: Math.min(this.endTs, ev.end),
        alarm: isAlarmLayer,
        mid: ev.mid,
        cause: ev.cause || '',
        count: 1,
      });
    }
    if (filtered.length <= 1) return filtered;

    // Already pre-sorted by start in setEvents()
    const merged = [filtered[0]];
    for (let i = 1; i < filtered.length; i++) {
      const cur = filtered[i];
      const prev = merged[merged.length - 1];
      const prevWidthPx = (prev.end - prev.start) / secPerPx;
      const curWidthPx = (cur.end - cur.start) / secPerPx;
      if (cur.start <= prev.end + mergeGapSec && (prevWidthPx < 5 || curWidthPx < 5)) {
        if (cur.end > prev.end) prev.end = cur.end;
        prev.count += 1;
        if (prev.mid !== cur.mid) prev.mid = 0;
      } else {
        merged.push(cur);
      }
    }
    return merged;
  }

  buildSegmentsHtml(eventsList, totalSpan, showMonitorLabel = false) {
    const baseMerged = this.coalesceTrackEvents(eventsList, totalSpan, false);
    const alarmMerged = this.coalesceTrackEvents(eventsList, totalSpan, true);
    const combined = baseMerged.concat(alarmMerged);

    let segsHtml = '';
    for (let i = 0; i < combined.length; i++) {
      const ev = combined[i];
      const leftPct = ((ev.start - this.startTs) / totalSpan) * 100;
      const widthPct = Math.max(ev.alarm ? 0.35 : 0.25, ((ev.end - ev.start) / totalSpan) * 100);
      const cls = (ev.alarm ? 'workspace-timeline-seg is-alarm' : 'workspace-timeline-seg') + (widthPct >= 0.45 ? ' has-seam' : '');
      const dur = Math.max(1, ev.end - ev.start);
      const monInfo = (ev.mid && typeof monitors !== 'undefined') ? monitors.find((m) => parseInt(m.id, 10) === ev.mid) : null;
      const monTitle = showMonitorLabel && monInfo ? ('#' + ev.mid + ' ' + monInfo.name + ': ') : '';
      const countPart = ev.count > 1 ? (' (' + ev.count + ' events)') : '';
      const causePart = (ev.count === 1 && ev.cause) ? (' [' + ev.cause + ']') : '';
      const tip = (monTitle + (ev.alarm ? 'ALARM ' : '') + dur + 's' + countPart + causePart).replace(/"/g, '&quot;');
      segsHtml += '<div class="' + cls + '" data-tip="' + tip + '" style="left:' + leftPct.toFixed(3) + '%;width:' + widthPct.toFixed(3) + '%"></div>';
    }
    return segsHtml;
  }
  render() {
    const dCurr = new Date(this.currentTs * 1000);
    if (this.tsLabelEl) this.tsLabelEl.textContent = dCurr.toLocaleDateString() + ' ' + dCurr.toLocaleTimeString();
    if (!this.ticksEl || !this.tracksEl || !this.cursorEl) return;

    const totalSpan = Math.max(60, this.endTs - this.startTs);
    const visibleEvents = this.events.filter((ev) => this.selectedMonitors.has(ev.mid) && this.matchesAlarmFilter(ev));
    const totalIdsInView = new Set();
    const alarmIdsInView = new Set();
    for (let i = 0; i < visibleEvents.length; i++) {
      const ev = visibleEvents[i];
      if (ev.end < this.startTs || ev.start > this.endTs) continue;
      if (this.focusedMonitorId && ev.mid !== this.focusedMonitorId) continue;
      const evKey = ev.id ? String(ev.id) : (ev.mid + ':' + (ev.evStart || ev.start));
      totalIdsInView.add(evKey);
      if (ev.alarm) alarmIdsInView.add(evKey);
    }
    if (this.totalBadgeEl) this.totalBadgeEl.textContent = String(totalIdsInView.size);
    if (this.alarmBadgeEl) this.alarmBadgeEl.textContent = String(alarmIdsInView.size);

    const orderedMonitors = [];
    if (typeof monitors !== 'undefined' && Array.isArray(monitors)) {
      for (let i = 0; i < monitors.length; i++) {
        const m = monitors[i];
        if (!m) continue;
        const mid = parseInt(m.id, 10);
        if (this.selectedMonitors.has(mid)) orderedMonitors.push({id: mid, name: m.name || ('Monitor ' + mid)});
      }
    }

    const spanText = (typeof zmFormatDuration === 'function') ? zmFormatDuration(totalSpan) : (typeof secsToTime === 'function' ? secsToTime(totalSpan) : '');
    const summaryBase = this.focusedMonitorId ? ('Filter: #' + this.focusedMonitorId) : 'All';
    const summaryLabel = spanText ? (summaryBase + ' · ' + spanText) : summaryBase;
    let tracksHtml = '<div class="ws-tl-row is-summary"><span id="wsTlSummaryLabel" class="ws-tl-label" title="' + summaryLabel.replace(/"/g, '&quot;') + '">' + summaryLabel + '</span><div class="ws-tl-lane">' + this.buildSegmentsHtml(visibleEvents, totalSpan, true) + '</div></div>';
    if (this.multiTrackExpanded && orderedMonitors.length > 0) {
      for (let i = 0; i < orderedMonitors.length; i++) {
        const mon = orderedMonitors[i];
        const monEvents = (this.eventsByMid.get(mon.id) || []).filter((ev) => this.matchesAlarmFilter(ev));
        const hasAlarm = monEvents.some((ev) => ev.alarm && ev.end >= this.startTs && ev.start <= this.endTs);
        const rowCls = 'ws-tl-row' + (this.focusedMonitorId === mon.id ? ' is-focused' : '') + (hasAlarm ? ' has-alarm' : '');
        tracksHtml += '<div class="' + rowCls + '"><button type="button" id="wsTlTrackLabel' + mon.id + '" class="ws-tl-label" data-focus-mid="' + mon.id + '" data-on-click-this="wsTlFocusMonitorClick" title="#' + mon.id + ' ' + mon.name.replace(/"/g, '&quot;') + '">#' + mon.id + ' ' + mon.name + '</button><div class="ws-tl-lane">' + this.buildSegmentsHtml(monEvents, totalSpan, false) + '</div></div>';
      }
    }
    this.tracksEl.innerHTML = tracksHtml;
    if (typeof dataOnClickThis === 'function') dataOnClickThis();

    const laneEl = this.scrubberEl.querySelector('.ws-tl-lane');
    const scrubRect = this.scrubberEl.getBoundingClientRect();
    const laneRect = laneEl ? laneEl.getBoundingClientRect() : scrubRect;
    const laneOffsetPx = Math.max(0, laneRect.left - scrubRect.left);
    const laneWidthPx = Math.max(1, laneRect.width);
    this.ticksEl.style.left = laneOffsetPx + 'px';
    this.ticksEl.style.width = laneWidthPx + 'px';

    const step = this.chooseTickStep();
    const tzOffsetSec = new Date(this.startTs * 1000).getTimezoneOffset() * 60;
    const firstTick = Math.ceil((this.startTs - tzOffsetSec) / step) * step + tzOffsetSec;
    let ticksHtml = '';
    let prevDay = null;
    for (let ts = firstTick; ts <= this.endTs; ts += step) {
      const pct = ((ts - this.startTs) / totalSpan) * 100;
      if (pct > 90) continue;
      const d = new Date(ts * 1000);
      const dayNum = d.getDate();
      const mmStr = String(d.getMonth() + 1).padStart(2, '0');
      const ddmm = String(dayNum).padStart(2, '0') + '.' + mmStr;
      const hhmm = String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0');
      const isDayBoundary = (prevDay === null || dayNum !== prevDay);
      prevDay = dayNum;
      let labelHtml;
      if (step >= 2592000) {
        labelHtml = '<strong>' + mmStr + '.' + String(d.getFullYear()).slice(-2) + '</strong>';
      } else if (step >= 86400) {
        labelHtml = '<strong>' + ddmm + '</strong>';
      } else {
        labelHtml = isDayBoundary ? ('<strong>' + ddmm + '</strong> ' + hhmm) : hhmm;
      }
      ticksHtml += '<div class="workspace-timeline-tick' + (isDayBoundary ? ' is-day-start' : '') + '" style="left:' + pct.toFixed(2) + '%">' + labelHtml + '</div>';
    }
    this.ticksEl.innerHTML = ticksHtml;

    const cursorPct = (this.currentTs - this.startTs) / totalSpan;
    if (cursorPct >= 0 && cursorPct <= 1) {
      this.cursorEl.style.display = 'block';
      this.cursorEl.style.left = (laneOffsetPx + cursorPct * laneWidthPx).toFixed(1) + 'px';
    } else {
      this.cursorEl.style.display = 'none';
    }
  }
}

function wsTlActionClick(el) {
  if (!workspaceTimeline || !el) return;
  const act = el.getAttribute('data-tl-act');
  if (act === 'pan-left') workspaceTimeline.panBy(-0.35);
  else if (act === 'pan-right') workspaceTimeline.panBy(0.35);
  else if (act === 'zoom-in') workspaceTimeline.zoomBy(0.5, workspaceTimeline.currentTs);
  else if (act === 'zoom-out') workspaceTimeline.zoomBy(2.0, workspaceTimeline.currentTs);
  else if (act === 'prev-alarm') workspaceTimeline.jumpToAlarm(-1);
  else if (act === 'next-alarm') workspaceTimeline.jumpToAlarm(1);
  else if (act === 'toggle-jump-mode') {
    workspaceTimeline.jumpToEventStart = !workspaceTimeline.jumpToEventStart;
    el.textContent = workspaceTimeline.jumpToEventStart ? 'Event' : 'Alarm';
    el.classList.toggle('btn-outline-danger', !workspaceTimeline.jumpToEventStart);
    el.classList.toggle('btn-outline-secondary', workspaceTimeline.jumpToEventStart);
  } else if (act === 'toggle-tracks') {
    workspaceTimeline.multiTrackExpanded = !workspaceTimeline.multiTrackExpanded;
    if (workspaceTimeline.panelEl) {
      workspaceTimeline.panelEl.classList.toggle('ws-tl-multitrack', workspaceTimeline.multiTrackExpanded);
    }
    workspaceTimeline.render();
  }
}
function wsTlSpanChange(el) {
  if (workspaceTimeline && el) workspaceTimeline.setSpan(parseInt(el.value, 10) || 86400, workspaceTimeline.currentTs);
}
function wsTlDateChange(el) {
  const parsed = el ? Date.parse(el.value) : NaN;
  if (workspaceTimeline && !Number.isNaN(parsed)) {
    const ts = Math.floor(parsed / 1000);
    workspaceTimeline.centerOn(ts, true);
    workspaceTimeline.onSeek(ts, true);
  }
}
function wsTlSpeedChange(el) {
  if (workspaceTimeline && el) {
    workspaceTimeline.speed = parseInt(el.value, 10) || 1;
    workspaceTimeline.onSpeedChange(workspaceTimeline.speed);
  }
}
function wsTlPlayToggleClick() {
  if (workspaceTimeline) workspaceTimeline.onPlayToggle();
}
function wsTlFocusMonitorClick(el) {
  if (!workspaceTimeline || !el) return;
  const mid = parseInt(el.getAttribute('data-focus-mid'), 10);
  workspaceTimeline.focusedMonitorId = (workspaceTimeline.focusedMonitorId === mid) ? null : mid;
  workspaceTimeline.render();
}
function wsTlAlarmFilterChange(el) {
  if (!workspaceTimeline || !el) return;
  workspaceTimeline.alarmFilter = el.value || 'all';
  workspaceTimeline.render();
}
