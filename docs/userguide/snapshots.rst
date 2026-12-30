Snapshots
=========

A snapshot saves what several cameras see at one moment. ZoneMinder records a short event on each monitor, archives those events so purge filters that skip archived events leave them alone, and groups them together.

Snapshots are off by default. Turn on **FEATURES_SNAPSHOTS** under :guilabel:`Options`, :guilabel:`Display` to use them. Users need permission for Snapshots in their user or role settings, and edit permission on the monitors they capture. See :doc:`options/options_users`.

Taking a snapshot
-----------------

On the Montage view, or in the live mode of Montage Review, click :guilabel:`Snapshot`. ZoneMinder captures every monitor on the screen that you may edit, and opens the new snapshot.

Viewing snapshots
-----------------

.. image:: images/snapshots-list.png

The :guilabel:`Snapshots` menu lists them with their Id, :guilabel:`Reference`, :guilabel:`Notes`, :guilabel:`When` and a thumbnail. Tick snapshots and click the delete button to remove them. Deleting a snapshot does not delete its events, which stay archived.

Open a snapshot to set its :guilabel:`Reference` and :guilabel:`Notes`, then click :guilabel:`Save`. People with edit permission for Snapshots, and the person who took it, can save. You can also :guilabel:`Export` or :guilabel:`Download` the snapshot, and :guilabel:`Delete` it if you may edit Snapshots. Click a thumbnail to open its event.
