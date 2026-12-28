Tags
====

Tags are a simple quick way to categorize events so that you can identify them easier.


Creating New Tags
-----------------
.. image:: images/tags-event.png

Creating new tags is as easy as typing a word in the tags field (in the column to the left of the video).  Pressing the space bar, comma, or Enter will create the new tag and add it to the event.


Adding Existing Tags to an Event
--------------------------------
Clicking in the tags field will show a dropdown list of all of the available tags in descending order of when they were last added to an event.

An existing tag can be added to the event by clicking it from the dropdown or by using the down/up arrow keys to highlight the desired tag and pressing Enter.

<Ctrl-Down Arrow> will add the tag most recently added to any event to the current event.

Typing in the tags field will filter the available tags to the ones that contain the text typed.

.. note::
  Since you can use the right/left arrows to move between events when the tags field doesn't have focus, you can quickly add the most recent tag with <Ctrl-Down Arrow> and then move to the next event with Right Arrow.  You can also use the Down Arrow to bring up the available tags to add a different tag before pressing the Right Arrow to move to the next event.


Removing Tags from an Event
---------------------------
Pressing the "x" to the right of a tag will remove it from the event.  When the tag is removed from the last event, the tag will be deleted from the available tags, unless a filter uses it to tag events.


Managing Tags
-------------
The :guilabel:`Manage Tags` button on the events list opens a page that lists every tag with the number of events that carry it. Click the number to see those events. To rename a tag, change its name and click the save icon next to it; you need permission to edit Events. You can delete only tags that no event carries and no filter adds, and ZoneMinder asks you to confirm.

A :doc:`filter <filterevents>` can also add a tag to the events it matches.


Filtering with Tags
===================
Add a :guilabel:`Tags` condition in the filter window, or use the :guilabel:`Tags` field above the events list. Choosing several tags in one condition finds events with any of them. To find events that have all of them, add one :guilabel:`Tags` condition per tag in the filter window and join them with "and". :guilabel:`No Tag` finds events without tags and :guilabel:`Any Tag` finds events with at least one.

Current Limitations
-------------------
1. There is no way to search for events with ONLY the specified tag or tags
