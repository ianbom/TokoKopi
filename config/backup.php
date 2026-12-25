<?php

return [
    'enabled' => env('BACKUP_ENABLED', false),
    'time' => env('BACKUP_SCHEDULE_TIME', '02:00'),
    'timezone' => env('BACKUP_TIMEZONE', 'Asia/Jakarta'),
    'directory' => storage_path('app/backups'),
    'mysqldump' => env('BACKUP_MYSQLDUMP_PATH', 'mysqldump'),
    'rclone' => env('BACKUP_RCLONE_PATH', 'rclone'),
    'rclone_config' => env('BACKUP_RCLONE_CONFIG'),
    'remote' => env('BACKUP_RCLONE_REMOTE', 'gdrive'),
    'folder' => env('BACKUP_GOOGLE_DRIVE_FOLDER', 'Laravel-Backups'),
    'delete_local' => env('BACKUP_DELETE_LOCAL_AFTER_UPLOAD', true),
    'attempts' => (int) env('BACKUP_UPLOAD_RETRIES', 3),
    'timeout' => (int) env('BACKUP_PROCESS_TIMEOUT', 3600),
    // Informational only. No automatic deletion of historical backups.
    'retention_days' => (int) env('BACKUP_RETENTION_DAYS', 30),
];
