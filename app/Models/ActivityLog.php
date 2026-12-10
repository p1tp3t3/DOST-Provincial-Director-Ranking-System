<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

// One action someone took, written by ActivityLogHelper. `description` is the
// one-line summary; `details` holds what the entry shows when opened:
//   { facts:   [{ label, value }],                  e.g. Province, Year
//     changes: [{ item, field, from, to }],         e.g. a KPI figure before and after
//     note:    string }                             e.g. the reason given
// ip_address, user_agent and route record where it was done from.
class ActivityLog extends Model
{
    use HasFactory;

    protected $table = 'activity_logs';

    protected $fillable = [
        'user_id',
        'type',
        'description',
        'details',
        'ip_address',
        'user_agent',
        'route',
    ];

    protected $casts = [
        'details' => 'array',
    ];

    // The reports name the session types 'login' and 'logout'; the log stores
    // them as 'log in' and 'log out' (see ActivityLogHelper).
    private const REPORT_KEYS = ['log in' => 'login', 'log out' => 'logout'];

    // What the report pages and PDFs count, in their order.
    public const REPORT_TYPES = ['login', 'logout', 'create', 'update', 'delete', 'generate', 'export', 'view'];

    public function user() {
        return $this->belongsTo(User::class);
    }

    // A stored type as the reports name it: 'log in' → 'login'.
    public static function reportKey(?string $type): ?string
    {
        return self::REPORT_KEYS[$type] ?? $type;
    }

    // Counts per report type from [stored type => count], e.g. a grouped
    // query's pluck('count', 'type'). Types the reports don't list are left out.
    public static function reportCounts(iterable $counts): array
    {
        $out = array_fill_keys(self::REPORT_TYPES, 0);
        foreach ($counts as $type => $count) {
            $key = self::reportKey($type);
            if (array_key_exists($key, $out)) $out[$key] += (int) $count;
        }
        return $out;
    }

    // The stored types a report's type filter means: 'login' and 'log in'
    // both pick out 'log in' (and any older 'login') entries.
    public static function storedTypes(string $type): array
    {
        $key = self::reportKey($type);
        return array_values(array_unique([$key, ...array_keys(self::REPORT_KEYS, $key, true)]));
    }

    // The browser and system from the user agent, e.g. "Chrome on Windows".
    public function device(): ?string
    {
        $agent = (string) $this->user_agent;
        if ($agent === '') return null;

        $browser = match (true) {
            str_contains($agent, 'Edg/')           => 'Edge',
            str_contains($agent, 'OPR/')           => 'Opera',
            str_contains($agent, 'SamsungBrowser') => 'Samsung Internet',
            str_contains($agent, 'Firefox/')       => 'Firefox',
            str_contains($agent, 'Chrome/'),
            str_contains($agent, 'CriOS/')         => 'Chrome',
            str_contains($agent, 'Safari/')        => 'Safari',
            default                                => null,
        };
        $system = match (true) {
            str_contains($agent, 'Android')                                => 'Android',
            str_contains($agent, 'iPhone'), str_contains($agent, 'iPad')   => 'iOS',
            str_contains($agent, 'Windows')                                => 'Windows',
            str_contains($agent, 'Mac OS X')                               => 'macOS',
            str_contains($agent, 'CrOS')                                   => 'ChromeOS',
            str_contains($agent, 'Linux')                                  => 'Linux',
            default                                                        => null,
        };

        if ($browser && $system) return "{$browser} on {$system}";
        return $browser ?? $system ?? 'Unknown device';
    }
}
