import { Badge } from '@/components/ui/badge';
import type { CustomerLevel } from '@/repositories/customers';

const LEVEL_TONES: Record<string, 'slate' | 'warning' | 'accent' | 'violet'> = {
  bronze: 'warning',
  silver: 'slate',
  gold: 'accent',
  platinum: 'violet',
};

/** Customer rank chip; marks an admin-pinned level. */
export function LevelBadge({ level }: { level?: CustomerLevel | null }) {
  if (!level?.slug) return <Badge tone="neutral">Unranked</Badge>;
  return (
    <Badge tone={LEVEL_TONES[level.slug] ?? 'info'}>
      {level.name ?? level.slug}
      {level.is_override && <span title="Set by an admin" aria-label="set by an admin">*</span>}
    </Badge>
  );
}

/** Enabled / Disabled chip for a payment permission. */
export function PermissionBadge({ enabled }: { enabled?: boolean }) {
  // A missing flag is the enabled default.
  const on = enabled !== false;
  return <Badge tone={on ? 'success' : 'danger'}>{on ? 'Enabled' : 'Disabled'}</Badge>;
}
