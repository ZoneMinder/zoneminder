
.. _source_tab:

Source Tab
----------

The Source tab contains parameters related to the video stream as well as selection of capture and decode methods. The parameters listed in the Source tab depend on the **Source Type** specified in the General tab. 

For documentation purposes we have split the Source tab information into two parts:

- **Common Source Parameters**: All source types except Web Site contain these listed parameters. They are shown in the :ref:`common_source_parameters` section just below and can be entered first.
- **Specific Source Parameters**: Each source type has a dedicated section that contains their unique parameters. The common source parameters are not listed again in these sections.

.. _common_source_parameters:

Common Source Parameters
^^^^^^^^^^^^^^^^^^^^^^^^

.. figure:: images/define-monitor-source.png

    Common Parameters for all Source Types (other than Web Site)

- **Capturing**

    - **None**: The ZoneMinder Capture daemon (zmc) is disabled. Event recording is not possible.
    - **On Demand**: The ZoneMinder Capture daemon (zmc) is enabled but will wait for a viewer to start the stream capture. Viewer is defined as either a live view, thumbnail or RTSP server connection. An alarm on a linked monitor also starts capture. A trigger sent through ``zmtrigger.pl`` does not, so use **Always** for a monitor that records on triggers.
    - **Always**: This is the normal mode of operation.  A ZoneMinder Capture daemon (zmc) will run and constantly capture video.

- **Decoding**: Which frames are turned into pictures. Decoding costs CPU. Motion detection, live viewing and thumbnails need decoded pictures.

    - **None**: No frames are decoded. Live view and thumbnails are not available, and there is no motion detection.
    - **On Demand**: One picture is decoded at start, then frames are decoded only while someone is watching.
    - **KeyFrames Only**: Only keyframes are decoded. The viewing frame rate depends on the camera's keyframe interval and is usually very low.
    - **Keyframes + Ondemand**: Keyframes are always decoded, and every frame is decoded while someone is watching.
    - **Always**: Every frame is decoded. This is the setting to use for motion detection, unless **Analysis Source** is *Secondary*.

- **Target colorspace**: The colour depth of the captured image. It has no effect on the camera. The editor marks this setting as deprecated; leave it at the default unless you have a reason to change it.

    - **32 bit colour**: The default setting. Most modern cameras support 32 bit color depth.
    - **24 bit colour**: Try this setting for older cameras if 32 bit is not supported.
    - **8 bit greyscale**: For non-color streams. This can reduce both CPU and storage requirements.

- **Capture Resolution**: Resolution is the size in pixels of the video stream provided by the camera. It is important that the entered capture resolution matches the camera stream. The pulldown menu contains most commonly used resolutions up to 4K and is the recommended way to enter resolution. Resolution can also be entered manually if necessary.

  *Ffmpeg* monitors can leave this to ZoneMinder. With **Auto** chosen in the pulldown, as it is for a new monitor, ``zmc`` takes the resolution from the camera the first time it connects, and again if the camera's resolution changes later. Such a change ends the current event and starts a new one at the new resolution. To record at a lower resolution than the camera sends, choose a size from the pulldown, or **Custom** and enter the size you want. A size entered by hand never changes by itself. While **Auto** is chosen the size fields are empty, and show the last resolution the camera sent in grey. Until the camera has been reached, the monitor has no resolution and its zones can't be edited.
- **Preserve Aspect Ratio**: Enable this checkbox to ensure that the width preserves ratio to the height, or vice versa. Enter either width or height and the other dimension will be calculated. The default ratio is 4:3 but can be amended globally via the :guilabel:`Options` -> :guilabel:`Config` -> :guilabel:`DEFAULT_ASPECT_RATIO` setting.
- **Orientation**: Use this option if the camera stream is not oriented as desired and cannot be changed directly in the camera firmware. Usually this is needed when the camera is not installed with correct physical orientation. This incurs an additional processing overhead in ZoneMinder. Remember to swap the height and width fields so that they apply correctly after rotation.
- **Deinterlacing**: Only required for processing streams from interlaced sources so that the video is converted to progressive frames. Select the desired deinterlacing type from the dropdown menu.
- **Maximum FPS**: For modern streaming IP cameras, *do not use this field to reduce the frame rate*. It is recommended to leave this blank which implies no Maximum FPS limit. ZoneMinder will use the FPS as provided from the camera stream. This option is only useful for local devices or older IP cameras that support snapshot mode.
- **Alarm Maximum FPS**: For modern streaming IP cameras, *do not use this field to reduce the frame rate*. It is recommended to leave this blank which implies no Alarm Maximum FPS limit. ZoneMinder will use the FPS as provided from the camera stream. This option is only useful for local devices or older IP cameras that support snapshot mode.

.. warning:: Do not use the Maximum FPS parameters unless you know what you are doing. Setting these parameters may have undesirable results for network IP cameras.

Source Tab for FFmpeg
^^^^^^^^^^^^^^^^^^^^^

    This is the **recommended** source type for most modern networked IP cameras.

.. figure:: images/define-monitor-source-ffmpeg.png

    Source Tab for FFmpeg

Listed below are the parameters unique to FFmpeg Source. Please also see :ref:`common_source_parameters` section above for information related to the common source parameters which also need to be entered.

- **Source Path**: Use this field to enter the full URL of the camera stream or file. ``v4l2:///dev/video0`` reads a local video device through FFmpeg. There are several methods to learn the URL of a camera:

    - Camera user manual or manufacturer support website
    - Use ONVIF Probe feature in ZoneMinder by clicking on the related button
    - Look for the camera in the `ZoneMinder Hardware Compatibility wiki <https://wiki.zoneminder.com/Hardware_Compatibility_List>`__
    - Look for the camera or ask questions in the `ZoneMinder Hardware Compatibility Forum <https://forums.zoneminder.com/viewforum.php?f=10&sid=1778ce18ebd267e36da01158e502cd11>`__
    - Use a third party website with camera database such as `Camera Connection Database <https://www.ispyconnect.com/cameras>`__

- **Username**: The username for the camera stream. A username typed in the URL may be moved into this field.
- **Password**: The password for the camera stream. A password typed in the URL may be moved into this field. ZoneMinder adds these to the URL only when the URL has none of its own.
- **Method**:

    - **TCP**: This is the default and preferred option. TCP is a reliable but slower protocol as it has more overhead. Some older cameras do not support it.
    - **UDP**: UDP is a faster but less reliable protocol. Some cameras will display smearing effects due to lost or out of order packets. These can be fixed by either using TCP, or specifying ``reorder_queue_size=xx`` in Options.
    - **UDP Multicast**: Multicast is when the camera broadcasts the video once on the network and ZoneMinder subscribes to and receives the video. This is more efficient when there are multiple viewers.
    - **HTTP Tunnel**: Tunnel RTSP over HTTP.

- **Options**: Settings passed to the FFmpeg libraries, written as ``name=value`` pairs separated by commas or new lines, for example ``reorder_queue_size=200,allowed_media_types=video``. These are not ``ffmpeg`` command line flags, and the editor will not save an entry it cannot read. ZoneMinder also handles these itself:

    - ``loop=1``: when a video file reaches its end, start it again.
    - ``realtime=1`` (or ``re=1``): read a file at its own frame rate instead of as fast as possible.
    - ``input_format=name``: force the FFmpeg input format, like ``ffmpeg -f``. It does not apply to ``v4l2:`` sources.

- **Source Second Path**: A second stream for this Monitor, normally the camera's low resolution sub stream. ``zmc`` can run motion detection on it (see **Analysis Source** below), and go2rtc and RTSP2Web can show it. ``zmc`` also relays it on a stream socket of its own, so a consumer that wants a smaller picture, such as a grid of live views, can take it in place of the main stream. See :doc:`/stream_socket`.
- **Analysis Source**: On the Analysis tab, shown when Source Second Path is set. *Primary* (the default) runs motion detection on the main stream. *Secondary* runs it on the **Source Second Path** stream while events still record the main stream, with the same pre and post event buffers. Decoding a low resolution sub stream costs much less CPU than decoding a high resolution main stream. ``zmc`` keeps the secondary stream open while the monitor is analysing.

    - Set **Decoding** to *On Demand* or *Keyframes + Ondemand*. The main stream is then decoded in full only while someone watches it live, and at keyframes otherwise, which still gives full resolution snapshot and alarm images. With *Always* the main stream is decoded anyway and little is saved.
    - Zones keep their place in the picture: they are scaled to the secondary stream's size, and the statistics stored with events are scaled back to the monitor's. A zone drawn in pixels is scaled the same way. The smaller frames show less detail and blobs merge sooner, so thresholds may need adjusting.
    - The secondary stream should show the same view as the main stream. ZoneMinder warns in the log when its shape differs from the monitor's; a cropped sub stream puts zones in the wrong place. A secondary stream larger than the monitor is not used.
    - Privacy zones apply to the secondary stream too.
    - Analysis images (with SaveJPEGs) are at the secondary stream's size.
    - If the secondary stream stops sending frames, motion detection moves to the main stream, which is then decoded in full from its next keyframe, and returns to the secondary stream once it is back. Both changes are logged. The move is immediate when the stream closes and takes up to 3 seconds when it stays open and goes quiet.
    - The setting takes effect when the monitor is saved. It needs a monitor with source type FFmpeg and a **Source Second Path**; without them ``zmc`` logs a warning and analyses the main stream.
    - Earlier versions stored this setting and ignored it. A monitor that already has it set to *Secondary* starts analysing its secondary stream after the upgrade.
    - Secondary frames are matched to main stream packets by the time they arrived. When both RTSP streams carry the camera's own clock in their RTCP sender reports, and the two agree, ``zmc`` matches by the camera's time instead, so a main stream that arrives later than the secondary stream still lines up. It falls back to arrival time when that clock is missing or unreliable and logs each change; the camera's date does not need to be right. Some cameras ship with RTCP turned off and send no sender reports until it is turned on for each stream (on Hikvision cameras it is a setting of each stream channel). Matching then stays on arrival time, which ``zmc`` notes once in its debug log.
    - A zone's filter size (*Filter Width* and *Filter Height*) is in pixels and is scaled with the frame. At less than half the monitor's width the usual 3x3 filter becomes 1x1 and no longer removes anything. Each pixel of the smaller frame already stands for several of the monitor's, so single-pixel noise is averaged away before it is compared.

- **Decoder**: Selection of the FFmpeg decoder. In most cases leave at the default Auto setting. The pulldown menu lists the available decoders.
- **Decoder HW Accel Name**: Decode on a GPU. Leave it empty to decode in software. Typical values are ``vaapi`` for Intel graphics and ``cuda`` for NVIDIA. Run ``ffmpeg -hwaccels`` to see what your FFmpeg supports. You can give a comma separated list, such as ``cuda,vaapi``, which is tried in order. ``auto`` tries every method FFmpeg knows. If none of the listed methods works, ZoneMinder decodes in software and logs a warning; with ``auto`` it does so without a warning.
- **Decoder HW Accel Device**: The device to decode on, like ``ffmpeg -hwaccel_device``. You should only need this if you have more than one GPU. A typical value for Intel VAAPI is ``/dev/dri/renderD128``. If the device cannot be used, the default device is tried.

Reolink cameras that only speak Baichuan
""""""""""""""""""""""""""""""""""""""""

Some Reolink cameras, the ones sold with an NVR kit among them, have no RTSP, ONVIF or HTTP service. They only speak Reolink's own Baichuan protocol on TCP port 9000. ZoneMinder reads these through `neolink <https://github.com/QuantumEntangledAndy/neolink>`__, a separate program that logs in to the camera and serves its video as RTSP. ZoneMinder starts and stops neolink itself, one for each such monitor.

Setup, once per server:

#. Install neolink and the GStreamer plugins it needs (base, good, bad and the RTSP server library). Which neolink is covered below.
#. Restart ZoneMinder. It looks for neolink at ``ZM_PATH_NEOLINK`` each time it starts. That is where neolink was when ZoneMinder was built, or ``/usr/bin/neolink``; ``/etc/zm/conf.d/01-system-paths.conf`` shows the value. If yours is somewhere else, set it in a file of your own under ``/etc/zm/conf.d/``, for example ``ZM_PATH_NEOLINK=/usr/local/bin/neolink``.

Then add a monitor with Source Type ``FFmpeg`` and:

- **Source Path**: ``neolink://camera`` where camera is the host name or address of the camera itself (ZoneMinder runs neolink; there is no neolink server to point at). The full form is ``neolink://host[:port][/main|/sub|/extern][?channel=N]``. The port defaults to 9000, the stream to ``main`` and the channel to 0. A camera attached to a Reolink NVR is reached at the NVR's address with its channel number.
- **Username** and **Password**: the camera's own login. ZoneMinder writes them into neolink's configuration, which only the web server user can read. They are not placed in a URL. Credentials can also be given in the path as ``neolink://user:password@camera``; there a ``/``, ``?``, ``#`` or ``%`` in them must be percent-encoded (``%2F``, ``%3F``, ``%23``, ``%25``). The Username and Password fields need no encoding and keep the password out of the path.
- **Source Second Path**: optionally the camera's other stream, for example ``neolink://camera/sub`` when the Source Path is the main stream. Both come from the same neolink.

The stream is chosen in the path; there is no separate setting for it. ``/main`` is the full resolution stream, ``/sub`` the low resolution one. Choose **Auto** in the Capture Resolution pulldown, or set the monitor's width and height to match the stream.

Each neolink listens on the loopback address only, on ``ZM_NEOLINK_PORT`` (default 8654) plus the monitor's Id. ZoneMinder restarts it when the monitor is changed, when it exits, when it loses the camera and when the capture process cannot open its stream for 90 seconds. Its messages are in the ZoneMinder log under the ``zmneolink`` component.

Without an executable file at ``ZM_PATH_NEOLINK`` the feature is off: no neolink is started, nothing listens on those ports, and a monitor with a ``neolink://`` path does not capture and logs that neolink is needed. The monitor keeps retrying, as for any camera that is away, and captures after neolink is installed and ZoneMinder restarted. Setting ``ZM_PATH_NEOLINK=`` (empty) turns it off where neolink is installed.

Which neolink to install:

ZoneMinder runs whatever program is at ``ZM_PATH_NEOLINK`` and does not depend on a particular build. There are several, and they differ in ways that matter here:

- The original, `QuantumEntangledAndy/neolink <https://github.com/QuantumEntangledAndy/neolink>`__, at 0.6.3 and on its master branch (unchanged since January 2025). It fails to play some sub streams (the client gets ``503 Service Unavailable``), and a second RTSP client of a camera freezes the first. ZoneMinder is that second client whenever a Source Second Path, go2rtc or RTSP2Web reads the same camera, and its capture then stops without an error.
- `neolink-hub <https://github.com/calebdame/neolink-hub>`__, a fork of it. It fixes both, hands one camera stream to any number of clients, and has tests for its RTSP server.

neolink-hub is the recommended one, and the one this feature was developed with (commit ``94c3b56``, December 2026). With a Reolink B1200 from an NVR kit, 30 of 30 extra plays worked next to a long-running reader on the sub stream and on the main stream, and its memory stayed level over seven minutes. Not tested: days of uptime, a camera reboot, other camera models.

Treat that as a starting point and check the build you choose against your own cameras before you rely on it: both streams, a second viewer while ZoneMinder records, and a day or more of recording. If you stay on the original, use ``/main`` only and no Source Second Path, go2rtc or RTSP2Web on these monitors.

Limits:

- Video and audio only. PTZ, motion events and two-way audio are not carried.
- On a multi-server installation, neolink runs on the server the monitor is assigned to.
- go2rtc, RTSP2Web and Janus are given the loopback address, so they reach these monitors only when they run on the same host as ZoneMinder. Each is one more client of that monitor's neolink.
- The monitor's Username and Password are the camera's Baichuan login. A Source Second Path that is not ``neolink://`` gets no credentials from them; put its login in that path.


Source Tab for Remote
^^^^^^^^^^^^^^^^^^^^^

    The Remote source type is mainly used for older IP cameras that stream using HTTP protocol. This source type used to support RTSP as well; that implementation has been removed in favour of FFmpeg, which is the source type to use for any camera that speaks RTSP.

.. figure:: images/define-monitor-source-remote.png

    Source Tab for Remote

Listed below are the parameters unique to Remote Source. Please also see :ref:`common_source_parameters` section above for information related to the common source parameters which also need to be entered.

- **Username**: Enter username of remote device if one is needed for authentication.
- **Password**: Enter password of remote device if one is needed for authentication.
- **Protocol**: HTTP is the only choice for a new monitor. Many IP cameras stream mjpeg or snapshot JPEG directly from their web interface using HTTP. *If the camera speaks RTSP, set the source type to Ffmpeg instead.* ZoneMinder's own Remote RTSP method has been removed. A monitor that still has it saved shows RTSP, marked Removed.
- **Method**: Simple (the default and preferred method) or Regexp.

Example URL for Remote Source Type: ``http://username:password@hostname.com:port/videoMain``

- **Host Name**: Enter the domain part of the URL which is ``hostname.com`` for this example.
- **Port**: Enter port part of the URL which is ``port`` (HTTP commonly uses 80).
- **Path**: Enter path part of the URL which is ``videoMain`` for this example.

Monitors from older versions
""""""""""""""""""""""""""""

The upgrade changes monitors that used a removed capture method:

- **Remote with the RTSP protocol** becomes an Ffmpeg monitor with an ``rtsp://`` URL built from the old Host Name, Port and Path. Check that it still connects.
- **Libvlc** becomes an Ffmpeg monitor. The Options text is kept, but libvlc command line switches mean nothing to FFmpeg, so clear or replace them.
- **NVSocket** becomes an Ffmpeg monitor with Capturing set to None. Give it a URL and turn Capturing back on.
- **cURL** becomes an Ffmpeg monitor.

Source Tab for Local
^^^^^^^^^^^^^^^^^^^^

    The Local source type is mainly used for locally attached USB cameras or video capture cards.

.. figure:: images/define-monitor-source-local.png

    Source Tab for Local

Listed below are the parameters unique to Local Source. Please also see :ref:`common_source_parameters` section above for information related to the common source parameters which also need to be entered.

- **Device Path**: The device file your camera is attached to. Pick one of the ``/dev/video`` devices in the list, or choose *Other* and type the path. Look for the camera in the `ZoneMinder Hardware Compatibility wiki <https://wiki.zoneminder.com/Hardware_Compatibility_List>`__ to see if your capture card or USB webcam is supported or not and any extra settings that may be needed.
- **Device Channel**: The input number on a capture card with several inputs.
- **Device Format**: The video standard of the signal, such as PAL or NTSC.
- **Capture Palette**: The pixel format to request from the device. *Auto* (the default) lets ZoneMinder choose.
- **Multi Buffering**: Available choices are Yes, No and Use Config Value.
- **Captures Per Frame**: Default is 1. Acts as a FPS divisor and is mainly useful for video capture cards connected to multiple cameras to slow FPS down.

Source Tab for File
^^^^^^^^^^^^^^^^^^^

    The File source type is used for periodically loading an image file. This is useful for the case where a device or script writes single files instead of the more common stream that the other Source types handle. A description of this can be found in the `ZoneMinder wiki <https://wiki.zoneminder.com/index.php/How_to_use_ZoneMinder_with_cameras_it_may_not_directly_support>`__.

.. figure:: images/define-monitor-source-file.png

    Source Tab for File

Listed below are the parameters unique to File Source. Please also see :ref:`common_source_parameters` section above for information related to the common source parameters which also need to be entered.

* **Source Path**: Enter a path from the file system such as ``/mnt/images/foo.jpg``.

Source Tab for VNC
^^^^^^^^^^^^^^^^^^

    Captures the screen of a VNC server. It needs ZoneMinder built with VNC support.

.. figure:: images/define-monitor-source-vnc.png

    Source Tab for VNC

Listed below are the parameters unique to VNC Source. Please also see :ref:`common_source_parameters` section above.

- **Host Name**: The host name or address of the VNC server.
- **Port**: The VNC port.
- **Username**: The username, if the server asks for one.
- **Password**: The password, if the server asks for one.

Source Tab for Web Site
^^^^^^^^^^^^^^^^^^^^^^^

The Web Site Source Type allows one to configure an arbitrary website as a non-recordable, fully interactive Monitor in ZoneMinder. Note that sites with self-signed certificates will not display until the end user first manually navigates to the site and accepts the unsigned certificate. Also note that some sites will set an X-Frame option in the header, which discourages their site from being displayed within a frame. ZoneMinder will detect this condition and present a warning in the log. When this occurs, the end user can choose to install a browser plugin or extension to workaround this issue.

.. figure:: images/define-monitor-source-website.png

    Source Tab for Web Site

Listed below are the parameters unique to Web Site Source. Please also see :ref:`common_source_parameters` section above for information related to the common source parameters which also need to be entered.

- **Website URL**: Enter full HTTP or HTTPS URL such as ``http://hostname.com``.
- **Width (pixels)**: Enter page width in pixels. This may take some experimentation.
- **Height (pixels)**: Enter page height in pixels. This may take some experimentation.
- **Web Site Refresh (Optional)**: If the website in question has static content, optionally enter a time period in seconds for ZoneMinder to refresh the content.
