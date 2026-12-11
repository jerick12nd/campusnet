<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AlertType;
use App\Models\NetworkAlert;
use App\Monitoring\MonitoringManager;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Payload for the TV wallboard. It reuses DashboardService and BandwidthAnalyticsService
 * (same data, same demo/real rules) and returns only what the screen shows. Nothing
 * sensitive is selected: no IP addresses, no MAC addresses, no SNMP credentials, no accounts.
 *
 * The Office Network slides add office-level numbers, and only the names of members who are
 * online now (no hostnames, no IPs, no MACs). Website activity is office-level only: the
 * wallboard never says which member or device visited which site.
 */
final class TvDashboardService
{
    /** The analytics slide covers the last 7 days. */
    private const ANALYTICS_RANGE = '7d';

    /** The analytics queries scan days of samples, so they are cached; the live data is not. */
    private const ANALYTICS_CACHE_SECONDS = 60;

    /** "Online now" changes by the minute, so the live Office Network numbers are cached only briefly. */
    private const OFFICE_CACHE_SECONDS = 10;

    /** The website report scans seven days of records, so it is cached longer. */
    private const WEBSITE_CACHE_SECONDS = 60;

    /** Rows that fit on one wallboard slide. */
    private const OFFICE_LIMIT = 12;

    private const MEMBER_LIMIT = 12;

    public function __construct(
        private readonly DashboardService $dashboard,
        private readonly BandwidthAnalyticsService $analytics,
        private readonly MonitoringManager $monitoring,
        private readonly SettingsService $settings,
        private readonly OfficeConnectionService $offices,
        private readonly ConnectedMemberService $members,
        private readonly WebsiteActivityService $websites,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(): array
    {
        $base = $this->dashboard->build('1h');
        $source = $this->monitoring->driverName();

        $alertCounts = $this->alertCounts($source);

        return [
            'generated_at' => $base['generated_at'],
            'campus_name' => (string) $this->settings->get('campus_name'),
            'timezone' => (string) $this->settings->get('timezone'),
            'overall' => $this->overall($base, $alertCounts),
            'mode' => $base['mode'],
            'capacity_mbps' => $base['capacity_mbps'],
            'thresholds' => $base['thresholds'],
            'collector' => $base['collector'],
            'latest_measurement_at' => $base['latest_measurement_at'],
            'wan' => [
                'configured' => $base['wan']['configured'],
                'current' => $base['wan']['current'],
            ],
            'summary' => $base['summary'] === null ? null : [
                'avg_in_mbps' => $base['summary']['avg_in_mbps'],
                'avg_out_mbps' => $base['summary']['avg_out_mbps'],
                'peak_in_mbps' => $base['summary']['peak_in_mbps'],
                'peak_out_mbps' => $base['summary']['peak_out_mbps'],
                'avg_utilization_percent' => $base['summary']['avg_utilization_percent'],
                'peak_utilization_percent' => $base['summary']['peak_utilization_percent'],
            ],
            'history' => array_map(static fn (array $point): array => [
                't' => $point['t'],
                'in_mbps' => $point['in_mbps'],
                'out_mbps' => $point['out_mbps'],
            ], $base['history']),
            'devices' => [
                ...$base['devices'],
                'list' => $this->devices($source),
            ],
            'alerts' => [
                ...$alertCounts,
                'list' => $this->openAlerts($source),
            ],
            'events' => $this->events($source),
            'analytics' => $this->analytics($source),
            'office_network' => $this->officeNetwork(),
        ];
    }

    /**
     * Slides 3 to 5 of the wallboard. If anything fails the wallboard keeps working and
     * simply has no Office Network slides (null).
     *
     * @return array<string, mixed>|null
     */
    private function officeNetwork(): ?array
    {
        try {
            $live = Cache::remember(
                'tv-display:office-network',
                self::OFFICE_CACHE_SECONDS,
                fn (): array => [
                    'connections' => $this->connections(),
                    'members' => $this->connectedMembers(),
                ],
            );

            $websites = Cache::remember(
                'tv-display:office-websites',
                self::WEBSITE_CACHE_SECONDS,
                fn (): array => $this->websiteActivity(),
            );
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        return [...$live, 'websites' => $websites];
    }

    /**
     * Slide 3: one card per office.
     *
     * @return array<string, mixed>
     */
    private function connections(): array
    {
        $overview = $this->offices->overview();

        $offices = collect($overview['offices'])
            ->sortBy([['online_devices', 'desc'], ['name', 'asc']])
            ->take(self::OFFICE_LIMIT)
            ->map(static fn (array $office): array => [
                'id' => $office['id'],
                'name' => $office['name'],
                'department' => $office['department'],
                'members' => $office['members'],
                'registered_devices' => $office['registered_devices'],
                'online_devices' => $office['online_devices'],
                'offline_devices' => $office['offline_devices'],
                'status' => $office['status'],
                'last_seen_at' => $office['last_seen_at'],
            ])
            ->values()
            ->all();

        return [
            'source' => $overview['source'],
            'totals' => $overview['totals'],
            'offices' => $offices,
        ];
    }

    /**
     * Slide 4: members with a device online right now, one row per member.
     *
     * @return array<string, mixed>
     */
    private function connectedMembers(): array
    {
        $onlineQuery = fn () => $this->members->query(['status' => 'online'])->whereNotNull('member_id');

        $membersOnline = (int) $onlineQuery()->distinct()->count('member_id');

        /** @var Collection<int, mixed> $sessions */
        $sessions = $onlineQuery()->orderByDesc('last_seen_at')->limit(300)->get();

        $rows = $sessions
            ->groupBy('member_id')
            ->map(static function (Collection $group): array {
                $first = $group->first();

                return [
                    'member_name' => $first->member?->full_name,
                    'office_name' => $first->office?->name,
                    'devices' => $group
                        ->map(static fn ($session): string => $session->registeredDevice?->device_type?->label() ?? 'Device')
                        ->unique()
                        ->values()
                        ->all(),
                    'device_count' => $group->count(),
                    'last_seen_at' => $group->max('last_seen_at')?->toIso8601String(),
                ];
            })
            ->filter(static fn (array $row): bool => $row['member_name'] !== null)
            ->sortBy('member_name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();

        return [
            'summary' => [...$this->members->summary(), 'members_online' => $membersOnline],
            'online' => $rows->take(self::MEMBER_LIMIT)->all(),
        ];
    }

    /**
     * Slide 5: website activity for the last seven days, by office. Nobody is named.
     *
     * @return array<string, mixed>
     */
    private function websiteActivity(): array
    {
        $filters = $this->websites->withDefaultRange([]);
        $summary = $this->websites->summary($filters);
        $sources = collect($this->websites->sources());

        return [
            'from' => $filters['from'],
            'to' => $filters['to'],
            'has_data' => $summary['records'] > 0,
            'summary' => $summary,
            'top_domains' => array_slice($this->websites->topDomains($filters), 0, 8),
            'by_office' => array_slice($this->websites->byOffice($filters), 0, 6),
            'trend' => $this->websites->trend($filters),
            'source' => [
                'enabled' => $sources->contains('is_enabled', true),
                'last_run_at' => $sources->pluck('last_run_at')->filter()->max(),
            ],
        ];
    }

    /**
     * Slide 2 of the wallboard. If the analytics cannot be built, the wallboard keeps
     * working and simply has no analytics slide (null), instead of failing as a whole.
     *
     * @return array<string, mixed>|null
     */
    private function analytics(string $source): ?array
    {
        try {
            $data = Cache::remember(
                'tv-display:analytics:'.$source.':'.self::ANALYTICS_RANGE,
                self::ANALYTICS_CACHE_SECONDS,
                fn (): array => $this->analytics->build(self::ANALYTICS_RANGE),
            );
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        return [
            'range' => $data['range'],
            'days' => $data['days'],
            'to' => $data['to'],
            'wan' => ['configured' => $data['wan']['configured']],
            'has_data' => $data['has_data'],
            'summary' => $data['summary'],
            'hourly' => $data['hourly'],
            'weekday' => $data['weekday'],
            'daily' => $data['daily'],
            'busiest' => $data['busiest'],
            'top_interfaces' => $data['top_interfaces'],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function devices(string $source): array
    {
        return $this->dashboard->deviceQuery($source)
            ->where('is_enabled', true)
            ->orderBy('name')
            ->limit(60)
            // Only display fields are selected, so credentials and IP addresses never leave the database.
            ->get(['id', 'name', 'device_type', 'location', 'last_status', 'last_successful_poll_at'])
            ->map(fn ($device): array => [
                'id' => $device->id,
                'name' => $device->name,
                'type' => $device->device_type->label(),
                'location' => $device->location,
                'status' => $device->last_status->value,
                'last_successful_poll_at' => $device->last_successful_poll_at?->toIso8601String(),
            ])->all();
    }

    /**
     * @return array{active: int, critical: int, warning: int, unreachable: int, collector_failures: int}
     */
    private function alertCounts(string $source): array
    {
        $rows = $this->dashboard->alertQuery($source)
            ->open()
            ->selectRaw('severity, type, COUNT(*) as aggregate')
            ->groupBy('severity', 'type')
            ->toBase()
            ->get();

        $sum = static fn (callable $match): int => (int) $rows->filter($match)->sum('aggregate');

        return [
            'active' => $sum(static fn (object $row): bool => true),
            'critical' => $sum(static fn (object $row): bool => $row->severity === 'critical'),
            'warning' => $sum(static fn (object $row): bool => $row->severity === 'warning'),
            'unreachable' => $sum(static fn (object $row): bool => $row->type === AlertType::DeviceUnreachable->value),
            'collector_failures' => $sum(static fn (object $row): bool => in_array(
                $row->type,
                [AlertType::CollectorFailure->value, AlertType::NoRecentData->value],
                true,
            )),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function openAlerts(string $source): array
    {
        return $this->dashboard->alertQuery($source)
            ->open()
            ->with(['device' => fn ($query) => $query->select('id', 'name')])
            ->latest('triggered_at')
            ->limit(20)
            ->get()
            ->map(fn (NetworkAlert $alert): array => $this->alertRow($alert))
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function events(string $source): array
    {
        return $this->dashboard->alertQuery($source)
            ->with(['device' => fn ($query) => $query->select('id', 'name')])
            ->latest('triggered_at')
            ->limit(8)
            ->get()
            ->map(fn (NetworkAlert $alert): array => $this->alertRow($alert))
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function alertRow(NetworkAlert $alert): array
    {
        return [
            'id' => $alert->id,
            'title' => $alert->title,
            'severity' => $alert->severity->value,
            'status' => $alert->status->value,
            'type' => $alert->type instanceof AlertType ? $alert->type->value : (string) $alert->type,
            'device' => $alert->device?->name,
            'triggered_at' => $alert->triggered_at->toIso8601String(),
            'resolved_at' => $alert->resolved_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, int>  $alerts
     */
    private function overall(array $base, array $alerts): string
    {
        $collector = $base['collector']['status'];

        return match (true) {
            $collector === 'misconfigured' || $alerts['critical'] > 0 => 'critical',
            in_array($collector, ['no_devices', 'no_data'], true) => 'unknown',
            $collector === 'stale'
                || ($base['wan']['current']['stale'] ?? false)
                || $alerts['warning'] > 0
                || $base['devices']['unreachable'] > 0 => 'degraded',
            default => 'operational',
        };
    }
}