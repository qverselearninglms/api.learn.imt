<?php

namespace App\Modules\Insights\Support;

/**
 * What each prediction looks at (2026-12-14). Every input is scaled to 0..1,
 * has a "typical" centre, a starting (expert) weight and a plain-English
 * reason, so every score can be explained as "these inputs pushed it up".
 * Weights are re-learned from real outcomes by ExplainableModel::train(),
 * but the inputs and their meaning stay fixed and readable here.
 *
 * Positive weight = raises the risk. Scores are probabilities (0..1).
 */
final class ModelCatalog
{
    public const KINDS = ['COURSE_RISK', 'DISENGAGEMENT', 'FEE_RISK'];

    /** @return array<string, array{title: string, question: string, label: string, audience: string, bias: float, features: array<string, array{label: string, centre: float, weight: float, up: string, down: string}>}> */
    public static function all(): array
    {
        return [
            'COURSE_RISK' => [
                'title' => 'Course failure risk',
                'question' => 'How likely is this student to fail this course this term?',
                'label' => 'Learned from: courses whose result was published, failed (grade point 0) or passed.',
                'audience' => 'Tutor of the course, super admin; the student sees study tips, never the score.',
                'bias' => -1.4,
                'features' => [
                    'ca_rank' => ['label' => 'Continuous assessment rank in class (0 = lowest)', 'centre' => 0.5, 'weight' => -2.0, 'up' => 'Continuous assessment is in the lower part of the class', 'down' => 'Continuous assessment is above most of the class'],
                    'practice_avg' => ['label' => 'Average practice test score for this course', 'centre' => 0.6, 'weight' => -1.5, 'up' => 'Practice test scores for this course are low', 'down' => 'Practice test scores for this course are good'],
                    'practice_none' => ['label' => 'Has not taken any practice test for this course', 'centre' => 0.5, 'weight' => 0.4, 'up' => 'Has not taken any practice test for this course', 'down' => 'Has practised this course'],
                    'course_activity' => ['label' => 'Activity on this course in the last 14 days', 'centre' => 0.3, 'weight' => -1.0, 'up' => 'Little activity on this course in the last two weeks', 'down' => 'Active on this course recently'],
                    'days_inactive' => ['label' => 'Days since last portal activity (30+ = 1)', 'centre' => 0.2, 'weight' => 1.5, 'up' => 'Has not used the portal for a while', 'down' => 'Uses the portal regularly'],
                    'prior_gpa' => ['label' => 'Current CGPA as a share of the scale maximum', 'centre' => 0.5, 'weight' => -2.0, 'up' => 'CGPA so far is low', 'down' => 'CGPA so far is good'],
                    'carryover' => ['label' => 'Outstanding carry-over units (12+ = 1)', 'centre' => 0.1, 'weight' => 1.2, 'up' => 'Has outstanding carry-over courses', 'down' => 'No carry-over courses'],
                ],
            ],
            'DISENGAGEMENT' => [
                'title' => 'Drop-out / disengagement risk',
                'question' => 'How likely is this student to stop using the portal in the next 30 days?',
                'label' => 'Learned from: snapshots at least 30 days old, labelled by whether the student was active afterwards.',
                'audience' => 'Super admin; the student sees encouragement and next steps, never the score.',
                'bias' => -1.6,
                'features' => [
                    'days_inactive' => ['label' => 'Days since last portal activity (30+ = 1)', 'centre' => 0.2, 'weight' => 2.5, 'up' => 'Has not used the portal for a while', 'down' => 'Used the portal recently'],
                    'active_days' => ['label' => 'Days active in the last 30 (20+ = 1)', 'centre' => 0.3, 'weight' => -1.5, 'up' => 'Active on few days this month', 'down' => 'Active on many days this month'],
                    'activity_drop' => ['label' => 'Drop in activity, last 14 days vs the 14 before', 'centre' => 0.3, 'weight' => 1.2, 'up' => 'Activity has dropped compared with two weeks ago', 'down' => 'Activity is steady or rising'],
                    'fees_outstanding' => ['label' => 'Has unpaid mandatory fees', 'centre' => 0.3, 'weight' => 0.8, 'up' => 'Has unpaid fees', 'down' => 'Fees are settled'],
                    'prior_gpa' => ['label' => 'Current CGPA as a share of the scale maximum', 'centre' => 0.5, 'weight' => -1.0, 'up' => 'CGPA so far is low', 'down' => 'CGPA so far is good'],
                ],
            ],
            'FEE_RISK' => [
                'title' => 'Late fee payment risk',
                'question' => 'How likely is this student to still owe this session\'s fees 45 days from now?',
                'label' => 'Learned from: outstanding invoices 45 days later, still unpaid or paid.',
                'audience' => 'Super admin and bursary reports; the student sees a friendly reminder, never the score.',
                'bias' => -0.6,
                'features' => [
                    'outstanding_ratio' => ['label' => 'Share of this session\'s fees still unpaid', 'centre' => 0.5, 'weight' => 1.5, 'up' => 'Most of this session\'s fees are unpaid', 'down' => 'Most fees are already paid'],
                    'overdue' => ['label' => 'Days overdue (60+ = 1)', 'centre' => 0.1, 'weight' => 1.8, 'up' => 'Fees are past their due date', 'down' => 'Fees are not overdue'],
                    'late_history' => ['label' => 'Share of past invoices paid late or not at all', 'centre' => 0.3, 'weight' => 1.5, 'up' => 'Has paid late before', 'down' => 'Has usually paid on time'],
                    'days_inactive' => ['label' => 'Days since last portal activity (30+ = 1)', 'centre' => 0.2, 'weight' => 0.8, 'up' => 'Has not used the portal for a while', 'down' => 'Uses the portal regularly'],
                ],
            ],
        ];
    }

    public static function get(string $kind): array
    {
        return self::all()[$kind] ?? throw new \InvalidArgumentException("Unknown insight kind $kind");
    }

    /** The starting weights, used until enough real outcomes exist to learn better ones. */
    public static function defaultWeights(string $kind): array
    {
        $def = self::get($kind);
        return ['bias' => $def['bias'], 'weights' => array_map(fn ($f) => $f['weight'], $def['features']), 'centres' => array_map(fn ($f) => $f['centre'], $def['features'])];
    }

    public static function level(float $score): string
    {
        return $score >= 0.6 ? 'HIGH' : ($score >= 0.35 ? 'MEDIUM' : 'LOW');
    }
}
