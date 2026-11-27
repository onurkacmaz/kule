<?php

return [
    'api_key' => env('ANTHROPIC_API_KEY', ''),
    'model' => env('AI_MODEL', 'claude-sonnet-5-5'),
    'daily_limit' => (int) env('AI_INCIDENT_DRAFT_DAILY_LIMIT', 20),
];
