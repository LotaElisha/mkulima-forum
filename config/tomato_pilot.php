<?php

return [
    'enabled' => (bool) env('TOMATO_PILOT_ENABLED', false),
    'farmer_ids' => array_filter(explode(',', (string) env('TOMATO_PILOT_FARMER_IDS', ''))),
    'reviewer_ids' => array_filter(explode(',', (string) env('TOMATO_PILOT_REVIEWER_IDS', ''))),
];
