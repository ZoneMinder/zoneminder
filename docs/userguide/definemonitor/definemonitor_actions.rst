Actions Tab
-----------

The Actions tab makes something happen when the monitor alarms, when an event starts or ends, on a schedule, or at the press of a button: turn on a light, turn on an indicator, or play a sound. The device that acts can be this monitor or another one, so a camera can sound a speaker elsewhere.

A device is offered only if it is **Controllable**, its Control Type can switch a light or indicator light or play audio, and your user may view Control for it. If there is no such device, the tab says so. See the :doc:`definemonitor_control`.

.. figure:: images/define-monitor-actions.png

    Monitor Actions Tab

Each action is one row:

- **Enabled**: Untick to keep the action without running it.
- **When**: *Event starts*, *Event ends*, *Alarm begins*, *Alarm ends*, *Manually triggered* or *At a time*. *Alarm ends* also applies when an alarm is cut short, for example by loss of signal.
- **Schedule**: For *At a time* only. Every day, weekday (Mon-Fri), weekend day (Sat & Sun) or a named day, at a given time.
- **Device**: The monitor that acts.
- **Does**: Turn the light on or off, turn the indicator on or off, play a sound, or stop it. The choices depend on the device.
- **Sound**: The sound number, for playing a sound.

There is always one blank row for a new action. Save to add another. To remove an action, set its Device to None and save.

*Manually triggered* actions appear as buttons in the control panel on the Watch page, which needs :guilabel:`OPT_CONTROL`. *At a time* actions are written to the web server user's crontab. Actions on events and alarms need :guilabel:`OPT_CONTROL` too: the control daemon (``zmcontrol``) of the device must be running, or the action is skipped and a warning logged.
