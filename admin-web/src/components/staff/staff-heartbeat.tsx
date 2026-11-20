import { useEffect, useRef } from 'react';
import { useLocation } from 'react-router-dom';
import { myWorkApi } from '@/repositories/staff';

const DEFAULT_INTERVAL_MS = 60_000;

/**
 * Tells the backend which admin screen the signed-in staff member is on, so
 * the Staff pages can show their current section, last active time and time
 * spent per section. Beats on every route change and then once a minute,
 * only while the tab is visible; failures are ignored.
 */
export function StaffHeartbeat({ enabled }: { enabled: boolean }) {
  const { pathname } = useLocation();
  const pathRef = useRef(pathname);
  pathRef.current = pathname;

  useEffect(() => {
    if (!enabled) return;
    const beat = () => {
      if (typeof document !== 'undefined' && document.visibilityState === 'hidden') return;
      myWorkApi.heartbeat(pathRef.current).catch(() => undefined);
    };
    beat();
  }, [enabled, pathname]);

  useEffect(() => {
    if (!enabled) return;
    const tick = () => {
      if (document.visibilityState === 'hidden') return;
      myWorkApi.heartbeat(pathRef.current).catch(() => undefined);
    };
    const id = window.setInterval(tick, DEFAULT_INTERVAL_MS);
    const onVisible = () => {
      if (document.visibilityState === 'visible') tick();
    };
    document.addEventListener('visibilitychange', onVisible);
    return () => {
      window.clearInterval(id);
      document.removeEventListener('visibilitychange', onVisible);
    };
  }, [enabled]);

  return null;
}
