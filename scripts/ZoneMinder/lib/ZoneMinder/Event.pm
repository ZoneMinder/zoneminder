# ==========================================================================
#
# ZoneMinder Event Module, $Date$, $Revision$
# Copyright (C) 2001-2008  Philip Coombes
#
# This program is free software; you can redistribute it and/or
# modify it under the terms of the GNU General Public License
# as published by the Free Software Foundation; either version 2
# of the License, or (at your option) any later version.
#
# This program is distributed in the hope that it will be useful,
# but WITHOUT ANY WARRANTY; without even the implied warranty of
# MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
# GNU General Public License for more details.
#
# You should have received a copy of the GNU General Public License
# along with this program; if not, write to the Free Software
# Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA.
#
# ==========================================================================
#
# This module contains the common definitions and functions used by the rest
# of the ZoneMinder scripts
#
package ZoneMinder::Event;

use 5.006;
use strict;
use warnings;

require ZoneMinder::Base;
require ZoneMinder::Object;
require ZoneMinder::Storage;
require ZoneMinder::Frame;
require ZoneMinder::Monitor;
require ZoneMinder::General;
require ZoneMinder::Event_Tag;
require ZoneMinder::Tag;
require Date::Manip;
require File::Find;
require File::Path;
require File::Copy;
require File::Basename;
require File::Glob;
require Number::Bytes::Human;
require Date::Parse;
require POSIX;
use Date::Format qw(time2str);
use Time::HiRes qw(gettimeofday tv_interval stat);
use Scalar::Util qw(looks_like_number);
use List::Util ();

#our @ISA = qw(ZoneMinder::Object);
use parent qw(ZoneMinder::Object);

# ==========================================================================
#
# General Utility Functions
#
# ==========================================================================

use ZoneMinder::Config qw(:all);
use ZoneMinder::Logger qw(:all);
use ZoneMinder::Database qw(:all);

use vars qw/ $table $primary_key %fields $serial @identified_by %defaults $debug/;
$debug = 0;
$table = 'Events';
@identified_by = ('Id');
$serial = $primary_key = 'Id';
%fields = map { $_, $_ } qw(
  Id
  MonitorId
  StorageId
  SecondaryStorageId
  Name
  Cause
  StartDateTime
  EndDateTime
  Width
  Height
  Length
  Frames
  AlarmFrames
  DefaultVideo
  SaveJPEGs
  TotScore
  AvgScore
  MaxScore
  MaxScoreFrameId
  Archived
  Videoed
  Uploaded
  Emailed
  Messaged
  Executed
  Notes
  StateId
  Orientation
  DiskSpace
  SaveJPEGs
  Scheme
  Locked
  Latitude
  Longitude
);
%defaults = (
  Cause =>  q`'Unknown'`,
  DefaultVideo  => q`''`,
  TotScore => '0',
  Archived  =>  '0',
  Locked  =>  '0',
  Videoed  =>  '0',
  Uploaded  =>  '0',
  Emailed   =>  '0',
  Messaged  =>  '0',
  Executed  =>  '0',
);


sub Time {
  if ( @_ > 1 ) {
    $_[0]{Time} = $_[1];
  }
  if ( ! defined $_[0]{Time} ) {
    if ( $_[0]{StartDateTime} ) {
      $_[0]{Time} = Date::Parse::str2time( $_[0]{StartDateTime} );
    }
  }
  return $_[0]{Time};
}

sub getPath {
  return Path(@_);
}

sub Path {
  my $event = shift;

  if ( @_ ) {
    $$event{Path} = $_[0];
    if ( $$event{Path} and ! -e $$event{Path} ) {
      Error("Setting path for event $$event{Id} to $_[0] but does not exist!");
    }
  }

  if ( ! $$event{Path} ) {
    my $Storage = $event->Storage();
		if ( (!$$event{StorageId}) or defined $Storage->Id() ) {
			$$event{Path} = join('/', $Storage->Path(), $event->RelativePath());
		} else {
			Error("Storage area for $$event{StorageId} no longer exists in db.");
		}
  }
  return $$event{Path};
}

sub Scheme {
  my $self = shift;

  $$self{Scheme} = shift if @_;

  if ( ! $$self{Scheme} ) {
    if ( $$self{RelativePath} ) {
      if ( $$self{RelativePath} =~ /^\d+\/\d{4}\-\d{2}\-\d{2}\/\d+$/ ) {
        $$self{Scheme} = 'Medium';
      } elsif ( $$self{RelativePath} =~ /^\d+\/\d{2}\/\d{2}\/\d{2}\/\d{2}\/\d{2}\/\d{2}\/$/ ) {
        $$self{Scheme} = 'Deep';
      }
    } # end if RelativePath
  }
  return $$self{Scheme};
}

sub RelativePath {
  my $event = shift;

  $$event{RelativePath} = shift if @_;

  if ( ! $$event{RelativePath} ) {
    if ( $$event{Scheme} eq 'Deep' ) {
      if ( $event->Time() ) {
        $$event{RelativePath} = join('/',
            $event->{MonitorId},
            POSIX::strftime(
              '%y/%m/%d/%H/%M/%S',
              localtime($event->Time())
              ),
            );
      } else {
        Error("Event $$event{Id} has no value for Time(), unable to determine path");
        $$event{RelativePath} = '';
      }
    } elsif ( $$event{Scheme} eq 'Medium' ) {
      if ( $event->Time() and $$event{Id} ) {
        $$event{RelativePath} = join('/',
            $event->{MonitorId},
            POSIX::strftime('%Y-%m-%d', localtime($event->Time())),
            $event->{Id},
            );
      } else {
        Error('Event has no Id or no value for Time(), unable to determine path');
        $$event{RelativePath} = '';
      }
    } else { # Shallow
      if ( $$event{Id} ) {
        $$event{RelativePath} = join('/',
            $event->{MonitorId},
            $event->{Id},
            );
      } else {
        Error('Event has no Id, unable to determine path');
        $$event{RelativePath} = '';
      }
    } # end if Scheme
  } # end if ! Path

  return $$event{RelativePath};
}

sub LinkPath {
  my $event = shift;

  $$event{LinkPath} = shift if @_;

  if ( ! $$event{LinkPath} ) {
    if ( $$event{Scheme} eq 'Deep' ) {
      if ( $event->Time() ) {
        $$event{LinkPath} = join('/',
            $event->{MonitorId},
            POSIX::strftime(
              '%y/%m/%d',
              localtime($event->Time())
              ),
            '.'.$$event{Id}
            );
      } elsif ( $$event{Path} ) {
        if ( ( $event->RelativePath() =~ /^(\d+\/\d{2}\/\d{2}\/\d{2})/ ) ) {
          $$event{LinkPath} = $1.'/.'.$$event{Id};
        } else {
          Error("Unable to get LinkPath from Path for $$event{Id} $$event{Path}");
          $$event{LinkPath} = '';
        }
      } else {
        Error("Event $$event{Id} $$event{Path} has no value for Time(), unable to determine link path");
        $$event{LinkPath} = '';
      }
    } # end if Scheme
  } # end if ! Path

  return $$event{LinkPath};
} # end sub LinkPath

sub createPath {
  makePath($_[0]->Path());
}

sub createLinkPath {
  my $LinkPath = $_[0]->LinkPath();
  my $EventPath = $_[0]->EventPath();
  if ( $LinkPath ) {
    if ( !symlink($EventPath, $LinkPath) ) {
      Error("Failed symlinking $EventPath to $LinkPath");
    }
  }
}

sub idPath {
  return sprintf('%s/.%d', $_[0]->Path(), $_[0]->{Id});
}

sub createIdFile {
  my $event = shift;
  my $idFile = $event->idPath();
  open( my $ID_FP, '>', $idFile )
    or Error("Can't open $idFile: $!");
  close($ID_FP);
  setFileOwner($idFile); 
}

# zmc records an event under a time-based id when it cannot insert the Events
# row (EventFallbackId in src/zm_event.h). Auto increment never gets this high.
use constant FALLBACK_ID_MIN => 1000000000000000;

sub is_fallback_id {
  my $id = shift;
  return (defined $id and $id =~ /^\d+$/ and $id >= FALLBACK_ID_MIN) ? 1 : 0;
}

# The tables zmc may have written rows to under the event's id
my @event_id_tables = qw(Frames Stats Event_Data Events_Tags Snapshots_Events
  Events_Hour Events_Day Events_Week Events_Month Events_Archived);

# Saves an event that has no row yet under a new auto increment id instead of
# the fallback id zmc recorded it under, and moves its files and rows to match.
# Returns '' or the error, like save().
sub save_with_new_id {
  my $event = shift;
  my $old_id = $$event{Id};
  my $old_path = $event->Path();
  my $scheme = $$event{Scheme} // 'Shallow';

  delete $$event{Id};
  my $error = $event->save({}, 1);
  if ($error or !$$event{Id}) {
    $$event{Id} = $old_id;
    return $error || 'No id returned for the new row';
  }
  my $new_id = $$event{Id};

  my $new_path = $old_path;
  if ($scheme eq 'Deep') {
    # The time directory stays, only the .<id> link in the day directory changes
    my $day_path = File::Basename::dirname(File::Basename::dirname(File::Basename::dirname($old_path)));
    if (-l "$day_path/.$old_id" and !rename("$day_path/.$old_id", "$day_path/.$new_id")) {
      $error = "Failed renaming $day_path/.$old_id to .$new_id: $!";
    }
  } else {
    $new_path = File::Basename::dirname($old_path).'/'.$new_id;
    if (!rename($old_path, $new_path)) {
      $error = "Failed renaming $old_path to $new_path: $!";
    } elsif ($scheme eq 'Shallow' and -e "$new_path/.$old_id") {
      rename("$new_path/.$old_id", "$new_path/.$new_id")
        or Warning("Failed renaming $new_path/.$old_id to .$new_id: $!");
    }
  }
  if ($error) {
    # Leave the event under its old id so a later run can try again
    zmDbDo('DELETE FROM Events WHERE Id=?', $new_id);
    $$event{Id} = $old_id;
    return $error;
  }
  $$event{Path} = $new_path;
  $$event{RelativePath} =~ s/\b$old_id$/$new_id/ if $$event{RelativePath};
  delete $$event{LinkPath};
  delete $$event{files};

  if (opendir(my $dh, $new_path)) {
    foreach my $file (readdir($dh)) {
      my ($suffix) = $file =~ /^$old_id(-video\..+)$/ or next;
      rename("$new_path/$old_id$suffix", "$new_path/$new_id$suffix")
        or Warning("Failed renaming $new_path/$old_id$suffix: $!");
    }
    closedir($dh);
  }
  if (open(my $in, '<', "$new_path/index.m3u8")) {
    my $m3u8 = do { local $/; <$in> };
    close($in);
    $m3u8 =~ s/\beid=$old_id\b/eid=$new_id/g;
    $m3u8 =~ s/\b$old_id-video\./$new_id-video./g;
    if (open(my $out, '>', "$new_path/index.m3u8")) {
      print $out $m3u8;
      close($out);
    } else {
      Warning("Failed rewriting $new_path/index.m3u8: $!");
    }
  }
  $$event{DefaultVideo} =~ s/^$old_id-video\./$new_id-video./ if $$event{DefaultVideo};
  $$event{Name} =~ s/\b$old_id\b/$new_id/ if $$event{Name};

  foreach my $table (@event_id_tables) {
    zmDbDo("UPDATE `$table` SET EventId=? WHERE EventId=?", $new_id, $old_id);
  }
  Info("Event recorded as $old_id without a database row is now event $new_id");
  return $event->save();
} # end sub save_with_new_id

sub GenerateVideo {
  my ( $self, $rate, $fps, $scale, $size, $overwrite, $format, $transforms ) = @_;

  my $event_path = $self->Path();
  chdir($event_path);
  # Name is user editable; keep the output file inside the event directory.
  ( my $video_name = $self->{Name} ) =~ s/[^-A-Za-z0-9_.]/_/g;
  $video_name =~ s/^[-.]/_/;
  # An empty name would make the output file start with '-', which ffmpeg reads as an option.
  $video_name = 'Event' if $video_name eq '';

  my @file_parts;
  if ( $rate ) {
    my $file_rate = $rate;
    $file_rate =~ s/\./_/;
    $file_rate =~ s/_00//;
    $file_rate =~ s/(_\d+)0+$/$1/;
    $file_rate = 'r'.$file_rate;
    push @file_parts, $file_rate;
  } elsif ( $fps ) {
    my $file_fps = $fps;
    $file_fps =~ s/\./_/;
    $file_fps =~ s/_00//;
    $file_fps =~ s/(_\d+)0+$/$1/;
    $file_fps = 'R'.$file_fps;
    push @file_parts, $file_fps;
  }

  if ( $scale ) {
    my $file_scale = $scale;
    $file_scale =~ s/\./_/;
    $file_scale =~ s/_00//;
    $file_scale =~ s/(_\d+)0+$/$1/;
    $file_scale = 's'.$file_scale;
    push @file_parts, $file_scale;
  } elsif ( $size ) {
    my $file_size = 'S'.$size;
    push @file_parts, $file_size;
  }
  my @transforms = split(',', $transforms);
  foreach (@transforms) {
    push @file_parts, $_;
  }
  my $video_file = join('-', $video_name, @file_parts).'.'.$format;
  if ( $overwrite || !-s $video_file ) {
    Info("Creating video file $video_file for event $self->{Id}");

    # zmvideo derives FullLength from the sparse rows in Frames, which can end
    # before the event does. Events.Length is updated on every flush and at
    # close, so take the larger of the two.
    my $full_length = List::Util::max($self->{FullLength} // 0, $self->{Length} // 0);
    my $frame_rate = $full_length ? sprintf('%.2f', $self->{Frames}/$full_length) : 1;
    if ( $rate ) {
      if ( $rate != 1.0 ) {
        $frame_rate *= $rate;
      }
    } elsif ( $fps ) {
      $frame_rate = $fps;
    }

    # Left empty to keep the input size, which a rotating transform changes.
    my $video_size = '';

    if ( $scale ) {
      if ( $scale != 1.0 ) {
        # libx264 refuses odd dimensions
        my $width = int($self->{Width}*$scale/2)*2;
        my $height = int($self->{Height}*$scale/2)*2;
        $video_size = "${width}x${height}";
      }
    } elsif ( $size ) {
      $video_size = $size;
    }
    # Built as a list and run without a shell. Two of these arguments are event
    # fields an operator with Events=Edit can set through the API: DefaultVideo
    # used to be interpolated into the command line with no quoting at all, and
    # the name behind $video_file only has whitespace replaced, so a single
    # quote in it escaped the quoting that was there. Either one gave arbitrary
    # command execution as the web account. As a list there is no shell to
    # escape from, whatever the fields hold. See GHSA-pfph-4j9j-7cv7.
    # DefaultVideo is a bare filename in the event directory; drop any path.
    (my $input_file = $$self{DefaultVideo} // '') =~ s{.*[/\\]}{}s;
    $input_file = '%0'.$Config{ZM_EVENT_IMAGE_DIGITS}.'d-capture.jpg' if !$input_file;

    my @command = (
      $Config{ZM_PATH_FFMPEG},
      '-y', '-r', $frame_rate,
      # The configured option strings are admin-set and hold several options
      # each, so they are split on whitespace rather than passed as one word.
      grep { $_ ne '' } split(/\s+/, $Config{ZM_FFMPEG_INPUT_OPTIONS}),
      '-i', $input_file,
      (@transforms ? ('-vf', join(',', @transforms)) : ()),
      ($video_size ne '' ? ('-s', $video_size) : ()),
      grep { $_ ne '' } split(/\s+/, $Config{ZM_FFMPEG_OUTPUT_OPTIONS}),
      $video_file,
    );

    Debug('Executing: '.join(' ', @command));

    my $old_diskspace = $$self{DiskSpace};
    my $pid = fork();
    if ( !defined $pid ) {
      Error("Unable to fork for video generation: $!");
      return;
    }
    if ( !$pid ) {
      # ffmpeg's own output still goes to the log file the error message below
      # points the operator at.
      open(STDOUT, '>', 'ffmpeg.log') or exit(1);
      open(STDERR, '>&', \*STDOUT) or exit(1);
      exec { $command[0] } @command;
      exit(1);
    }
    waitpid($pid, 0);

    my $status = $?;
    if ( $status ) {
      Error('Unable to generate video, ffmpeg ended with '.(($status & 127) ? "signal ".($status & 127) : "status ".($status >> 8)).", check $event_path/ffmpeg.log for details");
      unlink($video_file);
      return;
    }

    Info("Finished $video_file");
    # The new file is part of the event, so a later move or delete must account for it.
    my $new_diskspace = $self->DiskSpace(undef);
    if ( $$self{Id} and defined $new_diskspace ) {
      # Only DiskSpace: the event may still be recording, so a full save would write back stale values.
      if ( defined ZoneMinder::Database::zmDbDo('UPDATE Events SET DiskSpace=? WHERE Id=?', $new_diskspace, $$self{Id}) ) {
        $self->Storage()->adjust_diskspace($new_diskspace-$old_diskspace) if $old_diskspace;
      } else {
        Warning("Unable to save DiskSpace of event $$self{Id}");
      }
    }
    return $event_path.'/'.$video_file;
  } else {
    Info("Video file $video_file already exists for event $self->{Id}");
    return $event_path.'/'.$video_file;
  }
  return;
} # end sub GenerateVideo

# Note about transactions, this function may be called with rows locked and hence in a transaction.
# So we will detect if we are in a transaction, and if not, start one.  We will NOT do rollback or 
# commits unless we started the transaction.

sub delete {
  my $event = shift;

  if ( !$event->canEdit() ) {
    Warning('No permission to delete event.');
    return 'No permission to delete event.';
  }

  my $in_zmaudit = ( $0 =~ 'zmaudit.pl$');

  if ( ! $in_zmaudit ) {
    if ( ! ( $event->{Id} and $event->{MonitorId} and $event->{StartDateTime} ) ) {
      # zmfilter shouldn't delete anything in an odd situation. zmaudit will though.
      my ( $caller, undef, $line ) = caller;
      Warning("$0 Can't Delete event $event->{Id} from Monitor $event->{MonitorId} StartDateTime:".
        (defined($event->{StartDateTime})?$event->{StartDateTime}:'undef')." from $caller:$line");
      return;
    }
    if ( !($event->Storage()->Path() and -e $event->Storage()->Path()) ) {
      Warning('Not deleting event because storage path ('.$event->Storage()->Path().') doesn\'t exist');
      return;
    }
  }

  if ( $$event{Id} ) {
    # Need to have an event Id if we are to delete from the db.  
    Info("Deleting event $event->{Id} from Monitor $event->{MonitorId} StartDateTime:$event->{StartDateTime} from ".$event->Path());
    $ZoneMinder::Database::dbh->ping();

    my $in_transaction = $ZoneMinder::Database::dbh->{AutoCommit} ? 0 : 1;

    # InnoDB X-locks the matched Events row during WHERE evaluation, before
    # either BEFORE or AFTER trigger bodies fire, so the lock acquisition
    # order is the same regardless of trigger timing:
    #   Events[Id] -> Events_Hour/Day/Week/Month[EventId] -> Event_Summaries[MonitorId]
    # event_delete_trigger (BEFORE DELETE on Events) and event_update_trigger
    # (AFTER UPDATE on Events) both propagate into the bucket tables, whose
    # own triggers then UPDATE Event_Summaries — that's the canonical chain.
    # zmstats.pl prune+resync follows the matching prefix (bucket DELETEs
    # then UPDATE Event_Summaries) and crucially does NOT pre-lock
    # Event_Summaries: that would put ES before buckets and re-introduce the
    # inversion against zma's UPDATE path.
    #
    # READ COMMITTED drops the next-key/gap locks that two concurrent filter
    # workers deleting adjacent EventIds in the bucket tables would otherwise
    # take. SET TRANSACTION applies to the next transaction only, so it has
    # to be re-issued before each begin_work (and is skipped when the caller
    # is managing the TX).
    #
    # Retry on deadlock (MariaDB ER_LOCK_DEADLOCK = 1213) only when we own
    # the TX; if the caller is managing one, bail and let them decide.

    # Resolved once, outside the retry loop: DiskSpace() can stat the event
    # directory and Storage() can hit the db, and neither changes between
    # attempts.
    my $storage = $event->Storage();
    my $reclaim = $event->DiskSpace();

    my $attempt = 0;
    my $max_attempts = 5;
    while (1) {
      $attempt++;
      if (!$in_transaction) {
        # Use $dbh->do directly, NOT zmDbDo: zmDbDo's success Debug would
        # write to the Logs table on this same $dbh, and that INSERT would
        # become the "next transaction" that consumes the isolation level
        # directive — silently dropping our delete TX back to the default.
        $ZoneMinder::Database::dbh->do('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $ZoneMinder::Database::dbh->begin_work();
      }

      # Order: Stats -> Event_Data -> Frames -> Events (least to greatest reference depth)
      my $err = 0;
      my $errstr = '';
      foreach my $sql (
        'DELETE FROM Stats WHERE EventId=?',
        'DELETE FROM Event_Data WHERE EventId=?',
        'DELETE FROM Frames WHERE EventId=?',
        'DELETE FROM Events WHERE Id=?',
      ) {
        ZoneMinder::Database::zmDbDo($sql, $$event{Id});
        $err = $ZoneMinder::Database::dbh->err() // 0;
        if ($err) {
          # Capture before rollback, which can clear errstr on some drivers.
          $errstr = $ZoneMinder::Database::dbh->errstr() // '';
          last;
        }
      }

      if (!$err and !$in_transaction and $reclaim) {
        # Reclaim inside our own transaction, after the deletes succeed, so it
        # commits or rolls back with them and is retried on deadlock. A relative
        # single statement, see ZoneMinder::Storage::adjust_diskspace.
        $storage->adjust_diskspace(-$reclaim);
        $err = $ZoneMinder::Database::dbh->err() // 0;
        if ($err) {
          $errstr = $ZoneMinder::Database::dbh->errstr() // '';
        }
      }

      if (!$err) {
        last if $in_transaction;
        # A failed commit rolls the deletes back, so the rows are still there; keep the files.
        if ($ZoneMinder::Database::dbh->commit()) {
          last;
        }
        $err = $ZoneMinder::Database::dbh->err() // 1;
        $errstr = $ZoneMinder::Database::dbh->errstr() // 'commit failed';
      }

      $ZoneMinder::Database::dbh->rollback() if !$in_transaction;
      if ($in_transaction or $err != 1213 or $attempt >= $max_attempts) { # 1213 = ER_LOCK_DEADLOCK
        # Surface the final failure ourselves — zmDbDo suppresses its Error
        # log on 1213 inside a caller-managed TX (we own the retry), and the
        # exhausted-retries case would otherwise return silently.
        Error("Failed deleting event $$event{Id} after $attempt attempt(s): err=$err $errstr")
          if $err;
        return;
      }
      Debug("Deadlock deleting event $$event{Id} attempt $attempt/$max_attempts, retrying");
      select(undef, undef, undef, 0.05 * (1 << $attempt) + rand(0.05));
    }

    # Relative, single-statement adjustment.  A lock_and_load + save here would
    # be a read-modify-write whose FOR UPDATE lock is dropped the moment the
    # SELECT autocommits, so the absolute value it then writes clobbers any
    # adjustment zmc or another filter made in between.
    # See ZoneMinder::Storage::adjust_diskspace.
    # When delete() owns the transaction the reclaim already ran inside it,
    # above; only a caller-managed transaction reclaims here, once.
    $storage->adjust_diskspace(-$reclaim) if $in_transaction and $reclaim;
  }

  if ( $event->Storage()->DoDelete() ) {
    $event->delete_files();
  } else {
    Debug('Not deleting event files from '.$event->Path().' because the storage area has DoDelete off.');
  }
} # end sub delete

sub delete_files {
  my $event = shift;

  if ( !$event->canEdit() ) {
    Warning('No permission to delete event.');
    return 'No permission to delete event.';
  }

  foreach my $Storage (
    @_ ? ($_[0]) : (
      new ZoneMinder::Storage($$event{StorageId}),
      ( $$event{SecondaryStorageId} ? new ZoneMinder::Storage($$event{SecondaryStorageId}) : () ),
    ) ) {
    if ( !@_ and !$Storage->DoDelete() ) {
      Debug("Not deleting files for Event $$event{Id} from storage $$Storage{Id} because it has DoDelete off.");
      next;
    }
    my $storage_path = $Storage->Path();

    if ( !$storage_path ) {
      Error("Empty storage path when deleting files for event $$event{Id} with storage id $$event{StorageId}");
      return;
    }

    if ( !$$event{MonitorId} ) {
      Error("No monitor id assigned to event $$event{Id}");
      return;
    }
    my $event_path = $event->RelativePath();
    Debug("Deleting files for Event $$event{Id} from $storage_path/$event_path, scheme is $$event{Scheme}.");
    if ( $event_path ) {
      ( $storage_path ) = ( $storage_path =~ /^(.*)$/ ); # De-taint
      ( $event_path ) = ( $event_path =~ /^(.*)$/ ); # De-taint

      $Storage->delete_path($event_path);
    } else {
      Error('No event path in delete files. ' . $event->to_string());
    } # end if event_path

    if ( $event->Scheme() eq 'Deep' ) {
      my $link_path = $event->LinkPath();
      Debug("Deleting link for Event $$event{Id} from $storage_path/$link_path.");
      if ( $link_path ) {
        ( $link_path ) = ( $link_path =~ /^(.*)$/ ); # De-taint
        unlink($storage_path.'/'.$link_path) or Error("Unable to unlink '$storage_path/$link_path': $!");
      }
    } # end if Scheme eq Deep

    if ($Storage->Type() ne 's3fs') {
      # Now check for empty directories and delete them.
      my @path_parts = split('/', $event_path);
      pop @path_parts;
      # Guaranteed the first part is the monitor id
      Debug("Initial path_parts: @path_parts");
      while ( @path_parts > 1 ) {
        my $path = join('/', $storage_path, @path_parts);
        my $dh;
        if ( !opendir($dh, $path) ) {
          Warning("Fail to open $path");
          last;
        }
        my $entry;
        while ( defined($entry = readdir($dh)) ) {
          last if $entry ne '.' and $entry ne '..';
        }
        closedir($dh);
        if ( !defined($entry) ) {
          Debug("Removing empty dir at $path");
          if ( !rmdir $path ) {
            Warning("Fail to rmdir $path: $!");
            last;
          }
        } else {
          Debug(4, "Dir $path is not empty");
          last;
        }
        pop @path_parts;
      } # end while path_parts
    } # end if not s3fs
  } # end foreach Storage
} # end sub delete_files

sub delete_analysis_jpegs {
  my $event = shift;

  if ( !$event->canEdit() ) {
    Warning('No permission to delete event.');
    return 'No permission to delete event.';
  }

  foreach my $Storage (
    @_ ? ($_[0]) : (
      new ZoneMinder::Storage($$event{StorageId}),
      ( $$event{SecondaryStorageId} ? new ZoneMinder::Storage($$event{SecondaryStorageId}) : () ),
    ) ) {
    my $storage_path = $Storage->Path();

    if ( !$storage_path ) {
      Error("Empty storage path when deleting files for event $$event{Id} with storage id $$event{StorageId}");
      return;
    }

    if ( !$$event{MonitorId} ) {
      Error("No monitor id assigned to event $$event{Id}");
      return;
    }
    my $event_path = $event->RelativePath();
    Debug("Deleting analysis jpegs for Event $$event{Id} from $storage_path///$event_path, scheme is $$event{Scheme}.");
    if ( $event_path ) {
      ( $storage_path ) = ( $storage_path =~ /^(.*)$/ ); # De-taint
      ( $event_path ) = ( $event_path =~ /^(.*)$/ ); # De-taint
      my @files;
      my $dir = "$storage_path/$event_path";
      if ( opendir(my $dh, $dir) ) {
        @files = grep(/^\d+-analyse\.jpg$/, readdir($dh));
        closedir($dh);
      } else {
        Error("Unable to open $dir: $!");
        next;
      }
      Debug(@files . ' analysis jpegs found to delete');
      foreach my $file (@files) {
        $Storage->delete_path($event_path.'/'.$file);
      }
    } else {
      Error('No event path in delete files. ' . $event->to_string());
    } # end if event_path
  } # end foreach Storage
} # end sub delete_files

sub StorageId {
  my $event = shift;
  if ( @_ ) {
    $$event{StorageId} = shift;
    delete $$event{Storage};
    $event->Path(undef);
  }
  return $$event{StorageId};
}

sub Storage {
  if ( @_ > 1 ) {
    $_[0]{Storage} = $_[1];
    if ( $_[0]{Storage} ) {
      $_[0]{StorageId} = $_[0]{Storage}->Id();
      $_[0]->Path(undef);
    }
  }
  if ( ! $_[0]{Storage} ) {
    $_[0]{Storage} = new ZoneMinder::Storage($_[0]{StorageId});
  }
  return $_[0]{Storage};
}

sub check_for_in_filesystem {
  my $path = $_[0]->Path();
  if ( $path ) {
    if ( -e $path ) {
      if ( opendir my $dh, $path ) {
        while ( my $entry = readdir $dh ) {
          next if substr($entry, 0, 1) eq '.';
          Debug("Checking for files for event $_[0]{Id} at $path found a file");
          return 1;
        }
        Debug("Checking for files for event $_[0]{Id} at $path found no files");
      } else {
        Debug("Checking for files for event $_[0]{Id} at $path could not open directory");
      }
    } else {
      Warning("Path not found for Event $_[0]{Id} at $path");
    }
  }
  return 0;
}

sub age {
  if ( ! $_[0]{age} ) {
    if ( -e $_[0]->Path() ) {
      # $^T is the time the program began running. -M is program start time - file modification time in days
      $_[0]{age} = (time() - ($^T - ((-M $_[0]->Path() ) * 24*60*60)));
    } else {
      Warning($_[0]->Path() . ' does not appear to exist.');
    }
  }
  return $_[0]{age};
}

sub DiskSpace {
  my $self = shift;
  $$self{DiskSpace} = shift if @_;
  if ( ! defined $$self{DiskSpace} ) {
    if ( -e $self->Path() ) {
      my $size = 0;
      File::Find::find( { wanted=>sub { $size += -f $_ ? -s $_ : 0 }, untaint=>1 }, $self->Path() );
      $$self{DiskSpace} = $size;
      Debug("DiskSpace for event $$self{Id} at $$self{Path} Updated to $size bytes");
    } else {
      Warning("DiskSpace: Event does not exist at $$self{Path}:" . $self->to_string());
    }
  } # end if ! defined DiskSpace
  return $$self{DiskSpace};
}

# Icon: I removed the locking from this. So we now have an assumption that the Event object is up to date.
sub CopyTo {
  my ( $self, $NewStorage ) = @_;

  if ( !$self->canEdit() ) {
    Warning('No permission to copy event.');
    return 'No permission to copy event.';
  }

  # An event with no EndDateTime is still being recorded: zmc keeps writing
  # frames into the source directory, which MoveTo then deletes.
  if ( !$$self{EndDateTime} ) {
    return "Event $$self{Id} has no EndDateTime, it is still being recorded.";
  }

  my $OldStorage = $self->Storage(undef);
  my ( $OldPath ) = ( $self->Path() =~ /^(.*)$/ ); # De-taint
  if ( ! -e $OldPath ) {
    return "Src path $OldPath does not exist.";
  }
  # First determine if we can move it to the dest.
  # We do this before bothering to lock the event
  my ( $NewPath ) = ( $NewStorage->Path() =~ /^(.*)$/ ); # De-taint
  if ( ! looks_like_number($$NewStorage{Id}) ) {
    return 'New storage does not have an id.  Moving will not happen.';
  } elsif ( $$NewStorage{Id} == $$self{StorageId} ) {
    return 'Event is already located at ' . $NewPath;
  } elsif ( !$NewPath ) {
    return "New path ($NewPath) is empty.";
  } elsif ( ($$NewStorage{Type} ne 's3fs' ) and ! -e $NewPath ) {
    if ( ! mkdir($NewPath) ) {
      return "New path $NewPath does not exist.";
    }
  } else {
    Debug("$NewPath is good");
  }

  # data is reloaded, so need to check that the move hasn't already happened.
  if ( $$self{StorageId} == $$NewStorage{Id} ) {
    return 'Event has already been moved by someone else.';
  }

  if ( $$OldStorage{Id} != $$self{StorageId} ) {
    return 'Old Storage path changed, Event has moved somewhere else.';
  }

  Debug("Relative Path: " . $self->RelativePath());
	$NewPath .= '/'.$self->RelativePath();
	($NewPath) = ( $NewPath =~ /^(.*)$/ ); # De-taint
  if ( $NewPath eq $OldPath ) {
    $ZoneMinder::Database::dbh->commit();
    return "New path and old path are the same! $OldPath $NewPath";
  }
  Debug("Copying event $$self{Id} from $OldPath to $NewPath");

  my $moved = 0;

  if ($$NewStorage{Type} eq 's3fs') {
    my $s3 = $NewStorage->s3();
    my $bucket = $NewStorage->bucket();
    if ($s3 and $bucket) {
      my $event_path = $NewStorage->aws_subpath().$self->RelativePath();
      # Not glob()/bsd_glob(): glob() splits its pattern on whitespace, and
      # bsd_glob treats metacharacters such as [ in the storage path as part
      # of the pattern, so neither can reliably list an event's files.
      opendir(my $dh, $OldPath) || return "Failed to open $OldPath";
      my @files = grep { $_ ne '.' and $_ ne '..' } readdir($dh);
      closedir($dh);
      return 'No files to move.' if !@files;
      Debug("Files to move @files");
      # readdir() returns bytes; joined to character strings they get encoded twice
      my ($dir_path, $key_path) = ($OldPath, $event_path);
      utf8::encode($_) foreach grep { utf8::is_utf8($_) } ($dir_path, $key_path);
      eval {
        foreach my $file (@files) {
          next if $file =~ /^\./;
          $file = $dir_path.'/'.$file;
          ($file) = ($file =~ /^(.*)$/); # De-taint
          my $starttime = [gettimeofday];
          Debug("Moving file $file to $NewPath");
          my $size = -s $file;
          if (!$size) {
            Info('Not moving file with 0 size');
          }
          my $filename = $key_path.'/'.File::Basename::basename($file);
          if (!$bucket->add_key_filename($filename, $file)) {
            die "Unable to add key for $filename " . $s3->err . ': '. $s3->errstr;
          }

          my $duration = tv_interval($starttime);
          Debug('PUT to S3 ' . Number::Bytes::Human::format_bytes($size) . " in $duration seconds = " . Number::Bytes::Human::format_bytes($duration?$size/$duration:$size) . '/sec');
          $moved++;
        } # end foreach file.

      };
      if (my $err = $@) {
        Error($err);
        return "Failed to copy event $$self{Id} to S3: $err";
      }
      return "No files were copied from $OldPath." if !$moved;
    } # end if s3
  } # end if s3f3

  my $error = '';
  if (!$moved) {
    File::Path::make_path($NewPath, {error => \my $err});
    if (@$err) {
      for my $diag (@$err) {
        my ($file, $message) = %$diag;
        next if $message eq 'File exists';
        if ( $file eq '' ) {
          $error .= "general error: $message\n";
        } else {
          $error .= "problem making $file: $message\n";
        }
      }
    }
    return $error if $error;
    Debug("Made new path at $NewPath, starting to glob");
    opendir(my $dh, $OldPath) || return "Failed to open $OldPath";
    my @files = grep { $_ ne '.' and $_ ne '..' } readdir($dh);
    closedir($dh);
    return 'No files to move.' if !@files;

    # As above: join readdir() names to the paths as bytes
    my ($from, $to) = ($OldPath, $NewPath);
    utf8::encode($_) foreach grep { utf8::is_utf8($_) } ($from, $to);

    my $copied = 0;
    for my $file (@files) {
      next if $file =~ /^\./;
      ($file) = ($file =~ /^(.*)$/); # De-taint
      $file = $from.'/'.$file;
      next if !-f $file;
      my $starttime = [gettimeofday];
      my $size = -s $file;
      if (!File::Copy::copy($file, $to)) {
        $error .= "Copy failed: for $file to $NewPath: $!";
        last;
      }
      $copied++;
      my $duration = tv_interval($starttime);
      Debug('Copied ' . Number::Bytes::Human::format_bytes($size) . " in $duration seconds = " . ($duration?Number::Bytes::Human::format_bytes($size/$duration):'inf') . '/sec');
    } # end foreach file.

    if (!$error and !$copied) {
      $error .= "No files were copied from $OldPath.";
    }

    if (!$error and $self->Scheme() eq 'Deep') {
      my ($link) = (($NewStorage->Path().'/'.$self->LinkPath()) =~ /^(.*)$/);
      my ($target) = ($self->RelativePath() =~ /([^\/]+\/[^\/]+\/[^\/]+)\/?$/);
      if ($target and !-l $link and !symlink($target, $link)) {
        $error .= "Unable to symlink $target to $link: $!";
      }
    }
  } # end if ! moved

  return $error;
} # end sub CopyTo

sub MoveTo {
  my ($self, $NewStorage) = @_;

  if (!$self->canEdit()) {
    Warning('No permission to move event.');
    return 'No permission to move event.';
  }

  my $was_in_transaction = !$ZoneMinder::Database::dbh->{AutoCommit};
  $ZoneMinder::Database::dbh->begin_work() if !$was_in_transaction;
  if (!$self->lock_and_load()) {
    Warning('Unable to lock event record '.$$self{Id}); # The fact that we are in a transaction might not imply locking
    $ZoneMinder::Database::dbh->commit() if !$was_in_transaction;
    return 'Unable to lock event record';
  }

  my $OldStorage = $self->Storage(undef);

  # In strange situations where commits don't happen, the files can be moved but the db hasn't been updated.
  # So here's a special case test to fix that.
  my ( $SrcPath ) = ( $self->Path(undef) =~ /^(.*)$/ ); # De-taint
  my $NewPath = $NewStorage->Path().'/'.$self->RelativePath();
  $NewPath =~ /^(.*)$/; # De-taint

  my $error = '';
  if ((! -e $SrcPath) and -e $NewPath) {
    Warning("Event $$self{Id} has already been moved from $$OldStorage{Id} $SrcPath, just updating the event record in db to $$NewStorage{Id} $NewPath.");
  } else {
    $error = $self->CopyTo($NewStorage);
    if ($error) {
      $ZoneMinder::Database::dbh->commit() if !$was_in_transaction;
      return $error;
    }
  }

  my $old_diskspace = $self->DiskSpace();

  # Succeeded in copying all files, so we may now update the Event.
  $self->Storage($NewStorage);
  # Measured at the new location: when the files had already been moved the
  # old path no longer exists and there is nothing to measure there.
  my $new_diskspace = $self->DiskSpace(undef);
  $error .= $self->save();
  # Going to leave it to upper layer as to whether we rollback or not
  if ($error) {
    $ZoneMinder::Database::dbh->rollback() if !$was_in_transaction;
    return $error;
  }
  $ZoneMinder::Database::dbh->commit() if !$was_in_transaction;

  # Update storage diskspace.  The triggers no longer do this. This is ... less
  # important, so it is a relative adjustment rather than a read-modify-write:
  # one statement per storage area, no lock outliving it.
  $OldStorage->adjust_diskspace(-$old_diskspace) if $old_diskspace;
  $NewStorage->adjust_diskspace($new_diskspace) if $new_diskspace;

  $self->delete_files($OldStorage);
  return $error;
} # end sub MoveTo

# Assumes $path is absolute
#
sub recover_timestamps {
  my ( $Event, $path ) = @_;
  $path = $Event->Path() if ! $path;

  # Get timestamp of the dir.  Any files older than this will override this as the starttime
  my $starttime = (stat($path))[9];

  if ( !opendir(DIR, $path) ) {
    Error("Can't open directory '$path': $!");
    return;
  }
  my @contents = readdir(DIR);
  Debug('Have ' . @contents . ' files in '.$path);
  closedir(DIR);

  my @mp4_files = grep(/^\d+\-video\.(?:\w+\.)?(?:mp4|mkv|webm)$/, @contents);
  if ( @mp4_files ) {
    $$Event{DefaultVideo} = $mp4_files[0];
  }

  my @analyse_jpgs = grep(/^\d+\-analyse\.jpg$/, @contents);
  if ( @analyse_jpgs ) {
    $$Event{SaveJPEGs} |= 2;
  }

  my @capture_jpgs = grep(/^\d+\-capture\.jpg$/, @contents);
  if ( @capture_jpgs ) {
    $$Event{Frames} = scalar @capture_jpgs;
    $$Event{SaveJPEGs} |= 1;
    # can get start and end times from stat'ing first and last jpg,
    # in frame order: numbers past the zero padding do not sort as text
    @capture_jpgs = sort { ($a =~ /^(\d+)/)[0] <=> ($b =~ /^(\d+)/)[0] } @capture_jpgs;
    my $first_file = "$path/$capture_jpgs[0]";
    ( $first_file ) = $first_file =~ /^(.*)$/;
    my $first_timestamp = (stat($first_file))[9];

    my $last_file = $path.'/'.$capture_jpgs[@capture_jpgs-1];
    ( $last_file ) = $last_file =~ /^(.*)$/;
    my $last_timestamp = (stat($last_file))[9];

    my $duration = $last_timestamp - $first_timestamp;
    $Event->Length($duration);
    $Event->StartDateTime( Date::Format::time2str('%Y-%m-%d %H:%M:%S', $first_timestamp) );
    if ( $Event->Scheme() eq 'Deep' and $Event->RelativePath(undef) and ($path ne $Event->Path(undef)) ) {
      my ( $year, $month, $day, $hour, $minute, $second ) =
      ($path =~ /(\d{2})\/(\d{2})\/(\d{2})\/(\d{2})\/(\d{2})\/(\d{2})$/);
      Error("Updating starttime to $path $year/$month/$day $hour:$minute:$second");
      $Event->StartDateTime(sprintf('%.4d-%.2d-%.2d %.2d:%.2d:%.2d', 2000+$year, $month, $day, $hour, $minute, $second));
    }
    $Event->EndDateTime( Date::Format::time2str('%Y-%m-%d %H:%M:%S', $last_timestamp) );
    Debug("From capture Jpegs have duration $duration = $last_timestamp - $first_timestamp : $$Event{StartDateTime} to $$Event{EndDateTime}");
    $ZoneMinder::Database::dbh->begin_work();
    foreach my $jpg ( @capture_jpgs ) {
      my ( $id ) = $jpg =~ /^(\d+)\-capture\.jpg$/;

      if ( ! ZoneMinder::Frame->find_one(EventId=>$$Event{Id}, FrameId=>$id) ) {
        my $file = $path.'/'.$jpg;
        ( $file ) = $file =~ /^(.*)$/;
        my $timestamp = (stat($file))[9];
        my $Frame = new ZoneMinder::Frame(\@ZoneMinder::Frame::identified_by, {
            EventId=>$$Event{Id}, FrameId=>$id,
            TimeStamp=>Date::Format::time2str('%Y-%m-%d %H:%M:%S',$timestamp),
            Delta => $timestamp - $first_timestamp,
            Type=>'Normal',
            Score=>0,
          });
        $Frame->save();
      } # end if Frame not found
    } # end foreach capture jpg
    $ZoneMinder::Database::dbh->commit();
  } elsif ( @mp4_files ) {
    # No capture jpgs (e.g. an mp4 plus a snapshot.jpg). Probe the video for
    # its duration. Length is NOT NULL in the db, so we must always set it.
    my $file = $path.'/'.$mp4_files[0];
    ( $file ) = $file =~ /^(.*)$/; # de-taint

    my $seconds = mp4_duration($file);
    if ( !defined $seconds ) {
      Warning("Unable to determine duration of $file from ffprobe. Defaulting Length to 0.");
      $seconds = 0;
    }
    # The mp4 is written as the event records, so its mtime is when recording
    # finished. The event therefore started $seconds before that.
    my $last_timestamp = (stat($file))[9];
    my $first_timestamp = $last_timestamp - $seconds;
    Debug("From mp4 have duration $seconds seconds, start: $first_timestamp end: $last_timestamp");

    $Event->Length(sprintf('%.2f', $seconds));
    $Event->StartDateTime( Date::Format::time2str('%Y-%m-%d %H:%M:%S', $first_timestamp) );
    $Event->EndDateTime( Date::Format::time2str('%Y-%m-%d %H:%M:%S', $last_timestamp) );
  } else {
    # Nothing to derive the times from, so fall back to the directory's mtime.
    $Event->StartDateTime( Date::Format::time2str('%Y-%m-%d %H:%M:%S', $starttime) );
  }
  if ( @mp4_files ) {
    $Event->DefaultVideo($mp4_files[0]);
  }
  if ( $Event->Scheme() eq 'Deep' and $path =~ m{(\d{2})/(\d{2})/(\d{2})/(\d{2})/(\d{2})/(\d{2})/?$} ) {
    # The event's files are found through its start time, which names the directory
    $Event->StartDateTime(sprintf('20%02d-%02d-%02d %02d:%02d:%02d', $1, $2, $3, $4, $5, $6));
  }
}

# Return the duration of a video file in seconds (float), or undef if it
# cannot be determined. $file must already be de-tainted by the caller.
sub mp4_duration {
  my $file = shift;
  my $quoted = quotemeta($file);

  # Preferred: ask ffprobe for the machine-readable duration in seconds.
  my $duration = `ffprobe -v error -show_entries format=duration -of default=noprint_wrappers=1:nokey=1 $quoted 2>/dev/null`;
  chomp $duration if defined $duration;
  if ( defined $duration and $duration =~ /^(\d+(?:\.\d+)?)$/ ) {
    return $1;
  }

  # Fallback: parse the human-readable "Duration: HH:MM:SS.uu" line.
  my $output = `ffprobe $quoted 2>&1`;
  if ( $output =~ /Duration:\s*(\d+):(\d+):(\d+)\.(\d+)/ ) {
    return ($1*3600) + ($2*60) + $3 + "0.$4";
  }

  return undef;
} # end sub mp4_duration

sub guess_EndDateTime {
  my $event = shift;
  if (!$$event{EndDateTime}) {
    # Nothing to count from without a start, and str2time(undef) would
    # turn the end into 1970.
    my $startdatetime = $$event{StartDateTime} ? Date::Parse::str2time( $$event{StartDateTime} ) : undef;
    return undef if !defined $startdatetime;
    $$event{EndDateTime} = Date::Format::time2str('%Y-%m-%d %H:%M:%S', $startdatetime + ($$event{Length} ? $$event{Length} : 1));
  }
  return $$event{EndDateTime};
}

sub fix_DefaultVideo {
  my $event = shift;
  if (!$$event{DefaultVideo} or $$event{DefaultVideo} eq 'incomplete.mp4' or ! -e $event->Path().'/'.$$event{DefaultVideo}) {
    my $path = $event->Path();
    if ( !opendir(DIR, $path) ) {
      Error("Can't open directory '$path': $!");
      return;
    }
    my @contents = readdir(DIR);
    Debug('Have ' . @contents . ' files in '.$path);
    closedir(DIR);

    my @mp4_files = grep(/^\d+\-video\.(?:\w+\.)?(?:mp4|mkv|webm)$/, @contents);
    if ( @mp4_files ) {
      $$event{DefaultVideo} = $mp4_files[0];
    }
  }
} # end sub fix_DefaultVideo

sub files {
	my $self = shift;

	if ( ! $$self{files} ) {
		if ( ! opendir(DIR, $self->Path() ) ) {
			Error("Can't open directory '$$self{Path}': $!");
			return;
		}
		@{$$self{files}} = readdir(DIR);
		Debug('Have ' . @{$$self{files}} . " files in $$self{Path}");
		closedir(DIR);
	}
	return @{$$self{files}};
}

sub has_capture_jpegs {
	@{$_[0]{capture_jpegs}} = grep(/^\d+\-capture\.jpg$/, $_[0]->files());
	Debug('have ' . @{$_[0]{capture_jpegs}} . ' capture jpegs');
	return @{$_[0]{capture_jpegs}} ? 1 : 0;
}

sub has_analyse_jpegs {
	@{$_[0]{analyse_jpegs}} = grep(/^\d+\-analyse\.jpg$/, $_[0]->files());
	Debug('have ' . @{$_[0]{analyse_jpegs}} . ' analyse jpegs');
	return @{$_[0]{analyse_jpegs}} ? 1 : 0;
}

sub canEdit {
  my $self = shift;
  if ( !$ZoneMinder::user ) {
    # No user loaded... assume running as system
    return 1;
  }
  if ( !$$ZoneMinder::user{MonitorIds} ) {
    # User has no monitor limitations
    return 1;
  }
  if ( $$ZoneMinder::user{Events} eq 'Edit' ) {
    return 1; 
  }
  return 0;
} # end sub canEdit

sub Monitor {
  my $self = shift;
  $$self{Monitor} = shift if @_;
  if ( !$$self{Monitor} ) {
    $$self{Monitor} = new ZoneMinder::Monitor($$self{MonitorId});
  }
  return $$self{Monitor};
}

sub Close {
  my $self = shift;
  my $tag = @_ ? shift : '(r)';
  my $text = @_ ? shift : 'Recovered.';

  my $FrameDataSql = '
SELECT
  max(`TimeStamp`) AS `EndDateTime`,
  unix_timestamp(max(`TimeStamp`)) AS `EndTimeStamp`,
  max(`FrameId`) AS `Frames`,
  count(if(`Score`>0,1,NULL)) AS `AlarmFrames`,
  sum(`Score`) AS `TotScore`,
  max(`Score`) AS `MaxScore`
FROM `Frames` WHERE `EventId`=?';
  my $frame = ZoneMinder::Database::zmDbFetchOne($FrameDataSql, $self->{Id});
  if (!$frame) {
    return 'Unable to retrieve frame data.';
  }
  my $start = $self->Time();
  if (!$start) {
    return 'Unable to determine the start time of the event.';
  }

  # zmc writes Frames rows in batches and updates the event row's Length,
  # Frames and scores with each batch, so either can be ahead of the other when
  # zmc dies. An event killed before its first batch has no Frames rows at all.
  # Take the larger of the two for each.
  my $end_date_time = $frame->{EndDateTime};
  my $length = $end_date_time ? $frame->{EndTimeStamp} - $start : 0;
  if (!$end_date_time or ($self->{Length} // 0) > $length) {
    $length = $self->{Length} // 0;
    $end_date_time = time2str('%Y-%m-%d %H:%M:%S', $start + $length);
  }
  # zmc renames incomplete.* to the final name before it records that in the
  # row, so an event it left open can have a DefaultVideo naming a file that is
  # gone.
  my $default_video = $self->{DefaultVideo};
  $self->fix_DefaultVideo();
  my $frames = List::Util::max($frame->{Frames} // 0, $self->{Frames} // 0);
  my $alarm_frames = List::Util::max($frame->{AlarmFrames} // 0, $self->{AlarmFrames} // 0);
  my $tot_score = List::Util::max($frame->{TotScore} // 0, $self->{TotScore} // 0);
  my $max_score = List::Util::max($frame->{MaxScore} // 0, $self->{MaxScore} // 0);

  my %changes = (
      EndDateTime => $end_date_time,
      Length => $length,
      Frames => $frames,
      AlarmFrames => $alarm_frames,
      TotScore => $tot_score,
      AvgScore => ($alarm_frames ? int($tot_score / $alarm_frames) : 0),
      MaxScore => $max_score,
      Notes => $self->Notes() . ' ' . $text,
    );
  $changes{DefaultVideo} = $self->{DefaultVideo} if ($self->{DefaultVideo} // '') ne ($default_video // '');
  # Like zmc's own close (~Event: Name = IF(Name='New Event', ...)), keep a name
  # the user gave the event; only the placeholder gets the recovered name.
  if (($self->{Name} // 'New Event') eq 'New Event') {
    my $monitor = $self->Monitor();
    my $prefix = ZoneMinder::General::substituteFormat(
        $monitor->EventPrefix(), $monitor->{Name}, undef, $start);
    # Events.Name is 64 characters, so the expanded prefix gives way to the Id and tag
    $prefix = substr($prefix, 0, 64 - length($self->{Id}.$tag));
    $changes{Name} = sprintf('%s%d%s', $prefix, $self->{Id}, $tag);
  }
  return $self->save(\%changes);
} # end sub Close

sub Event_Tags {
  my $self = shift;
  $$self{Event_Tags} = shift if @_;
  if (!$$self{Event_Tags}) {
    $$self{Event_Tags} = [ ZoneMinder::Event_Tag->find(EventId=>$$self{Id}) ];
  }
  return wantarray ? @{$$self{Event_Tags}} : $$self{Event_Tags};
}

sub Tags {
  my $self = shift;
  $$self{Tags} = shift if @_;

  if (!$$self{Tags}) {
    $$self{Tags} = [ map { $_->Tag() } $self->Event_Tags() ];
  }
  return wantarray ? @{$$self{Tags}} : $$self{Tags};
}

sub tags {
  my $self = shift;
  my @tags = map { $_->Name() } $self->Tags();
  return wantarray ? @tags : \@tags;
}

# ==========================================================================
#
# Advisory locks over events (the Events_Lock table)
#
# Used by filters with LockRows set so that two of them do not work on the same
# event at once.  Deliberately not a row lock: acquiring is one autocommitted
# INSERT touching one row of Events_Lock, and nothing is held while the event is
# actually worked on.  Locking the filter's result set with SELECT ... FOR
# UPDATE instead accumulates every lock the batch goes on to take - Events, the
# bucket tables, Event_Summaries, Storage - until it commits, which deadlocks
# two filters against each other and stalls zmc, which cannot open a new event
# on a monitor whose Event_Summaries row is being held.
#
# Because the lock lives in a table rather than in the session, the filter's
# selection query can exclude events other filters hold (see
# ZoneMinder::Filter::Sql), so a filter's LIMIT fills with events it can
# actually work on instead of being used up by events it will skip.
#
# The flip side is that a killed process cannot release what it held, so locks
# expire after ZM_FILTER_LOCK_TIMEOUT.
#
# ==========================================================================

sub lock_owner {
  return ($Config{ZM_SERVER_ID} ? $Config{ZM_SERVER_ID} : 0).'.'.$$;
}

# Returns 1 if we now hold the lock on this event, 0 if another process does.
sub acquire_lock {
  my $self = shift;
  my $timeout = shift;
  $timeout = ($Config{ZM_FILTER_LOCK_TIMEOUT} || 3600) if !defined $timeout;

  # Clear an expired lock first so the INSERT below can take it.  Two separate
  # autocommitted statements on purpose, each touching one row and holding
  # nothing afterwards.  If another process gets in between them, our INSERT
  # IGNORE reports no rows and we leave the event alone - which is the safe
  # direction.
  zmDbDo('DELETE FROM Events_Lock WHERE EventId=? AND ExpiresAt<NOW()', $$self{Id});

  my $rows = zmDbDo(
    'INSERT IGNORE INTO Events_Lock (EventId,LockedBy,LockedAt,ExpiresAt) VALUES (?,?,NOW(),NOW() + INTERVAL ? SECOND)',
    $$self{Id}, lock_owner(), $timeout);

  # DBI reports 0E0 rather than 0 for a statement that affected nothing, and it
  # numifies to 0, so this distinguishes "inserted" from "already locked".
  return (defined $rows and $rows > 0) ? 1 : 0;
}

sub release_lock {
  my $self = shift;
  return zmDbDo('DELETE FROM Events_Lock WHERE EventId=? AND LockedBy=?',
    $$self{Id}, lock_owner());
}

# Drop locks whose holder went away without releasing them, so the table does
# not accumulate rows.  Covered by the ExpiresAt index.
sub reap_expired_locks {
  return zmDbDo('DELETE FROM Events_Lock WHERE ExpiresAt<NOW()');
}

1;
__END__

=head1 NAME

ZoneMinder::Event - Perl Class for events

=head1 SYNOPSIS

use ZoneMinder::Event;

=head1 DESCRIPTION

The Event class has everything you need to deal with events from Perl.

=head1 AUTHOR

Isaac Connor, E<lt>isaac@zoneminder.comE<gt>

=head1 COPYRIGHT AND LICENSE

Copyright (C) 2001-2017  ZoneMinder LLC

Licensed under the GNU General Public License v2 or later; see the COPYING
file distributed with ZoneMinder for the full text.


=cut
