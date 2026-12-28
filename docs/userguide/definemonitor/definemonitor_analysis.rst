Analysis Tab
------------

    The Analysis tab contains settings for motion detection, audio detection and alarms from other sources.

.. figure:: images/define-monitor-analysis.png

    Monitor Analysis Tab

Motion detection
^^^^^^^^^^^^^^^^

When Motion Detection is *None*, the image, frame rate, blend and audio detection settings are hidden.

- **Motion Detection**

    - None: Do not perform motion detection. Recording can still be triggered manually.
    - Always: Perform motion detection. This is the default.

- **Analysis Source**: Shown when a **Source Second Path** is set. See the :ref:`Source tab <source_tab>`.
- **Analysis Image**

    - Full Colour: Perform the detection using the full RGB image
    - Y-Channel (Greyscale): If the capture process results in an image in YUV format, the Y channel is a grey scale image. Performing motion detection on just the Y channel uses 1/4 of the processing compared to the full colour image.

- **Analysis FPS**: Motion detection is not required on every frame captured. For a stream captured at 30 FPS, motion detection can be adequate at 5 FPS for most cases. Motion detection is very CPU intensive so reducing the Analysis FPS as low as possible allows more cameras to be added to the system. A new monitor starts at 2. Leave it blank to analyse every frame, unless **Motion Frame Skip** on the Misc tab says otherwise. When Analysis FPS is set, Motion Frame Skip is not used.
- **Reference Image Blend %ge**: Each analysed image in ZoneMinder is a composite of previous images and is formed by applying the current image as a certain percentage of the previous reference image. Thus, if we entered the value of 10% here, each image’s part in the reference image will diminish by a factor of 0.9 each time round. So a typical reference image will be 10% of the previous image, 9% the one before that and then 8.1%, 7.2%, 6.5% and so on of the rest of the way. An image will effectively vanish around 25 images later than when it was added. This blend value is what is specified here and if higher will make slower progressing events less detectable as the reference image would change more quickly. Similarly, events will be deemed to be over much sooner as the reference image adapts to the new images more quickly. In signal processing terms the higher this value the steeper the event attack and decay of the signal. The default is 6.25%. The list marks 6.25% for indoor and 12.5% for outdoor cameras, and also offers no blending, 1.5625%, 3.125%, 25% and 50%.
- **Alarm Reference Image Blend %ge**: This is defined similar to Reference Image Blend but only applies during alarm states. This allows the alarm blend to be different than the reference blend.

Audio detection
^^^^^^^^^^^^^^^

Audio detection raises an alarm on loud sound. It works on *Ffmpeg* monitors whose stream has audio. You do not need to turn on audio recording.

- **Audio Detection**: Tick to turn it on.
- **Audio Threshold**: A level from 0 to 100. While the sound is at or above it, the frame counts as alarmed. 0 turns it off.
- **Current Level**: A live meter for an existing monitor, to help you choose the threshold.
- **Audio Alarm Score**: The score added to a frame while the sound is above the threshold, from 0 to 255. The default is 9.

Events started this way have the cause *Audio*. The sound level is also graphed below the event video.

Other alarm sources
^^^^^^^^^^^^^^^^^^^

- **Linked Monitors**: Alarm this monitor when other monitors or zones alarm. If you have a camera covering one part of your property, you can have other cameras record when it detects motion. Pick entries from the :guilabel:`Add MonitorLink` list (a whole monitor or one zone of it), or type the expression. A monitor is written as its Id and a zone as ``id:zoneid``. ``|`` or ``,`` means OR, ``&`` means AND, and parentheses group terms: ``1|2`` alarms when either monitor is alarmed, ``1&2`` only when both are. Do not create circular links, as they can leave monitors alarmed forever.
- **Use Amcrest API**: For Amcrest cameras. When *Enabled*, ZoneMinder listens for the camera's own events and alarms the monitor with the cause *AMCREST*. It connects to the host in the ONVIF URL, or in the Source Path if there is no ONVIF URL, using the ONVIF username and password, or the Source ones if those are empty.
