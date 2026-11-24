import { OutletListPage } from '@/components/stores/OutletListPage';

/** Grocery stores (dark stores have their own page). */
export function StoresPage() {
  return <OutletListPage kind="store" />;
}
