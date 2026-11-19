import { useState } from 'react';
import { useMutation } from '@tanstack/react-query';
import { Check, ExternalLink, Upload, X } from 'lucide-react';
import { kycDocumentsApi } from '@/repositories/admin';
import { kycReviewApi, partnerOnboardingApi } from '@/repositories/adminTools';
import type { KycReviewOwner, KycReviewStatus, KycUpload } from '@/repositories/adminTools';
import { Button } from '@/components/ui/button';
import { StatusBadge } from '@/components/ui/status';
import { Modal } from '@/components/ui/modal';
import { toast } from '@/components/ui/toast';
import { RejectModal } from '@/components/review/reject-modal';
import { KycDocumentPicker } from '@/components/people/onboard-partner-modal';
import { formatDateTime } from '@/lib/utils';

export interface KycDocumentRow {
  id?: number;
  type: string;
  filename?: string | null;
  status: string;
  rejection_reason?: string | null;
  reviewed_at?: string | null;
  expiry_date?: string | null;
}

const TYPE_LABELS: Record<string, string> = {
  license: 'Driving licence',
  insurance: 'Insurance',
  rc: 'Registration (RC)',
  registration: 'Registration (RC)',
  permit: 'Permit',
  fitness: 'Fitness',
  pollution: 'Pollution / PUC',
  aadhar: 'Aadhaar',
  profile_photo: 'Profile photo',
  gst: 'GST certificate',
  pan: 'PAN',
  fssai: 'FSSAI licence',
  bank_proof: 'Bank proof',
  bank: 'Bank proof',
  licence: 'Trade licence',
  address_proof: 'Address proof',
  logo: 'Logo',
  cover: 'Cover image',
  other: 'Other',
};

interface KycDocumentListProps {
  owner: KycReviewOwner;
  ownerId: number;
  documents: KycDocumentRow[];
  canReview: boolean;
  /** Called after a decision or upload so the parent can refetch. */
  onChanged: () => void;
  compact?: boolean;
}

/**
 * KYC documents of a driver, delivery partner or vendor with a per-document
 * approve / reject decision (reason required to reject). Drivers and partners
 * can also get extra documents uploaded by the admin.
 */
export function KycDocumentList({ owner, ownerId, documents, canReview, onChanged, compact }: KycDocumentListProps) {
  const [rejecting, setRejecting] = useState<number | null>(null);
  const [uploading, setUploading] = useState(false);
  const [uploads, setUploads] = useState<KycUpload[]>([]);

  // Drivers and vendors address documents by id; a partner's by list position.
  const keyOf = (doc: KycDocumentRow, index: number) => (owner === 'delivery_partner' ? index : (doc.id ?? index));

  const review = useMutation({
    mutationFn: ({ key, status, reason }: { key: number; status: KycReviewStatus; reason?: string }) =>
      kycReviewApi.review(owner, ownerId, key, status, reason),
    onSuccess: (_data, vars) => {
      toast(`Document ${vars.status}`);
      setRejecting(null);
      onChanged();
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Could not update the document', 'error'),
  });

  const upload = useMutation({
    mutationFn: () =>
      owner === 'driver'
        ? partnerOnboardingApi.uploadDriverDocuments(ownerId, uploads)
        : partnerOnboardingApi.uploadDeliveryPartnerDocuments(ownerId, uploads),
    onSuccess: () => {
      toast('Documents uploaded');
      setUploads([]);
      setUploading(false);
      onChanged();
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Upload failed', 'error'),
  });

  const counts = documents.reduce<Record<string, number>>((acc, d) => {
    const s = (d.status || 'pending').toLowerCase();
    acc[s] = (acc[s] ?? 0) + 1;
    return acc;
  }, {});

  return (
    <div>
      <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
        <p className="text-xs text-neutral-500">
          {documents.length === 0
            ? 'No documents uploaded.'
            : [`${counts.approved ?? 0} approved`, `${counts.pending ?? 0} pending`, `${counts.rejected ?? 0} rejected`].join(' · ')}
        </p>
        {canReview && owner !== 'vendor' && (
          <Button size="sm" variant="outline" onClick={() => setUploading(true)}>
            <Upload className="h-3.5 w-3.5" /> Upload documents
          </Button>
        )}
      </div>

      {documents.length > 0 && (
        <div className={compact ? 'space-y-2' : 'divide-y divide-ink-100 rounded-xl border border-ink-100'}>
          {documents.map((doc, i) => {
            const key = keyOf(doc, i);
            const status = (doc.status || 'pending').toLowerCase();
            return (
              <div key={`${doc.id ?? 'p'}-${i}`} className={compact ? 'flex flex-wrap items-center justify-between gap-2' : 'flex flex-wrap items-center justify-between gap-2 px-3 py-2'}>
                <div className="min-w-0">
                  <p className="truncate text-sm text-neutral-900">{TYPE_LABELS[doc.type] ?? doc.type.replace(/_/g, ' ')}</p>
                  <p className="truncate text-xs text-neutral-400">
                    {doc.filename ?? '—'}
                    {doc.reviewed_at ? ` · reviewed ${formatDateTime(doc.reviewed_at)}` : ''}
                  </p>
                  {status === 'rejected' && doc.rejection_reason && <p className="text-xs text-red-600">Reason: {doc.rejection_reason}</p>}
                </div>
                <div className="flex shrink-0 items-center gap-1.5">
                  <StatusBadge status={status} />
                  <Button
                    size="sm"
                    variant="outline"
                    onClick={() =>
                      void kycDocumentsApi
                        .open(owner, ownerId, key)
                        .catch((err: unknown) => toast(err instanceof Error ? err.message : 'Could not open the document.', 'error'))
                    }
                  >
                    View <ExternalLink className="h-3 w-3" />
                  </Button>
                  {canReview && status !== 'approved' && (
                    <Button
                      size="sm"
                      variant="success"
                      aria-label="Approve document"
                      disabled={review.isPending}
                      onClick={() => review.mutate({ key, status: 'approved' })}
                    >
                      <Check className="h-3.5 w-3.5" />
                    </Button>
                  )}
                  {canReview && status !== 'rejected' && (
                    <Button size="sm" variant="ghost" aria-label="Reject document" disabled={review.isPending} onClick={() => setRejecting(key)}>
                      <X className="h-3.5 w-3.5 text-red-500" />
                    </Button>
                  )}
                </div>
              </div>
            );
          })}
        </div>
      )}

      <RejectModal
        open={rejecting !== null}
        onOpenChange={(open) => {
          if (!open) setRejecting(null);
        }}
        subject={owner === 'vendor' ? 'vendor' : owner === 'driver' ? 'rider' : 'delivery partner'}
        noun="document"
        busy={review.isPending}
        onSubmit={(reason) => {
          if (rejecting !== null) review.mutate({ key: rejecting, status: 'rejected', reason });
        }}
      />

      <Modal open={uploading} onOpenChange={setUploading} title="Upload KYC documents" description="Admin uploads go to review as pending.">
        <div className="space-y-4">
          <KycDocumentPicker value={uploads} onChange={setUploads} />
          <div className="flex justify-end gap-2">
            <Button type="button" variant="outline" onClick={() => setUploading(false)}>
              Cancel
            </Button>
            <Button type="button" disabled={uploads.length === 0 || upload.isPending} onClick={() => upload.mutate()}>
              {upload.isPending ? 'Uploading…' : `Upload ${uploads.length || ''}`.trim()}
            </Button>
          </div>
        </div>
      </Modal>
    </div>
  );
}
