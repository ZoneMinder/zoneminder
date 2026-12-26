#!/usr/bin/env python3
"""Pull requests skip the C++ jobs when nothing those jobs use has changed.

Checks that the `paths:` lists in the C++ workflows still run them for every file
the build and the C++ tests read, and that a newer push only cancels pull request
runs.

Run with: python3 tests/python/test_ci_workflow_filters.py
"""
import glob
import os
import re
import unittest

ROOT = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..')
WORKFLOWS = os.path.join('.github', 'workflows')
CPP_WORKFLOWS = ('ci-build-werror.yml', 'ci-cpp-tests.yml', 'ci-macos-build.yml')

CONCURRENCY = """
concurrency:
  group: ${{ github.workflow }}-${{ github.event.pull_request.number || github.run_id }}
  cancel-in-progress: true
"""


def read(*path):
  with open(os.path.join(ROOT, *path), encoding='utf-8') as f:
    return f.read()


def filter_list(workflow, key):
  """The pull_request filter's patterns. Not a YAML parser: one quoted pattern a line."""
  on = re.search(r'^  pull_request:\n((?:    .*\n|\n)*)', read(WORKFLOWS, workflow), re.M)
  block = re.search(r'^    %s:\n((?:      .*\n)+)' % key, on.group(1), re.M)
  return re.findall(r"^      - '([^']+)'", block.group(1), re.M)


def matches(pattern, path):
  """GitHub's filter patterns: * stops at a slash and ** doesn't."""
  regex = ''
  for part in re.split(r'(\*\*/|\*\*|\*)', pattern):
    regex += {'**/': '(?:.*/)?', '**': '.*', '*': '[^/]*'}.get(part, re.escape(part))
  return re.fullmatch(regex, path) is not None


def runs(patterns, path):
  """The last pattern that matches decides, and one starting with ! excludes."""
  run = False
  for pattern in patterns:
    if matches(pattern.lstrip('!'), path):
      run = not pattern.startswith('!')
  return run


def files_read_by_cpp_tests():
  found = set()
  for name in glob.glob(os.path.join(ROOT, 'tests', '*.cpp')):
    source = read(name)
    for parts in re.findall(r'(?:repo_root|path\(ZM_SOURCE_DIR\))((?:\s*/\s*"[^"]+")+)', source):
      found.add('/'.join(re.findall(r'"([^"]+)"', parts)))
    found.update(re.findall(r'string\(ZM_SOURCE_DIR\)\s*\+\s*"/([^"]+)"', source))
  return found


class CppWorkflowFilterTest(unittest.TestCase):

  def assert_runs(self, path, expected=True):
    for workflow in CPP_WORKFLOWS:
      with self.subTest(workflow=workflow, path=path):
        self.assertEqual(runs(filter_list(workflow, 'paths'), path), expected)

  def test_runs_for_what_the_build_uses(self):
    for path in ('CMakeLists.txt', 'version.txt', 'zm.conf.in', 'zmconfgen.pl.in',
                 'src/zm_monitor.cpp', 'src/zm_config_data.h.in', 'cmake/Modules/FindGSOAP.cmake',
                 'dep/CMakeLists.txt', 'dep/RtspServer', 'db/zm_create.sql.in', 'fonts/default.zmfnt',
                 'tests/CMakeLists.txt', 'tests/zm_box.cpp', 'tests/data/mp4/hevc-gop.mp4',
                 'web/CMakeLists.txt', 'scripts/ZoneMinder/CMakeLists.txt',
                 'scripts/ZoneMinder/lib/ZoneMinder/ConfigData.pm.in', 'a-new-top-level-dir/file'):
      self.assert_runs(path)

  def test_runs_for_every_file_the_cpp_tests_read(self):
    found = files_read_by_cpp_tests()
    self.assertIn('web/ajax/status.php', found)
    self.assertIn('db/zm_create.sql.in', found)
    for path in found:
      # Some tests add the file name later, so what is written here is a directory.
      self.assert_runs(path if '.' in os.path.basename(path) else path + '/file')

  def test_skips_what_they_do_not_use(self):
    for path in ('web/includes/Event.php', 'web/skins/classic/js/skin.js', 'web/lang/en_gb.php',
                 'scripts/zmdc.pl.in', 'onvif/proxy/lib/Client.pm', 'docs/faq.rst', 'README.md',
                 'distros/redhat/zoneminder.spec', 'misc/apache.conf.in', 'utils/bump-version.pl',
                 'tests/php/test_x.php', 'tests/perl/test_x.pl', 'tests/js/x.test.js',
                 'tests/python/test_x.py', '.github/workflows/ci-php-tests.yml'):
      self.assert_runs(path, False)

  def test_each_workflow_runs_for_itself(self):
    for workflow in CPP_WORKFLOWS:
      with self.subTest(workflow=workflow):
        self.assertTrue(runs(filter_list(workflow, 'paths'), '.github/workflows/' + workflow))

  def test_warnings_job_runs_for_its_abi_check(self):
    self.assertTrue(runs(filter_list('ci-build-werror.yml', 'paths'), 'utils/check-shareddata-abi.py'))

  def test_pushes_are_not_filtered(self):
    for workflow in CPP_WORKFLOWS:
      push = re.search(r'^  push:\n((?:    .*\n)*)', read(WORKFLOWS, workflow), re.M).group(1)
      with self.subTest(workflow=workflow):
        self.assertNotIn('paths', push)


class CodeqlFilterTest(unittest.TestCase):

  def test_runs_only_for_languages_it_scans(self):
    ignored = filter_list('codeql-analysis.yml', 'paths-ignore')
    for path, expected in (('src/zm_monitor.cpp', True), ('web/js/logger.js', True),
                           ('web/skins/classic/views/watch.php', False),
                           ('web/skins/classic/views/js/watch.js.php', False),
                           ('tests/perl/test_x.pl', False), ('tests/python/test_x.py', False)):
      with self.subTest(path=path):
        self.assertEqual(not any(matches(p, path) for p in ignored), expected)


class ConcurrencyTest(unittest.TestCase):

  def test_a_newer_push_cancels_the_old_pull_request_run(self):
    # run_id is different for every run, so a push to a branch never cancels one.
    names = sorted(glob.glob(os.path.join(ROOT, WORKFLOWS, '*.y*ml')))
    checked = 0
    for name in names:
      text = read(name)
      if not re.search(r'^  pull_request:|^on: \[pull_request\]', text, re.M):
        continue
      checked += 1
      with self.subTest(workflow=os.path.basename(name)):
        self.assertIn(CONCURRENCY, text)
    self.assertGreaterEqual(checked, 13)


if __name__ == '__main__':
  unittest.main()
