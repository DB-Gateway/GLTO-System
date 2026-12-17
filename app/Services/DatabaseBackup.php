<?php

namespace App\Services;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;
use Throwable;

class DatabaseBackup
{
    /** @return list<string> */
    public function tableNames(): array
    {
        $connection = DB::connection();
        $schema = in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)
            ? $connection->getDatabaseName() : 'main';
        $tables = array_column($connection->getSchemaBuilder()->getTables($schema), 'name');
        sort($tables, SORT_STRING);

        return $tables;
    }

    /** @return array{path: string, filename: string} */
    public function create(array $tables = [], bool $fullDatabase = true): array
    {
        $connection = DB::connection();
        $driver = $connection->getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb', 'sqlite'], true)) {
            throw new RuntimeException('Database backups require MySQL, MariaDB, or SQLite.');
        }

        $available = $this->tableNames();
        $tables = $fullDatabase ? $available : array_values(array_unique($tables));
        if ((! $fullDatabase && $tables === []) || array_diff($tables, $available) !== []) {
            throw new InvalidArgumentException('Choose existing database tables to back up.');
        }

        $disk = Storage::disk('local');
        $directory = $disk->path('database-backups');
        if (! is_dir($directory) && ! $disk->makeDirectory('database-backups')) {
            throw new RuntimeException('Could not create the private database backup directory.');
        }
        if (! is_dir($directory) || ! is_writable($directory)) {
            throw new RuntimeException('The private database backup directory is not writable.');
        }
        @chmod($directory, 0700);
        $path = tempnam($directory, 'backup-');
        if ($path === false) {
            throw new RuntimeException('Could not create a private database backup file.');
        }
        @chmod($path, 0600);

        try {
            if ($driver === 'sqlite') {
                $this->dumpSqlite($connection, $tables, $fullDatabase, $path);
            } else {
                $this->dumpMysql($connection, $tables, $fullDatabase, $path);
            }

            clearstatcache(true, $path);
            if (filesize($path) === 0) {
                throw new RuntimeException('The database backup was empty.');
            }
        } catch (Throwable $exception) {
            @unlink($path);
            throw $exception;
        }

        $database = Str::slug(pathinfo($connection->getDatabaseName(), PATHINFO_FILENAME), '_') ?: 'database';
        $scope = $fullDatabase ? 'full' : (count($tables) === 1 ? Str::slug($tables[0], '_') : 'selected_tables');

        return [
            'path' => $path,
            'filename' => $database.'_'.$scope.'_'.now()->format('Y-m-d_His').'.sql',
        ];
    }

    private function dumpMysql(Connection $connection, array $tables, bool $fullDatabase, string $path): void
    {
        $configuration = array_merge($connection->getConfig(), $connection->getConfig('write') ?? []);
        $credentials = tempnam(dirname($path), 'connection-');
        if ($credentials === false) {
            throw new RuntimeException('Could not create private database connection settings.');
        }
        @chmod($credentials, 0600);

        try {
            $options = [
                'user' => $configuration['username'] ?? '',
                'password' => $configuration['password'] ?? '',
            ];
            if (! empty($configuration['unix_socket'])) {
                $options['socket'] = $configuration['unix_socket'];
            } else {
                $host = $configuration['host'] ?? '127.0.0.1';
                $options['host'] = is_array($host) ? $host[0] : $host;
                $options['port'] = $configuration['port'] ?? 3306;
                $options['protocol'] = 'TCP';
            }

            foreach ([PDO::MYSQL_ATTR_SSL_CA => 'ssl-ca', PDO::MYSQL_ATTR_SSL_CERT => 'ssl-cert', PDO::MYSQL_ATTR_SSL_KEY => 'ssl-key'] as $key => $option) {
                if (! empty($configuration['options'][$key])) {
                    $options[$option] = $configuration['options'][$key];
                }
            }

            $settings = "[client]\n";
            foreach ($options as $key => $value) {
                $settings .= $key.'="'.strtr((string) $value, ['\\' => '\\\\', '"' => '\\"', "\n" => '\\n', "\r" => '\\r', "\t" => '\\t'])."\"\n";
            }
            if (file_put_contents($credentials, $settings) === false) {
                throw new RuntimeException('Could not write private database connection settings.');
            }

            $command = [
                $this->dumpBinary(),
                '--defaults-extra-file='.$credentials,
                '--single-transaction', '--quick', '--hex-blob', '--skip-lock-tables', '--skip-dump-date',
                '--no-tablespaces', '--default-character-set=utf8mb4', '--triggers',
                '--result-file='.$path,
            ];
            if ($fullDatabase) {
                $command[] = '--routines';
                $command[] = '--events';
            }
            $command[] = '--';
            $command[] = $connection->getDatabaseName();
            if (! $fullDatabase) {
                array_push($command, ...$tables);
            }

            $process = new Process($command, null, ['MYSQL_PWD' => false]);
            $process->setTimeout((float) config('database-backup.timeout', 300));

            try {
                $process->mustRun();
            } catch (ProcessFailedException $exception) {
                // On some Windows/XAMPP installations mysqldump cannot initialize a
                // TCP socket even though PHP's already-open PDO connection works.
                // Produce the same SQL backup through that connection instead.
                Log::warning('External MySQL database dump failed; using the PDO backup fallback.', [
                    'driver' => $connection->getDriverName(),
                    'database' => $connection->getDatabaseName(),
                ]);

                $this->dumpMysqlWithPdo($connection, $tables, $fullDatabase, $path);
            }
        } finally {
            @unlink($credentials);
        }
    }

    /**
     * Write a portable MySQL SQL dump without launching mysqldump.
     *
     * This intentionally uses the application's established PDO connection. It
     * is a reliable fallback for local Windows servers where a child mysqldump
     * process cannot create a socket, and never puts credentials in a command.
     */
    private function dumpMysqlWithPdo(Connection $connection, array $tables, bool $fullDatabase, string $path): void
    {
        $file = fopen($path, 'wb');
        if ($file === false) {
            throw new RuntimeException('Could not open the database backup file.');
        }

        $write = static function (string $sql) use ($file): void {
            $length = strlen($sql);
            $offset = 0;
            while ($offset < $length) {
                $written = fwrite($file, substr($sql, $offset));
                if ($written === false || $written === 0) {
                    throw new RuntimeException('Could not finish writing the database backup.');
                }
                $offset += $written;
            }
        };
        $identifier = static fn (string $name): string => '`'.str_replace('`', '``', $name).'`';

        try {
            // A transaction gives InnoDB tables one consistent read snapshot.
            $connection->transaction(function () use ($connection, $tables, $fullDatabase, $write, $identifier): void {
                $pdo = $connection->getPdo();
                $write("-- Gateway New Vehicle Registration System database backup (MySQL via PDO)\nSET FOREIGN_KEY_CHECKS=0;\n\n");

                $views = $fullDatabase ? $this->mysqlViewNames($pdo, $connection->getDatabaseName()) : [];
                foreach ($views as $view) {
                    $write('DROP VIEW IF EXISTS '.$identifier($view).";\n");
                }
                foreach ($tables as $table) {
                    $create = $this->mysqlCreateStatement($pdo, 'TABLE', $table);
                    $write('DROP TABLE IF EXISTS '.$identifier($table).";\n".$create.";\n\n");
                }

                foreach ($tables as $table) {
                    $columns = $pdo->query('SHOW COLUMNS FROM '.$identifier($table))->fetchAll(PDO::FETCH_ASSOC);
                    if ($columns === []) {
                        continue;
                    }
                    $names = array_column($columns, 'Field');
                    $binaryColumns = [];
                    foreach ($columns as $column) {
                        $binaryColumns[$column['Field']] = preg_match('/\\b(binary|varbinary|tinyblob|blob|mediumblob|longblob|bit)\\b/i', (string) $column['Type']) === 1;
                    }
                    $columnList = implode(', ', array_map($identifier, $names));
                    $rows = $pdo->query('SELECT * FROM '.$identifier($table));
                    while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
                        $values = [];
                        foreach ($names as $name) {
                            $value = $row[$name];
                            if ($value === null) {
                                $values[] = 'NULL';
                            } elseif ($binaryColumns[$name]) {
                                $values[] = "X'".bin2hex((string) $value)."'";
                            } else {
                                $quoted = $pdo->quote((string) $value);
                                if ($quoted === false) {
                                    throw new RuntimeException('Could not encode a database value for the SQL backup.');
                                }
                                $values[] = $quoted;
                            }
                        }
                        $write('INSERT INTO '.$identifier($table).' ('.$columnList.') VALUES ('.implode(', ', $values).");\n");
                    }
                    $write("\n");
                }

                foreach ($views as $view) {
                    $create = $this->mysqlCreateStatement($pdo, 'VIEW', $view);
                    $write($create.";\n\n");
                }
                if ($fullDatabase) {
                    $this->writeMysqlProgrammableObjects($pdo, $connection->getDatabaseName(), $write, $identifier);
                }

                $write("SET FOREIGN_KEY_CHECKS=1;\n");
            });
        } finally {
            fclose($file);
        }
    }

    /** @return list<string> */
    private function mysqlViewNames(PDO $pdo, string $database): array
    {
        $views = [];
        $statement = $pdo->query('SHOW FULL TABLES FROM `'.str_replace('`', '``', $database).'`');
        while ($row = $statement->fetch(PDO::FETCH_NUM)) {
            if (isset($row[1]) && strtoupper((string) $row[1]) === 'VIEW') {
                $views[] = (string) $row[0];
            }
        }

        return $views;
    }

    private function mysqlCreateStatement(PDO $pdo, string $type, string $name): string
    {
        $identifier = '`'.str_replace('`', '``', $name).'`';
        $row = $pdo->query('SHOW CREATE '.$type.' '.$identifier)->fetch(PDO::FETCH_ASSOC);
        if (! is_array($row)) {
            throw new RuntimeException("Could not read the SQL definition for database {$type} {$name}.");
        }

        foreach ($row as $column => $value) {
            if (str_starts_with(strtolower($column), 'create ')) {
                return (string) $value;
            }
        }

        throw new RuntimeException("Could not read the SQL definition for database {$type} {$name}.");
    }

    /** @param callable(string): void $write */
    private function writeMysqlProgrammableObjects(PDO $pdo, string $database, callable $write, callable $identifier): void
    {
        foreach ($pdo->query('SHOW TRIGGERS') as $trigger) {
            $row = $pdo->query('SHOW CREATE TRIGGER '.$identifier((string) $trigger['Trigger']))->fetch(PDO::FETCH_ASSOC);
            $create = $row['SQL Original Statement'] ?? null;
            if ($create) {
                $write("DELIMITER ;;\n".$create." ;;\nDELIMITER ;\n\n");
            }
        }

        $routines = $pdo->prepare('SELECT ROUTINE_NAME, ROUTINE_TYPE FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = ? ORDER BY ROUTINE_TYPE, ROUTINE_NAME');
        $routines->execute([$database]);
        while ($routine = $routines->fetch(PDO::FETCH_ASSOC)) {
            $type = strtoupper((string) $routine['ROUTINE_TYPE']);
            $row = $pdo->query('SHOW CREATE '.$type.' '.$identifier((string) $routine['ROUTINE_NAME']))->fetch(PDO::FETCH_ASSOC);
            $create = $row['Create '.ucfirst(strtolower($type))] ?? null;
            if ($create) {
                $write("DELIMITER ;;\n".$create." ;;\nDELIMITER ;\n\n");
            }
        }

        foreach ($pdo->query('SHOW EVENTS FROM `'.str_replace('`', '``', $database).'`') as $event) {
            $row = $pdo->query('SHOW CREATE EVENT '.$identifier((string) $event['Name']))->fetch(PDO::FETCH_ASSOC);
            $create = $row['Create Event'] ?? null;
            if ($create) {
                $write("DELIMITER ;;\n".$create." ;;\nDELIMITER ;\n\n");
            }
        }
    }

    private function dumpBinary(): string
    {
        if ($configured = config('database-backup.dump_binary')) {
            return $configured;
        }

        $finder = new ExecutableFinder;
        foreach (['mysqldump', 'mariadb-dump'] as $name) {
            if ($binary = $finder->find($name)) {
                return $binary;
            }
        }

        // XAMPP's database utilities are not necessarily on the web server's PATH.
        $xampp = dirname(PHP_BINARY, 2).DIRECTORY_SEPARATOR.'mysql'.DIRECTORY_SEPARATOR.'bin'.DIRECTORY_SEPARATOR.'mysqldump.exe';
        if (is_file($xampp)) {
            return $xampp;
        }

        throw new RuntimeException('Install mysqldump or configure DATABASE_BACKUP_DUMP_BINARY.');
    }

    private function dumpSqlite(Connection $connection, array $tables, bool $fullDatabase, string $path): void
    {
        $file = fopen($path, 'wb');
        if ($file === false) {
            throw new RuntimeException('Could not open the database backup file.');
        }

        $write = static function (string $sql) use ($file): void {
            $length = strlen($sql);
            $offset = 0;
            while ($offset < $length) {
                $written = fwrite($file, substr($sql, $offset));
                if ($written === false || $written === 0) {
                    throw new RuntimeException('Could not finish writing the database backup.');
                }
                $offset += $written;
            }
        };
        $identifier = static fn (string $name): string => '"'.str_replace('"', '""', $name).'"';

        try {
            // A read transaction keeps every table at the same SQLite snapshot.
            $connection->transaction(function () use ($connection, $tables, $fullDatabase, $write, $identifier): void {
                $pdo = $connection->getPdo();
                $objects = $pdo->query("SELECT type, name, tbl_name, sql FROM sqlite_schema WHERE sql IS NOT NULL AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
                $write("-- Gateway New Vehicle Registration System database backup (SQLite)\nPRAGMA foreign_keys=OFF;\nBEGIN TRANSACTION;\n\n");

                foreach ($objects as $object) {
                    if ($fullDatabase && $object['type'] === 'view') {
                        $write('DROP VIEW IF EXISTS '.$identifier($object['name']).";\n");
                    }
                }
                foreach ($objects as $object) {
                    if ($object['type'] === 'table' && in_array($object['name'], $tables, true)) {
                        $write('DROP TABLE IF EXISTS '.$identifier($object['name']).";\n".$object['sql'].";\n\n");
                    }
                }

                foreach ($tables as $table) {
                    $columns = $pdo->query('PRAGMA table_xinfo('.$identifier($table).')')->fetchAll(PDO::FETCH_ASSOC);
                    $columns = array_values(array_filter($columns, static fn (array $column): bool => (int) $column['hidden'] === 0));
                    $names = array_map(static fn (array $column): string => $identifier($column['name']), $columns);
                    if ($names === []) {
                        continue;
                    }

                    // SQLite's quote() preserves storage types; encode NUL text as hex.
                    $expressions = array_map(static fn (string $column): string => "CASE WHEN typeof($column) = 'text' AND instr($column, char(0)) > 0 THEN 'CAST(X''' || hex($column) || ''' AS TEXT)' ELSE quote($column) END", $names);
                    $rows = $pdo->query('SELECT '.implode(', ', $expressions).' FROM '.$identifier($table));
                    while ($row = $rows->fetch(PDO::FETCH_NUM)) {
                        $write('INSERT INTO '.$identifier($table).' ('.implode(', ', $names).') VALUES ('.implode(', ', $row).");\n");
                    }
                    $write("\n");
                }

                $hasSequence = $pdo->query("SELECT COUNT(*) FROM sqlite_schema WHERE name = 'sqlite_sequence'")->fetchColumn();
                if ($hasSequence) {
                    foreach ($pdo->query('SELECT name, seq FROM sqlite_sequence')->fetchAll(PDO::FETCH_ASSOC) as $sequence) {
                        if (in_array($sequence['name'], $tables, true)) {
                            $name = $pdo->quote($sequence['name']);
                            $write('DELETE FROM sqlite_sequence WHERE name = '.$name.";\nINSERT INTO sqlite_sequence (name, seq) VALUES (".$name.', '.(int) $sequence['seq'].");\n");
                        }
                    }
                }

                foreach (['index', 'view', 'trigger'] as $type) {
                    foreach ($objects as $object) {
                        if ($object['type'] === $type && ($fullDatabase || ($type !== 'view' && in_array($object['tbl_name'], $tables, true)))) {
                            $write($object['sql'].";\n");
                        }
                    }
                }
                $write("\nCOMMIT;\nPRAGMA foreign_keys=ON;\n");
            });
        } finally {
            fclose($file);
        }
    }
}
