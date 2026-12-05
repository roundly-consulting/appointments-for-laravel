<?php

declare(strict_types=1);

namespace RoundlyConsulting\Appointments\Actions;

use Illuminate\Support\Facades\Event;
use RoundlyConsulting\Appointments\Enums\Status;
use RoundlyConsulting\Appointments\Events\AppointmentStatusChanged;
use RoundlyConsulting\Appointments\Exceptions\InvalidStatusTransitionException;
use RoundlyConsulting\Appointments\Models\Appointment;
use RoundlyConsulting\Appointments\Support\SchedulingLock;

final readonly class TransitionAppointmentAction
{
    public function __construct(
        private SchedulingLock $lock,
    ) {}

    /**
     * Decided on the row as stored, locked: a stale copy (or a cancel committed meanwhile) must
     * not let `confirmed` overwrite a final status.
     */
    public function execute(Appointment $appointment, Status $to): Appointment
    {
        return $this->lock->transaction([], function () use ($appointment, $to): Appointment {
            $stored = $this->lock->appointment($appointment);
            $from = $stored->status;

            if ($from === $to) {
                $appointment->setRawAttributes($stored->getAttributes(), true);

                return $appointment;
            }

            if (! $from->canTransitionTo($to)) {
                throw InvalidStatusTransitionException::make($from, $to);
            }

            $appointment->setRawAttributes($stored->getAttributes(), true);
            $appointment->status = $to;
            $appointment->save();

            Event::dispatch(new AppointmentStatusChanged($appointment, $from, $to));

            return $appointment;
        });
    }
}
