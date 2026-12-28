Options - API
-------------

.. note::
  The ZoneMinder web interface does not use the API tokens discussed here. They apply to apps that use the ZoneMinder API, such as zmNinja and zmNg.

This tab lists the users so that you can revoke their API tokens. It needs OPT_USE_API (System tab) to be on; when it is off the tab says that the APIs are disabled. For how the API and its tokens work, see :doc:`/api`.

.. image:: images/Options_API.png

To revoke some users' tokens, tick Revoke Token beside each one and press Update. Revoke All Tokens does it for every user. A user whose tokens are revoked has to log in again with user name and password. Changing a user's password also revokes that user's tokens.

A refresh token lasts 24 hours. An access token lasts ``AUTH_HASH_TTL`` hours (2 by default).
