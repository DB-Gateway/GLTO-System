<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\DatabaseBackup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;

class DatabaseBackupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Other test processes may reset the shared fake local disk.
        Storage::set('local', Storage::fake('database_backup_test_'.getmypid()));
    }

    public function test_guests_cannot_view_or_download_a_database_backup(): void
    {
        $this->get(route('admin.database-backup.index'))->assertRedirect(route('login'));
        $this->post(route('admin.database-backup.download'), ['scope' => 'full'])
            ->assertRedirect(route('login'));
    }

    #[DataProvider('unauthorizedRoles')]
    public function test_only_it_administrators_can_access_the_backup_page_and_download(string $role): void
    {
        $user = User::factory()->create(['role' => $role, 'status' => 'active']);

        $this->actingAs($user)->get(route('admin.database-backup.index'))->assertForbidden();
        $this->post(route('admin.database-backup.download'), ['scope' => 'full'])->assertForbidden();
        $this->get(route('dashboard'))->assertOk()->assertDontSee(route('admin.database-backup.index'));
    }

    public static function unauthorizedRoles(): array
    {
        return [
            'LTO admin' => [User::ROLE_LTO_ADMIN],
            'supervisor' => [User::ROLE_LTO_SUPERVISOR],
            'staff' => [User::ROLE_LTO_STAFF],
            'dealer' => [User::ROLE_DEALERS],
            'CNC' => [User::ROLE_CNC],
            'GM' => [User::ROLE_GM],
            'unassigned role' => ['Viewer'],
        ];
    }

    public function test_inactive_it_administrators_cannot_create_backups(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN, 'status' => 'inactive']);
        $this->assertFalse(Gate::forUser($admin)->allows('backup-database'));

        $this->actingAs($admin)->get(route('admin.database-backup.index'))->assertRedirect(route('login'));
        $this->actingAs($admin)->post(route('admin.database-backup.download'), ['scope' => 'full'])
            ->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_active_administrator_can_choose_all_or_specific_database_tables(): void
    {
        $admin = $this->administrator();

        $this->actingAs($admin)->get(route('dashboard'))->assertOk()
            ->assertSee(route('admin.database-backup.index'));
        $this->get(route('admin.database-backup.index'))->assertOk()
            ->assertViewIs('admin.database-backup')
            ->assertSeeText('Database Backup')->assertSeeText('Back Up Database')
            ->assertSee(route('admin.database-backup.download'))
            ->assertSee('value="full"', false)->assertSee('value="tables"', false)
            ->assertViewHas('tables', function (array $tables): bool {
                $sorted = $tables;
                sort($sorted);

                return $tables === $sorted
                    && in_array('users', $tables, true)
                    && in_array('lto_records', $tables, true)
                    && in_array('migrations', $tables, true)
                    && ! in_array('sqlite_sequence', $tables, true);
            });

        $this->assertDatabaseCount('users', 1);
    }

    #[DataProvider('invalidBackupRequests')]
    public function test_invalid_scopes_and_table_names_are_rejected(array $payload, string $field): void
    {
        $this->actingAs($this->administrator())
            ->from(route('admin.database-backup.index'))
            ->post(route('admin.database-backup.download'), $payload)
            ->assertRedirect(route('admin.database-backup.index'))
            ->assertSessionHasErrors($field);

        $this->assertDatabaseCount('users', 1);
    }

    public static function invalidBackupRequests(): array
    {
        return [
            'missing scope' => [[], 'scope'],
            'unknown scope' => [['scope' => 'arbitrary'], 'scope'],
            'missing selection' => [['scope' => 'tables'], 'tables'],
            'empty selection' => [['scope' => 'tables', 'tables' => []], 'tables'],
            'selection must be an array' => [['scope' => 'tables', 'tables' => 'users'], 'tables'],
            'unknown table' => [['scope' => 'tables', 'tables' => ['missing_database_table']], 'tables.0'],
            'SQL injection' => [['scope' => 'tables', 'tables' => ['users; DROP TABLE users; --']], 'tables.0'],
            'command option injection' => [['scope' => 'tables', 'tables' => ['--all-databases']], 'tables.0'],
        ];
    }

    public function test_full_backup_restores_all_tables_and_data_without_changing_the_source(): void
    {
        $admin = $this->administrator();
        $this->createBackupFixtures();
        $tableNames = app(DatabaseBackup::class)->tableNames();
        $before = $this->databaseRows($tableNames);

        $sql = $this->downloadSql($this->actingAs($admin)
            ->post(route('admin.database-backup.download'), ['scope' => 'full']));
        $restored = $this->restore($sql);

        $restoredTables = $restored->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")
            ->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame($tableNames, $restoredTables);
        foreach ($before as $table => $rows) {
            $actual = $restored->query('SELECT * FROM "'.str_replace('"', '""', $table).'"')->fetchAll(PDO::FETCH_ASSOC);
            $this->assertEquals($rows, $actual, 'Restored data differs for '.$table);
        }
        $this->assertSame($before, $this->databaseRows($tableNames));
        $this->assertSame([], $restored->query('PRAGMA foreign_key_check')->fetchAll());

        $this->assertSame(1, (int) $restored->query('SELECT COUNT(*) FROM backup_fixture_view')->fetchColumn());
        $this->assertSame(1, (int) $restored->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = 'backup_fixture_label_unique'")->fetchColumn());
        $auditCount = (int) $restored->query('SELECT COUNT(*) FROM backup_fixture_audit')->fetchColumn();
        $restored->exec("INSERT INTO backup_fixture_parents (label) VALUES ('Created after restore')");
        $this->assertSame(10, (int) $restored->lastInsertId(), 'Restore must preserve the AUTOINCREMENT high water mark.');
        $this->assertSame($auditCount + 1, (int) $restored->query('SELECT COUNT(*) FROM backup_fixture_audit')->fetchColumn());
    }

    public function test_selected_table_backup_contains_only_the_requested_tables_and_data(): void
    {
        $admin = $this->administrator();
        $this->createBackupFixtures();
        $selected = ['backup_fixture_children', 'backup_fixture_parents'];
        $before = $this->databaseRows($selected);

        $sql = $this->downloadSql($this->actingAs($admin)->post(route('admin.database-backup.download'), [
            'scope' => 'tables', 'tables' => $selected,
        ]));
        $restored = $this->restore($sql);

        $this->assertSame($selected, $restored->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")
            ->fetchAll(PDO::FETCH_COLUMN));
        foreach ($before as $table => $rows) {
            $this->assertEquals($rows, $restored->query('SELECT * FROM "'.$table.'"')->fetchAll(PDO::FETCH_ASSOC));
        }
        $this->assertSame([], $restored->query('PRAGMA foreign_key_check')->fetchAll());
        $this->assertSame($before, $this->databaseRows($selected));
        $this->assertStringNotContainsString('CREATE TABLE "users"', $sql);
    }

    public function test_a_failed_backup_returns_a_useful_error_without_exposing_details(): void
    {
        $admin = $this->administrator();
        $this->partialMock(DatabaseBackup::class, function ($mock): void {
            $mock->shouldReceive('create')->once()
                ->andThrow(new RuntimeException('Internal database password: do-not-expose'));
        });

        $this->actingAs($admin)->from(route('admin.database-backup.index'))
            ->post(route('admin.database-backup.download'), ['scope' => 'full'])
            ->assertRedirect(route('admin.database-backup.index'))
            ->assertSessionHas('error', fn ($message) => ! str_contains($message, 'do-not-expose'));
        $this->assertDatabaseCount('users', 1);
    }

    private function administrator(): User
    {
        return User::factory()->create(['role' => User::ROLE_IT_ADMIN, 'status' => 'active']);
    }

    private function downloadSql(TestResponse $response): string
    {
        $response->assertOk()->assertDownload();
        $this->assertInstanceOf(BinaryFileResponse::class, $response->baseResponse);
        $path = $response->baseResponse->getFile()->getPathname();

        try {
            $this->assertStringContainsString('.sql', $response->headers->get('Content-Disposition'));
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
            $sql = file_get_contents($path);
            $this->assertNotFalse($sql);
            $this->assertNotSame('', $sql);

            return $sql;
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    private function restore(string $sql): PDO
    {
        $restored = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $restored->exec($sql);

        return $restored;
    }

    private function databaseRows(array $tables): array
    {
        $rows = [];
        foreach ($tables as $table) {
            $rows[$table] = DB::table($table)->get()->map(fn ($row) => (array) $row)->all();
        }

        return $rows;
    }

    private function createBackupFixtures(): void
    {
        DB::unprepared('CREATE TABLE backup_fixture_parents (id INTEGER PRIMARY KEY AUTOINCREMENT, label TEXT NOT NULL, optional TEXT, binary BLOB, amount REAL)');
        DB::unprepared('CREATE UNIQUE INDEX backup_fixture_label_unique ON backup_fixture_parents (label)');
        DB::unprepared('CREATE TABLE backup_fixture_children (id INTEGER PRIMARY KEY, parent_id INTEGER NOT NULL REFERENCES backup_fixture_parents(id), note TEXT)');
        DB::unprepared('CREATE TABLE backup_fixture_audit (id INTEGER PRIMARY KEY AUTOINCREMENT, note TEXT)');
        DB::unprepared('CREATE TRIGGER backup_fixture_insert AFTER INSERT ON backup_fixture_parents BEGIN INSERT INTO backup_fixture_audit (note) VALUES (NEW.label); END');
        DB::unprepared('CREATE VIEW backup_fixture_view AS SELECT id, label FROM backup_fixture_parents');
        DB::insert("INSERT INTO backup_fixture_parents (id, label, optional, binary, amount) VALUES (1, ?, NULL, X'0001275CFF', ?)", ["O'Brien\nC:\\backups\\資料 🚗", -12.25]);
        DB::table('backup_fixture_children')->insert(['id' => 1, 'parent_id' => 1, 'note' => '']);
        DB::table('backup_fixture_parents')->insert(['id' => 9, 'label' => 'Deleted high water mark']);
        DB::table('backup_fixture_parents')->where('id', 9)->delete();
    }
}
