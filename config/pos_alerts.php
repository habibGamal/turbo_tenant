<?php

declare(strict_types=1);

return [
    'email' => env('POS_STUCK_ALERT_EMAIL'),
    'threshold_minutes' => (int) env('POS_STUCK_ALERT_MINUTES', 30),
    'max_age_hours' => (int) env('POS_STUCK_ALERT_MAX_AGE_HOURS', 48),
];
