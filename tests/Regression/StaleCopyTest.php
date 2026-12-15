<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use RoundlyConsulting\Appointments\Enums\Status;
use RoundlyConsulting\Appointments\Events\AppointmentRescheduled;
use RoundlyConsulting\Appointments\Facades\Appointments;
use RoundlyConsulting\Appointments\Models\Appointment;

it('moves the stored row when a stale copy is rescheduled', function (): void {
    $booking = Appointments::schedule('Booking')->startingAt('2026-07-01 10:00')->lasting(30)->create();
    $stale = Appointment::query()->findOrFail($booking->getKey());

    $previous = [];
    Event::listen(AppointmentRescheduled::class, function (AppointmentRescheduled $event) use (&$previous): void {
        $previous[] = $event->previousStartsAt->format('H:i');
    });

    Appointments::for($booking)->reschedule(CarbonImmutable::parse('2026-07-01 11:00'));
    $moved = Appointments::for($stale)->reschedule(CarbonImmutable::parse('2026-07-01 10:00'), preventConflicts: true);

    expect($booking->fresh()->starts_at->format('H:i'))->toBe('10:00')
        ->and($moved->starts_at->format('H:i'))->toBe('10:00')
        ->and($previous)->toBe(['10:00', '11:00']);
});

it('keeps the stored duration, not the stale copy\'s', function (): void {
    $booking = Appointments::schedule('Booking')->startingAt('2026-07-01 10:00')->lasting(30)->create();
    $stale = Appointment::query()->findOrFail($booking->getKey());

    Appointments::for($booking)->reschedule(CarbonImmutable::parse('2026-07-01 10:00'), 60);
    Appointments::for($stale)->reschedule(CarbonImmutable::parse('2026-07-01 12:00'));

    $stored = $booking->fresh();

    expect($stored->duration_minutes)->toBe(60)
        ->and($stored->ends_at->format('H:i'))->toBe('13:00')
        ->and($stale->ends_at->format('H:i'))->toBe('13:00');
});

it('fakes transitions and reschedules from the stored row', function (): void {
    $booking = Appointments::schedule('Booking')->startingAt('2026-07-01 10:00')->create();
    $other = Appointments::schedule('Other')->startingAt('2026-07-02 10:00')->create();
    $staleBooking = Appointment::query()->findOrFail($booking->getKey());
    $staleOther = Appointment::query()->findOrFail($other->getKey());
    Appointments::for($booking)->confirm();
    Appointments::for($other)->confirm();
    Appointments::for($booking)->reschedule(CarbonImmutable::parse('2026-07-01 11:00'));

    $fake = Appointments::fake();

    Appointments::for($staleBooking)->confirm();
    $fake->assertNothingTransitioned();

    Appointments::for($staleOther)->cancel();
    $fake->assertTransitioned(fn (Appointment $appointment, Status $to, Status $from): bool => $to === Status::Cancelled && $from === Status::Confirmed);

    Appointments::for($staleBooking)->reschedule(CarbonImmutable::parse('2026-07-01 12:00'));
    $fake->assertRescheduled(fn (Appointment $appointment, CarbonImmutable $previous): bool => $previous->format('H:i') === '11:00');
});
