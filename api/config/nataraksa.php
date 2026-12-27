<?php

declare(strict_types=1);

return [
    'max_upload_bytes' => (int) env('NR_MAX_UPLOAD_BYTES', 5 * 1024 * 1024),
    'private_disk' => env('NR_PRIVATE_DISK', env('FILESYSTEM_DISK', 'local')),
    'auto_dispatch_file_verify' => (bool) env('NR_AUTO_DISPATCH_FILE_VERIFY', true),
];
