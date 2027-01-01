Installation Guide
======================================

Supported distributions
-----------------------

ZoneMinder supports a distribution release while its vendor still gives free security updates
for it. For Ubuntu this means the LTS releases only. Packages are for 64-bit systems (amd64 and
arm64).

- Debian 12 and 13
- Ubuntu 22.04, 24.04 and 26.04
- RHEL, Rocky Linux, AlmaLinux and other EL clones 8, 9 and 10
- Fedora 44 and 45

ZoneMinder requires PHP 8.0 or newer.

After installing, open the web interface yourself straight away. With ZoneMinder 1.40 or a
current master build, a new install asks you to set the ``admin`` password or to turn logins off
(see :ref:`first_run`). With an older package logins start off, so turn them on under Options.

Contents:

.. toctree::
   :maxdepth: 2

   requirements
   packpack
   ubuntu
   debian
   redhat
   docker
   macos
   windows_wsl
   multiserver
   go2rtc
   vulkan
   dedicateddrive
