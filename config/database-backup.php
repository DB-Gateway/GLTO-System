<?php

return [
    // Leave blank to find mysqldump / mariadb-dump on PATH or beside XAMPP PHP.
    'dump_binary' => env('DATABASE_BACKUP_DUMP_BINARY'),
    'timeout' => 300,
];
