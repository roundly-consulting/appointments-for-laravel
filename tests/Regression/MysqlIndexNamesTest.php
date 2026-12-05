<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\Appointments\Support\AppointmentsConfig;

/*
 * MySQL refuses identifiers over 64 characters, so Laravel's derived name for the participants'
 * three-column unique index (78 characters) made the migration fail on MySQL. Every index the
 * package creates must fit.
 */
it('keeps every index name within MySQL\'s 64-character limit', function (): void {
    $names = [];

    foreach ([AppointmentsConfig::appointmentsTable(), AppointmentsConfig::participantsTable()] as $table) {
        foreach (Schema::getIndexes($table) as $index) {
            $names[] = $index['name'];
        }
    }

    expect($names)->not->toBeEmpty();

    foreach ($names as $name) {
        expect(strlen($name))->toBeLessThanOrEqual(64, "index [{$name}] is too long for MySQL");
    }
});
