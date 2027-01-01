Vulkan motion detection
=======================

Build with ``-DZM_VULKAN=ON``. Debian requires ``libvulkan-dev`` and ``glslang-tools``.
Then set Motion Detection Backend to Vulkan on the Analysis tab of each monitor that should use it.
The ``ZM_VK_MONITOR`` environment variable is no longer read.

Set Analysis Image to Y-Channel and use one active full-frame Blobs zone with a 3x3 filter, matching alarm
and filter limits, no overload frames and both blend rates between 5% and 9%.
Vulkan requires grayscale or planar YUV, SSE2 fast blending and diagnostics off.
ZoneMinder falls back to the CPU for unsupported settings or driver errors.
