import { PageHeader } from '@/components/ui/page-header';
import { HoursEditor } from '@/components/operations/HoursEditor';
import { KycDocuments } from '@/components/operations/KycDocuments';
import { OrderAlertsInfoCard } from '@/components/operations/OrderAlertsInfoCard';
import { useAuthStore } from '@/store/authStore';

export function StoreSettingsPage() {
  const { profile } = useAuthStore();
  const isStaff = profile?.is_vendor_staff === true;

  return (
    <PageHeader title="Store hours & KYC" description="Weekly operating hours, verification documents, order ring and printing">
      <div className="space-y-6">
        <OrderAlertsInfoCard />
        <HoursEditor readOnly={isStaff} />
        {!isStaff && <KycDocuments />}
      </div>
    </PageHeader>
  );
}
