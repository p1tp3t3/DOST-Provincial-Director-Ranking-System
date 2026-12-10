<?php

namespace App\Http\Controllers\Modules;

use App\Events\MaintenanceModeChanged;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Throwable;

class MaintenanceController extends Controller
{
    public function index()
    {
        return inertia('Admin/Maintenance/Main', [
            'backups'           => $this->get_backups(),
            'storage_backups'   => $this->get_storage_backups(),
            'system_backups'    => $this->get_system_backups(),
            'system_info'       => $this->get_system_info(),
            'storage_info'      => $this->get_storage_info(),
            'maintenance_mode'  => (bool) Cache::get('app_maintenance_mode', false),
            'breakglass_password_set' => (bool) config('breakglass.password_hash'),
        ]);
    }

    // ── Maintenance Mode Toggle ────────────────────────────────────

    public function toggle_maintenance()
    {
        $current = (bool) Cache::get('app_maintenance_mode', false);

        if ($current) {
            Cache::forget('app_maintenance_mode');
            $msg = 'Maintenance mode disabled. The system is now live.';
        } else {
            Cache::put('app_maintenance_mode', true, now()->addYear());
            $msg = 'Maintenance mode enabled. Only super admins can access the system.';
        }

        // Tell every open page right away (see resources/js/echo.js). If Reverb
        // is down the toggle still applies — pages just pick it up on their next request.
        try {
            broadcast(new MaintenanceModeChanged(!$current));
        } catch (Throwable $e) {
            Log::warning('Maintenance mode broadcast failed (mode was still changed): ' . $e->getMessage());
        }

        return back()->with('success', $msg);
    }

    // ── Break-glass Login Password ──────────────────────────────────

    public function update_breakglass_password(Request $request)
    {
        $request->validate([
            'password' => ['required', 'string', 'min:12', 'max:255', 'confirmed'],
        ]);

        $this->set_env_value(
            'SUPER_ADMIN_BREAKGLASS_PASSWORD_HASH',
            Hash::make((string) $request->input('password'))
        );

        Artisan::call('config:clear');

        return back()->with('success', 'Break-glass login password updated.');
    }

    /**
     * Rewrite (or append) a single KEY=value line in the project's .env
     * file. The value is always double-quoted, since bcrypt hashes contain
     * characters ($, .) that are unsafe unquoted in a .env file.
     */
    private function set_env_value(string $key, string $value): void
    {
        $path = base_path('.env');
        $line = $key . '=' . '"' . addcslashes($value, '"\\') . '"';

        if (!file_exists($path)) {
            file_put_contents($path, $line . PHP_EOL);
            return;
        }

        $contents = file_get_contents($path);
        $pattern  = '/^' . preg_quote($key, '/') . '=.*$/m';

        $contents = preg_match($pattern, $contents)
            // preg_replace_callback, not preg_replace: the replacement is a bcrypt
            // hash, and preg_replace treats "$2", "$12" etc. in its replacement
            // argument as backreferences — it would silently mangle the hash.
            ? preg_replace_callback($pattern, fn () => $line, $contents)
            : rtrim($contents) . PHP_EOL . $line . PHP_EOL;

        file_put_contents($path, $contents);
    }

    // ── Backup ─────────────────────────────────────────────────────

    public function create_backup()
    {
        $filename = 'backup_' . now()->format('Y-m-d_H-i') . '.sql';
        $path     = storage_path("app/backups/{$filename}");

        if (!is_dir(storage_path('app/backups'))) {
            mkdir(storage_path('app/backups'), 0755, true);
        }

        $db   = config('database.connections.mysql');
        $host = $db['host'];
        $port = $db['port'];
        $name = $db['database'];
        $user = $db['username'];
        $pass = $db['password'];

        $mysqldumpPath = 'C:\xampp\mysql\bin\mysqldump.exe';

        // 2. Wrap the binary inside outer double quotes so the Windows shell executes it flawlessly
        $command = sprintf(
            '"%s" --host=%s --port=%s --user=%s --password=%s %s > "%s" 2>&1',
            $mysqldumpPath,
            escapeshellarg($host),
            escapeshellarg($port),
            escapeshellarg($user),
            escapeshellarg($pass),
            escapeshellarg($name),
            $path
        );

        exec($command, $output, $code);

        if ($code !== 0 || !file_exists($path)) {
            Log::error("Database backup failed (mysqldump exit code {$code}).");
            return back()->withErrors(['backup' => 'The database backup could not be created. Ask the server administrator to check that the MySQL backup tool (mysqldump) is installed.']);
        }

        return back()->with('success', "Backup {$filename} created successfully.");
    }

    public function download_backup(string $filename)
    {
        $path = storage_path("app/backups/{$filename}");

        abort_unless(file_exists($path), 404, 'Backup file not found.');

        return response()->download($path);
    }

    public function delete_backup(string $filename)
    {
        $path = storage_path("app/backups/{$filename}");

        if (file_exists($path)) {
            unlink($path);
        }

        return back()->with('success', 'Backup deleted.');
    }

    private function get_system_info(): array
    {
        $dbDriver  = config('database.default');
        $dbVersion = 'N/A';

        try {
            $raw = DB::select('SELECT VERSION() as version');
            $dbVersion = $raw[0]->version ?? 'N/A';
        } catch (\Throwable) {}

        $dbLabel = match ($dbDriver) {
            'mysql'  => 'MySQL ' . $dbVersion,
            'pgsql'  => 'PostgreSQL ' . $dbVersion,
            'sqlite' => 'SQLite',
            default  => ucfirst($dbDriver),
        };

        $backups     = $this->get_backups();
        $lastBackup  = $backups[0]['created_at'] ?? 'No backups yet';

        return [
            ['label' => 'Laravel Version', 'value' => app()->version()],
            ['label' => 'PHP Version',     'value' => PHP_VERSION],
            ['label' => 'Database',        'value' => $dbLabel],
            ['label' => 'Environment',     'value' => ucfirst(app()->environment())],
            ['label' => 'Debug Mode',      'value' => config('app.debug') ? 'On' : 'Off'],
            ['label' => 'Last Backup',     'value' => $lastBackup],
        ];
    }

    private function get_storage_info(): array
    {
        $dbName  = config('database.connections.' . config('database.default') . '.database');
        $dbBytes = 0;

        try {
            $rows = DB::select(
                'SELECT SUM(data_length + index_length) AS size
                 FROM information_schema.tables
                 WHERE table_schema = ?',
                [$dbName]
            );
            $dbBytes = (int) ($rows[0]->size ?? 0);
        } catch (\Throwable) {}

        $uploadsBytes        = $this->dir_size(storage_path('app/public'));
        $logsBytes           = $this->dir_size(storage_path('logs'));
        $dbBackupBytes       = $this->dir_size(storage_path('app/backups'));
        $storageBackupBytes  = $this->dir_size(storage_path('app/storage-backups'));
        $systemBackupBytes   = $this->dir_size(storage_path('app/system-backups'));

        $make = function (string $label, int $used, int $total) {
            return [
                'label'   => $label,
                'used'    => $this->format_bytes($used),
                'total'   => $this->format_bytes($total),
                'percent' => $total > 0 ? (int) round($used / $total * 100) : 0,
            ];
        };

        return [
            $make('Database',        $dbBytes,             500 * 1024 * 1024),
            $make('Uploads',         $uploadsBytes,          2 * 1024 * 1024 * 1024),
            $make('Logs',            $logsBytes,           200 * 1024 * 1024),
            $make('DB Backups',      $dbBackupBytes,       500 * 1024 * 1024),
            $make('Storage Backups', $storageBackupBytes,  500 * 1024 * 1024),
            $make('System Backups',  $systemBackupBytes,     2 * 1024 * 1024 * 1024),
        ];
    }

    private function dir_size(string $dir): int
    {
        if (!is_dir($dir)) return 0;
        $size = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $size += $file->getSize();
        }
        return $size;
    }

    // ── System Backup (DB + Storage + .env) ───────────────────────

    public function create_system_backup()
    {
        set_time_limit(0);
        ini_set('memory_limit', '512M');

        $timestamp = now()->format('Y-m-d_H-i-s');
        $filename  = "system_export_{$timestamp}.zip";
        $dir       = storage_path('app/system-backups');
        $path      = "{$dir}/{$filename}";
        $tempSql   = "{$dir}/temp_db_{$timestamp}.sql";

        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        // Step 1: PHP-native DB dump (no mysqldump PATH dependency)
        try {
            file_put_contents($tempSql, $this->dump_database_php());
        } catch (\Throwable $e) {
            Log::error('System export failed while copying the database: ' . $e->getMessage());
            return back()->withErrors(['backup' => 'The system export could not be created because the database could not be copied. Please try again. If it keeps happening, contact the system administrator.']);
        }

        if (!file_exists($tempSql) || filesize($tempSql) === 0) {
            return back()->withErrors(['backup' => 'The system export could not be created because the database copy came out empty. Please try again.']);
        }

        // Step 2: Build ZIP
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            @unlink($tempSql);
            return back()->withErrors(['backup' => 'The backup file could not be created on the server. Check that the server has enough free disk space, then try again.']);
        }

        $zip->addFile($tempSql, 'database.sql');

        // Normalize all paths to forward-slashes for cross-platform comparison
        $norm        = fn(string $p) => rtrim(str_replace('\\', '/', $p), '/');
        $projectRoot = $norm(realpath(base_path()));

        $skipDirs = array_values(array_filter(array_map(fn($p) => $p ? $norm($p) : null, [
            realpath($projectRoot . '/vendor'),
            realpath($projectRoot . '/node_modules'),
            realpath($projectRoot . '/.git'),
            realpath($dir),
            realpath(storage_path('app/backups')),
            realpath(storage_path('app/storage-backups')),
        ])));

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($projectRoot, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $item) {
            $real = $norm($item->getRealPath());
            if (!$real) continue;

            foreach ($skipDirs as $skipDir) {
                if ($real === $skipDir || str_starts_with($real, $skipDir . '/')) {
                    continue 2;
                }
            }

            $relative = 'project/' . substr($real, strlen($projectRoot) + 1);

            if ($item->isDir()) {
                $zip->addEmptyDir($relative);
            } elseif ($item->isFile() && $item->isReadable()) {
                $zip->addFile($item->getRealPath(), $relative);
            }
        }

        $zip->close();
        @unlink($tempSql);

        return back()->with('success', "System export {$filename} created successfully.");
    }

    private function dump_database_php(): string
    {
        $lines   = [];
        $lines[] = '-- MIRROR System Export | Generated: ' . now()->toDateTimeString();
        $lines[] = '-- Database: ' . DB::getDatabaseName();
        $lines[] = '';
        $lines[] = 'SET FOREIGN_KEY_CHECKS=0;';
        $lines[] = 'SET SQL_MODE="NO_AUTO_VALUE_ON_ZERO";';
        $lines[] = '';

        $tables = DB::select('SHOW TABLES');

        foreach ($tables as $tableRow) {
            $table = current((array) $tableRow);

            $createResult = DB::select("SHOW CREATE TABLE `{$table}`");
            $createSql    = $createResult[0]->{'Create Table'};

            $lines[] = "-- Table: `{$table}`";
            $lines[] = "DROP TABLE IF EXISTS `{$table}`;";
            $lines[] = $createSql . ';';
            $lines[] = '';

            $rows = DB::table($table)->get();

            if ($rows->isEmpty()) continue;

            $columns = array_map(fn($c) => "`{$c}`", array_keys((array) $rows->first()));
            $colStr  = implode(', ', $columns);

            foreach ($rows as $row) {
                $values = array_map(function ($val) {
                    if ($val === null) return 'NULL';
                    return "'" . str_replace(["\\", "'", "\n", "\r"], ["\\\\", "\\'", "\\n", "\\r"], (string) $val) . "'";
                }, (array) $row);

                $lines[] = "INSERT INTO `{$table}` ({$colStr}) VALUES (" . implode(', ', $values) . ');';
            }

            $lines[] = '';
        }

        $lines[] = 'SET FOREIGN_KEY_CHECKS=1;';

        return implode("\n", $lines);
    }

    public function download_system_backup(string $filename)
    {
        $path = storage_path("app/system-backups/{$filename}");

        abort_unless(file_exists($path), 404, 'Backup file not found.');

        return response()->download($path);
    }

    public function delete_system_backup(string $filename)
    {
        $path = storage_path("app/system-backups/{$filename}");

        if (file_exists($path)) {
            unlink($path);
        }

        return back()->with('success', 'System backup deleted.');
    }

    private function get_system_backups(): array
    {
        $dir = storage_path('app/system-backups');

        if (!is_dir($dir)) return [];

        $files = glob("{$dir}/system_export_*.zip") ?: [];

        usort($files, fn($a, $b) => filemtime($b) - filemtime($a));

        return array_map(fn($file) => [
            'filename'   => basename($file),
            'size'       => $this->format_bytes(filesize($file)),
            'created_at' => date('M d, Y g:i A', filemtime($file)),
        ], $files);
    }

    // ── Storage Backup ─────────────────────────────────────────────

    public function create_storage_backup()
    {
        $filename = 'storage_backup_' . now()->format('Y-m-d_H-i') . '.zip';
        $dir      = storage_path('app/storage-backups');
        $path     = "{$dir}/{$filename}";

        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $source = storage_path('app/public');

        if (!is_dir($source)) {
            return back()->withErrors(['backup' => 'There are no uploaded files to back up yet.']);
        }

        $zip = new \ZipArchive();

        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            return back()->withErrors(['backup' => 'The backup file could not be created on the server. Check that the server has enough free disk space, then try again.']);
        }

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );

        foreach ($files as $file) {
            if (!$file->isReadable()) continue;
            $relative = substr($file->getRealPath(), strlen($source) + 1);
            $zip->addFile($file->getRealPath(), $relative);
        }

        $zip->close();

        return back()->with('success', "Storage backup {$filename} created successfully.");
    }

    public function download_storage_backup(string $filename)
    {
        $path = storage_path("app/storage-backups/{$filename}");

        abort_unless(file_exists($path), 404, 'Backup file not found.');

        return response()->download($path);
    }

    public function delete_storage_backup(string $filename)
    {
        $path = storage_path("app/storage-backups/{$filename}");

        if (file_exists($path)) {
            unlink($path);
        }

        return back()->with('success', 'Storage backup deleted.');
    }

    private function get_storage_backups(): array
    {
        $dir = storage_path('app/storage-backups');

        if (!is_dir($dir)) return [];

        $files = glob("{$dir}/*.zip") ?: [];

        usort($files, fn($a, $b) => filemtime($b) - filemtime($a));

        return array_map(function ($file) {
            return [
                'filename'   => basename($file),
                'size'       => $this->format_bytes(filesize($file)),
                'created_at' => date('M d, Y g:i A', filemtime($file)),
            ];
        }, $files);
    }

    private function get_backups(): array
    {
        $dir = storage_path('app/backups');

        if (!is_dir($dir)) return [];

        $files = glob("{$dir}/*.sql");

        usort($files, fn($a, $b) => filemtime($b) - filemtime($a));

        return array_map(function ($file) {
            return [
                'filename'   => basename($file),
                'size'       => $this->format_bytes(filesize($file)),
                'created_at' => date('M d, Y g:i A', filemtime($file)),
            ];
        }, $files);
    }

    private function format_bytes(int $bytes): string
    {
        if ($bytes < 1024)       return "{$bytes} B";
        if ($bytes < 1048576)    return round($bytes / 1024, 1) . ' KB';
        return round($bytes / 1048576, 1) . ' MB';
    }

    // ── Log Viewer ─────────────────────────────────────────────────

    // Returns the tail of storage/logs/laravel.log — capped so a large log
    // file can't blow up the response; use download_logs() for the full file.
    public function view_logs(Request $request)
    {
        $path  = storage_path('logs/laravel.log');
        $lines = max(50, min(5000, (int) $request->query('lines', 1000)));

        if (!file_exists($path)) {
            return response()->json([
                'exists'     => false,
                'content'    => '',
                'size'       => '0 B',
                'updated_at' => null,
            ]);
        }

        return response()->json([
            'exists'     => true,
            'content'    => $this->tail_file($path, $lines),
            'size'       => $this->format_bytes(filesize($path)),
            'updated_at' => date('M d, Y g:i:s A', filemtime($path)),
        ]);
    }

    public function download_logs()
    {
        $path = storage_path('logs/laravel.log');

        abort_unless(file_exists($path), 404, 'Log file not found.');

        return response()->download($path, 'laravel-' . now()->format('Y-m-d_H-i-s') . '.log');
    }

    public function clear_logs()
    {
        $path = storage_path('logs/laravel.log');

        if (file_exists($path)) {
            file_put_contents($path, '');
        }

        return back()->with('success', 'Log file cleared.');
    }

    // Reads the last $lines lines of a file without loading the whole thing
    // into memory — logs can grow to many MB over time.
    private function tail_file(string $path, int $lines): string
    {
        $handle = fopen($path, 'r');
        if (!$handle) return '';

        $buffer   = '';
        $chunk    = 8192;
        $lineCount = 0;
        $pos      = filesize($path);

        while ($pos > 0 && $lineCount <= $lines) {
            $readSize = min($chunk, $pos);
            $pos     -= $readSize;
            fseek($handle, $pos);
            $data    = fread($handle, $readSize);
            $buffer  = $data . $buffer;
            $lineCount = substr_count($buffer, "\n");
        }

        fclose($handle);

        $allLines = explode("\n", $buffer);

        return implode("\n", array_slice($allLines, -$lines));
    }

    // ── Cache ──────────────────────────────────────────────────────

    public function clear_cache(string $key)
    {
        $commands = match ($key) {
            'app'    => ['cache:clear'],
            'config' => ['config:clear'],
            'route'  => ['route:clear'],
            'view'   => ['view:clear'],
            'all'    => ['cache:clear', 'config:clear', 'route:clear', 'view:clear'],
            default  => null,
        };

        abort_if($commands === null, 422, 'Invalid cache type.');

        foreach ($commands as $cmd) {
            Artisan::call($cmd);
        }

        $label = ucfirst($key === 'all' ? 'all caches' : "{$key} cache");

        return back()->with('success', "{$label} cleared successfully.");
    }

    // ── Optimize ───────────────────────────────────────────────────

    public function optimize()
    {
        Artisan::call('optimize');

        return back()->with('success', 'Application optimized successfully.');
    }

    // ── Reset ──────────────────────────────────────────────────────

    public function reset()
    {
        Artisan::call('migrate:fresh', ['--seed' => true, '--force' => true]);

        return back()->with('success', 'Database has been reset and re-seeded.');
    }
}
