<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Monitoring\MonitoringManager;
use App\Services\AuditLogger;
use App\Services\SettingsService;
use App\Support\Bandwidth;
use App\Support\DemoTraffic;
use App\Support\DomainName;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Creates clearly simulated Office Network data (offices, members, devices, connections,
 * website activity) and sample alerts, so every sidebar page can be demonstrated.
 *
 *   php artisan campusnet:demo-network                create (mock driver only)
 *   php artisan campusnet:demo-network --touch        make the demo devices "online now" once
 *   php artisan campusnet:demo-network --live         keep them online and the traffic fresh until Ctrl+C
 *   php artisan campusnet:demo-network --purge        remove all of it (any driver)
 *
 * Everything it creates is recognisable and removable:
 *   offices        code starts with DEMO-
 *   members        employee_id starts with DEMO-
 *   devices        notes start with [DEMO]
 *   data sources   key demo_dhcp / demo_dns
 *   alerts         dedup_key starts with demo:
 *
 * Alerts are attached to the demo devices made by `campusnet:demo-data`, so run that first.
 */
class DemoOfficeNetworkCommand extends Command
{
    protected $signature = 'campusnet:demo-network
        {--days=7 : Days of simulated history to create (1-30)}
        {--purge : Remove all Office Network demo data instead of creating it}
        {--force : Do not ask for confirmation when purging}
        {--touch : Refresh once so the demo devices are online right now, then exit}
        {--live : Keep refreshing until you press Ctrl+C}
        {--interval=60 : Seconds between refreshes in --live mode (15-120)}';

    protected $description = 'Create, refresh or remove simulated Office Network data and alerts (demo mode only)';

    private const SOURCE_DHCP = 'demo_dhcp';

    private const SOURCE_DNS = 'demo_dns';

    private const NOTE = '[DEMO] Simulated device created by campusnet:demo-network.';

    /** Every simulated source key. */
    private const SOURCES = [self::SOURCE_DHCP, self::SOURCE_DNS];

    /**
     * Share of the internet capacity each simulated interface carries, taken from
     * `campusnet:demo-data`. Keyed "device name|interface name".
     */
    private const WEIGHTS = [
        'DEMO Core Router|ether1-WAN' => 1.0,
        'DEMO Core Router|bridge-LAN' => 0.9,
        'DEMO Switch - Main Building|Gi0/1 uplink' => 0.6,
        'DEMO Switch - Main Building|Gi0/2 computer lab' => 0.3,
        'DEMO Switch - Library|Gi0/1 uplink' => 0.35,
        'DEMO AP - Science Building|Wi-Fi 5GHz' => 0.25,
    ];

    /** Names are placeholders. Every member also gets "(Demo)" appended. */
    private const OFFICES = [
        [
            'code' => 'DEMO-REG', 'name' => "DEMO Registrar's Office", 'department' => 'Academic Affairs',
            'extras' => ['www.ched.gov.ph', 'docs.google.com'],
            'members' => [['Juan Dela Cruz', 'Registrar'], ['Maria Santos', 'Records Clerk'], ['Pedro Reyes', 'Enrollment Staff']],
        ],
        [
            'code' => 'DEMO-ICT', 'name' => 'DEMO ICT Office', 'department' => 'Information and Communications Technology',
            'extras' => ['github.com', 'stackoverflow.com'],
            'members' => [['Ana Garcia', 'ICT Head'], ['Jose Ramos', 'Network Administrator'], ['Luz Bautista', 'Systems Analyst']],
        ],
        [
            'code' => 'DEMO-LIB', 'name' => 'DEMO Library', 'department' => 'Library Services',
            'extras' => ['en.wikipedia.org', 'scholar.google.com'],
            'members' => [['Carlo Mendoza', 'Head Librarian'], ['Rosa Villanueva', 'Library Assistant'], ['Miguel Torres', 'Library Aide']],
        ],
        [
            'code' => 'DEMO-ACC', 'name' => 'DEMO Accounting Office', 'department' => 'Finance',
            'extras' => ['www.bir.gov.ph', 'www.office.com'],
            'members' => [['Elena Aquino', 'Accountant'], ['Ramon Castillo', 'Cashier'], ['Gina Navarro', 'Bookkeeper']],
        ],
        [
            'code' => 'DEMO-CCS', 'name' => 'DEMO College of Computing Studies', 'department' => 'Faculty',
            'extras' => ['github.com', 'www.canva.com'],
            'members' => [['Paolo Flores', 'Dean'], ['Teresa Lopez', 'Instructor'], ['Noel Domingo', 'Instructor']],
        ],
        [
            'code' => 'DEMO-HRM', 'name' => 'DEMO Human Resource Office', 'department' => 'Administration',
            'extras' => ['www.sss.gov.ph', 'outlook.office365.com'],
            'members' => [['Joy Salazar', 'HR Officer'], ['Mark Pascual', 'HR Assistant'], ['Liza Santiago', 'Records Officer']],
        ],
    ];

    /** [domain, weight]. Domain names only, as in real DNS logs. */
    private const DOMAINS = [
        ['www.google.com', 10], ['docs.google.com', 6], ['drive.google.com', 5], ['mail.google.com', 5],
        ['www.youtube.com', 9], ['i.ytimg.com', 3], ['www.facebook.com', 8], ['static.xx.fbcdn.net', 3],
        ['www.messenger.com', 3], ['www.tiktok.com', 4], ['www.office.com', 5], ['outlook.office365.com', 5],
        ['teams.microsoft.com', 4], ['zoom.us', 4], ['en.wikipedia.org', 4], ['www.canva.com', 3],
        ['shopee.ph', 3], ['www.lazada.com.ph', 2], ['www.netflix.com', 2], ['open.spotify.com', 3],
        ['update.microsoft.com', 3], ['play.googleapis.com', 3],
    ];

    public function handle(MonitoringManager $monitoring, SettingsService $settings, AuditLogger $audit): int
    {
        if ($this->option('purge')) {
            return $this->purge($audit);
        }

        if (! $monitoring->isDemo()) {
            $this->error('Demo data can only be created while BANDWIDTH_MONITORING_DRIVER=mock. It is simulated and is never created for a real monitoring setup.');

            return self::FAILURE;
        }

        if ($this->option('touch') || $this->option('live')) {
            return $this->keepAlive($settings);
        }

        return $this->generate($settings, $audit);
    }

    // ------------------------------------------------------------------ create

    private function generate(SettingsService $settings, AuditLogger $audit): int
    {
        if (DB::table('offices')->where('code', 'like', 'DEMO-%')->exists()
            || DB::table('activity_data_sources')->whereIn('key', self::SOURCES)->exists()) {
            $this->error('Office Network demo data already exists. Run "php artisan campusnet:demo-network --purge" first to remove it.');

            return self::FAILURE;
        }

        $days = (int) $this->option('days');

        if ($days < 1 || $days > 30) {
            $this->error('--days must be between 1 and 30.');

            return self::FAILURE;
        }

        $timezone = $this->timezone((string) $settings->get('timezone'));
        $now = CarbonImmutable::now()->startOfMinute();
        $counts = [
            'offices' => 0, 'members' => 0, 'devices' => 0, 'sessions' => 0,
            'domain_records' => 0, 'alerts' => 0,
        ];
        $alertsSkipped = false;

        mt_srand(2027); // repeatable demo data

        DB::transaction(function () use ($days, $timezone, $now, &$counts, &$alertsSkipped): void {
            $stamp = $this->stamp($now);
            $coreRouterId = DB::table('monitored_devices')
                ->where('is_demo', true)->where('name', 'DEMO Core Router')->value('id');

            $dhcpId = DB::table('activity_data_sources')->insertGetId([
                'key' => self::SOURCE_DHCP,
                'name' => 'DEMO DHCP leases (simulated)',
                'type' => 'dhcp',
                'description' => '[DEMO] Simulated source created by campusnet:demo-network. It is not connected to any router.',
                'monitored_device_id' => null,
                'is_enabled' => true,
                'retention_days' => 90,
                'settings' => null,
                'last_run_at' => $stamp,
                'last_status' => 'ok',
                'last_error' => null,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ]);
            $dnsId = DB::table('activity_data_sources')->insertGetId([
                'key' => self::SOURCE_DNS,
                'name' => 'DEMO DNS query log (simulated)',
                'type' => 'dns',
                'description' => '[DEMO] Simulated source created by campusnet:demo-network. It is not connected to any router.',
                'monitored_device_id' => null,
                'is_enabled' => true,
                'retention_days' => 90,
                'settings' => null,
                'last_run_at' => $stamp,
                'last_status' => 'ok',
                'last_error' => null,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ]);

            // Offices, members, registered devices and who uses what.
            $devices = [];
            $employee = 0;

            foreach (self::OFFICES as $o => $office) {
                $officeId = DB::table('offices')->insertGetId([
                    'name' => $office['name'],
                    'code' => $office['code'],
                    'department' => $office['department'],
                    'subnet_cidr' => sprintf('10.99.%d.0/24', 11 + $o),
                    'description' => '[DEMO] Simulated office created by campusnet:demo-network.',
                    'is_active' => true,
                    'deleted_at' => null,
                    'created_at' => $stamp,
                    'updated_at' => $stamp,
                ]);
                $counts['offices']++;
                $short = substr($office['code'], 5);
                $host = 0;

                foreach ($office['members'] as $j => [$name, $position]) {
                    $employee++;
                    $memberId = DB::table('members')->insertGetId([
                        'office_id' => $officeId,
                        'full_name' => $name.' (Demo)',
                        'employee_id' => sprintf('DEMO-%03d', $employee),
                        'position' => $position,
                        'is_active' => true,
                        'deleted_at' => null,
                        'created_at' => $stamp,
                        'updated_at' => $stamp,
                    ]);
                    $counts['members']++;

                    $kinds = match ($j) {
                        0 => ['desktop', 'phone'],
                        1 => ['laptop', 'phone'],
                        default => ['laptop'],
                    };

                    foreach ($kinds as $k => $kind) {
                        $host++;
                        $deviceId = DB::table('registered_devices')->insertGetId([
                            'office_id' => null,
                            'name' => 'DEMO '.ucfirst($kind).' - '.explode(' ', $name)[0],
                            'device_type' => $kind,
                            'mac_address' => sprintf('D8:DE:00:%02X:%02X:%02X', $o + 1, $j + 1, $k + 1),
                            'notes' => self::NOTE,
                            'is_active' => true,
                            'deleted_at' => null,
                            'created_at' => $stamp,
                            'updated_at' => $stamp,
                        ]);
                        DB::table('member_device_assignments')->insert([
                            'registered_device_id' => $deviceId,
                            'member_id' => $memberId,
                            'assigned_by' => null,
                            'assigned_at' => $this->stamp($now->subDays($days + 1)),
                            'unassigned_at' => null,
                            'created_at' => $stamp,
                            'updated_at' => $stamp,
                        ]);
                        $counts['devices']++;

                        $devices[] = [
                            'id' => $deviceId,
                            'member_id' => $memberId,
                            'office_id' => $officeId,
                            'kind' => $kind,
                            'shared' => false,
                            'mac' => sprintf('D8:DE:00:%02X:%02X:%02X', $o + 1, $j + 1, $k + 1),
                            'ip' => sprintf('10.99.%d.%d', 11 + $o, 10 + $host),
                            'hostname' => match ($kind) {
                                'phone' => 'android-'.dechex(0x1a00 + $employee * 7 + $k),
                                'desktop' => 'PC-'.$short.'-'.($j + 1),
                                default => 'LAPTOP-'.$short.'-'.($j + 1),
                            },
                            'interface' => $kind === 'desktop' ? 'bridge-LAN' : 'wlan1',
                            'extras' => $office['extras'],
                        ];
                    }
                }

                // A shared printer: belongs to the office itself, not to a member.
                $host++;
                $printerId = DB::table('registered_devices')->insertGetId([
                    'office_id' => $officeId,
                    'name' => 'DEMO Printer - '.substr($office['name'], 5),
                    'device_type' => 'printer',
                    'mac_address' => sprintf('D8:DE:00:%02X:FF:01', $o + 1),
                    'notes' => self::NOTE,
                    'is_active' => true,
                    'deleted_at' => null,
                    'created_at' => $stamp,
                    'updated_at' => $stamp,
                ]);
                $counts['devices']++;
                $devices[] = [
                    'id' => $printerId,
                    'member_id' => null,
                    'office_id' => $officeId,
                    'kind' => 'printer',
                    'shared' => true,
                    'mac' => sprintf('D8:DE:00:%02X:FF:01', $o + 1),
                    'ip' => sprintf('10.99.%d.%d', 11 + $o, 10 + $host),
                    'hostname' => 'PRN-'.$short,
                    'interface' => 'bridge-LAN',
                    'extras' => [],
                ];
            }

            $counts['sessions'] += $this->createSessions($devices, $dhcpId, $coreRouterId, $days, $timezone, $now);
            $counts['domain_records'] += $this->createDomainRecords($devices, $dnsId, $days, $timezone, $now);

            $alerts = $this->alertRows($now);

            if ($alerts === []) {
                $alertsSkipped = true;
            } else {
                DB::table('network_alerts')->insert($alerts);
                $counts['alerts'] = count($alerts);
            }
        });

        $audit->record('demo.network_generated', null, $counts + ['days' => $days], 'Office Network demo data generated.');

        $this->info(sprintf(
            'Created %d offices, %d members, %d devices, %d connection sessions, %d website-activity records and %d alerts.',
            $counts['offices'], $counts['members'], $counts['devices'], $counts['sessions'], $counts['domain_records'], $counts['alerts'],
        ));

        if ($alertsSkipped) {
            $this->warn('No alerts were created because there are no demo devices yet. Run "php artisan campusnet:demo-data" first, then purge and re-create this data.');
        }

        $this->line('Everything is named or flagged DEMO. Office Network pages treat a device as online only if it was seen in the last few minutes.');
        $this->line('Before a presentation run "php artisan campusnet:demo-network --live" and leave it open: it keeps the demo devices online and the traffic fresh.');

        return self::SUCCESS;
    }

    /**
     * @param  list<array<string, mixed>>  $devices
     */
    private function createSessions(array $devices, int $sourceId, mixed $routerId, int $days, string $timezone, CarbonImmutable $now): int
    {
        $rows = [];
        $total = 0;
        $today = $now->setTimezone($timezone)->startOfDay();

        $add = function (array $device, CarbonImmutable $start, ?CarbonImmutable $end, CarbonImmutable $lastSeen) use (&$rows, &$total, $sourceId, $routerId): void {
            $rows[] = [
                'registered_device_id' => $device['id'] ?? null,
                'member_id' => $device['member_id'] ?? null,
                'office_id' => $device['office_id'] ?? null,
                'activity_data_source_id' => $sourceId,
                'monitored_device_id' => $routerId,
                'mac_address' => $device['mac'],
                'ip_address' => $device['ip'],
                'hostname' => $device['hostname'],
                'interface_name' => $device['interface'],
                'started_at' => $this->stamp($start),
                'last_seen_at' => $this->stamp($lastSeen),
                'ended_at' => $end === null ? null : $this->stamp($end),
                // DHCP cannot measure traffic per client, so these stay empty (shown as "not measured").
                'rx_bytes' => null,
                'tx_bytes' => null,
                'created_at' => $this->stamp($start),
                'updated_at' => $this->stamp($lastSeen),
            ];

            if (count($rows) >= 500) {
                DB::table('device_connection_sessions')->insert($rows);
                $total += count($rows);
                $rows = [];
            }
        };

        // Four devices nobody registered, so the "unidentified" state can be shown.
        $strangers = [];
        foreach (['galaxy-a54', 'android-7f3a', 'iPhone', 'unknown-device'] as $n => $hostname) {
            $strangers[] = [
                'id' => null, 'member_id' => null, 'office_id' => null,
                'mac' => sprintf('D8:DE:99:00:00:%02X', $n + 1),
                'ip' => sprintf('10.99.50.%d', 20 + $n),
                'hostname' => $hostname,
                'interface' => 'wlan1',
            ];
        }

        for ($d = $days; $d >= 0; $d--) {
            $day = $today->subDays($d);
            $weekend = (int) $day->format('N') >= 6;

            foreach ($devices as $device) {
                $isPhone = $device['kind'] === 'phone';

                if ($d === 0) {
                    if ($device['shared']) {
                        $add($device, $this->earlier($day->setTime(6, 0), $now->subMinutes(30)), null, $now);

                        continue;
                    }

                    if ($this->chance($weekend ? 0.15 : 0.7)) {
                        $start = $this->earlier($day->setTime(8, 0)->addMinutes(mt_rand(0, 45)), $now->subMinutes(mt_rand(20, 90)));
                        $add($device, $start, null, $now);
                    } else {
                        $start = $day->setTime(8, 0)->addMinutes(mt_rand(0, 45));
                        $end = $now->subMinutes(mt_rand(30, 180));

                        if ($end > $start) {
                            $add($device, $start, $end, $end);
                        }
                    }

                    continue;
                }

                if ($device['shared']) {
                    $add($device, $day->setTime(6, 0), $day->setTime(20, 0), $day->setTime(20, 0));

                    continue;
                }

                if ($this->chance($weekend ? 0.12 : 0.92)) {
                    $start = $day->setTime(8, 0)->addMinutes(mt_rand(0, 50));
                    $end = $isPhone
                        ? $day->setTime(11, 0)->addMinutes(mt_rand(0, 360))
                        : $day->setTime(16, 30)->addMinutes(mt_rand(0, 90));

                    $add($device, $start, $end, $end);
                }
            }

            foreach ($strangers as $n => $stranger) {
                if ($d === 0) {
                    if ($n < 3) {
                        $add($stranger, $this->earlier($day->setTime(9, 0)->addMinutes($n * 17), $now->subMinutes(25)), null, $now);
                    } else {
                        $add($stranger, $now->subHours(4), $now->subHours(3), $now->subHours(3));
                    }
                } elseif (! $weekend && $this->chance(0.3)) {
                    $start = $day->setTime(10, 0)->addMinutes(mt_rand(0, 120));
                    $end = $start->addMinutes(mt_rand(20, 180));
                    $add($stranger, $start, $end, $end);
                }
            }
        }

        if ($rows !== []) {
            DB::table('device_connection_sessions')->insert($rows);
            $total += count($rows);
        }

        return $total;
    }

    /**
     * @param  list<array<string, mixed>>  $devices
     */
    private function createDomainRecords(array $devices, int $sourceId, int $days, string $timezone, CarbonImmutable $now): int
    {
        $rows = [];
        $total = 0;
        $today = $now->setTimezone($timezone)->startOfDay();

        for ($d = $days; $d >= 0; $d--) {
            $day = $today->subDays($d);
            $weekend = (int) $day->format('N') >= 6;

            foreach ($devices as $device) {
                // A printer does not browse, and a quiet weekend has little activity.
                if ($device['shared'] || ! $this->chance($weekend ? 0.15 : 0.92)) {
                    continue;
                }

                foreach ($this->pickDomains(mt_rand(6, 9), $device['extras']) as $domain) {
                    $base = DomainName::base($domain);

                    for ($b = mt_rand(1, 3); $b > 0; $b--) {
                        // Five-minute buckets between 08:00 and 17:30 campus time.
                        $at = $day->setTime(8, 0)->addMinutes(5 * mt_rand(0, 113));

                        if ($at > $now) {
                            continue;
                        }

                        $rows[] = [
                            'registered_device_id' => $device['id'],
                            'member_id' => $device['member_id'],
                            'office_id' => $device['office_id'],
                            'activity_data_source_id' => $sourceId,
                            'domain' => $domain,
                            'base_domain' => $base,
                            'observation_type' => 'dns_query',
                            'client_ip' => $device['ip'],
                            'hit_count' => mt_rand(2, 45),
                            // A DNS lookup says nothing about how much was transferred.
                            'traffic_bytes' => null,
                            'observed_at' => $this->stamp($at),
                            'created_at' => $this->stamp($at),
                            'updated_at' => $this->stamp($at),
                        ];

                        if (count($rows) >= 500) {
                            DB::table('domain_activity_records')->insert($rows);
                            $total += count($rows);
                            $rows = [];
                        }
                    }
                }
            }
        }

        if ($rows !== []) {
            DB::table('domain_activity_records')->insert($rows);
            $total += count($rows);
        }

        return $total;
    }

    /**
     * The office's own sites first, then a weighted pick from the common list.
     *
     * @param  list<string>  $extras
     * @return list<string>
     */
    private function pickDomains(int $count, array $extras): array
    {
        $picked = $extras;
        $total = array_sum(array_column(self::DOMAINS, 1));

        for ($attempt = 0; count($picked) < $count && $attempt < 100; $attempt++) {
            $roll = mt_rand(1, $total);

            foreach (self::DOMAINS as [$domain, $weight]) {
                $roll -= $weight;

                if ($roll <= 0) {
                    if (! in_array($domain, $picked, true)) {
                        $picked[] = $domain;
                    }

                    break;
                }
            }
        }

        return $picked;
    }

    /**
     * Sample alerts on the demo devices made by `campusnet:demo-data`: open, acknowledged and resolved.
     *
     * @return list<array<string, mixed>>
     */
    private function alertRows(CarbonImmutable $now): array
    {
        $ids = DB::table('monitored_devices')->where('is_demo', true)->pluck('id', 'name')->all();

        if ($ids === []) {
            return [];
        }

        $interface = function (?string $device, ?string $name) use ($ids): ?int {
            if ($device === null || $name === null || ! isset($ids[$device])) {
                return null;
            }

            $id = DB::table('network_interfaces')
                ->where('monitored_device_id', $ids[$device])
                ->where('name', $name)
                ->value('id');

            return $id === null ? null : (int) $id;
        };

        $core = 'DEMO Core Router';
        $mainSwitch = 'DEMO Switch - Main Building';
        $librarySwitch = 'DEMO Switch - Library';
        $libraryAp = 'DEMO AP - Library';
        $scienceAp = 'DEMO AP - Science Building';

        $definitions = [
            [
                'type' => 'utilization_critical', 'severity' => 'critical', 'status' => 'active',
                'device' => $core, 'interface' => 'ether1-WAN',
                'title' => 'Critical utilization: DEMO Core Router ether1-WAN',
                'description' => '[DEMO] Simulated alert: internet usage reached 94% of the configured capacity.',
                'metadata' => ['simulated' => true, 'utilization_percent' => 94.0],
                'triggered' => $now->subMinutes(35),
            ],
            [
                'type' => 'utilization_warning', 'severity' => 'warning', 'status' => 'active',
                'device' => $mainSwitch, 'interface' => 'Gi0/2 computer lab',
                'title' => 'High utilization: DEMO Switch - Main Building Gi0/2 computer lab',
                'description' => '[DEMO] Simulated alert: the computer lab uplink reached 82% of its capacity.',
                'metadata' => ['simulated' => true, 'utilization_percent' => 82.0],
                'triggered' => $now->subHours(2),
            ],
            [
                'type' => 'device_unreachable', 'severity' => 'critical', 'status' => 'active',
                'device' => $libraryAp, 'interface' => null,
                'title' => 'Device unreachable: DEMO AP - Library',
                'description' => 'The device is not answering polls. Last error: [DEMO] Simulated outage: no response from the device.',
                'metadata' => ['simulated' => true],
                'triggered' => $now->subHours(3),
            ],
            [
                'type' => 'no_recent_data', 'severity' => 'warning', 'status' => 'acknowledged',
                'device' => $scienceAp, 'interface' => null,
                'title' => 'No recent measurements: DEMO AP - Science Building',
                'description' => '[DEMO] Simulated alert: no measurements were received for 15 minutes.',
                'metadata' => ['simulated' => true],
                'triggered' => $now->subDay(),
                'acknowledged' => $now->subDay()->addMinutes(20),
            ],
            [
                'type' => 'device_recovered', 'severity' => 'info', 'status' => 'resolved',
                'device' => $librarySwitch, 'interface' => null,
                'title' => 'Device recovered: DEMO Switch - Library',
                'description' => 'The device answers polls again.',
                'metadata' => ['simulated' => true, 'downtime_seconds' => 540],
                'triggered' => $now->subDays(2),
                'resolved' => $now->subDays(2),
            ],
            [
                'type' => 'utilization_warning', 'severity' => 'warning', 'status' => 'resolved',
                'device' => $core, 'interface' => 'ether1-WAN',
                'title' => 'High utilization: DEMO Core Router ether1-WAN',
                'description' => '[DEMO] Simulated alert: internet usage reached 85% of the configured capacity.',
                'metadata' => ['simulated' => true, 'utilization_percent' => 85.0],
                'triggered' => $now->subDays(3),
                'resolved' => $now->subDays(3)->addMinutes(40),
                'note' => 'Utilization returned below the threshold.',
            ],
            [
                'type' => 'collector_failure', 'severity' => 'critical', 'status' => 'resolved',
                'device' => null, 'interface' => null,
                'title' => 'Collector failure',
                'description' => '[DEMO] Simulated alert: the collector could not complete a polling cycle.',
                'metadata' => ['simulated' => true],
                'triggered' => $now->subDays(5),
                'resolved' => $now->subDays(5)->addHours(2),
                'note' => 'The collector was restarted.',
            ],
            [
                'type' => 'device_unreachable', 'severity' => 'warning', 'status' => 'resolved',
                'device' => $scienceAp, 'interface' => null,
                'title' => 'Device unreachable: DEMO AP - Science Building',
                'description' => 'The device is not answering polls. Last error: [DEMO] Simulated outage: no response from the device.',
                'metadata' => ['simulated' => true],
                'triggered' => $now->subDays(6),
                'resolved' => $now->subDays(6)->addMinutes(25),
                'note' => 'The device answers polls again.',
            ],
        ];

        $rows = [];

        foreach ($definitions as $n => $definition) {
            $deviceId = $definition['device'] === null ? null : ($ids[$definition['device']] ?? null);

            // A device-bound alert is only made when its demo device exists.
            if ($definition['device'] !== null && $deviceId === null) {
                continue;
            }

            $resolved = $definition['resolved'] ?? null;
            $acknowledged = $definition['acknowledged'] ?? null;
            $open = $definition['status'] !== 'resolved';

            $rows[] = [
                'type' => $definition['type'],
                'severity' => $definition['severity'],
                'status' => $definition['status'],
                'title' => $definition['title'],
                'description' => $definition['description'],
                'monitored_device_id' => $deviceId,
                'network_interface_id' => $interface($definition['device'], $definition['interface']),
                'dedup_key' => 'demo:alert:'.($n + 1),
                'metadata' => json_encode($definition['metadata']),
                'triggered_at' => $this->stamp($definition['triggered']),
                'last_seen_at' => $this->stamp($open ? $now : ($resolved ?? $definition['triggered'])),
                'acknowledged_by' => null,
                'acknowledged_at' => $acknowledged === null ? null : $this->stamp($acknowledged),
                'resolved_by' => null,
                'resolved_at' => $resolved === null ? null : $this->stamp($resolved),
                'resolution_note' => $definition['note'] ?? null,
                'created_at' => $this->stamp($definition['triggered']),
                'updated_at' => $this->stamp($resolved ?? $acknowledged ?? $definition['triggered']),
            ];
        }

        return $rows;
    }

    // ------------------------------------------------------------- keep alive

    /** --touch (once) and --live (until Ctrl+C): keep the simulated devices online and the traffic current. */
    private function keepAlive(SettingsService $settings): int
    {
        $live = (bool) $this->option('live');
        $interval = max(15, min(120, (int) $this->option('interval')));
        $capacity = (float) $settings->get('bandwidth_capacity_mbps');
        $timezone = $this->timezone((string) $settings->get('timezone'));

        if (! DB::table('activity_data_sources')->whereIn('key', self::SOURCES)->exists()
            && ! DB::table('monitored_devices')->where('is_demo', true)->exists()) {
            $this->error('There is no demo data to refresh. Create it first with "php artisan campusnet:demo-network" (and "php artisan campusnet:demo-data").');

            return self::FAILURE;
        }

        if ($live) {
            $this->info("Live demo: refreshing every {$interval} seconds. Press Ctrl+C to stop.");
        }

        while (true) {
            [$sessions, $samples, $alerts] = $this->refresh($capacity, $timezone);

            $this->line(sprintf(
                '[%s] %d sessions online, %d traffic samples added, %d open alerts refreshed.',
                CarbonImmutable::now($timezone)->format('H:i:s'), $sessions, $samples, $alerts,
            ));

            if (! $live) {
                return self::SUCCESS;
            }

            sleep($interval);
        }
    }

    /**
     * @return array{0: int, 1: int, 2: int} sessions kept online, samples added, alerts refreshed
     */
    private function refresh(float $capacity, string $timezone): array
    {
        mt_srand(); // random again: live refreshes must not repeat the seeded history

        $now = CarbonImmutable::now()->startOfMinute();
        $stamp = $this->stamp($now);
        $local = $now->setTimezone($timezone);
        $load = DemoTraffic::loadFactor((int) $local->format('G'), (int) $local->format('N'));

        $sessions = DB::table('device_connection_sessions')
            ->whereIn('activity_data_source_id', DB::table('activity_data_sources')->whereIn('key', self::SOURCES)->pluck('id')->all())
            ->whereNull('ended_at')
            ->update(['last_seen_at' => $stamp, 'updated_at' => $stamp]);

        DB::table('activity_data_sources')->whereIn('key', self::SOURCES)
            ->update(['last_run_at' => $stamp, 'last_status' => 'ok', 'last_error' => null, 'updated_at' => $stamp]);

        $online = DB::table('monitored_devices')
            ->where('is_demo', true)->where('last_status', 'online')
            ->pluck('name', 'id')->all();

        $samples = 0;

        if ($online !== []) {
            DB::table('monitored_devices')->whereIn('id', array_keys($online))->update([
                'last_polled_at' => $stamp,
                'last_successful_poll_at' => $stamp,
                'last_error' => null,
                'updated_at' => $stamp,
            ]);

            $rows = [];

            foreach (DB::table('network_interfaces')->whereIn('monitored_device_id', array_keys($online))->where('is_monitored', true)->get() as $interface) {
                $weight = self::WEIGHTS[$online[$interface->monitored_device_id].'|'.$interface->name] ?? 0.3;
                $wan = $interface->role === 'wan';
                $noise = 0.85 + 0.30 * (mt_rand() / mt_getrandmax());
                $ratio = mt_rand() / mt_getrandmax();

                if ($wan) {
                    $in = $capacity * (0.06 + 0.84 * $load) * $noise;
                    $out = $in * (0.22 + 0.15 * $ratio);
                } else {
                    $in = $capacity * $weight * (0.02 + 0.40 * $load) * $noise;
                    $out = $in * (0.55 + 0.25 * $ratio);
                }

                $in = round(min($in, $capacity * 1.2), 4);
                $out = round(min($out, $capacity * 1.2), 4);

                $rows[] = [
                    'monitored_device_id' => $interface->monitored_device_id,
                    'network_interface_id' => $interface->id,
                    'sampled_at' => $stamp,
                    'in_octets' => null,
                    'out_octets' => null,
                    'in_mbps' => $in,
                    'out_mbps' => $out,
                    'utilization_percent' => $wan ? Bandwidth::utilizationPercent($in, $out, $capacity) : null,
                    'elapsed_seconds' => 60,
                    'source' => 'mock',
                    'status' => 'ok',
                    'is_successful' => true,
                    'error_message' => null,
                    'created_at' => $stamp,
                ];
            }

            if ($rows !== []) {
                DB::table('traffic_samples')->insert($rows);
                $samples = count($rows);

                DB::table('network_interfaces')
                    ->whereIn('monitored_device_id', array_keys($online))
                    ->where('is_monitored', true)
                    ->update(['last_polled_at' => $stamp, 'oper_status' => 'up', 'updated_at' => $stamp]);
            }
        }

        $alerts = DB::table('network_alerts')
            ->where('dedup_key', 'like', 'demo:%')
            ->whereIn('status', ['active', 'acknowledged'])
            ->update(['last_seen_at' => $stamp, 'updated_at' => $stamp]);

        return [$sessions, $samples, $alerts];
    }

    // ------------------------------------------------------------------ purge

    private function purge(AuditLogger $audit): int
    {
        $sourceIds = DB::table('activity_data_sources')->whereIn('key', self::SOURCES)->pluck('id')->all();
        $officeIds = DB::table('offices')->where('code', 'like', 'DEMO-%')->pluck('id')->all();
        $memberIds = DB::table('members')->where('employee_id', 'like', 'DEMO-%')->pluck('id')->all();
        $deviceIds = DB::table('registered_devices')->where('notes', 'like', '[DEMO]%')->pluck('id')->all();
        $alertCount = DB::table('network_alerts')->where('dedup_key', 'like', 'demo:%')->count();

        if ($sourceIds === [] && $officeIds === [] && $memberIds === [] && $deviceIds === [] && $alertCount === 0) {
            $this->info('There is no Office Network demo data to remove.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm(sprintf(
            'Delete %d demo offices, %d members, %d devices, %d alerts and their connection and website records?',
            count($officeIds), count($memberIds), count($deviceIds), $alertCount,
        ))) {
            $this->line('Nothing was deleted.');

            return self::SUCCESS;
        }

        $counts = [];

        // Children first: several of these links are RESTRICT in the schema.
        DB::transaction(function () use ($sourceIds, $officeIds, $memberIds, $deviceIds, &$counts): void {
            $counts['domain_records'] = DB::table('domain_activity_records')
                ->where(fn ($q) => $q->whereIn('activity_data_source_id', $sourceIds)->orWhereIn('office_id', $officeIds))
                ->delete();
            $counts['sessions'] = DB::table('device_connection_sessions')
                ->where(fn ($q) => $q->whereIn('activity_data_source_id', $sourceIds)->orWhereIn('office_id', $officeIds))
                ->delete();
            $counts['assignments'] = DB::table('member_device_assignments')
                ->where(fn ($q) => $q->whereIn('member_id', $memberIds)->orWhereIn('registered_device_id', $deviceIds))
                ->delete();
            $counts['alerts'] = DB::table('network_alerts')->where('dedup_key', 'like', 'demo:%')->delete();
            $counts['devices'] = DB::table('registered_devices')->whereIn('id', $deviceIds)->delete();
            $counts['members'] = DB::table('members')->whereIn('id', $memberIds)->delete();
            $counts['offices'] = DB::table('offices')->whereIn('id', $officeIds)->delete();
            $counts['sources'] = DB::table('activity_data_sources')->whereIn('id', $sourceIds)->delete();
        });

        $audit->record('demo.network_purged', null, $counts, 'Office Network demo data removed.');

        $this->info(sprintf(
            'Removed %d offices, %d members, %d devices, %d sessions, %d website-activity records and %d alerts.',
            $counts['offices'], $counts['members'], $counts['devices'], $counts['sessions'], $counts['domain_records'], $counts['alerts'],
        ));

        return self::SUCCESS;
    }

    // ---------------------------------------------------------------- helpers

    private function stamp(CarbonImmutable $time): string
    {
        return $time->utc()->format('Y-m-d H:i:s');
    }

    private function earlier(CarbonImmutable $a, CarbonImmutable $b): CarbonImmutable
    {
        return $a < $b ? $a : $b;
    }

    private function chance(float $probability): bool
    {
        return mt_rand() / mt_getrandmax() < $probability;
    }

    private function timezone(string $name): string
    {
        return in_array($name, DateTimeZone::listIdentifiers(), true) ? $name : 'UTC';
    }
}
