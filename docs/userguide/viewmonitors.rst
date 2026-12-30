Viewing Monitors
================

Several methods for viewing live streams from monitors are available in ZoneMinder. The common entry points for viewing monitors are highlighted in the Console as shown below.

.. figure:: viewmonitors/images/view-monitor-console.png

    Methods for Viewing Monitors

Monitor View
    The `Monitor View`_ displays a live feed for a single selected monitor. There are several ways to enter the Monitor View.

    - Monitor Id: Click on any available monitor Id such as :guilabel:`3` in the example above to display a live feed.
    - Name: Click on any available monitor Name such as :guilabel:`Driveway` to display a live feed.
    - Thumbnail: Click on any available monitor thumbnail image to display a live feed.

Cycle
    The `Cycle`_ monitor view displays a rotating view for each selected monitor. Click on :guilabel:`Cycle` to open the Monitor View with the cycle sidebar.
Montage
    The `Montage`_ monitor view displays several monitors simultaneously. The Montage view is highly configurable and is useful for applications where a continuous monitor view is needed. Click on :guilabel:`Montage` to open the Montage view.
Montage Review
    The `Montage Review`_ monitor view is similar to Montage view but provides access to viewing the available events captured by each monitor. Click on :guilabel:`Montage Review` to open the Montage Review view.

Console
-------

The Console lists your monitors. Each row shows a status dot, what the monitor is doing, its source and its event counts. A monitor that has stopped reporting shows :guilabel:`Offline` and how long ago it last reported. The counts above the buttons show how many monitors are in each status.

The buttons above the list act on the monitors you tick:

:guilabel:`Scan Network`
    Looks for cameras on your network.
:guilabel:`Add`
    Creates a new monitor.
:guilabel:`Clone`
    Makes a new monitor from the ticked one.
:guilabel:`Edit`
    Edits the ticked monitor. With several ticked, changes settings on all of them.
:guilabel:`Delete`
    Marks the ticked monitors as deleted after you confirm. This does not delete their events, which stay on disk until you or a purge filter delete them.
:guilabel:`Restart`
    Restarts the capture processes of the ticked monitors.
:guilabel:`Select`
    Limits the list to the ticked monitors.
:guilabel:`Sort`
    Lets you drag rows into a new order.

The icons at the side of the table include :guilabel:`Export monitors as JSON`, which saves the monitors with their zones and groups to ``zm_monitors_export.json``, and :guilabel:`Default Sort`, which undoes any sorting you did in the columns. A user who cannot edit monitors gets the export without camera passwords. To see deleted monitors, choose :guilabel:`Deleted` in the Status filter.

The filter bar above the list (Group, Name, Capturing, Analysing, Recording, Server, Storage, Status, Source and Monitor) is shared with other views. What you choose here also limits Montage, Montage Review and the event list.

Monitor View
------------

.. figure:: viewmonitors/images/view-monitor-main.png

    Monitor View

The Monitor View is useful for continuous viewing of a single monitor live stream. The currently displayed monitor can be changed by selecting a new one in the cycle sidebar. ZoneMinder can bring the Monitor View window to the front when the monitor enters Alarm state, which you can turn off with the **WEB_POPUP_ON_ALARM** option. It can also play a sound, set with the **WEB_SOUND_ON_ALARM** and **WEB_ALARM_SOUND** options. A list of events is shown below the monitor live stream. Please refer to the :doc:`viewevents` section for information about viewing events as this part of the Monitor View will not be discussed in this section.

Live view
    Shows the selected monitor. Zoom in with :kbd:`SHIFT` and the mouse wheel, with :kbd:`SHIFT-LMB` (left mouse button), or with the :guilabel:`+` button that appears when you point at the picture. :kbd:`CTRL-LMB` and the :guilabel:`-` button zoom out. With the ZMS MJPEG player you can tick :guilabel:`Use old ZoomPan`, and then :kbd:`LMB` zooms in, :kbd:`CTRL-LMB` zooms out and :kbd:`SHIFT-LMB` pans.
Back, Refresh, Edit and Settings
    :guilabel:`Back` returns to the previous page, :guilabel:`Refresh` reloads the view and :guilabel:`Edit` opens the monitor's settings. :guilabel:`Settings` opens the local monitor settings. It only applies to Local (USB webcam) monitor types and is greyed out for all other monitor types. You also need permission to view Control.
Disable Alarms
    Manually disable alarms for the monitor. Note that this is only for viewing and does not change the monitor settings related to alarm triggering. You need permission to edit Monitors.
Force Alarm
    Manually triggers an alarm for the monitor. Useful for setup and debug of monitors and events. Click once to trigger the alarm. Second click ends the alarm. You need permission to edit Monitors.
Show Zones / Hide Zones
    Draws the monitor's zones over the picture, or removes them. You need permission to view System.
Toggle cycle sidebar
    Shows the list of monitors and the cycle controls. See `Cycle`_.
Toggle PTZ Controls
    Shows the PTZ control sidebar if the monitor is configured to use Controls and you may view Control. See :doc:`cameracontrol` for more information about Camera Control.
Rate
    Sets how often the live view image is updated, to save CPU. The choices run from ``1/10 FPS`` to ``20 FPS``. :guilabel:`Unlimited` follows the monitor's own frame rate. This does not change the frame rate of the monitor itself.
Scale
    Sets the size of the live view: :guilabel:`Auto`, :guilabel:`Actual`, :guilabel:`Fit to width` or a maximum width in pixels.
Stream quality
    Chooses the stream channel and the picture quality of the live view.
Player
    Chooses how the live view is played. :guilabel:`Auto` picks for you. The other choices depend on the streaming services enabled for the monitor, such as ZMS MJPEG, Go2RTC, RTSP2Web and Janus.
Show
    Chooses video, audio visualization or both. It appears when audio visualization is available.

Below the picture are the playback controls, :guilabel:`Show Analysis`, a fullscreen button, the volume control (sound starts muted) and an :guilabel:`All Events` button that opens the event list for this monitor. The line with the monitor's name shows the alarm state and the viewing, capturing and analysis frame rates. The state is ``Idle``, ``Alarm`` or ``Alert``. ``Idle`` is the default when nothing is detected in the zones, ``Alarm`` means an alarm is in progress and ``Alert`` means an alarm has recently ended. If another alarm starts during ``Alert`` it is added to the same event. The state is shown in black for ``Idle``, red for ``Alarm`` and amber for ``Alert``.

With the cycle sidebar open or closed, the :kbd:`Left` and :kbd:`Right` arrow keys switch to the previous or next monitor.

If you set a viewing timeout (**WEB_H_VIEWING_TIMEOUT**, **WEB_M_VIEWING_TIMEOUT** or **WEB_L_VIEWING_TIMEOUT**, for High, Medium and Low bandwidth), the stream pauses after that long and asks whether you are still watching.

Cycle
-----

.. figure:: viewmonitors/images/view-monitor-cycle.png

    Monitor Cycle View

The Cycle view is the `Monitor View`_ with the cycle sidebar open, so it moves through your monitors one after another. The monitors in the rotation are the ones the console filter bar leaves in the list, except those with Capturing set to None. The controls are the same as in the `Monitor View`_, plus these in the sidebar:

Display time
    How long each monitor is shown, from :guilabel:`5 seconds` to :guilabel:`5 minutes`.
Previous, pause, play and next
    Pause the cycle at the current monitor, start it again, or move to the previous or next monitor.
Monitor list
    The monitor on screen is highlighted. Click another name to switch to it.

Montage
-------

.. figure:: viewmonitors/images/view-monitor-montage.png

    Monitor Montage View

The Montage view shows several monitors at once. Use the filter bar to choose which monitors appear. The example above has monitors ``1``, ``2`` and ``3`` selected.

Monitor status position
    Where each monitor's status line goes: :guilabel:`Inside bottom`, :guilabel:`Outside bottom`, :guilabel:`Hidden` or :guilabel:`Show on hover`.
Rate, Ratio, Stream quality and Show
    Set the update rate, the shape of the pictures, the stream quality and whether audio is shown.
Layout
    Picks a preset arrangement or one that you saved.
Edit Layout
    Lets you move and resize the monitors. Type a name and click :guilabel:`Save` to keep the layout. You cannot change a built-in layout, or another user's layout unless you may edit System, so give yours a new name.
Pause All / Resume All
    Stops or restarts all the streams.
Show Zones / Hide Zones
    Draws the zones over every monitor, or removes them. You need permission to view System.
Snapshot
    Records a :doc:`snapshot <snapshots>` of the monitors on screen. It appears when snapshots are enabled and you may edit Snapshots.

Point at a monitor for buttons that zoom in and out, open it full screen, open its `Monitor View`_ or edit it.

Montage Review
--------------

.. figure:: viewmonitors/images/view-monitor-montage-review.png

    Montage Review View

The Montage Review view builds upon the `Montage`_ view by adding access to saved events. The example above has monitors ``1``, ``2`` and ``3`` selected for a Montage Review view. It opens on the last hour. You can change the span with the timeline buttons or by setting the start and end Date/Time in the filter fields.

Speed
    Sets the playback speed with a slider, from :guilabel:`0x` (paused) to :guilabel:`50x`.
Filter fields
    Limit which events are shown, for example by :guilabel:`Archive Status`, :guilabel:`Tags` or :guilabel:`Notes`. :guilabel:`Archive Status` can be :guilabel:`All`, :guilabel:`Archived Only` or :guilabel:`Unarchived Only`.

.. figure:: viewmonitors/images/view-monitor-datetime.png
    :align: right
    :figwidth: 200px

    Calendar Input for Date/Time

Scale
    A slider that sets the size of the monitor pictures, from ``0.1`` to ``1.0``. :guilabel:`Fit` sizes them to the page.
Timeline buttons
    :guilabel:`24 Hour`, :guilabel:`8 Hour`, :guilabel:`1 Hour` and :guilabel:`All Events` set the span. :guilabel:`< Pan`, :guilabel:`Pan >`, :guilabel:`In +` and :guilabel:`Out -` move and zoom it. :guilabel:`Live` switches to live streams.
Events
    Lists the events in the current span for the monitors shown.
Download Video
    Saves the events in the current span. In the window that opens, set the :guilabel:`Download File Name`, choose mp4, Tar or Zip as the :guilabel:`Export File Format` (Zip is the default) and click :guilabel:`Generate Download`.
Timeline
    Shows the events in the span, with a coloured band for each monitor. The yellow box marks the time shown in the monitor pictures. A monitor with no event at that time shows **No Event**, sometimes over the last frame it played. A button shows or hides the timeline.
Monitor pictures
    Click a picture to open the event playing there (:kbd:`CTRL-LMB` opens it in a new tab), or the live view if there is no event. Click near the top left corner to zoom that picture in, or near the top right corner to zoom out.

Groups
------

The :guilabel:`Groups` menu lists your groups and the monitors in each. Click :guilabel:`New` to create a group, give it a name, choose an optional parent group and pick its monitors. Click a group to edit it, or tick groups and click :guilabel:`Delete`. Creating and deleting groups needs permission to edit Groups. You can filter the views by :guilabel:`Group`, and clicking a group name on the Console opens Montage Review for that group.

Map
---

The :guilabel:`Map` menu appears when **OPT_USE_GEOLOCATION** is enabled. It shows your monitors on a map at the latitude and longitude set on each monitor's :guilabel:`Location` tab, with bars for how many are connected and disconnected.

Monitor Events
--------------

.. figure:: viewmonitors/images/view-monitor-events.png

    Monitor View Events List

If recorded events are available, they are listed below the monitor picture in Monitor View and Cycle mode. This section only introduces some of the features of the list. For more, see the :doc:`viewevents` section of the User Guide.

Refresh
    Refreshes the list.
Delete
    Click the trash icon in an event's row to delete that event. Hold :kbd:`SHIFT` while clicking to skip the confirmation.
Event columns
    Add or remove columns from the list.
Export
    Download the list in one of several file formats.
Id and Name
    Open the event.
Frames
    Shows the list of frames for the event.
Max. Score
    Shows the frame with the highest alarm score.
Thumbnail
    Plays the event.
