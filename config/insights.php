<?php

/*
 * Insights & personalisation (2026-12-14). Day-to-day switches live in the
 * insight_settings table (super admin page); these are per-institution facts.
 */
return [
    // Maximum of this institution's CGPA scale (5 on the Nigerian 5-point scale, 4 elsewhere).
    'gpa_scale' => (float) env('INSIGHTS_GPA_SCALE', 5),
];
