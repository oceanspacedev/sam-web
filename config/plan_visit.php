<?php

return [
    'upload_cutoff' => [
        'day' => env('PLAN_VISIT_UPLOAD_CUTOFF_DAY', 'wednesday'),
        'time' => env('PLAN_VISIT_UPLOAD_CUTOFF_TIME', '17:00'),
    ],

    // Seconds a second check-in of the same user waits for the first to finish.
    'checkin_lock_wait_seconds' => (int) env('VISIT_CHECKIN_LOCK_WAIT_SECONDS', 10),

    // Seconds a plan write waits for another plan write of the same sales (one plan per target per week).
    'plan_lock_wait_seconds' => (int) env('PLAN_VISIT_LOCK_WAIT_SECONDS', 10),

    // Weekly Plan Visit report (Laporan > Plan Visit and GET /api/planvisit/report).
    'report' => [
        // LEAD/NOO targets count as dealers. When false, only outlets are counted.
        'include_registers' => (bool) env('PLAN_VISIT_REPORT_INCLUDE_REGISTERS', true),

        // Status of a "% plan visit" value (a whole number): the first entry whose `min` it reaches.
        // Keep the entries ordered from the highest `min` to the lowest.
        'status_thresholds' => [
            ['min' => 90, 'key' => 'tercapai', 'label' => 'Tercapai', 'color' => 'success'],
            ['min' => 70, 'key' => 'siap_siap', 'label' => 'Siap-siap', 'color' => 'warning'],
            ['min' => 0, 'key' => 'perlu_perhatian', 'label' => 'Perlu perhatian', 'color' => 'danger'],
        ],

        // Badge colour of "porsi plan" (planned share of the visited dealers) on the
        // admin page: the first entry whose `min` it reaches. Separate from the status above.
        'porsi_thresholds' => [
            ['min' => 70, 'color' => 'success'],
            ['min' => 50, 'color' => 'warning'],
            ['min' => 0, 'color' => 'danger'],
        ],
    ],
];
