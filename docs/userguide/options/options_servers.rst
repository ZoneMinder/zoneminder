Options - Servers
-----------------

.. image:: images/Options_Servers.png

The Servers tab sets up multiple ZoneMinder servers that share one database and a shared file system for event data. The table lists each server with its URL and paths, status, number of monitors, CPU load, memory and swap, and which processes it runs.

Press Add New Server to add one, or click a server to edit it:

Name - The name of the server.

Protocol, Hostname, Port - How browsers reach that server's web interface.

Path To Index, Path To ZMS, Path To Api - Where the web interface, the streaming program and the API are on that server.

Run Stats Process, Run Audit Process, Run Trigger Process, Run Event Notification Process - Which background processes run on that server. New servers run stats and audit, but not trigger or event notification.

To delete servers, mark them and press Delete. A server that monitors, storage areas or scheduled tasks still use cannot be deleted.

All servers must have a working web interface, because the live view of a monitor comes from the server that captures it. On each server, edit ``/etc/zm/zm.conf`` (or a file in ``conf.d``) and set ``ZM_SERVER_NAME`` (or ``ZM_SERVER_HOST``) to the Name entered here.
