import type { AnalyticsData } from '@/types/campusnet';

export type Severity = 'info' | 'warning' | 'critical';
export type DeviceState = 'online' | 'unreachable' | 'unknown';
export type CollectorState = 'ok' | 'no_devices' | 'no_data' | 'stale' | 'misconfigured';
export type OverallState = 'operational' | 'degraded' | 'critical' | 'unknown';

export type TvDevice = {
    id: number;
    name: string;
    type: string;
    location: string | null;
    status: DeviceState;
    last_successful_poll_at: string | null;
};

export type TvAlert = {
    id: number;
    title: string;
    severity: Severity;
    status: 'active' | 'acknowledged' | 'resolved';
    type: string;
    device: string | null;
    triggered_at: string;
    resolved_at: string | null;
};

/** The parts of the Bandwidth Analytics page that the wallboard shows (slide 2). */
export type TvAnalytics = Pick<
    AnalyticsData,
    'range' | 'days' | 'to' | 'has_data' | 'summary' | 'hourly' | 'weekday' | 'daily' | 'busiest' | 'top_interfaces'
> & { wan: { configured: boolean } };

export type TvOfficeStatus = 'active' | 'idle' | 'no_devices' | 'no_source';

export type TvOffice = {
    id: number;
    name: string;
    department: string | null;
    members: number;
    registered_devices: number;
    online_devices: number;
    offline_devices: number;
    status: TvOfficeStatus;
    last_seen_at: string | null;
};

export type TvOnlineMember = {
    member_name: string;
    office_name: string | null;
    devices: string[];
    device_count: number;
    last_seen_at: string | null;
};

/** Slides 3 to 5. Office level only: no IP or MAC addresses, and website activity never names a person. */
export type TvOfficeNetwork = {
    connections: {
        source: { enabled: boolean; last_run_at: string | null; stale: boolean; failing: boolean };
        totals: { offices: number; online_devices: number; registered_devices: number; unidentified_online: number };
        offices: TvOffice[];
    };
    members: {
        summary: {
            online_identified: number;
            online_unidentified: number;
            members: number;
            registered_devices: number;
            members_online: number;
        };
        online: TvOnlineMember[];
    };
    websites: {
        from: string;
        to: string;
        has_data: boolean;
        summary: { hits: number; domains: number; records: number };
        top_domains: { domain: string; hits: number; clients: number }[];
        by_office: { office_id: number | null; name: string; hits: number; domains: number }[];
        trend: { day: string; hits: number }[];
        source: { enabled: boolean; last_run_at: string | null };
    };
};

export type TvData = {
    generated_at: string;
    campus_name: string;
    timezone: string;
    overall: OverallState;
    mode: { demo: boolean; driver: string };
    capacity_mbps: number;
    thresholds: { warning: number; critical: number };
    collector: { status: CollectorState; message: string | null };
    latest_measurement_at: string | null;
    wan: {
        configured: boolean;
        current: {
            in_mbps: number;
            out_mbps: number;
            utilization_percent: number | null;
            sampled_at: string;
            stale: boolean;
            interfaces_reporting: number;
            interfaces_total: number;
        } | null;
    };
    summary: {
        avg_in_mbps: number;
        avg_out_mbps: number;
        peak_in_mbps: number;
        peak_out_mbps: number;
        avg_utilization_percent: number | null;
        peak_utilization_percent: number | null;
    } | null;
    history: { t: string; in_mbps: number; out_mbps: number }[];
    devices: {
        total: number;
        online: number;
        unreachable: number;
        unknown: number;
        disabled: number;
        list: TvDevice[];
    };
    alerts: {
        active: number;
        critical: number;
        warning: number;
        unreachable: number;
        collector_failures: number;
        list: TvAlert[];
    };
    events: TvAlert[];
    /** null when the analytics could not be built; the wallboard then shows slide 1 only. */
    analytics: TvAnalytics | null;
    /** null when the Office Network data could not be built; the wallboard then skips slides 3 to 5. */
    office_network: TvOfficeNetwork | null;
};

export type TvPageProps = {
    initial: TvData | null;
    can_control: boolean;
};