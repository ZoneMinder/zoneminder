# Notes for Debian packagers

There is no packaging in this folder. It is in two other places:

| Packages | Packaging |
|---|---|
| Debian's own | <https://salsa.debian.org/debian/zoneminder> |
| ZoneMinder's own for Debian and Ubuntu, on zmrepo | [`distros/ubuntu2004`](../ubuntu2004), used for every release despite its name |

The rest of this file is what a package has to deal with. `distros/ubuntu2004` is a working example of most of it.

## Source

The build needs four git submodules:

- `dep/CxxUrl`
- `dep/RtspServer`
- `web/api/app/Plugin/Crud`
- `web/api/app/Plugin/CakePHP-Enum-Behavior`

The "Source code" archives that GitHub adds to each release leave them out. Some releases also have a `zoneminder-<version>.tar.gz`, which includes them. If the release has no such file, fetch the submodules at the commits recorded in the release tag.

Some JavaScript libraries are included only in minified form. Debian keeps the readable versions in `debian/missing-sources`.

## Paths

`CMakeLists.txt` describes every option. These are the ones a package is most likely to set:

| Option | `distros/ubuntu2004` uses |
|---|---|
| `ZM_CONFIG_DIR` | `/etc/zm` |
| `ZM_CONFIG_SUBDIR` | `/etc/zm/conf.d` |
| `ZM_RUNDIR`, `ZM_SOCKDIR` | `/run/zm` |
| `ZM_TMPDIR` | `/var/cache/zoneminder/temp` |
| `ZM_CACHEDIR` | `/var/cache/zoneminder/cache` |
| `ZM_DIR_EVENTS` | `/var/cache/zoneminder/events` |
| `ZM_CGIDIR` | `/usr/lib/zoneminder/cgi-bin` |
| `ZM_PATH_ZMS` | `/zm/cgi-bin/nph-zms` |

`ZM_PATH_ZMS` is a URL, so it has to match the web server configuration.

Exports and downloads are written to `ZM_TMPDIR` and can be large. Keep it out of `/tmp`, see [Debian #858682](https://bugs.debian.org/858682).

## Install and upgrade

- The web server user, `www-data`, needs to write to the run, log, temp, cache and events folders. `/run` is emptied at boot, so `/run/zm` needs a tmpfiles.d entry.
- `www-data` has to be in the `video` group to use local cameras.
- The API needs `www/api/app/tmp` to be a link to a folder it can write to.
- Apache needs the `cgi` and `rewrite` modules.
- A new install loads `zm_create.sql`. An upgrade runs `zmupdate.pl --nointeractive`, then `zmupdate.pl --nointeractive -f` to refresh the configuration options. ZoneMinder's packages do both when the database is local. Debian's leave them to the administrator and explain how in `README.Debian`.
- CMake generates the API's salt and seed at build time. Debian generates them on each machine instead, see [Debian #830979](https://bugs.debian.org/830979).

## Changes Debian carries

They are in [`debian/patches`](https://salsa.debian.org/debian/zoneminder/-/tree/master/debian/patches). One turns off the check for new versions, because Debian users get updates from their package manager. If a patch would be useful to everyone, please open a pull request here.
