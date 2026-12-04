<?php

/*
 * Only the keys this app changes; Livewire merges the rest from its own
 * config. Uploads go up to 50 MB for the old POS history import (real
 * files are 20-30 MB); each upload field still sets its own maxSize. PHP's
 * upload_max_filesize / post_max_size (and the web server's body limit)
 * must allow it too.
 */
return [
    'temporary_file_upload' => [
        'disk' => env('LIVEWIRE_TEMPORARY_FILE_UPLOAD_DISK'),
        'rules' => ['required', 'file', 'max:51200'],
        'directory' => null,
        'middleware' => null,
        'preview_mimes' => [
            'png', 'gif', 'bmp', 'svg', 'wav', 'mp4',
            'mov', 'avi', 'wmv', 'mp3', 'm4a',
            'jpg', 'jpeg', 'mpga', 'webp', 'wma',
        ],
        'max_upload_time' => 15,
        'cleanup' => true,
    ],
];
