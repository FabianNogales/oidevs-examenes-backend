<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $duplicates = DB::table('users')->selectRaw('LOWER(TRIM(email)) AS normalized, COUNT(*) AS total')
            ->groupByRaw('LOWER(TRIM(email))')->havingRaw('COUNT(*) > 1')->pluck('normalized');
        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException('Hay correos repetidos sin distinguir mayúsculas: '.$duplicates->implode(', ')
                .'. Corrígelos antes de ejecutar esta migración.');
        }
        DB::statement('CREATE UNIQUE INDEX users_email_normalized_unique ON users ((LOWER(TRIM(email))))');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS users_email_normalized_unique');
    }
};
