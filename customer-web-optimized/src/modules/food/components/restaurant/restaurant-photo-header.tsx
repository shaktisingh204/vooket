import { useEffect, useRef, useState } from 'react';
import { Image } from '@/shared/components/ui/image';
import { cn } from '@/shared/utils/utils';

/** How long each photo stays before the header slides on (the app's HERO_AUTOPLAY_MS). */
export const PHOTO_HEADER_AUTOPLAY_MS = 3500;

export interface RestaurantPhotoItem {
  url: string;
  caption?: string | null;
  product_id?: number | null;
}

/**
 * The header photos: the server's `photos` list (cover first, then the most
 * ordered dish photos), falling back to the cover image for older payloads.
 * Captions come from `photo_items` (the dish name under each photo).
 */
export function restaurantHeaderPhotos(r: {
  photos?: unknown;
  photo_items?: unknown;
  cover_image?: string | null;
}): { url: string; caption: string | null }[] {
  const captions = new Map<string, string>();
  if (Array.isArray(r.photo_items)) {
    for (const item of r.photo_items as RestaurantPhotoItem[]) {
      if (item && typeof item.url === 'string' && typeof item.caption === 'string' && item.caption.trim()) {
        captions.set(item.url, item.caption.trim());
      }
    }
  }
  const urls = Array.isArray(r.photos)
    ? (r.photos as unknown[]).filter((p): p is string => typeof p === 'string' && p.trim().length > 0)
    : [];
  const unique = Array.from(new Set(urls));
  if (unique.length === 0 && r.cover_image) unique.push(r.cover_image);
  return unique.map((url) => ({ url, caption: captions.get(url) ?? null }));
}

function prefersReducedMotion(): boolean {
  try {
    return typeof window !== 'undefined' && !!window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
  } catch {
    return false;
  }
}

/**
 * Auto-sliding photo header for the restaurant page, matching the customer
 * app's HeroCarousel: a scroll-snap rail that moves to the next photo every
 * few seconds, dots for the position, and a pause while the customer's
 * pointer or finger is on it (resuming a full interval after release). With
 * "reduce motion" switched on it never moves by itself.
 */
export function RestaurantPhotoHeader({
  photos,
  name,
  className,
}: {
  photos: { url: string; caption: string | null }[];
  name: string;
  className?: string;
}) {
  const railRef = useRef<HTMLDivElement>(null);
  const indexRef = useRef(0);
  const holdingRef = useRef(false);
  const lastTouchRef = useRef(0);
  const [index, setIndex] = useState(0);
  const count = photos.length;

  useEffect(() => {
    indexRef.current = 0;
    setIndex(0);
    railRef.current?.scrollTo({ left: 0 });
  }, [count]);

  useEffect(() => {
    if (count < 2 || prefersReducedMotion()) return;
    const id = window.setInterval(() => {
      const rail = railRef.current;
      if (!rail || holdingRef.current || document.hidden) return;
      if (Date.now() - lastTouchRef.current < PHOTO_HEADER_AUTOPLAY_MS) return;
      const next = (indexRef.current + 1) % count;
      indexRef.current = next;
      setIndex(next);
      rail.scrollTo({ left: next * rail.clientWidth, behavior: 'smooth' });
    }, PHOTO_HEADER_AUTOPLAY_MS);
    return () => window.clearInterval(id);
  }, [count]);

  if (count === 0) return null;

  const hold = () => {
    holdingRef.current = true;
    lastTouchRef.current = Date.now();
  };
  const release = () => {
    holdingRef.current = false;
    lastTouchRef.current = Date.now();
  };
  const onScroll = () => {
    const rail = railRef.current;
    if (!rail || rail.clientWidth <= 0) return;
    const i = Math.min(Math.max(0, Math.round(rail.scrollLeft / rail.clientWidth)), count - 1);
    if (i !== indexRef.current) {
      indexRef.current = i;
      setIndex(i);
    }
  };
  const goTo = (i: number) => {
    const rail = railRef.current;
    if (!rail) return;
    lastTouchRef.current = Date.now();
    indexRef.current = i;
    setIndex(i);
    rail.scrollTo({ left: i * rail.clientWidth, behavior: prefersReducedMotion() ? 'auto' : 'smooth' });
  };
  const caption = photos[index]?.caption ?? null;

  return (
    <div
      className={cn('relative h-56 w-full overflow-hidden bg-neutral-100 sm:h-72', className)}
      data-testid="restaurant-photo-header"
      aria-roledescription="carousel"
      aria-label={`${name} photos`}
      onPointerEnter={hold}
      onPointerLeave={release}
      onPointerDown={hold}
      onPointerUp={release}
      onTouchStart={hold}
      onTouchEnd={release}
      onTouchCancel={release}
      onFocus={hold}
      onBlur={release}
    >
      <div
        ref={railRef}
        onScroll={onScroll}
        className="flex h-full w-full snap-x snap-mandatory overflow-x-auto overscroll-x-contain [scrollbar-width:none] [&::-webkit-scrollbar]:hidden"
      >
        {photos.map((photo, i) => (
          <div
            key={`${photo.url}-${i}`}
            className="h-full w-full shrink-0 snap-center"
            aria-roledescription="slide"
            aria-label={`${i + 1} of ${count}`}
            aria-hidden={i !== index}
          >
            <Image
              src={photo.url}
              alt={photo.caption ?? (i === 0 ? name : '')}
              eager={i === 0}
              className="h-full w-full object-cover"
              draggable={false}
            />
          </div>
        ))}
      </div>
      <div aria-hidden className="pointer-events-none absolute inset-x-0 bottom-0 h-20 bg-gradient-to-t from-black/55 to-transparent" />
      <div className="pointer-events-none absolute inset-x-0 bottom-0 flex items-end justify-between gap-3 px-[var(--page-gutter)] pb-3">
        <p className="min-w-0 truncate text-sm font-semibold text-white/95">{caption ?? ''}</p>
        {count > 1 && (
          <div className="pointer-events-auto flex shrink-0 items-center gap-1.5" aria-label={`Photo ${index + 1} of ${count}`}>
            {photos.map((photo, i) => (
              <button
                key={`${photo.url}-dot-${i}`}
                type="button"
                onClick={() => goTo(i)}
                aria-label={`Show photo ${i + 1}`}
                aria-current={i === index}
                className={cn(
                  'h-1.5 rounded-full transition-all',
                  i === index ? 'w-4 bg-white' : 'w-1.5 bg-white/55 hover:bg-white/80'
                )}
              />
            ))}
          </div>
        )}
      </div>
    </div>
  );
}
