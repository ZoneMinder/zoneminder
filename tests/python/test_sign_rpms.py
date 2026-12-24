#!/usr/bin/env python3
"""utils/sign_rpms.sh, the signing step of the RPM workflows.

Run with: python3 tests/python/test_sign_rpms.py
Needs bash. rpm, rpmkeys and gpg are replaced by stubs, so this runs where
there is no rpm: "signing" a package appends a line to it, and checking one
looks for that line.
"""
import os
import shutil
import subprocess
import tempfile
import unittest

HERE = os.path.dirname(os.path.abspath(__file__))
SCRIPT = os.path.join(HERE, '..', '..', 'utils', 'sign_rpms.sh')

STUBS = {
    'rpm': """#!/bin/bash
case "$1" in
  -E) echo "$STUB_KEY" ;;
  --addsign)
    shift
    [ "${STUB_SIGN:-ok}" = fail ] && { echo "rpmsign: No such file or directory" >&2; exit 1; }
    for f in "$@"; do
      [ "$(basename "$f")" = "${STUB_SKIP:-}" ] || echo signed >> "$f"
    done ;;
esac
""",
    'rpmkeys': """#!/bin/bash
rc=0
for a in "$@"; do
  case "$a" in
    --import) exit "${STUB_IMPORT:-0}" ;;
    *.rpm) grep -q '^signed$' "$a" && echo "$a: digests signatures OK" ||
             { echo "$a: digests SIGNATURES NOT OK"; rc=1; } ;;
  esac
done
exit $rc
""",
    'gpg': """#!/bin/bash
echo "public key"
""",
}


class SignRpmsTest(unittest.TestCase):

  def setUp(self):
    self.tmp = tempfile.mkdtemp()
    stubs = os.path.join(self.tmp, 'bin')
    os.makedirs(stubs)
    for name, body in STUBS.items():
      path = os.path.join(stubs, name)
      with open(path, 'w') as f:
        f.write(body)
      os.chmod(path, 0o755)
    self.rpms = []
    for name in ('zoneminder.src.rpm', 'zoneminder.x86_64.rpm', 'zoneminder-common.x86_64.rpm'):
      path = os.path.join(self.tmp, name)
      with open(path, 'w') as f:
        f.write('package\n')
      self.rpms.append(path)
    self.env = dict(os.environ, STUB_KEY='ABCD1234', TMPDIR=self.tmp,
                    PATH=stubs + ':/usr/bin:/bin')

  def tearDown(self):
    shutil.rmtree(self.tmp)

  def run_script(self, *args, **env):
    proc = subprocess.run(['bash', SCRIPT] + list(args), stdout=subprocess.PIPE,
                          stderr=subprocess.STDOUT, env=dict(self.env, **env), timeout=30)
    return proc.returncode, proc.stdout.decode()

  def test_signs_every_package(self):
    rc, out = self.run_script(*self.rpms)
    self.assertEqual(rc, 0, out)
    for path in self.rpms:
      with open(path) as f:
        self.assertEqual(f.read(), 'package\nsigned\n', path)

  def test_fails_when_rpm_cannot_sign(self):
    rc, out = self.run_script(*self.rpms, STUB_SIGN='fail')
    self.assertNotEqual(rc, 0, out)
    self.assertIn('rpmsign', out)

  def test_fails_when_one_package_is_left_unsigned(self):
    rc, out = self.run_script(*self.rpms, STUB_SKIP='zoneminder-common.x86_64.rpm')
    self.assertNotEqual(rc, 0, out)
    self.assertIn('zoneminder-common.x86_64.rpm: digests SIGNATURES NOT OK', out)

  def test_fails_when_rpm_rejects_the_public_key(self):
    rc, out = self.run_script(*self.rpms, STUB_IMPORT='1')
    self.assertNotEqual(rc, 0, out)

  def test_fails_without_a_key(self):
    rc, out = self.run_script(*self.rpms, STUB_KEY='')
    self.assertNotEqual(rc, 0, out)
    self.assertIn('_gpg_name', out)

  def test_fails_without_packages(self):
    rc, out = self.run_script()
    self.assertNotEqual(rc, 0, out)
    self.assertIn('usage', out)

  def test_leaves_no_temp_files(self):
    before = sorted(os.listdir(self.tmp))
    self.run_script(*self.rpms)
    self.assertEqual(sorted(os.listdir(self.tmp)), before)


if __name__ == '__main__':
  unittest.main()
