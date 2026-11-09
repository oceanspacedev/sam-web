<?php

return [
    'upload_cutoff' => [
        'day' => env('PLAN_VISIT_UPLOAD_CUTOFF_DAY', 'wednesday'),
        'time' => env('PLAN_VISIT_UPLOAD_CUTOFF_TIME', '17:00'),
    ],

    // Seconds a second check-in of the same user waits for the first to finish.
    'checkin_lock_wait_seconds' => (int) env('VISIT_CHECKIN_LOCK_WAIT_SECONDS', 10),
];
