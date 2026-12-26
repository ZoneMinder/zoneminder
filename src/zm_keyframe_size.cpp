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


#include "zm_keyframe_size.h"

#include "zm_logger.h"

void KeyframeSizeWatcher::Open(const AVCodecParameters *par) {
  Close();
  if (!par) return;

  parser_ = av_parser_init(par->codec_id);
  if (!parser_) {
    Debug(1, "No parser for %s, can't watch for a size change", avcodec_get_name(par->codec_id));
    return;
  }
  // Packets come from a demuxer, so each one is a whole frame.
  parser_->flags |= PARSER_FLAG_COMPLETE_FRAMES;

  // Holds the extradata, which says whether packets are length-prefixed. It is
  // never opened as a decoder.
  context_ = avcodec_alloc_context3(nullptr);
  if (!context_ or avcodec_parameters_to_context(context_, par) < 0) {
    Error("Unable to set up a parser for %s", avcodec_get_name(par->codec_id));
    Close();
  }
}

void KeyframeSizeWatcher::Close() {
  if (parser_) av_parser_close(parser_);
  parser_ = nullptr;
  avcodec_free_context(&context_);
  first_ = {};
}

bool KeyframeSizeWatcher::Changed(const AVPacket *packet) {
  if (!parser_ or !(packet->flags & AV_PKT_FLAG_KEY) or !packet->data or packet->size <= 0) return false;

  uint8_t *out = nullptr;
  int out_size = 0;
  av_parser_parse2(parser_, context_, &out, &out_size, packet->data, packet->size,
                   packet->pts, packet->dts, packet->pos);
  if (parser_->width <= 0 or parser_->height <= 0) return false;

  const CameraSize size{static_cast<unsigned int>(parser_->width), static_cast<unsigned int>(parser_->height)};
  if (!first_.Known()) {
    first_ = size;
    return false;
  }
  return size != first_;
}
