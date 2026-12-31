<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\AudioVoice;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ListAudioTracksRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'voice' => ['nullable', 'string', Rule::enum(AudioVoice::class)],
        ];
    }

    public function voice(): ?AudioVoice
    {
        return $this->enum('voice', AudioVoice::class);
    }
}
