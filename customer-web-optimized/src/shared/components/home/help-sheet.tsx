import { useNavigate } from 'react-router-dom';
import { ChevronRight, Headset, Sparkles } from 'lucide-react';
import { BottomSheet } from '@/shared/components/ui/bottom-sheet';
import { useAuthStore } from '@/features/auth/store/authStore';

/**
 * The home header's Help entry: "Chat with AI assistant (instant)" opens the
 * assistant chat, "Talk to a human" opens support tickets (chat with our team).
 */
export function HelpSheet({
  open,
  onOpenChange,
  context = 'general',
}: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  context?: 'food' | 'grocery' | 'rides' | 'general';
}) {
  const navigate = useNavigate();
  const isAuthenticated = useAuthStore((s) => s.isAuthenticated);

  const go = (path: string) => {
    onOpenChange(false);
    // A guest signs in first and is then sent back to the help option they chose.
    navigate(isAuthenticated ? path : `/auth/login?redirect=${encodeURIComponent(path)}`);
  };

  return (
    <BottomSheet open={open} onOpenChange={onOpenChange} title="Help">
      <p className="mb-3 text-sm text-neutral-500">How would you like to get help?</p>
      <div className="flex flex-col gap-2.5">
        <button
          type="button"
          onClick={() => go(`/assistant?context=${context}`)}
          className="flex items-center gap-3 rounded-2xl border border-neutral-100 bg-white p-3.5 text-left transition-colors hover:bg-neutral-50"
        >
          <span className="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-brand-50 text-brand-600">
            <Sparkles className="h-5 w-5" />
          </span>
          <span className="min-w-0 flex-1">
            <span className="block text-[15px] font-extrabold text-ink-900">Chat with AI assistant (instant)</span>
            <span className="block text-xs text-neutral-500">Quick answers about orders, rides, refunds and more.</span>
          </span>
          <ChevronRight className="h-4 w-4 text-neutral-300" />
        </button>
        <button
          type="button"
          onClick={() => go('/support')}
          className="flex items-center gap-3 rounded-2xl border border-neutral-100 bg-white p-3.5 text-left transition-colors hover:bg-neutral-50"
        >
          <span className="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-food-50 text-food-600">
            <Headset className="h-5 w-5" />
          </span>
          <span className="min-w-0 flex-1">
            <span className="block text-[15px] font-extrabold text-ink-900">Talk to a human</span>
            <span className="block text-xs text-neutral-500">Raise a support ticket and chat with our team.</span>
          </span>
          <ChevronRight className="h-4 w-4 text-neutral-300" />
        </button>
      </div>
    </BottomSheet>
  );
}
