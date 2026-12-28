Location Tab
------------

The Location tab records where the camera is. It appears when :guilabel:`OPT_USE_GEOLOCATION` is turned on under :guilabel:`Options` -> :guilabel:`System`.

.. figure:: images/define-monitor-location.png

    Monitor Location Tab

- **Latitude** and **Longitude**: Enter them in decimal degrees, or in degrees, minutes and seconds in the second box.
- **Get Current Location**: Fills them in with the location your browser reports.

When the Leaflet library is installed, the tab also shows a map with a marker that you can drag to the camera's position. The map tiles come from the provider set in :guilabel:`OPT_GEOLOCATION_TILE_PROVIDER`, with :guilabel:`OPT_GEOLOCATION_ACCESS_TOKEN` if the provider needs one.

The monitor's latitude and longitude are stored with each new event.
