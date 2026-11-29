<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * The name of whoever rated an appraisal, as the account is named NOW.
 * evaluations.evaluator_name is a copy taken when the appraisal was saved, so renaming
 * the supervisor's account (e.g. "Supervisor Test One" → the real name) left the old name
 * on the printed form. This reads the current name and falls back to the saved copy
 * (e.g. when the account was deleted).
 */
class EvaluatorName
{
    private static array $cache = [];

    public static function of($e): ?string
    {
        if (!$e) return null;
        $id = (int) ($e->evaluator_id ?? 0);
        if ($id) {
            if (!array_key_exists($id, self::$cache)) {
                self::$cache[$id] = DB::table('users')->where('id', $id)->value('name');
            }
            if (self::$cache[$id]) return self::$cache[$id];
        }
        return $e->evaluator_name ?? null;
    }
}