Options - DHCP
--------------

The DHCP tab manages a dnsmasq DHCP server on the ZoneMinder machine, for example to give cameras on their own network fixed addresses. It appears only when ``ZM_PATH_DNSMASQ_CONF`` is set to the path of the dnsmasq configuration file, in a file under ``conf.d``. Viewing it needs View permission for System and changing it needs Edit permission. The web server user needs ``sudo`` rights to start, stop and restart ``dnsmasq.service``, and must be able to write the configuration file.

Service - Shows whether dnsmasq is active, with a Start or Stop button.

Configuration:

Interface - The network interface to serve.

Bind Interfaces - Whether dnsmasq listens only on that interface.

DHCP Range - The first and last address to hand out, and how long a lease lasts.

DHCP Authoritative - Set this when dnsmasq is the only DHCP server on the network.

Gateway - The router address given to clients.

Leases - Lists the devices that have a lease, with Hostname, Mac Address, IP Address, expiry and the matching monitor. Change an IP Address to reserve it for that device.

Press Save to write the configuration and restart dnsmasq.
