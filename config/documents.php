<?php

return [
    'disk' => env('DOCUMENTS_DISK', 'local'),
    'max_size_kb' => (int) env('DOCUMENTS_MAX_KB', 20480),
    'allowed_extensions' => ['pdf', 'jpg', 'jpeg', 'png'],
    'allowed_mimes' => ['application/pdf', 'image/jpeg', 'image/png'],
];
