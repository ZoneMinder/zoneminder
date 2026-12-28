//
// ZoneMinder Remote HTTP Camera Class Interface, $Date$, $Revision$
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

#ifndef ZM_REMOTE_CAMERA_HTTP_H
#define ZM_REMOTE_CAMERA_HTTP_H

#include "zm_buffer.h"
#include "zm_remote_camera.h"

//
// Class representing 'http' cameras, i.e. those which are
// accessed over a network connection using http
//
class RemoteCameraHttp : public RemoteCamera {
 protected:
  std::string request;
  struct timeval timeout;
  //struct hostent *hp;
  //struct sockaddr_in sa;
  int sd;
  Buffer buffer;
  enum { SINGLE_IMAGE, MULTI_IMAGE } mode;
  enum { UNDEF, JPEG, X_RGB, X_RGBZ } format;
  enum { HEADER, HEADERCONT, SUBHEADER, SUBHEADERCONT, CONTENT } state;
  enum { SIMPLE, REGEXP } method;

 public:
  RemoteCameraHttp(
    const Monitor *monitor,
    const std::string &method,
    const std::string &host,
    const std::string &port,
    const std::string &path,
    const std::string &p_user,
    const std::string &p_pass,
    int p_width,
    int p_height,
    int p_colours,
    int p_brightness,
    int p_contrast,
    int p_hue,
    int p_colour,
    bool p_capture,
    bool p_record_audio
  );
  ~RemoteCameraHttp();

  void Initialise() override;
  void Terminate() override { Disconnect(); }
  int Connect() override;
  int Disconnect() override;
  int SendRequest();
  int ReadData( Buffer &buffer, unsigned int bytes_expected=0 );
  int GetData();
  int GetResponse();

  // The camera's announced Content-Length as a byte count to read, or -1 when it is not a
  // number or is larger than any frame of image_size bytes could encode to.
  static int ParseContentLength(const char *text, unsigned long long image_size);
  // Whether buffered bytes of a response exceed what a frame of image_size bytes and the
  // headers around it can take, so a camera that never sends the end marker is cut off.
  static bool ResponseTooLarge(unsigned long long buffered, unsigned long long image_size);
  // The multipart boundary from the text after "boundary=", without quotes or leading dashes.
  static std::string ParseBoundary(const char *text);
  // Whether a part line opens with dashes followed by the boundary.
  static bool IsBoundaryLine(const char *line, const char *boundary, size_t len);
  // The CRLF in data that ends a part without a Content-Length, or nullptr. Only a CRLF
  // followed by a boundary line counts, because image data can hold CRLF and two dashes by
  // chance. A boundary the data ends in the middle of counts too, as the rest is on its way.
  static const char *FindPartEnd(const char *data, size_t size, const char *boundary, size_t len);
  // The text with a backslash before each character that is not a letter or digit, so a
  // PCRE pattern matches it literally.
  static std::string QuoteRegex(const std::string &text);
  int PrimeCapture() override;
  int PreCapture() override;
  int Capture(std::shared_ptr<ZMPacket> &p) override;
  int PostCapture() override;
  int Close() override { Disconnect(); return 0; };
};

#endif // ZM_REMOTE_CAMERA_HTTP_H
