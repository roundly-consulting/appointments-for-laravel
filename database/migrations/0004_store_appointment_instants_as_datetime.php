<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\Appointments\Support\AppointmentsConfig;

/**
 * Every instant the package stores is a UTC wall-clock string. A MySQL / MariaDB `TIMESTAMP`
 * column reads that string in the session's time zone and ends on 2038-01-19, so a booking after
 * that failed to insert. `DATETIME` stores the string as written. The values convert in this
 * connection's session time zone, the one that wrote them, so they come through unchanged.
 *
 * PostgreSQL and SQLite store both column types alike (`timestamp(0) without time zone`,
 * `datetime`): nothing to change there.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        Schema::table($this->appointmentsTable(), function (Blueprint $table): void {
            $table->dateTime('starts_at')->change();
            $this->datetimes($table, ['ends_at', 'created_at', 'updated_at', 'deleted_at']);
        });

        Schema::table($this->participantsTable(), function (Blueprint $table): void {
            $this->datetimes($table, ['created_at', 'updated_at', 'deleted_at']);
        });
    }

    /**
     * @param  list<string>  $columns
     */
    private function datetimes(Blueprint $table, array $columns): void
    {
        foreach ($columns as $column) {
            $table->dateTime($column)->nullable()->change();
        }
    }

    private function appointmentsTable(): string
    {
        // Not set (absent, null or blank) means the packaged name; anything else must be a string.
        return AppointmentsConfig::appointmentsTable();
    }

    private function participantsTable(): string
    {
        // Not set (absent, null or blank) means the packaged name; anything else must be a string.
        return AppointmentsConfig::participantsTable();
    }
};
