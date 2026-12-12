//
// ZoneMinder Monitor ONVIF Class Interface
// Copyright (C) 2024 ZoneMinder Inc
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

#ifndef ZM_MONITOR_ONVIF_H
#define ZM_MONITOR_ONVIF_H

#include <atomic>
#include <string>
#include "zm_event.h"

#ifdef WITH_GSOAP
#include <mutex>
#include <thread>
#include <unordered_map>
#include <vector>
#include "zm_time.h"
#include "soapPullPointSubscriptionBindingProxy.h"
#include "plugin/wsseapi.h"
#include "plugin/wsaapi.h"
#include "plugin/logging.h"
#include <openssl/err.h>

// Whether a failed ONVIF request was refused for authentication reasons.
//
// gSOAP surfaces this two ways. A rejection at the HTTP layer never reaches the
// SOAP envelope, so there is no fault to inspect and the result is the status
// code itself -- 401 for a request the camera wants credentials on. A camera
// that answers at the SOAP layer returns SOAP_FAULT instead, and names the
// reason in the fault string, or, on several models, only in the fault detail.
//
// Free rather than a member so it can be tested without an ONVIF object and a
// live soap context. fault_string and detail may be null.
bool ONVIFIsAuthError(int result, const char *fault_string, const char *detail);

// How long to wait before the next PullMessages when one came back with no
// messages after elapsed, having asked the camera to hold it for up to
// pull_timeout_seconds. Some cameras (Beward) answer at once instead of holding
// the long-poll, and polling again immediately loops at tens of requests a
// second.
std::chrono::milliseconds ONVIFEarlyPollWait(std::chrono::steady_clock::duration elapsed, int pull_timeout_seconds);

// Turn a PullMessagesResponse TerminationTime into the expiry time for the
// alarms it carries, on our clock.
//
// camera_current_time, when non-zero, refreshes clock_offset (our time minus
// the camera's). Returns false, leaving termination untouched, when there is no
// TerminationTime or it is not in the future. Some cameras (Beward) send their
// CurrentTime as the TerminationTime, which would expire each alarm in the
// same pass that raised it.
bool ONVIFAlarmTermination(time_t termination_time, time_t camera_current_time, const SystemTimePoint &now,
                           time_t &clock_offset, SystemTimePoint &termination);

// When to renew a subscription that ends at termination, given that we learnt
// of it at now: ONVIF_RENEWAL_ADVANCE_SECONDS before the end, or halfway
// through for a subscription shorter than twice that. A fixed advance put the
// renewal of a 60 second subscription at its creation time, so it was always
// due.
SystemTimePoint ONVIFNextRenewalTime(const SystemTimePoint &now, const SystemTimePoint &termination);

// Termination to assume after a Renew whose response carries no
// TerminationTime: the deadline we asked for (requested_termination), but no
// later than request_time plus what the camera last granted (last_granted,
// zero when it never said). Counted from when the request was sent, not when
// the response arrived, so a slow response cannot move the deadline later.
SystemTimePoint ONVIFAssumedTermination(const SystemTimePoint &request_time,
                                        const SystemTimePoint &requested_termination,
                                        std::chrono::seconds last_granted);

// Lifetime the camera granted, from a termination after now, in whole seconds
// rounded up. Termination times have one-second precision and now does not,
// so truncating would turn a short grant into zero, which means unknown.
std::chrono::seconds ONVIFGrantedLifetime(const SystemTimePoint &now, const SystemTimePoint &termination);

// Whether a failed Renew means the camera does not support renewal. gSOAP
// reports every SOAP fault as SOAP_FAULT; the reason is in the subcode
// (wsa:ActionNotSupported, ter:ActionNotSupported) or the fault string.
// subcode and fault_string may be null.
bool ONVIFIsActionNotSupported(int result, const char *subcode, const char *fault_string);

// Whether an alarm that went active at started has been up for max_seconds or
// longer at now. max_seconds of zero or less means no limit. For cameras that
// never send the alarm-off notification (refs #4561, #3802).
bool ONVIFAlarmExceedsMaxDuration(const SystemTimePoint &started, const SystemTimePoint &now, int max_seconds);

// One tt:SimpleItem from the Data part of an ONVIF event message. name is
// empty for a value found without one (ElementItem, legacy layouts).
struct ONVIFEventItem {
  std::string name;
  std::string value;
};

// The event note for an ONVIF alarm, from its topic, the Data items of the
// message and the Rule named in its Source (empty when there is none).
//
// Cameras say what they detected in different places: the topic (Reolink
// MyRuleDetector/PeopleDetect), an item name (Tapo IsPeople=true) or an item
// value (Ajax ClassTypes="Human Vehicle"). The note keeps all of them and drops
// only what is noise on every camera: the namespace prefix of each topic
// segment, a leading RuleEngine/, items that are empty or say inactive (by the
// same words as the alarm state), per-object ids, the value of items that say
// active, and generic State/LogicalState items that say active. So
// tns1:RuleEngine/TPSmartEventDetector/TPSmartEvent with IsPeople=true and
// Rule=MyRule gives "TPSmartEventDetector/TPSmartEvent IsPeople (MyRule)". A
// topic that reduces to nothing is used as it is. The word lists that drive
// this are at its definition.
std::string ONVIFEventNote(const std::string &topic, const std::vector<ONVIFEventItem> &items,
                           const std::string &rule);

// What cameras call an object, lower case, to the object class it is:
// "peopledetect" -> "person".
using ONVIFTagNames = std::unordered_map<std::string, std::string>;

// Adds an object class (AI_Object_Classes.ClassName) and its comma separated
// aliases (AI_Object_Classes.Aliases) to names, any case. An alias wins over a
// class name, so an alias can move a word to another class.
void ONVIFAddTagNames(ONVIFTagNames &names, const std::string &class_name, const std::string &aliases);

// The event tags for an ONVIF alarm: the objects it names, wherever the camera
// put them (the topic as Reolink PeopleDetect, an active item name without its
// "Is" as Tapo IsPeople, or classes in an item value, split on spaces and
// commas, as Ajax ClassTypes="Human Vehicle"), as the object classes names
// gives them, so they match the tags object detection sets. An alarm that names no known object
// (motion, tamper, an unknown detector) is tagged with the last topic segment.
std::vector<std::string> ONVIFEventTags(const std::string &topic, const std::vector<ONVIFEventItem> &items,
                                        const ONVIFTagNames &names);
#endif

// Forward declaration
class Monitor;

// A level alarm raised by one thread and sampled by a slower one.
//
// The ONVIF poll thread raises and clears the alarm as the camera reports a
// topic active or inactive; the analysis thread samples it once per frame. A
// momentary alarm -- a DetectedSound pulse that goes active then inactive
// between two analysis frames -- was raised and cleared on the raw level before
// any frame sampled it, so the event recorded no alarm frames (refs #5301). A
// motion alarm stays active for seconds and so was always sampled.
//
// raise() marks the level active and remembers that an activation is waiting to
// be seen. clear() drops the level. observe() is the analysis thread saying it
// has sampled the alarm. alarmed() stays true from a raise() until the level is
// down AND the activation has been observed, so a pulse is reported on at least
// one frame however short it was. observe() while the level is still up is a
// no-op on the outcome -- it stays alarmed until clear().
class AlarmLatch {
 public:
  void raise()   { active_.store(true, std::memory_order_release);
                   pending_.store(true, std::memory_order_release); }
  void clear()   { active_.store(false, std::memory_order_release); }
  void observe() { pending_.store(false, std::memory_order_release); }
  bool alarmed() const {
    return active_.load(std::memory_order_acquire) ||
           pending_.load(std::memory_order_acquire);
  }
  // The raw level, ignoring an unobserved pulse: whether a topic is active now.
  bool active() const { return active_.load(std::memory_order_acquire); }

 private:
  std::atomic<bool> active_{false};   // a topic is currently active
  std::atomic<bool> pending_{false};  // an activation not yet seen by the observer
};

// File the soap_log option writes to: one per monitor, inside the log directory.
std::string soap_log_path(const std::string &log_dir, unsigned int monitor_id);

class ONVIF {
  friend class Monitor;

 public:
  explicit ONVIF(Monitor *parent_);
  ~ONVIF();
  void start();
  bool isAlarmed() const { return alarm_.alarmed(); }
  void setAlarmed(bool p_alarmed) { if (p_alarmed) alarm_.raise(); else alarm_.clear(); }
  // The analysis thread has sampled isAlarmed(); release the latch so a
  // momentary pulse clears once it has been seen (refs #5301).
  void observeAlarm() { alarm_.observe(); }
  bool isHealthy() const { return healthy_.load(std::memory_order_acquire); }
  void setHealthy(bool p_healthy);
#ifdef WITH_GSOAP
  void setNotes(Event::StringSet &noteSet) { SetNoteSet(noteSet); }
  void setTags(Event::StringSet &tagSet) { SetTagSet(tagSet); }
#else
  void setNotes(Event::StringSet &) {}  // No-op without GSOAP
  void setTags(Event::StringSet &) {}   // No-op without GSOAP
#endif

 protected:
  Monitor *parent;
  AlarmLatch alarm_;
  std::atomic<bool> healthy_;
  bool closes_event;
  std::string last_topic;
  std::string last_value;

#ifdef WITH_GSOAP
  // SOAP context and proxies
  struct soap *soap = nullptr;
  _tev__CreatePullPointSubscription request;
  _tev__CreatePullPointSubscriptionResponse response;
  PullPointSubscriptionBindingProxy proxyEvent;
  std::string subscription_address_;  // Cached copy of response.SubscriptionReference.Address

  // Authentication
  void set_credentials(struct soap *soap);
  bool try_usernametoken_auth;

  // Retry handling
  int retry_count;
  int max_retries;
  bool warned_pull_auth_failure;

  // Subscription state
  std::string event_endpoint_url_;
  bool has_valid_subscription_;
  bool warned_initialized_repeat;
  std::unordered_map<std::string, int> initialized_count;

  // Configurable timeout values
  int pull_timeout_seconds;
  int subscription_timeout_seconds;
  std::string soap_log_file;
  FILE *soap_log_fd;

  // Subscription renewal tracking
  SystemTimePoint subscription_termination_time;
  SystemTimePoint next_renewal_time;
  std::chrono::seconds granted_lifetime;  // Lifetime the camera last reported granting, 0 if never
  bool use_absolute_time_for_renewal;
  bool renewal_enabled;
  time_t camera_clock_offset;  // Offset in seconds: our_time - camera_time

  // Alarm tracking
  struct AlarmEntry {
    std::string value;
    SystemTimePoint termination_time;
    SystemTimePoint started;  // when the topic went active; kept across re-triggers
    std::string note;         // ONVIFEventNote() of the message that raised it
    std::vector<std::string> tags;  // ONVIFEventTags() of that message
  };
  std::unordered_map<std::string, AlarmEntry> alarms;
  // The note and tags of the most recent activation, kept so SetNoteSet and
  // SetTagSet can still name the cause of a momentary pulse that has already been erased from `alarms`
  // by the time the analysis thread samples it (refs #5301).
  std::string last_alarm_note_;
  std::vector<std::string> last_alarm_tags_;
  ONVIFTagNames tag_names_;  // set before the polling thread starts, read only after
  bool expire_alarms_enabled;
  int max_alarm_duration_seconds;  // 0 = no limit
  int timestamp_validity_seconds;  // WS-Security timestamp validity window
  std::mutex alarms_mutex;

  // Thread management
  std::thread thread_;
  std::atomic<bool> terminate_;

  // Private methods
  void Run();
  bool InitSoapContext();
  void Subscribe();
  void WaitForMessage();
  void ProcessPullResponse(_tev__PullMessagesResponse &tev__PullMessagesResponse);
  void ClearAlarms();
  void SetNoteSet(Event::StringSet &noteSet);
  void SetTagSet(Event::StringSet &tagSet);
  void enable_soap_logging(const std::string &log_path);
  void disable_soap_logging();
  void cleanup_subscription();
  static bool interpret_alarm_value(const std::string &value);
  static bool parse_event_message(wsnt__NotificationMessageHolderType *msg, std::string &topic, std::string &value,
                                  std::string &operation, std::vector<ONVIFEventItem> &items, std::string &rule);
  static bool matches_topic_filter(const std::string &topic, const std::string &filter);
  void parse_onvif_options();
  void load_tag_names();
  int get_retry_delay();
  void update_renewal_times(time_t camera_current_time, time_t termination_time);
  void assume_renewal_times(const SystemTimePoint &request_time, const SystemTimePoint &requested_termination);
  bool is_renewal_tracking_initialized() const;
  void log_subscription_timing(const char* context);
  bool Renew();
  bool IsRenewalNeeded();
  bool do_wsa_request(const char* address, const char* action);
  void expire_stale_alarms(const SystemTimePoint &now);
#endif  // WITH_GSOAP
};

#endif // ZM_MONITOR_ONVIF_H
