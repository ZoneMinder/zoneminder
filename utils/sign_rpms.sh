#!/bin/bash
#
# sign_rpms.sh - Sign RPMs in place, then check that dnf will accept them.
#
# Used by the build-rpm-packages*.yml workflows before they publish:
#
#   utils/sign_rpms.sh ~/rpmbuild/SRPMS/*.src.rpm ~/rpmbuild/RPMS/*/*.rpm
#
# Needs rpm-sign, a secret key in the gpg keyring that signs without a prompt,
# and that key's fingerprint as %_gpg_name in ~/.rpmmacros.
#
# Any failure here is fatal. The workflows used to carry on with a warning,
# and published unsigned packages (issue #5232).
#
set -euo pipefail

if [ $# -eq 0 ]; then
  echo "usage: sign_rpms.sh <package.rpm>..." >&2
  exit 1
fi

key=$(rpm -E '%{?_gpg_name}')
if [ -z "$key" ]; then
  echo "error: %_gpg_name is not set in ~/.rpmmacros" >&2
  exit 1
fi

rpm --addsign "$@" </dev/null

# Check against a scratch rpm database that holds only our public key, the way
# a user's machine would. This also catches a key that the distro's crypto
# policy refuses. Level "all" makes a missing signature an error.
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
gpg --batch --armor --export "$key" > "$tmp/key.asc"
mkdir "$tmp/db"
rpmkeys --dbpath "$tmp/db" --import "$tmp/key.asc"
rpmkeys --dbpath "$tmp/db" --define '_pkgverify_level all' --checksig "$@"
