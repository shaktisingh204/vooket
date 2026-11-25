import { useQuery } from '@tanstack/react-query';
import { ScrollView, Text, View } from 'react-native';
import { Screen } from '@/shared/components/Screen';
import { AppHeader } from '@/shared/components/AppHeader';
import { Loader } from '@/shared/components/ui/primitives';
import { colors } from '@/shared/theme';
import { getCmsPage } from '@/features/profile/services/accountApi';
import { LEGAL_FALLBACK, type LegalSlug } from '@/features/profile/constants/legal';
import { themedStyles } from '@/shared/theme/adapt';

/** Strips HTML from CMS content so it renders as readable plain text. */
function toPlainText(content: string): string {
  return content
    .replace(/<\s*br\s*\/?>/gi, '\n')
    .replace(/<\/(p|div|h[1-6]|li)>/gi, '\n')
    .replace(/<li[^>]*>/gi, '• ')
    .replace(/<[^>]+>/g, '')
    .replace(/&nbsp;/g, ' ')
    .replace(/&amp;/g, '&')
    .replace(/&lt;/g, '<')
    .replace(/&gt;/g, '>')
    .replace(/&quot;/g, '"')
    .replace(/&#39;/g, "'")
    .replace(/\n{3,}/g, '\n\n')
    .trim();
}

/**
 * Terms / Privacy. Renders the backend CMS page when one is published and
 * falls back to the bundled placeholder copy otherwise.
 */
export function LegalScreen({ slug }: { slug: LegalSlug }) {
  const fallback = LEGAL_FALLBACK[slug];
  const page = useQuery({
    queryKey: ['cms-page', slug],
    queryFn: () => getCmsPage(slug),
    staleTime: 10 * 60 * 1000,
  });

  const title = page.data?.title || fallback.title;
  const body = page.data?.content ? toPlainText(page.data.content) : fallback.content;

  return (
    <Screen header={<AppHeader variant="dark" title={title} />} bottomNav={false} scroll={false}>
      <ScrollView contentContainerStyle={styles.content} showsVerticalScrollIndicator={false}>
        {page.isLoading ? (
          <Loader label="Loading…" />
        ) : (
          <View style={styles.card}>
            <Text style={styles.body} selectable>
              {body}
            </Text>
          </View>
        )}
      </ScrollView>
    </Screen>
  );
}

export function TermsScreen() {
  return <LegalScreen slug="terms" />;
}

export function PrivacyScreen() {
  return <LegalScreen slug="privacy" />;
}

const styles = themedStyles({
  content: { padding: 16, paddingBottom: 40 },
  card: {
    backgroundColor: '#fff',
    borderRadius: 20,
    borderWidth: 1,
    borderColor: colors.neutral[100],
    padding: 18,
  },
  body: { fontSize: 14, lineHeight: 22, color: colors.ink[800] },
});
