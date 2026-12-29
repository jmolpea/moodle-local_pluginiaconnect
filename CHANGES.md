# Changes

## 0.6.0-dev (unreleased)

Alpha. Not for production sites. Decisions taken after the audit of 22-12-2026. Every new function is optional
and arrives switched off, on new sites and on sites that update; what is not optional is said where it applies.

Updating adds one column to the table of connections (the end date a connection was last warned about, empty
until a warning is sent), one notification ("A connection of mine with an AI assistant is about to end") and
one scheduled task ("Warn before connections end"), which does nothing while its setting is off.

### Connections

- A connection that can no longer be used nor renewed stops being shown as active, and the hourly clean-up task
  closes it as it closes the ones past their date (ended by the site). This is the connection left unused for
  longer than "Connection idle time" (30 days unless the site changed it): its renewal key ran out, the assistant
  gets a refusal and the person has to connect again, but "My AI connections" and the administrator's list went
  on showing it as active until the date of the connection, months later. The same goes for a connection made
  without permission to renew once its only key runs out. A connection in use is never affected, and one with a
  change waiting for approval inside the site is kept until that wait is over. This is a correction and is
  always on. On a site that updates, the first run of the task closes the connections that were already in
  this state.
  The task closes such a connection once it has been without any key for a minute, and looks at each one again
  just before closing it: a renewal that is being answered at that moment is never cut.
- New setting "Warn before a connection ends", off by default. When it is on, the owner of a connection gets a
  notification of the site about a week before the connection ends, either because its date arrives
  ("Connection lifetime") or because it has gone unused ("Connection idle time"); the text says which, with the
  date, and what to do. One notification for each connection and end date: a connection that is used again and
  later goes unused again may be warned about again. Each person can switch the notification off in their
  preferences. It is sent by a new hourly task, only while the connector is on, at most 200 in one run (the
  rest in the next), never to suspended or deleted users, and not for connections whose whole life is a week or
  less. The end date warned about is kept in the connection, is part of the export of a user's data and is
  deleted with the connection.
  When both ends fall inside that week, the one that comes first is announced, with its own text; the date of
  the connection is announced later, if the connection is used again.
  Lack of use is only announced once the connection has really gone a week without being used: with a
  "Connection idle time" shorter than two weeks that warning arrives less than a week ahead, and with a week
  or less it is not sent.
  A connection that the person replaced, by connecting the same assistant again from the same application,
  gets no warning while the newer connection can be used: it runs out by itself and there is nothing to do.

- Somebody who connects again after the site closed their connection finds the boxes of the consent page as
  they had them. The page ticks the areas of the connections that are still open; a connection left unused
  used to stay open until its date, months later, so it kept its boxes ticked, and now that the clean-up
  closes it they would start empty. When there is no open connection with that application (same address
  and, through the gateway, same assistant), the page now takes the areas of the last one that ended, but only
  if the site ended it by itself: it ran out, or the site withdrew it for a reason of its own, such as a change
  of password (the connector records who ended a connection, not why). If the person disconnected it, or an
  administrator or the application closed it, every box starts empty, as before. Nothing is approved by this:
  the person still sees the page and decides. Closed connections are kept 30 days; after that the boxes start
  empty.

### Privacy

- New setting "Leave the person's name out of the connection details", off by default. "Get connection info",
  which an assistant can call on its own, returns the full name of the connected person; with the setting on
  it returns it empty, to the assistant and to the gateway that carries the answer. The definition of the
  action does not change. It only affects that answer: the name still appears in the answers of other actions
  where it is part of what was asked for (a list of participants, a forum post, a message). The consent page
  says which of the two applies on the site, and the privacy registry and the README say that the name is
  included unless the site left it out. With the setting off the consent page now says that the site tells
  the assistant the person's name when it asks which account it is connected to; it used to say only that the
  answers could include it.

### Administration

- "Diagnostics" has a new row, "Scheduled tasks of the connector". The row "Cron" already warned when the cron
  of the site had not started for ten minutes; it could not see that cron runs while one of the tasks of the
  connector is disabled, failed on its last run or is not getting its turn. The new row names each task in
  that state: the hourly ones after three hours without running, the daily one after two days and an hour; a
  task that has never run is given that long after an installation or an update, and meanwhile the row says
  that it has not run yet. The task that warns before a connection ends only counts while that warning is
  switched on. It is a warning, not an error: calls of an assistant are checked against the dates at the moment
  of the call whatever the tasks do. The row "Cron" now says what depends on it. The row is information and is
  always shown.
- "Actions by profile" has a second button, "See what changes before saving". It saves nothing: it shows the
  actions that would be switched on and off, with the profiles that gain or lose each one, and the extra steps
  that would change, compared with what is saved at that moment. From there the administrator saves exactly
  those changes or goes back to the form with them still chosen. If somebody else saved in the meantime, the
  comparison is shown again instead of saving. The comparison and the saving use the same calculation, so
  what is listed is what is written. "Save changes" works as before; nothing changes for who does not press
  the new button.

### Actions

- New action of the course-building connection, "Check course dates" (pilot), which only reads. Like every
  action added after the first version it is switched off for every profile until an administrator switches
  it on in "Actions by profile"; it needs the teacher profile and permission to edit the course. It lists the
  dates a course still carries from an earlier run, typically after it was copied, that are earlier than
  today (or than the start of the course, when that is later), telling the ones that close something to
  students from the ones that are only a reference: the end date of the course; the "until" date of the access
  restriction of sections and activities; the date an activity is expected to be completed by; due, cut-off
  and grading dates of assignments; closing dates of quizzes, choices and feedback; due and cut-off dates of
  forums; the ends of submission and assessment of workshops; the deadline of lessons; and the end of
  enrolment of each enrolment method. Given a number of days it also returns each date moved by that many
  days. It never changes a date: that is done with the existing actions, each with its confirmation or
  approval, which the answer names for each date (none for the deadline of a lesson or for activities of a
  type the connection does not edit, and none when the connection that asks cannot use that action at that
  moment: it is switched off for its profile, the person did not approve changes, or the site is in read-only
  mode). Names of courses, sections and activities come as the site shows them, through its filters: a name
  written in several languages comes in the language of the person. A subsection is listed once, as the
  activity it is, not also as a section. It does not read opening dates, the own dates of other types of
  activity (it names the types it left out), overrides for users or groups, dates of individual enrolments,
  dates inside nested conditions of an access restriction (it counts them) or dates of the gradebook and the
  calendar. In a course that is already running it also lists activities closed on purpose. The catalogue has
  151 actions (102 that read); the course-building connection has 15.

## 0.5.1-dev (unreleased)

Alpha. Not for production sites. Corrections after the internal audit of 22-12-2026. No table, setting,
permission, action or stored value changes; nothing has to be done after updating.

### Privacy

- The export of a user's data now tells apart the dates of a connection and the dates of each of its tokens.
  A connection gains the date it ends by itself (it used to be missing, although "My AI connections" shows it)
  and the address of the connection it was made for. Each token still on record gains when it was exchanged for
  a new one and when it was cancelled, next to when it was issued, when it expires and when it was last used. A
  date that never happened is exported empty, never as 1970. Token hashes, codes and the encrypted pair of the
  retry window are still never exported. The fields that already existed keep their names.
- The export also includes the approvals of a connection that are still on record (they last a minute and are
  removed within hours), without the code or the proof sent by the application, and each call names the
  application that made it and how long it took. These rows were declared and deleted, but not exported.
- The export reads the tokens and the applications of all the connections in two queries instead of two per
  connection.
- The description of the gateway and of the assistant in the privacy registry, the consent page and the README
  no longer read as if nothing that names the user ever reached them. The pseudonymous identifier identifies the
  connection; the answers carry what the action returns, which can include the user's name ("Get connection
  info" returns it) and personal data of other people the user may see. The consent page says so, with the
  provider and, when it is used, the gateway, before the first choice of the form instead of after the lists
  of actions.

### Connections

- A connection past the date it ends by itself is no longer shown as active while the hourly clean-up task
  has not marked it yet (or for ever, on a site whose cron does not run). "My AI connections", the total, the
  rows and the filter of applications of the administrator's list, and the link in the user's preferences when
  the connector is off, now apply the rule every call of an assistant is checked with. The assistant could not
  use such a connection before either: only the pages were wrong. Reading never changes a row.
- "All of this user" and "All of this application" report the number of active connections they closed.
- A pending change can no longer be approved at the very second its connection ends (it was accepted for one
  second more than a call of the assistant).

### Approval of changes

- When the situation on the site changed between showing a change and approving it, the page showed the new
  description and asked again, but the form sent the old one again: every further "Approve" got the same
  warning, and the change could only be approved by opening the page again. The form shown after the warning
  now stands for the description on screen. What the server compares is still what the browser sent.

### Screens

- "My AI connections" shows the changes waiting for approval first, the one that expires soonest at the top
  (they were below the list of assistants, newest first). Nothing is approved from the list.
- The approval page gives who asked for the change and when the request expires right below the description,
  before the name of the action. The buttons and the texts are the same.
- The administrator's list of connections names what will be disconnected (the user or the application, and
  the number of active connections) before doing it. If that number changed while the administrator was
  deciding, nothing is disconnected and the question is asked again; if nothing active is left, the page says
  so. Each button of a row carries the user and the application in its accessible name.
- The settings page warns, below the list of administrators, while the administrator profile is allowed and
  the list is empty: every site administrator may then connect with it. It describes what is saved.
- "Actions by profile" says, under each of its two titles, how many actions the section has and how many are
  switched on for at least one profile.
- The wide tables ("My AI connections", the administrator's list and the audit report) scroll sideways inside
  a named region that takes the keyboard focus; long names and addresses wrap instead of widening the page.
  The diagnostics table has a caption for screen readers, and links that open a new tab say so.

### Documentation

- The README described version 0.2.0: 46 actions and "no action deletes anything". It now gives the four
  connections with the number of actions of each (150 in the catalogue: 101 that read, 16 with two-step
  confirmation and 33 with approval) and says what "Delete built item" may delete, with approval, and when
  the recycle bin applies. A test keeps those figures equal to `catalog/tools.json`.

## 0.5.0-dev (unreleased)

Alpha. Not for production sites. Amendment 4 of the specification: building a course from an instructional
design.

- A whole course plan (course or new course, settings, general section, sections, activities with access
  restrictions, completion, add-ons and quiz questions, enrolment methods) is checked with "validate course plan",
  which lists every problem with the path of the field, and applied with "apply course plan" after approval on the
  site, all or nothing. A plan on a new course (manager profile) creates it hidden and makes it visible last, if
  asked. Guest access or a course invitation that the site's defaults already gave the new course is set up and
  switched on instead of refused.
- Course settings, sections and activities are refined afterwards with two-step confirmation: update course
  settings, create and update section, create and update activity (common fields, the fields of the type, add-ons,
  moving it), add quiz questions (multiple choice, true/false, short answer, numerical, matching, essay,
  description; refused once the quiz has attempts). Enrolment methods (self, cohort, guest, course invitation) are
  added and changed with approval.
- Activity types of the core: page, URL, label, book, assignment, quiz, forum, choice, feedback, glossary, lesson,
  workshop and, from Moodle 5.0, subsection. No type that needs a file. HTML is cleaned by Moodle.
- The Pluginia plugins declare their own types (AI Roleplay, AI Viva, Peer Review Studio, AI Live Session,
  Decision Arena) and add-ons (Forumia on forums, AI Tutor on assignments) through version 2 of the extension point,
  open from their versions of 14-12-2026. "List activity types" tells the assistant what each one is for and its
  fields, as a flat list in which a nested field is named by its path (`chapters[].title`).
- "Get course structure" returns a course ready to edit, with what the connector built and what holds data of users.
  "Delete built item" deletes, with approval, only a section, activity or enrolment method the connector created and
  that holds no data of users.

- A fourth connection, the course-building connection (`mcp_build.php`), with its own OAuth resource and metadata
  (`oauth.php/resource-metadata-build`). A connection made for it is refused by the other three and the other way
  round; codes and refresh tokens never cross. The complete connection also serves its actions.
- Fourteen actions registered for it, all switched off until the administrator switches them on: list activity
  types, get course structure, get build action status, validate course plan, apply course plan, update course
  settings, create and update section, create and update activity, add quiz questions, add and update enrolment
  method, delete built item. "Get build action status" reports the changes of this connection waiting for
  approval. "Delete built item" is the only action that removes anything, and only what the connector itself
  created (E4-2).
- New permissions `build.read` and `build.write` (teacher and above), in a new area "Course building" that the user
  ticks on the consent page.
- When its actions are switched on, the course-building and the complete connections tell the assistant how to
  build a course (`instructions`): list the activity types, validate the plan, apply it, then refine.
- New table `local_pluginiaconnect_built`: which sections, activities and enrolment methods the connector created,
  in which course, for which user and through which approved change. It is declared to the privacy API (exported;
  on deletion the records stay but no longer name the user) and is cleared when the course is deleted.
- Version 2 of the extension point for the Pluginia plugins: `activity_types` and `activity_addons` in
  `db/pluginiaconnect.php`, with the base classes `activity_type` and `activity_addon`. A module may only declare
  its own type; only Forumia (on forums) and AI Tutor (on assignments) may declare an add-on. Their settings may
  take text written by the teacher (instructions, rubrics, criteria), with a maximum length, never keys, secrets,
  passwords, tokens, endpoints, licences or prompts. Each component opens them from a minimum version of its own.
  Version 1 keeps working.
- Requests to the course-building and the complete connections may carry up to 4 MB when they call an action of
  the course-building connection (a whole course plan, up to 2 MB of arguments); every other request keeps the
  limit of 256 KB on every connection.
- The argument checker understands nested objects, lists of objects, enumerations of numbers, nullable values,
  patterns and, below the top level, dates and web addresses, and names the failing value by its path (for example
  `sections[2].activities[0].settings.grade`). Messages of the existing actions do not change.
- The approval page keeps the line breaks of the summary of a change.
- The four caches of the plugin have a name on the cache administration page (Moodle Marketplace review, issue #4).

## 0.4.1-dev (unreleased)

Alpha. Not for production sites.

- A third connection, the complete connection (`mcp_full.php`), serves the actions of the standard and the
  extended connections together, for assistants that connect a single server per application (ChatGPT). It is
  an OAuth resource of its own, with its own metadata (`oauth.php/resource-metadata-full`): a connection made for
  one of the three addresses is refused by the other two, and its codes and refresh tokens cannot be redeemed for
  them. Every action keeps its own rules (profile, scopes, the switches of the site, two-step confirmation or
  approval on the site). It is the documented exception to the ceiling of 71 actions per connection; the standard
  and the extended connections keep it. No action, setting or table changes.
- On the complete connection, "Get pending action status" reports the actions of the standard connection and
  "Get extended action status" those of the extended one.
- The consent page and "My AI connections" name the complete connection.

## 0.4.0-dev (unreleased)

Alpha. Not for production sites. Amendment 3 of the specification: the extended connection and the
new actions of the standard one.

### Amendment 3, phase 1

- Twenty-two new actions, all switched off until the administrator enables them. Site reports, for managers
  and administrators: list custom reports, read the rows of one (saved conditions only, every row counted
  against the exposure budget), describe the report sources, create a custom report (name, source and
  columns only; no audience, schedule, conditions or filters; never changes an existing report), browse
  users, task runs and cohorts, and the state of automated backups. Course reports for teachers: views per
  activity, insights, AI usage (Moodle 5.x only; not offered on 4.5), groups, assignment status, gradebook
  and completion criteria. Student reads of their own data: calendar, assignment status, quiz attempts
  (marks only when the review options show them), activity content (pages, books, links by host only, file
  names), course contacts, glossary search, lesson, H5P and SCORM results, badges and learning plans.
- Students may now read forums (list forums, list and read discussions) with every rule of the forum: groups,
  timed discussions, private replies and Q and A forums. Posting stays with teachers.
- New scope `reports.write` (managers), granted with the "Course reports" area.
- An action can declare that it needs a part of Moodle that not every version has; where it is missing the
  action is neither listed nor run.
- No connection sees more than 71 actions (base catalogue plus extension actions), checked by a test.

### Amendment 3, extended connection, fourth batch

- Thirty-three new actions on the extended connection only (`mcp_extended.php`), all switched off until the
  administrator enables them; the standard connection keeps exactly its 71 actions. Teacher reports: lesson,
  SCORM and workshop overviews, aggregated feedback results (never who answered nor free texts), entries
  waiting for approval, course badges, a student's competencies, a participant's course profile (never the ID
  number) and course notes (personal notes only to their author). Manager reads: courses of a category, course
  requests, course custom fields, enrolment methods (never the key), role assignments, cohorts and their
  members, a user overview (never the ID number, IP address or authentication method), site badges and
  competency frameworks. Administrator reads: configuration change log (never the values), available updates
  (never runs a check), cron state, a fixed configuration summary, unconfirmed accounts, accounts that never
  logged in, site administrators, the security state of an account (never a secret) and event monitoring rules
  and prediction models (read only).
- Four new changes, always with approval on the site: approve a glossary entry or a database record (or
  withdraw the approval, which hides it; nothing is deleted), create an empty cohort, and add one user to a
  cohort, whose approval page lists every course the cohort enrols in and which is refused when any of them
  gives a role other than teacher or student or a plugin manages the cohort.
- Tests: the standard connection is pinned to its exact 71 actions, and the 71 ceiling of each connection is
  counted from the registry, extension actions included.

### Amendment 3, extended connection, fifth batch

- Fifteen more actions on the extended connection only, all switched off. Reads: the user's own notifications
  (subject, short extract, read or not; never private messages), data requests for the privacy officer, how
  many users accepted each policy (totals only) and the accessibility toolkit results already computed (never
  starts an analysis). A status action of its own for the changes requested through the extended connection.
- Ten new changes, always with approval on the site, one student of the course per call, never the user
  themselves nor an administrator: create a group or a grouping, add a student to a group, add a group to a
  grouping, override the completion of an activity, mark the course completion criterion of the teacher's
  role, add a course or group calendar event, write a course or personal note about a student, set a grade in
  a manual gradebook item, and change the dates of a manual or self enrolment (managers).
- Six new scopes used only by the extended connection, each with its own box on the consent page:
  notifications, privacy, groups, completion, calendar and notes. The standard connection advertises none.

### Amendment 3, extended connection, sixth and seventh batches

- Twenty more actions on the extended connection only, all switched off until the administrator enables them,
  every change with approval on the site: the user's own private conversations (list and read; replies only in
  one-to-one conversations), account administration (confirm an account, resend the confirmation e-mail,
  unlock an account, update profile fields that are not locked), privacy requests (deny a request, approve a
  data export), move a course to another category, enable or disable an enrolment method, approve a course
  request, a site announcement, award a badge and a message to a cohort (at most 50 members).
- New areas on the consent page of the extended connection: "Administration of accounts", "My private
  conversations" and "Badges". The extended connection has 68 actions, 27 of them changes.

### Amendment 3, review fixes

- Reports never return e-mail addresses unless "Show e-mail addresses" allows it, custom profile fields outside
  "Profile fields", ID numbers, phone numbers or addresses: such columns are withheld from rows and refused when
  a report is created. With "Include hidden courses" off (the default), reports on sources with courses are refused.
- The consent page only pre-ticks areas granted on the same connection (and, through the gateway, to the same
  assistant).
- Notifications, course requests, enrolment method names, feedback analysis (at least 2 responses per group in an
  anonymous feedback), grade history (no totals without "view hidden grades"), pending entries (only databases that
  require approval) and several other reads follow the connector scope and core rules more closely.
- Changes that would change nothing are refused instead of creating an approval request. Badges need "earn badge"
  and an active enrolment; cohort members, enrolment methods and dates are refused when meta courses or category
  enrolments would extend the change beyond its summary; replies only in one-to-one conversations.
- The daily limit of 200 message recipients now also applies per user across connections.

## 0.3.0-dev (unreleased, first part)

Alpha. Not for production sites. Amendment 2 of the specification, block C and the extension point.

- Fifteen new actions, all switched off on new and upgraded sites until the administrator enables them in
  "Actions by profile", reads included: course activity log (31 days at most, never addresses or anonymous
  events), activity participation, completion per activity, quiz attempts (no questions or answers), course
  progress summary (figures only), overdue submissions (with overrides and extensions), forums (list, read
  discussions, participation summary), site activity (sign-ins, course views and active users, counts only),
  failed tasks (redacted output excerpt, withheld when it looks like a secret) and site checks; and two
  changes: start a forum discussion and reply to a forum post, always as the connected user, confirmed in two
  steps, at most "Forum posts per day" per connection. Separate groups apply to every report.
- The 22 read actions of version 1.0 keep their default (on); every action added later starts off.
- Five new scopes (reports, forums, extensions) granted by area: the consent page shows "Additional areas"
  with one box each, empty unless the user already granted it to that application.
- Extension point for whitelisted Pluginia plugins (`db/pluginiaconnect.php`, classes in
  `classes/pluginiaconnect/`): fixed whitelist with a reserved name infix per plugin, minimum version,
  validation of every entry against the permanent prohibitions (no deletion, no acting as another user, no
  secrets, prompts, licences, models or costs, closed values only for writes), and a catalogue file per
  plugin (`cli/export_catalog.php --component=...`). Refused entries are listed on the Diagnostics page.
  First plugin: Pluginia Analytics 1.2.0.
- New limits "Forum posts per day" (20) and "Days per log query" (31).
- "Create course" and "Enrol users in course" now carry `destructiveHint: true`, like every other action that
  changes data, as the assistant directories ask. Nothing else changes: no action deletes anything.
- Tests: static analysis of the code of every tool and extension for forbidden calls, the prohibitions on
  the base catalogue and on every loaded extension, factory defaults, and the extension loader.

## 0.2.0 (unreleased)

Alpha. Not for production sites.

- Gateway registration: the licence key is optional. For now the Pluginia Connect gateway is free and
  needs no key, so the administrator leaves the field empty; a key typed anyway is still checked for
  length and sent. Everything else is unchanged: the declarations, the proof that the site controls its
  address and the removal from the gateway.
- New setting "Permissions an assistant asks for when it connects" (Sign-in and tokens). By default the
  site now advertises, in the 401 challenge and in `scopes_supported` of its metadata, every scope with at
  least one action switched on for an allowed profile (no scope that changes data in read-only mode), not
  only the four basic read scopes. Claude asks for exactly the scopes of the challenge and never for more,
  so until now the consent page only offered "Read only" and the actions of teachers, managers and
  administrators were out of reach. The consent page still cuts each connection down to the chosen profile
  and access level. "Basic reading only" keeps the previous behaviour. The metadata documents are no longer
  cached for five minutes. Users connected before the change disconnect and connect the assistant again.
- The nine actions that change something: save assignment grade, post course announcement, send message to
  participants, set activity visibility, update assignment dates, enrol users in course, set enrolment
  status, create course and set user suspension. All of them are switched off after installing or upgrading:
  the administrator enables each one per profile on the "Actions by profile" page.
- "Unenrol users from course" replaced by "Set enrolment status" before any release: it suspends or
  reactivates the manual enrolment of named users and nothing is deleted. The enrolment, the roles, the
  groups, the grades and the submissions of a suspended user are kept, and the answer gives the previous and
  the new status of each user. It needs the capability to manage manual enrolments and the user's approval
  on the site, and never acts on the enrolment of the connected user. Upgrading clears what a site had
  stored for the old action; the new one arrives switched off.
- No action of the catalogue deletes anything or acts in the name of another user. Tests now fail if an
  action is added whose name says it removes something or that takes an author or sender.
- No change is applied on its first call. Depending on the action and on the site, a change needs a
  confirmation token (two-step confirmation) or the user's approval on a page of the site.
- New page: approval of a change requested by an assistant, linked from "My AI connections" and from a
  notification the user can switch off. The change is authorised again when it is approved.
- Changes requested by an assistant that can run unattended always need approval on the site.
- Idempotency keys for the actions that change something, at most five changes waiting per connection, and a
  daily number of message recipients per connection.
- "Get pending action status" also returns the outcome of an approved change.
- "List submissions to grade" says when a very large course was only partly examined (`scan_incomplete`).
- Fix: announcements and grade feedback are now cleaned of hidden text from the stored text. They were
  cleaned from text the site had already filtered, which no longer carried the styles that mark hidden text.
- Fix: on Moodle 5.2, with marker allocation, the assignment actions failed with an internal error for a
  marker (5.2 keeps allocations in their own table but without optional markers, which came in 5.3).
- Catalogue: 31 actions.
- Second security review (details in the gateway repository, `docs/reviews/security-review-phase3.md`):
  - The assistant named when a connection is made through the gateway is now confirmed by the gateway at the
    token endpoint (`pc_actor_id`). A value dropped or changed in the browser no longer becomes a connection.
  - Assignments: the group mode of the activity, not of the course, decides whose submissions a teacher sees,
    and marker allocation now limits the reading actions as well as grading, on every supported version.
  - "Save assignment grade" no longer touches the marking workflow state, shows the feedback text in full
    before it is saved, and refuses a locked, overridden or read-only grade instead of reporting success.
    Saving a grade without feedback no longer raises a warning when feedback comments are enabled.
  - Course summaries returned by "Search courses" are cleaned of hidden text from the stored text. A text
    that carries its own style sheet is not returned: a note says to read it on the site.
  - A confirmation token applies the change that was summarised: if the data changed meanwhile, a new
    summary and token are returned and nothing is applied.
  - "Enrol users in course" refuses users whose manual enrolment is suspended or limited in time, and the
    summaries of enrolments, enrolment changes and messages show the user id next to each name.
  - The redirect address shared by all Microsoft 365 Copilot plugins is refused in direct mode whatever the
    list of allowed addresses says.
  - Smaller fixes: stealth activities in course progress, row order under anonymous marking, names in
    summaries counted against the hourly limit of records about other people, error messages that named the
    course of an activity, date order against "Remind me to grade by".
- Verification pass of that review:
  - Hidden-text removal: a style sheet anywhere on the course page, or in any summary of a search result,
    withholds every text of that page; repeated style declarations hide the text when any of them would;
    images, ruby fallbacks, meters and other elements that show no text are dropped; more hiding classes of
    the theme are recognised; smaller thresholds for tiny, faint, clipped and squeezed text. A text in
    which a moved element could cover the rest is withheld as a whole, with a note to read it on the site.
  - Assignment instructions and online-text submissions go through the site filters before cleaning, so a
    multi-language text gives only the reader's language.
  - A hidden activity, an activity of another course and an identifier that does not exist give the same
    answer. Participant numbers under anonymous marking are handed out in random order.
  - The refusal of an enrolment that would be reactivated gives user ids only.
  - Privacy metadata declares every stored field.
- Third security review and local penetration test (details in the gateway repository,
  `docs/reviews/security-review-phase5.md` and `docs/reviews/pentest-local.md`):
  - Token endpoint: only failed client authentications count towards the temporary block of a client
    and address. Refused codes and refresh tokens no longer do, so requests made on behalf of third
    parties cannot stop the token exchange of a site.
  - Every limit is counted under a lock, the ones of the reading actions and the one per address
    included, and calls that return records about other people take turns per connection, so the
    limits and the hourly budget hold when calls are sent at the same time.
  - "List course participants" names only the roles the user may view or assign in the course, and
    shows group membership as the visibility setting of each group says for that user.
  - Hidden-text removal: font size and opacity are reckoned along the whole chain of enclosing
    elements; background images, blend modes, percentage margins and margins that cannot be measured
    hide the text they apply to; more hiding classes of YUI, of the Moodle dialogues and of
    Bootstrap 5 are recognised, and clipping classes count as the overflow style.
  - A call that lacks a scope is answered with HTTP 403 and the `insufficient_scope` challenge. It
    was sent as 401.
  - "Post course announcement" refuses a subject with markup when the change is requested, with a
    message that says what to correct, instead of failing when it is confirmed.
  - Catalogue: every object of the output schemas is closed (`additionalProperties: false`), the
    states, error codes and profiles are enumerated, and links must be https addresses (or
    `http://localhost` on a development site).
  - Editing the permissions of a role, or editing or deleting a role, drops the cached profiles of
    every user at once.
  - The fingerprint of the request kept in the audit record is keyed with a secret of the site.
    Earlier rows keep the fingerprint they were stored with.
  - The consent page offers "Read and changes" only when at least one action that changes something
    is switched on for a profile the user can choose.
  - The settings page links to the configuration manual.
- Fix: applying filters on the audit report raised an error (the date fields of the form clashed with the
  parameters of the address). Found by the Behat run.
- Tested as well on MySQL 8.4 and MariaDB 11.4 (Moodle 5.3), with Behat on both supported versions, and
  through install, upgrade, uninstall and reinstall on a throwaway site.

## 0.1.0 (unreleased)

First alpha. Not for production sites.

- OAuth 2.1 authorization server inside the plugin: authorization code flow with PKCE (S256),
  consent page, token endpoint with refresh token rotation, client registration and revocation.
- MCP endpoint over Streamable HTTP, stateless, tools only.
- Profiles (student, teacher, manager, administrator), scopes and site policy. Every call is
  checked against the user's real capabilities.
- Audit record of every call, without request details or returned content.
- Settings, capabilities, scheduled clean-up tasks, Privacy API provider.
- Diagnostics page.
- The 22 read-only tools of the catalogue. For any user: `get_connection_info`,
  `list_my_courses`, `search_courses`, `get_course_outline`, `list_upcoming_deadlines`,
  `get_assignment_details`, `list_course_announcements`, `get_my_grades`,
  `get_my_course_progress`, `get_pending_action_status`. For teachers: `list_course_participants`,
  `list_submissions_to_grade`, `get_submission`, `get_course_grade_summary`,
  `get_course_completion_report`, `list_inactive_participants`. For managers: `list_categories`,
  `get_course_enrolment_summary`, `find_users`. For administrators: `get_site_status`,
  `list_scheduled_tasks`, `list_installed_plugins`.
- Limit on how many records about other people a connection can read per hour, with an event
  when it is reached. Group mode, anonymous marking and the site rules on identity fields are
  respected by every tool that returns other people's data.
- No tool changes anything yet.
- Emergency command `cli/revoke_all.php`.
- "My AI connections" page in the user preferences: connected assistants, the last 50 calls made
  in the user's name, and disconnecting with confirmation. A notification is sent to the user
  when a new connection is created; it can be switched off in the notification preferences.
- Administrator pages: connections of the site (disconnect one, all of a user or all of an
  application), audit report with filters and CSV export, and the matrix of actions by profile.
- Registration of the site with the Pluginia Connect gateway and its removal, with a domain
  verification endpoint that only answers while a registration is in progress.

Changes after the independent security review of this version (no critical or high findings):

- Token and revocation endpoints: failed attempts are counted per client and address, so junk
  requests that name a client can no longer lock it out for everybody.
- The connect capability and the excluded cohorts are checked again on every call and on every
  token renewal; a user who may no longer connect loses the connection at once.
- Hidden-text removal rewritten: colour contrast against the inherited background, sizes in any
  unit, CSS escapes, off-screen positioning, clipping, transforms and the whole family of hiding
  classes. Anything the plugin does not understand is removed.
- A call whose audit record cannot be written returns an error and no data.
- Activities not shown on the course page are no longer listed to students; hidden grades no
  longer show when they were given.
- Every authenticated call counts against the limits, denied ones included; the MCP endpoint has a
  limit per address; the limits refuse calls when their counters are unavailable.
- Application metadata downloads are limited per address, failures are remembered for five
  minutes, the site proxy is never used for them and the size limit is enforced while downloading.
- Switching a registration method off, untrusting a domain or removing a redirect address stops
  the existing connections of those applications.
- The retry data of token renewal is cleared within a minute of its window.
- Output fields follow the profile the user really holds in the course, and the write capability
  is checked in the course a change is made in.

Not in this version: tools that change anything (the connector refuses every write), the rest of
the read-only tools, confirmation and approval of changes, and registration with the Pluginia
Connect gateway. The MCP endpoint speaks protocol revisions 2026-07-28, 2025-11-25 and 2025-06-18.
