Requirements
============

.. contents::

This page is for people who package ZoneMinder or build it from source. The
distro packages install what they need. ZoneMinder itself does not: configure
only warns about a missing Perl module, and does not look for PHP extensions.

Oldest versions
---------------

"Enforced" is what the build files ask for, and for PHP the packages. Configure stops
if CMake, the compiler or FFmpeg is older; an older gSOAP is left out, and with it
ONVIF events. "Oldest built" is the oldest version among the distros that ZoneMinder's
own package builds use, Enterprise Linux 8 and Ubuntu 22.04. Older versions may work,
but nothing tests them.

==================  ==================  ===========================================
Component           Enforced            Oldest built
==================  ==================  ===========================================
PHP                 8.0                 8.1 (Ubuntu 22.04)
CMake               3.12                3.22 (Ubuntu 22.04)
C++ compiler        C++17               GCC 8.5 (Enterprise Linux 8)
FFmpeg              libavutil 55.34     FFmpeg 4.4 (both)
gSOAP (optional)    2.8.91              2.8.91 (Enterprise Linux 8)
Perl                none                5.26 (Enterprise Linux 8)
MariaDB             none                10.3 (Enterprise Linux 8)
MySQL               none                8.0 (Ubuntu 22.04)
==================  ==================  ===========================================

The package builds do not start a database, so the last two rows are the versions
those distros ship.

Recommended versions
--------------------

These recommendations align with what each upstream project supported at the time of
this update, 28 December 2026. PHP 8.2 is left out because its support ends on 31
December 2026. Older packages may still work, down to the versions above, but their own
projects no longer fix them. Use the newest point release of a series. GCC and CMake are
only needed to build; for CMake this is the oldest series still offered for download.

==================  ===================  ===========================================
Component           Recommended          Upstream support
==================  ===================  ===========================================
PHP                 8.3 or newer         `Until 31 December 2027`__
MariaDB             10.11 or newer LTS   `Until 16 February 2028`__
MySQL               8.4 or 9.7 LTS       `8.0 ended in April 2026`__
OpenSSL             3.5 LTS, 4.0 or 4.1  `3.5 until 8 April 2030`__. 3.0 has ended.
Perl                5.40 or newer        `Security fixes only`__, older series ended
FFmpeg              4.4.9 or newer       `Oldest series still patched`__. 5.0, 6.0 and
                                         7.0 are not.
GCC                 14 or newer          `Oldest supported series`__
CMake               3.31 or newer        `Oldest series offered`__
==================  ===================  ===========================================

__ https://www.php.net/supported-versions.php
__ https://mariadb.org/about/#maintenance-policy
__ https://www.mysql.com/support/eol-notice.html
__ https://openssl-library.org/source/
__ https://perldoc.perl.org/perlpolicy
__ https://ffmpeg.org/download.html
__ https://gcc.gnu.org/
__ https://cmake.org/download/

What Debian 13, Ubuntu 26.04 and Enterprise Linux 10 package meets this table. Debian
has MariaDB but not MySQL, and FFmpeg for Enterprise Linux comes from RPM Fusion.
Older distros that are still supported may patch their own older packages, so a version
below this table is not by itself unpatched there: look at the distro's security
updates.

The curl, gSOAP and Mosquitto projects publish only their current release for free. Use
that, or the distro's package.

Libraries
---------

Required: FFmpeg (libavcodec, libavdevice, libavfilter, libavformat, libavutil,
libswresample, libswscale), libjpeg, the MySQL or MariaDB client library, OpenSSL,
and libcurl unless ``ZM_NO_CURL`` is on. GnuTLS can replace OpenSSL only together
with libjwt (``ZM_CRYPTO_BACKEND=gnutls``, ``ZM_JWT_BACKEND=libjwt``).

Optional, used when found: gSOAP with OpenSSL (ONVIF events), libmosquitto and
libmosquittopp (MQTT), libvncclient (VNC monitors), the V4L2 headers
(local cameras), libv4l2 (more local camera formats), nlohmann-json (AI results),
libunwind (better backtraces), PCRE2 and zlib.

PHP extensions
--------------

Some distros, Alpine for one, package each of these separately.

- Every page: ``pdo_mysql``, ``intl``, ``mbstring``, ``session``, ``json``,
  ``ctype``, ``filter``, ``hash``
- The API: ``apcu``, its cache does not start without it
- Images: ``gd`` with JPEG support
- Talking to the daemons: ``sockets``, ``shmop``
- Finding cameras on the network: ``curl``, ``simplexml``
- Downloads and XML from the API: ``fileinfo``, ``dom``, ``simplexml``

Perl modules
------------

These are the modules that do not come with Perl. Enterprise Linux and Fedora also
split Perl's own modules into packages; ``perl-core`` installs those.

The daemons and scripts:

- ``DBI``, with ``DBD::MariaDB`` or ``DBD::mysql``. ``DBD::mysql`` 5 cannot connect
  to a MariaDB server.
- ``Sys::Mmap``, ``Sys::MemInfo``
- ``Date::Manip``, ``Date::Format``, ``Date::Parse``
- ``JSON::MaybeXS``, ``Number::Bytes::Human``
- ``LWP::UserAgent``, with ``LWP::Protocol::https`` for https, ``HTTP::Request``,
  ``URI``, ``URI::Escape``, ``IO::Socket::SSL``

Only for one feature:

==============================================================  ==============================================
Module                                                          Needed for
==============================================================  ==============================================
``URI::Encode``                                                 Amcrest HTTP, Grandstream, HikVision, M8640 and
                                                                Vivotek ePTZ control, ``zmfilter.pl``
``DateTime``                                                    ONVIF, Reolink and Netcat control
``HTTP::Cookies``                                               Axis V2, HikVision and Uniview control
``XML::LibXML``                                                 Grandstream and HikVision control, ONVIF probing
``Crypt::Mode::CBC``, ``Crypt::PK::RSA``                        AMLink control
``Device::SerialPort``                                          ``zmtrigger.pl``; Pelco-D, Pelco-P and Visca
                                                                control
``Class::Std::Fast``, ``SOAP::WSDL``, ``Data::UUID``            ONVIF probing, ``zmonvif-trigger.pl``
``IO::Socket::Multicast``                                       ONVIF probing
``SOAP::Lite``, ``SOAP::Transport::HTTP``, ``Data::Dump``       ``zmonvif-trigger.pl``
``Archive::Zip``, ``MIME::Entity``, ``MIME::Lite``,             ``zmfilter.pl``: archives, email and upload
``HTML::FormatText``, ``Net::SFTP::Foreign``
``Net::Amazon::S3``, ``Net::Amazon::S3::Vendor::Generic``       S3 storage
``Image::Info``, ``File::Slurp``                                Image sizes, reading files
``Sys::CPU``                                                    ``zmtelemetry.pl``
``Crypt::Eksblowfish::Bcrypt``, ``PHP::Serialization``          ``zmupdate.pl``, upgrading old databases
``X10::ActiveHome``                                             ``zmx10.pl``
==============================================================  ==============================================

Programs
--------

- the database client, ``mariadb`` and ``mariadb-dump`` or ``mysql`` and
  ``mysqldump``: ``zmupdate.pl`` upgrades and backs up the database with them
- ``killall`` (psmisc), which ``zmdc.pl`` runs when it starts
- ``ffmpeg`` and ``ffprobe``, for generating event videos and reading their length
- polkit's ``pkexec``, for starting and stopping ZoneMinder with systemd and for
  ``arp-scan``
- ``sudo``, for shutting down the host and restarting dnsmasq from the web
- ``zip`` and ``tar``, for exporting events
- ``ip`` or ``ifconfig``, and ``arp`` or ``arp-scan``, for finding cameras
- ``crontab``, for scheduled tasks
- ``v4l2-ctl`` (v4l-utils), for the controls of local cameras
- ``wget``, for probing some cameras
