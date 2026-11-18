import { Redirect } from 'expo-router';
import { isApproved, useAuthStore } from '@/store/auth';

export default function Index() {
  const token = useAuthStore((s) => s.token);
  const profile = useAuthStore((s) => s.profile);
  if (!token) return <Redirect href="/login" />;
  if (!isApproved(profile)) return <Redirect href="/status" />;
  return <Redirect href="/home" />;
}
