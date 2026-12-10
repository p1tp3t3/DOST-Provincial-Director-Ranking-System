<?php

namespace App\Helpers;

use App\Models\ActivityLog;
use App\Models\KPI;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

// Writes the activity log. Each entry has a one-line summary (description)
// and the details the Activity Logs page shows when it is opened: its facts,
// what changed (before and after), a note, and where it was done from. See
// ActivityLog for the shape.
class ActivityLogHelper
{
    // ── Auth ──────────────────────────────────────────────────────

    public static function login(): void
    {
        self::log('log in', self::actorName() . ' logged into the system.');
    }

    public static function logout(): void
    {
        self::log('log out', self::actorName() . ' logged out of the system.');
    }

    // ── User / Account ────────────────────────────────────────────

    public static function createUser(User $target): void
    {
        self::log('create',
            self::actorName() . ' created a new ' . self::roleLabel($target->role) . ' account for ' . self::name($target) . '.',
            ['facts' => self::accountFacts($target)]
        );
    }

    public static function updateUser(User $target): void
    {
        self::log('update',
            self::actorName() . ' updated the profile of ' . self::name($target) . '.',
            ['facts' => self::accountFacts($target)]
        );
    }

    public static function deleteUser(User $target): void
    {
        self::log('delete',
            self::actorName() . ' deleted the account of ' . self::name($target) . ' (' . ($target->dost_employee_id ?: $target->email) . ').',
            ['facts' => self::accountFacts($target)]
        );
    }

    public static function updatePassword(User $target): void
    {
        $actor  = Auth::user();
        $isSelf = $actor?->id === $target->id;

        self::log('update',
            $isSelf
                ? self::actorName() . ' changed their own password.'
                : self::actorName() . ' changed the password of ' . self::name($target) . '.',
            ['facts' => self::facts(['Account' => self::name($target), 'Employee ID' => $target->dost_employee_id])]
        );
    }

    // ── Province ──────────────────────────────────────────────────

    public static function createProvince(string $provinceName): void
    {
        self::log('create', self::actorName() . " created a new province: {$provinceName}.",
            ['facts' => self::facts(['Province' => $provinceName])]);
    }

    public static function updateProvince(string $provinceName, string $field = ''): void
    {
        $detail = $field ? " ({$field})" : '';
        self::log('update', self::actorName() . " updated province{$detail}: {$provinceName}.",
            ['facts' => self::facts(['Province' => $provinceName, 'Field' => $field])]);
    }

    // ── KPI ───────────────────────────────────────────────────────

    public static function updateKpi(User $director, string $outcome = ''): void
    {
        $detail = $outcome ? ' - "' . $outcome . '"' : '';
        self::log('update',
            self::actorName() . ' updated KPI record' . $detail . ' for ' . self::name($director) . '.',
            ['facts' => self::facts(['Director' => self::name($director), 'Outcome' => $outcome])]
        );
    }

    // $changes: what KpiEntryService::saveYear changed — [{kpi_id, period
    // ('target' or a quarter), from, to}].
    public static function updateKpiFigures(string $provinceName, int $year, array $changes = []): void
    {
        $names = KPI::withTrashed()->whereIn('id', array_column($changes, 'kpi_id'))->pluck('name', 'id');

        self::log('update', self::actorName() . " updated {$provinceName}'s {$year} KPI figures.", [
            'facts'   => self::facts(['Province' => $provinceName, 'Year' => $year, 'Figures changed' => count($changes)]),
            'changes' => array_map(fn($c) => [
                'item'  => $names[$c['kpi_id']] ?? "KPI #{$c['kpi_id']}",
                'field' => $c['period'] === 'target' ? 'Target' : "Q{$c['period']} accomplishment",
                'from'  => $c['from'],
                'to'    => $c['to'],
            ], $changes),
        ]);
    }

    // $before / $after: quarter => 'Y-m-d' or null.
    public static function setReportingDeadlines(int $year, array $before = [], array $after = []): void
    {
        $changes = [];
        foreach ([1, 2, 3, 4] as $q) {
            if (($before[$q] ?? null) !== ($after[$q] ?? null)) {
                $changes[] = ['item' => "Q{$q} deadline", 'field' => null, 'from' => $before[$q] ?? null, 'to' => $after[$q] ?? null];
            }
        }

        self::log('update', self::actorName() . " set the {$year} reporting deadlines.", [
            'facts'   => self::facts(['Year' => $year]),
            'changes' => $changes,
        ]);
    }

    // A province's reason for a KPI's result: "wrote" or "removed".
    public static function kpiReason(string $action, string $provinceName, int $year, string $kpiName, ?string $before = null, ?string $after = null): void
    {
        self::log('update', self::actorName() . " {$action} the reason for {$provinceName}'s {$year} \"{$kpiName}\" result.", [
            'facts'   => self::facts(['Province' => $provinceName, 'Year' => $year, 'KPI' => $kpiName]),
            'changes' => $before === $after ? [] : [['item' => $kpiName, 'field' => 'Reason', 'from' => $before, 'to' => $after]],
        ]);
    }

    // Asked for a province's AI recommendations (a call to the AI service set
    // in config/services.php).
    public static function aiRecommendations(string $provinceName, int $year, ?string $service = null): void
    {
        self::log('create', self::actorName() . " asked for AI recommendations for {$provinceName}'s {$year} results.", [
            'facts' => self::facts(['Province' => $provinceName, 'Year' => $year, 'Sent to' => $service]),
        ]);
    }

    // Moved a province to another classification from a year on. $from equals
    // $to when the move only undid a later one.
    public static function reclassifyProvince(string $provinceName, string $from, string $to, int $fromYear, ?string $note = null): void
    {
        self::log('update', self::actorName() . ($from === $to
            ? " kept {$provinceName} " . ucfirst($to) . " from {$fromYear} on, undoing its later move."
            : " moved {$provinceName} from " . ucfirst($from) . ' to ' . ucfirst($to) . " from {$fromYear} on."), [
            'facts'   => self::facts(['Province' => $provinceName, 'Starting in' => $fromYear]),
            'changes' => [['item' => $provinceName, 'field' => 'Classification', 'from' => ucfirst($from), 'to' => ucfirst($to)]],
            'note'    => $note,
        ]);
    }

    // Saved, restored (from a year on) or deleted a version of the province
    // classification. $moved: the provinces a restore moved, [{name, was, tier}].
    public static function classificationVersion(string $action, string $label, ?int $fromYear = null, array $moved = []): void
    {
        $count  = count($moved);
        $detail = $action === 'restored'
            ? " from {$fromYear} on: {$count} " . ($count === 1 ? 'province' : 'provinces') . ' moved'
            : '';
        self::log(match ($action) { 'saved' => 'create', 'deleted' => 'delete', default => 'update' },
            self::actorName() . " {$action} the classification version \"{$label}\"{$detail}.", [
                'facts'   => self::facts(['Version' => $label, 'Starting in' => $fromYear, 'Provinces moved' => $action === 'restored' ? $count : null]),
                'changes' => array_map(fn($m) => [
                    'item' => $m['name'], 'field' => 'Classification', 'from' => ucfirst($m['was']), 'to' => ucfirst($m['tier']),
                ], $moved),
            ]);
    }

    // A step on a KPI correction request: "requested", "resubmitted",
    // "forwarded", "returned", "approved" or "declined".
    public static function kpiCorrection(string $step, string $provinceName, string $period, string $detail = ''): void
    {
        $suffix = $detail !== '' ? " - \"{$detail}\"" : '';
        self::log($step === 'requested' ? 'create' : 'update',
            self::actorName() . " {$step} the correction request for {$provinceName} {$period}{$suffix}.", [
                'facts' => self::facts(['Province' => $provinceName, 'Period' => $period, 'Step' => ucfirst($step)]),
                'note'  => $detail,
            ]);
    }

    // ── Account Generation ────────────────────────────────────────

    public static function generateAccounts(int $count, string $provinceName): void
    {
        self::log('generate',
            self::actorName() . " generated {$count} employee account(s) for {$provinceName}.",
            ['facts' => self::facts(['Province' => $provinceName, 'Accounts created' => $count])]
        );
    }

    // ── Reports & Exports ─────────────────────────────────────────

    public static function exportReport(string $reportName, string $format = 'PDF'): void
    {
        self::log('export', self::actorName() . " exported the {$reportName} report ({$format}).",
            ['facts' => self::facts(['Report' => $reportName, 'Format' => $format])]);
    }

    public static function exportActivityLogs(string $dateFrom, string $dateTo, string $format = 'PDF'): void
    {
        self::log('export',
            self::actorName() . " exported activity logs ({$format}) from {$dateFrom} to {$dateTo}.",
            ['facts' => self::facts(['From' => $dateFrom, 'To' => $dateTo, 'Format' => $format])]
        );
    }

    // ── Views ─────────────────────────────────────────────────────

    public static function viewPage(string $page): void
    {
        self::log('view', self::actorName() . " viewed the {$page}.", ['facts' => self::facts(['Page' => $page])]);
    }

    // ── Backup / Maintenance ──────────────────────────────────────

    public static function createBackup(string $filename): void
    {
        self::log('create', self::actorName() . " created a database backup: {$filename}.",
            ['facts' => self::facts(['File' => $filename])]);
    }

    public static function deleteBackup(string $filename): void
    {
        self::log('delete', self::actorName() . " deleted database backup: {$filename}.",
            ['facts' => self::facts(['File' => $filename])]);
    }

    public static function clearCache(string $cacheType): void
    {
        self::log('update', self::actorName() . " cleared the {$cacheType} cache.",
            ['facts' => self::facts(['Cache' => $cacheType])]);
    }

    public static function resetDatabase(): void
    {
        self::log('delete', self::actorName() . ' reset and re-seeded the database.');
    }

    // ── Core ──────────────────────────────────────────────────────

    private static function log(string $type, string $description, array $details = []): void
    {
        $user = Auth::user();
        if (!$user) return;

        // Scheduled commands and queued jobs have no request to describe.
        $request = app()->runningInConsole() && !app()->runningUnitTests() ? null : request();

        $details = array_filter([
            'facts'   => $details['facts'] ?? [],
            'changes' => array_map(fn($c) => [
                'item'  => (string) $c['item'],
                'field' => $c['field'] ?? null,
                'from'  => self::text($c['from'] ?? null),
                'to'    => self::text($c['to'] ?? null),
            ], $details['changes'] ?? []),
            'note'    => self::text($details['note'] ?? null),
        ]);

        ActivityLog::create([
            'user_id'     => $user->id,
            'type'        => $type,
            'description' => $description,
            'details'     => $details ?: null,
            'ip_address'  => $request?->ip(),
            'user_agent'  => $request?->userAgent() ? Str::limit($request->userAgent(), 509) : null,
            'route'       => $request ? Str::limit($request->method() . ' /' . ltrim($request->path(), '/'), 250) : null,
        ]);
    }

    // [label => value] as [{label, value}], leaving out empty values.
    private static function facts(array $pairs): array
    {
        $out = [];
        foreach ($pairs as $label => $value) {
            $value = self::text($value);
            if ($value !== null) $out[] = ['label' => $label, 'value' => $value];
        }
        return $out;
    }

    private static function accountFacts(User $user): array
    {
        return self::facts([
            'Account'     => self::name($user),
            'Role'        => $user->role ? self::roleLabel($user->role) : null,
            'Employee ID' => $user->dost_employee_id,
            'Email'       => $user->email,
            'Province'    => $user->province?->name,
        ]);
    }

    private static function text(mixed $value): ?string
    {
        if ($value === null || $value === '') return null;
        return is_bool($value) ? ($value ? 'Yes' : 'No') : (string) $value;
    }

    private static function actorName(): string
    {
        return self::name(Auth::user());
    }

    private static function name(?User $user): string
    {
        if (!$user) return 'Unknown';

        $profile = $user->relationLoaded('profile') ? $user->profile : $user->profile()->first();

        if ($profile && ($profile->first_name || $profile->last_name)) {
            $middle = $profile->middle_name ? " {$profile->middle_name}" : '';
            return trim("{$profile->first_name}{$middle} {$profile->last_name}");
        }

        return $user->dost_employee_id ?: ($user->email ?: "User #{$user->id}");
    }

    private static function roleLabel(string $role): string
    {
        return match ($role) {
            'super_admin'          => 'Super Admin',
            'sub_admin'            => 'Sub Admin',
            'regional_director'    => 'Regional Director',
            'provincial_admin'     => 'Provincial Admin',
            'provincial_director'  => 'Provincial Director',
            'provincial_sub_admin' => 'Provincial Sub Admin',
            'employee'             => 'Employee',
            default                => ucfirst(str_replace('_', ' ', $role)),
        };
    }
}
