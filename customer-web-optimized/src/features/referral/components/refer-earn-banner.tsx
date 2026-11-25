import { Link } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
import { ChevronRight, Gift } from 'lucide-react';
import { useAuthStore } from '@/features/auth/store/authStore';
import { cn } from '@/shared/utils/utils';
import { referralApi, rupees } from '../services/referral-api';

/**
 * "Refer & earn" banner for the profile and home pages; opens /refer. Shares
 * the ['referral'] query with the Refer & earn page for the live amounts and
 * hides itself while the programme is paused.
 */
export function ReferEarnBanner({ hideForGuests = false, className }: { hideForGuests?: boolean; className?: string }) {
  const isAuthenticated = useAuthStore((s) => s.isAuthenticated);
  const overview = useQuery({
    queryKey: ['referral'],
    queryFn: () => referralApi.overview(),
    enabled: isAuthenticated,
    staleTime: 5 * 60_000,
  });

  if ((hideForGuests && !isAuthenticated) || (overview.data && !overview.data.is_active)) return null;

  const reward = overview.data?.rule.referrer_reward ?? 0;
  const friendReward = overview.data?.rule.referee_reward ?? 0;

  return (
    <Link
      to={isAuthenticated ? '/refer' : '/auth/login?redirect=%2Frefer'}
      data-testid="refer-earn-banner"
      className={cn(
        'tap flex w-full items-center gap-3 rounded-2xl border border-brand-100 bg-brand-50 px-4 py-3 text-left transition-colors hover:bg-brand-100',
        className,
      )}
    >
      <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-white text-brand-700">
        <Gift className="h-5 w-5" />
      </span>
      <span className="min-w-0 flex-1">
        <span className="block truncate text-[15px] font-extrabold text-brand-900">
          {reward > 0 ? `Refer & earn ${rupees(reward)}` : 'Refer & earn'}
        </span>
        <span className="block truncate text-xs text-brand-800">
          {friendReward > 0 ? `Your friend gets ${rupees(friendReward)} on their first order` : 'Invite friends to Vooket and earn wallet cash'}
        </span>
      </span>
      <ChevronRight className="h-5 w-5 shrink-0 text-brand-700" />
    </Link>
  );
}
