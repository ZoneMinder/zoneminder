#!/usr/bin/env python3
"""A release tag's Debian packages go to the release-X.Y repo of its series.

Run with: python3 tests/python/test_zmrepo_tag_target.py

Each "Compute deploy target" step is run in bash as a tag push and as a
nightly master build would run it, and the DEPLOY_TARGET it writes is
checked. Tag 1.40.2 belongs in debian/release-1.40/, the folder the release
branches and build-tag-packages.yml publish that series to, not in a folder
named after the whole tag.
"""
import glob
import os
import re
import subprocess
import tempfile
import unittest

HERE = os.path.dirname(os.path.abspath(__file__))
WORKFLOWS = os.path.join(HERE, '..', '..', '.github', 'workflows')


def target_steps():
    """(file, run script) for each step that computes a deploy target."""
    for path in sorted(glob.glob(os.path.join(WORKFLOWS, 'build-deb-packages*.yml'))):
        with open(path, encoding='utf-8') as f:
            text = f.read()
        for step in re.split(r'^ {6}- (?=name:|uses:|run:|id:|if:)', text, flags=re.M)[1:]:
            if not step.startswith('name: Compute deploy target'):
                continue
            m = re.search(r'^ {8}run: \|\n((?: {10}.*\n|\s*\n)+)', step, re.M)
            if m:
                script = '\n'.join(line[10:] for line in m.group(1).splitlines())
                yield os.path.basename(path), script


def deploy_target(script, ref, ref_name):
    with tempfile.NamedTemporaryFile('r', suffix='.env') as env_file:
        env = dict(os.environ, GITHUB_REF=ref, GITHUB_REF_NAME=ref_name, GITHUB_ENV=env_file.name)
        subprocess.run(['bash', '-e', '-c', script], env=env, check=True)
        values = dict(line.rstrip('\n').split('=', 1) for line in open(env_file.name) if '=' in line)
    return values.get('DEPLOY_TARGET')


class TagTarget(unittest.TestCase):
    def test_finds_the_steps(self):
        self.assertGreater(len(list(target_steps())), 0)

    def test_a_tag_goes_to_its_series(self):
        for name, script in target_steps():
            with self.subTest(workflow=name):
                self.assertEqual(deploy_target(script, 'refs/tags/1.40.2', '1.40.2'),
                                 'debian/release-1.40/mini-dinstall/incoming/')

    def test_nightly_master_goes_to_master(self):
        for name, script in target_steps():
            if 'refs/tags/' not in script:
                continue  # the step only runs for a tag
            with self.subTest(workflow=name):
                self.assertEqual(deploy_target(script, 'refs/heads/master', 'master'),
                                 'debian/master/mini-dinstall/incoming/')


if __name__ == '__main__':
    unittest.main()
