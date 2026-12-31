//
// ZoneMinder Event Class Implementation
// Copyright (C) 2001-2008 Philip Coombes
//
// This program is free software; you can redistribute it and/or
// modify it under the terms of the GNU General Public License
// as published by the Free Software Foundation; either version 2
// of the License, or (at your option) any later version.
//
// This program is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with this program; if not, write to the Free Software
// Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA.
//

#include "zm_event.h"

#include "zm_camera.h"
#include "zm_db.h"
#include "zm_detector.h"
#include "zm_event_tag.h"
#include "zm_frame.h"
#include "zm_logger.h"
#include "zm_monitor.h"
#include "zm_signal.h"
#include "zm_tag.h"
#include "zm_utils.h"
#include "zm_videostore.h"

#include <cstring>
#include <list>
#include <set>
#include <dirent.h>
#include <sys/stat.h>
#include <unistd.h>

const char * Event::frame_type_names[3] = { "Normal", "Bulk", "Alarm" };
#define MAX_DB_FRAMES 100

int Event::pre_alarm_count = 0;

std::string EventNameOnCloseSql(const std::string &prefix, uint64_t id) {
  return stringtf("IF(Name='New Event', CONCAT(LEFT('%s', %d), '%" PRIu64 "'), Name)",
                  zmDbEscapeString(Utf8Sanitize(prefix)).c_str(), EventNamePrefixLength(id), id);
}

std::string EventNotesUpdateSql(const std::string &notes, uint64_t id) {
  return stringtf("UPDATE `Events` SET `Notes` = '%s' WHERE `Id` = %" PRIu64,
                  zmDbEscapeString(Utf8Sanitize(notes)).c_str(), id);
}

Event::PreAlarmData Event::pre_alarm_data[MAX_PRE_ALARM_FRAMES] = {};

Event::Event(
  Monitor *p_monitor,
  packetqueue_iterator *p_packetqueue_it,
  SystemTimePoint p_start_time,
  const std::string &p_cause,
  const StringSetMap &p_noteSetMap,
  SystemTimePoint p_counting_boundary
) :
  id(0),
  monitor(p_monitor),
  storage(nullptr),
  storage_id(0),
  packetqueue_it(p_packetqueue_it),
  start_time(p_start_time),
  end_time(p_start_time),
  cause(p_cause),
  noteSetMap(p_noteSetMap),
  frames(0),
  alarm_frames(0),
  alarm_frame_written(false),
  alarm_image_pending(false),
  tot_score(0),
  max_score(-1),
  max_score_frame_id(0),
  frame_write_failures(0),
  //path(""),
  //snapshit_file(),
  snapshot_file_written(false),
  snapshot_from_analysis(false),
  //alarm_file(""),
  videoStore(nullptr),
  //video_file(""),
  //video_path(""),
  last_db_frame(0),
  have_video_keyframe(false),
  //scheme
  save_jpegs(0),
  counting_boundary(p_counting_boundary),
  terminate_(false) {
  std::string notes;
  createNotes(notes);

  SystemTimePoint now = std::chrono::system_clock::now();

  // Drop whatever the detector accumulated while nothing was recording,
  // otherwise this event's first row reports the loudest moment since the
  // previous event ended instead of its own.
  monitor->TakeAudioPeak();

  packetqueue = monitor->GetPacketQueue();

  if (start_time.time_since_epoch() == Seconds(0)) {
    Warning("Event has zero time, setting to now");
    end_time = start_time = now;
  } else if (start_time > now) {
    char buffer[26];
    char buffer_now[26];
    tm tm_info = {};
    time_t start_time_t = std::chrono::system_clock::to_time_t(start_time);
    time_t now_t = std::chrono::system_clock::to_time_t(now);

    localtime_r(&start_time_t, &tm_info);
    strftime(buffer, 26, "%Y:%m:%d %H:%M:%S", &tm_info);
    localtime_r(&now_t, &tm_info);
    strftime(buffer_now, 26, "%Y:%m:%d %H:%M:%S", &tm_info);

    Error("StartDateTime in the future. Difference: %" PRIi64 " s\nstarttime: %s\nnow: %s",
          static_cast<int64>(std::chrono::duration_cast<Seconds>(now - start_time).count()),
          buffer, buffer_now);
    end_time = start_time = now;
  }

  unsigned int state_id = 0;
  {
    zmDbRow dbrow;
    if (dbrow.fetch("SELECT Id FROM States WHERE IsActive=1")) {
      state_id = atoi(dbrow[0]);
    }
  }

  // Copy it in case opening the mp4 doesn't work we can set it to another value
  save_jpegs = monitor->GetOptSaveJPEGs();
  storage = monitor->getStorage();
  storage_id = storage->Id();
  if (monitor->GetOptVideoWriter() != 0) {
    container = monitor->OutputContainer();
    if (container == "auto" || container == "") {
      container = "mp4";
    }
    video_incomplete_file = "incomplete."+container;
  }

  std::string now_str = SystemTimePointToMysqlString(start_time);

  std::string sql = stringtf(
                      "INSERT INTO `Events` "
                      "( `MonitorId`, `StorageId`, `Name`, `StartDateTime`, `Width`, `Height`, `Cause`, `Notes`, `StateId`, `Orientation`, `Videoed`, `DefaultVideo`, `SaveJPEGs`, `Scheme`, `Latitude`, `Longitude` )"
                      " VALUES "
                      "( %d, %d, 'New Event', '%s', %u, %u, '%s', '%s', %d, %d, %d, '%s', %d, '%s', '%f', '%f' )",
                      monitor->Id(),
                      storage->Id(),
                      now_str.c_str(),
                      monitor->Width(),
                      monitor->Height(),
                      // Both come from outside the daemon: zone names (Monitors=Edit in the
                      // web UI) and the external trigger's cause and text. refs GHSA-hc5x-7jfw-r692
                      // A trigger can cut either one in the middle of a UTF-8 character, and
                      // MySQL refuses the insert, which the loop below would retry forever.
                      zmDbEscapeString(Utf8Sanitize(cause)).c_str(),
                      zmDbEscapeString(Utf8Sanitize(notes)).c_str(),
                      state_id,
                      monitor->getOrientation(),
                      0,
                      "",  // DefaultVideo: populated after videoStore opens (codec known)
                      save_jpegs,
                      storage->SchemeString().c_str(),
                      monitor->Latitude(),
                      monitor->Longitude()
                    );
  // zmDbDoInsert returns 0 on a failure it will not retry itself. Recording
  // matters more than the row, so after a few tries record under a time-based
  // id and leave the row to zmrecover.pl, which gives it a normal id. Shutting
  // down leaves no time to retry, but the frames still need an id to go under.
  int insert_attempts = 0;
  do {
    id = zmDbDoInsert(sql);
    if (id) break;
    if (++insert_attempts >= 3 or zm_terminate) {
      id = EventFallbackId(std::chrono::duration_cast<std::chrono::milliseconds>(
            std::chrono::system_clock::now().time_since_epoch()).count(), monitor->Id());
      Error("Unable to insert event for monitor %u after %d attempts, recording it as event %" PRIu64
          " without a database row. Run zmrecover.pl to add it.", monitor->Id(), insert_attempts, id);
      break;
    }
    sleep(1);
  } while (true);

  /* None of these are crucial, and are simple when done as individual transactions */
  sql = stringtf("INSERT INTO `Events_Hour` (EventId,MonitorId,StartDateTime,DiskSpace)"
      " VALUES (%" PRIu64 ",%u,'%s',NULL)",
      id, monitor->Id(), now_str.c_str());
  dbQueue.push(std::move(sql));
  sql = stringtf("INSERT INTO `Events_Day` (EventId,MonitorId,StartDateTime,DiskSpace)"
      " VALUES (%" PRIu64 ",%u,'%s',NULL)",
      id, monitor->Id(), now_str.c_str());
  dbQueue.push(std::move(sql));
  sql = stringtf("INSERT INTO `Events_Week` (EventId,MonitorId,StartDateTime,DiskSpace)"
      " VALUES (%" PRIu64 ",%u,'%s',NULL)",
      id, monitor->Id(), now_str.c_str());
  dbQueue.push(std::move(sql));
  sql = stringtf("INSERT INTO `Events_Month` (EventId,MonitorId,StartDateTime,DiskSpace)"
      " VALUES (%" PRIu64 ",%u,'%s',NULL)",
      id, monitor->Id(), now_str.c_str());
  dbQueue.push(std::move(sql));
  /*
  sql = stringtf("INSERT INTO `Events_Year` (EventId,MonitorId,StartDateTime,DiskSpace)"
      " VALUES (%" PRIu64 ",%u,'%s',NULL)",
      id, monitor->Id(), now_str.c_str());
  dbQueue.push(std::move(sql));
  */
  sql = stringtf("INSERT INTO Event_Summaries "
      "(MonitorId,HourEvents,DayEvents,WeekEvents,MonthEvents,TotalEvents)"
      " VALUES (%u,1,1,1,1,1) ON DUPLICATE KEY UPDATE"
      " HourEvents = COALESCE(HourEvents,0)+1,"
      " DayEvents = COALESCE(DayEvents,0)+1,"
      " WeekEvents = COALESCE(WeekEvents,0)+1,"
      " MonthEvents = COALESCE(MonthEvents,0)+1,"
      " TotalEvents = COALESCE(TotalEvents,0)+1",
      monitor->Id());
  dbQueue.push(std::move(sql));

  thread_ = std::thread(&Event::Run, this);
  if (monitor->CPUAffinity()) PinToCaptureCpuSet(thread_);
}

Event::~Event() {
  Debug(1, "~Event %" PRIu64 ": calling Stop", id);
  Stop();

  if (thread_.joinable()) {
    Debug(1, "~Event %" PRIu64 ": joining Run thread", id);
    thread_.join();
    Debug(1, "~Event %" PRIu64 ": Run thread joined", id);
  }
  Debug(1, "~Event %" PRIu64 ": freeing packetqueue iterator", id);
  packetqueue->free_it(packetqueue_it);

  /* Close the video file */
  // We close the videowriter first, because if we finish the event, we might try to view the file, but we aren't done writing it yet.
  bool video_file_linked = false;  // set when the final file is hard-linked from incomplete.*
  if (videoStore != nullptr) {
    // Flush the trailer + record the final fragment before writing the m3u8.
    // finalize() must run before writeM3U8 so the manifest contains every
    // fragment (including the one no later keyframe was around to close).
    videoStore->finalize();

    std::string m3u8_path = path + "/index.m3u8";
    std::string video_url_tmp = "index.php?view=view_video&eid=" + std::to_string(id)
      + "&file=" + video_incomplete_file;
    videoStore->writeM3U8(m3u8_path, video_url_tmp, true);

    Debug(1, "~Event %" PRIu64 ": deleting video store", id);
    delete videoStore;
    videoStore = nullptr;
    // Hard-link rather than rename so the file is reachable under BOTH the
    // incomplete.* and final <Id>-video.* names for the whole window in which
    // the DB still advertises the old DefaultVideo. The DefaultVideo=final
    // update is written synchronously below, and the incomplete name is only
    // unlinked once that update has committed, so a reader of the briefly-stale
    // row (e.g. EventEndCommand analysis) always finds a file instead of racing
    // the rename.
    if (link(video_incomplete_path.c_str(), video_path.c_str()) == 0) {
      video_file_linked = true;
    } else if (ErrnoMeansNoHardLinkSupport(errno)) {
      // exFAT and friends are perfectly writable but have no hard links at all,
      // so fall back to a plain rename. The event then gets its normal final
      // name instead of keeping incomplete.* forever, and this is a supported
      // configuration rather than an error worth logging as one.
      //
      // The cost is the dual-name window described above: between this rename
      // and the DefaultVideo update below, a reader of the still-stale row
      // looks for incomplete.* and will not find it. On a filesystem without
      // hard links there is no way to have the file under both names at once,
      // and a brief window beats every event on the system being named as
      // though it never finished recording.
      const int link_errno = errno;
      if (rename(video_incomplete_path.c_str(), video_path.c_str()) == 0) {
        // Reports the errno rather than asserting the cause: on Linux EPERM
        // usually means something other than a filesystem without hard links.
        Debug(1, "Renamed %s to %s, link was refused: %s",
              video_incomplete_path.c_str(), video_path.c_str(), strerror(link_errno));
      } else {
        Error("Failed renaming %s to %s, reason: %s",
              video_incomplete_path.c_str(), video_path.c_str(), strerror(errno));
        video_file = video_incomplete_file;
      }
    } else {
      Error("Failed linking %s to %s, reason: %s", video_incomplete_path.c_str(), video_path.c_str(), strerror(errno));
      video_file = video_incomplete_file;
    }
    // Rewrite final VOD m3u8 with the renamed video filename
    // Read the m3u8 and replace the incomplete filename with the final one
    {
      FILE *fp = fopen(m3u8_path.c_str(), "r");
      if (fp) {
        std::string content;
        char buf[4096];
        while (fgets(buf, sizeof(buf), fp)) content += buf;
        fclose(fp);

        // Replace incomplete filename with final filename in URLs. Guard
        // against the link-failure fallback where video_file ==
        // video_incomplete_file, which would otherwise re-match its own
        // replacement forever.
        if (video_file != video_incomplete_file) {
          std::string rewritten;
          rewritten.reserve(content.size());
          size_t offset = 0, pos;
          while ((pos = content.find(video_incomplete_file, offset)) != std::string::npos) {
            rewritten.append(content, offset, pos - offset).append(video_file);
            offset = pos + video_incomplete_file.size();
          }
          rewritten.append(content, offset, std::string::npos).swap(content);
        }
        fp = fopen(m3u8_path.c_str(), "w");
        if (fp) {
          fputs(content.c_str(), fp);
          fclose(fp);
        }
      }
    }
  }

  // endtime is set in AddFrame, so SHOULD be set to the value of the last frame timestamp.
  if (end_time.load().time_since_epoch() == Seconds(0)) {
    Warning("Empty endtime for event. Should not happen. Setting to now.");
    end_time = std::chrono::system_clock::now();
  }

  FPSeconds delta_time = end_time.load() - start_time;
  Debug(2, "start_time: %.2f end_time: %.2f",
        std::chrono::duration_cast<FPSeconds>(start_time.time_since_epoch()).count(),
        std::chrono::duration_cast<FPSeconds>(end_time.load().time_since_epoch()).count());

  if (frame_data.size()) WriteDbFrames();

  uint64_t video_size = 0;
  DIR *video_dir;
  if ((video_dir = opendir(path.c_str())) != NULL) {
    struct dirent *dir_entry;
    // The final video is hard-linked under both incomplete.* and <Id>-video.*
    // until the DB update commits, so count each inode at most once to avoid
    // double-counting the video toward DiskSpace.
    std::set<ino_t> counted_inodes;
    while ((dir_entry = readdir(video_dir)) != NULL) {
      struct stat vf_stat;
      if (stat((path + "/" + dir_entry->d_name).c_str(), &vf_stat) == 0 &&
          S_ISREG(vf_stat.st_mode) &&
          counted_inodes.insert(vf_stat.st_ino).second)
        video_size += vf_stat.st_size;
    }
    closedir(video_dir);
  }

  // Write the finalized row synchronously. ~Event runs in the monitor's
  // close_event_thread, so this does not block the analysis thread, and the
  // EventEndCommand (e.g. external AI analysis) is only forked after this
  // returns -- so it always reads the committed DefaultVideo=final.
  // Conditionally update Name only if it hasn't been changed by the user during recording.
  std::string sql = stringtf(
      "UPDATE Events SET"
      " Name = %s,"
      " EndDateTime = from_unixtime(%jd), Length = %.2f, Frames = %d,"
      " AlarmFrames = %d, TotScore = %d, AvgScore = %d, MaxScore = %d,"
      " MaxScoreFrameId=%d, DefaultVideo='%s', DiskSpace=%" PRIu64
      " WHERE Id = %" PRIu64,
      EventNameOnCloseSql(monitor->Substitute(monitor->EventPrefix(), start_time), id).c_str(),
      static_cast<intmax_t>(std::chrono::system_clock::to_time_t(end_time.load())),
      delta_time.count(),
      frames.load(), alarm_frames.load(),
      tot_score, static_cast<uint32>(alarm_frames ? (tot_score / alarm_frames) : 0),
      EventMaxScoreForDb(max_score), max_score_frame_id,
      video_file.c_str(), // defaults to ""
      video_size,
      id);
  bool closed_in_db = zmDbDoUpdate(sql) > 0;

  if (video_file_linked && closed_in_db) {
    // Now that DefaultVideo=final is committed, remove the incomplete.* hard
    // link. A reader of the row before this point resolved the file under
    // either name; after it, only the final name remains.
    if (unlink(video_incomplete_path.c_str()) != 0)
      Warning("Failed unlinking %s: %s", video_incomplete_path.c_str(), strerror(errno));
  } else if (video_file_linked) {
    Error("Event %" PRIu64 " row was not updated, keeping %s", id, video_incomplete_path.c_str());
  }

  if (storage_id) {
    sql = stringtf("UPDATE Storage SET DiskSpace = COALESCE(DiskSpace,0) + %" PRIu64 " WHERE Id=%u", video_size, storage_id);
    dbQueue.push(std::move(sql));
  }

  if (frame_write_failures > 1) {
    Warning("%d frame images could not be written for event %" PRIu64, frame_write_failures, id);
  }
  Debug(1, "~Event %" PRIu64 ": complete", id);
}  // Event::~Event()

std::string Event::BuildNotes(const StringSetMap &note_set_map) {
  std::string notes;
  for (StringSetMap::const_iterator mapIter = note_set_map.begin(); mapIter != note_set_map.end(); ++mapIter) {
    if (!notes.empty())
      notes += "; ";
    notes += mapIter->first;
    notes += ": ";
    const StringSet &stringSet = mapIter->second;
    for (StringSet::const_iterator setIter = stringSet.begin(); setIter != stringSet.end(); ++setIter) {
      if (setIter != stringSet.begin())
        notes += ", ";
      notes += *setIter;
    }
  }
  return notes;
}

void Event::createNotes(std::string &notes) {
  notes = BuildNotes(noteSetMap);
}  // void Event::createNotes(std::string &notes)

void Event::addNote(const char *cause, const std::string &note) {
  if (!noteSetMap[cause].insert(note).second)
    return;
  std::string notes;
  createNotes(notes);
  dbQueue.push(EventNotesUpdateSql(notes, id));
}

bool Event::WriteFrameImage(Image *image, SystemTimePoint timestamp, const char *event_file, bool alarm_frame) const {
  int thisquality =
    (alarm_frame && (config.jpeg_alarm_file_quality > config.jpeg_file_quality)) ?
    config.jpeg_alarm_file_quality : 0;   // quality to use, zero is default

  SystemTimePoint jpeg_timestamp = monitor->Exif() ? timestamp : SystemTimePoint();

  if (!config.timestamp_on_capture) {
    // stash the image we plan to use in another pointer regardless if timestamped.
    // exif is only timestamp at present this switches on or off for write
    Image ts_image(*image);
    monitor->TimestampImage(&ts_image, timestamp);
    return ts_image.WriteJpeg(event_file, thisquality, jpeg_timestamp);
  }
  return image->WriteJpeg(event_file, thisquality, jpeg_timestamp);
}

bool Event::WritePacket(const std::shared_ptr<ZMPacket>packet) {
  if (videoStore->writePacket(packet) < 0)
    return false;
  return true;
}  // bool Event::WritePacket

void Event::updateNotes(const StringSetMap &newNoteSetMap) {
  bool update = false;

  //Info( "Checking notes, %d <> %d", noteSetMap.size(), newNoteSetMap.size() );
  if (newNoteSetMap.size() > 0) {
    if (noteSetMap.size() == 0) {
      noteSetMap = newNoteSetMap;
      update = true;
    } else {
      for (StringSetMap::const_iterator newNoteSetMapIter = newNoteSetMap.begin();
           newNoteSetMapIter != newNoteSetMap.end();
           ++newNoteSetMapIter) {
        const std::string &newNoteGroup = newNoteSetMapIter->first;
        const StringSet &newNoteSet = newNoteSetMapIter->second;
        //Info( "Got %d new strings", newNoteSet.size() );
        if (newNoteSet.size() > 0) {
          StringSetMap::iterator noteSetMapIter = noteSetMap.find(newNoteGroup);
          if (noteSetMapIter == noteSetMap.end()) {
            //Debug(3, "Can't find note group %s, copying %d strings", newNoteGroup.c_str(), newNoteSet.size());
            noteSetMap.insert(StringSetMap::value_type(newNoteGroup, newNoteSet));
            update = true;
          } else {
            StringSet &noteSet = noteSetMapIter->second;
            //Debug(3, "Found note group %s, got %d strings", newNoteGroup.c_str(), newNoteSet.size());
            for (StringSet::const_iterator newNoteSetIter = newNoteSet.begin();
                 newNoteSetIter != newNoteSet.end();
                 ++newNoteSetIter) {
              const std::string &newNote = *newNoteSetIter;
              StringSet::iterator noteSetIter = noteSet.find(newNote);
              if (noteSetIter == noteSet.end()) {
                noteSet.insert(newNote);
                update = true;
              }
            } // end for
          } // end if ( noteSetMap.size() == 0
        } // end if newNoteSetupMap.size() > 0
      } // end foreach newNoteSetMap
    } // end if have old notes
  } // end if have new notes

  if (update) {
    std::string notes;
    createNotes(notes);

    Debug(2, "Updating notes for event %" PRIu64 ", '%s'", id, notes.c_str());

    dbQueue.push(EventNotesUpdateSql(notes, id));
  }  // end if update
}  // void Event::updateNotes(const StringSetMap &newNoteSetMap)

// Link the tag called name to this event, creating the tag when it is new. Each
// name is linked once per event.
void Event::AddTag(const std::string &name, SystemTimePoint assigned_on) {
  const std::string tag_name = Utf8Truncate(name, 64);  // Tags.Name is 64 characters
  if (tag_name.empty()) return;
  {
    // Each name is tried once per event, so one that can't be saved is not
    // retried on every frame. The lock is not held over the database work.
    std::lock_guard<std::mutex> lck(tags_mutex_);
    if (!tags.insert(tag_name).second) return;
  }

  std::unique_ptr<Tag> tag(Tag::find(tag_name));
  if (!tag) {
    tag = std::make_unique<Tag>();
    tag->Name(tag_name);
    if (!tag->save()) {
      Error("Unable to create tag %s for event %" PRIu64, tag_name.c_str(), id);
      return;
    }
    Debug(1, "Created new Tag %s", tag_name.c_str());
  }
  Event_Tag(tag->Id(), id, assigned_on).save();
  Debug(1, "Tagged event %" PRIu64 " with %s", id, tag_name.c_str());
}

void Event::AddPacket_(const std::shared_ptr<ZMPacket>packet) {
  // Ask the videostore rather than the monitor: when the monitor wanted ENCODE
  // but no encoder would open, it has fallen back to copying packets, and those
  // still have to start on a keyframe like any other passthrough recording.
  const bool encoding = videoStore ? videoStore->Encoding()
                                   : (monitor->GetOptVideoWriter() == Monitor::ENCODE);
  have_video_keyframe = have_video_keyframe ||
                        ( ( packet->codec_type == AVMEDIA_TYPE_VIDEO ) &&
                          ( packet->keyframe || encoding ) );
  Debug(2, "have_video_keyframe %d codec_type %d == video? %d packet keyframe %d",
        have_video_keyframe, packet->codec_type, (packet->codec_type == AVMEDIA_TYPE_VIDEO), packet->keyframe);
  ZM_DUMP_PACKET(packet->packet, "Adding to event");

  if (videoStore) {
    if (have_video_keyframe) {
      size_t frags_before = videoStore->fragments().size();
      videoStore->writePacket(packet);
      // Update m3u8 whenever a new fragment is completed (live HLS)
      if (videoStore->fragments().size() > frags_before) {
        std::string m3u8_path = path + "/index.m3u8";
        std::string video_url = "index.php?view=view_video&eid=" + std::to_string(id)
          + "&file=" + video_incomplete_file;
        videoStore->writeM3U8(m3u8_path, video_url, false);
      }
    } else {
      Debug(2, "No video keyframe yet, not writing");
    }
    //FIXME if it fails, we should write a jpeg
  }

  if ((packet->codec_type == AVMEDIA_TYPE_VIDEO) or packet->image) {
    AddFrame(packet);
  }
#if ZM_HAS_NLOHMANN_JSON
  if (!packet->detections.empty()) {
    std::string sql = stringtf("INSERT INTO Event_Data (EventId,MonitorId,FrameId,Timestamp,Data) VALUES (%" PRId64 ", %d, %d, NOW(), '%s')", id, monitor->Id(), frames.load(), zmDbEscapeString(packet->detections.dump()).c_str());
    dbQueue.push(std::move(sql));

    // Link the event once to each detected class. DetectionLabels pulls the
    // distinct class names out of the stored document and skips malformed
    // entries, which an inference backend can emit; AddTag then dedups and
    // creates the tag as needed.
    for (const std::string &label : zm::ai::DetectionLabels(packet->detections)) {
      AddTag(label, packet->timestamp);
    }
  } else {
    Debug(3, "Detections is empty.");
  } // end if detections
#endif

  end_time = packet->timestamp;
} // end void Event::AddPacket_(const std::shared_ptr<ZMPacket>packet) {

void Event::WriteDbFrames() {
  std::string frame_insert_sql = "INSERT INTO `Frames` (`EventId`, `FrameId`, `Type`, `TimeStamp`, `Delta`, `Score`, `AudioLevel`) VALUES ";
  std::string stats_insert_sql = "INSERT INTO `Stats` (`EventId`, `FrameId`, `MonitorId`, `ZoneId`, "
                                 "`PixelDiff`, `AlarmPixels`, `FilterPixels`, `BlobPixels`,"
                                 "`Blobs`,`MinBlobSize`, `MaxBlobSize`, "
                                 "`MinX`, `MinY`, `MaxX`, `MaxY`,`Score`) VALUES ";

  Debug(1, "Inserting %zu frames", frame_data.size());
  while (frame_data.size()) {
    Frame *frame = frame_data.front();
    frame_data.pop();
    frame_insert_sql += stringtf("\n( %" PRIu64 ", %d, '%s', from_unixtime( %jd ), %.2f, %d, %d ),",
                                 id, frame->frame_id,
                                 frame_type_names[frame->type],
                                 static_cast<intmax_t>(std::chrono::system_clock::to_time_t(frame->timestamp)),
                                 std::chrono::duration_cast<FPSeconds>(frame->delta).count(),
                                 frame->score,
                                 frame->audio_level);
    if (config.record_event_stats and frame->zone_stats.size()) {
      for (ZoneStats &stats : frame->zone_stats) {
        stats_insert_sql += stringtf("\n(%" PRIu64 ",%d,%u,%d,%d,%d,%d,%d,%d,%d,%d,%d,%d,%d,%d,%u),",
                                     id, frame->frame_id,
                                     monitor->Id(),
                                     stats.zone_id_,
                                     stats.pixel_diff_,
                                     stats.alarm_pixels_,
                                     stats.alarm_filter_pixels_,
                                     stats.alarm_blob_pixels_,
                                     stats.alarm_blobs_,
                                     stats.min_blob_size_,
                                     stats.max_blob_size_,
                                     stats.alarm_box_.Lo().x_,
                                     stats.alarm_box_.Lo().y_,
                                     stats.alarm_box_.Hi().x_,
                                     stats.alarm_box_.Hi().y_,
                                     stats.score_);
      }  // end foreach zone stats
    }  // end if recording stats
    delete frame;
  }  // end while frames
  // The -1 is for the extra , added for values above
  frame_insert_sql.erase(frame_insert_sql.size()-1);
  dbQueue.push(std::move(frame_insert_sql));
  if (stats_insert_sql.size() > 208) {
    // The -1 is for the extra , added for values above
    stats_insert_sql.erase(stats_insert_sql.size()-1);
    dbQueue.push(std::move(stats_insert_sql));
  }
}  // end void Event::WriteDbFrames()

void Event::AddFrame(const std::shared_ptr<ZMPacket>&packet) {
  if (packet->timestamp.time_since_epoch() == Seconds(0)) {
    Warning("Not adding new frame, zero timestamp");
    return;
  }

  frames++;
  Monitor::State monitor_state = monitor->GetState();
  const bool counted = EventCountsFrameStats(packet->timestamp, counting_boundary);
  int score = counted ? packet->score : 0;

  bool write_to_db = false;
  FrameType frame_type = ( ( score > 0 ) ? ALARM : (
                             (
                               ( monitor_state == Monitor::IDLE )
                               and
                               ( config.bulk_frame_interval > 1 )
                               and
                               ( ! (frames % config.bulk_frame_interval) )
                             ) ? BULK : NORMAL
                           ) );

  if (frame_type == ALARM) alarm_frames++;

  Debug(1, "Have frame type %s from score(%d) state %d frames %d bulk frame interval %d and mod%d",
        frame_type_names[frame_type], score, monitor_state, frames.load(), config.bulk_frame_interval,
        (config.bulk_frame_interval ? frames.load() % config.bulk_frame_interval : 0));

  if (score < 0) score = 0;
  tot_score += score;

  auto note_frame_write_failure = [&](const std::string &message) {
    if (frame_write_failures == 0)
      Error("%s", message.c_str());
    frame_write_failures++;
  };

  if (packet->image) {

    if (save_jpegs & 1) {
      std::string event_file = stringtf(staticConfig.capture_file_format.c_str(), path.c_str(), frames.load());
      Debug(1, "Writing capture frame %d to %s", frames.load(), event_file.c_str());
      if (!WriteFrameImage(packet->image, packet->timestamp, event_file.c_str())) {
        note_frame_write_failure(stringtf("Failed to write frame image at %s", event_file.c_str()));
      }
    }  // end if save_jpegs

    Debug(1, "frames %d, score %d max_score %d", frames.load(), score, max_score);
    // If this is the first frame, we should add a thumbnail to the event directory
    if ((frames == 1) || (score > max_score) || (!snapshot_file_written)) {
      write_to_db = true; // web ui might show this as thumbnail, so db needs to know about it.
      Debug(1, "Writing snapshot to %s", snapshot_file.c_str());
      WriteFrameImage(packet->image, packet->timestamp, snapshot_file.c_str());
      snapshot_file_written = true;
    } else {
      Debug(1, "Not Writing snapshot because frames %d score %d > max %d", frames.load(), score, max_score);
    }

    // We are writing an Alarm frame, or the first frame with a picture after
    // an alarm frame that had none
    if (frame_type == ALARM or alarm_image_pending) {
      // The first frame with a score will be the frame that alarmed the event
      if (!alarm_frame_written) {
        write_to_db = true; // OD processing will need it, so the db needs to know about it
        alarm_frame_written = true;
        alarm_image_pending = false;
        Debug(1, "Writing alarm image to %s", alarm_file.c_str());
        if (!WriteFrameImage(packet->image, packet->timestamp, alarm_file.c_str())) {
          note_frame_write_failure(stringtf("Failed to write alarm frame image to %s", alarm_file.c_str()));
        }
      } else {
        Debug(3, "Not Writing alarm image because alarm frame already written");
      }
    } // end if is an alarm frame
  } else {
    Debug(1, "No image");
    // Motion found on the secondary stream while the main stream is only
    // decoded at keyframes: this frame has no full picture, only the
    // analysis image. Write snapshot.jpg and alarm.jpg from that for now; the
    // next frame with a picture replaces them.
    if (packet->analysis_image and !snapshot_file_written and !snapshot_from_analysis) {
      snapshot_from_analysis = true;
      Debug(1, "Writing analysis image as the snapshot to %s", snapshot_file.c_str());
      if (!WriteFrameImage(packet->analysis_image, packet->timestamp, snapshot_file.c_str(), true)) {
        note_frame_write_failure(stringtf("Failed to write snapshot image to %s", snapshot_file.c_str()));
      }
    }
    if (frame_type == ALARM and packet->analysis_image and !alarm_frame_written
        and !alarm_image_pending) {
      alarm_image_pending = true;
      write_to_db = true;
      Debug(1, "Writing analysis image as the alarm image to %s", alarm_file.c_str());
      if (!WriteFrameImage(packet->analysis_image, packet->timestamp, alarm_file.c_str(), true)) {
        note_frame_write_failure(stringtf("Failed to write alarm frame image to %s", alarm_file.c_str()));
      }
    }
  }  // end if has image

  // Analysis images come from the frame motion was detected on, which with
  // Analysis Source = Secondary is not the main frame, so they do not depend
  // on packet->image.
  if (save_jpegs & 2) {
    if (packet->analysis_image) {
      std::string event_file = stringtf(staticConfig.analyse_file_format.c_str(), path.c_str(), frames.load());
      Debug(1, "Writing analysis frame %d to %s", frames.load(), event_file.c_str());
      if (!WriteFrameImage(packet->analysis_image, packet->timestamp, event_file.c_str(), true)) {
        note_frame_write_failure(stringtf("Failed to write analysis frame image to %s", event_file.c_str()));
      }
    } else if (packet->image) {
      Debug(1, "Wanted to save analysis frame, but packet has no analysis_image");
    }
  }  // end if has analysis images turned on

  bool db_frame = ( frame_type == BULK )
                  or ( frame_type == ALARM )
                  or ( frames == 1 )
                  or ( score > max_score )
                  or ( monitor_state == Monitor::ALERT )
                  or ( monitor_state == Monitor::ALARM )
                  or ( monitor_state == Monitor::PREALARM );

  if (counted and score > max_score) {
    max_score = score;
    max_score_frame_id = frames;
  }

  if (db_frame) {
    Microseconds delta_time = std::chrono::duration_cast<Microseconds>(packet->timestamp - start_time);
    Debug(1, "Frame delta is %.2f s - %.2f s = %.2f s, score %u zone_stats.size %zu",
          FPSeconds(packet->timestamp.time_since_epoch()).count(),
          FPSeconds(start_time.time_since_epoch()).count(),
          FPSeconds(delta_time).count(),
          score,
          packet->zone_stats.size());

    // Taken here rather than per analysed frame: rows are written well below
    // the capture rate, so this is the peak over the interval the row actually
    // represents. Reading it clears it for the next row.
    const int audio_level = monitor->TakeAudioPeak();

    // The idea is to write out 1/sec
    frame_data.push(new Frame(id, frames, frame_type, packet->timestamp, delta_time, score, audio_level, packet->zone_stats));
    double fps = monitor->get_capture_fps();
    if (write_to_db
        or
        (frame_data.size() >= MAX_DB_FRAMES)
        or
        (frame_type == BULK)
        or
        (fps and (frame_data.size() > 5*fps))) {
      Debug(1, "Adding %zu frames to DB because write_to_db:%d or frames > analysis fps %f or BULK(%d)",
            frame_data.size(), write_to_db, fps, (frame_type == BULK));
      WriteDbFrames();
      last_db_frame = frames;

      std::string sql = stringtf(
                          "UPDATE Events SET Length=%.2f, Frames=%d, AlarmFrames=%d, TotScore=%d, AvgScore=%d, MaxScore=%d, MaxScoreFrameId=%d WHERE Id=%" PRIu64,
                          FPSeconds(delta_time).count(),
                          frames.load(),
                          alarm_frames.load(),
                          tot_score,
                          static_cast<uint32>(alarm_frames ? (tot_score / alarm_frames) : 0),
                          EventMaxScoreForDb(max_score),
                          max_score_frame_id,
                          id);
      dbQueue.push(std::move(sql));
    } else {
      Debug(1, "Not Adding %zu frames to DB because write_to_db:%d or frames > analysis fps %f or BULK",
            frame_data.size(), write_to_db, fps);
    }  // end if frame_type == BULK
  }  // end if db_frame
}  // void Event::AddFrame(const std::shared_ptr<ZMPacket>&packet)

bool Event::SetPath(Storage *storage) {
  scheme = storage->Scheme();

  path = stringtf("%s/%d", storage->Path(), monitor->Id());
  // Try to make the Monitor Dir.  Normally this would exist, but in odd cases might not.
  if (mkdir(path.c_str(), 0755) and (errno != EEXIST)) {
    Error("Can't mkdir %s: %s", path.c_str(), strerror(errno));
    return false;
  }

  time_t start_time_t = std::chrono::system_clock::to_time_t(start_time);

  tm stime = {};
  localtime_r(&start_time_t, &stime);
  if (scheme == Storage::DEEP) {
    int dt_parts[6];
    dt_parts[0] = stime.tm_year-100;
    dt_parts[1] = stime.tm_mon+1;
    dt_parts[2] = stime.tm_mday;
    dt_parts[3] = stime.tm_hour;
    dt_parts[4] = stime.tm_min;
    dt_parts[5] = stime.tm_sec;

    for (unsigned int i = 0; i < sizeof(dt_parts)/sizeof(*dt_parts); i++) {
      path += stringtf("/%02d", dt_parts[i]);

      if (mkdir(path.c_str(), 0755) and (errno != EEXIST)) {
        Error("Can't mkdir %s: %s", path.c_str(), strerror(errno));
        return false;
      }
    }

    if (!CreateIdMarker(scheme, path, id))
      return false;
  } else if (scheme == Storage::MEDIUM) {
    path += stringtf("/%04d-%02d-%02d",
                     stime.tm_year+1900, stime.tm_mon+1, stime.tm_mday
                    );
    if (mkdir(path.c_str(), 0755) and (errno != EEXIST)) {
      Error("Can't mkdir %s: %s", path.c_str(), strerror(errno));
      return false;
    }
    path += stringtf("/%" PRIu64, id);
    if (mkdir(path.c_str(), 0755) and (errno != EEXIST)) {
      Error("Can't mkdir %s: %s", path.c_str(), strerror(errno));
      return false;
    }
  } else {
    path += stringtf("/%" PRIu64, id);
    if (mkdir(path.c_str(), 0755) and (errno != EEXIST)) {
      Error("Can't mkdir %s: %s", path.c_str(), strerror(errno));
      return false;
    }

    if (!CreateIdMarker(scheme, path, id))
      return false;
  }  // deep storage or not
  return true;
}  // end bool Event::SetPath

// Deep: a .<id> symlink in the day directory pointing at the event's time directory.
// Shallow: an empty .<id> file in the event directory.
bool Event::CreateIdMarker(Storage::Schemes scheme, const std::string &event_path, uint64_t id) {
  if (scheme == Storage::DEEP) {
    // event_path ends in YY/MM/DD/hh/mm/ss
    size_t pos = event_path.size();
    for (int i = 0; i < 3 && pos != std::string::npos; i++)
      pos = (pos == 0) ? std::string::npos : event_path.rfind('/', pos - 1);
    if (pos == std::string::npos) {
      Error("Can't find day directory in %s", event_path.c_str());
      return false;
    }
    std::string time_path = event_path.substr(pos + 1);
    std::string id_file = stringtf("%s/.%" PRIu64, event_path.substr(0, pos).c_str(), id);
    if (symlink(time_path.c_str(), id_file.c_str()) < 0) {
      Error("Can't symlink %s -> %s: %s", id_file.c_str(), time_path.c_str(), strerror(errno));
      return false;
    }
  } else if (scheme == Storage::SHALLOW) {
    std::string id_file = stringtf("%s/.%" PRIu64, event_path.c_str(), id);
    if ( FILE *id_fp = fopen(id_file.c_str(), "w") ) {
      fclose(id_fp);
    } else {
      Error("Can't fopen %s: %s", id_file.c_str(), strerror(errno));
      return false;
    }
  }
  return true;
}

void Event::Run() {
  Debug(1, "Event::Run %" PRIu64 ": starting setup", id);
  Storage *storage = monitor->getStorage();
  if (!SetPath(storage)) {
    // Try another
    Warning("Failed creating event dir at %s", storage->Path());

    std::string sql = stringtf("SELECT `Id` FROM `Storage` WHERE `Enabled` AND `Id` != %u", storage->Id());
    if (monitor->ServerId())
      sql += stringtf(" AND ServerId=%u", monitor->ServerId());

    storage = nullptr;

    MYSQL_RES *result = zmDbFetch(sql);
    if (result) {
       while(MYSQL_ROW dbrow = mysql_fetch_row(result)) {
        storage = new Storage(atoi(dbrow[0]));
        if (SetPath(storage))
          break;
        delete storage;
        storage = nullptr;
      }  // end foreach row of Storage
      mysql_free_result(result);
      result = nullptr;
    }
    if (!storage) {
      Info("No valid local storage area found.  Trying all other areas.");
      // Try remote
      sql = "SELECT `Id` FROM `Storage` WHERE `Enabled` AND (ServerId IS NULL";
      if (monitor->ServerId())
        sql += stringtf(" OR ServerId != %u", monitor->ServerId());
      sql += ")";

      result = zmDbFetch(sql);
      if (result) {
        while (MYSQL_ROW dbrow = mysql_fetch_row(result)) {
          storage = new Storage(atoi(dbrow[0]));
          if (SetPath(storage))
            break;
          delete storage;
          storage = nullptr;
        }  // end foreach row of Storage
        mysql_free_result(result);
        result = nullptr;
      }
    }
    if (!storage) {
      // Last resort: keep the monitor's own area (the built-in default path when no Storage rows exist).
      // Events.StorageId already holds that area's Id from the insert, so the row stays consistent with the files.
      storage = monitor->getStorage();
      Error("Failed to find a storage area to save events, event %" PRIu64 " will use %s which could not be written", id, storage->Path());
      SetPath(storage);
    } else {
      sql = stringtf("UPDATE Events SET StorageId = '%d', Scheme = '%s' WHERE Id=%" PRIu64, storage->Id(), storage->SchemeString().c_str(), id);
      zmDbDo(sql);
      storage_id = storage->Id();
    }
  }  // end if ! setPath(Storage)
  Debug(1, "Using storage area at %s", path.c_str());

  snapshot_file = path + "/snapshot.jpg";
  alarm_file = path + "/alarm.jpg";

  video_incomplete_path = path + "/" + video_incomplete_file;

  if (monitor->GetOptVideoWriter() != 0) {
    /* Save as video */
    videoStore = new VideoStore(
      video_incomplete_path.c_str(),
      container.c_str(),
      monitor->GetVideoStream(),
      monitor->GetVideoCodecContext(),
      ( monitor->RecordAudio() ? monitor->GetAudioStream() : nullptr ),
      monitor );

    if (!videoStore->open()) {
      Warning("Failed to open videostore, turning on jpegs");
      delete videoStore;
      videoStore = nullptr;
      if (!(save_jpegs & 1)) {
        save_jpegs |= 1; // Turn on jpeg storage
        zmDbDo(stringtf("UPDATE Events SET SaveJpegs=%d WHERE Id=%" PRIu64, save_jpegs, id));
      }
    } else {
      std::string codec = videoStore->get_codec();
      video_file = stringtf("%" PRIu64 "-%s.%s.%s", id, "video", codec.c_str(), container.c_str());
      video_path = path + "/" + video_file;
      Debug(1, "Video file is %s", video_file.c_str());

      // Rename incomplete file to include codec so canPlayCodec() works during recording
      std::string new_incomplete = stringtf("incomplete.%s.%s", codec.c_str(), container.c_str());
      std::string new_incomplete_path = path + "/" + new_incomplete;
      if (rename(video_incomplete_path.c_str(), new_incomplete_path.c_str()) == 0) {
        video_incomplete_file = new_incomplete;
        video_incomplete_path = new_incomplete_path;
        // The VideoStore opened the file under the old name; keep its path in
        // sync so the trailer write (faststart re-open) and mfra read don't
        // fail with ENOENT.
        videoStore->set_filename(new_incomplete_path);
      }
      // Surface the (codec-bearing if rename succeeded) name to consumers before close
      zmDbDo(stringtf("UPDATE Events SET DefaultVideo='%s' WHERE Id=%" PRIu64,
                      zmDbEscapeString(video_incomplete_file).c_str(), id));
    }
  }  // end if GetOptVideoWriter

  if (storage != monitor->getStorage())
    delete storage;

  // The idea is to process the queue no matter what so that all packets get processed.
  // We only break if the queue is empty
  Debug(1, "Event::Run %" PRIu64 ": entering packet loop", id);
  while (!zm_terminate) {
    ZMPacketLock packet_lock = packetqueue->get_packet_no_wait(packetqueue_it);
    std::shared_ptr<ZMPacket> packet = packet_lock.packet_;
    if (!EventKeepsDraining(terminate_, drain_until.load(), packet.get()))
      break;
    if (packet) {
      if (!packet->decoded) {
        Debug(1, "Not decoded");
        packet_lock.unlock();
        packetqueue->wait_for(Microseconds(ZM_SAMPLE_RATE));
        continue;
      }
      if (!packet->analyzed) {
        Debug(1, "Not analyzed");
        packet_lock.unlock();
        packetqueue->wait_for(Microseconds(ZM_SAMPLE_RATE));
        continue;
      }

      Debug(1, "Adding packet %d", packet->image_index);
      this->AddPacket_(packet);

      if (packet->image) {
        if (monitor->GetOptVideoWriter() == Monitor::PASSTHROUGH) {
          if (!save_jpegs) {
            Debug(1, "Deleting image data for %d", packet->image_index);
            delete packet->image;
            packet->image = nullptr;
          }
        }
      }
      // From the secondary stream there can be an analysis image without a
      // decoded main image
      if (packet->analysis_image and !(save_jpegs & 2)) {
        Debug(1, "Deleting analysis image data for %d", packet->image_index);
        delete packet->analysis_image;
        packet->analysis_image = nullptr;
      }
      // Use wait=false: deletePacket may have advanced our iterator to end()
      // while we were in AddPacket_ without the queue lock.
      packetqueue->increment_it(packetqueue_it, false);
    } else {
      if (terminate_ or zm_terminate) return;
      packetqueue->wait_for(Microseconds(10000));
    }
  }  // end while
  Debug(1, "Event::Run %" PRIu64 ": exiting, terminate_=%d zm_terminate=%d", id, terminate_.load(), zm_terminate.load());
}  // end Run()

int Event::MonitorId() const {
  return monitor->Id();
}
