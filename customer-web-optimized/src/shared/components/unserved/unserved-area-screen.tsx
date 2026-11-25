import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { CheckCircle2, Landmark, Loader2, MapPin, Megaphone, Vote } from 'lucide-react';
import { repositories } from '@/shared/repositories';
import { useBranding } from '@/shared/hooks/useBranding';
import { cn } from '@/shared/utils/utils';
import {
  getAreaVotes,
  getServedZones,
  voteDigits,
  voteForArea,
  type AreaVoteService,
  type AreaVoteSummary,
  type ZonePoint,
} from '@/shared/services/serviceAreas';
import { OdishaSkyline } from './odisha-skyline';
import { ServedZonesMap } from './served-zones-map';

interface UnservedAreaScreenProps {
  /** The customer's location (delivery address, or ride pickup). */
  location: ZonePoint | null;
  /** The service the customer was looking for; recorded with the vote. */
  service: AreaVoteService;
  onChangeLocation: () => void;
  className?: string;
}

const coordsKey = (p: ZonePoint | null) => (p ? `${p.latitude.toFixed(4)},${p.longitude.toFixed(4)}` : 'none');

/**
 * The Vooket-branded "we're not in your area yet" screen, shown when the
 * customer's location is outside every service zone: brand header, a map of
 * the served areas with the customer's pin, and a vote to bring Vooket here
 * (one vote per customer/device per area — the backend enforces it).
 */
export function UnservedAreaScreen({ location, service, onChangeLocation, className }: UnservedAreaScreenProps) {
  const { name, logo } = useBranding();
  const brand = name || 'Vooket';
  const [logoFailed, setLogoFailed] = useState(false);
  const showLogo = Boolean(logo) && !logoFailed;
  const qc = useQueryClient();
  const key = ['area-votes', coordsKey(location)];
  const [later, setLater] = useState(false);

  const votes = useQuery<AreaVoteSummary>({
    queryKey: key,
    queryFn: () => getAreaVotes(location!),
    enabled: !!location,
    staleTime: 60 * 1000,
  });
  const zones = useQuery({ queryKey: ['served-zones'], queryFn: getServedZones, staleTime: 10 * 60 * 1000 });
  const { data: appConfig } = useQuery({
    queryKey: ['app-config'],
    queryFn: () => repositories.user.getAppConfig(),
    staleTime: 5 * 60 * 1000,
  });
  const apiKey = appConfig?.maps?.enabled && appConfig.maps.public_key ? appConfig.maps.public_key : null;

  const vote = useMutation({
    mutationFn: () => voteForArea(location!, service),
    onSuccess: (result) => qc.setQueryData(key, result),
  });

  const summary = votes.data ?? null;
  const hasVoted = !!(summary?.has_voted || vote.data?.has_voted);
  const areaLabel = summary?.area.label ?? 'your area';
  const count = summary?.votes ?? 0;
  const disabled = hasVoted || vote.isPending || !location;

  return (
    <div className={cn('mx-auto flex w-full max-w-xl flex-col gap-4 py-4 animate-fade-in', className)} data-testid="unserved-area-screen">
      <section className="relative overflow-hidden rounded-3xl bg-gradient-to-b from-[var(--vk-pink-soft)] via-[var(--vk-pink-wash)] to-white px-5 pb-5 pt-6">
        <OdishaSkyline className="pointer-events-none absolute -right-2 top-2 w-64 text-[var(--vk-pink-text)]" opacity={0.4} />
        <div className="relative flex items-center gap-3">
          {showLogo && (
            <img
              src={logo ?? undefined}
              alt={`${brand} logo`}
              onError={() => setLogoFailed(true)}
              className="h-12 w-12 shrink-0 rounded-xl bg-transparent object-contain"
            />
          )}
          <h2 className="text-4xl font-black italic tracking-tight text-[var(--vk-pink-text)]">{brand}</h2>
        </div>
        <p className="mt-2 flex items-center gap-2 text-[15px] font-bold text-neutral-900">
          <span aria-hidden="true">🇮🇳</span> Made in India
        </p>
        <p className="mt-1 flex items-center gap-2 text-[15px] font-bold text-neutral-900">
          <span className="flex h-[18px] w-[18px] items-center justify-center rounded bg-[var(--vk-pink-soft)]">
            <Landmark className="h-3 w-3 text-[var(--vk-pink-text)]" />
          </span>
          Crafted in Odisha
        </p>
      </section>

      <section className="rounded-3xl border border-[var(--vk-pink-line)] bg-white p-3">
        <div className="mb-3 flex flex-wrap gap-x-4 gap-y-1.5 px-1 text-xs font-semibold text-neutral-800">
          <span className="flex items-center gap-1.5">
            <span className="h-3 w-3 rounded-full border border-black/10 bg-[#22c55e]" /> Service available
          </span>
          <span className="flex items-center gap-1.5">
            <span className="h-3 w-3 rounded-full border border-black/10 bg-[var(--vk-unserved)]" /> Service not available
          </span>
          <span className="flex items-center gap-1.5">
            <MapPin className="h-3.5 w-3.5 text-[var(--vk-pink-text)]" /> Your area
          </span>
        </div>
        <ServedZonesMap apiKey={apiKey} zones={zones.data ?? []} pin={location} />
      </section>

      {later ? (
        <button
          type="button"
          onClick={() => setLater(false)}
          className="flex items-center justify-center gap-2 rounded-2xl border border-[var(--vk-pink-line)] bg-[var(--vk-pink-wash)] py-3 text-sm font-bold text-[var(--vk-pink-deep)]"
        >
          <Vote className="h-4 w-4 text-[var(--vk-pink-text)]" />
          {hasVoted ? `You voted for ${areaLabel}` : `Vote to bring ${brand} to your area`}
        </button>
      ) : (
        <section className="relative overflow-hidden rounded-3xl bg-white px-4 pt-2 shadow-[0_-4px_24px_rgba(0,0,0,0.08)]">
          <div className="mx-auto mb-3 h-1 w-11 rounded-full bg-neutral-200" />
          <div className="flex items-center gap-3">
            <span className="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-[var(--vk-pink-soft)]">
              <Megaphone className="h-5 w-5 text-[var(--vk-pink-text)]" />
            </span>
            <h3 className="text-lg font-extrabold leading-snug text-neutral-900">
              {brand} is currently <span className="text-[var(--vk-pink-text)]">not available</span> in your area
            </h3>
          </div>

          <div className="mt-3 flex flex-col items-center gap-2.5 rounded-2xl border border-[var(--vk-pink-line)] bg-[var(--vk-pink-wash)] p-3">
            <p className="flex items-center gap-1.5 text-center text-sm font-bold text-[var(--vk-pink-deep)]">
              <MapPin className="h-3.5 w-3.5 shrink-0 text-[var(--vk-pink-text)]" /> Vote now to bring {brand} to your area quickly!
            </p>
            <div className="flex gap-2" aria-label={`${count} votes so far`} role="img">
              {voteDigits(count).map((d, i) => (
                <span
                  key={`${i}-${d}`}
                  className="flex h-14 w-12 items-center justify-center rounded-xl border border-[var(--vk-pink-line)] bg-white text-3xl font-black tabular-nums text-neutral-900"
                >
                  {d}
                </span>
              ))}
            </div>
            <p className="text-[11px] text-neutral-500">votes from {areaLabel}</p>
          </div>

          {hasVoted && (
            <p className="mt-3 flex items-center justify-center gap-2 text-sm font-bold text-green-700" role="status">
              <CheckCircle2 className="h-4 w-4 text-[#22c55e]" /> Thanks! You&apos;ve voted for {areaLabel}
            </p>
          )}

          <button
            type="button"
            onClick={() => vote.mutate()}
            disabled={disabled}
            className={cn(
              'mt-3 flex h-12 w-full items-center justify-center gap-2 rounded-full text-base font-extrabold text-white transition',
              disabled ? 'cursor-not-allowed bg-[var(--vk-pink-disabled)]' : 'bg-[var(--vk-pink)] hover:bg-[var(--vk-pink-hover)]',
            )}
          >
            {vote.isPending ? <Loader2 className="h-4 w-4 animate-spin" /> : <Vote className="h-5 w-5" />}
            {hasVoted ? 'Vote added' : 'Add your vote now'}
          </button>
          {vote.error && <p className="mt-2 text-center text-xs text-red-600">{(vote.error as Error).message}</p>}

          <div className="mt-3 flex items-center justify-center gap-3 text-sm font-bold">
            <button type="button" className="text-neutral-500 hover:text-neutral-700" onClick={() => setLater(true)}>
              Maybe later
            </button>
            <span className="text-neutral-300">·</span>
            <button type="button" className="text-[var(--vk-pink-text)] hover:underline" onClick={onChangeLocation}>
              Change location
            </button>
          </div>

          <OdishaSkyline className="-mx-4 mt-2 block w-[calc(100%+2rem)] text-[var(--vk-pink-text)]" opacity={0.3} />
        </section>
      )}
    </div>
  );
}
