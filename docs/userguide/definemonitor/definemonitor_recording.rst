Recording Tab
-------------

    The Recording tab contains settings for recording the video and audio streams. The video stream can be saved as JPEG, re-encoded to different standards or allowed to passthrough and save in the original form as created by the camera.

.. figure:: images/define-monitor-recording.png

    Monitor Recording Tab

- **Recording**

    - Always: Always record regardless of motion detection.
    - On Motion/Trigger/etc: Record only when motion is detected or otherwise triggered.
    - None: Do not record.

    To record only when another system sends a trigger, as the old Nodect function did, set :guilabel:`Capturing` to Always on the Source tab, :guilabel:`Motion Detection` to None on the Analysis tab and :guilabel:`Recording` to On Motion/Trigger/etc. Then turn on :guilabel:`OPT_TRIGGERS` in :guilabel:`Options` -> :guilabel:`System` and restart ZoneMinder, which starts ``zmtrigger.pl`` listening on TCP port 6802. This command raises an alarm on monitor 3 with the cause Doorbell and cancels it after 30 seconds::

        echo '3|on+30|10|Doorbell|Front door' | nc -w 1 localhost 6802

    The fields are id, action, score, cause and text. See zmtrigger.pl in :doc:`/userguide/components` for the full format.

- **Storage Area**: Where to store the recordings. If writing to this area fails, others will be tried.
- **Recording Source**: Shown when a **Source Second Path** is set, with the choices Primary, Secondary and Both. It currently has no effect: events record the main stream.
- **Save JPEGs**: Records video in individual JPEG frames. Storing JPEG frames requires more storage space than h.264 but it allows one to view an event anytime while it is being recorded.

    - Disabled: Video is not recorded as JPEG frames. If this setting is selected, then 'Video Writer' should be enabled otherwise no recording will take place.
    - Frames only: Video is recorded in individual JPEG frames.
    - Analysis images only (if available): Video is recorded in individual JPEG frames with an overlay of the motion detection analysis information. Note that this overlay remains permanently visible in the frames.
    - Frames + Analysis images (if available): Video is recorded twice, once as normal individual JPEG frames and once in individual JPEG frames with an overlay of motion detection analysis information.

- **Video Writer**: Records video in real video format. It provides much better compression results than saving JPEGs, thus longer video history can be stored.

    - Disabled: Video is not recorded in video format. If this setting is selected, then 'Save JPEGs' should be enabled otherwise there is no video recording at all.
    - Encode: The video or picture frames received from the camera are transcoded into the selected codec and stored as a video. This option is useful if the camera cannot natively stream a codec you want to store.
    - Camera Passthrough: The default. Only for *Ffmpeg* monitors. The video from the camera, for example h.264 or h.265, is recorded as is without any post-processing in ZoneMinder. Video characteristics such as bitrate, encoding mode, etc. should be set directly in the camera. The resulting video will not include the ZoneMinder timestamp overlay so it is important to have the camera include the date/time in the video.

- **Output Codec**: This option is available when Video Writer is set to 'Encode'. If encoding, you can choose between h.264, h.265/hevc, vp9 or av1.
- **Encoder**: This option is available when Video Writer is set to 'Encode'. You can choose which encoder will be used, including a hardware accelerated one. Encoders that do not match the Output Codec are greyed out.
- **Encoder Template**: Ready-made sets of parameters for the chosen encoder. Pick one and click :guilabel:`Apply template`. It adds its values to **Optional Encoder Parameters**, replacing any with the same name. The editor notes parameter names that the chosen encoder does not recognise.
- **Optional Encoder Parameters**: ``name=value`` pairs, one per line or separated by commas, passed to the encoder and output file, for example ``crf=23``. Consult the `FFmpeg documentation <https://ffmpeg.org/ffmpeg-formats.html>`__ for available parameters.
- **Encoder HW Accel Name**: This setting currently has no effect. The **Encoder** you choose decides whether encoding happens in hardware.
- **Encoder HW Accel Device**: The device a hardware encoder uses. Leave it empty for the default device.
- **Output Container**: Leaving it at Auto allows ZoneMinder to use mp4. Other choices are mkv and webm.
- **Use Wallclock Timestamps**: For Camera Passthrough only. Stamp the recording with the time each frame arrived instead of the camera's own timestamps. Off by default. Turn it on if recordings from a camera play at the wrong speed or drift.
- **CPU Affinity**: Keep the capture process's threads on CPUs that share a processor cache. Only of use on large or multi-socket servers.
- **Whether to store the audio stream when saving an event.**: Tick to save audio, if the camera provides it, with events. Only for *Ffmpeg* monitors.
- **Event Start Command**: When a recording event starts, you can run a system command. Only users with permission to edit System settings can change the two command fields.
- **Event End Command**: When a recording event ends, you can run a system command. It runs after the event has been finalized, so the event's video file is complete and its database records are in place.

    How these commands are executed depends on whether the command string contains a ``%`` character:

    - **Without** ``%``, the whole string is treated as the path of a single executable (no shell is involved), and two arguments are appended to it: the event id and the monitor id. You cannot pass your own arguments this way — a value like ``/usr/local/bin/notify.sh start`` is looked up as one file named ``notify.sh start`` and fails.
    - **With** ``%``, the string is run through ``/bin/sh -c`` after token substitution, and no arguments are appended automatically. Available tokens are ``%EID%`` (event id), ``%MID%`` (monitor id) and, for the start command only, ``%EC%`` (the shell-escaped event cause). So to combine your own arguments with the event id, write e.g. ``/usr/local/bin/notify.sh start %EID%``.

    The command runs in the background as the same user as the capture process (normally the web user), with all file descriptors closed — anything it prints goes nowhere, so redirect output inside your script if you need to see it. A failure to execute the command is logged by the capture process (zmc).
