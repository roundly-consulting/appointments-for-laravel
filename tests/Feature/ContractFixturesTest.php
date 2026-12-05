<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\Appointments\DataTransferObjects\AppointmentData;
use RoundlyConsulting\Appointments\DataTransferObjects\ParticipantData;
use RoundlyConsulting\Appointments\DataTransferObjects\RecurrenceData;
use RoundlyConsulting\Appointments\Enums\Frequency;
use RoundlyConsulting\Appointments\Enums\ParticipantRole;
use RoundlyConsulting\Appointments\Enums\Status;
use RoundlyConsulting\Appointments\Events\AppointmentCreated;
use RoundlyConsulting\Appointments\Events\AppointmentRescheduled;
use RoundlyConsulting\Appointments\Events\AppointmentStatusChanged;
use RoundlyConsulting\Appointments\Events\AppointmentUpdated;
use RoundlyConsulting\Appointments\Events\ParticipantCreated;
use RoundlyConsulting\Appointments\Events\ParticipantDeleted;
use RoundlyConsulting\Appointments\Events\ParticipantUpdated;
use RoundlyConsulting\Appointments\Facades\Appointments;
use RoundlyConsulting\Appointments\Models\Appointment;
use RoundlyConsulting\Appointments\Models\Participant;
use RoundlyConsulting\Appointments\Tests\Models\User;
use RoundlyConsulting\Approvals\Facades\Approvals;
use RoundlyConsulting\Contacts\DataTransferObjects\ContactData;
use RoundlyConsulting\Contacts\Enums\ContactType;
use RoundlyConsulting\PackageToolkit\Enums\KeyType;

/*
 * The contract fixtures the Rust twin (appointments-for-rust-laravel) copies byte-identical: the two
 * tables' SQLite schema; recurrence expansions (DST gaps and folds, month-end clamping, weekday
 * periods, `until`, the cap); the scheduling rules (text moments read in a zone, stored UTC rows,
 * durations, the status matrix, every exception message, an events + approval-sync scenario); and
 * ICS documents. Host models use a morph map (`user`, `appointment`, `appointment_participant`), the
 * names the Rust twin stores; appointment, participant and user ids are relative to the test's first
 * row (1-based). Run with APPOINTMENTS_WRITE_CONTRACT=1 to rewrite them. Only bigint keys on SQLite
 * produce them.
 */

function appointmentsContract(string $name, string $actual): void
{
    $path = __DIR__.'/../Fixtures/contract/'.$name;

    if (getenv('APPOINTMENTS_WRITE_CONTRACT') === '1') {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

/** @param array<mixed> $value */
function appointmentsContractJson(array $value): string
{
    return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
}

/** The message of the exception `$call` throws. */
function appointmentsContractError(Closure $call): string
{
    try {
        $call();
    } catch (Throwable $e) {
        return $e->getMessage();
    }

    throw new LogicException('Expected the call to throw.');
}

function appointmentsContractZoned(CarbonImmutable $moment): string
{
    return $moment->format('Y-m-d\TH:i:sP').' '.$moment->getTimezone()->getName();
}

beforeEach(function (): void {
    if (Schema::getConnection()->getDriverName() !== 'sqlite' || KeyType::fromConfig('appointments.key_type') !== KeyType::BigInt) {
        $this->markTestSkipped('The contract fixtures come from SQLite with bigint keys.');
    }

    Relation::morphMap([
        'user' => User::class,
        'appointment' => Appointment::class,
        'appointment_participant' => Participant::class,
    ]);
});

afterEach(function (): void {
    Relation::morphMap([], false);
    Carbon::setTestNow();
});

it('matches the schema contract fixture', function (): void {
    $tables = [];

    foreach (['appointments', 'appointment_participants'] as $table) {
        $indexes = array_map(static fn (array $index): array => [
            'name' => $index['name'],
            'columns' => $index['columns'],
            'unique' => (bool) $index['unique'],
            'primary' => (bool) $index['primary'],
        ], Schema::getIndexes($table));
        usort($indexes, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        $foreignKeys = array_map(static fn (array $key): array => [
            'columns' => $key['columns'],
            'foreign_table' => $key['foreign_table'],
            'foreign_columns' => $key['foreign_columns'],
            'on_update' => strtolower((string) $key['on_update']),
            'on_delete' => strtolower((string) $key['on_delete']),
        ], Schema::getForeignKeys($table));

        $tables[$table] = [
            'columns' => array_map(static fn (array $column): array => [
                'name' => $column['name'],
                'type' => strtolower((string) $column['type']),
                'nullable' => (bool) $column['nullable'],
                'default' => $column['default'],
                'auto_increment' => (bool) $column['auto_increment'],
            ], Schema::getColumns($table)),
            'indexes' => $indexes,
            'foreign_keys' => $foreignKeys,
        ];
    }

    appointmentsContract('schema.sqlite.json', appointmentsContractJson($tables));
});

it('matches the recurrence contract fixture', function (): void {
    $cases = [
        ['name' => 'daily across a New York DST gap', 'start' => '2026-03-06 02:30', 'zone' => 'America/New_York', 'frequency' => 'daily', 'count' => 4],
        ['name' => 'daily across a New York DST fold', 'start' => '2026-10-30 01:30', 'zone' => 'America/New_York', 'frequency' => 'daily', 'count' => 4],
        ['name' => 'daily across a Bratislava DST fold', 'start' => '2026-10-24 02:30', 'zone' => 'Europe/Bratislava', 'frequency' => 'daily', 'count' => 3],
        ['name' => 'daily across a Bratislava DST gap', 'start' => '2026-03-28 02:30', 'zone' => 'Europe/Bratislava', 'frequency' => 'daily', 'count' => 3],
        ['name' => 'daily across a Lord Howe half-hour gap', 'start' => '2026-10-03 02:15', 'zone' => 'Australia/Lord_Howe', 'frequency' => 'daily', 'count' => 3],
        ['name' => 'monthly across a Santiago DST change', 'start' => '2026-08-06 00:00', 'zone' => 'America/Santiago', 'frequency' => 'monthly', 'interval' => 1, 'count' => 3],
        ['name' => 'monthly from a New York standard time onto a fold', 'start' => '2026-01-01 01:30', 'zone' => 'America/New_York', 'frequency' => 'monthly', 'count' => 11],
        ['name' => 'monthly from a Bratislava standard time onto a fold', 'start' => '2026-01-25 02:30', 'zone' => 'Europe/Bratislava', 'frequency' => 'monthly', 'count' => 10],
        ['name' => 'daily across a Sydney DST fold', 'start' => '2027-04-03 02:30', 'zone' => 'Australia/Sydney', 'frequency' => 'daily', 'count' => 3],
        ['name' => 'daily across a Lord Howe half-hour fold', 'start' => '2027-04-03 01:45', 'zone' => 'Australia/Lord_Howe', 'frequency' => 'daily', 'count' => 3],
        ['name' => 'monthly from a Santiago standard time onto a fold', 'start' => '2026-06-03 23:30', 'zone' => 'America/Santiago', 'frequency' => 'monthly', 'count' => 11],
        ['name' => 'daily across a Santiago DST fold', 'start' => '2027-04-02 23:30', 'zone' => 'America/Santiago', 'frequency' => 'daily', 'count' => 3],
        ['name' => 'weekly across the CEST to CET switch', 'start' => '2026-10-19 09:00', 'zone' => 'Europe/Bratislava', 'frequency' => 'weekly', 'count' => 3],
        ['name' => 'weekly across the CET to CEST switch at a gap time', 'start' => '2026-03-22 02:30', 'zone' => 'Europe/Bratislava', 'frequency' => 'weekly', 'count' => 3],
        ['name' => 'monthly from the 31st clamps without compounding', 'start' => '2026-01-31 10:00', 'zone' => 'UTC', 'frequency' => 'monthly', 'count' => 5],
        ['name' => 'every other month from August 31st', 'start' => '2026-08-31 18:00', 'zone' => 'Europe/Bratislava', 'frequency' => 'monthly', 'interval' => 2, 'count' => 4],
        ['name' => 'monthly from a leap day', 'start' => '2028-02-29 08:00', 'zone' => 'UTC', 'frequency' => 'monthly', 'interval' => 12, 'count' => 3],
        ['name' => 'every third day', 'start' => '2026-07-06 09:00', 'zone' => 'UTC', 'frequency' => 'daily', 'interval' => 3, 'count' => 4],
        ['name' => 'every other week on Monday and Wednesday', 'start' => '2026-07-06 09:00', 'zone' => 'UTC', 'frequency' => 'weekly', 'interval' => 2, 'count' => 4, 'weekdays' => [1, 3]],
        ['name' => 'weeks counted from the week of a Wednesday start', 'start' => '2026-07-08 09:00', 'zone' => 'UTC', 'frequency' => 'weekly', 'interval' => 2, 'count' => 3, 'weekdays' => [1, 5]],
        ['name' => 'every other month on Mondays', 'start' => '2026-07-06 09:00', 'zone' => 'UTC', 'frequency' => 'monthly', 'interval' => 2, 'count' => 6, 'weekdays' => [1]],
        ['name' => 'monthly Mondays across a year boundary', 'start' => '2026-12-14 09:00', 'zone' => 'UTC', 'frequency' => 'monthly', 'count' => 4, 'weekdays' => [1]],
        ['name' => 'every other day on weekdays', 'start' => '2026-07-06 09:00', 'zone' => 'UTC', 'frequency' => 'daily', 'interval' => 2, 'count' => 4, 'weekdays' => [1, 2, 3, 4, 5]],
        ['name' => 'Sundays across a New York DST fold', 'start' => '2026-10-25 01:30', 'zone' => 'America/New_York', 'frequency' => 'weekly', 'count' => 3, 'weekdays' => [7]],
        ['name' => 'Sundays across a New York DST gap', 'start' => '2026-03-01 02:30', 'zone' => 'America/New_York', 'frequency' => 'weekly', 'count' => 3, 'weekdays' => [7]],
        ['name' => 'a date-only until includes the whole day', 'start' => '2026-07-06 09:00', 'zone' => 'UTC', 'frequency' => 'daily', 'until' => '2026-07-08', 'until_zone' => 'UTC'],
        ['name' => 'an until with a time is the last start', 'start' => '2026-07-06 09:00', 'zone' => 'UTC', 'frequency' => 'daily', 'until' => '2026-07-08 08:59', 'until_zone' => 'UTC'],
        ['name' => 'an until exactly at an occurrence includes it', 'start' => '2026-07-06 09:00', 'zone' => 'UTC', 'frequency' => 'daily', 'until' => '2026-07-08 09:00', 'until_zone' => 'UTC'],
        ['name' => 'a date-only until in another zone compares calendar dates', 'start' => '2026-07-06 23:30', 'zone' => 'UTC', 'frequency' => 'daily', 'until' => '2026-07-08', 'until_zone' => 'Asia/Tokyo'],
        ['name' => 'a timed until in another zone compares instants', 'start' => '2026-07-06 23:30', 'zone' => 'UTC', 'frequency' => 'daily', 'until' => '2026-07-09 08:30', 'until_zone' => 'Asia/Tokyo'],
        ['name' => 'a weekday rule stops at a date-only until', 'start' => '2026-07-06 09:00', 'zone' => 'UTC', 'frequency' => 'weekly', 'weekdays' => [2, 4], 'until' => '2026-07-16', 'until_zone' => 'UTC'],
        ['name' => 'the cap bounds an open rule', 'start' => '2026-07-06 09:00', 'zone' => 'UTC', 'frequency' => 'daily', 'max' => 5],
        ['name' => 'the cap bounds a larger count', 'start' => '2026-07-06 09:00', 'zone' => 'UTC', 'frequency' => 'weekly', 'count' => 10, 'max' => 3],
        ['name' => 'the cap bounds a weekday rule', 'start' => '2026-07-06 09:00', 'zone' => 'UTC', 'frequency' => 'weekly', 'weekdays' => [1, 2, 3], 'max' => 4],
        ['name' => 'a weekday rule that never meets an active period ends', 'start' => '2026-07-06 09:00', 'zone' => 'UTC', 'frequency' => 'daily', 'interval' => 7, 'count' => 3, 'weekdays' => [2]],
        ['name' => 'a weekday rule under a small cap that never meets ends', 'start' => '2026-07-06 09:00', 'zone' => 'UTC', 'frequency' => 'monthly', 'interval' => 5, 'weekdays' => [3], 'max' => 1],
    ];

    $results = [];

    foreach ($cases as $case) {
        config()->set('appointments.recurrence.max_occurrences', $case['max'] ?? 365);

        $start = CarbonImmutable::parse($case['start'], $case['zone']);
        $until = isset($case['until']) ? CarbonImmutable::parse($case['until'], $case['until_zone']) : null;

        $rule = new RecurrenceData(
            frequency: Frequency::from($case['frequency']),
            interval: $case['interval'] ?? 1,
            until: $until,
            count: $case['count'] ?? null,
            byWeekday: $case['weekdays'] ?? [],
        );

        $results[] = [
            'name' => $case['name'],
            'start' => appointmentsContractZoned($start),
            'frequency' => $case['frequency'],
            'interval' => $case['interval'] ?? 1,
            'count' => $case['count'] ?? null,
            'until' => $until === null ? null : appointmentsContractZoned($until),
            'weekdays' => $case['weekdays'] ?? [],
            'max_occurrences' => $case['max'] ?? 365,
            'occurrences' => array_map(appointmentsContractZoned(...), Appointments::occurrences($start, $rule)),
        ];
    }

    appointmentsContract('recurrence.json', appointmentsContractJson($results));
});

it('matches the scheduling contract fixture', function (): void {
    Carbon::setTestNow(CarbonImmutable::parse('2026-06-15 10:00:00', 'UTC'));
    $stamp = static fn (?CarbonInterface $moment): ?string => $moment?->format('Y-m-d H:i:s');

    // Text moments, read like the builder reads them.
    $moments = [];

    foreach ([
        ['2026-07-01 17:30', 'Europe/Bratislava'],
        ['2026-07-01 17:30:15', 'Europe/Bratislava'],
        ['2026-07-01T17:30', 'America/New_York'],
        ['2026-07-01', 'Asia/Tokyo'],
        ['2026-07-01T17:30:00Z', 'Europe/Bratislava'],
        ['2026-07-01T17:30:00+05:00', 'Europe/Bratislava'],
        ['2026-07-01 17:30:00-03:30', 'UTC'],
        ['2026-03-29 02:30', 'Europe/Bratislava'],
        ['2026-10-25 02:30', 'Europe/Bratislava'],
        ['2026-03-08 02:30', 'America/New_York'],
        ['2026-11-01 01:30', 'America/New_York'],
        ['2026-12-31 23:59:59', 'Pacific/Auckland'],
        ['2027-04-04 02:30', 'Australia/Sydney'],
        ['2026-10-04 02:30', 'Australia/Sydney'],
        ['2027-04-04 01:45', 'Australia/Lord_Howe'],
        ['2026-10-04 02:15', 'Australia/Lord_Howe'],
        ['2027-04-03 23:30', 'America/Santiago'],
        ['2026-09-06 00:30', 'America/Santiago'],
        ['2026-09-06', 'America/Santiago'],
    ] as [$text, $zone]) {
        $moment = CarbonImmutable::parse($text, $zone);
        $moments[] = ['text' => $text, 'zone' => $zone, 'utc' => $moment->utc()->format('Y-m-d\TH:i:s\Z'), 'offset' => $moment->format('P')];
    }

    // Bookings through the builder: the rows as stored.
    $row = static function (Appointment $appointment) use ($stamp): array {
        $fresh = $appointment->fresh();

        return [
            'name' => $fresh->name,
            'status' => $fresh->status->value,
            'timezone' => $fresh->timezone,
            'starts_at' => $stamp($fresh->starts_at),
            'ends_at' => $stamp($fresh->ends_at),
            'duration_minutes' => $fresh->duration_minutes,
            'starts_at_local' => $fresh->startsAtLocal()->format('Y-m-d\TH:i:sP'),
        ];
    };

    $bookings = [];
    $bookings[] = $row(Appointments::schedule('Zoned')->startingAt('2026-07-01 17:30', 'Europe/Bratislava')->lasting(60)->create());
    $bookings[] = $row(Appointments::schedule('Now')->create());
    $bookings[] = $row(Appointments::schedule('Instant')->startingAt(CarbonImmutable::parse('2026-07-01 12:00', 'Asia/Tokyo'))->create());
    $bookings[] = $row(Appointments::schedule('Across the fold')->startingAt('2026-10-25 01:30', 'Europe/Bratislava')->until('2026-10-25 03:30')->create());
    $bookings[] = $row(Appointments::schedule('Across the gap')->startingAt('2026-03-29 01:30', 'Europe/Bratislava')->until('2026-03-29 03:30')->create());
    $bookings[] = $row(Appointments::schedule('Confirmed')->startingAt('2026-07-01 09:00')->lasting(15)->withStatus(Status::Confirmed)->create());

    config()->set('appointments.timezone', 'Europe/Bratislava');
    $bookings[] = $row(Appointments::schedule('Configured zone')->startingAt('2026-07-01 17:30')->until('2026-07-01 18:15:59')->create());
    $bookings[] = $row(Appointments::schedule('Until before start')->until('2026-07-01 18:00')->startingAt('2026-07-01 17:00')->create());

    config()->set('appointments.default_duration_minutes', 90);
    $bookings[] = $row(Appointments::schedule('Default duration')->startingAt('2026-07-01 08:00')->create());
    config()->set('appointments.timezone', null);
    config()->set('appointments.default_duration_minutes', 60);

    // The status lifecycle.
    $statuses = [];

    foreach (Status::cases() as $status) {
        $statuses[$status->value] = [
            'color' => $status->color(),
            'final' => $status->isFinal(),
            'transitions' => array_map(static fn (Status $to): string => $to->value, $status->transitions()),
        ];
    }

    // Every exception message.
    $ada = User::create(['name' => 'Ada']);
    $bob = User::create(['name' => 'Bob']);
    $booked = Appointments::schedule('Booked')->startingAt('2026-08-01 10:00')->withParticipant($ada)->create();
    $relative = static fn (string $message): string => str_replace(
        ['['.$booked->getKey().']', 'user #'.$ada->getKey().']', 'user #'.$bob->getKey().']'],
        ['[:appointment]', 'user #:ada]', 'user #:bob]'],
        $message,
    );

    $errors = [
        'non_positive_duration' => appointmentsContractError(fn () => Appointments::schedule('X')->lasting(0)),
        'duration_too_long' => appointmentsContractError(fn () => Appointments::schedule('X')->lasting(525_601)),
        'ends_before_start' => appointmentsContractError(fn () => Appointments::schedule('X')->startingAt('2026-07-01 10:00', 'Europe/Bratislava')->until('2026-07-01 09:59')->create()),
        'ends_at_start' => appointmentsContractError(fn () => Appointments::schedule('X')->startingAt('2026-07-01T10:00:00Z')->until('2026-07-01T10:00:00Z')->create()),
        'reschedule_duration' => appointmentsContractError(fn () => Appointments::for($booked)->reschedule(CarbonImmutable::parse('2026-08-02 10:00'), -5)),
        'interval' => appointmentsContractError(fn () => new RecurrenceData(Frequency::Daily, interval: 0)),
        'count' => appointmentsContractError(fn () => new RecurrenceData(Frequency::Daily, count: -2)),
        'weekday' => appointmentsContractError(fn () => new RecurrenceData(Frequency::Weekly, byWeekday: [1, 8])),
        'transition' => appointmentsContractError(fn () => Appointments::for($booked)->transition(Status::Completed)),
        'duplicate_in_appointment' => $relative(appointmentsContractError(fn () => Appointments::for($booked)->participants()->add($ada))),
        'duplicate_in_new_booking' => $relative(appointmentsContractError(fn () => Appointments::schedule('Twice')->startingAt('2026-08-03 10:00')->withParticipant($bob)->withParticipant($bob)->create())),
        'participant_not_found' => $relative(appointmentsContractError(fn () => Appointments::for($booked)->participants()->remove($bob))),
        'scheduling_conflict' => appointmentsContractError(fn () => Appointments::schedule('Clash')->startingAt('2026-08-01 10:30')->withParticipant($ada)->preventConflicts()->create()),
        'cannot_review' => (function () use ($booked, $bob, $relative): string {
            config()->set('appointments.reviews.require_verified_attendance', true);
            $message = $relative(appointmentsContractError(fn () => $booked->review($bob)));
            config()->set('appointments.reviews.require_verified_attendance', false);

            return $message;
        })(),
    ];

    // An events + approval-sync scenario.
    $events = [];
    $appointmentIds = static fn (Appointment $appointment): int => (int) $appointment->getKey() - (int) $booked->getKey() + 1;
    $record = static function (string $name, array $payload) use (&$events): void {
        $events[] = ['event' => $name, ...$payload];
    };
    Event::listen(AppointmentCreated::class, fn (AppointmentCreated $e) => $record('AppointmentCreated', ['appointment' => $appointmentIds($e->appointment), 'status' => $e->appointment->status->value]));
    Event::listen(AppointmentUpdated::class, fn (AppointmentUpdated $e) => $record('AppointmentUpdated', ['appointment' => $appointmentIds($e->appointment), 'status' => $e->appointment->status->value]));
    Event::listen(AppointmentStatusChanged::class, fn (AppointmentStatusChanged $e) => $record('AppointmentStatusChanged', ['appointment' => $appointmentIds($e->appointment), 'from' => $e->from->value, 'to' => $e->to->value]));
    Event::listen(AppointmentRescheduled::class, fn (AppointmentRescheduled $e) => $record('AppointmentRescheduled', ['appointment' => $appointmentIds($e->appointment), 'previous_starts_at' => $stamp($e->previousStartsAt), 'starts_at' => $stamp($e->appointment->starts_at)]));
    $participantEvent = static fn (string $name) => static fn (object $e) => $record($name, [
        'appointment' => $appointmentIds($e->participant->appointment()->withTrashed()->firstOrFail()),
        'participant' => $e->participant->participant_type.'#'.((int) $e->participant->participant_id - (int) $ada->getKey() + 1),
        'role' => $e->participant->role?->value,
        'trashed' => $e->participant->trashed(),
    ]);
    Event::listen(ParticipantCreated::class, $participantEvent('ParticipantCreated'));
    Event::listen(ParticipantUpdated::class, $participantEvent('ParticipantUpdated'));
    Event::listen(ParticipantDeleted::class, $participantEvent('ParticipantDeleted'));

    $request = Appointments::schedule('Booking request')
        ->startingAt('2026-09-01 09:00')
        ->withParticipant($ada, ParticipantRole::Organiser)
        ->withParticipant($bob)
        ->requireApprovalFrom($ada)
        ->create();
    Approvals::for($request)->as($ada)->approve();
    $request->refresh();
    Appointments::for($request)->reschedule(CarbonImmutable::parse('2026-09-02 11:00', 'Europe/Bratislava'));
    Appointments::for($request)->participants()->remove($bob);
    Appointments::for($request)->participants()->add($bob, ParticipantRole::Optional);
    Appointments::for($request)->complete();
    Appointments::for($request)->complete();

    $declined = Appointments::schedule('Declined request')->startingAt('2026-09-03 09:00')->requireApprovalFrom($bob)->create();
    Approvals::for($declined)->as($bob)->reject();

    config()->set('appointments.approvals.enforce_transitions', true);
    $guarded = Appointments::schedule('Guarded request')->startingAt('2026-09-04 09:00')->requireApprovalFrom($ada)->create();
    $guarded->cancel();
    Approvals::for($guarded)->as($ada)->approve();
    config()->set('appointments.approvals.enforce_transitions', false);

    $series = Appointments::createRecurring(new AppointmentData(
        name: 'Series',
        startsAt: CarbonImmutable::parse('2026-10-19 07:00', 'UTC'),
        timezone: 'Europe/Bratislava',
        participants: [new ParticipantData($bob)],
    ), new RecurrenceData(Frequency::Weekly, count: 2));

    $after = static fn (Appointment $appointment): array => [
        'status' => $appointment->fresh()->status->value,
        'meta' => $appointment->fresh()->meta?->all(),
    ];
    $decidedBy = static function (?array $meta) use ($ada): ?array {
        if ($meta === null || ! isset($meta['approval_decided_by'])) {
            return $meta;
        }

        $meta['approval_decided_by']['id'] = 'user#'.((int) $meta['approval_decided_by']['id'] - (int) $ada->getKey() + 1);

        return $meta;
    };

    appointmentsContract('scheduling.json', appointmentsContractJson([
        'moments' => $moments,
        'bookings' => $bookings,
        'statuses' => $statuses,
        'errors' => $errors,
        'events' => $events,
        'outcomes' => [
            'approved' => ['status' => $after($request)['status'], 'meta' => $decidedBy($after($request)['meta'])],
            'declined' => ['status' => $after($declined)['status'], 'meta' => $decidedBy($after($declined)['meta'])],
            'guarded' => ['status' => $after($guarded)['status'], 'meta' => $decidedBy($after($guarded)['meta'])],
            'series' => $series->map(fn (Appointment $a): array => [
                'starts_at' => $stamp($a->starts_at),
                'local' => $a->startsAtLocal()->format('Y-m-d\TH:i:sP'),
                'same_group' => $a->recurrence_group === $series->first()?->recurrence_group,
            ])->all(),
        ],
    ]));
});

it('matches the ics contract fixture', function (): void {
    Carbon::setTestNow(CarbonImmutable::parse('2026-06-15 10:00:00', 'UTC'));
    config()->set('app.url', 'https://bookings.example.test/app');

    $make = static fn (array $attributes): Appointment => Appointment::factory()->create([
        'description' => null,
        'starts_at' => CarbonImmutable::parse('2026-07-01 09:00', 'UTC'),
        'duration_minutes' => 60,
        ...$attributes,
    ]);

    $documents = [];

    $documents['basic'] = $make(['uuid' => '0190a1b2-0000-7000-8000-000000000001', 'name' => 'Kickoff', 'description' => 'Notes'])->toIcs();

    $documents['escaping'] = $make([
        'uuid' => '0190a1b2-0000-7000-8000-000000000002',
        'name' => "A, B; C\\D\nE",
        'description' => "Line one\r\nLine two\rLine three\nEnd \x07bell\x1B esc\tTab\x7F",
    ])->toIcs();

    $documents['folding'] = $make([
        'uuid' => '0190a1b2-0000-7000-8000-000000000003',
        'name' => str_repeat('x', 200),
        'description' => str_repeat('Žltá ruža € 😀 ', 12),
    ])->toIcs();

    $documents['meta_location'] = $make([
        'uuid' => '0190a1b2-0000-7000-8000-000000000004',
        'name' => 'Meta venue',
        'meta' => ['location' => 'HQ; 2nd floor'],
    ])->toIcs();

    $geo = [];

    foreach ([
        [51.5074, -0.1278],
        [48.1234565, 17.1234565],
        [-33.8688, 151.2093],
        [0.0000005, -0.0000005],
        [89.9999995, -179.9999995],
        [10, 20],
        [-12.3456785, 45.6789015],
        [0.0000004, -0.0000004],
        [-0.0000049, 0.0000051],
    ] as $index => [$latitude, $longitude]) {
        $geo[] = $make([
            'uuid' => sprintf('0190a1b2-0000-7000-8000-0000000001%02d', $index),
            'name' => 'Clinic',
            'location' => 'Clinic A',
            'meta' => ['location' => 'Old meta venue'],
            'latitude' => $latitude,
            'longitude' => $longitude,
        ])->fresh()->toIcs();
    }

    $documents['geo'] = $geo;

    $organiser = $make(['uuid' => '0190a1b2-0000-7000-8000-000000000005', 'name' => 'Organised']);
    $organiser->addContact(new ContactData(
        type: ContactType::Email,
        value: 'desk@example.com',
        name: "Front\r\ndesk\x07; \"main\"",
        isPrimary: true,
    ));
    $ada = User::create(['name' => 'Ada, Lovelace']);
    $ada->addEmail('ada@example.com', primary: true);
    $bob = User::create(['name' => '']);
    $bob->addEmail('bob@example.com', primary: true);
    $noEmail = User::create(['name' => 'No email']);
    Appointments::for($organiser)->participants()->add($ada);
    Appointments::for($organiser)->participants()->add($noEmail);
    Appointments::for($organiser)->participants()->add($bob);
    $documents['organizer_and_attendees'] = $organiser->fresh()->toIcs();

    $labelled = $make(['uuid' => '0190a1b2-0000-7000-8000-000000000006', 'name' => 'Labelled']);
    $labelled->addEmail('front@example.com', label: 'Front desk', primary: true);
    $documents['organizer_label'] = $labelled->fresh()->toIcs();

    $statuses = [];

    foreach (Status::cases() as $index => $status) {
        $statuses[$status->value] = $make([
            'uuid' => sprintf('0190a1b2-0000-7000-8000-0000000002%02d', $index),
            'name' => 'Status',
            'status' => $status,
        ])->toIcs();
    }

    $documents['statuses'] = $statuses;

    $documents['feed'] = Appointments::ics([
        $make(['uuid' => '0190a1b2-0000-7000-8000-000000000007', 'name' => 'First', 'starts_at' => CarbonImmutable::parse('2026-07-02 09:00', 'Europe/Bratislava'), 'duration_minutes' => 30]),
        $make(['uuid' => '0190a1b2-0000-7000-8000-000000000008', 'name' => 'Second', 'starts_at' => CarbonImmutable::parse('2026-07-03 23:30', 'UTC'), 'duration_minutes' => 45]),
    ]);

    config()->set('app.url', '');
    $documents['without_app_url'] = $make(['uuid' => '0190a1b2-0000-7000-8000-000000000009', 'name' => 'No host'])->toIcs();

    appointmentsContract('ics.json', appointmentsContractJson($documents));
});
