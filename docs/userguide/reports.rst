Reports
=======

The :guilabel:`Reports` menu holds saved reports. A report has a name and a :doc:`filter <filterevents>`. It charts the recorded time of the matching events by hour of the day, with one line for each day. Click :guilabel:`Add New Report`, enter a :guilabel:`Name`, choose a saved filter and click :guilabel:`Save`. You need permission to view Events to see a report and to edit Events to create one. Only the person who created a report, or a user who may edit System, can change or delete it. Deleting from the list also needs permission to edit Events.

Audit Events Report
-------------------

.. image:: images/reports-audit.png

The :guilabel:`Audit Events Report` menu looks for problems in your recordings. For each monitor it shows the number of events, the first and last event, the shortest and longest gaps between events, and the files that are missing or have zero size. It covers events that ran during the time range in :guilabel:`Event Start Time`, which by default runs from two hours ago to one hour ago. An event saved only as JPEG images has no video file and is counted as missing.
