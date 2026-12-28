Options - Scheduled tasks
-------------------------

.. image:: images/Options_ScheduledTasks.png

This tab runs commands on a schedule using cron, from the web server user's own crontab. ZoneMinder rewrites only its own block there and leaves other entries alone. The commands run as the web server user, so adding one needs the same level of trust as a filter that runs a command. ALLOWED_COMMANDS (:doc:`options_system`) applies to them.

Press Add a scheduled task, then set:

Name - A name for the task.

Command - The command to run. A literal ``%`` must be written ``\%``.

When - Every day, weekday or weekend and so on at a given time, or a five field cron expression.

Server - Which server runs the task, or every server.

Enabled - Whether the task runs.

Mark tasks and press Delete to remove them.
