import { api } from '@/lib/api';

/** One uploaded KYC document. Files are private: there is no public URL, only the authenticated `download_path`. */
export interface UploadedKycDocument {
  key: number;
  type: string;
  filename: string | null;
  file_kind: 'image' | 'pdf' | 'file' | string;
  status: string;
  rejection_reason: string | null;
  uploaded_at: string | null;
  /** API path (relative to /api/v1) of the file, e.g. `/kyc-documents/driver/4/12`. */
  download_path: string;
}

export interface UploadedKycDocuments {
  application_status: string;
  documents: UploadedKycDocument[];
  missing_types: string[];
}

export const kycDocumentsApi = {
  list: (isDriver: boolean) => api<UploadedKycDocuments>(isDriver ? '/driver/documents' : '/delivery-partner/documents'),
  /** Ten-minute signed link to the file (a new tab cannot send the bearer token). */
  link: (downloadPath: string) => api<{ url: string; expires_at: string }>(`${downloadPath}/link`),
  /** Open a document in a new tab through a signed link. */
  open: async (downloadPath: string) => {
    // Open the tab synchronously so popup blockers allow it, then point it at the file.
    const tab = window.open('', '_blank');
    try {
      const { url } = await kycDocumentsApi.link(downloadPath);
      if (tab) {
        tab.opener = null;
        tab.location.href = url;
      } else {
        window.open(url, '_blank', 'noopener');
      }
    } catch (err) {
      tab?.close();
      throw err;
    }
  },
};
