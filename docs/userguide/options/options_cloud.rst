Options - ZoneMinder+
---------------------

ZoneMinder+ is a subscription service at https://cloud.zoneminder.com for training custom object detection models from your annotations, curated annotation sets, auto-annotation of event video and plugins. This tab connects ZoneMinder to your ZoneMinder+ account.

CLOUD_URL - The address of the ZoneMinder+ service. Leave it as ``https://cloud.zoneminder.com`` unless you run your own. It must be an ``http`` or ``https`` address.

CLOUD_API_KEY - The API key this server uses to reach your account. Log in at cloud.zoneminder.com, open Account > ZoneMinder+, and create a key for this server. The key is shown only once: copy it into this option and save. Keys start with ``zmp_``. Give each ZoneMinder server its own key, so you can revoke one, for example when you retire a server, without affecting the others. Only users who can edit System options can see or use the key.

Test connection - Asks ZoneMinder+ which account the saved key belongs to and shows the account, the subscription plan, its status and expiry, and the features it includes. It uses the saved options, so save any changes first. An account without a subscription still connects, but ZoneMinder+ features are not available to it.
