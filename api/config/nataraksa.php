<?php

declare(strict_types=1);

return [
    'max_upload_bytes' => (int) env('NR_MAX_UPLOAD_BYTES', 5 * 1024 * 1024),
    'private_disk' => env('NR_PRIVATE_DISK', env('FILESYSTEM_DISK', 'local')),
    'auto_dispatch_file_verify' => (bool) env('NR_AUTO_DISPATCH_FILE_VERIFY', true),
    'whatsapp_verify_token' => (string) env('NR_WHATSAPP_VERIFY_TOKEN', 'nr_wa_verify_dev_token'),
    'whatsapp_app_secret' => (string) env('NR_WHATSAPP_APP_SECRET', 'nr_wa_hmac_dev_secret'),
];
