Defining Zones
==============

Zones are used for image analysis in ZoneMinder and Zone definition has a significant effect on the effectiveness and performance of a ZoneMinder server. An optimally configured Zone will reduce CPU processing requirements as well the number of unintended saved events. Therefore, it is important to understand the concepts behind the many Zone types as well as Zone parameter settings and their proper use. From the Console interface, click on the number in the Zones column of any monitor to enter the Zone view.

ZoneMinder stores Zone points as percentages of the image, and Zone area limits as percentages of the Zone area. If you change the capture resolution of a monitor, its Zones keep their place and their area limits keep the same proportion. The filter width and height stay in pixels.

Zone View
---------

.. figure:: definezone/images/define-zone-list.png

    Defining Zones - Zone View

An illustrative (but not very practical) example is shown above to help introduce the items found in the Zone View.

[A] Monitor View
    Shows the selected monitor live view with overlay of existing defined Zones and their respective regions. An existing Zone can be edited by clicking on its region. Note that the different types of Zones are depicted with specific colours. The default Zone type is **Active** shown in red, **Inclusive** Zones are orange, **Exclusive** Zones are purple, **Preclusive** Zones are blue, **Inactive** Zones are grey and **Privacy** Zones are dark grey. In the image itself, the inside of a Privacy Zone is filled with a near black. The definition for each Zone type is explained below in the `Zone Parameters`_ section.

[B] Zone List
    Lists the existing Zones for the monitor with their Name, Type and :guilabel:`Area (px/%)`, which is the size of the Zone in pixels and as a percentage of the whole monitor image. An existing Zone can be edited by clicking on its :guilabel:`Name`.
[C] Mark
    Used for deleting Zones. Check the box of each Zone to delete and click :guilabel:`Delete`.

[D] Add New Zone
    Click :guilabel:`Add New Zone` to add a new Zone for the monitor. The button is disabled for a monitor on automatic resolution until ZoneMinder has seen the camera and knows its size.

[E] Status
    Displays basic monitor status: alarm state, viewing FPS, capturing FPS and analysis FPS.

Zone Parameters
---------------

To modify an existing Zone, from the `Zone View`_, click on either the Zone region or Zone Name. After making any changes to the Zone Parameters, click the Save button (disk icon) at the top right of the page.

The buttons at the top right are Save, Undo, Reset and Cancel:

- :guilabel:`Save` stores the Zone and returns you to the previous page. It refuses a Zone whose edges cross, or whose settings are inconsistent, and says why.
- :guilabel:`Undo` steps back through your changes to the Zone points. Ctrl+Z (Cmd+Z on a Mac) does the same.
- :guilabel:`Reset` puts the points and settings back to how they were when you opened the page.
- :guilabel:`Cancel` leaves the page without saving.

.. figure:: definezone/images/define-zone-parameters.png

    Defining Zones - Zone Analysis Parameters

The right side of the display contains the Zone analysis parameter information. This is where the analysis type and various tuning parameters can be set. The user can manually fine tune the analysis settings or if desired various Preset options are available.

[A] Name
    Each Zone needs a name, which appears in logs and in the events the Zone triggers. Choose a Name that helps uniquely identify the Zone.

[B] Type
    The Zone Type determines the image processing method and is one of the more important concepts in ZoneMinder.

    - **Active:** This is the default Zone type and triggers an alarm when motion is detected within it. Most Zones will use this type. Only Active and Exclusive Zones can initiate the triggering of an alarm.
    - **Inclusive:** This Zone type can be used for any Zones that you want to trigger an alarm only if at least one Active Zone has already triggered one. For example this could cover an area of the image like a plant or tree which moves a lot and would trigger many alarms. Perhaps this is behind an area to be monitored though, in this case create an Active Zone covering the non-moving parts and an Inclusive Zone covering the tree perhaps with less sensitive detection settings. If something triggers an alarm in the Active Zone and also in the Inclusive Zone they would both be registered. The resulting alarm would be larger than if it had been blanked out altogether.
    - **Exclusive:** Triggers an alarm when motion is detected within it, as long as no alarms have already been triggered in an Active zone. This is the most specialized of the Zone types. For instance for the camera covering my garden I keep watch for a hedgehog that visits most nights and scoffs the food out of my cat's bowls. By creating a sensitive Exclusive Zone in that area I can ensure that a hedgehog alarm will only trigger if there is activity in that small area. If something much bigger occurs, like someone walking by, it will trigger a regular alarm and not one from the Exclusive Zone. Thus, it can be ensured that alarms for big events are captured as well as special small events. Any others are ignored.
    - **Preclusive:** If triggered this Zone type will preclude an alarm being generated for that image frame. So motion or other changes that occur in a Preclusive Zone will have the effect of ensuring that no alarm occurs at all. The application for this Zone type is primarily as a shortcut for detecting general large-scale lighting or other changes. Preclusive Zones are designed to be fairly small, even just a few pixels across, with quite low alarm thresholds. They should be situated in areas of the image that are less likely to have motion occur such as high on a wall or in a corner. Should a general illumination change occur they would be triggered at least as early as any Active Zones and prevent any other Zones from generating an alarm. Obviously, careful placement is required to ensure that they do not cancel any genuine alarms or that they are not so close together that any motion just hops from one Preclusive Zone to another. Preclusive Zones may also be used to reduce processing time by situating one over an Active zone. The Preclusive Zone is processed first; if it is triggered the rest of the Zones will not be processed. See Extend Alarm Frame Count below for a way to hold the Preclusive Zone active for an extended period.
    - **Inactive:** Suppresses the detection of motion within it. This can be layered on top of any other Zone type, preventing motion within the Inactive Zone from being effective for any other Zone type. Use Inactive Zones to cover areas in which nothing notable will ever happen or where false alarms would occur that don't relate to what is being monitored. Inactive Zones may be placed over other Zones to reduce detection areas. As a general practice Zones should abut each other instead of overlapping to avoid processing of the same area more than once.
    - **Privacy:** Blackens the pixels within it to make the region completely opaque. This can be used to hide regions within the image if the situation does not allow another solution. This Zone type is different from all the others in that it gets processed as soon as possible during capture (even before the timestamp is added to the image) and is not part of the analyzing process. If you add, change or delete a Privacy Zone, ZoneMinder reloads the capture process for you, so the change takes a few seconds to show. The mask applies to the images ZoneMinder decodes. It does not apply to video recorded with the Passthrough video writer, or to anything that takes the camera's own stream, including ZoneMinder's RTSP server and the Go2RTC, RTSP2Web and Janus players. Check this before you rely on a Privacy Zone.

[C] Preset
    The Preset chooser fills in the Zone parameters for a level of computational cost (Fast or Best) and sensitivity (low, medium or high). Choosing a preset applies it straight away, and you can then change any value. A new Zone starts with empty settings, so choosing a preset is the quickest way to start. For a ZoneMinder server running on modern equipment with few monitors, 'Best, high sensitivity' can be a good starting point.

    The built-in presets set these values (area values are percentages of the Zone area):

    ======================== ============= =============== ============ ============= ======== ======
    Preset                   Check method  Pixel threshold Alarmed min  Filtered min  Blob min Filter
    ======================== ============= =============== ============ ============= ======== ======
    Default                  Blobs         25              0.5 (max 75) 0.35 (max 75) 0.3      3x3
    Fast, low sensitivity    AlarmedPixels 60              3
    Fast, medium sensitivity AlarmedPixels 40              0.5
    Fast, high sensitivity   AlarmedPixels 20              0.1
    Best, low sensitivity    Blobs         60              5            3.5           3        7x7
    Best, medium sensitivity Blobs         40              1            0.7           0.6      5x5
    Best, high sensitivity   Blobs         20              0.2          0.14          0.12     3x3
    ======================== ============= =============== ============ ============= ======== ======

    It is important to understand that the available Presets are intended merely as a starting point. Because every camera view is unique, they are not guaranteed to work properly in every case. Presets tend to work acceptably for indoor cameras where the objects of interest are relatively close and typically there are few or no unwanted objects moving within the camera view. Presets, on the other hand, tend to not work acceptably for outdoor cameras where the field of view is typically much wider, objects of interest are farther away and changing weather patterns can cause false triggers. For outdoor cameras the motion detection will need to be tuned for each Zone to obtain desired results.

    Next to the chooser are buttons for your own presets:

    - Load (download icon) applies the selected preset again, for example after you have changed some values.
    - Save (disk icon) stores the current detection settings as a preset under a name you type. Saving under the name of one of your own presets overwrites it. You cannot use the name of a built-in preset. The Zone name, type and alarm colour are not part of a preset.
    - Delete (bin icon) appears when one of your own presets is selected, and removes it. Built-in presets cannot be changed or deleted.

    Your presets are available to the Zones of every monitor.

[D] Alarm Colour
    Alarms in this Zone are highlighted in this colour in the analysis images. Pick a colour with the colour picker, or type red, green and blue values from 0 to 255. This option is irrelevant for Preclusive, Inactive and Privacy Zones and is disabled for them.

[E] Alarm Check Method
    There are three Alarm Check Methods. They are applied sequentially and are layered. In AlarmedPixels mode, only the AlarmedPixels analysis is performed. For FilteredPixels mode, the AlarmedPixels analysis is performed first, followed by the FilteredPixels analysis. Using the Blobs mode, all 3 analysis methods are performed sequentially. An alarm is triggered only if *all* of the enabled analysis mode criteria are met. For performance reasons, as soon as the criteria for one of the analysis modes is *not* met, the alarm checking for the frame ends. Because the subsequent modes each require progressively more computations, it is a good idea to tune the parameters in each of the activated layers.

    - **AlarmedPixels:** Alarmed pixels is the first layer of analysis and is always enabled. It is recommended to start with this method and move on to the subsequent methods once the effects of the related analysis parameters are understood. In the AlarmedPixels mode, 2 parameter categories are available for tuning: Min/Max Pixel Threshold, and Min/Max Alarmed Area.
    - **FilteredPixels:** Selecting the FilteredPixels Alarm Check Method adds another layer of analysis to the AlarmedPixels check along with 2 additional parameter categories for tuning. This layer works by analyzing the alarmed pixels identified in the first layer. Alarmed pixels are disregarded, in this and future layers if enabled, if they are not in groups of a minimum small square size. Primarily, this filtering removes isolated alarmed pixels that may be artifacts of the camera, lens, or compression.
    - **Blobs:** When two or more Filtered areas touch or share a boundary, it is sensible to evaluate the regions as one contiguous area instead of separate entities. A Blob is a contiguous area made up of multiple filtered areas. Whereas FilteredPixels is useful for excluding parts of the image that are not part of the actual scene, Blob filtering is better suited to disregarding areas of the actual scene that are not of interest.

    .. figure:: definezone/images/define-zone-alarm-check.png

        Alarm Check Method Comparison (Left to Right): AlarmedPixels, FilteredPixels, Blobs

    The images above serve to illustrate Alarm Check Methods. AlarmedPixels is performed first on the image on the left with a person entering the Zone region. Pixels in white exceeded the Minimum Pixel threshold. However, as one can see there are many pixels included that are not part of the person to be detected. This is due to the motion of the person across the Zone region relative to the reference frame. FilteredPixels Alarm check is performed next which has the effect of eliminating many of the residual pixels that are not of interest. Blob Alarm Check is the final process performed and combines contiguous regions of the FilteredPixels. The result of this final process can be seen as a green Blob outline of the person detected in the final image on the right.

[F] Min/Max Pixel Threshold (0-255)
    Used by *AlarmedPixels* Alarm Check. In the AlarmedPixels layer of analysis each individual pixel of the image is compared to the current reference image. Pixels that are different from the reference image are considered alarmed pixels. However, small aberrations in lighting or auto exposure camera adjustments may cause the explicit value of a pixel to vary by small amounts from image to image. This parameter sets the limit for what will be considered a changed pixel. For example, if the camera points at a blank white wall and a black coloured item is raised into view, then the change in any one pixel will be extreme. If however, a white piece of white paper is raised then the change in an individual pixel will be much smaller.

    The Minimum Pixel Threshold setting should be high enough to prevent minor lighting, imaging, or compression changes from triggering an alarm. The Minimum Pixel Threshold must be greater than 0. A good starting point is 40, meaning that the difference in pixel value must be greater than 40. A good default for the Maximum Pixel Threshold is 0 which indicates that all differences above the Minimum Threshold are considered a change.

[G] Filter Width/Height (pixels)
    Used by *FilteredPixels* Alarm Check. This parameter is always specified in pixels. It specifies the size of the group of pixels surrounding a given pixel that must be alarmed pixels for the pixel itself to be considered a filtered pixel. The page keeps each value an odd number from 3 to 15. The default value is 3 x 3, and 5 x 5 is also suggested as a sensible alternative. Avoid using large numbers for the width and height of the filter area. Anything thinner than the filter is removed before the Blobs check.

[H] Zone Area
    Zone Area is a display only value, calculated from the `Zone Regions`_ described below. It shows the area of the Zone as a percentage of the whole monitor image and as a number of pixels.

    The three Min/Max Area settings below each have two boxes. The first is a percentage of the Zone area, which is what ZoneMinder stores. The second is the same value in pixels. Type in either one and the other follows. An empty or 0 maximum means no upper limit.

[I] Min/Max Alarmed Area
    Used by *AlarmedPixels* Alarm Check. The area of alarmed pixels is used in this first layer of analysis to determine if an alarm is triggered. If it is above the minimum Alarmed Area, but less than the maximum Alarmed Area, an alarm is triggered. These settings depend on the size of the object to be captured: a value too low may cause false alarms, while a value too high might not detect small objects. A maximum of 0 means no upper limit. The minimum cannot be 0: the Zone form rejects it with "You must specify the minimum alarm pixel count". The frame scores from logged events can then be used to bring the minimum up to a reasonable value. An alternative starting point for the minimum Alarmed Area (in percent) is 25% of the area that an object of interest takes up in the Zone region. For example, if a subject moving through the frame takes up approximately 30% of the Zone region, then a good starting minimum Alarmed Area is about 7.5%.

[J] Min/Max Filtered Area
    Used by *FilteredPixels* Alarm Check. Applying the FilteredPixels analysis results in an area that is less than or equal to the Alarmed Area. The minimum Filtered Area must not be larger than the minimum Alarmed Area, and :guilabel:`Save` refuses the Zone if it is. In particular, it is useful to raise the minimum Alarmed Area parameter until false events from image artifacts disappear, then setting a minimum Filtered Area parameter less the minimum Alarmed Area parameter by enough to capture small events of interest.

[K] Min/Max Blob Area
    Used by *Blob* Alarm Check. The Blob Area parameters control the smallest and largest contiguous areas that are to be considered a Blob. A good value for the maximum area is the default of 0. Similar to the preceding analyses, the minimum Blob Area should be raised until events triggered from unwanted image artifacts disappear. The minimum Blob Area must not be larger than the minimum Filtered Area. A maximum of 0 means there is no upper bound for the size of a Blob.

[L] Min/Max Blobs
    Used by *Blob* Alarm Check. Any positive number of blobs will trigger an event, so the default value of 1 for Minimum Blobs works for most cases. In some circumstances it may benefit to have only one blob NOT trigger an event. In this case setting Minimum Blobs value to 2 or higher may serve some special purpose. A good value for the Maximum Blobs is the default of 0. There is no upper bound for the number of Blobs that will trigger an event. Use the Maximum Blobs parameter to prevent alarms from events that show a high number of Blobs if desired.

[M] Overload Frame Ignore Count
    This setting specifies the number of frames to NOT raise an alarm after an Overload. In this context, Overload is defined as a detected change too big to raise an alarm. The idea is that after a change like a light turning on covering the entire image which is considered too big to count as an alarm, it could take a couple of frames for things to settle down again. Depending on the alarm check method that could be:

    - Number of alarmed pixels > Max Alarmed Area or
    - Number of filtered pixels > Max Filtered Area or
    - Number of Blobs > Max Blobs

[N] Extend Alarm Frame Count
    This field applies to Preclusive Zones only. Placing a value in this field holds the Preclusive Zone active for the specified number of frames after the Zone stops being triggered. This is useful in cases where a sudden change in light level triggers the Preclusive zone, but the Zone needs to be held active for a few frames as the camera itself adjusts to that change in light level.

Zone Regions
------------

To modify an existing Zone, from the `Zone View`_ click on either the Zone region or Zone Name. After making any changes to the Zone Regions, click :guilabel:`Save`.

.. figure:: definezone/images/define-zone-region.png

    Zone Region Definitions

The left side of the display shows the image with the Zone region drawn on it, and the right side lists the points below the settings. The sample shown above shows a Zone region defined by 5 points which is intended to watch the driveway for motion. The shape of the region causes the analysis methods to ignore the sidewalk and road which are areas that are not of interest in this Zone. Separate Zone regions within the monitor image area can also be defined for those areas.

[A] Zone Region
    Displays an overlay of the current Zone region on the monitor stream. Note that the area of the region is proportional to the processing time required. Only include areas where motion detection and analysis are required. Zone Regions can be any shape as long as the edges do not cross over each other. The colour of the region shows the Zone type, as listed under `Zone View`_, except that the editor gives Inactive and Privacy Zones no colour of their own and draws them as a faint dark shade with no outline. A new Zone starts as a rectangle covering the entire image. In most cases this is not what you want, so move the points to cover the area of interest. The other Zones of the monitor are also drawn, for reference.

[B] Point
    Lists the points of the region outline. Points are generally listed in clockwise order with 1 in the upper left area of the view. Drag a point in the image, or type values in the X and Y boxes. To move a point in small steps, click the point in the image and use the arrow keys. The selected point turns red. Each press moves it by 1, or by 10 with Shift held. Changed points are highlighted until you save.

[C] Coordinates
    X and Y are percentages of the image, from 0 to 100, with 0,0 at the upper left corner. For example, 50,50 is the centre of the image whatever its resolution.

[D] Action
    Add or remove points. :guilabel:`+` adds a point halfway between this point and the next one. :guilabel:`-` removes this point, and is only offered while the Zone has more than 3 points.

[E] Analysis
    The button under the image toggles between showing and not showing the analysis overlay (:guilabel:`Showing Analysis` / :guilabel:`Not Showing Analysis`).

[F] Viewing
    The next buttons play or pause the monitor stream.

[G] Player
    Selects how the live image is played: :guilabel:`Auto`, ZMS MJPEG, or one of the Go2RTC, RTSP2Web or Janus players. Players the monitor is not set up for are disabled. Your choice is remembered in your browser.

Setting limits from an object's size
------------------------------------

Instead of guessing area values, you can draw a box around the smallest object that should raise an alarm and let ZoneMinder fill in the settings.

1. Click the button under the image with the tooltip "Drag a box around the smallest object that should trigger an alarm, or type its size below". A :guilabel:`Rectangle measurement` panel appears.
2. Drag a box on the image, or type the width and height in pixels in :guilabel:`Object size`. You can drag the box to move it, and drag its corner handle to resize it.
3. Check the values that were filled in, then click :guilabel:`Save`.

.. figure:: definezone/images/define-zone-measure.png

    Rectangle Measurement Panel

To measure against a saved picture that shows the object, use the image button ("Measure against a still image instead of the live view"). The file stays in your browser and is not uploaded.

The box sets the Alarm Check Method to Blobs, the three minimum areas, and Min Blobs to 1. It clears all the maximums and sets Overload Frame Ignore Count to 0. It keeps your Min Pixel Threshold and filter size, and uses 40 and 3 x 3 if they are empty. Changed fields are highlighted, and :guilabel:`Undo the last object measurement` puts them back.

The :guilabel:`Rectangle measurement` panel controls the sums: Alarmed area is 25% of the drawn box, Filtered area is 70% of the alarmed area, and Blob area is 86% of the filtered area. Your browser remembers changes to these percentages. The box is saved with the Zone. For a Zone without a saved box, the page shows a dashed estimate based on the current settings. The tool does not apply to Inactive or Privacy Zones.

Trying settings on a past event
-------------------------------

You can test detection settings on a recording before you save them.

1. Click the history button under the image (:guilabel:`Try these settings on a past event`).
2. Pick one of the monitor's 25 most recent events, or type any event id of this monitor in :guilabel:`or event id`.
3. Click :guilabel:`Run`.

ZoneMinder runs :doc:`zma` over the event with the settings and points now in the form, saved or not. Nothing is changed or written to the event. The result says :guilabel:`Would alarm`, :guilabel:`Would not alarm` or :guilabel:`Can't tell`, and how many frames qualify. Each Zone is tested on its own, without the Inclusive, Exclusive and Preclusive rules.

.. figure:: definezone/images/define-zone-test.png

    Testing Zone Settings on a Past Event

If the event has video or saved JPEG frames, it replays over the image with a timeline that marks which frames pass or fail. Click the timeline to jump, use the previous and next buttons (or the Left and Right arrow keys) to step between frames with motion, and click :guilabel:`Exit` to return to the live view. Changing an area limit or blob count usually updates the result at once. Some changes to the Blob Area limits need a new run, for example with Min Blobs above 1 or a maximum set. Changing the pixel threshold, filter size or Zone shape always asks you to run again.

The test needs an Active, Inclusive, Exclusive or Preclusive Zone that has been saved at least once, an event, permission to edit the monitor, and the ``zma`` program installed. It stops after 10 minutes, and only one test runs per monitor at a time.

Other Information
-----------------

Refer to `this <https://wiki.zoneminder.com/index.php/Understanding_ZoneMinder%27s_Zoning_system_for_Dummies>`__ user contributed guide in the ZoneMinder Wiki for additional detailed information with illustrations if you are new to ZoneMinder and need additional help understanding Zone Definition.
