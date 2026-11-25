import { Copy, Link2, MessageCircle, Share2, Tag } from 'lucide-react';
import { BottomSheet } from '@/shared/components/ui/bottom-sheet';
import { toast } from '@/shared/components/ui/toast';
import { formatCurrency } from '@/shared/utils/utils';
import type { Restaurant, RestaurantOffer } from '@/shared/types/catalog';

/**
 * Restaurant page sheets shared by the header: the "Offers (n)" list with
 * copyable codes and the "Invite friends" share sheet, plus the menu footer
 * with the standard disclaimers and the FSSAI licence.
 */

/** The public link a shared restaurant opens at. */
export function restaurantShareUrl(id: number | string): string {
  return `https://new.vooket.com/restaurant/${id}`;
}

/** The FSSAI licence number to print, or null to hide the line. */
export function restaurantFssai(r: Restaurant): string | null {
  const value = (r.fssai_license_number ?? '').replace(/\s+/g, '');
  return value.length > 0 ? value : null;
}

/** Best offer label, offer list and count from the restaurant payload. */
export function restaurantOffers(r: Restaurant): { best: string | null; list: RestaurantOffer[]; count: number } {
  const list = (r.offers ?? []).filter((o): o is RestaurantOffer => !!o && typeof o.title === 'string' && o.title.length > 0);
  const best = r.best_offer_label?.trim() || list[0]?.title || null;
  return { best, list, count: typeof r.offers_count === 'number' ? r.offers_count : list.length };
}

function offerText(o: RestaurantOffer): { headline: string; subtitle: string | null; terms: string | null } {
  const headline = o.headline?.trim() || o.title;
  const subtitle = o.subtitle?.trim() || (o.headline ? null : o.description?.trim() || null);
  let terms = o.terms?.trim() || null;
  if (!terms) {
    const min = Number(o.min_order_amount ?? 0);
    const parts = [min > 0 ? `On orders above ${formatCurrency(min)}` : null, o.valid_till_label ? `valid till ${o.valid_till_label}` : null].filter(Boolean);
    terms = parts.length > 0 ? parts.join(' · ') : null;
  }
  return { headline, subtitle, terms };
}

async function copyText(text: string): Promise<boolean> {
  try {
    if (navigator.clipboard?.writeText) {
      await navigator.clipboard.writeText(text);
      return true;
    }
  } catch {
    // Fall through to the legacy path.
  }
  try {
    const area = document.createElement('textarea');
    area.value = text;
    area.setAttribute('readonly', '');
    area.style.position = 'fixed';
    area.style.opacity = '0';
    document.body.appendChild(area);
    area.select();
    const ok = document.execCommand('copy');
    document.body.removeChild(area);
    return ok;
  } catch {
    return false;
  }
}

export function OffersSheet({ open, onOpenChange, offers }: { open: boolean; onOpenChange: (open: boolean) => void; offers: RestaurantOffer[] }) {
  const copy = async (code: string) => {
    if (await copyText(code)) toast(`Code ${code} copied`, 'success');
    else toast('Could not copy the code', 'error');
  };

  return (
    <BottomSheet open={open} onOpenChange={onOpenChange} title={`Offers (${offers.length})`}>
      <div className="space-y-3">
        {offers.map((o, i) => {
          const text = offerText(o);
          return (
            <div key={`${o.code ?? o.title}-${i}`} className="overflow-hidden rounded-2xl border border-dashed border-food-200 bg-food-50">
              <div className="flex gap-3 p-3.5">
                <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-white text-food-600">
                  <Tag className="h-4.5 w-4.5" />
                </span>
                <div className="min-w-0">
                  <p className="text-base font-bold text-neutral-900">{text.headline}</p>
                  {text.subtitle && <p className="mt-0.5 text-[13px] font-medium text-neutral-600">{text.subtitle}</p>}
                  {text.terms && <p className="mt-1 text-xs text-neutral-500">{text.terms}</p>}
                </div>
              </div>
              {o.code && (
                <div className="flex items-center justify-between gap-3 border-t border-food-100 px-3.5 py-3">
                  <span className="select-all rounded-lg border border-neutral-200 bg-white px-3 py-1.5 text-sm font-bold tracking-wide text-neutral-900">
                    {o.code}
                  </span>
                  <button
                    type="button"
                    onClick={() => void copy(o.code as string)}
                    aria-label={`Copy code ${o.code}`}
                    className="tap inline-flex items-center gap-1.5 rounded-xl bg-food-600 px-4 py-2.5 text-sm font-bold text-white hover:bg-food-700"
                  >
                    <Copy className="h-4 w-4" /> Copy code
                  </button>
                </div>
              )}
            </div>
          );
        })}
      </div>
      <p className="mt-4 text-center text-[13px] font-medium text-neutral-500">Apply a code in your cart under &ldquo;Apply a coupon&rdquo;.</p>
    </BottomSheet>
  );
}

export function InviteSheet({ restaurant: r, open, onOpenChange }: { restaurant: Restaurant; open: boolean; onOpenChange: (open: boolean) => void }) {
  const url = restaurantShareUrl(r.id);
  const message = `Check out ${r.name} on Vooket: ${url}`;
  const whatsappHref = `https://wa.me/?text=${encodeURIComponent(message)}`;
  const canShare = typeof navigator !== 'undefined' && typeof navigator.share === 'function';

  const copyLink = async () => {
    if (await copyText(url)) toast('Link copied', 'success');
    else toast('Could not copy the link', 'error');
  };

  const shareMore = async () => {
    try {
      await navigator.share({ title: r.name, text: `Check out ${r.name} on Vooket`, url });
    } catch {
      // Dismissed by the user.
    }
  };

  const row = 'tap flex w-full items-center gap-3.5 rounded-xl py-3 text-left hover:bg-neutral-50';
  const icon = 'flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-neutral-100';

  return (
    <BottomSheet open={open} onOpenChange={onOpenChange} title="Invite friends">
      <div className="mb-2 rounded-2xl bg-neutral-100 p-3.5">
        <p className="truncate text-[15px] font-bold text-neutral-900">{r.name}</p>
        <p className="mt-0.5 select-all truncate text-[13px] text-neutral-500">{url}</p>
      </div>
      <a href={whatsappHref} target="_blank" rel="noopener noreferrer" className={row} onClick={() => onOpenChange(false)}>
        <span className={icon}>
          <MessageCircle className="h-5 w-5 text-[#25a244]" />
        </span>
        <span>
          <span className="block text-base font-semibold text-neutral-900">WhatsApp</span>
          <span className="block text-[13px] text-neutral-500">Send to a friend or a group</span>
        </span>
      </a>
      <button type="button" onClick={() => void copyLink()} className={row}>
        <span className={icon}>
          <Link2 className="h-5 w-5 text-neutral-800" />
        </span>
        <span>
          <span className="block text-base font-semibold text-neutral-900">Copy link</span>
          <span className="block text-[13px] text-neutral-500">Paste it anywhere</span>
        </span>
      </button>
      {canShare && (
        <button type="button" onClick={() => void shareMore()} className={row}>
          <span className={icon}>
            <Share2 className="h-5 w-5 text-neutral-800" />
          </span>
          <span>
            <span className="block text-base font-semibold text-neutral-900">More options</span>
            <span className="block text-[13px] text-neutral-500">Share with any other app</span>
          </span>
        </button>
      )}
    </BottomSheet>
  );
}

const MENU_DISCLAIMERS = [
  'Menu items, nutritional information and prices are set directly by the restaurant.',
  'Nutritional information values are indicative, per serving, and may vary with ingredients, portion size and customisations.',
  'Additional taxes and charges, including platform fee, delivery and packaging charges, may apply on the cart.',
  'Packaging charges are decided and charged by the restaurant.',
];

/** End of the menu: standard disclaimers and the FSSAI licence (text wordmark, not the official logo). */
export function MenuFooter({ fssai }: { fssai: string | null }) {
  return (
    <div className="-mx-[var(--page-gutter)] mt-2 bg-neutral-50 px-[var(--page-gutter)] pb-6 pt-5">
      <ul className="list-disc space-y-2 pl-5 text-[13px] leading-relaxed text-neutral-600">
        {MENU_DISCLAIMERS.map((line) => (
          <li key={line}>{line}</li>
        ))}
      </ul>
      {fssai && (
        <div className="mt-4" aria-label={`FSSAI licence number ${fssai}`}>
          <p className="text-[22px] font-bold italic tracking-wide text-neutral-500">fssai</p>
          <p className="text-[13px] font-medium text-neutral-500">Lic. No. {fssai}</p>
        </div>
      )}
    </div>
  );
}
