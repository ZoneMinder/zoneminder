General Tab
-----------

The General tab contains basic information about the Monitor to help distinguish it to ZoneMinder and the user. One very important parameter to note is the **Source Type** which must match the specific Monitor one wants to add. The selection of source type determines the information required for entry in the Source tab.

.. figure:: images/define-monitor-general.png

    Monitor General Tab

- **Id**: ZoneMinder assigns an Id number to each monitor. The field appears for a new monitor when other monitors exist. If there are gaps in the numbering, it lists some of the unused Ids. Leave it blank for automatic assignment, or enter an Id. Entering the Id of a deleted monitor brings that monitor back.
- **Monitor is Deleted, Undelete?**: Shown when you open a deleted monitor. Tick it and save to restore the monitor. Deleted monitors can be listed with the Status filter on the Console.
- **Name**: The name for your monitor, up to 64 characters. A description of location, area or purpose is useful. Names must be unique and may contain letters, digits, spaces and the characters ``_ - . ( ) : /``.
- **Notes**: Enter any additional information related to this Monitor. This is a purely informational field.
- **Device Class**: *Camera* (the default) or *Speaker*. Choose *Speaker* for a device such as a network speaker that has no picture. The Timestamp and Zones tabs and the image settings on the Analysis tab are then hidden.
- **Manufacturer**: The manufacturer of the camera. You can enter your own or select from the existing entries in the dropdown list. This is a purely informational field.
- **Model**: The model of the camera. You can enter your own or select from the existing entries in the dropdown list. This is a purely informational field.
- **Server**: Shown on multi-server installations. It sets which server runs the monitor. *Auto* picks the running server with the most free memory and lowest load when you save.
- **Source Type**: The type of video stream to capture. The settings on the Source tab depend on it. The default is Ffmpeg.

    - **Ffmpeg**: For network IP cameras, including all RTSP cameras.
    - **Remote**: For older cameras that stream HTTP.
    - **Local**: Locally attached USB cameras or capture cards. Only offered where ZoneMinder was built with Video For Linux support.
    - **File**: Streaming from a file.
    - **Web Site**: Shows a web page as a monitor. Only the General and Source tabs apply.
    - **VNC**: To stream from a VNC server.

- **Groups**: Shown when groups exist. Monitors can be combined into groups so that a smaller set can be viewed at one time in the web interface. A Monitor can be a member of multiple groups.
- **Triggers**: Only useful with X10. Tick the X10 box to have this monitor use the settings on the X10 tab. X10 support must first be enabled with :guilabel:`OPT_X10` in the Options menu. For other external triggering, see the ``zmtrigger.pl`` script. You can also control a camera from outside ZoneMinder, for example with ``cron`` jobs.
