Viewing Events
==============

An event is a recorded piece of footage. You can open the list of events from the :guilabel:`Events` menu, or from the event counts on the Console, and click an event to view it in more detail.

The events list
---------------

This is an example view that shows events for a specific monitor:

.. image:: images/viewevents-main.png

The list shows the events that match its filter. By default it starts at events from the last hour. The fields above the list filter by Group (if you have groups), Monitor, start date and time, :guilabel:`Notes`, :guilabel:`Tags` and :guilabel:`Archive Status`. The address of the page changes with the filter, so you can bookmark it and use the browser's back and forward buttons.

Double-click a row to open the event. You can also click its Id, Name or thumbnail. The frame counts open the list of frames, :guilabel:`Max. Score` opens the highest scoring frame, and clicking the Cause lets you edit the event's details if you may edit Events.

The buttons on the left go back, refresh, :guilabel:`Show Timeline`, open the :guilabel:`Filter` window with the current terms, open :guilabel:`Manage Tags` and show or hide the filter fields. The buttons on the right act on the events you tick:

* :guilabel:`View` plays the ticked events.
* :guilabel:`Archive` and :guilabel:`Unarchive`. Archived events are kept out of purge filters that only match unarchived events. :guilabel:`Unarchive` asks you to confirm; hold :kbd:`SHIFT` to skip that.
* :guilabel:`Edit` changes the details of the events.
* :guilabel:`Export` and :guilabel:`Download Video` save them.
* :guilabel:`Delete` removes them. Hold :kbd:`SHIFT` to skip the confirmation.

See :doc:`filterevents` for filtering and :doc:`tags` for tags.

The event view
--------------

.. image:: images/viewevents-stream.png
	:width: 650px

The image above shows a typical window for an event that was recorded as an MP4 video.

The toolbar has buttons to go back and refresh, :guilabel:`Archive`, :guilabel:`Unarchive`, :guilabel:`Edit`, :guilabel:`Export`, :guilabel:`Download` (saves the video file, when the event has one), :guilabel:`Generate Video`, :guilabel:`Stats`, :guilabel:`Frames` and :guilabel:`Delete`. :guilabel:`Montage Review` opens :doc:`Montage Review <viewmonitors>` at the time of this event. :guilabel:`Show Zones` draws the monitor's zones over the picture, for users who may view System.

Above the picture you can set:

:guilabel:`Replay`
    What happens when the event ends. :guilabel:`None` stops, :guilabel:`Single Event` plays the same event again, :guilabel:`All Events` waits out the gap before the next event, showing a countdown, and :guilabel:`Gapless Events` goes straight on to the next event.
:guilabel:`Scale` and :guilabel:`Stream quality`
    The size and quality of the picture.
:guilabel:`Codec`
    How the event is played. :guilabel:`Auto` plays the video file directly if your browser can decode it, and otherwise uses MJPEG streaming. You can also force MP4, MP4 HLS (only for events that have an HLS playlist) or MJPEG. The starting choice is the monitor's default codec, or the one you last picked for that monitor since logging in.
:guilabel:`Show`
    Video, audio visualization or both, when audio visualization is available.

Below the picture are buttons for the previous and next event, rewind, step back, pause, play, step forward, fast forward and fullscreen, and a line showing the mode, rate, progress, time, zoom and frames per second.

The progress bar and graph
^^^^^^^^^^^^^^^^^^^^^^^^^^

Click the progress bar, or drag along it, to move through the event. Turning off **WEB_H_SHOW_PROGRESS**, **WEB_M_SHOW_PROGRESS** or **WEB_L_SHOW_PROGRESS** (High, Medium and Low bandwidth) hides the fill of the bar and the progress time, not the bar itself. The Low bandwidth one is off by default.

The graph under the picture shows the motion score and the audio level over the whole event, with alarm periods shaded. Point at it to see the time and the values. Each line is scaled to its own maximum, so the two cannot be compared with each other. There is no audio line if no audio was recorded.

Beside the picture
^^^^^^^^^^^^^^^^^^

To the left of the picture are the event's tags, a table of event statistics, and thumbnails of the first alarmed frame, the frame with the most motion and any detected objects. A map appears if geolocation is enabled. Two buttons beside the tags field, :guilabel:`Apply the last tag, then play the previous event` and :guilabel:`Apply the last tag, then play the next event`, help you sort through many events. See :doc:`tags`.

Keyboard shortcuts
^^^^^^^^^^^^^^^^^^

These work when you are not typing in a field:

* :kbd:`Left` and :kbd:`Right` move to the previous and next event.
* :kbd:`Space` plays or pauses.
* :kbd:`Delete` deletes the event.
* :kbd:`Down` opens the list of tags.
* :kbd:`CTRL-Down` adds the tag you used most recently.

Frames and statistics
---------------------

:guilabel:`Frames` lists each frame of the event with its type, time, time difference, score and thumbnail. Click a frame to see it larger, move to the first, previous, next or last frame, or open its statistics. :guilabel:`Stats` shows the scores for each zone in a frame.

Timeline
--------

:guilabel:`Show Timeline` draws the matching events as a graph over time. With no date range set it runs from the first to the last of the matching events. Point at it to see a picture and details. Click a coloured section or the picture to open the event, or click the background to zoom in. Buttons pan left and right and zoom out, and :guilabel:`List` returns to the event list.

Export
------

:guilabel:`Export` opens the export options. Choose what to include (event details, frame details, image files, video files and other files), the format (Tar or Zip, Zip by default) and whether to use compression. Click :guilabel:`Export`, then :guilabel:`Download`.
