Scheduled tasks
===============

Scheduled tasks run a command at set times, for example to change the run state every evening. Open :guilabel:`Options` and choose the :guilabel:`Scheduled Tasks` tab. You need permission to view System to see the list, and to edit System to change it.

The server needs cron and its ``crontab`` command, and the web user must be allowed to use it. If ZoneMinder cannot write the crontab, it saves the task and shows an error, and the task does not run.

The list shows each task's :guilabel:`Name`, :guilabel:`When` it runs, the :guilabel:`Command`, the :guilabel:`Server` and whether it is :guilabel:`Enabled`. Tick tasks and click :guilabel:`Delete` to remove them. Click a name to edit it.

Adding a task
-------------

Click :guilabel:`Add a scheduled task` and fill in:

.. image:: images/scheduledtasks-add.png

:guilabel:`Name`
    What the task is for.
:guilabel:`Command`
    What to run. It runs as the web user. Write a literal percent sign as ``\%``.
:guilabel:`When`
    Pick how often (every day, every weekday, every weekend day, or a day of the week) and the time, for example every Monday at 19:00. For any other schedule, open :guilabel:`Enter as cron` and give the five-field cron specification.
:guilabel:`Server`
    The server that runs the task, or :guilabel:`Every server`.
:guilabel:`Enabled`
    Untick to keep the task without running it.

Click :guilabel:`Save`. ZoneMinder writes the enabled tasks into the web user's crontab. It only rewrites its own block there and leaves other entries alone.

On a multi-server system, ZoneMinder writes only the crontab of the server whose web interface you are using. A task for another server takes effect once you save a task in that server's web interface.

Limiting which commands can run
-------------------------------

The **ALLOWED_COMMANDS** option in :guilabel:`Options`, :guilabel:`System` lists the programs that scheduled tasks and filters may run. Give a comma separated list, writing each program exactly as the command calls it, preferably as a full path. A command whose first word is not on the list is refused, and while the list is set a command may not contain characters that would start a second program. It is empty by default, which places no limit.
