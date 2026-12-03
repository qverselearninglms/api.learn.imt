<?php

namespace App\Modules\LegacyMigration\Steps;

use InvalidArgumentException;

/** The fixed order of the migration (docs/legacy-migration/RUNBOOK.md). */
final class StepCatalogue
{
    /** @var array<int, class-string<Step>> */
    private const STEPS = [
        PreflightStep::class,
        ArchiveStep::class,
        StructureStep::class,
        CoursesStep::class,
        StaffStep::class,
        StudentsStep::class,
        ApplicantsStep::class,
        PaymentsStep::class,
        EnrollmentsStep::class,
        ResultsStep::class,
        MoodleLinksStep::class,
        VerifyStep::class,
    ];

    /** @return array<string, Step> key => step, in order */
    public static function all(): array
    {
        $out = [];
        foreach (self::STEPS as $class) {
            $step = app($class);
            $out[$step->key()] = $step;
        }

        return $out;
    }

    public static function keys(): array
    {
        return array_keys(self::all());
    }

    public static function get(string $key): Step
    {
        $all = self::all();
        if (! isset($all[$key])) {
            throw new InvalidArgumentException("Unknown migration step [$key].");
        }

        return $all[$key];
    }

    public static function order(string $key): int
    {
        return array_search($key, self::keys(), true) + 1;
    }

    /** Every write step that must have a successful live run before $key may start. */
    public static function dependsOn(string $key): array
    {
        $deps = [];
        foreach (self::all() as $k => $step) {
            if ($k === $key) {
                break;
            }
            if (! $step->readOnly()) {
                $deps[] = $k;
            }
        }

        return self::get($key)->readOnly() ? [] : $deps;
    }
}
