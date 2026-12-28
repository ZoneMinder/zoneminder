Misc Tab
--------

    The Misc tab contains settings related to saving events such as section lengths, frame skipping, FPS logging, and handling EXIF data.

.. figure:: images/define-monitor-misc.png

    Monitor Misc Tab

- **Event Prefix**: By default events are named ‘Event-<event id>’, where 'Event-' is the prefix. This option lets you modify the event prefix to be a value of your choice so that events are named differently when they are generated. This allows you to name events according to which monitor generated them.
- **Section Length**: The longest an event normally runs, in seconds, when Recording is 'Always' or 'On Motion'. The default is 600. It should not be so long that events are hard to navigate, nor so short that there are too many. Between 300 and 900 seconds is recommended.
- **Warn if exceeded**: The tick box next to Section Length. Logs a warning when an event passes the Section Length with very few frames, which usually means the camera's keyframe interval is very long.
- **Minimum Section Length**: The minimum length of an event in seconds. The default is 10. ZoneMinder raises it if the camera's keyframe interval is longer.
- **Event Close Mode**: When to end an event and start the next one while Recording is 'Always'.

    - **System**: Use the :guilabel:`EVENT_CLOSE_MODE` setting from Options, which defaults to idle.
    - **Time**: Close at each even multiple of the Section Length on the clock, alarm or not. With 600 seconds, an event that started at 12:05 closes at 12:10.
    - **Duration**: Close when the event reaches the Section Length, alarm or not.
    - **Idle**: Close at the Section Length, or if an alarm is in progress then, once it is over.
    - **Alarm**: When an alarm starts, close the current event and start a new one, then close that one when the alarm is over. Events also close at the Section Length.

- **Motion Frame Skip**: How many frames to skip between motion detection passes. Zero analyses every captured frame, one analyses every second frame, and so on. Frames are still captured and recorded as normal. It is not used when **Analysis FPS** is set.
- **Analysis Update Delay**: This setting currently has no effect.
- **FPS Report Interval**: How often the current performance in terms of Frames Per Second is output to the system log and updated in the Monitor Status table. A lower value can cause excess logging and has a slight database performance penalty. The default value of 100 is likely fine for most systems during setup. At 10fps this will cause an update every 10 seconds. Once the system is configured and stable a higher number can be used to reduce logfile clutter. 
- **Signal Check Points**: How many pixels of each image to compare with the Signal Check Colour. If all of them match, ZoneMinder treats the camera as having no signal. 0, the default, turns the check off.
- **Signal Check Colour**: The colour your device shows when it has no signal. The default is ``#0000BE``.
- **Web Colour**: Some elements of ZoneMinder now use colours to identify monitors on certain views. You can select which colour is used for each monitor here. Any specification that is valid for HTML colours is valid here, e.g. ‘red’ or ‘#ff0000’. A small swatch next to the input box displays the colour you have chosen.
- **Embed EXIF data into image**: Select this to embed EXIF data into each JPEG frame.
- **Importance**: *Normal*, *Less important* or *Not important*. For the less important choices, connection problems are logged at a lower severity.
- **Startup Delay**: Seconds ``zmc`` waits before it starts capturing. Useful to stagger many cameras or to wait for a slow device.
