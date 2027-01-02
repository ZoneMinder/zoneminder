Camera Control
==============

ZoneMinder provides the facility to control cameras from the web interface and to some extent automatically. Pan/Tilt/Zoom (PTZ) cameras have a wide range of capabilities and use a large number of different protocols making any kind of generic control solution potentially very difficult. To address this ZoneMinder uses two key approaches to get around this problem.

Definition of Capabilities
  For each camera model you use, an entry in the camera capabilities table must be created. These indicate what functions the camera supports and ensure that the interface presents only those capabilities that the camera supports. There are a very large number of capabilities that may be supported and it is very important that the entries in this table reflect the actual abilities of the camera. A number of capabilities are included in ZoneMinder, these can be used ‘as is’ or modified.

Control Modules
  ZoneMinder itself does not generally provide the ability to send commands to cameras or receive responses. What it does is mediate motion requests from the web interface into a standard set of commands which are passed to the control protocol module named in the control capability. Example modules are provided in ZoneMinder which support a number of serial or network protocols but it is likely that for many cameras new modules will have to be created. These can be modelled on the example ones, or if control commands already exist from other applications, then the module can just act as a ‘glue’ layer between ZoneMinder and those commands.

It should be emphasised that the control and capability elements of ZoneMinder are not intended to be able to support every camera out of the box. Some degree of development is likely to be required for many cameras.

Controlling Monitors
====================

Camera control needs :guilabel:`OPT_CONTROL` (on by default) and a monitor with :guilabel:`Controllable` checked and a :guilabel:`Control Type` chosen on its Control tab (see :doc:`definemonitor/definemonitor_control`). On the watch page of such a monitor, the :guilabel:`Toggle PTZ Controls` button shows or hides the control panel at the side of the image. The capabilities you have defined determine exactly what is displayed in it. Generally you will have a Pan/Tilt control area along with one or subsidiary areas such as zoom or focus control. If you have preset support then these will be near the bottom of the panel. The normal method of controlling the monitor is by clicking on the appropriate graphics which then send a command via the control module to the camera itself. This may sometimes take a noticeable delay before the camera responds. In the montage view, the :guilabel:`Control` link opens a page where you can pick a monitor and control it.

It is usually the case that the control arrows are sensitive to where you click on them. If you have a camera that allows different speeds to be used for panning or zooming etc then clicking near the point of the arrow will invoke the faster speed whilst clicking near the base of the arrow will be slower. If you have defined continuous motion, the arrows move the camera while you hold the mouse button and it stops when you release it.

Cameras with mapped, relative or continuous motion can also be steered by clicking on the image itself. This works on the watch page when :guilabel:`Use old ZoomPan` is checked and the image is an MJPEG (zms) stream; otherwise clicking zooms the picture. With mapped motion the camera centres on the spot you click. With relative or continuous motion the area you click defines the direction and the distance from the centre of the image determines the speed. As it is not always very easy to estimate direction near the centre of the image, the active area does not start until a short distance away from the centre, resulting in a ‘dead’ zone in the middle of the image.

Lights and sounds
^^^^^^^^^^^^^^^^^

A control type can also offer lights and sounds. The control panel then has a :guilabel:`Light` or :guilabel:`Indicator` button, numbered buttons that play sounds stored on the device, :guilabel:`Stop Audio`, and volume buttons.

The monitor's :guilabel:`Actions` tab can do the same things automatically: turn a light or indicator on or off, or play or stop a sound, when an event starts or ends, when an alarm begins or ends, or at a set time. An action can also be manually triggered, which adds a button to the control panel of the monitor. The device acted on can be another monitor, for example a camera that sounds a speaker. Only devices whose control capabilities support the action are offered.

Control Flow
^^^^^^^^^^^^
Having a basic understanding of how camera control works in ZoneMinder will go a long way in debugging issues in the future. It is important to note that many of the 'camera control' modules are user contributed and it is entirely possible that they break in a future version upgrade. 

* ZoneMinder relies on 'control protocols' for specific camera models. These 'control' protocols are nothing but perl packages located in ``/usr/share/perl5/ZoneMinder/Control/`` (in Ubuntu distributions) that are invoked by ZoneMinder when you invoke a PTZ operation

* When you associate a 'protocol' for PTZ for a camera, you are effectively letting ZoneMinder know where to locate the perl file that will eventually control the camera movement

* Let's for example, assume that you are configuring a Foscam 9831W camera and have associated the '9831w' protocol to that camera. This basically means when you move the camera via ZoneMinder, it will pass on the movements to FI9831w.pm in ``/usr/share/perl5/ZoneMinder/Control/``

* ZoneMinder also maintains protocol configuration parameters in a table called ``Controls`` in the DB. This table is used to store parameters like whether the camera supports continuous move, zoom etc. 

* The ``Controls`` table is used by ZoneMinder to build its PTZ web interface. For example, an FI9831W camera does not support Zoom --> so when you open the PTZ interface of ZoneMinder via the Web Console and navigate to the FI9831W camera, the Zoom option will not be shown. It knows not to show this because the ``Control`` table entry for FI9831W specifies it does not support Zoom. Note that you edit these parameters via Source->Control->Control Type->Edit in the web console

* If you ever look at any of the control protocol files, you will notice it has functions like ``moveRelUp`` or ``moveConLeft`` etc. -> these are the functions that eventually get invoked to move the camera around and it is expected that contributors who implement missing camera profiles fill in these functions with the appropriate camera specific commands. This way, the core ZoneMinder code does not need to worry about camera specific commands. All it needs to know is the features of a camera and accordingly invoke abstract commands in the protocol perl file and it is the responsibility of the perl file for that camera to implement the specifics. So, if you are facing problems with PTZ not working, these protocol files are what you should be debugging.


Zones for Track Motion
^^^^^^^^^^^^^^^^^^^^^^

Track Motion turns the camera towards one point per alarmed frame, which the zones decide:

* The point comes from the alarmed Active zone with the highest score, or from an Inclusive zone that scores higher still. Exclusive and Preclusive zones never give it, and an alarmed Preclusive zone stops the frame from alarming at all, so the camera does not move.
* Use the Blobs check method on the zone you track with. The point is then the centre of the largest blob, which follows the subject (or its weighted centre with ``ZM_WEIGHTED_ALARM_CENTRES``). With Alarmed Pixels or Filtered Pixels it is the centre of a box round every alarmed pixel in the zone, so changes spread over the picture put it near the middle, where the camera does not move.
* Draw the tracking zone round where subjects go and leave out things that move by themselves, such as trees, a road or the sky, or the camera follows them. A Preclusive zone over them stops them too, but while they move it stops every alarm, so the camera does not track then either.
* The point is the middle of the blob, not of the subject's head, so a camera mounted high is drawn downwards. A low Max Tilt Step, a Min Tilt Range or a Tilt Step of 0 holds it.

Choosing a protocol
^^^^^^^^^^^^^^^^^^^

For most cameras made in the last several years, try ``ONVIF`` first. It is one module for all ONVIF cameras and replaces the separate vendor copies that older versions shipped. The other modules cover things ONVIF does not reach on particular cameras, or cameras without ONVIF. Some of them:

===========================  ======================================================
Protocol                     For
===========================  ======================================================
``HikVision``                Hikvision and compatible cameras, including their white light
``Dahua``, ``Amcrest_HTTP``  Dahua and Amcrest cameras with the HTTP API
``Dahua_RPC``                Dahua and Amcrest cameras that only offer the RPC interface, including lights
``Reolink_HTTP``             Reolink cameras through their HTTP API
``Uniview``                  Uniview cameras
``Herospeed``                Herospeed / LS Vision cameras, including the white light
``AMLink``                   The white light of AMLINK cameras
``HiSilicon_Hi3510_CGI``     Cameras with HiSilicon Hi3510 firmware
``FoscamHD``                 Settings and reboot for fixed Foscam HD cameras
``IPSpeaker``                ONVIF/SIP IP speakers (play sounds, set volume)
===========================  ======================================================

For the network modules, set the monitor's :guilabel:`Control Address` to the camera's address with the user name and password, usually ``user:password@host:port``. Several modules take these from the monitor's source path when the address is empty. What :guilabel:`Control Device` means depends on the module: for ONVIF it is the media profile token (``000`` if empty), for HikVision, Uniview and Reolink_HTTP a channel number.

ONVIF cameras
^^^^^^^^^^^^^

The ``ONVIF`` control module (Control Types ``ONVIF Camera`` and ``ONVIF``) moves the camera with ONVIF ContinuousMove (the arrows), RelativeMove (``moveRel<Direction>``: Track Motion and clicks on the image) and AbsoluteMove (``moveMap``).

* For Track Motion set :guilabel:`Can Move Relative` and leave :guilabel:`Can Move Mapped` off. ``moveMap`` sends the clicked point as an absolute position across the camera's whole range of movement, not a move that centres it, so with it set Track Motion sends the camera to fixed positions.
* Set Min and Max Pan Step and Tilt Step: they are percent of the camera's position range (-100 to 100), so a step of 10 moves a twentieth of the way from one end to the other. A step of 0 leaves that axis where it is; Min and Max Tilt Step 0 tracks by panning only. With all four empty or 0, as the two Control Types come, no step is set and every relative move is a step of 10.
* Min and Max Pan Range and Tilt Range, when set, keep relative moves and the Up and Down arrows within that part of the range, in the same percent with -100 fully left or down. A Min equal to the Max, such as 0 and 0, is not a limit. They need a camera that reports its position (GetStatus). The diagonal arrows only pan toward a tilt limit that is set, because a continuous move cannot be told where to stop: use Up or Down to tilt there.
* ONVIF defines which way continuous and relative moves go (positive is right and up) but not which way a camera counts its position, and some cameras count it the other way round. The module finds out from the first arrow press, or from a short movement before the first relative move, and turns relative moves and the range limits round to match; it logs this once at Info. A camera that does not report its position, or whose reported position does not change when it moves either way, is taken to follow the spec. Nothing needs to be set for it. The camera's own image flip or reverse setting changes all of these together, and ZoneMinder's Orientation is handled by ``zmtrack.pl``.
* The module reads the Control Type when ``zmcontrol.pl`` starts, and ``zmtrack.pl`` reads it when it starts: restart them after changing it.

Control Capabilities
^^^^^^^^^^^^^^^^^^^^

If you have a camera that supports PTZ controls and wish to use it with ZoneMinder then the first thing you need to do is ensure that it has an accurate entry in the capabilities table. The capabilities are listed, with a brief summary, under ``Options->Control``. There you can use :guilabel:`Add New Control` to add one, or select one and use :guilabel:`Edit Control`, :guilabel:`Clone` or delete. :guilabel:`Clone` opens a copy of the selected capability, which is saved as a new one; use it to change a shipped entry without altering the original. The :guilabel:`Edit` button next to :guilabel:`Control Type` on the monitor's Control tab opens the chosen capability directly. The editor has a number of tabs down the side, briefly explained below.



Main Tab
--------
Name
  This is the name of the control capability, it will usually make sense to name capabilities after the camera model or protocol being used.
Protocol
  This is the name of the control protocol module that will map the standard set of ZoneMinder control commands to equivalent control protocol commands, for example ``ONVIF`` or ``PelcoD``. It is the name of one of the perl modules in ``ZoneMinder/Control/`` without the ``.pm`` extension. If it is left empty the Name is used instead.
Can Wake
  This is the first of the actual capability definitions. Checking this box indicates that a protocol command exists to wake up the camera from a sleeping state.
Can Sleep
  The camera can be put to sleep.
Can Light
  The camera has a light that can be switched on and off.
Can Indicator Light
  The camera has a status indicator light that can be switched on and off.
Can Play Audio
  The device can play sounds stored on it.
Min/Max Audio File Id
  The range of sound numbers on the device. A button is shown for each.
Can Set Audio Volume
  The playback volume can be raised and lowered.
Can Reset 
 The camera can be reset to a previously defined state.
Can Reboot
 The camera can be rebooted.

Move Tab
--------
Can Move
  The camera is able move, i.e. pan or tilt.
Can Move Diagonally
  The camera can move diagonally. Some devices can move only vertically or horizontally at a time.
Can Move Mapped
  The camera is able internally map a point on an image to a precise degree of motion to centre that point in the image. Clicking on the image and Track Motion then use ``moveMap``. Leave it off for the ONVIF control: see `ONVIF cameras`_.
Can Move Absolute
  The camera can move to an absolute location.
Can Move Relative
  The camera can more to a relative location, e.g. 7 point left or up.
Can Move Continuous
  The camera can move continuously in a defined direction until told to stop or the movement limits are reached, e.g. left.

Pan Tab
-------
Can Pan
  The camera can pan, or move horizontally.
Min/Max Pan Range
  If the camera supports absolute motion this is the minimum and maximum pan co-ordinates that may be specified, e.g. -100 to 100. The ONVIF control uses them as limits for relative moves: see `ONVIF cameras`_.
Min/Max Pan Step
  If the camera supports relative motion, this is the minimum and maximum amount of movement that can be specified. Track Motion and clicks on the image send a step between the two, larger the further from the centre of the image.
Has Pan Speed
  The camera supports specification of pan speeds.
Min/Max Pan Speed
  The minimum and maximum pan speed supported.
Has Turbo Pan
  The camera supports an additional turbo pan speed.
Turbo Pan Speed
  The actual turbo pan speed.

Tilt Tab
--------
Definition of Tilt capabilities, fields as for ‘Pan’ tab.

Zoom Tab
--------
Can Zoom
  The camera can zoom.
Can Zoom Absolute
  The camera can zoom to an absolute position.
Can Zoom Relative
  The camera can zoom to a relative position.
Can Zoom Continuous
  The camera can zoom continuously in or out until told to stop or the zoom limits are reached.
Min/Max Zoom Range
  If the camera supports absolute zoom this is the minimum and maximum zoom amounts that may be specified.
Min/Man Zoom Step
  If the camera supports relative zoom, this is the minimum and maximum amount of zoom change that can be specified.
Has Zoom Speed
  The camera supports specification of zoom speed.
Min/Max Zoom Speed
  The minimum and maximum zoom speed supported.

Focus Tab
---------
Definition of Focus capabilities, fields as for ‘Zoom’ tab, but with the following additional capability.

Can Auto Focus
  The camera can focus automatically.

Gain Tab
--------
Definition of Gain capabilities, fields as for ‘Focus’ tab.

White Tab
---------
Definition of White Balance capabilities, fields as for ‘Focus’ tab.

Iris Tab
--------
Definition of Iris Control capabilities, fields as for ‘Focus’ tab.

Presets Tab
-----------

Has Presets
  The camera supports preset positions.
Num Presets
  How many presets the camera supports. If the camera supports a huge number of presets then it makes sense to specify a more reasonable number here, 20 or less is recommended.
Has Home Preset
  The camera has a defined ‘home’ position, usually in the mid point of its range.
Can Set Presets
  The camera supports setting preset locations via its control protocol.

Control Modules
^^^^^^^^^^^^^^^
The second key element to controlling cameras with ZoneMinder is ensuring that an appropriate control protocol module is present. A number of modules are included with ZoneMinder and can be used directly or as the basis for development. zmcontrol.pl runs as a server for each controllable monitor: it loads the module once and calls one of its methods for each requested action from the web interface, so a module can keep state such as an open serial port or a login session between commands. ZoneMinder itself has no concept of the state of the camera in control terms.

If you are writing a new control module then you need to ensure that it supports the parameters that ZoneMinder will pass to it. If you already have scripts or applications that control your cameras, the control module will just act as glue to convert the parameters passed into a form that your existing application understands. If you are writing a module to support a new protocol then you will need to convert the parameters passed to the module to equivalent protocol commands. If you have carefully defined your control capabilities above then you should only expect commands that correspond to those capabilities.

You can test a module against a camera without a monitor or a running ZoneMinder, for example::

  zmcontrol.pl --protocol ONVIF --address admin:password@192.168.1.100 --command get_config

The standard set of parameters is defined below. A module method receives them as keys of a hash reference, for example ``$params->{speed}``. The --device and --address options are only used by the zmcontrol.pl --protocol test mode; otherwise a module reads the monitor's control device and address from ``$self->{Monitor}{ControlDevice}`` and ``$self->{Monitor}{ControlAddress}``.

  --device=<device> : This is the control device from the monitor definition. Absent if no device is specified.

  --address=<address> : This is the control address from the monitor definition. This will usually be a hostname or ip address for network cameras or a simple numeric camera id for other cameras.

  --autostop : This indicates that an automatic timeout should be applied to stop the given command. It is a flag and takes no value; the timeout is the monitor's Auto Stop Timeout, set in decimal seconds on its Control tab. It will only be included for the moveCon, zoomCon and focusCon commands listed below, only when that timeout is set and, if the camera has speed settings, only for speeds below 90% of the speed range.

  --command=<command> : This specifies the command, the module method, that should be executed. Valid commands are given below.

  --xcoord=<x>, --ycoord=<y> : This specifies the x and y coordinates on the image for the moveMap command.

  --speed=<speed> : This specifies the speed that the command should use, if appropriate. It is used by the zoom, focus, iris and white balance commands; moveCon, moveRel and moveAbs use --panspeed and --tiltspeed instead.

  --panspeed=<speed>, --tiltspeed=<speed> : This indicates the specific pan and tilt speeds for the moveCon, moveRel and moveAbs commands which may allow a different motion rate for horizontal and vertical components.

  --step=<step> : This specifies the amount of motion that the command should use, if appropriate. It is used by the relative and absolute zoom, focus, iris and white balance commands; moveRel and moveAbs use --panstep and --tiltstep instead.

  --panstep=<step>, --tiltstep=<step> : This indicates the specific pan and tilt steps for the moveRel and moveAbs commands which may allow a different amount of motion for horizontal and vertical components.

  --preset=<preset> : This specifies the particular preset that relevant commands should operate on.

  --file=<file> : This specifies the number of the sound that the audioPlay command should play.

The *command* option listed above may take one of the following commands as a parameter.

wake
  Wake the camera.
sleep
  Send the camera to sleep.
reset
  Reset the camera.
reboot
  Reboot the camera.
lightOn, lightOff
  Switch the camera's light on or off.
indicatorLightOn, indicatorLightOff
  Switch the camera's indicator light on or off.
lightStatus, indicatorLightStatus
  Return the state of the light or of the indicator light as a hash, with WhiteLight (for lightStatus) or Enable (for indicatorLightStatus) set to "On" or "Off". The watch page asks for these to show the state on its light buttons.
audioPlay
  Play the sound given by the --file option.
audioStop
  Stop any sound which may be playing.
audioVolumeUp, audioVolumeDown
  Raise or lower the audio volume.
moveMap
  Move mapped to a specified location on the image.
moveAbs<direction>
  Move to a specified absolute location. The direction element gives a hint to the direction to go but can be omitted. If present it will be one of "Up", "Down", "Left", "Right", "UpLeft", "UpRight", "DownLeft" or "DownRight".
moveRel<direction>
  Move a specified amount in the given direction. 
moveCon<direction>
  Move continuously in the given direction until told to stop.
moveStop
  Stop any motion which may be in progress. 
zoomAbs<direction>
  Zoom to a specified absolute zoom position. The direction element gives a hint to the direction to go but can be omitted. If present it will be one of "Tele" or "Wide".
zoomRel<direction>
  Zoom a specified amount in the given direction.
zoomCon<direction>
  Zoom continuously in the given direction until told to stop.
zoomStop
  Stop any zooming which may be in progress.
zoomAuto
  Set zooming to be automatic.
zoomMan
  Set zooming to be manual.
focusAuto
  Set focusing to be automatic.
focusMan
  Set focusing to be manual.
focusAbs<direction>
  Focus to a specified absolute focus position. The direction element gives a hint to the direction to go but can be omitted. If present it will be one of "Near" or "Far".
focusRel<direction>
  Focus a specified amount in the given direction.
focusCon<direction>
  Focus continuously in the given direction until told to stop.
focusStop
  Stop any focusing which may be in progress.
white<subcommand>
  As per the focus commands, except that direction may be "In" or "Out".
iris<subcommand>
  As per the focus commands, except that direction may be "Open" or "Close".
presetSet
  Set the given preset to the current location.
presetGoto
  Move to the given preset.
presetHome
  Move to the "home" preset.
