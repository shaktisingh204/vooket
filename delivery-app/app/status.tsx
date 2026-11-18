import React, { useEffect, useRef, useState } from 'react';
import { Alert, View } from 'react-native';
import { router } from 'expo-router';
import * as DocumentPicker from 'expo-document-picker';
import * as ImagePicker from 'expo-image-picker';
import { authApi } from '@/api/auth';
import { errorMessage, type LocalFile } from '@/api/client';
import { driverApi } from '@/api/driver';
import { partnerApi } from '@/api/partner';
import type { DeliveryPartner } from '@/api/types';
import { Badge, Button, Card, ErrorText, KV, Label, Muted, Row, Screen, Title } from '@/components/ui';
import { titleCase } from '@/lib/format';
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
  const docs = (profile as DeliveryPartner | null)?.documents ?? [];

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
        <Label>Documents</Label>
        {docs.length ? docs.map((d, i) => <KV key={`${d.type}-${i}`} k={titleCase(d.type)} v={titleCase(d.status)} />) : <Muted>No documents uploaded yet.</Muted>}
      </Card>

      {DOC_TYPES.map((t) => (
        <Card key={t.value}>
          <Row style={{ justifyContent: 'space-between' }}>
            <Label>{t.label}</Label>
            {picked[t.value] ? <Badge text="Attached" tone="ok" /> : null}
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
    </Screen>
  );
}
