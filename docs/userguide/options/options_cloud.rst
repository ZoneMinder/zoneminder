Options - ZoneMinder+
---------------------

ZoneMinder+ is a subscription service at https://cloud.zoneminder.com for training custom object detection models from your annotations, curated annotation sets, auto-annotation of event video and plugins. This tab connects ZoneMinder to your ZoneMinder+ account.

CLOUD_URL - The address of the ZoneMinder+ service. Leave it as ``https://cloud.zoneminder.com`` unless you run your own. It must be an ``http`` or ``https`` address.

CLOUD_API_KEY - The API key this server uses to reach your account. Log in at cloud.zoneminder.com, open Account > ZoneMinder+, and create a key for this server. The key is shown only once: copy it into this option and save. Keys start with ``zmp_``. Give each ZoneMinder server its own key, so you can revoke one, for example when you retire a server, without affecting the others. Only users who can edit System options can see or use the key.

Test connection - Asks ZoneMinder+ which account the saved key belongs to and shows the account, the subscription plan, its status and expiry, and the features it includes. It uses the saved options, so save any changes first. An account without a subscription still connects, but ZoneMinder+ features are not available to it.

Uploading annotations
^^^^^^^^^^^^^^^^^^^^^

With a key set, users who can edit System options see **Upload to ZoneMinder+** in the sidebar of an event's training view. It sends the saved training dataset (every annotated frame and background frame in the training data directory) to your account as a new dataset, which is listed on the account's datasets page at cloud.zoneminder.com. Give it a name, or leave the name empty to use this server's name and the date.

Classes are sent by name, so datasets from different servers can be combined. Images ZoneMinder+ already has, from an earlier upload, are not sent again, so uploading again after annotating more frames sends only the new ones.

**Let ZoneMinder use these images to improve the shared models** is off by default. Leave it off to keep the images for your own models only.

Frames whose boxes use a class name ZoneMinder+ cannot take, whose boxes lie outside the image, or whose image file is missing or not a JPEG are skipped, and the upload says how many. As the training dataset holds frames from every monitor, uploading needs access to all monitors.
