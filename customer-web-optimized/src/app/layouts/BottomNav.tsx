import { useEffect, useRef } from 'react';
import { ServiceModuleSwitcher } from '@/shared/components/service/service-module-switcher';
import { HomeDock } from '@/shared/components/home/home-dock';
import { prefetchModule } from '@/app/routes/prefetch';

/**
 * The bar fixed to the bottom of every screen: the Food / Grocery / Rides
 * module switcher.
 *
 * This slot used to hold the five-item page nav (Home / Orders / Rides /
 * Wallet / You). The app is organised by module, so what belongs at the bottom
 * is the control that moves between modules — the page links now live in the
 * header's account menu and on the Profile page.
 *
 * The dock is a full-width frosted-glass band (white + backdrop-blur) rather
 * than the solid black plate it was, and the switcher stretches the whole
 * width of the viewport inside an 8px inset — no centred max-width pill with
 * black showing around it. Unlike the old nav it is not `md:hidden`: the
 * header no longer renders a second switcher, so this is the only one on any
 * viewport. Its height is pinned to `--bottom-dock-h`, which `AppShell` and
 * every fixed action bar below use to keep flush with its top edge.
 */
export function BottomNav({
  service,
  onHeightChange,
}: {
  /** The home this dock sits on (decides the cart pill and live order card). */
  service: 'food' | 'grocery' | 'rides';
  /** Reports the full dock height (live order card + cart pill + switcher). */
  onHeightChange?: (height: number) => void;
}) {
  const ref = useRef<HTMLDivElement>(null);

  useEffect(() => {
    const el = ref.current;
    if (!el || !onHeightChange || typeof ResizeObserver === 'undefined') return;
    const observer = new ResizeObserver(() => onHeightChange(el.getBoundingClientRect().height));
    observer.observe(el);
    return () => observer.disconnect();
  }, [onHeightChange]);

  return (
    <div ref={ref} className="pointer-events-none fixed inset-x-0 bottom-0 z-40 flex flex-col">
      {/* Live order card + "View cart" pill float above the switcher. */}
      <div className="pointer-events-auto">
        <HomeDock service={service} />
      </div>
      <nav
        aria-label="Services"
        className="pointer-events-auto min-h-[5.125rem] border-t border-ink-100/80 bg-white/60 pb-safe backdrop-blur-2xl"
      >
        <div className="w-full p-2">
          <ServiceModuleSwitcher onModuleIntent={prefetchModule} />
        </div>
      </nav>
    </div>
  );
}
