<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Models\CommunityPost;
use App\Models\CommunityPostImage;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class WriteCommunityPostRequest extends FormRequest
{
    public function authorize(): bool
    {
        $post = $this->route('post');

        return $this->user() !== null
            && (! $post instanceof CommunityPost || $post->author_id === $this->user()->getKey());
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'status' => ['sometimes', Rule::in(['draft', 'published'])],
            'visibility' => ['sometimes', Rule::in(['public', 'private'])],
            'body' => ['nullable', 'string', 'max:5000'],
            'book_id' => ['nullable', 'integer', 'min:1'],
            'topic_slugs' => ['sometimes', 'array', 'max:3'],
            'topic_slugs.*' => ['string', 'distinct', Rule::exists('community_topics', 'slug')],
            'image_ids' => ['sometimes', 'array', 'list', 'max:5'],
            'image_ids.*' => ['integer', 'distinct'],
        ];
    }

    /** @return array<int, callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->hasAny(['status', 'body', 'image_ids', 'image_ids.*'])) {
                return;
            }

            $post = $this->route('post');
            $existing = $post instanceof CommunityPost ? $post : null;
            $status = $this->input('status', $existing->status ?? 'draft');
            $body = $this->input('body', $existing->body ?? null);
            $imageIds = $this->input('image_ids');
            $imageCount = is_array($imageIds)
                ? count($imageIds)
                : ($existing?->images()->count() ?? 0);

            if ($existing?->status === 'published' && $status === 'draft') {
                $validator->errors()->add('status', 'A published post cannot return to draft.');
            }

            if ($status === 'published' && (! is_string($body) || $body === '') && $imageCount === 0) {
                $validator->errors()->add('body', 'A published post needs text or an image.');
            }

            if (is_array($imageIds) && $imageIds !== []) {
                $ownedImages = CommunityPostImage::query()
                    ->whereIn('id', $imageIds)
                    ->where('owner_id', $this->user()?->getAuthIdentifier())
                    ->where('storage_disk', 'community')
                    ->where(function ($query) use ($existing): void {
                        $query->whereNull('post_id');

                        if ($existing !== null) {
                            $query->orWhere('post_id', $existing->getKey());
                        }
                    })
                    ->count();

                if ($ownedImages !== count($imageIds)) {
                    $validator->errors()->add('image_ids', 'The selected images must belong to you and be available for this post.');
                }
            }
        }];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('body'))) {
            $body = trim($this->input('body'));
            $this->merge(['body' => $body === '' ? null : $body]);
        }
    }
}
