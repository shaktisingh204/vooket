import { useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { PageHeader } from '@/components/ui/page-header';
import { Select } from '@/components/ui/input';
import { ChangeRequestList } from '@/components/vendors/change-requests';
import { CHANGE_TYPE_LABELS, type VendorChangeStatus, type VendorChangeType } from '@/repositories/vendor-changes';

const STATUS_OPTIONS: Array<[VendorChangeStatus | 'all', string]> = [
  ['pending', 'Waiting for approval'],
  ['approved', 'Approved'],
  ['rejected', 'Rejected'],
  ['all', 'All requests'],
];

/**
 * Approval queue for vendor changes: new opening hours and changed payout
 * bank accounts. Nothing a vendor submits here applies until approved.
 */
export function VendorApprovalsPage() {
  const [params] = useSearchParams();
  const [status, setStatus] = useState<VendorChangeStatus | 'all'>('pending');
  const [type, setType] = useState<VendorChangeType | ''>(() =>
    params.get('type') === 'bank_details' || params.get('type') === 'opening_hours' ? (params.get('type') as VendorChangeType) : '',
  );

  return (
    <>
      <PageHeader
        title="Vendor approvals"
        description="Opening hours and bank account changes sent by vendors. Customers and payouts keep using the current details until you approve a change."
      />

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <Select aria-label="Filter by status" className="w-56" value={status} onChange={(e) => setStatus(e.target.value as VendorChangeStatus | 'all')}>
          {STATUS_OPTIONS.map(([value, label]) => (
            <option key={value} value={value}>
              {label}
            </option>
          ))}
        </Select>
        <Select aria-label="Filter by change" className="w-48" value={type} onChange={(e) => setType(e.target.value as VendorChangeType | '')}>
          <option value="">All changes</option>
          {(Object.keys(CHANGE_TYPE_LABELS) as VendorChangeType[]).map((t) => (
            <option key={t} value={t}>
              {CHANGE_TYPE_LABELS[t]}
            </option>
          ))}
        </Select>
      </div>

      <ChangeRequestList
        filters={{ status, type }}
        empty={status === 'pending' ? 'Nothing is waiting for approval.' : 'No requests match these filters.'}
      />
    </>
  );
}
