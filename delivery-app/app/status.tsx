import React, { useEffect, useRef, useState } from 'react';
import { ActivityIndicator, Alert, Image, Modal, Pressable, Text, View } from 'react-native';
import { useQuery } from '@tanstack/react-query';
import { router } from 'expo-router';
import * as DocumentPicker from 'expo-document-picker';
import * as ImagePicker from 'expo-image-picker';
import { authApi } from '@/api/auth';
import { errorMessage, type LocalFile } from '@/api/client';
import { driverApi } from '@/api/driver';
import { partnerApi } from '@/api/partner';
import type { UploadedDocument } from '@/api/types';
import { Badge, Button, Card, ErrorText, KV, Label, Loading, Muted, Row, Screen, Title, colors } from '@/components/ui';
import { documentLabel, fetchDocument, openDocumentExternally } from '@/lib/documents';
import { formatDate, titleCase } from '@/lib/format';
import { isApproved, useAuthStore } from '@/store/auth';

const DOC_TYPES = [
  { value: 'license', label: 'Driving licence' },
  { value: 'rc', label: 'Vehicle RC' },
  { value: 'insurance', label: 'Insurance' },
  { value: 'aadhar', label: 'Aadhaar' },
  { value: 'profile_photo', label: 'Profile photo' },
];

export default function ApplicationStatus() {
  const { role, profile, refreshProfile, logout } = useAuthStore();
  const [picked, setPicked] = useState<Record<string, LocalFile>>({});
  const [busy, setBusy] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);

  // No profile means it could not be loaded (offline boot), not "pending".
  const status = profile ? (profile.status ?? 'pending').toLowerCase() : 'unknown';

  // When the profile loads later (background retry) for an approved partner
  // who landed here only because it was missing, continue to Home.
  const wasUnknown = useRef(!profile);
  useEffect(() => {
    if (!profile) {
      wasUnknown.current = true;
      return;
    }
    if (wasUnknown.current && isApproved(profile)) router.replace('/home');
    wasUnknown.current = false;
  }, [profile]);
  const documentList = useQuery({
    queryKey: ['documents', role],
    enabled: !!role,
    queryFn: () => (role === 'driver' ? driverApi.documents() : partnerApi.documents()),
  });
  const docs = documentList.data?.documents ?? [];
  const missing = new Set(documentList.data?.missing_types ?? []);
  const [preview, setPreview] = useState<{ doc: UploadedDocument; uri: string | null } | null>(null);
  const [opening, setOpening] = useState<number | null>(null);

  const viewDocument = async (doc: UploadedDocument) => {
    setError(null);
    if (doc.file_kind === 'image') {
      setPreview({ doc, uri: null });
      try {
        const uri = await fetchDocument(doc);
        setPreview((p) => (p && p.doc.key === doc.key ? { doc, uri } : p));
      } catch (err) {
        setPreview(null);
        setError(errorMessage(err, 'Could not open the document'));
      }
      return;
    }
    setOpening(doc.key);
    try {
      await openDocumentExternally(doc);
    } catch (err) {
      setError(errorMessage(err, 'Could not open the document'));
    } finally {
      setOpening(null);
    }
  };

  const pickImage = async (type: string, camera: boolean) => {
    const perm = camera ? await ImagePicker.requestCameraPermissionsAsync() : await ImagePicker.requestMediaLibraryPermissionsAsync();
    if (!perm.granted) {
      Alert.alert('Permission needed', 'Allow access to attach your document.');
      return;
    }
    const res = camera
      ? await ImagePicker.launchCameraAsync({ quality: 0.7 })
      : await ImagePicker.launchImageLibraryAsync({ quality: 0.7, mediaTypes: ['images'] });
    const a = res.assets?.[0];
    if (!res.canceled && a) {
      setPicked((p) => ({ ...p, [type]: { uri: a.uri, name: a.fileName ?? `${type}.jpg`, type: a.mimeType ?? 'image/jpeg' } }));
    }
  };

  const pickPdf = async (type: string) => {
    const res = await DocumentPicker.getDocumentAsync({ type: ['application/pdf', 'image/*'], copyToCacheDirectory: true });
    const a = res.assets?.[0];
    if (!res.canceled && a) {
      setPicked((p) => ({ ...p, [type]: { uri: a.uri, name: a.name, type: a.mimeType ?? 'application/pdf' } }));
    }
  };

  const upload = async () => {
    const documents = Object.entries(picked).map(([type, file]) => ({ type, file }));
    if (!documents.length) return;
    setBusy('upload');
    setError(null);
    try {
      await (role === 'driver' ? driverApi.uploadDocuments(documents) : partnerApi.uploadDocuments(documents));
      setPicked({});
      void documentList.refetch();
      await refreshProfile();
      Alert.alert('Uploaded', 'Your documents were submitted for review.');
    } catch (err) {
      setError(errorMessage(err, 'Upload failed'));
    } finally {
      setBusy(null);
    }
  };

  const refresh = async () => {
    setBusy('refresh');
    try {
      void documentList.refetch();
      const p = await refreshProfile();
      if (isApproved(p)) router.replace('/home');
    } catch (err) {
      setError(errorMessage(err));
    } finally {
      setBusy(null);
    }
  };

  const reapply = async () => {
    setBusy('reapply');
    try {
      // Dual-role accounts: resubmit the profile for the role in use, not whichever the server finds first.
      await authApi.reapply(role ? { role } : {});
      await refreshProfile();
    } catch (err) {
      setError(errorMessage(err, 'Could not resubmit'));
    } finally {
      setBusy(null);
    }
  };

  return (
    <Screen refreshing={busy === 'refresh'} onRefresh={refresh}>
      <Title sub={role === 'driver' ? 'Ride driver application' : 'Delivery partner application'}>Application status</Title>
      <Card>
        <Row style={{ justifyContent: 'space-between' }}>
          <Label>Status</Label>
          <Badge text={titleCase(status)} tone={status === 'rejected' ? 'danger' : isApproved(profile) ? 'ok' : 'warn'} />
        </Row>
        {status === 'unknown' ? <Muted>Could not load your application status. Check your connection and tap Check status.</Muted> : null}
        {status === 'pending' ? <Muted>We are reviewing your profile. Upload your documents to speed this up.</Muted> : null}
        {profile?.rejection_reason ? <KV k="Reason" v={profile.rejection_reason} /> : null}
        {status === 'rejected' ? <Button title="Resubmit application" loading={busy === 'reapply'} onPress={reapply} /> : null}
        {isApproved(profile) ? <Button title="Go to dashboard" onPress={() => router.replace('/home')} /> : null}
      </Card>

      <Card>
        <Label>Your documents</Label>
        {documentList.isLoading ? <Loading /> : null}
        <ErrorText>{documentList.error ? errorMessage(documentList.error, 'Could not load your documents') : null}</ErrorText>
        {!documentList.isLoading && !documentList.error && !docs.length ? <Muted>No documents uploaded yet.</Muted> : null}
        {docs.map((d) => (
          <View key={`${d.type}-${d.key}`} style={{ paddingVertical: 10, borderTopWidth: 1, borderTopColor: colors.border }}>
            <Row style={{ justifyContent: 'space-between' }}>
              <Text style={{ fontSize: 15, fontWeight: '700', color: colors.ink, flex: 1 }}>{documentLabel(d.type)}</Text>
              <Badge text={statusLabel(d.status)} tone={statusTone(d.status)} />
            </Row>
            <Muted>
              {d.filename ?? (d.file_kind === 'pdf' ? 'PDF document' : 'Image')}
              {d.uploaded_at ? ` · uploaded ${formatDate(d.uploaded_at)}` : ''}
            </Muted>
            {d.status === 'rejected' ? (
              <Text style={{ color: colors.danger, marginTop: 4 }}>
                {d.rejection_reason ? `Rejected: ${d.rejection_reason}` : 'Rejected.'} Upload a new copy below.
              </Text>
            ) : null}
            <Button
              title={d.file_kind === 'image' ? 'View' : 'Open'}
              variant="ghost"
              loading={opening === d.key}
              onPress={() => void viewDocument(d)}
              style={{ minHeight: 36, alignSelf: 'flex-start', paddingHorizontal: 20 }}
            />
          </View>
        ))}
        {docs.length && missing.size ? (
          <Muted style={{ marginTop: 8 }}>Not uploaded yet: {[...missing].map(documentLabel).join(', ')}</Muted>
        ) : null}
      </Card>

      {DOC_TYPES.map((t) => (
        <Card key={t.value}>
          <Row style={{ justifyContent: 'space-between' }}>
            <Label>{t.label}</Label>
            {picked[t.value] ? <Badge text="Attached" tone="ok" /> : missing.has(t.value) && docs.length ? <Badge text="Missing" tone="warn" /> : null}
          </Row>
          <Row>
            <Button title="Camera" variant="ghost" style={{ flex: 1 }} onPress={() => pickImage(t.value, true)} />
            <Button title="Gallery" variant="ghost" style={{ flex: 1 }} onPress={() => pickImage(t.value, false)} />
            <Button title="File" variant="ghost" style={{ flex: 1 }} onPress={() => pickPdf(t.value)} />
          </Row>
        </Card>
      ))}
      <ErrorText>{error}</ErrorText>
      <Button title={`Upload ${Object.keys(picked).length || ''} document(s)`} disabled={!Object.keys(picked).length} loading={busy === 'upload'} onPress={upload} />
      <View style={{ height: 8 }} />
      <Button title="Check status" variant="secondary" loading={busy === 'refresh'} onPress={refresh} />
      <Button
        title="Log out"
        variant="ghost"
        onPress={async () => {
          await logout();
          router.replace('/login');
        }}
      />

      <Modal visible={!!preview} transparent animationType="fade" onRequestClose={() => setPreview(null)}>
        <Pressable
          accessibilityRole="button"
          accessibilityLabel="Close preview"
          onPress={() => setPreview(null)}
          style={{ flex: 1, backgroundColor: 'rgba(0,0,0,0.85)', alignItems: 'center', justifyContent: 'center', padding: 16 }}
        >
          {preview?.uri ? (
            <Image source={{ uri: preview.uri }} resizeMode="contain" style={{ width: '100%', height: '80%' }} />
          ) : (
            <ActivityIndicator color="#fff" size="large" />
          )}
          <Text style={{ color: '#fff', marginTop: 12, fontWeight: '700' }}>
            {preview ? `${documentLabel(preview.doc.type)} · ${statusLabel(preview.doc.status)}` : ''}
          </Text>
          <Text style={{ color: '#ddd', marginTop: 4 }}>Tap anywhere to close</Text>
        </Pressable>
      </Modal>
    </Screen>
  );
}

function statusLabel(status: string): string {
  if (status === 'pending') return 'Under review';
  return titleCase(status);
}

function statusTone(status: string): 'ok' | 'warn' | 'danger' | 'neutral' {
  if (status === 'approved' || status === 'verified') return 'ok';
  if (status === 'rejected' || status === 'expired') return 'danger';
  if (status === 'pending') return 'warn';
  return 'neutral';
}
