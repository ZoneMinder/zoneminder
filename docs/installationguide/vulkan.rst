Vulkan motion detection
=======================

Build with ``-DZM_VULKAN=ON``. Debian requires ``libvulkan-dev`` and ``glslang-tools``.
Then set Motion Detection Backend to Vulkan on the Analysis tab of each monitor that should use it.
The ``ZM_VK_MONITOR`` environment variable is no longer read.

The graphics card compares each frame with the reference image, blends the reference, and counts and filters the
changed pixels of every zone. Finding blobs and scoring stay on the CPU, in the same code CPU motion detection uses,
so both choices give the same scores. All zone types, check methods, filter sizes, blend rates, pixel formats and
frame sizes work, on the main and the secondary stream, and so do the diagnostic images.

ZoneMinder falls back to the CPU after a driver error, or when the frame and zones need a larger buffer than the
card allows. The monitor's log gives the reason.
