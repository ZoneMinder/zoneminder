Viewing Tab
-----------

    The Viewing tab controls how the Monitor is streamed to viewers. ZoneMinder has its own RTSP server that can re-stream the Monitor, which is useful if you want several clients to read from ZoneMinder instead of all pulling from one camera. It can also use the go2rtc, RTSP2Web and Janus streaming servers.

.. figure:: images/define-monitor-viewing.png

    Monitor Viewing Tab

- **Show**: What the Watch, Montage and Event pages show: video, an audio visualisation, or both. It needs the audioMotion-analyzer library; without it the editor tells you which file to install.
- **RTSP Server**: Makes the Monitor video stream available to the ZoneMinder RTSP Server.
- **RTSP Stream Name**: The path part of the RTSP URL used for this Monitor. Must be unique. For example, if **MIN_RTSP_PORT** =20000 and RTSP Stream Name is set to 'my_camera', the stream can be accessed at ``rtsp://ZM_HOST:20000/my_camera``. All monitors are served as paths on the single MIN_RTSP_PORT, so the path is the stream name and does not include the monitor ID.
- **Go2RTC Live Stream**: Use the go2rtc streaming server for live view. See :doc:`/installationguide/go2rtc`.
- **Disable Go2RTC audio backchannel**: Shown when Go2RTC is ticked, and on by default. Untick it if you want two-way audio with the camera.
- **RTSP2Web Live Stream**: Use the RTSP2Web streaming server for h.264/h.265 live view. Experimental, but allows for significantly better performance.
- **Stream source**: Shown when Go2RTC or RTSP2Web is ticked. *Restream* (the default), *Camera Direct Primary* or *Camera Direct Secondary*. *Restream* plays ZoneMinder's restream only with Go2RTC and only when **RTSP Server** is ticked. Otherwise, and always with RTSP2Web, the stream comes from the camera.
- **Janus Live Stream**: Enables Janus re-streaming of the video content. This uses WebRTC to view the stream in h.264 instead of a stream of JPEG images. When it is ticked, more settings appear:

    - **Janus Live Stream Audio**: Include audio in the live view.
    - **Janus Profile-ID Override**: Overrides the h.264 profile announced to the browser. Try ``42e01f`` if the video does not play.
    - **Janus RTSP Session Timeout Override**: Overrides the RTSP session timeout. 0 takes it from the source.

- **Use RTSP Restream**: Shown when RTSP Server and a streaming service are ticked. Janus then reads from ZoneMinder's RTSP server instead of the camera. Go2RTC does so whenever **RTSP Server** is ticked, whether or not this box is. RTSP2Web always reads from the camera. The restream needs MIN_RTSP_PORT to be set. Tick this box to choose the user below.
- **User for RTSP Server Auth**: Shown when authentication is on and Use RTSP Restream is ticked. The ZoneMinder user used to access the restream.
- **Default Player**: The player used for live view of this Monitor. Auto lets ZoneMinder choose; the other choices are ZMS MJPEG, Go2RTC (Auto, WebRTC, MSE or HLS), RTSP2Web (WebRTC, MSE or HLS) and Janus. Only the services you have ticked are listed.
- **Default Rate**: When live viewing, you can watch at FPS slower than ZoneMinder is capturing at. This can be changed during viewing, but this sets the default.
- **Default Scale**: If your Monitor has been defined with a particularly large or small image size then you can choose a default scale here with which to view the monitor so it is easier or more visible from the web interface. A value of Auto will attempt to optimally fill the browser window.
- **Default Method For Event View**

    - Auto: ZoneMinder chooses.
    - MP4: Play the recorded video file with the browser's built in video player.
    - MJPEG: Have ZMS convert the recording to MJPEG. Use this when the browser cannot play the video, for example h.265.
