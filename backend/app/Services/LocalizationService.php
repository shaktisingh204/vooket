<?php

namespace App\Services;

use App\Models\Translation;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * R4-10: resolver for backend-emitted translated strings. Reads from the
 * `translations` table with a per-(namespace, key, locale) cache. Falls
 * back to English, then to a plain variable-substituted default string.
 */
class LocalizationService
{
    private const CACHE_TTL_SECONDS = 300;

    /**
     * Resolve (title, body) for the given template key in the user's
     * preferred locale, with `$vars` substituted into `{placeholder}`
     * tokens.
     *
     * @param  array<string, scalar|null>  $vars
     * @return array{title: ?string, body: string}
     */
    public function resolve(string $namespace, string $key, ?User $user = null, array $vars = [], string $defaultBody = ''): array
    {
        $locale = $this->resolveLocale($user);
        $row = $this->row($namespace, $key, $locale) ?? $this->row($namespace, $key, Translation::DEFAULT_LOCALE);

        $title = $row?->title;
        $body = $row?->body ?? $defaultBody;

        return [
            'title' => $title === null ? null : $this->substitute($title, $vars),
            'body' => $this->substitute($body, $vars),
        ];
    }

    public function resolveLocale(?User $user): string
    {
        $pref = $user?->preferred_locale;

        return in_array($pref, Translation::SUPPORTED_LOCALES, true) ? $pref : Translation::DEFAULT_LOCALE;
    }

    private function row(string $namespace, string $key, string $locale): ?Translation
    {
        $cacheKey = "translation:{$namespace}:{$key}:{$locale}";

        $id = Cache::remember($cacheKey, self::CACHE_TTL_SECONDS, fn () => Translation::query()
            ->where('namespace', $namespace)
            ->where('key', $key)
            ->where('locale', $locale)
            ->value('id'));

        return $id === null ? null : Translation::find($id);
    }

    /**
     * @param  array<string, scalar|null>  $vars
     */
    private function substitute(string $template, array $vars): string
    {
        foreach ($vars as $k => $v) {
            $template = str_replace('{'.$k.'}', (string) $v, $template);
        }

        return $template;
    }
}
