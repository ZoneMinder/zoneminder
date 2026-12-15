Options - ZoneMinder+
---------------------

ZoneMinder+ is a subscription service at https://cloud.zoneminder.com for training custom object detection models from your annotations, curated annotation sets, auto-annotation of event video and plugins. This tab connects ZoneMinder to your ZoneMinder+ account.

CLOUD_URL - The address of the ZoneMinder+ service. Leave it as ``https://cloud.zoneminder.com`` unless you run your own. It must be an ``http`` or ``https`` address.

CLOUD_API_KEY - The API key this server uses to reach your account. Log in at cloud.zoneminder.com, open Account > ZoneMinder+, and create a key for this server. The key is shown only once: copy it into this option and save. Keys start with ``zmp_``. Give each ZoneMinder server its own key, so you can revoke one, for example when you retire a server, without affecting the others. Only users who can edit System options can see or use the key.

CLOUD_MODEL_DIR - Where models trained on ZoneMinder+ are installed. Each model gets its own directory, ``zmplus_`` followed by the training job's number, holding the ONNX model and ``zmplus.json``, which describes where it came from. The default, ``/var/lib/zmeventnotification/models``, is where pyzm looks for models; pyzm is what ``zm_detect`` and the event notification server use. The web server must be able to write to this directory.

Test connection - Asks ZoneMinder+ which account the saved key belongs to and shows the account, the subscription plan, its status and expiry, and the features it includes. It uses the saved options, so save any changes first. An account without a subscription still connects, but ZoneMinder+ features are not available to it.

Uploading annotations
^^^^^^^^^^^^^^^^^^^^^

With a key set, users who can edit System options see **Upload to ZoneMinder+** in the sidebar of an event's training view. It sends the saved training dataset (every annotated frame and background frame in the training data directory) to your account as a new dataset, which is listed on the account's datasets page at cloud.zoneminder.com. Give it a name, or leave the name empty to use this server's name and the date.

Classes are sent by name, so datasets from different servers can be combined. Images ZoneMinder+ already has, from an earlier upload, are not sent again, so uploading again after annotating more frames sends only the new ones.

**Let ZoneMinder use these images to improve the shared models** is off by default. Leave it off to keep the images for your own models only.

Frames whose boxes use a class name ZoneMinder+ cannot take, whose boxes lie outside the image, or whose image file is missing or not a JPEG are skipped, and the upload says how many. As the training dataset holds frames from every monitor, uploading needs access to all monitors.

Training models
^^^^^^^^^^^^^^^

Below the upload, **ZoneMinder+ models** lists the datasets this account has finished uploading and its training jobs. To train a model, choose a dataset, the model to start from and the number of epochs, then press **Train**:

- ``yolo11n`` runs fastest and is the least accurate.
- ``yolo11m`` runs slowest and is the most accurate.
- ``yolo11s`` is the default, between the two.

Training needs a subscription that includes training, and a dataset with labelled boxes and at least 10 images. Each account can have two jobs queued or running at once. The list shows each job's progress and refreshes while a job is queued or running. A queued or running job can be cancelled.

When a job is done, the list shows its mAP50, a score from 0 to 1 for how well the model finds the labelled objects in images held back from training. A box counts as found when it overlaps the labelled one by at least half. Higher is better. Press **Install** to download the model into CLOUD_MODEL_DIR. ZoneMinder checks the download against the hash ZoneMinder+ lists for the model, and installs nothing if they differ. pyzm finds the model by its directory, as ``zmplus_<job number>``, the next time it loads its models.

Models can also be downloaded from the training page of your account at cloud.zoneminder.com. They remain yours to download and use after a subscription ends.
