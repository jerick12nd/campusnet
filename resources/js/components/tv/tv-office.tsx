import { Building2, Clock, Globe, Laptop, Link2, Users } from 'lucide-react';
import type { ReactNode } from 'react';

import { Glass, ageText } from '@/components/tv/tv-panels';
import { useNow } from '@/hooks/use-tv-data';
import { cn } from '@/lib/utils';
import type { TvData, TvOfficeStatus } from '@/types/tv-display';

type Icon = typeof Building2;

const number = (value: number) => value.toLocaleString('en-PH');

function Title({ children, right }: { children: ReactNode; right?: ReactNode }) {
    return (
        <div className="mb-2 flex items-center justify-between text-[1.1rem] font-semibold tracking-wide text-white/70 uppercase">
            <span>{children}</span>
            {right}
        </div>
    );
}

function Notice({ children }: { children: ReactNode }) {
    return <Glass className="flex flex-1 items-center justify-center p-8 text-center text-[1.8rem] text-white/70">{children}</Glass>;
}

function Tile({ title, value, hint, icon: Icon, dim }: { title: string; value: string; hint?: string; icon: Icon; dim: boolean }) {
    return (
        <Glass className="flex flex-col justify-between p-4">
            <div className="flex items-center justify-between text-[1rem] font-semibold tracking-wide text-white/70 uppercase">
                <span className="truncate">{title}</span>
                <Icon className="size-[1.4rem] shrink-0 text-sky-300" aria-hidden="true" />
            </div>
            <div className={cn('mt-1 text-[3rem] leading-none font-semibold tabular-nums', dim && 'opacity-60')}>{value}</div>
            <div className="mt-2 truncate text-[0.95rem] text-white/60">{hint ?? '\u00a0'}</div>
        </Glass>
    );
}

function FootNote({ children }: { children: ReactNode }) {
    return <p className="shrink-0 text-[0.85rem] text-white/50">{children}</p>;
}

/* ---------- Slide: Office Connections ---------- */

const OFFICE_STATUS: Record<TvOfficeStatus, { text: string; cls: string; bar: string }> = {
    active: { text: 'Active', cls: 'bg-emerald-500/20 text-emerald-200 ring-emerald-400/40', bar: 'bg-emerald-400' },
    idle: { text: 'Idle', cls: 'bg-amber-500/20 text-amber-100 ring-amber-400/50', bar: 'bg-amber-400' },
    no_devices: { text: 'No devices', cls: 'bg-zinc-500/20 text-zinc-200 ring-zinc-400/40', bar: 'bg-zinc-400' },
    no_source: { text: 'No source', cls: 'bg-zinc-500/20 text-zinc-200 ring-zinc-400/40', bar: 'bg-zinc-400' },
};

export function TvOfficeConnections({ data, dim, skewMs }: { data: TvData; dim: boolean; skewMs: number }) {
    const now = useNow(5000) + skewMs;
    const network = data.office_network;

    if (network === null) {
        return <Notice>Office Network data is temporarily unavailable.</Notice>;
    }

    const { source, totals, offices } = network.connections;

    if (offices.length === 0) {
        return <Notice>No offices have been set up yet.</Notice>;
    }

    const activeOffices = offices.filter((office) => office.status === 'active').length;
    const hidden = Math.max(0, totals.offices - offices.length);
    const sourceHint = !source.enabled
        ? 'No connection source is enabled'
        : source.failing
          ? 'The last collection failed'
          : source.stale
            ? 'Collection is behind'
            : 'Collecting normally';

    return (
        <>
            <div className="grid shrink-0 grid-cols-4 gap-4">
                <Tile title="Devices online" value={number(totals.online_devices)} hint={`of ${number(totals.registered_devices)} registered`} icon={Laptop} dim={dim} />
                <Tile title="Offices active" value={`${activeOffices}/${totals.offices}`} hint="with a device online now" icon={Building2} dim={dim} />
                <Tile title="Unidentified online" value={number(totals.unidentified_online)} hint="devices nobody registered" icon={Link2} dim={dim} />
                <Tile title="Last collection" value={ageText(source.last_run_at, now)} hint={sourceHint} icon={Clock} dim={dim} />
            </div>

            <Glass className="flex min-h-0 flex-1 flex-col overflow-hidden p-5">
                <Title right={hidden > 0 ? <span className="text-[0.95rem] normal-case">+{hidden} more offices</span> : undefined}>
                    Office connections
                </Title>
                <div className="grid min-h-0 flex-1 auto-rows-fr grid-cols-4 gap-4">
                    {offices.map((office) => {
                        const state = OFFICE_STATUS[office.status];
                        const share = office.registered_devices > 0 ? (office.online_devices / office.registered_devices) * 100 : 0;

                        return (
                            <div key={office.id} className="flex min-h-0 flex-col justify-between overflow-hidden rounded-2xl bg-white/[0.05] p-4 ring-1 ring-white/10 ring-inset">
                                <div className="flex items-start justify-between gap-2">
                                    <div className="min-w-0">
                                        <div className="truncate text-[1.25rem] font-semibold">{office.name}</div>
                                        <div className="truncate text-[0.9rem] text-white/60">{office.department ?? '\u00a0'}</div>
                                    </div>
                                    <span className={cn('shrink-0 rounded-full px-3 py-1 text-[0.85rem] font-semibold ring-1 ring-inset', state.cls)}>{state.text}</span>
                                </div>
                                <div className={cn('flex items-baseline gap-2', dim && 'opacity-60')}>
                                    <span className="text-[2.6rem] leading-none font-semibold tabular-nums">{office.online_devices}</span>
                                    <span className="text-[1.2rem] text-white/60 tabular-nums">/ {office.registered_devices} devices online</span>
                                </div>
                                <div>
                                    <div className="h-[0.6rem] overflow-hidden rounded-full bg-white/10">
                                        <div className={cn('h-full rounded-full', state.bar)} style={{ width: `${Math.min(100, share)}%` }} />
                                    </div>
                                    <div className="mt-1 flex justify-between text-[0.9rem] text-white/60">
                                        <span>
                                            {office.members} {office.members === 1 ? 'member' : 'members'}
                                        </span>
                                        <span>seen {ageText(office.last_seen_at, now)}</span>
                                    </div>
                                </div>
                            </div>
                        );
                    })}
                </div>
            </Glass>

            <FootNote>
                A device counts as online while it was seen in the last few minutes. Source: connection records, not a measurement of each device&apos;s traffic.
            </FootNote>
        </>
    );
}

/* ---------- Slide: Connected Members ---------- */

export function TvConnectedMembers({ data, dim, skewMs }: { data: TvData; dim: boolean; skewMs: number }) {
    const now = useNow(5000) + skewMs;
    const network = data.office_network;

    if (network === null) {
        return <Notice>Office Network data is temporarily unavailable.</Notice>;
    }

    const { summary, online } = network.members;

    if (summary.members === 0 && online.length === 0) {
        return <Notice>No members have been registered yet.</Notice>;
    }

    const hidden = Math.max(0, summary.members_online - online.length);

    return (
        <>
            <div className="grid shrink-0 grid-cols-4 gap-4">
                <Tile title="Members online" value={number(summary.members_online)} hint={`of ${number(summary.members)} members`} icon={Users} dim={dim} />
                <Tile title="Devices online" value={number(summary.online_identified)} hint={`of ${number(summary.registered_devices)} registered`} icon={Laptop} dim={dim} />
                <Tile title="Unidentified online" value={number(summary.online_unidentified)} hint="not matched to a member" icon={Link2} dim={dim} />
                <Tile
                    title="Members offline"
                    value={number(Math.max(0, summary.members - summary.members_online))}
                    hint="no device online now"
                    icon={Clock}
                    dim={dim}
                />
            </div>

            <Glass className="flex min-h-0 flex-1 flex-col overflow-hidden p-5">
                <Title right={hidden > 0 ? <span className="text-[0.95rem] normal-case">+{hidden} more online</span> : undefined}>Members online now</Title>
                {online.length === 0 ? (
                    <div className="flex flex-1 items-center justify-center text-[1.6rem] text-white/60">No member has a device online right now.</div>
                ) : (
                    <table className="w-full text-[1.15rem]">
                        <thead className="text-left text-[0.85rem] text-white/50 uppercase">
                            <tr>
                                <th className="py-1 font-medium">Member</th>
                                <th className="py-1 font-medium">Office</th>
                                <th className="py-1 font-medium">Devices</th>
                                <th className="py-1 text-right font-medium">Last seen</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-white/10">
                            {online.map((member) => (
                                <tr key={`${member.member_name}-${member.office_name}`}>
                                    <td className="max-w-[22rem] py-[0.4rem]">
                                        <div className="flex items-center gap-3">
                                            <span className="size-[0.7rem] shrink-0 rounded-full bg-emerald-400" aria-hidden="true" />
                                            <span className="truncate font-semibold">{member.member_name}</span>
                                        </div>
                                    </td>
                                    <td className="max-w-[20rem] truncate py-[0.4rem] text-white/80">{member.office_name ?? '\u2014'}</td>
                                    <td className="py-[0.4rem] text-white/80">
                                        {member.devices.join(', ')}
                                        {member.device_count > 1 && <span className="text-white/50"> · {member.device_count}</span>}
                                    </td>
                                    <td className="py-[0.4rem] text-right tabular-nums text-white/70">{ageText(member.last_seen_at, now)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                )}
            </Glass>

            <FootNote>Only members with a registered device that was seen in the last few minutes are listed. IP and MAC addresses are never shown on this display.</FootNote>
        </>
    );
}

/* ---------- Slide: Website Activity ---------- */

function HBars({ rows, empty }: { rows: { key: string; label: string; value: number; hint?: string }[]; empty: string }) {
    const max = Math.max(1, ...rows.map((row) => row.value));

    if (rows.length === 0) {
        return <div className="flex flex-1 items-center justify-center text-[1.2rem] text-white/60">{empty}</div>;
    }

    return (
        <div className="flex min-h-0 flex-1 flex-col justify-around gap-[0.4rem]">
            {rows.map((row) => (
                <div key={row.key} className="min-w-0">
                    <div className="flex items-baseline justify-between gap-3 text-[1.05rem]">
                        <span className="truncate font-semibold">{row.label}</span>
                        <span className="shrink-0 tabular-nums text-white/80">{number(row.value)}</span>
                    </div>
                    <div className="mt-[0.2rem] h-[0.6rem] overflow-hidden rounded-full bg-white/10">
                        <div className="h-full rounded-full bg-sky-400" style={{ width: `${Math.max(2, (row.value / max) * 100)}%` }} />
                    </div>
                    {row.hint && <div className="mt-[0.1rem] text-[0.8rem] text-white/50">{row.hint}</div>}
                </div>
            ))}
        </div>
    );
}

function DayBars({ trend }: { trend: { day: string; hits: number }[] }) {
    const max = Math.max(1, ...trend.map((item) => item.hits));

    return (
        <div className="flex h-full min-h-0 flex-col">
            <div className="relative mt-[1.6rem] min-h-0 flex-1 border-b border-white/20">
                <div className="absolute inset-0 flex items-end gap-[0.5rem]">
                    {trend.map((item) => (
                        <div key={item.day} className="relative flex h-full flex-1 items-end">
                            <div className="relative w-full rounded-t-[0.3rem] bg-sky-400" style={{ height: `${Math.max(1, (item.hits / max) * 100)}%` }}>
                                <span className="absolute -top-6 left-1/2 -translate-x-1/2 text-[0.95rem] font-semibold whitespace-nowrap tabular-nums">
                                    {number(item.hits)}
                                </span>
                            </div>
                        </div>
                    ))}
                </div>
            </div>
            <div className="mt-1 flex gap-[0.5rem] text-[0.85rem] text-white/60">
                {trend.map((item) => (
                    <div key={item.day} className="flex-1 text-center">
                        {item.day.slice(5)}
                    </div>
                ))}
            </div>
        </div>
    );
}

export function TvWebsiteActivity({ data, dim, skewMs }: { data: TvData; dim: boolean; skewMs: number }) {
    const now = useNow(5000) + skewMs;
    const network = data.office_network;

    if (network === null) {
        return <Notice>Office Network data is temporarily unavailable.</Notice>;
    }

    const web = network.websites;

    if (!web.source.enabled && !web.has_data) {
        return <Notice>No website activity source is enabled yet.</Notice>;
    }

    if (!web.has_data) {
        return <Notice>No website activity was recorded between {web.from} and {web.to}.</Notice>;
    }

    const topOffice = web.by_office[0];

    return (
        <>
            <div className="grid shrink-0 grid-cols-4 gap-4">
                <Tile title="Website visits" value={number(web.summary.hits)} hint={`${web.from} to ${web.to}`} icon={Globe} dim={dim} />
                <Tile title="Websites" value={number(web.summary.domains)} hint="different sites reached" icon={Link2} dim={dim} />
                <Tile title="Busiest office" value={topOffice ? number(topOffice.hits) : '\u2014'} hint={topOffice?.name} icon={Building2} dim={dim} />
                <Tile title="Last collection" value={ageText(web.source.last_run_at, now)} hint="DNS activity source" icon={Clock} dim={dim} />
            </div>

            <div className="grid min-h-0 flex-1 grid-cols-[1.4fr_1fr_1fr] gap-4">
                <Glass className="flex min-h-0 flex-col overflow-hidden p-5">
                    <Title>Most visited websites</Title>
                    <HBars
                        empty="No websites recorded."
                        rows={web.top_domains.map((item) => ({
                            key: item.domain,
                            label: item.domain,
                            value: item.hits,
                            hint: `${item.clients} ${item.clients === 1 ? 'device' : 'devices'}`,
                        }))}
                    />
                </Glass>
                <Glass className="flex min-h-0 flex-col overflow-hidden p-5">
                    <Title>Visits by office</Title>
                    <HBars
                        empty="No office activity."
                        rows={web.by_office.map((item) => ({
                            key: String(item.office_id ?? 'none'),
                            label: item.name,
                            value: item.hits,
                            hint: `${item.domains} websites`,
                        }))}
                    />
                </Glass>
                <Glass className="flex min-h-0 flex-col p-5">
                    <Title>Visits per day</Title>
                    <div className="min-h-0 flex-1">
                        <DayBars trend={web.trend} />
                    </div>
                </Glass>
            </div>

            <FootNote>
                Counts DNS lookups per office, last 7 days. It shows which sites were reached, not who visited them or what was done there. Times in {data.timezone}.
            </FootNote>
        </>
    );
}