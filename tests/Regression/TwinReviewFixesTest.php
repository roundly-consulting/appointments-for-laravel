<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use RoundlyConsulting\Appointments\Actions\RescheduleAppointmentAction;
use RoundlyConsulting\Appointments\DataTransferObjects\AppointmentData;
use RoundlyConsulting\Appointments\Enums\Status;
use RoundlyConsulting\Appointments\Events\AppointmentCreated;
use RoundlyConsulting\Appointments\Exceptions\InvalidScheduleException;
use RoundlyConsulting\Appointments\Exceptions\InvalidStatusTransitionException;
use RoundlyConsulting\Appointments\Facades\Appointments;
use RoundlyConsulting\Appointments\Models\Appointment;
use RoundlyConsulting\Approvals\Enums\ApprovalRule;
use RoundlyConsulting\Approvals\Enums\ApprovalStatus;
use RoundlyConsulting\Approvals\Events\ApprovalRequestResolved;
use RoundlyConsulting\Approvals\Models\ApprovalRequest;

it('refuses a duration past a year', function (): void {
    expect(fn () => Appointments::schedule('Long')->startingAt('2026-07-01 09:00')->lasting(525_601))
        ->toThrow(InvalidScheduleException::class, 'at most 525600 minutes; 525601 given')
        ->and(fn () => new AppointmentData(
            name: 'Long',
            startsAt: CarbonImmutable::parse('2026-07-01 09:00'),
            durationMinutes: PHP_INT_MAX,
        ))->toThrow(InvalidScheduleException::class);

    $appointment = Appointments::schedule('Short')->startingAt('2026-07-01 09:00')->create();

    expect(fn () => app(RescheduleAppointmentAction::class)->execute(
        $appointment,
        CarbonImmutable::parse('2026-07-02 09:00'),
        PHP_INT_MAX,
    ))->toThrow(InvalidScheduleException::class);
});

it('decides a transition on the stored status, not a stale copy', function (): void {
    $appointment = Appointments::schedule('Booking')->startingAt('2026-07-01 09:00')->create();
    $stale = clone $appointment;
    Appointments::for($appointment)->cancel();

    expect(fn () => Appointments::for($stale)->confirm())
        ->toThrow(InvalidStatusTransitionException::class)
        ->and($appointment->fresh()?->status)->toBe(Status::Cancelled);
});

it('never lets an approval decision overwrite a cancel committed meanwhile', function (): void {
    $appointment = Appointments::schedule('Booking')->startingAt('2026-07-01 09:00')->create();
    $stale = clone $appointment;
    Appointments::for($appointment)->cancel();

    $request = new ApprovalRequest;
    $request->subject_id = $appointment->getKey();
    $request->subject_type = $appointment->getMorphClass();
    $request->rule = ApprovalRule::Unanimous;
    $request->required_approvers = 1;
    $request->status = ApprovalStatus::Approved;
    $request->save();
    $request->setRelation('subject', $stale);

    event(new ApprovalRequestResolved($request));

    expect($appointment->fresh()?->status)->toBe(Status::Cancelled);
});

it('reports a listener failing after the commit instead of failing a stored booking', function (): void {
    Event::listen(AppointmentCreated::class, static function (): void {
        throw new RuntimeException('host listener failed');
    });

    $appointment = Appointments::schedule('Booking')->startingAt('2026-07-01 09:00')->create();

    expect($appointment->exists)->toBeTrue()
        ->and(Appointment::query()->count())->toBe(1);
});
