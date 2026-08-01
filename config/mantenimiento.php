<?php

return [
    'directorio_respaldos' => env('BACKUP_DIRECTORY', 'backups/base-datos'),
    'disco_externo' => env('BACKUP_OFFSITE_DISK'),
    'directorio_externo' => env('BACKUP_OFFSITE_DIRECTORY', 'pollo-fresco/base-datos'),
    'google_drive' => [
        'credenciales' => env('GOOGLE_DRIVE_CREDENTIALS', storage_path('app/secure/google-drive-credentials.json')),
        'carpeta_id' => env('GOOGLE_DRIVE_FOLDER_ID', ''),
        'carpeta_nombre' => env('GOOGLE_DRIVE_FOLDER_NAME', 'Respaldos Pollo Fresco'),
        'habilitado' => env('GOOGLE_DRIVE_ENABLED', true),
        'redirect_uri' => env('GOOGLE_DRIVE_REDIRECT_URI', 'http://localhost:4200/api/mantenimiento/google-drive/callback'),
        'frontend_url' => env('FRONTEND_URL', 'http://localhost:4200'),
    ],
    'retencion' => [
        'diario' => 7,
        'semanal' => 4,
        'mensual' => 6,
        'pre-restauracion' => 5,
        'pre-reinicio' => 5,
        'pre-fabrica' => 5,
        'manual' => 10,
    ],
];
