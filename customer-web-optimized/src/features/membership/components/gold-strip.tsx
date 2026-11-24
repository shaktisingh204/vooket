import { useQuery } from '@tanstack/react-query';
import { Link } from 'react-router-dom';
import { Crown } from 'lucide-react';
import { membershipApi } from '../services/membership-api';

/**
 * Home strip: "FREE delivery with Gold above ₹49 at your location. Know more »".
 * Renders nothing unless a Gold plan with free delivery runs in the zone at
 * the delivery location.
 */
export function GoldStrip({ latitude, longitude }: { latitude?: number | null; longitude?: number | null }) {
  const strip = useQuery({
    queryKey: ['gold-strip', latitude ?? null, longitude ?? null],
    queryFn: () => membershipApi.strip({ latitude, longitude }),
    staleTime: 5 * 60_000,
  });

  if (!strip.data) return null;

  return (
    <Link
      to="/membership"
      className="flex items-center gap-3 rounded-xl bg-amber-50 px-3 py-2.5 text-[13px] font-semibold text-amber-900 ring-1 ring-amber-200 transition-colors hover:bg-amber-100"
    >
      <span className="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-ink-900 text-amber-300">
        <Crown className="h-3.5 w-3.5" />
      </span>
      <span className="flex-1">
        {strip.data.text} <span className="font-extrabold text-ink-900">Know more »</span>
      </span>
    </Link>
  );
}
