import { useEffect, useRef, useState, type FormEvent } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { useMutation } from '@tanstack/react-query';
import { Headset, SendHorizontal, Sparkles } from 'lucide-react';
import { askAssistant } from '@/shared/services/homeExtras';
import { cn } from '@/shared/utils/utils';

interface ChatMessage {
  id: number;
  role: 'user' | 'assistant';
  text: string;
  error?: boolean;
}

const PROMPTS: Record<'food' | 'grocery' | 'rides' | 'general', string[]> = {
  food: ['Where is my order?', 'Suggest something spicy for dinner', 'What did I order last time?'],
  grocery: ['What am I running low on?', 'Ingredients for paneer butter masala', 'Where is my order?'],
  rides: ['Book a ride to my saved places', 'How is the fare calculated?', 'I left something in the cab'],
  general: ['Where is my order?', 'How do refunds work?', 'Suggest a quick dinner'],
};

let seq = 0;

/**
 * The AI assistant chat (instant answers). A human is always one tap away
 * through the support requests link at the top.
 */
export function AssistantPage() {
  const [params] = useSearchParams();
  const raw = params.get('context');
  const context = raw === 'food' || raw === 'grocery' || raw === 'rides' ? raw : 'general';
  const [messages, setMessages] = useState<ChatMessage[]>([
    { id: ++seq, role: 'assistant', text: 'Hi! I can help with food, grocery orders and rides. What do you need?' },
  ]);
  const [draft, setDraft] = useState('');
  const endRef = useRef<HTMLDivElement>(null);

  const ask = useMutation({
    mutationFn: (message: string) => askAssistant(message, context),
    onSuccess: (reply) =>
      setMessages((list) => [
        ...list,
        { id: ++seq, role: 'assistant', text: reply || "Sorry, I don't have an answer for that yet." },
      ]),
    onError: () =>
      setMessages((list) => [
        ...list,
        { id: ++seq, role: 'assistant', text: "I couldn't reply just now. Please try again or talk to our team.", error: true },
      ]),
  });

  useEffect(() => {
    endRef.current?.scrollIntoView?.({ behavior: 'smooth', block: 'end' });
  }, [messages.length, ask.isPending]);

  const send = (text: string) => {
    const message = text.trim();
    if (!message || ask.isPending) return;
    setMessages((list) => [...list, { id: ++seq, role: 'user', text: message }]);
    setDraft('');
    ask.mutate(message);
  };

  const onSubmit = (e: FormEvent) => {
    e.preventDefault();
    send(draft);
  };

  return (
    <div className="mx-auto flex w-full max-w-2xl flex-col gap-4">
      <div className="flex items-center justify-between gap-3">
        <h1 className="flex items-center gap-2 text-xl font-extrabold text-neutral-900">
          <Sparkles className="h-5 w-5 text-brand-600" /> AI assistant
        </h1>
        <Link to="/support" className="inline-flex items-center gap-1.5 text-sm font-semibold text-food-600 hover:underline">
          <Headset className="h-4 w-4" /> Talk to a human
        </Link>
      </div>

      <div className="flex min-h-[50dvh] flex-col gap-2.5 rounded-3xl border border-neutral-100 bg-white p-4" aria-live="polite">
        {messages.map((m) => (
          <div
            key={m.id}
            className={cn(
              'max-w-[85%] whitespace-pre-wrap rounded-2xl px-3.5 py-2.5 text-sm',
              m.role === 'user'
                ? 'self-end bg-brand-600 text-white'
                : m.error
                  ? 'self-start bg-red-50 text-red-700'
                  : 'self-start bg-neutral-100 text-neutral-800'
            )}
          >
            {m.text}
          </div>
        ))}
        {ask.isPending ? <div className="self-start rounded-2xl bg-neutral-100 px-3.5 py-2.5 text-sm text-neutral-500">Typing…</div> : null}
        <div ref={endRef} />
      </div>

      <div className="flex flex-wrap gap-2">
        {PROMPTS[context].map((prompt) => (
          <button
            key={prompt}
            type="button"
            onClick={() => send(prompt)}
            className="rounded-full border border-neutral-200 bg-white px-3 py-1.5 text-xs font-semibold text-neutral-700 hover:bg-neutral-50"
          >
            {prompt}
          </button>
        ))}
      </div>

      <form onSubmit={onSubmit} className="flex items-center gap-2">
        <input
          value={draft}
          onChange={(e) => setDraft(e.target.value)}
          maxLength={1000}
          placeholder="Ask anything…"
          aria-label="Message the AI assistant"
          className="h-12 min-w-0 flex-1 rounded-2xl border border-neutral-200 bg-white px-4 text-sm outline-none focus:border-brand-400"
        />
        <button
          type="submit"
          disabled={!draft.trim() || ask.isPending}
          aria-label="Send"
          className="flex h-12 w-12 items-center justify-center rounded-2xl bg-brand-600 text-white disabled:opacity-50"
        >
          <SendHorizontal className="h-5 w-5" />
        </button>
      </form>
    </div>
  );
}
