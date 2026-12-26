var ProbeResults = {};
var table = null;

// The IP Address column is text, which the table would put "192.168.1.100"
// before "192.168.1.20". Digits are compared as numbers.
function ipAddressSorter(a, b) {
  return String(a ?? '').localeCompare(String(b ?? ''), undefined, {numeric: true});
}

function ajaxRequest(params) {
  return probe(params);
}

function probe(params) {
  if (params.data && params.data.filter) {
    params.data.advsearch = params.data.filter;
    delete params.data.filter;
  }
  $j('#toolbar input, #toolbar select').each(function(index) {
    const el = $j(this);
    const name = el.attr('name');
    if (name) {
      params.data[name] = el.val();
      // The password is sent with the request but not kept in a cookie.
      if (name != 'probe_password') setCookie('addMonitors'+name, el.val(), 3600);
    }
  });
  if (zmAuth.relay) params.data['auth_relay'] = zmAuth.relay;

  $j.ajax({
    url: thisUrl + '?view=request&request=add_monitors&action=probe',
    data: params.data,
    timeout: 0,
    success: function(data) {
      if (data.result == 'Error') {
        table.bootstrapTable('hideLoading');
        alert(data.message);
        return;
      }

      if (data.Streams && data.Streams.length) {
        const rows = decorateStreams(data.Streams);
        // rearrange the result into what bootstrap-table expects
        params.success({total: rows.length, totalNotFiltered: rows.length, rows: rows});
      } else {
        params.success({total: 0, totalNotFiltered: 0, rows: []});
      }
    },
    error: function(jqXHR) {
      table.bootstrapTable('hideLoading');
      console.log("error", jqXHR);
      //logAjaxFail(jqXHR);
      //$j('#eventTable').bootstrapTable('refresh');
    }
  });
}

// Add the buttons/Thumbnail columns bootstrap-table expects and remember each
// stream by url so addMonitor() can find it. Shared by the network probe and
// the CSV import.
function streamKey(stream) {
  // Remote cameras only have a relative Path, so the same url can belong to several hosts.
  const monitor = stream.camera && stream.camera.monitor;
  return (monitor && monitor.Host ? monitor.Host + '|' : '') + stream.url;
}

function decorateStreams(streams) {
  const rows = [];
  const seen = {};
  for (const i in streams) {
    const stream = streams[i];
    let key = streamKey(stream);
    // A CSV can list the same url on several rows with different names, so keep each row's own entry.
    if (seen[key]) key += '#' + i;
    seen[key] = true;
    if (stream.Monitor) {
      stream.buttons = '<input type="button" value="Edit" data-on-click-this="addMonitor" data-url="'+escapeHTML(key)+'"/>';
    } else if (stream.url && user.Monitors == 'Create') {
      stream.buttons = '<input type="button" value="Add" data-on-click-this="addMonitor" data-url="'+escapeHTML(key)+'"/>';
    }
    if (ZM_WEB_LIST_THUMBS && stream.camera && stream.camera.mjpegstream) {
      // The image proxy requires the CSRF token since it is exempt from the POST check.
      let src = '?view=image&proxy='+encodeURIComponent(stream.camera.mjpegstream);
      // A camera that already has a monitor is fetched with its Verify TLS setting.
      if (stream.Monitor && stream.Monitor.Id) src += '&mid='+encodeURIComponent(stream.Monitor.Id);
      if (ZM_ENABLE_CSRF_MAGIC === '1') src += '&'+csrfMagicName+'='+encodeURIComponent(csrfMagicToken);
      stream.Thumbnail = '<img src="'+src+'" width="'+ZM_WEB_LIST_THUMB_WIDTH+'"/>';
    }
    if (stream.url) {
      ProbeResults[key] = stream;
    }
    rows.push(stream);
  } // end for each Stream
  return rows;
}

function onvif_probe() {
}

function addMonitor(btn) {
  url = btn.getAttribute('data-url');
  if (!url) {
    window.location.assign('?view=monitor');
    return;
  }
  if (!ProbeResults[url]) {
    alert("Monitor for url " + url + " not found in probe results." );
    return;
  }
  const Stream = ProbeResults[url];
  if (Stream.Monitor) {
    urlString = '?view=monitor&mid='+Stream.Monitor.Id;
  } else {
    const Monitor = Stream.camera.monitor;
    urlString = '?view=monitor&newMonitor[Path]='+encodeURIComponent(Stream.url);
    keys = Object.keys( Monitor );
    for (i in Monitor) {
      if (!Monitor[i]) continue;
      if (Monitor[i] == 'null') {
        Monitor[i]='';
      }
      urlString += '&newMonitor['+i+']='+encodeURIComponent(Monitor[i]);
    }
  }
  window.location.assign(urlString);
}

function import_csv() {
  const form = $j('#importModalForm')[0];
  const formData = new FormData(form);

  // Use fetch, not $j.ajax: csrf-magic.js overrides XMLHttpRequest.send and does
  // `csrfMagicName + '=' + token + '&' + data`, which stringifies a FormData body
  // to "[object FormData]" and drops the uploaded file, so the backend sees no
  // file. fetch is not wrapped by csrf-magic. The __csrf_magic hidden input is
  // part of the form, so FormData(form) still carries the token as a real
  // multipart field.
  fetch(thisUrl+'?view=request&request=add_monitors&action=import', {
    method: 'POST',
    body: formData,
  })
      .then((resp) => resp.json())
      .then((data) => {
        if (data.result == 'Error') {
          alert(data.message);
          return;
        }
        $j('#ImportMonitorsModal').modal('hide');
        const rows = decorateStreams(data.Streams ? data.Streams : []);
        table.bootstrapTable('load', {total: rows.length, totalNotFiltered: rows.length, rows: rows});
      })
      .catch(logAjaxFail);
}

function importMonitors() {
}

function initPage() {
  table = $j('#AddMonitorsTable');
  // Init the bootstrap-table
  table.bootstrapTable({icons: icons,
    onPostBody: function() {
      dataOnClickThis();
    }
  });
  table.bootstrapTable('resetSearch');
  // The table is initially given a hidden style, so now that we are done rendering, show it
  table.show();
  $j('#url').on('input', probe);

  // Manage the EDIT button
  $j('#importBtn').on('click', function onEditClick(evt) {
    evt.preventDefault();
    $j.ajax({
      method: 'GET',
      timeout: 0,
      url: thisUrl + '?request=modal&modal=add_monitors_import',
      success: function(data) {
        insertModalHtml('ImportMonitorsModal', data.html);
        $j('#ImportMonitorsModal').modal('show');
        // Manage the Save button
        $j('#importSubmitBtn').click(function(evt) {
          evt.preventDefault();
          import_csv();
        });
      },
      error: logAjaxFail
    });
  });
  $j('#toolbar input').on('change', function() {
    table.bootstrapTable('resetSearch');
    table.bootstrapTable('refresh');
  });
  $j('#toolbar select').on('change', function() {
    table.bootstrapTable('resetSearch');
    table.bootstrapTable('refresh');
  });
}

$j(document).ready(initPage);
