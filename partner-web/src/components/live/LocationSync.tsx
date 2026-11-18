import { useCallback, useEffect, useRef, useState } from 'react';
import { MapPinOff, RefreshCw } from 'lucide-react';
import { useAuthStore } from '@/store/authStore';
import { useJobStore } from '@/store/jobStore';
import { driverApi } from '@/repositories/driver';
import { partnerApi } from '@/repositories/partner';
import { locationExtras } from '@/lib/geo';

/** While carrying a job the customer watches the marker, so report often. */
export const ACTIVE_JOB_INTERVAL_MS = 10_000;
/**
 * Idle-but-online cadence. Kept just under the backend freshness window
 * (LOCATION_FRESHNESS_SECONDS, 30 s) so an idle partner never drops out of
 * dispatch between two pings.
 */
export const IDLE_ONLINE_INTERVAL_MS = 25_000;
/**
 * A fix older than this is never posted: re-sending a frozen position would
 * refresh last_location_at server-side and make a partner whose GPS stopped
 * (or whose permission was revoked) look live at the wrong place.
 */
export const MAX_FIX_AGE_MS = 60_000;

export type LocationIssue = 'denied' | 'unsupported' | 'unavailable' | null;

/**
 * Streams the partner's position to the backend: watchPosition keeps the
 * latest fix, and a timer posts it every 10 s on an active job or every
 * ~25 s while idle and online. Tracking continues while busy (that is when
 * live tracking matters most). Returns the current geolocation problem, if
 * any, so the shell can show a banner.
 */
export function useLocationSync(): { issue: LocationIssue; retry: () => void } {
  const role = useAuthStore((s) => s.role);
  const isOnline = useAuthStore((s) => s.profile?.is_online ?? false);
  const isBusy = useAuthStore((s) => s.profile?.is_busy ?? false);
  const hasActiveJob = useJobStore((s) => s.activeRide != null || s.activeOrder != null);

  const onJob = isBusy || hasActiveJob;
  const shouldTrack = !!role && (isOnline || onJob);
  const intervalMs = onJob ? ACTIVE_JOB_INTERVAL_MS : IDLE_ONLINE_INTERVAL_MS;

  const latestFix = useRef<GeolocationPosition | null>(null);
  const inFlight = useRef(false);
  const sentSinceStart = useRef(false);
  const sendRef = useRef<() => void>(() => undefined);
  const [issue, setIssue] = useState<LocationIssue>(null);
  const [attempt, setAttempt] = useState(0);

  // Sender: posts the most recent fix on a fixed cadence.
  useEffect(() => {
    if (!shouldTrack || !role) {
      sendRef.current = () => undefined;
      return;
    }

    const api = role === 'delivery_partner' ? partnerApi : driverApi;

    const send = async () => {
      const fix = latestFix.current;
      if (!fix || inFlight.current) return;

      const age = Date.now() - fix.timestamp;
      if (age > intervalMs && typeof navigator !== 'undefined' && navigator.geolocation) {
        // A stationary device may not trigger watchPosition; ask for a fresh
        // fix so the next tick has one.
        navigator.geolocation.getCurrentPosition(
          (position) => {
            latestFix.current = position;
          },
          () => undefined,
          { enableHighAccuracy: true, maximumAge: 5_000, timeout: 15_000 },
        );
      }
      if (age > MAX_FIX_AGE_MS) {
        setIssue((current) => current ?? 'unavailable');
        return;
      }

      inFlight.current = true;
      try {
        await api.updateLocation(fix.coords.latitude, fix.coords.longitude, locationExtras(fix.coords));
        sentSinceStart.current = true;
      } catch {
        // Best-effort: a rejected or failed ping is retried on the next tick.
      } finally {
        inFlight.current = false;
      }
    };

    sendRef.current = () => void send();
    // Report right away (if a fix is already known) so the partner becomes
    // eligible for nearby work without waiting a whole interval.
    void send();

    const id = window.setInterval(() => void send(), intervalMs);
    return () => window.clearInterval(id);
  }, [shouldTrack, role, intervalMs]);

  // Watcher: keeps the latest fix and surfaces permission problems.
  useEffect(() => {
    if (!shouldTrack) {
      setIssue(null);
      sentSinceStart.current = false;
      return;
    }

    if (typeof navigator === 'undefined' || !navigator.geolocation) {
      setIssue('unsupported');
      return;
    }

    sentSinceStart.current = false;

    const watchId = navigator.geolocation.watchPosition(
      (position) => {
        latestFix.current = position;
        setIssue(null);
        if (!sentSinceStart.current) sendRef.current();
      },
      (error) => {
        if (error.code === error.PERMISSION_DENIED) {
          // Never keep re-posting the last known position once access is gone.
          latestFix.current = null;
          setIssue('denied');
        } else if (!latestFix.current) {
          setIssue('unavailable');
        }
      },
      { enableHighAccuracy: true, maximumAge: 5_000, timeout: 20_000 },
    );

    return () => navigator.geolocation.clearWatch(watchId);
  }, [shouldTrack, attempt]);

  const retry = useCallback(() => {
    setIssue(null);
    setAttempt((n) => n + 1);
  }, []);

  return { issue, retry };
}

const ISSUE_COPY: Record<Exclude<LocationIssue, null>, string> = {
  denied:
    'Location access is blocked. Allow location for this site in your browser settings — you will not receive jobs and customers cannot track you until you do.',
  unsupported: 'This browser cannot share your location. Use a browser with location support to receive jobs.',
  unavailable: 'We cannot get your location right now. Check that GPS/location services are switched on.',
};

export function LocationSync() {
  const { issue, retry } = useLocationSync();

  if (!issue) return null;

  return (
    <div
      role="alert"
      className="fixed inset-x-0 bottom-0 z-50 border-t border-amber-200 bg-amber-50 px-4 py-3 shadow-card lg:left-60"
    >
      <div className="mx-auto flex max-w-6xl items-start gap-3">
        <MapPinOff className="mt-0.5 h-5 w-5 shrink-0 text-amber-600" />
        <p className="min-w-0 flex-1 text-sm text-amber-900">{ISSUE_COPY[issue]}</p>
        {issue !== 'unsupported' && (
          <button
            type="button"
            onClick={retry}
            className="inline-flex shrink-0 items-center gap-1.5 rounded-lg border border-amber-300 bg-white px-3 py-1.5 text-xs font-semibold text-amber-800 hover:bg-amber-100"
          >
            <RefreshCw className="h-3.5 w-3.5" /> Retry
          </button>
        )}
      </div>
    </div>
  );
}
