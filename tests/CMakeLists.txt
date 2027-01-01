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
  zm_config_file_options.cpp
  zm_crypt.cpp
  zm_db_contention.cpp
  zm_db_contention_live.cpp
  zm_logger_level.cpp
  zm_logger_overflow.cpp
  zm_monitor_dts.cpp
  zm_monitor_decoder_queue.cpp
  zm_db_logging_live.cpp
  zm_event_hardlink.cpp
  zm_event_score.cpp
  zm_ffmpeg_camera_second_input.cpp
  zm_ffmpeg_options.cpp
  zm_font.cpp
  zm_go2rtc_check.cpp
  zm_image_annotate.cpp
  zm_monitor_shm.cpp
  zm_monitor_shared_value.cpp
  zm_monitor_capture_failure.cpp
  zm_monitor_check_action.cpp
  zm_monitor_ondemand.cpp
  zm_monitorlink_expression.cpp
  zm_monitorstream.cpp
  zm_mpeg.cpp
  zm_monitorlink_token.cpp
  zm_monitorlink_score.cpp
  zm_packetqueue.cpp
  zm_packet_lock.cpp
  zm_monitor_signal.cpp
  zm_stream.cpp
  zm_stream_url_logging.cpp
  zm_stream_races.cpp
  zm_onvif_auth_error.cpp
  zm_onvif_poll_wait.cpp
  zm_onvif_renewal.cpp
  zm_onvif_alarm_termination.cpp
  zm_onvif_options.cpp
  zm_onvif_resubscribe.cpp
  zm_rgb_luma.cpp
  zm_poly.cpp
  zm_poll_thread.cpp
  zm_rtp_source.cpp
  zm_rtsp_source_lifetime.cpp
  zm_rtsp_auth.cpp
  zm_rtsp_server_requests.cpp
  zm_rtsp_server_request.cpp
  zm_user_default_password.cpp
  zm_user_group.cpp
  zm_user_token.cpp
  zm_user_auth_hash_secret.cpp
  zm_utils.cpp
  zm_vector2.cpp
  zm_user_auth_hash.cpp
  zm_zone.cpp
  zm_zone_stride.cpp
  zm_zone_highlight.cpp
  zm_image_linesize.cpp
  zm_image_encodejpeg.cpp
  zm_image_readjpeg.cpp
  zm_logger_reload.cpp
  zm_libvnc_loader.cpp
  zm_zone_blobs.cpp)

add_executable(tests main.cpp ${TEST_SOURCES})

target_link_libraries(tests
  PRIVATE
    zm-core-interface
    zm
    ${ZM_BIN_LIBS}
    bcrypt
    Catch2::Catch2WithMain)

target_include_directories(tests
  PRIVATE
    ${CMAKE_CURRENT_BINARY_DIR})

catch_discover_tests(tests)

add_custom_command(TARGET tests
  PRE_BUILD
  COMMAND ${CMAKE_COMMAND} -E copy_directory
  ${CMAKE_CURRENT_SOURCE_DIR}/data/ ${CMAKE_CURRENT_BINARY_DIR}/data/
  BYPRODUCTS ${CMAKE_CURRENT_BINARY_DIR}/data/)
