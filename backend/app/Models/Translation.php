<?php

namespace App\Models;

use App\Services\LocalizationService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * R4-10: one translation row for a (namespace, key, locale). Consumed by
 * {@see LocalizationService::resolve()} which falls back to
 * English, then to the raw key, so a missing locale never breaks a notice.
 */
class Translation extends Model
{
    use HasFactory;

    public const DEFAULT_LOCALE = 'en';

    /** @var list<string> */
    public const SUPPORTED_LOCALES = ['en', 'hi', 'mr', 'ta', 'gu', 'bn'];

    protected $fillable = ['namespace', 'key', 'locale', 'title', 'body'];
}
