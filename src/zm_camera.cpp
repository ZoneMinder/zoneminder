//
// ZoneMinder Camera Class Implementation, $Date$, $Revision$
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

#include "zm_camera.h"

#include "zm_monitor.h"

Camera::Camera(
  const Monitor *monitor,
  SourceType p_type,
  unsigned int p_width,
  unsigned int p_height,
  int p_colours,
  int p_subpixelorder,
  int p_brightness,
  int p_contrast,
  int p_hue,
  int p_colour,
  bool p_capture,
  bool p_record_audio
) :
  monitor(monitor),
  type(p_type),
  width(p_width),
  height(p_height),
  colours(p_colours),
  subpixelorder(p_subpixelorder),
  pixelFormat(zm_pixformat_from_colours(p_colours, p_subpixelorder)),
  brightness(p_brightness),
  hue(p_hue),
  colour(p_colour),
  contrast(p_contrast),
  capture(p_capture),
  record_audio(p_record_audio),
  mVideoStreamId(-1),
  mAudioStreamId(-1),
  mVideoStream(nullptr),
  mAudioStream(nullptr),
  mFormatContext(nullptr),
  mSecondFormatContext(nullptr),
  mFirstVideoPTS(0),
  mFirstAudioPTS(0),
  mLastVideoPTS(0),
  mLastAudioPTS(0),
  mLastVideoDTS(AV_NOPTS_VALUE),
  mLastAudioDTS(AV_NOPTS_VALUE),
  bytes(0),
  mIsPrimed(false) {
  // Camera::linesize/imagesize describe the *device-side* buffer that
  // capture paths copy from (V4L2 mmap buffers, raw RTP frames, etc).
  // Those buffers are tightly packed at the driver/source stride, not
  // 32-byte aligned, so use align=1 here. ZM's internal Image buffers
  // and SHM slots independently apply their own 32-byte alignment for
  // SIMD performance — that decoupling is the source of the size-mismatch
  // Fatal in LocalCamera::PrimeCapture when widths aren't 32-aligned.
  //
  // Guard against an unknown (colours, subpixelorder) pair that produced
  // pixelFormat == AV_PIX_FMT_NONE, or any case where av_image_get_*
  // returns a negative size — assigning those to unsigned would wrap to a
  // huge value and break SHM sizing and downstream allocations.
  pixels = width * height;
  // Phase 2: width/height may legitimately be 0 at ctor time when the
  // monitor is in auto-detect mode — Camera::FinalizeFormat will fill
  // them in once the device is opened. Skip the av_image_get_* call
  // in that case; it returns EINVAL for 0 dims and the Error log was
  // noisy / misleading.
  if (width == 0 || height == 0) {
    linesize = 0;
    imagesize = 0;
    Debug(2, "Camera: deferred dims; will be set by FinalizeFormat after device open");
  } else if (pixelFormat == AV_PIX_FMT_NONE) {
    Error("Camera: unknown pixel format from colours=%u subpixelorder=%u; falling back to width*colours stride",
          p_colours, p_subpixelorder);
    linesize = width * colours;
    imagesize = static_cast<unsigned long long>(height) * linesize;
  } else {
    int raw_linesize = av_image_get_linesize(pixelFormat, width, 0);
    int raw_imagesize = av_image_get_buffer_size(pixelFormat, width, height, 1);
    if (raw_linesize < 0 || raw_imagesize < 0) {
      Error("Camera: av_image_get_* returned %d/%d for pixelFormat=%s; falling back",
            raw_linesize, raw_imagesize, zm_get_pix_fmt_name(pixelFormat));
      linesize = width * colours;
      imagesize = static_cast<unsigned long long>(height) * linesize;
    } else {
      linesize = static_cast<unsigned int>(raw_linesize);
      imagesize = static_cast<unsigned long long>(raw_imagesize);
    }
  }

  Debug(2, "New camera id: %d width: %d line size: %d height: %d colours: %d subpixelorder: %d capture: %d, size: %llu",
        monitor->Id(), width, linesize, height, colours, subpixelorder, capture, imagesize);
}

bool Camera::SetFormat(unsigned int new_width, unsigned int new_height,
                       AVPixelFormat new_pix_fmt) {
  if (new_width == 0 || new_height == 0 || new_pix_fmt == AV_PIX_FMT_NONE) {
    Warning("Camera::SetFormat refused: %ux%u %s", new_width, new_height,
            zm_get_pix_fmt_name(new_pix_fmt));
    return false;
  }
  // align=1: linesize/imagesize describe the device-side packed buffer
  // (see ctor for the long-form rationale).
  int raw_linesize = av_image_get_linesize(new_pix_fmt, new_width, 0);
  int raw_imagesize = av_image_get_buffer_size(new_pix_fmt, new_width, new_height, 1);
  if (raw_linesize < 0 || raw_imagesize < 0) {
    Error("Camera::SetFormat: av_image_get_* returned %d/%d for %s %ux%u; keeping current",
          raw_linesize, raw_imagesize, zm_get_pix_fmt_name(new_pix_fmt), new_width, new_height);
    return false;
  }
  // Derive (colours, subpixelorder) from the canonical pix fmt so the
  // legacy fields stay coherent.
  unsigned int probe_colours = 0;
  unsigned int probe_subpix = 0;
  if (!zm_colours_from_pixformat(new_pix_fmt, probe_colours, probe_subpix)) {
    // Unknown to ZM's helper but av_image_get_* accepted it. Keep legacy
    // fields at their current values; downstream code that cares should
    // dispatch on pixelFormat.
    Warning("Camera::SetFormat: %s not mapped to ZM (colours, subpixelorder); "
            "keeping legacy fields colours=%u subpixelorder=%u",
            zm_get_pix_fmt_name(new_pix_fmt), colours, subpixelorder);
  } else {
    colours = probe_colours;
    subpixelorder = probe_subpix;
  }
  width = new_width;
  height = new_height;
  pixelFormat = new_pix_fmt;
  pixels = width * height;
  linesize = static_cast<unsigned int>(raw_linesize);
  imagesize = static_cast<unsigned long long>(raw_imagesize);
  Debug(1, "Camera::SetFormat: %ux%u %s linesize=%u imagesize=%llu",
        width, height, zm_get_pix_fmt_name(pixelFormat), linesize, imagesize);
  return true;
}

bool Camera::FinalizeFormat(unsigned int native_w, unsigned int native_h,
                            AVPixelFormat native_pix_fmt) {
  const bool target_dims_unset = (width == 0 || height == 0);
  const bool target_fmt_unset = (pixelFormat == AV_PIX_FMT_NONE);
  if (target_dims_unset && target_fmt_unset) {
    // Pure auto-detect: take everything from the device.
    return SetFormat(native_w, native_h, native_pix_fmt);
  }
  if (target_dims_unset) {
    // Format pinned (e.g. monitor wants RGBA), dims auto-detect.
    Debug(1, "Adopting native dims %ux%u, keeping target format %s",
          native_w, native_h, zm_get_pix_fmt_name(pixelFormat));
    return SetFormat(native_w, native_h, pixelFormat);
  }
  if (target_fmt_unset) {
    // Dims pinned, format auto-detect.
    Debug(1, "Adopting native format %s, keeping target dims %ux%u",
          zm_get_pix_fmt_name(native_pix_fmt), width, height);
    return SetFormat(width, height, native_pix_fmt);
  }
  // Fully pinned target. Just warn if it doesn't match.
  if (native_w != width || native_h != height) {
    if (width > native_w || height > native_h) {
      Warning("Monitor target %ux%u is larger than camera native %ux%u; "
              "the swscale step will upscale and waste cycles",
              width, height, native_w, native_h);
    } else {
      Debug(1, "Monitor target %ux%u differs from camera native %ux%u; "
            "swscale will downscale at capture time",
            width, height, native_w, native_h);
    }
  }
  if (native_pix_fmt != pixelFormat) {
    Debug(1, "Monitor target format %s differs from camera native %s; "
          "swscale will convert at capture time",
          zm_get_pix_fmt_name(pixelFormat), zm_get_pix_fmt_name(native_pix_fmt));
  }
  return false;
}

Camera::~Camera() {
  if ( mFormatContext ) {
    // Should also free streams
    Debug(1, "Freeing mFormatContext");
    //avformat_free_context(mFormatContext);
    avformat_close_input(&mFormatContext);
  }
  mVideoStream = nullptr;
  mAudioStream = nullptr;
}

AVStream *Camera::getVideoStream() {
  if ( !mVideoStream ) {
    if ( !mFormatContext ) {
      mFormatContext = avformat_alloc_context();
      if ( !mFormatContext ) {
        Error("Failed to allocate AVFormatContext");
        return nullptr;
      }
    }
    Debug(1, "Allocating avstream");
    mVideoStream = avformat_new_stream(mFormatContext, nullptr);
    if ( mVideoStream ) {
      mVideoStream->time_base = (AVRational) {1, 1000000}; // microseconds as base frame rate
      mVideoStream->codecpar->width = width;
      mVideoStream->codecpar->height = height;
      mVideoStream->codecpar->format = pixelFormat;
      mVideoStream->codecpar->codec_type = AVMEDIA_TYPE_VIDEO;
      mVideoStream->codecpar->codec_id = AV_CODEC_ID_NONE;
      Debug(1, "Allocating avstream %p %p %d", mVideoStream, mVideoStream->codecpar, mVideoStream->codecpar->codec_id);
      mVideoStreamId = mVideoStream->index;
    } else {
      Error("Can't create video stream");
    }
  }
  return mVideoStream;
}
