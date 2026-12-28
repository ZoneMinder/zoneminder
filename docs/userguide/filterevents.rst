Filtering Events
================

Filters allow you to define complex conditions with associated actions in ZoneMinder. Examples could include:

* Send an email each time a new event occurs for a specific monitor
* Delete events that are more than 10 days old

And many more.

The filter window can be opened from the :guilabel:`Filters` menu, or from the :guilabel:`Filter` button on the events list.

You can use the filter window to create your own filters or to modify existing ones. You can even save your favourite filters to re-use at a future date. Filtering itself is fairly simple; you add one row for each expression with the :guilabel:`+` button, and remove rows with :guilabel:`-`. You then select what you want to filter on and how the expressions relate by choosing whether they are 'and' or 'or' relationships. For filters comprised of many expressions you will also get the option to bracket parts of the filter to ensure you can express it as desired. Then if you like choose how you want your results sorted and whether you want to limit the amount of events displayed.


Here is what the filter window looks like

.. image:: images/filter-filterview.png
	:width: 800px

* *A*: This is the :guilabel:`Use Filter` dropdown, where you can select saved filters. A filter that runs in the background has ``*`` after its name, and one that runs concurrently has ``&``. ZoneMinder comes with a PurgeWhenFull filter that deletes events once the disk is 95% full.
* *B*: If you are creating a new filter, you can type in a name for your filter here
* *C*: This is where you specify conditions that need to match before the filter is executed. You use the "+" and "-" buttons to add/delete conditions
* *D*: This allows you to perform sorting and limiting operations on the output before you take an action. With :guilabel:`Lock Rows` ticked, :guilabel:`Skip Locked` leaves out events that another filter is working on.
* *E*: This is where you specify what needs to happen when the conditions match:

	* Archive all matches: sets the archive field to 1 in the Database for the matched events.
	  Think of 'archiving' as grouping them under a special category - you can view archived
	  events later and also make sure archived events don't get deleted, for example

    .. todo ::
      For the "create video" filter, put in more details on how it works, any dependencies etc.

	* Unarchive all matches: sets the archive field back to 0 for the matched events.
	* Update used disk space: calculates how much disk space is currently taken by the event and updates the db record.
	* Create video for all matches: ffmpeg will be used to create a video file (mp4) out of all the stored jpgs if using jpeg storage. Only shown when ``OPT_FFMPEG`` is enabled.
	* Upload all matches: uploads the event files to the remote server set in the Upload options. Only shown when ``OPT_UPLOAD`` is enabled.
	* Email details of all matches: Sends an email to the configured address with details about the event. Only shown when ``OPT_EMAIL`` is enabled. You can set :guilabel:`Email To`, :guilabel:`Email Subject`, :guilabel:`Email Body` and :guilabel:`Email Server` on the filter. :guilabel:`Email Format` is :guilabel:`Individual` (one message per event) or :guilabel:`Summary`.
	* Message details of all matches: Uses an email to SMS gateway to send an SMS message for each match. Only shown when ``OPT_MESSAGE`` is enabled.
	* Execute command on all matches: Allows you to execute a command on the matched events. Only users who may edit System see this option. You can use replacement tokens in the command. If the command contains no tokens, the absolute path to the event is appended as the last argument. If it does contain tokens the path is not appended, so add %EPATH% yourself if the command needs it. eg: /usr/bin/script.sh %MN% will execute as /usr/bin/script.sh MonitorName, and /usr/bin/script.sh will execute as /usr/bin/script.sh /path/to/event. Please note that urls may contain characters like & that need quoting. So you may need to put quotes around them like /usr/bin/scrupt.sh "%MN%". The script should be readable and executable by your web server user. The **ALLOWED_COMMANDS** option in Options, System can limit which programs may be run.
	* Delete all matches: Deletes all the matched events.
	* Copy all matches: copies the event files to another location, specified in the dropdown.  The other location must be setup in the Storage Tab under options.
	* Move all matches: moves the event files to another location, specified in the dropdown.  The other location must be setup in the Storage Tab under options. The files are deleted from the original location.
	* Tag all matches: adds the chosen :doc:`tag <tags>` to the matched events. Only shown once at least one tag exists.
	* Run filter in background:  When checked, ZoneMinder will make sure the filter is checked regularly. For example, if you want to be notified of new events by email, you should make sure this is checked. Filters that are configured to run in the background have a “*” next to it.
	* Execute Interval: How often, in seconds, this filter is run when it runs in the background. The default is 60.
	* Run filter concurrently: Allows this filter to run in its own process thereby letting other filters run in parallel.
	* Lock Rows: the filter locks each event while it works on it, so that other filters do not act on the same event at the same time. A lock held longer than ``FILTER_LOCK_TIMEOUT`` (3600 seconds by default) lapses and another filter may take the event.

* *F*: Use 'List Matches' to 'test' your matching conditions. This will just match and show you what filters match. 'View Matches' shows the matching events in Montage Review and 'Export Matches' exports them. Use 'Execute' to actually execute the action after matching your conditions. It then says whether the filter ran, and the number of events it matched is in the log. Use 'Save' (or 'Save as' to keep the original) to save the filter for future use, 'Delete' to remove a saved filter and 'Reset' to clear your settings. Only the filter's owner, or a user who may edit System, can save over or delete a filter. 'Debug' shows the query the filter builds, how many events match and how the database runs it.

A saved filter has a :guilabel:`Filter log` panel under the form for users who can view System.

A few of the elements you can filter on need explanation:

* 'Date Time' matches events that were running at the time you give. 'Start Date/Time' and 'End Date/Time' match the start or end of the event. 'Current DateTime' is the time the filter runs.
* 'Date' and 'Time' variants (Start Date, End Time and so on) only contain the date or the time part.
* The 'Weekday' variants are the day of the week.
* 'Videoed', 'Uploaded', 'Emailed', 'Messaged' and 'Executed' are True or False, according to whether a filter has already done that to the event.
* 'Tags' matches the tags on an event. See :doc:`tags`.

.. note:: More details on filter conditions:

	The date and time elements take a very flexible free format, such as 'last Wednesday'. Two different parsers read it. :guilabel:`List Matches`, :guilabel:`View Matches`, :guilabel:`Export Matches` and :guilabel:`Debug` use the PHP strtotime function (https://www.php.net/manual/en/function.strtotime.php). :guilabel:`Execute` and background filters run zmfilter.pl, which uses the Perl Date::Manip package. Not all date formats are available in both, so if you save a filter to do automatic deletions or other tasks, make sure that the date and time format you use works with both. The safest type of format to use is ‘-3 day’ or similar, with easily parseable numbers and units in English.

	The other things you can filter on are all fairly self explanatory, except perhaps for 'Archive Status' which you can use to include or exclude Archived events. In general you'll probably do most filtering on un-archived events. There are also two elements, Disk Blocks and Disk Percent which don’t directly relate to the events themselves but to the disk partition on which the events are stored. These allow you to specify an amount of disk usage either in blocks or in percentage as returned by the ‘df’ command. They relate to the amount of disk space used and not the amount left free. Once your filter is specified, clicking 'List Matches' will filter the events according to your specification. As the disk based elements are not event related directly if you create a filter and include the term ‘Disk Percent > 95’ then if your current disk usage is over that amount when you run the filter then all events will be listed whereas if it is less then none at all will. As such the disk related terms will tend to be used mostly for automatic filters (see below). If you have created a filter you want to keep, you can name it and save it by clicking 'Save'.

	A saved filter can be applied automatically to delete events, upload events to another server, and send notifications of events to one or more email accounts. Emails and messages (essentially small emails intended for mobile phones or pagers) have a format defined in the Options screen, and may include a variety of tokens that can be substituted for various details of the event that caused them. This includes links to the event view or the filter as well as the option of attaching images or videos to the email itself. Be aware that tokens that represent links may require you to log in to access the actual page, and sometimes may function differently when viewed outside of the general ZoneMinder context. The tokens you can use are as follows.

    *    %EI%       Id of the event
    *    %EID%      Id of the event
    *    %EN%       Name of the event
    *    %EC%       Cause of the event
    *    %ED%       Event description
    *    %ET%       Time of the event
    *    %EL%       Length of the event
    *    %ELOC%     Location of event Latitude, Longitude
    *    %ETAGS%    Tags of the event, separated by commas
    *    %EVF%      File name of the event video
    *    %EF%       Number of frames in the event
    *    %EFA%      Number of alarm frames in the event
    *    %EST%      Total score of the event
    *    %ESA%      Average score of the event
    *    %ESM%      Maximum score of the event
    *    %EP%       Path to the event
    *    %EPATH%    Path to the event directory on disk
    *    %EPS%      Path to the event stream
    *    %EPF1%     Path to the frame view for the first alarmed event image
    *    %EPFM%     Path to the frame view for the (first) event image with the highest score
    *    %EPFMOD%   Path to image containing object detection, in frame view
    *    %EPFMODG%  Path to image containing object detection animated gif version, in frame view
    *    %EPI%      Path to the event images
    *    %EPI1%     Path to the first alarmed event image, suitable for use in img tags
    *    %EPIM%     Path to the (first) event image with the highest score, suitable for use in img tags
    *    %EPIMOD%   Path to image containing object detection, suitable for use in img tags
    *    %EPIMODG%  Path to image containing object detection animated gif version, suitable for use in img tags
    *    %EPISNAP%  Path to the snapshot image, which should be the frame with the most motion
    *    %EI1%      Attach first alarmed event image
    *    %EI1A%     Attach first alarmed event analysis image
    *    %EIM%      Attach (first) event image with the highest score
    *    %EIMA%     Attach (first) event analysis image with the highest score
    *    %EIMOD%    Attach image containing object detection
    *    %EIMODG%   Attach image containing object detection animated gif version
    *    %EISNAP%   Attach the snapshot image, which should be the frame with the most motion
    *    %EV%       Attach event mpeg video
    *    %EVM%      Attach event mpeg video in phone format
    *    %MID%      Monitor Id
    *    %MN%       Name of the monitor
    *    %MET%      Total number of events for the monitor
    *    %MEH%      Number of events for the monitor in the last hour
    *    %MED%      Number of events for the monitor in the last day
    *    %MEW%      Number of events for the monitor in the last week
    *    %MEM%      Number of events for the monitor in the last month
    *    %MEA%      Number of archived events for the monitor
    *    %MP%       Path to the monitor window
    *    %MPS%      Path to the monitor stream
    *    %MPI%      Path to the monitor recent image
    *    %FID%      Id of the current filter that matched
    *    %FN%       Name of the current filter that matched
    *    %FP%       Path to the current filter that matched
    *    %ZP%       Path to your ZoneMinder console

	Filtering is a powerful mechanism you can use to eliminate events that fit a certain pattern however in many cases modifying the zone settings will better address this. Where it really comes into its own is generally in applying time filters, so for instance events that happen during weekdays or at certain times of the day are highlighted, uploaded or deleted. Additionally using disk related terms in your filters means you can automatically create filters that delete the oldest events when your disk gets full. Be warned however that if you use this strategy then you should limit the returned results to the amount of events you want deleted in each pass until the disk usage is at an acceptable level. If you do not do this then the first pass when the disk usage is high will match, and then delete, all events unless you have used other criteria inside of limits. ZoneMinder ships with the PurgeWhenFull filter already installed and enabled. It runs in the background and deletes the oldest unarchived events, 100 at a time, once the disk is 95% full. To change what it does, select it in the filter window, modify it to your requirements and save it.


Saving filters
-----------------

When saving filters, if you want the filter to run in the background make sure you select the "Run filter in background" option. When checked, ZoneMinder will make sure the filter is checked regularly. For example, if you want to be notified of new events by email, you should make sure this is checked. Filters that are configured to run in the background have a "*" next to it.


How filters actually work
--------------------------
It is useful to know how filters actually work behind the scenes in ZoneMinder, in the event you find your filter not functioning as intended:

* Each filter set to run in the background will be run in it's own process called ``zmfilter.pl`` which retrieves filters from the Filters database table
* zmfilter.pl runs each filter every Execute Interval seconds (default is 60s, set separately on each filter)
* after each interval the filter will query the database and apply the action to each matching event.
* zmfilter.pl also reloads the filter every FILTER_RELOAD_DELAY seconds (default is 300s/5mins, can be changed in Options->System)
* In previous versions of ZoneMinder filter changes would not take immediate effect, but now the web ui will start/stop/restart filters as appropriate upon editing a filter.


Relative items in date strings
------------------------------

Relative items adjust a date (or the current date if none) forward or backward. The effects of relative items accumulate. Here are some examples:
 	
::

* 1 year
* 1 year ago
* 3 years
* 2 days

The unit of time displacement may be selected by the string ‘year’ or ‘month’ for moving by whole years or months. These are fuzzy units, as years and months are not all of equal duration. More precise units are ‘fortnight’ which is worth 14 days, ‘week’ worth 7 days, ‘day’ worth 24 hours, ‘hour’ worth 60 minutes, ‘minute’ or ‘min’ worth 60 seconds, and ‘second’ or ‘sec’ worth one second. An ‘s’ suffix on these units is accepted and ignored.

The unit of time may be preceded by a multiplier, given as an optionally signed number. Unsigned numbers are taken as positively signed. No number at all implies 1 for a multiplier. Following a relative item by the string ‘ago’ is equivalent to preceding the unit by a multiplier with value -1.

The string ‘tomorrow’ is worth one day in the future (equivalent to ‘day’), the string ‘yesterday’ is worth one day in the past (equivalent to ‘day ago’).

The strings ‘now’ or ‘today’ are relative items corresponding to zero-valued time displacement, these strings come from the fact a zero-valued time displacement represents the current time when not otherwise changed by previous items. They may be used to stress other items, like in ‘12:00 today’. The string ‘this’ also has the meaning of a zero-valued time displacement, but is preferred in date strings like ‘this thursday’.

When a relative item causes the resulting date to cross a boundary where the clocks were adjusted, typically for daylight saving time, the resulting date and time are adjusted accordingly.

The fuzz in units can cause problems with relative items. For example, ‘2003-07-31 -1 month’ might evaluate to 2003-07-01, because 2003-06-31 is an invalid date. To determine the previous month more reliably, you can ask for the month before the 15th of the current month. For example:
 	

::

 $ date -R
 
 Thu, 31 Jul 2003 13:02:39 -0700
 
 $ date --date='-1 month' +'Last month was %B?'
 
 Last month was July?
 
 $ date --date="$(date +%Y-%m-15) -1 month" +'Last month was %B!'
 
 Last month was June!


As this applies to ZoneMinder filters, you might want to search  for events in a period of time, or maybe for example create a purge filter that removes events older than 30 days.
For the later you would want at least two lines in your filter. The first line should be:

 [<Archive Status> <equal to> <Unarchived Only>] 

as you don't want to delete your archived events. 

Your second line to find events older than 30 days would be:

 [and <Start Date/Time><less than> -30 days] 

You use "less than" to indicate that you want to match events before the specified date, and you specify "-30 days" to indicate a date 30 days before the time the filter is run. Of course you could use 30 days ago as well(?).

You should always test your filters before enabling any actions based on them to make sure they consistently return the results you want. You can use the :guilabel:`List Matches` button to see what events are returned by your query.


.. _relative_caveat:

Caveat with Relative items
--------------------------

Relative dates like "now" or "1 minute ago" are worked out each time the filter runs, so a background filter always compares against the current time.

Troubleshooting tips
--------------------

If your filter is not working, here are some useful tips:

* Look at Info and Debug logs in Zoneminder 
* Run ``sudo zmfilter.pl --filter=<yourfiltername>`` from command line and see the log output
* Check how long your action is taking - zmfilter.pl will wait for the action to complete before it checks again
* If your filter matches what you expect with :guilabel:`List Matches` but not with :guilabel:`Execute` or when running in the background, the date or time may be read differently. :guilabel:`List Matches` uses the PHP strtotime function, while :guilabel:`Execute` and background filters use the Perl Date::Manip package. Run ``sudo zmfilter.pl --filter=<yourfiltername>`` from a terminal to check what zmfilter.pl does with it.
