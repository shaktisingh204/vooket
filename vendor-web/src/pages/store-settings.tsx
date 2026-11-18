import { PageHeader } from '@/components/ui/page-header';
import { HoursEditor } from '@/components/operations/HoursEditor';
import { KycDocuments } from '@/components/operations/KycDocuments';
import { useAuthStore } from '@/store/authStore';

export function StoreSettingsPage() {
  const { profile } = useAuthStore();
  const isStaff = profile?.is_vendor_staff === true;

  return (
    <PageHeader title="Store hours & KYC" description="Weekly operating hours and verification documents">
      <div className="space-y-6">
        <HoursEditor readOnly={isStaff} />
        {!isStaff && <KycDocuments />}
      </div>
    </PageHeader>
  );
}
