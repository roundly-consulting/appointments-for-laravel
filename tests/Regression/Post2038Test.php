<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\Appointments\Facades\Appointments;
use RoundlyConsulting\Appointments\Models\Appointment;
use RoundlyConsulting\Appointments\Support\AppointmentsConfig;
use RoundlyConsulting\Testing\Database\DriverMatrix;

/*
 * Q15: a MySQL / MariaDB `TIMESTAMP` ends on 2038-01-19 and reads values in the session's zone, so
 * a booking past that date failed to insert there. `0004` turns every instant column into a
 * `DATETIME`; PostgreSQL and SQLite store both types alike.
 */
it('books an appointment past 2038 on the configured engine', function (): void {
    $appointment = Appointments::schedule('Far future')
        ->startingAt('2040-03-01 09:00')
        ->lasting(60)
        ->create();

    $fresh = Appointment::query()->findOrFail($appointment->getKey());

    expect($fresh->starts_at->toDateTimeString())->toBe('2040-03-01 09:00:00')
        ->and($fresh->ends_at?->toDateTimeString())->toBe('2040-03-01 10:00:00')
        ->and(Appointment::query()->between(CarbonImmutable::parse('2040-03-01 00:00'), CarbonImmutable::parse('2040-03-02 00:00'))->pluck('id')->all())->toBe([$appointment->getKey()])
        ->and(DB::connection()->getDriverName())->toBe(DriverMatrix::driver());
});

/*
 * The instant columns' MySQL types are a contract fixture the Rust twin checks on its MySQL leg
 * (`instants.mysql.json`, copied byte-identical by `./parity.sh`). Rewrite it on MySQL with
 * APPOINTMENTS_WRITE_CONTRACT=1.
 */
it('stores every instant as a mysql datetime, as the contract fixture says', function (): void {
    $instants = [];

    foreach ([AppointmentsConfig::appointmentsTable(), AppointmentsConfig::participantsTable()] as $table) {
        foreach (Schema::getColumns($table) as $column) {
            if (in_array($column['type_name'], ['date', 'datetime', 'time', 'timestamp', 'year'], true)) {
                $instants[$table][] = ['name' => $column['name'], 'type' => $column['type_name'], 'nullable' => (bool) $column['nullable']];
            }
        }
    }

    $actual = json_encode($instants, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    $path = __DIR__.'/../Fixtures/contract/instants.mysql.json';

    if (getenv('APPOINTMENTS_WRITE_CONTRACT') === '1') {
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), 'contract fixture [instants.mysql.json]')
        ->and(array_merge(...array_values($instants)))->each(fn ($column) => $column->type->toBe('datetime'))
        ->and(array_merge(...array_values($instants)))->toHaveCount(8);
})->skip(fn (): bool => DriverMatrix::driver() !== 'mysql', 'mysql only')->group('mysql');

it('keeps the stored instants when an existing install upgrades', function (): void {
    $table = AppointmentsConfig::appointmentsTable();
    $migration = require __DIR__.'/../../database/migrations/0004_store_appointment_instants_as_datetime.php';

    try {
        // The schema 0001 left behind before 0004 existed.
        DB::statement("alter table `{$table}` modify `starts_at` timestamp not null, modify `ends_at` timestamp null");

        $appointment = Appointments::schedule('Booked before the upgrade')
            ->startingAt('2030-06-01 09:30')
            ->lasting(45)
            ->create();
    } finally {
        $migration->up();
    }

    $fresh = Appointment::query()->findOrFail($appointment->getKey());

    expect($fresh->starts_at->toDateTimeString())->toBe('2030-06-01 09:30:00')
        ->and($fresh->ends_at?->toDateTimeString())->toBe('2030-06-01 10:15:00')
        ->and(collect(Schema::getColumns($table))->whereIn('name', ['starts_at', 'ends_at'])->pluck('type_name')->all())->toBe(['datetime', 'datetime']);
})->skip(fn (): bool => ! in_array(DriverMatrix::driver(), ['mysql', 'mariadb'], true), 'mysql / mariadb only')->group('mysql');
