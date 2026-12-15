<?php

declare(strict_types=1);

namespace RoundlyConsulting\Appointments\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use RoundlyConsulting\Appointments\Events\AppointmentRescheduled;
use RoundlyConsulting\Appointments\Exceptions\InvalidScheduleException;
use RoundlyConsulting\Appointments\Exceptions\SchedulingConflictException;
use RoundlyConsulting\Appointments\Models\Appointment;
use RoundlyConsulting\Appointments\Support\AppointmentsConfig;
use RoundlyConsulting\Appointments\Support\ConflictDetector;
use RoundlyConsulting\Appointments\Support\SchedulingLock;

final readonly class RescheduleAppointmentAction
{
    /** How many times a move restarts for a participant who joined while it was being prepared. */
    private const int ATTEMPTS = 3;

    public function __construct(
        private ConflictDetector $conflicts,
        private SchedulingLock $lock,
    ) {}

    /**
     * With conflicts prevented, the appointment's row and then every participant's row are locked
     * before the clash check, in the same transaction as the move — a concurrent booking or a
     * participant joining meanwhile cannot slip in between.
     *
     * @throws InvalidScheduleException when the duration is not positive
     * @throws SchedulingConflictException when conflicts are prevented and a participant is booked
     */
    public function execute(
        Appointment $appointment,
        CarbonImmutable $startsAt,
        ?int $durationMinutes = null,
        bool $preventConflicts = false,
    ): Appointment {
        $startsAt = $startsAt->utc();

        if ($durationMinutes !== null && $durationMinutes > AppointmentsConfig::MAX_DURATION_MINUTES) {
            throw InvalidScheduleException::durationTooLong($durationMinutes);
        }

        $prevent = $this->lock->preventing($preventConflicts);

        // The participants are read before the transaction and locked first thing in it, ahead of
        // any plain read: on MySQL's repeatable read the first plain read fixes the snapshot, so a
        // conflict check whose snapshot predates the wait for a lock would miss the booking that
        // held it. Someone who joined in between restarts the move with the new list (the last
        // attempt locks the newcomer late rather than give up).
        $candidates = $prevent ? $this->participantsOf($appointment) : [];

        for ($attempt = 1; ; $attempt++) {
            $last = $attempt === self::ATTEMPTS;

            /** @var Appointment|list<Model> $outcome */
            $outcome = $this->lock->transaction($candidates, function () use ($appointment, $startsAt, $durationMinutes, $prevent, $candidates, $last): Appointment|array {
                // Decided on the row as stored, locked: a stale copy would take its previous start
                // and kept duration from an old version, and save() would only write what differs
                // from it.
                $appointment->setRawAttributes($this->lock->appointment($appointment)->getAttributes(), true);
                $previousStartsAt = CarbonImmutable::instance($appointment->starts_at);
                $minutes = $durationMinutes ?? $appointment->durationInMinutes();

                if ($minutes < 1) {
                    throw InvalidScheduleException::nonPositiveDuration($minutes);
                }

                $endsAt = $startsAt->addMinutes($minutes);

                if ($prevent) {
                    $this->lock->participants($candidates);

                    $participants = $this->participantsOf($appointment);
                    $joined = $this->newcomers($participants, $candidates);

                    if ($joined !== []) {
                        if (! $last) {
                            return $participants;
                        }

                        $this->lock->participants($joined);
                    }

                    $this->guardAgainstConflicts($appointment, $participants, $startsAt, $endsAt);
                }

                $appointment->starts_at = $startsAt;
                $appointment->duration_minutes = $minutes;
                $appointment->ends_at = $endsAt;
                $appointment->save();

                Event::dispatch(new AppointmentRescheduled($appointment, $previousStartsAt));

                return $appointment;
            });

            if ($outcome instanceof Appointment) {
                return $outcome;
            }

            $candidates = $outcome;
        }
    }

    /**
     * The participants not among the ones locked up front.
     *
     * @param  list<Model>  $participants
     * @param  list<Model>  $candidates
     * @return list<Model>
     */
    private function newcomers(array $participants, array $candidates): array
    {
        $locked = [];

        foreach ($candidates as $candidate) {
            $locked[$candidate->getMorphClass().'|'.$candidate->getKey()] = true;
        }

        return array_values(array_filter(
            $participants,
            static fn (Model $participant): bool => ! isset($locked[$participant->getMorphClass().'|'.$participant->getKey()]),
        ));
    }

    /**
     * The models taking part, queried rather than taken from the loaded relation: a relation
     * loaded before a participant joined would let the newcomer be double-booked.
     *
     * @return list<Model>
     */
    private function participantsOf(Appointment $appointment): array
    {
        $models = [];

        foreach ($appointment->participants()->with('participant')->get() as $participant) {
            if ($participant->participant instanceof Model) {
                $models[] = $participant->participant;
            }
        }

        return $models;
    }

    /**
     * @param  list<Model>  $participants
     */
    private function guardAgainstConflicts(
        Appointment $appointment,
        array $participants,
        CarbonImmutable $startsAt,
        CarbonImmutable $endsAt,
    ): void {
        foreach ($participants as $participant) {
            $conflicts = $this->conflicts->forParticipant($participant, $startsAt, $endsAt, ignore: $appointment);

            if ($conflicts->isNotEmpty()) {
                throw SchedulingConflictException::make($conflicts);
            }
        }
    }
}
