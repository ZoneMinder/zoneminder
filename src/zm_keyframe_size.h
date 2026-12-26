/*
 * This file is part of the ZoneMinder Project. See AUTHORS file for Copyright information
 *
 * This program is free software; you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the
 * Free Software Foundation; either version 2 of the License, or (at your
 * option) any later version.
 *
 * This program is distributed in the hope that it will be useful, but WITHOUT
 * ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or
 * FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for
 * more details.
 *
 * You should have received a copy of the GNU General Public License along
 * with this program. If not, see <http://www.gnu.org/licenses/>.
 */


#ifndef ZM_KEYFRAME_SIZE_H
#define ZM_KEYFRAME_SIZE_H

#include "zm_camera_size.h"
#include "zm_ffmpeg.h"

// Notices when a video stream changes size, without decoding it. ffmpeg's parser
// reads the size out of each keyframe's headers. The stream's own codecpar is no
// use for this: it keeps the size the stream was opened with.
//
// Only says that the size changed. The parser and codecpar may not agree on what a
// size is, so the first keyframe is the reference, not a size from elsewhere.
class KeyframeSizeWatcher {
 public:
  KeyframeSizeWatcher() = default;
  ~KeyframeSizeWatcher() { Close(); }
  KeyframeSizeWatcher(const KeyframeSizeWatcher &) = delete;
  KeyframeSizeWatcher &operator=(const KeyframeSizeWatcher &) = delete;

  void Open(const AVCodecParameters *par);
  void Close();
  // True when this packet is a keyframe of another size than the first one. Always
  // false for a codec whose parser is missing or gives no size.
  bool Changed(const AVPacket *packet);

 private:
  AVCodecParserContext *parser_ = nullptr;
  AVCodecContext *context_ = nullptr;
  CameraSize first_;
};

#endif  // ZM_KEYFRAME_SIZE_H
