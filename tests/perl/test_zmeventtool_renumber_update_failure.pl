#!/usr/bin/perl
#
# zmeventtool.pl renumber copies the event row, renames the directory and then
# moves the related rows (Frames, Stats, Event_Data, Events_Tags,
# Snapshots_Events) to the new Id before deleting the old event. If one of
# those updates fails, deleting the old event drops the row the unmoved
# related rows still reference. The old event must be kept unless every
# update succeeded, and the copy undone so the footage is not listed twice.
#
# Runs the whole script under -T with stubbed ZoneMinder modules. A failed
# update is injected for one command, and the stub Event records deletion.
#
# Run as: perl tests/perl/test_zmeventtool_renumber_update_failure.pl
#
use strict;
use warnings;
use FindBin;
use File::Temp qw(tempdir);
use File::Path qw(make_path);

my $failures = 0;
my $passes = 0;

sub check {
  my ($name, $got, $want) = @_;
  if ($got eq $want) {
    $passes++;
    print "ok - $name\n";
  } else {
    $failures++;
    print "FAIL - $name\n  got:  $got\n  want: $want\n";
  }
}

sub write_file {
  my ($path, $content) = @_;
  open(my $fh, '>', $path) or die "Can't write $path: $!";
  print $fh $content;
  close($fh);
}

my $root = "$FindBin::Bin/../..";
my $dir = tempdir(CLEANUP => 1);
my $storage = "$dir/events";
my $marker = "$dir/deleted";
make_path("$dir/lib/ZoneMinder", $storage, $marker);

write_file("$dir/lib/ZoneMinder/Config.pm", <<'EOM');
package ZoneMinder::Config;
use ZoneMinder::Base;
our %Config = (ZM_WEB_USER => 'root', ZM_DB_USER => 'u', ZM_DB_PASS => 'p');
sub import { no strict 'refs'; *{caller().'::Config'} = \%Config; }
1;
EOM
write_file("$dir/lib/ZoneMinder/Base.pm", "package ZoneMinder::Base;\nuse constant ZM_VERSION => '0';\n1;\n");
write_file("$dir/lib/ZoneMinder/Logger.pm", <<'EOM');
package ZoneMinder::Logger;
sub import {
  no strict 'refs';
  my $caller = caller();
  *{$caller.'::'.$_} = sub { 1 } for qw(logInit logSetSignal Debug Info DEBUG NOLOG);
  *{$caller.'::'.$_} = sub { print STDERR "@_\n"; 1 } for qw(Warning Error Fatal);
}
1;
EOM
write_file("$dir/lib/ZoneMinder/Database.pm", <<"EOM");
package ZoneMinder::Database;
our \$fail_file = '$dir/fail';
sub zmDbConnect { return 1; }
sub zmDbDisconnect { return 1; }
sub zmDbDo {
  my (\$sql, \$new_id, \$old_id) = \@_;
  open(my \$log, '>>', '$dir/sql.log') or die \$!;
  print \$log join(' ', \$sql, grep { defined } \$new_id, \$old_id), "\\n";
  close(\$log);
  return undef if \$sql =~ /Events_Tags/ and -e \$fail_file;
  return 1;
}
sub import {
  no strict 'refs';
  my \$caller = caller();
  *{\$caller.'::'.\$_} = \\&{\$_} for qw(zmDbConnect zmDbDisconnect zmDbDo);
}
1;
EOM
write_file("$dir/lib/ZoneMinder/Event.pm", <<"EOM");
package ZoneMinder::Event;
sub find_one {
  my (\$class, \%args) = \@_;
  return bless { Id => \$args{Id} }, \$class;
}
sub clone {
  my \$self = shift;
  return bless { %\$self, orig_id => \$self->{Id} }, ref \$self;
}
sub Id {
  my \$self = shift;
  \$self->{Id} = shift if \@_;
  return \$self->{Id};
}
sub save {
  my \$self = shift;
  \$self->{Id} = \$self->{orig_id} + 1000 if !defined \$self->{Id};
  return 1;
}
sub Path {
  my \$self = shift;
  my \$path = '$storage/1/'.\$self->{Id};
  (\$path) = ( \$path =~ /^(.*)\$/ );
  return \$path;
}
sub Scheme { return 'Shallow'; }
sub RelativePath { return 1; }
sub delete {
  my \$self = shift;
  my (\$id) = ( \$self->{Id} =~ /^(\\d+)\$/ );
  open(my \$fh, '>', '$marker/deleted.'.\$id) or die \$!;
  close(\$fh);
  return 1;
}
1;
EOM
write_file("$dir/lib/DBI.pm", "package DBI;\n1;\n");

my $source = do {
  open(my $fh, '<', "$root/scripts/zmeventtool.pl.in") or die "Can't open zmeventtool.pl.in: $!";
  local $/;
  <$fh>;
};
$source =~ s/\@PERL_EXECUTABLE\@/$^X/g;
$source =~ s/\@EXTRA_PERL_LIB\@//g;
$source =~ s/\@ZM_SCRIPT_PATH\@/\/usr\/bin:\/bin/g;
write_file("$dir/zmeventtool.pl", $source);

sub run {
  my $out = qx($^X -T -I$dir/lib $dir/zmeventtool.pl @_ 2>&1);
  return ($? >> 8, $out);
}

# A related-row update fails: the old event must not be deleted.
write_file("$dir/fail", '');
make_path("$storage/1/7");
my ($status, $out) = run('renumber', 7);
check('a failed related-row update keeps the old event',
  -e "$marker/deleted.7" ? 'deleted' : 'kept', 'kept');
check('a failed related-row update puts the event files back',
  (-d "$storage/1/7" and !-e "$storage/1/1007") ? 'restored' : "not restored: $out", 'restored');
my $log = do { open(my $fh, '<', "$dir/sql.log") or die $!; local $/; <$fh> };
check('the rows already moved are moved back',
  scalar(() = $log =~ /^UPDATE (?:Frames|Stats|Event_Data) SET EventId=\? WHERE EventId=\? 7 1007$/mg), 3);
check('the copied event row is removed',
  $log =~ /^DELETE FROM Events WHERE Id=\? 1007$/m ? 'removed' : $log, 'removed');

# With every update succeeding the old event is still deleted.
unlink("$dir/fail");
make_path("$storage/1/20");
($status, $out) = run('renumber', 20);
check('a successful renumber deletes the old event',
  -e "$marker/deleted.20" ? 'deleted' : "kept: $out", 'deleted');

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
