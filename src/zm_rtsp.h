//
// ZoneMinder RTSP Class Interface, $Date$, $Revision$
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

#ifndef ZM_RTSP_H
#define ZM_RTSP_H

#include "zm_comms.h"
#include "zm_rtp_source.h"
#include "zm_rtsp_auth.h"
#include "zm_sdp.h"
#include <atomic>
#include <map>
#include <memory>
#include <mutex>
#include <set>
#include <thread>

class RtspThread {
 public:
  typedef enum { RTP_UNICAST, RTP_MULTICAST, RTP_RTSP, RTP_RTSP_HTTP } RtspMethod;
  typedef enum { UNDEFINED, UNICAST, MULTICAST } RtspDist;

 private:
  typedef std::set<int>  PortSet;
  typedef std::set<uint32_t>  SsrcSet;
  // Shared, so that the capture thread in getFrame() keeps a source alive while
  // Run() drops it. refs GHSA-8qf5-32q8-43g5
  typedef std::map<uint32_t, std::shared_ptr<RtpSource>>  SourceMap;

 private:
  static int  smMinDataPort;
  static int  smMaxDataPort;
  static PortSet  smLocalSsrcs;
  static PortSet  smAssignedPorts;

 private:
  int mId;

  RtspMethod mMethod;
  std::string mProtocol;
  std::string mHost;
  std::string mPort;
  std::string mPath;
  bool mRtspDescribe;
  std::string mUrl;

  // Reworked authentication system
  // First try without authentication, even if we have a username and password
  // on receiving a 401 response, select authentication method (basic or digest)
  // fill required fields and set needAuth
  // subsequent requests can set the required authentication header.
  bool mNeedAuth;
  int respCode;
  zm::Authenticator* mAuthenticator;


  std::string mHttpSession;       ///< Only for RTSP over HTTP sessions

  zm::TcpInetClient mRtspSocket;
  zm::TcpInetClient mRtspSocket2;

  mutable std::mutex mSourcesMutex;
  SourceMap mSources;

  void addSource(uint32_t ssrc, const std::shared_ptr<RtpSource> &source);
  void removeSources();

  SessionDescriptor *mSessDesc;
  AVFormatContext *mFormatContext;

  uint16_t mSeq;
  uint32_t mSession;
  uint32_t mSsrc;

  int mRemotePorts[2];
  int mRemoteChannels[2];
  RtspDist mDist;

  unsigned long mRtpTime;

  std::thread mThread;
  std::atomic<bool> mTerminate;

 private:
  bool sendCommand( std::string message );
  bool recvResponse( std::string &response );
  void checkAuthResponse(std::string &response);
  void Run();

 public:
  RtspThread( int id, RtspMethod method, const std::string &protocol, const std::string &host,
              const std::string &port, const std::string &path, const std::string &user, const std::string &pass,
              bool rtsp_describe );
  ~RtspThread();

 public:
  int requestPorts();
  void releasePorts( int port );

  bool isValidSsrc( uint32_t ssrc );
  bool updateSsrc( uint32_t ssrc, const RtpDataHeader *header );

  uint32_t getSsrc() const {
    return( mSsrc );
  }

  bool hasSources() const {
    std::lock_guard<std::mutex> lck(mSourcesMutex);
    return( !mSources.empty() );
  }

  AVFormatContext *getFormatContext() {
    return( mFormatContext );
  }

  bool getFrame( Buffer &frame ) {
    std::shared_ptr<RtpSource> source;
    {
      std::lock_guard<std::mutex> lck(mSourcesMutex);
      SourceMap::iterator iter = mSources.begin();
      if ( iter == mSources.end() )
        return( false );
      source = iter->second;
    }
    return( source->getFrame( frame ) );
  }

  // Marks the thread stopped and stops every source, so that neither Run() nor the
  // capture thread stays asleep waiting for the other. Safe to call more than once
  // and from any thread.
  void Stop();
  bool IsStopped() const { return mTerminate; }

  int getAddressFamily () {
    return mRtspSocket.getDomain();
  }
};

#endif // ZM_RTSP_H
