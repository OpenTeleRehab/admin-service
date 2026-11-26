<?php

namespace App\Models\Concerns;

use App\Helpers\HtmlSanitizer;

/**
 * Sanitizes the rich text (TinyMCE) `content` attribute whenever it is set through Eloquent.
 *
 * Works with spatie/laravel-translatable: fill(), create(), setTranslation() and
 * setTranslations() all call this mutator once per locale, so every translation
 * (including Google auto-translations) is cleaned before it is stored.
 *
 * Writes through the query builder (DB::table) bypass it and must call HtmlSanitizer themselves.
 */
trait SanitizesHtmlContent
{
    /**
     * @param mixed $value
     *
     * @return void
     */
    public function setContentAttribute($value)
    {
        $this->attributes['content'] = is_string($value) ? HtmlSanitizer::clean($value) : $value;
    }
}
