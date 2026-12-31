<?php

declare(strict_types=1);

namespace App\Models\Concerns;

/**
 * Reads a text column in the request's locale from the model's `translations` JSON, falling back to the Vietnamese column.
 *
 * @property array<string, array<string, string>>|null $translations
 */
trait HasTranslations
{
    public function translated(string $field): ?string
    {
        return $this->translations[app()->getLocale()][$field] ?? $this->getAttribute($field);
    }
}
