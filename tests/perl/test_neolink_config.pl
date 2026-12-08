#!/usr/bin/perl
# ZoneMinder::Neolink turns monitors with a neolink:// Source Path into the
# configuration zmneolink.pl gives neolink. The camera name must be the one
# NeolinkHelperUrl() (src/zm_utils.cpp, tests/zm_utils.cpp) puts in the RTSP
# url zmc opens, and what reaches the file must be quoted: a password is
# whatever the camera's owner typed.
use strict;
use warnings;
use FindBin;
use lib "$FindBin::Bin/../../scripts/ZoneMinder/lib";
use ZoneMinder::Neolink qw(is_neolink_url parse_neolink_url camera_name toml_string build_config monitor_port neolink_binary monitor_secrets);

my $failures = 0;
sub check { my ($n, $ok) = @_; print(($ok ? 'ok' : 'FAIL')." - $n\n"); $failures++ if !$ok; }
sub name_of { my $s = parse_neolink_url(shift); return $s ? camera_name($s).'/'.$$s{stream} : ''; }

check('neolink:// is recognised, any case', is_neolink_url('neolink://cam') && is_neolink_url('NEOLINK://cam'));
check('rtsp:// and undef are not', !is_neolink_url('rtsp://cam/neolink://x') && !is_neolink_url(undef));

# The same vectors as tests/zm_utils.cpp.
foreach my $case (
  ['neolink://192.168.1.60',                  '192.168.1.60_9000_0/main'],
  ['neolink://192.168.1.60/',                 '192.168.1.60_9000_0/main'],
  ['neolink://192.168.1.60/main',             '192.168.1.60_9000_0/main'],
  ['neolink://192.168.1.60:9001/sub',         '192.168.1.60_9001_0/sub'],
  ['neolink://nvr.example.com/extern?channel=3', 'nvr.example.com_9000_3/extern'],
  ['Neolink://Cam-1.LAN?channel=0',           'cam-1.lan_9000_0/main'],
  ['neolink://[fd00::5]:9000/sub',            'fd00__5_9000_0/sub'],
  ['neolink://[fd00::5]',                     'fd00__5_9000_0/main'],
  ['neolink://admin:secret@192.168.1.60/sub', '192.168.1.60_9000_0/sub'],
  ['neolink://admin:p@ss@192.168.1.60',       '192.168.1.60_9000_0/main'],
  ['neolink://admin@cam',                     'cam_9000_0/main'],
  ['neolink://admin:p%2Fss@192.168.1.60',     '192.168.1.60_9000_0/main'],
) {
  check("$$case[0] is camera $$case[1]", name_of($$case[0]) eq $$case[1]);
}
foreach my $url (
  'rtsp://192.168.1.60/main', 'neolink://', 'neolink://cam:0', 'neolink://cam:', 'neolink://cam:70000',
  'neolink://cam:90a0', 'neolink://cam/other', 'neolink://cam/main/extra', 'neolink://cam?channel=256',
  'neolink://cam?channel=-1', 'neolink://cam?channel=1&x=2', 'neolink://cam?stream=sub',
  'neolink://ca"m', 'neolink://ca m', 'neolink://ca_m', 'neolink://[fd00::5', 'neolink://[fd00::5]9000',
  # A '/', '?' or '#' in a password must be percent-encoded; zmc refuses these too.
  'neolink://admin:p/ss@cam', 'neolink://admin:p?ss@cam', 'neolink://admin:p#ss@cam',
) {
  check("$url is refused", !defined(parse_neolink_url($url)));
}

my $s = parse_neolink_url('neolink://ad%40min:p%3Aw%2F1@cam');
check('userinfo is percent-decoded', $s && $$s{user} eq 'ad@min' && $$s{pass} eq 'p:w/1');
$s = parse_neolink_url('neolink://cam');
check('no userinfo gives undef user and pass', $s && !defined($$s{user}) && !defined($$s{pass}));

check('toml_string quotes " and \\', toml_string('a"b\\c') eq '"a\\"b\\\\c"');
check('toml_string escapes a newline', toml_string("a\nb") eq '"a\\u000Ab"');
check('toml_string keeps UTF-8 bytes', toml_string("T\xC3\xBCr") eq "\"T\xC3\xBCr\"");
check('toml_string(undef) is empty', toml_string(undef) eq '""');

# One neolink per monitor: ZM_NEOLINK_PORT plus the monitor's Id.
check('monitor 7 on base 8654 is port 8661', monitor_port(8654, 7) == 8661);
check('the last port is 65535', monitor_port(65000, 535) == 65535 && !defined(monitor_port(65000, 536)));
check('no port for id 0, a base of 0 or anything that is not a number',
  !defined(monitor_port(8654, 0)) && !defined(monitor_port(0, 7)) && !defined(monitor_port('8654x', 7))
  && !defined(monitor_port(8654, '7; rm')) && !defined(monitor_port(undef, 7)) && !defined(monitor_port(8654, undef)));

my ($text, $cameras, $problems) = build_config(8654, []);
check('no monitors: no configuration', !defined($text) && !@$problems);
($text, $cameras, $problems) = build_config(8654, [ { Id=>1, Path=>'rtsp://cam/x', SecondPath=>'', User=>'u', Pass=>'p' } ]);
check('no neolink monitor: no configuration', !defined($text));

($text, $cameras, $problems) = build_config(8654, [
  { Id=>3, Path=>'neolink://192.168.1.60',        SecondPath=>'neolink://192.168.1.60/sub', User=>'admin', Pass=>"pa\"ss\nbind = \"0.0.0.0\"" },
  { Id=>4, Path=>'neolink://viewer:v1@192.168.1.61?channel=2', SecondPath=>'', User=>'ignored', Pass=>'ignored' },
  { Id=>5, Path=>'neolink://192.168.1.62',        SecondPath=>'', User=>'', Pass=>'' },
  { Id=>6, Path=>'neolink://192.168.1.60/sub',    SecondPath=>'', User=>'other', Pass=>'other' },
  { Id=>7, Path=>'neolink://bad host',            SecondPath=>'', User=>'', Pass=>'' },
]);
check('binds to loopback on the given port', $text =~ /\Abind = "127\.0\.0\.1"\nbind_port = 8654\n/);
check('exactly one bind line (a password cannot add one)', scalar(() = $text =~ /^bind\s*=/mg) == 1);
check('the password is one quoted string', index($text, 'password = "pa\\"ss\\u000Abind = \\"0.0.0.0\\""'."\n") >= 0);
check('three cameras', scalar(() = $text =~ /^\[\[cameras\]\]$/mg) == 3);
check('a camera named by Path and SecondPath, and by two monitors, appears once',
  scalar(() = $text =~ /^name = "192\.168\.1\.60_9000_0"$/mg) == 1);
check('... and lists both monitors', join(',', @{$$cameras{'192.168.1.60_9000_0'}}) eq '3,6');
check('the first monitor decides the credentials', $text !~ /"other"/);
check('credentials in the url win over the monitor fields',
  $text =~ /name = "192\.168\.1\.61_9000_2"\nusername = "viewer"\npassword = "v1"\naddress = "192\.168\.1\.61:9000"\nchannel_id = 2\n/);
check('no user: admin; empty password: no password line',
  $text =~ /name = "192\.168\.1\.62_9000_0"\nusername = "admin"\naddress = "192\.168\.1\.62:9000"\n/);
check('every camera: no push registration, no idle disconnect, no test picture',
  scalar(() = $text =~ /^push_notifications = false\nidle_disconnect = false\nuse_splash = false$/mg) == 3);
check('the invalid path is reported and left out', @$problems == 1 && $$problems[0] =~ /^Monitor 7: Path / && $text !~ /bad host/);
check('the report does not repeat the path (it may hold a password)', $$problems[0] !~ /bad host/);

($text) = build_config(8654, [ { Id=>1, Path=>'neolink://[fd00::5]:9001', SecondPath=>'', User=>'a', Pass=>'b' } ]);
check('an IPv6 address is bracketed', $text =~ /^address = "\[fd00::5\]:9001"$/m && $text =~ /^name = "fd00__5_9001_0"$/m);

# Passwords hidden in neolink's output.
check('the monitor Pass and a url password, as written and decoded, longest first',
  join(',', @{monitor_secrets({ Path=>'neolink://admin:se%2Fcret@cam', SecondPath=>'neolink://cam/sub', Pass=>'field-pass' })})
  eq 'field-pass,se%2Fcret,se/cret');
check('short or missing passwords are left out, each one once',
  join(',', @{monitor_secrets({ Path=>'neolink://a:abc@cam', SecondPath=>'neolink://a:longer@cam/sub', Pass=>'longer' })}) eq 'longer'
  && !@{monitor_secrets({ Path=>'neolink://cam', SecondPath=>undef, Pass=>undef })});

# neolink is optional: it is run only when it is installed at ZM_PATH_NEOLINK.
check('an executable file is the program to run', (neolink_binary('/bin/sh') // '') eq '/bin/sh');
check('no file, a directory, a file without the x bit: not installed',
  !defined(neolink_binary('/nonexistent/neolink')) && !defined(neolink_binary('/bin')) && !defined(neolink_binary('/etc/passwd')));
check('empty and undef: off', !defined(neolink_binary('')) && !defined(neolink_binary(undef)));
check('a relative path, or one with shell characters, is not run', !defined(neolink_binary('bin/sh')) && !defined(neolink_binary('/bin/sh;id')));

print($failures ? "$failures FAILED\n" : "all passed\n");
exit($failures ? 1 : 0);
