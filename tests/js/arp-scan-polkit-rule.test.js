'use strict';

// The polkit files let the web server account run arp-scan as root through
// pkexec. arp-scan options such as --file= and --writepkttofile= read and write
// any file as root, so the rule must allow only the call ZoneMinder makes:
// --quiet, one IPv4 network in CIDR form and nothing else. Without --quiet
// arp-scan prints ieee-oui.txt and mac-vendor.txt from the current directory,
// which pkexec --keep-cwd leaves to the caller (GHSA-g8rw-4ccg-3cmj).

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const root = path.join(__dirname, '../..');
const ACTION = 'com.zoneminder.policykit.pkexec.run-arp-scan';
const WEB_USER = 'www-data';

const ruleSrc = fs.readFileSync(
    path.join(root, 'misc/com.zoneminder.arp-scan.rules.in'), 'utf8')
    .replace(/@WEB_USER@/g, WEB_USER);

const rules = [];
const polkit = {
  Result: {YES: 'yes', NO: 'no', AUTH_ADMIN: 'auth_admin'},
  addRule: (fn) => rules.push(fn),
};
vm.runInNewContext(ruleSrc, {polkit});
assert.strictEqual(rules.length, 1, 'the rules file adds one rule');

function decide(user, commandLine, actionId = ACTION) {
  const action = {
    id: actionId,
    lookup: (key) => (key === 'command_line' ? commandLine : undefined),
  };
  return rules[0](action, {user});
}

let failures = 0;
function check(name, fn) {
  try {
    fn();
    console.log('ok - ' + name);
  } catch (e) {
    failures++;
    console.log('not ok - ' + name + ': ' + e.message);
  }
}

check('web user scanning one network is allowed', () => {
  assert.strictEqual(decide(WEB_USER, '/usr/sbin/arp-scan --quiet 192.168.1.0/24'), 'yes');
  assert.strictEqual(decide(WEB_USER, '/usr/sbin/arp-scan --quiet 10.0.0.0/8'), 'yes');
});

const refused = [
  // without --quiet arp-scan reads its vendor files from the current directory
  '/usr/sbin/arp-scan 192.168.1.0/24',
  '/usr/sbin/arp-scan -q 192.168.1.0/24',
  '/usr/sbin/arp-scan 192.168.1.0/24 --quiet',
  '/usr/sbin/arp-scan --quiet --quiet 192.168.1.0/24',
  '/usr/sbin/arp-scan --quiet --ouifile=/etc/shadow 192.168.1.0/24',
  '/usr/sbin/arp-scan --quiet',
  '/usr/sbin/arp-scan --quiet --file=/etc/shadow',
  '/usr/sbin/arp-scan --quiet 192.168.1.0/24 --writepkttofile=/etc/ld.so.preload',
  '/usr/sbin/arp-scan --quiet 192.168.1.0/24 192.168.2.0/24',
  '/usr/sbin/arp-scan --quiet 192.168.1.0/24\n--file=/etc/shadow',
  '/usr/sbin/arp-scan --quiet 192.168.1.1',
  '/tmp/arp-scan --quiet 192.168.1.0/24',
  '/usr/sbin/arp-scan --file=/etc/shadow',
  '/usr/sbin/arp-scan --numeric --file=/etc/shadow',
  '/usr/sbin/arp-scan --writepkttofile=/etc/ld.so.preload 192.0.2.2',
  '/usr/sbin/arp-scan 192.168.1.0/24 --writepkttofile=/etc/ld.so.preload',
  '/usr/sbin/arp-scan --interface=eth0 192.168.1.0/24',
  '/usr/sbin/arp-scan 192.168.1.0/24 192.168.2.0/24',
  '/usr/sbin/arp-scan 192.168.1.0/24 2>&1',
  '/usr/sbin/arp-scan 192.168.1.0/24\n--file=/etc/shadow',
  '/usr/sbin/arp-scan 192.168.1.1',
  '/usr/sbin/arp-scan',
  '/usr/sbin/arp-scan  192.168.1.0/24',
  '/tmp/arp-scan 192.168.1.0/24',
  '',
];
for (const cmd of refused) {
  check('web user is refused for ' + JSON.stringify(cmd), () => {
    assert.strictEqual(decide(WEB_USER, cmd), 'no');
  });
}

check('a missing command line is refused', () => {
  assert.strictEqual(decide(WEB_USER, undefined), 'no');
});

check('other users are refused, even for the allowed call', () => {
  assert.strictEqual(decide('mallory', '/usr/sbin/arp-scan --quiet 192.168.1.0/24'), 'no');
  assert.strictEqual(decide('root', '/usr/sbin/arp-scan --file=/etc/shadow'), 'no');
});

check('the rule leaves other actions alone', () => {
  assert.strictEqual(
      decide(WEB_USER, '/usr/bin/id', 'org.freedesktop.policykit.exec'),
      undefined);
});

// Without JavaScript rules (polkit 0.105 reads .pkla files only), the policy
// defaults decide alone, so they must not let anybody in.
check('policy defaults ask for an administrator', () => {
  const policy = fs.readFileSync(
      path.join(root, 'misc/com.zoneminder.arp-scan.policy.in'), 'utf8');
  for (const tag of ['allow_any', 'allow_inactive', 'allow_active']) {
    const m = policy.match(new RegExp('<' + tag + '>([^<]*)</' + tag + '>'));
    assert.ok(m, 'policy has ' + tag);
    assert.strictEqual(m[1].trim(), 'auth_admin', tag);
  }
});

// The rule allows only "arp-scan --quiet <network>", so the web code must
// pass exactly that. escapeshellcmd() turns a trailing "2>&1" into a literal
// argument.
check('web code passes only --quiet and the network to arp-scan', () => {
  for (const file of ['web/includes/monitor_probe.php',
    'web/skins/classic/views/monitorprobe.php']) {
    const src = fs.readFileSync(path.join(root, file), 'utf8');
    const m = src.match(/\$arp_scan_command = '\/usr\/bin\/pkexec '\.ZM_PATH_ARP_SCAN\.(.*);/);
    assert.ok(m, file + ' builds the pkexec command');
    assert.strictEqual(m[1].trim(), "' --quiet '.$network", file);
  }
});

if (failures) {
  console.log(failures + ' failed');
  process.exit(1);
}
console.log('all passed');
