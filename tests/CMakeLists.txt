# This file is part of the ZoneMinder Project.
#
# This file is free software; as a special exception the author gives
# unlimited permission to copy and/or distribute it, with or without
# modifications, as long as this notice is preserved.
#
# This program is distributed in the hope that it will be useful, but
# WITHOUT ANY WARRANTY, to the extent permitted by law; without even the
# implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.


include(Catch)

set(TEST_SOURCES
  zm_box.cpp
  zm_buffer.cpp
  zm_remote_camera_rgbz.cpp
  zm_comms.cpp
  zm_event_name.cpp
  zm_crypt.cpp
  zm_ffmpeg_options.cpp
  zm_font.cpp
  zm_logger_overflow.cpp
  zm_mpeg.cpp
  zm_image_annotate.cpp
  zm_image_encodejpeg.cpp
  zm_user_token.cpp
  zm_user_auth_hash_secret.cpp
  zm_poly.cpp
  zm_rtp_source.cpp
  zm_rtsp_auth.cpp
  zm_rtsp_source_lifetime.cpp
  zm_rtsp_handshake.cpp
  zm_rtsp_server_requests.cpp
  zm_rtsp_server_request.cpp
  zm_stream.cpp
  zm_stream_url_logging.cpp
  zm_utils.cpp
  zm_user_auth_hash.cpp
  zm_vector2.cpp)

add_executable(tests main.cpp ${TEST_SOURCES})

target_link_libraries(tests
  PRIVATE
    zm-core-interface
    zm
    ${ZM_BIN_LIBS}
    bcrypt
    Catch2::Catch2)

target_include_directories(tests
  PRIVATE
    ${CMAKE_CURRENT_BINARY_DIR})

catch_discover_tests(tests)

add_custom_command(TARGET tests
  PRE_BUILD
  COMMAND ${CMAKE_COMMAND} -E copy_directory
  ${CMAKE_CURRENT_SOURCE_DIR}/data/ ${CMAKE_CURRENT_BINARY_DIR}/data/
  BYPRODUCTS ${CMAKE_CURRENT_BINARY_DIR}/data/)
