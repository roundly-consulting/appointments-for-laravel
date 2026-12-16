# Changelog

All notable changes to `appointments-for-laravel` are documented in this file. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## Unreleased

## 2.1.0 - 2026-12-16

### Fixed

- Bookings past 2038-01-19 store on MySQL / MariaDB. The new migration
  `0004_store_appointment_instants_as_datetime` turns every instant column (`starts_at`, `ends_at` and
  both tables' `created_at`, `updated_at`, `deleted_at`) from `TIMESTAMP` into `DATETIME`, keeping the
  stored values; PostgreSQL and SQLite are unchanged. Publish the migrations again
  (`appointments-migrations`) and run `php artisan migrate`. CI now runs the suite on MySQL too.
- A duration over a year (525 600 minutes) is refused with `InvalidScheduleException` when booking or
  rescheduling.
- A status transition is decided on the stored row under the scheduling lock, so a stale copy (or a
  cancel committed meanwhile) can no longer be overwritten by `confirmed`; the approvals status sync
  does the same.
- A listener that fails after a booking or move was committed is reported instead of thrown, so a
  caller never retries a write that already happened.
- The participants migration now runs on MySQL: its three-column unique index has an explicit name
  (`{table}_participant_unique`), because the derived one was over MySQL's 64-character limit.
- Racing reschedules of one person into one slot no longer all pass on MySQL: the move locks its
  participants before any plain read, so its conflict check no longer runs on a snapshot taken
  before the lock wait.
- A reschedule of a stale model instance moves the row as stored: it no longer leaves the row
  unmoved (or with the stale duration), and `AppointmentRescheduled` carries the stored previous
  start. `AppointmentsFake` records reschedules and transitions from the stored row too.

## 2.0.0 - 2026-11-07

### Changed

- **Breaking:** requires Laravel 13; Laravel 12 is no longer supported. Upgrade the application to Laravel 13 before updating.
- Requires the 2.x releases of the Roundly packages it builds on (their Laravel 13 releases).
- Maintenance: tested on PHP 8.4, 8.5 and 8.6; the test suite runs on Pest 5.

## 1.1.2 - 2026-10-17

### Fixed

- Factories build the configured model when a host swaps it.

## 1.1.1 - 2026-10-11

### Changed

- Maintenance: requires the latest roundly packages — package-toolkit `^1.3.0`, approvals `^1.2.3`,
  contacts `^1.1.1`, enums `^1.1.0`, geolocation `^2.0.3`, reviews `^1.1.0`; dev: testing `^1.2.1`.

## 1.1.0 - 2026-10-06

### Changed

- Requires `roundly-consulting/geolocation-for-laravel` `^2.0`. If your app uses geolocation's
  Google distances, enable the Routes API on the key in `GOOGLE_MAPS_API_KEY`.
- Documentation: the README hero image loads from an absolute URL, so it renders on Packagist and
  other sites.
- Maintenance: `composer.json` `homepage` and `support.docs` point at the package documentation
  site.

## 1.0.0 - 2026-10-03

Initial public release.

### Added

- Appointments with start, duration or end time and a time zone, scheduled through the fluent
  `Appointments::schedule($name)` builder or `Appointments::create(AppointmentData)`, backed by an
  injectable `AppointmentManager` and one action per operation — facade, dependency injection and
  the raw action run the same code. Times are stored as UTC whatever `app.timezone` is; each
  appointment keeps the zone it was booked in. A booking is written in one transaction.
- `Appointments::for($appointment)` handle: `reschedule()`, `transition()`, `confirm()`,
  `cancel()`, `complete()`, `decline()`, `markNoShow()`, `ics()` and `participants()`.
- Participants of any Eloquent model with roles, via a polymorphic relation and the
  `HasAppointments` trait; `for($appointment)->participants()->add()/remove()/has()/all()`
  (`AttachParticipantAction`, `DetachParticipantAction`) with a duplicate guard
  (`DuplicateParticipantException`), an opt-in conflict guard, cross-appointment refusal
  (`ParticipantNotFoundException`) and restore-on-re-add.
- Guarded status lifecycle; the model shortcuts `confirm()`, `cancel()`, `complete()`,
  `decline()`, `markNoShow()` and `transitionTo()` go through the manager.
- Double-booking detection: `Appointments::conflicts()` / `isAvailable()` and the opt-in
  `preventConflicts` guard on create, reschedule and participant add, race-safe under row locks.
- Recurring series (`RecurrenceData`, `createRecurring()` on the builder and the facade),
  all-or-nothing and expanded in the appointment's timezone, and `Appointments::occurrences()` to
  preview a rule without writing.
- Query scopes `upcoming()`, `past()`, `between()`, `overlapping()`, `withStatus()` and
  `forParticipant()`.
- Standards-compliant calendar export: `Appointments::for($appointment)->ics()` / `toIcs()` for
  one appointment, `Appointments::ics($appointments)` for a feed, with a UID built from each
  appointment's stored `uuid`.
- Events for appointment create, update, reschedule and status changes, and participant changes,
  dispatched after the surrounding transaction commits.
- `Appointments::fake()`: a recording `AppointmentsFake` (a manager subtype, so injected managers
  get it too) that sees every write — including builder, handle and model-shortcut calls — with
  `assertScheduled`, `assertRescheduled`, `assertTransitioned`, `assertParticipantAdded`,
  `assertParticipantRemoved` and their `assertNothing*` / `assertNo*` counterparts.
- Venue location with `located()`, `distanceFrom()` and `withinRadius()`, built on
  geolocation-for-laravel.
- Guest contact e-mail and phone on a booking, built on contacts-for-laravel.
- Booking approval workflows (quorum, stages or a named preset), built on approvals-for-laravel,
  and the `appointments:expire-approvals` command, which lapses expired appointment approvals only.
- Post-visit reviews with verified attendance and rating summaries, built on reviews-for-laravel.
