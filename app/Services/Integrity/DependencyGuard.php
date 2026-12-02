<?php

namespace App\Services\Integrity;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

/**
 * Nothing is deleted in cascade: before a record is deactivated, its active dependants
 * must be resolved first. The response lists them so the screen can show what blocks the change.
 */
class DependencyGuard
{
    /**
     * @param  array<string, int>  $dependencies  Human label => count of active dependants.
     */
    public function assertNone(string $record, array $dependencies): void
    {
        $found = array_filter($dependencies, fn (int $count) => $count > 0);
        if ($found === []) {
            return;
        }
        $details = collect($found)->map(fn (int $count, string $label) => ['label' => $label, 'count' => $count])->values()->all();
        $summary = collect($found)->map(fn (int $count, string $label) => "{$count} {$label}")->implode(', ');

        throw new HttpResponseException(response()->json([
            'message' => "No puedes desactivar {$record} porque tiene {$summary}. Resuélvelos primero.",
            'code' => 'HAS_ACTIVE_DEPENDENCIES',
            'dependencies' => $details,
            'errors' => (object) ['status' => ["Tiene {$summary}."]],
        ], 409));
    }

    /** Exams that have not happened yet and were not cancelled. */
    public function upcomingExams(): Builder
    {
        return DB::table('exams')->where('exams.status', '!=', 'CANCELLED')
            ->whereDate('exams.exam_date', '>=', CarbonImmutable::today('America/La_Paz')->toDateString());
    }

    public function upcomingExamsInRoom(int $roomId, ?CarbonImmutable $until = null): int
    {
        $query = $this->upcomingExams()->where(function (Builder $query) use ($roomId) {
            $query->where('exams.room_id', $roomId);
            if (DB::getSchemaBuilder()->hasTable('exam_rooms')) {
                $query->orWhereExists(fn (Builder $rooms) => $rooms->from('exam_rooms')
                    ->whereColumn('exam_rooms.exam_id', 'exams.id')->where('exam_rooms.room_id', $roomId));
            }
        });
        if ($until !== null) {
            $query->whereDate('exams.exam_date', '<=', $until->setTimezone('America/La_Paz')->toDateString());
        }

        return $query->count();
    }

    public function upcomingExamsForOfferings(Builder|array $offeringIds): int
    {
        return $this->upcomingExams()->whereIn('exams.course_offering_id', $offeringIds)->count();
    }

    public function activeOfferings(string $column, int $id): int
    {
        return DB::table('course_offerings')->where($column, $id)->where('status', 'ACTIVE')->count();
    }
}
