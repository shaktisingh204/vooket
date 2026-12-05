import { useState } from 'react';
import { Link, NavLink, Outlet, useNavigate } from 'react-router-dom';
import {
  LayoutDashboard,
  ReceiptText,
  Route,
  UtensilsCrossed,
  ShoppingBag,
  Package,
  FolderTree,
  Users,
  CarTaxiFront,
  Bike,
  ToggleLeft,
  Ticket,
  Share2,
  Megaphone,
  ShieldCheck,
  Settings,
  CircleDollarSign,
  Landmark,
  PlugZap,
  RadioTower,
  MapPinned,
  Vote,
  Truck,
  LogOut,
  ChevronDown,
  Warehouse,
  Percent,
  Menu,
  X,
  Car,
  CreditCard,
  Undo2,
  Siren,
  ScrollText,
  ClipboardList,
  ClipboardCheck,
  UserCog,
  ChartNoAxesCombined,
  ChartColumn,
  Scale,
  Gavel,
  SlidersHorizontal,
  BadgeCheck,
  Crown,
  BellRing,
  Mic,
  Boxes,
  Rocket,
  Megaphone as MegaphoneIcon,
  Gift,
  CalendarClock,
  Soup,
  Languages,
  PhoneCall,
  Star,
} from 'lucide-react';
import { useRealtimeState } from '@/lib/realtime';
import { useAuthStore } from '@/store/authStore';
import { canOpenRoute } from '@/lib/permissions';
import { Button } from '@/components/ui/button';
import { OrderSoundWatcher } from '@/components/live/OrderSoundWatcher';
import { StaffHeartbeat } from '@/components/staff/staff-heartbeat';
import { cn } from '@/lib/utils';

const navSections = [
  {
    label: 'Operations',
    items: [
      { to: '/', label: 'Dashboard', icon: LayoutDashboard, end: true },
      { to: '/orders', label: 'Orders', icon: ReceiptText },
      { to: '/live-map', label: 'Live map', icon: MapPinned },
      { to: '/rides', label: 'Rides', icon: Car },
      { to: '/sos-incidents', label: 'SOS incidents', icon: Siren },
      { to: '/support-tickets', label: 'Support', icon: ReceiptText },
      { to: '/dispatch-logs', label: 'Dispatch logs', icon: Route },
      { to: '/zones', label: 'Service zones', icon: MapPinned },
      { to: '/area-requests', label: 'Area requests', icon: Vote },
      { to: '/zone-delivery-configurations', label: 'Zone delivery configuration', icon: Truck },
    ],
  },
  {
    label: 'Round 4 features',
    items: [
      { to: '/round4/push', label: 'Push test', icon: BellRing },
      { to: '/round4/voice', label: 'Voice prompts', icon: Mic },
      { to: '/round4/merch', label: 'Vooket Tape merch', icon: Boxes },
      { to: '/round4/subscriptions', label: 'Vendor subscriptions', icon: Rocket },
      { to: '/round4/ads', label: 'Vendor ad campaigns', icon: MegaphoneIcon },
      { to: '/round4/incentives', label: 'Partner incentives', icon: Gift },
      { to: '/round4/shifts', label: 'Partner shift slots', icon: CalendarClock },
      { to: '/round4/dishes', label: 'Canonical dishes', icon: Soup },
      { to: '/round4/translations', label: 'Translations', icon: Languages },
      { to: '/round4/calls', label: 'Masked IVR calls', icon: PhoneCall },
    ],
  },
  {
    // Vendor management lives here: every store row links to its vendor.
    label: 'Stores',
    items: [
      { to: '/restaurants', label: 'Restaurants', icon: UtensilsCrossed },
      { to: '/stores', label: 'Grocery stores', icon: ShoppingBag },
      { to: '/dark-stores', label: 'Dark stores', icon: Warehouse },
      { to: '/categories', label: 'Categories', icon: FolderTree },
      { to: '/products', label: 'Products', icon: Package },
    ],
  },
  {
    label: 'Ride',
    items: [
      { to: '/fare-rules', label: 'Fare rules', icon: CircleDollarSign },
    ],
  },
  {
    label: 'People',
    items: [
      { to: '/users', label: 'Customers', icon: Users },
      { to: '/riders', label: 'Riders', icon: CarTaxiFront },
      { to: '/delivery-partners', label: 'Delivery partners', icon: Bike },
      { to: '/vendor-approvals', label: 'Vendor approvals', icon: BadgeCheck },
      { to: '/ranks', label: 'Ranks', icon: Crown },
    ],
  },
  {
    label: 'Finance',
    items: [
      { to: '/reports', label: 'Reports', icon: ChartColumn },
      { to: '/payouts', label: 'Payouts', icon: CircleDollarSign },
      { to: '/settlements', label: 'Settlements', icon: Landmark },
      { to: '/tax-rules', label: 'Tax rules', icon: Percent },
      { to: '/commission-rules', label: 'Commission rules', icon: Scale },
      { to: '/pricing-markup', label: 'Vendor pricing & markup', icon: Percent },
      { to: '/vendor-penalties', label: 'Vendor penalties', icon: Gavel },
      { to: '/vendor-penalty-rules', label: 'Penalty rules', icon: SlidersHorizontal },
      { to: '/partner-penalties', label: 'Partner penalties', icon: Gavel },
      { to: '/partner-penalty-reasons', label: 'Partner penalty reasons', icon: SlidersHorizontal },
      { to: '/payments', label: 'Payments', icon: CreditCard },
      { to: '/refunds', label: 'Refunds', icon: Undo2 },
    ],
  },
  {
    label: 'Customer engagement',
    items: [
      { to: '/customer-reviews', label: 'Customer reviews', icon: Star },
    ],
  },
  {
    label: 'Growth',
    items: [
      { to: '/coupons', label: 'Coupons', icon: Ticket },
      { to: '/referrals', label: 'Restaurant referrals', icon: Share2 },
      { to: '/partner-referrals', label: 'Partner referrals', icon: Share2 },
      { to: '/customer-referrals', label: 'Customer Refer & Earn', icon: Share2 },
      { to: '/banners', label: 'Banners', icon: Megaphone },
      { to: '/feature-flags', label: 'Feature flags', icon: ToggleLeft },
    ],
  },
  {
    label: 'Access',
    items: [
      { to: '/roles', label: 'Roles & permissions', icon: ShieldCheck },
      { to: '/settings', label: 'Settings', icon: Settings },
    ],
  },
  {
    label: 'Staff',
    items: [
      { to: '/my-tasks', label: 'My tasks', icon: ClipboardCheck },
      { to: '/staff', label: 'Staff activity', icon: UserCog },
      { to: '/staff-tasks', label: 'Staff tasks', icon: ClipboardList },
      { to: '/staff-reports', label: 'Staff reports', icon: ChartNoAxesCombined },
    ],
  },
  {
    label: 'System',
    items: [
      { to: '/integrations', label: 'Integrations', icon: PlugZap },
      { to: '/webhooks', label: 'Webhooks', icon: RadioTower },
      { to: '/audit-logs', label: 'Audit logs', icon: ScrollText },
    ],
  },
];

function NavItems({ onNavigate }: { onNavigate?: () => void }) {
  const profile = useAuthStore((s) => s.profile);
  // Hide screens the signed-in admin has no `<module>.view` permission for.
  const visibleSections = navSections
    .map((section) => ({ ...section, items: section.items.filter((item) => canOpenRoute(profile, item.to)) }))
    .filter((section) => section.items.length > 0);

  return (
    <nav className="flex-1 space-y-6 overflow-y-auto py-5">
      {visibleSections.map((section) => (
        <div key={section.label}>
          <p className="px-4 pb-2 text-[11px] font-semibold uppercase tracking-wider text-neutral-400">
            {section.label}
          </p>
          <div className="space-y-1 px-3">
            {section.items.map((item) => (
              <NavLink
                key={item.to}
                to={item.to}
                end={item.end}
                onClick={onNavigate}
                className={({ isActive }) =>
                  cn(
                    'flex items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-medium transition-colors',
                    isActive
                      ? 'bg-brand-600/10 text-brand-700'
                      : 'text-neutral-600 hover:bg-white/5 hover:text-neutral-900'
                  )
                }
              >
                <item.icon className="h-4.5 w-4.5" />
                {item.label}
              </NavLink>
            ))}
          </div>
        </div>
      ))}
    </nav>
  );
}

function UserMenu() {
  const { profile, logout } = useAuthStore();
  const navigate = useNavigate();
  const [open, setOpen] = useState(false);

  const handleLogout = async () => {
    setOpen(false);
    await logout();
    navigate('/login', { replace: true });
  };

  return (
    <div className="relative">
      <button
        onClick={() => setOpen((v) => !v)}
        className="flex w-full items-center gap-3 rounded-xl px-3 py-2.5 transition-colors hover:bg-white/5"
      >
        <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-brand-600 text-sm font-bold text-white">
          {profile?.name?.charAt(0) ?? 'A'}
        </div>
        <div className="min-w-0 flex-1 text-left">
          <p className="truncate text-sm font-semibold text-neutral-800">{profile?.name ?? 'Admin'}</p>
          <p className="truncate text-xs text-neutral-400">{profile?.email ?? ''}</p>
        </div>
        <ChevronDown className={cn('h-4 w-4 text-neutral-400 transition-transform', open && 'rotate-180')} />
      </button>

      {open && (
        <>
          <div className="fixed inset-0 z-[40]" onClick={() => setOpen(false)} />
          <div className="absolute bottom-full left-0 z-[41] mb-2 w-full rounded-xl border border-ink-100 bg-white p-1.5 shadow-card">
            <Button variant="ghost" size="sm" className="w-full justify-start text-red-600" onClick={handleLogout}>
              <LogOut className="h-4 w-4" /> Sign out
            </Button>
          </div>
        </>
      )}
    </div>
  );
}

function RealtimeIndicator() {
  const realtime = useRealtimeState();
  const label =
    realtime === 'connected' ? 'Live' : realtime === 'connecting' ? 'Connecting…' : 'Polling (realtime off)';
  const dot =
    realtime === 'connected' ? 'bg-emerald-500' : realtime === 'connecting' ? 'bg-amber-400' : 'bg-neutral-300';
  return (
    <div className="ml-auto hidden items-center gap-2 text-xs text-neutral-400 sm:flex" title={`Realtime: ${realtime}`}>
      <span className={cn('h-2 w-2 rounded-full', dot)} />
      {label}
    </div>
  );
}

export function Shell() {
  const { profile } = useAuthStore();
  const [mobileOpen, setMobileOpen] = useState(false);

  return (
    <div className="flex min-h-dvh bg-ink-50">
      {/* Plays /sounds/notification.mp3 when a new order arrives on the admin stream. */}
      <OrderSoundWatcher identity={profile?.id ? `a:${profile.id}` : ''} />
      {/* Presence heartbeat: current section and active time for Staff activity (off in unit tests, which assert exact API calls). */}
      <StaffHeartbeat enabled={Boolean(profile?.id) && import.meta.env.MODE !== 'test'} />
      {/* Desktop sidebar */}
      <aside className="fixed inset-y-0 left-0 z-30 hidden w-60 flex-col border-r border-ink-100 bg-white lg:flex">
        <div className="flex items-center gap-3 border-b border-ink-100 px-5 py-4">
          <div className="flex h-9 w-9 items-center justify-center rounded-xl bg-brand-600 text-white">
            <ShieldCheck className="h-5 w-5" />
          </div>
          <div>
            <p className="text-sm font-bold text-neutral-900">Vooket Admin</p>
            <p className="text-xs text-neutral-400">Control panel</p>
          </div>
        </div>
        <NavItems />
        <div className="border-t border-ink-100 p-2">
          <UserMenu />
        </div>
      </aside>

      {/* Mobile sidebar */}
      {mobileOpen && (
        <div className="fixed inset-0 z-40 lg:hidden">
          <div className="absolute inset-0 bg-black/40" onClick={() => setMobileOpen(false)} />
          <aside className="absolute inset-y-0 left-0 flex w-72 flex-col bg-white">
            <div className="flex items-center justify-between border-b border-ink-100 px-5 py-4">
              <div className="flex items-center gap-3">
                <div className="flex h-9 w-9 items-center justify-center rounded-xl bg-brand-600 text-white">
                  <ShieldCheck className="h-5 w-5" />
                </div>
                <p className="text-sm font-bold text-neutral-900">Vooket Admin</p>
              </div>
              <button onClick={() => setMobileOpen(false)} className="text-neutral-500">
                <X className="h-5 w-5" />
              </button>
            </div>
            <NavItems onNavigate={() => setMobileOpen(false)} />
            <div className="border-t border-ink-100 p-2">
              <UserMenu />
            </div>
          </aside>
        </div>
      )}

      {/* Main content */}
      <div className="flex min-w-0 flex-1 flex-col lg:pl-60">
        <header className="sticky top-0 z-20 flex h-16 items-center gap-3 border-b border-ink-100 bg-white/80 px-4 backdrop-blur sm:px-6">
          <button
            className="rounded-lg p-2 text-neutral-600 hover:bg-ink-50 lg:hidden"
            onClick={() => setMobileOpen(true)}
          >
            <Menu className="h-5 w-5" />
          </button>
          <Link to="/" className="flex items-center gap-2 text-sm font-bold text-neutral-900 lg:hidden">
            <span className="flex h-8 w-8 items-center justify-center rounded-lg bg-brand-600 text-white">
              <ShieldCheck className="h-4 w-4" />
            </span>
            Vooket Admin
          </Link>
          <RealtimeIndicator />
        </header>
        <main className="mx-auto w-full max-w-7xl flex-1 px-4 py-6 sm:px-6">
          <Outlet />
        </main>
      </div>
    </div>
  );
}