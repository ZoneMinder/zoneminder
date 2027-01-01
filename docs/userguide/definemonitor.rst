Defining Monitors
=================

In ZoneMinder the source of a video stream is called a Monitor and this can come from many types of sources, most commonly from an IP network camera. A Monitor can also be defined using a locally connected USB camera, files containing video and even locations on the internet using a Website URL.

.. tip::

    Please note that in the User Guide the notation of :guilabel:`Link` means that you click on the specified link in the web interface to perform the specified action.

.. toctree::

    definemonitor/definemonitor_add
    definemonitor/definemonitor_general
    definemonitor/definemonitor_source
    definemonitor/definemonitor_analysis
    definemonitor/definemonitor_recording
    definemonitor/definemonitor_viewing
    definemonitor/definemonitor_onvif
    definemonitor/definemonitor_timestamp
    definemonitor/definemonitor_buffers
    definemonitor/definemonitor_control
    definemonitor/definemonitor_x10
    definemonitor/definemonitor_actions
    definemonitor/definemonitor_misc
    definemonitor/definemonitor_location
    definemonitor/definemonitor_mqtt

If you used Function in 1.36 or earlier
---------------------------------------

Up to 1.36 each monitor had a single Function setting. It is now three settings: :guilabel:`Capturing` on the Source tab, :guilabel:`Motion Detection` on the Analysis tab and :guilabel:`Recording` on the Recording tab. An upgrade converts every monitor. This table shows what each Function value became.

=========  =========  ================  =====================
Function   Capturing  Motion Detection  Recording
=========  =========  ================  =====================
None       None       None              Always
Monitor    Always     None              None
Modect     Always     Always            On Motion/Trigger/etc
Record     Always     None              Always
Mocord     Always     Always            Always
Nodect     Always     None              On Motion/Trigger/etc
=========  =========  ================  =====================

With Capturing set to None nothing is captured, so the Recording value in the first row has no effect.
