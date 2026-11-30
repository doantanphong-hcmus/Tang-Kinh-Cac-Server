<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Models\CommunityComment;
use App\Models\CommunityPost;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class WriteCommunityCommentRequest extends FormRequest
{
    /**
     * Resolve visibility before validation so hidden posts and comments return 404, not 422.
     */
    public function authorize(): bool
    {
        $post = $this->route('post');
        $comment = $this->route('comment');

        if ($post instanceof CommunityPost) {
            abort_unless(CommunityPost::query()->visibleTo($this->user())
                ->where('status', 'published')->whereKey($post->getKey())->exists(), 404);

            return true;
        }

        abort_unless($comment instanceof CommunityComment && $comment->deleted_at === null
            && CommunityComment::query()->visibleTo($this->user())->whereKey($comment->getKey())->exists(), 404);

        return $comment->author_id === $this->user()->getKey();
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'max:2000'],
            'parent_id' => ['nullable', 'integer', 'min:1'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('body'))) {
            $this->merge(['body' => trim($this->input('body'))]);
        }
    }
}
