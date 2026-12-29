#!/usr/bin/env python3
"""Two Debian package builds never upload different files under the same name.

Run with: python3 tests/python/test_deb_package_names.py
Needs bash, git and GNU cp, so Linux. debuild, sudo and lsb_release are replaced by stubs.

The amd64 and arm64 builds upload to the same folder on zmrepo. When both sent
a .dsc with the same name, the second replaced the first, its checksum no longer
matched, and mini-dinstall never took the first build's packages.
"""
import os
import re
import shutil
import subprocess
import tempfile
import unittest

ROOT = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..')
WORKFLOWS = os.path.join(ROOT, '.github', 'workflows')
SCRIPT = os.path.join(ROOT, 'utils', 'do_debian_package.sh')

STUBS = {
    'sudo': 'exit 0',
    'lsb_release': 'printf "Codename:\\tjammy\\n"',
    'debuild': 'echo "$@" > "$OUT/args"; head -1 debian/changelog > "$OUT/changelog"',
}


def workflow(name):
    with open(os.path.join(WORKFLOWS, name), encoding='utf-8') as f:
        return f.read()


class Workflows(unittest.TestCase):
    def build_types(self, name):
        return re.findall(r'^\s+\./do_debian_package\.sh .*-t=(\S+)', workflow(name), re.M)

    def test_only_amd64_builds_the_source_and_the_shared_packages(self):
        self.assertEqual(self.build_types('build-deb-packages.yml'), ['binary', 'binary'])
        self.assertEqual(self.build_types('build-deb-packages-aarch64.yml'),
                         ['binary-arch', 'binary-arch'])

    def test_arm64_collects_no_source_files(self):
        # Its runner keeps files between jobs, so *.tar.gz also picks up the
        # tarballs that builds of other branches left behind.
        collect = re.search(r'^\s+mv (.*) artifacts/deb/', workflow('build-deb-packages-aarch64.yml'), re.M)
        self.assertEqual(collect.group(1).split(), ['../*.deb', '../*.buildinfo', '../*.changes'])


class Script(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.mkdtemp()
        self.addCleanup(shutil.rmtree, self.tmp)
        self.bin = os.path.join(self.tmp, 'bin')
        os.mkdir(self.bin)
        for name, body in STUBS.items():
            path = os.path.join(self.bin, name)
            with open(path, 'w') as f:
                f.write('#!/bin/bash\n%s\n' % body)
            os.chmod(path, 0o755)

        self.source = os.path.join(self.tmp, 'source')
        os.makedirs(os.path.join(self.source, 'distros', 'ubuntu2004'))
        for name, text in (('version.txt', '1.38.7\n'), ('.gitignore', ''),
                           ('distros/ubuntu2004/control', 'Source: zoneminder\n')):
            with open(os.path.join(self.source, name), 'w') as f:
                f.write(text)
        for args in (['init', '-q'], ['checkout', '-q', '-b', 'release-1.38'], ['add', '.'],
                     ['-c', 'user.name=t', '-c', 'user.email=t@example.com', 'commit', '-qm', 'x']):
            subprocess.run(['git'] + args, cwd=self.source, check=True)

    def build(self, *args, run_id=None, attempt=None):
        """Run the script. Returns (debuild's arguments, the package version)."""
        work = tempfile.mkdtemp(dir=self.tmp)
        env = dict(os.environ, OUT=work, PATH=self.bin + os.pathsep + os.environ['PATH'],
                   DEBEMAIL='t@example.com', DEBFULLNAME='t', DEBSIGN_KEYID='KEY')
        for name, value in (('GITHUB_RUN_ID', run_id), ('GITHUB_RUN_ATTEMPT', attempt)):
            env.pop(name, None)
            if value:
                env[name] = value
        p = subprocess.run(['bash', SCRIPT, '-l=' + self.source, '-b=release-1.38', '-v=1',
                            '-i=no'] + list(args), cwd=work, env=env, stdin=subprocess.DEVNULL,
                           stdout=subprocess.PIPE, stderr=subprocess.STDOUT, timeout=60)
        self.assertEqual(p.returncode, 0, p.stdout.decode())
        with open(os.path.join(work, 'args')) as f:
            debuild = f.read().split()
        with open(os.path.join(work, 'changelog')) as f:
            return debuild, re.search(r'\((.*)\)', f.read()).group(1)

    def test_binary_arch_builds_only_the_packages_of_this_architecture(self):
        debuild, _ = self.build('-s=CURRENT', '-t=binary-arch')
        self.assertEqual(debuild, ['-B', '-kKEY'])

    def test_binary_still_builds_everything(self):
        debuild, _ = self.build('-s=CURRENT', '-t=binary')
        self.assertEqual(debuild, ['-kKEY'])

    def test_each_run_gets_its_own_version(self):
        plain = r'1\.38\.7~\d{8}\.0'
        _, version = self.build('-s=CURRENT', '-t=binary', run_id='123', attempt='2')
        self.assertRegex(version, '^' + plain + r'\.123\.2\+jammy1$')
        _, version = self.build('-s=CURRENT', '-t=binary')
        self.assertRegex(version, '^' + plain + r'\+jammy1$')

    def test_a_release_keeps_its_plain_version(self):
        subprocess.run(['git', 'tag', '1.38.7'], cwd=self.source, check=True)
        _, version = self.build('-r=1.38.7', '-t=binary-arch', run_id='123', attempt='1')
        self.assertEqual(version, '1.38.7+jammy1')


if __name__ == '__main__':
    unittest.main()
