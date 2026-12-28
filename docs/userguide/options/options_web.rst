Options - Display
-----------------
This screen lets you customize several aspects of the web interface of ZoneMinder. A partial screenshot is shown below:

.. image:: images/Options_web.png


SKIN_DEFAULT - The skin used by default. A user can pick another for their session on the :doc:`This Session tab <options_display>`.

CSS_DEFAULT - The set of CSS files used by default with the skin.

BANDWIDTH_DEFAULT - The bandwidth profile (``low``, ``medium`` or ``high``) used until a browser chooses another. See :doc:`options_bw`.

LANG_DEFAULT - The language of the web interface (``en_gb`` by default).

LOCALE_DEFAULT - The locale used to format dates and times. Empty (the default) uses the server's locale.

DATE_FORMAT_PATTERN, TIME_FORMAT_PATTERN, DATETIME_FORMAT_PATTERN - Override the date, time and date and time formats of the locale. Use ICU patterns, described in the `ICU date and time guide <https://unicode-org.github.io/icu/userguide/format_parse/datetime/>`__. Leave empty to use the locale's formats.

FEATURES_SNAPSHOTS - Turns on snapshots (off by default). Users with Edit permission for Snapshots get a snapshot button on the montage and montage review pages, and users with View get a Snapshots item in the menu. A snapshot records a short, archived event on each monitor shown that the user can edit, and groups them.

WEB_HOMEVIEW - The page shown after login: Console (the default), Events, Map, Montage, Montage Review or Watch. A user's own Home View overrides this.

WEB_NAVBAR_TYPE - The default navigation bar: ``normal``, ``collapsed`` or ``left``.

WEB_NAVBAR_LINKS - Extra links for the navigation bar, as HTML ``<a>`` tags separated by commas. See also the :doc:`Menu tab <options_menu>`.

WEB_NAVBAR_STICKY - Keeps the navigation bar in view when you scroll (on by default).

WEB_TITLE - The name of the installation shown in the web interface.

WEB_TITLE_PREFIX - If you have more than one installation of ZoneMinder it can be helpful to display different titles for each one. Changing this option allows you to customise the window titles to include further information to aid identification.

HOME_URL - the link to navigate to, when a user clicks on the top left title. It is used only when HOME_ABOUT is off.

HOME_CONTENT - The HTML shown in the top left corner. It is used only when HOME_ABOUT is off.

HOME_ABOUT - Makes the top left logo a menu with links to ZoneMinder, the documentation and support (on by default).

WEB_CONSOLE_BANNER - Allows the administrator to place an arbitrary text message near the top of the web console. This is useful for the developers to display a message which indicates the running instance of ZoneMinder is a development snapshot, but it can also be used for any other purpose as well.

WEB_EVENT_DISK_SPACE - Shows the disk space used by events on the export page (on by default). The events list always has a disk space column.

WEB_ID_ON_CONSOLE - Some find it useful to have the monitor id always visible on the console. This option will add a column listing it. Note that if it is disabled, you can always hover over the monitor to see the id as well.

WEB_ID_ON_FILTER - Puts each saved filter's id before its name in the list on the filter page (on by default).

OPT_EXPORT_TIMESTAMP_TRACK - Adds a subtitle track with the wall clock time, updated every second, to exported MP4 videos (off by default).

WEB_POPUP_ON_ALARM - When viewing a live monitor stream you can specify whether you want the window to pop to the front if an alarm occurs when the window is minimised or behind another window. This is most useful if your monitors are over doors for example when they can pop up if someone comes to the doorway.

WEB_SOUND_ON_ALARM - When viewing a live monitor stream you can specify whether you want the window to play a sound to alert you if an alarm occurs.

WEB_ALARM_SOUND - The sound to play, chosen from the files in ZoneMinder's sounds directory (``snap.ogg`` by default). WEB_SOUND_ON_ALARM must be on.

WEB_COMPACT_MONTAGE - Hides the status text under each monitor on the montage view by default.

WEB_EVENT_SORT_FIELD - Events in lists can be initially ordered in any way you want. This option controls what field is used to sort them. You can modify this ordering from filters or by clicking on headings in the lists themselves. Bear in mind however that the 'Prev' and 'Next' links, when scrolling through events, relate to the ordering in the lists and so not always to time based ordering.

WEB_EVENT_SORT_ORDER - Events in lists can be initially ordered in any way you want. This option controls what order (ascending or descending) is used to sort them. You can modify this ordering from filters or by clicking on headings in the lists themselves. Bear in mind however that the 'Prev' and 'Next' links, when scrolling through events, relate to the ordering in the lists and so not always to time based ordering.

WEB_EVENTS_PER_PAGE - The number of rows per page on the events and console lists (25 by default).

WEB_LIST_THUMBS - Ordinarily the event lists just display text details of the events to save space and time. By switching this option on you can also display small thumbnails to help you identify events of interest. The size of these thumbnails is controlled by the following two options.

WEB_LIST_THUMB_WIDTH - This options controls the width of the thumbnail images that appear in the event lists. It should be fairly small to fit in with the rest of the table. If you prefer you can specify a height instead in the next option but you should only use one of the width or height and the other option should be set to zero. If both width and height are specified then width will be used and height ignored.

WEB_LIST_THUMB_HEIGHT - This options controls the height of the thumbnail images that appear in the event lists. It should be fairly small to fit in with the rest of the table. If you prefer you can specify a width instead in the previous option but you should only use one of the width or height and the other option should be set to zero. If both width and height are specified then width will be used and height ignored.

WEB_ANIMATE_THUMBS - Plays or enlarges a thumbnail when you point at it (on by default). WEB_LIST_THUMBS must be on.

WEB_ANIMATIONS - Turns page animations on or off (on by default).

WEB_XFRAME_WARN - When creating a Web Site monitor, if the target web site has X-Frame-Options set to sameorigin in the header, the site will not display in ZoneMinder. This is a design feature in most modern browsers. When this condition occurs, ZoneMinder will write a warning to the log file. To get around this, one can install a browser plugin or extension to ignore X-Frame headers, and then the page will display properly. Once the plugin or extension has ben installed, the end user may choose to turn this warning off

WEB_FILTER_SOURCE - This option only affects monitors with a source type of Ffmpeg or WebSite. This setting controls what information is displayed in the Source column on the console. Selecting 'None' will not filter anything. The entire source string will be displayed, which may contain sensitive information. Selecting 'NoCredentials' will strip out usernames and passwords from the string. If there are any port numbers in the string and they are common (80, 554, etc) then those will be removed as well. Selecting 'Hostname' will filter out all information except for the hostname or ip address. When in doubt, stay with the default 'Hostname'. This feature uses the php function 'url_parts' to identify the various pieces of the url. If the url in question is unusual or not standard in some way, then filtering may not produce the desired results.

WEB_FILTER_SETTINGS_POSITION - With the left navigation bar, puts the filter settings in the ``sidebar`` (the default) or ``inline`` in the page.

WEB_BUTTON_STYLE - How buttons are drawn: ``icons+text`` (the default), ``icons`` or ``text``.

WEB_SHOW_SERVER_STATS - Shows server statistics such as load and storage use in the navigation bar (on by default).

WEB_LOGIN_MESSAGE - Text shown above the login form. Line breaks are kept and HTML is shown as plain text.

WEB_SHOW_NAV_BUTTONS - Shows the Back and Refresh buttons on pages (on by default).
