<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Models\Article;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class PublishArticleRequest extends FormRequest
{
    public function authorize(): bool
    {
        $article = $this->route('article');

        return $this->user() !== null
            && (! $article instanceof Article || $article->author_id === $this->user()->getKey());
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'between:10,200'],
            'subtitle' => ['nullable', 'string', 'max:300'],
            // Word count, image ownership and the image limit are checked by PublishArticle after parsing.
            'body' => ['required', 'string', 'max:50000'],
            'cover_image' => ['nullable', 'string', 'max:40'],
            // Editing ignores it: only articles.visibility changes an existing article.
            ...($this->isMethod('POST') ? ['visibility' => ['sometimes', Rule::in(['public', 'private'])]] : []),
        ];
    }
}
