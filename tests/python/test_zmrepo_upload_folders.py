#!/usr/bin/env python3
"""Every upload to zmrepo creates its folder first.

Run with: python3 tests/python/test_zmrepo_upload_folders.py

rsync only creates the last folder of a path, so an upload fails if the folder
above it is missing on the server. rsync's --mkpath is not the way out: it fails
when two jobs create the same folder at once, and Rocky 8's rsync lacks it.
"""
import glob
import os
import re
import unittest

HERE = os.path.dirname(os.path.abspath(__file__))
WORKFLOWS = os.path.join(HERE, '..', '..', '.github', 'workflows')


def steps(text):
    """The text of each step in a workflow."""
    return re.split(r'^ {6}- (?=name:|uses:|run:|id:|if:)', text, flags=re.M)[1:]


def uploads():
    """(file, step, the step before it) for each step that sends files to zmrepo."""
    for path in sorted(glob.glob(os.path.join(WORKFLOWS, '*.yml'))):
        with open(path, encoding='utf-8') as f:
            all_steps = steps(f.read())
        for i, step in enumerate(all_steps):
            if 'uses: easingthemes/ssh-deploy@' in step:
                yield os.path.basename(path), step, all_steps[i - 1] if i else ''


def setting(step, name):
    m = re.search(r'^\s+%s: *(.*?) *$' % name, step, re.M)
    return m.group(1).strip('"\'') if m else None


class UploadFolders(unittest.TestCase):
    def test_finds_the_uploads(self):
        self.assertGreater(len(list(uploads())), 0)

    def test_each_upload_creates_its_folder(self):
        for name, step, before in uploads():
            target = setting(step, 'TARGET')
            with self.subTest(workflow=name, target=target):
                self.assertTrue(target)
                if 'Ensure ZMREPO target directory exists' in before:
                    # The step may name the folder as ${{ env.X }} or, in the shell, as $X.
                    m = re.fullmatch(r'\$\{\{ *env\.(\w+) *\}\}', target)
                    forms = ['"mkdir -p %s"' % target] + (['"mkdir -p $%s"' % m.group(1)] if m else [])
                    self.assertTrue(any(f in before for f in forms), '%s not in the step before' % forms[0])
                    continue
                self.assertEqual(setting(step, 'SCRIPT_BEFORE'), 'mkdir -p %s' % target)
                # Without this the action exits 0 and uploads nothing when the script fails.
                self.assertEqual(setting(step, 'SCRIPT_BEFORE_REQUIRED'), 'true')


if __name__ == '__main__':
    unittest.main()
