<?php

return [
    'partial_prefill_enabled' => env(
        'ATS_BULK_EMAIL_PARTIAL_PREFILL_ENABLED',
        false
    ),

    'test_email_only' => env(
        'ATS_BULK_EMAIL_TEST_ONLY',
        false
    ),
];
