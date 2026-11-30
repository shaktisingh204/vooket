/**
 * Notification sounds picker (R4-6). Shows every lifecycle event the admin
 * uploaded clips for and lets the vendor pick which clip plays on that event.
 * The pick is saved per-device via SecureStore and read by the push handler
 * when the next notification lands.
 */
import React, { useEffect, useState } from 'react';
import { FlatList, Pressable, Text, View, Alert } from 'react-native';
import { Audio } from 'expo-av';
import { Ionicons } from '@expo/vector-icons';
import { Card, Empty, Loading, Screen, colors } from '@/components/ui';
import { listVoicePrompts, readPicks, savePick, type VoicePromptAudio } from '@/repositories/voicePrompts';

export default function VoicePromptsScreen() {
  const [loading, setLoading] = useState(true);
  const [audios, setAudios] = useState<VoicePromptAudio[]>([]);
  const [picks, setPicks] = useState<Record<string, number>>({});
  const [playingId, setPlayingId] = useState<number | null>(null);
  const [soundRef, setSoundRef] = useState<Audio.Sound | null>(null);

  useEffect(() => {
    let cancelled = false;
    (async () => {
      const [list, picked] = await Promise.all([listVoicePrompts('vendor'), readPicks()]);
      if (cancelled) return;
      setAudios(list);
      setPicks(picked);
      setLoading(false);
    })();
    return () => { cancelled = true; };
  }, []);

  useEffect(() => () => { soundRef?.unloadAsync().catch(() => {}); }, [soundRef]);

  const grouped = audios.reduce<Record<string, VoicePromptAudio[]>>((acc, a) => {
    (acc[a.event] = acc[a.event] || []).push(a);
    return acc;
  }, {});

  const preview = async (audio: VoicePromptAudio) => {
    try {
      if (soundRef) {
        await soundRef.unloadAsync();
      }
      const { sound } = await Audio.Sound.createAsync({ uri: audio.audio_url });
      setSoundRef(sound);
      setPlayingId(audio.id);
      await sound.playAsync();
      sound.setOnPlaybackStatusUpdate((s) => {
        if ('didJustFinish' in s && s.didJustFinish) setPlayingId(null);
      });
    } catch (err) {
      setPlayingId(null);
      Alert.alert('Could not play clip', String(err));
    }
  };

  const pick = async (event: string, audioId: number) => {
    await savePick(event, audioId);
    setPicks((p) => ({ ...p, [event]: audioId }));
  };

  if (loading) return <Loading />;

  const events = Object.keys(grouped);

  return (
    <Screen title="Notification sounds">
      {events.length === 0 ? (
        <Empty text="Admin has not uploaded any notification clips yet." />
      ) : (
        <FlatList
          data={events}
          keyExtractor={(e) => e}
          contentContainerStyle={{ padding: 16, gap: 12 }}
          renderItem={({ item: event }) => (
            <Card>
              <Text style={{ color: colors.text, fontSize: 15, fontWeight: '600', marginBottom: 8 }}>{event}</Text>
              {grouped[event].map((a) => {
                const selected = picks[event] === a.id;
                return (
                  <View
                    key={a.id}
                    style={{ flexDirection: 'row', alignItems: 'center', paddingVertical: 8, borderTopWidth: 1, borderTopColor: colors.border }}
                  >
                    <Pressable onPress={() => pick(event, a.id)} style={{ flex: 1, flexDirection: 'row', alignItems: 'center', gap: 8 }}>
                      <Ionicons
                        name={selected ? 'radio-button-on' : 'radio-button-off'}
                        size={22}
                        color={selected ? colors.primary : colors.muted}
                      />
                      <Text style={{ color: colors.text, fontSize: 14 }}>{a.label}</Text>
                    </Pressable>
                    <Pressable onPress={() => preview(a)} hitSlop={12}>
                      <Ionicons
                        name={playingId === a.id ? 'volume-high' : 'play-circle-outline'}
                        size={26}
                        color={colors.primary}
                      />
                    </Pressable>
                  </View>
                );
              })}
            </Card>
          )}
        />
      )}
    </Screen>
  );
}
