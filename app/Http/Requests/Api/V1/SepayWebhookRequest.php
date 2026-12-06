<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class SepayWebhookRequest extends FormRequest
{
    /**
     * SePay sends "Authorization: Apikey <key>"; an unset key rejects every call instead of accepting any.
     */
    public function authorize(): bool
    {
        $key = (string) config('payments.sepay.webhook_api_key');

        return $key !== '' && hash_equals('Apikey '.$key, (string) $this->header('Authorization'));
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'id' => ['required', 'integer', 'min:1'],
            'gateway' => ['required', 'string', 'max:64'],
            'transactionDate' => ['required', 'date_format:Y-m-d H:i:s'],
            'accountNumber' => ['required', 'string', 'max:64'],
            'subAccount' => ['nullable', 'string', 'max:64'],
            'content' => ['present', 'nullable', 'string'],
            'transferType' => ['required', 'in:in,out'],
            'transferAmount' => ['required', 'integer', 'min:0'],
            'referenceCode' => ['nullable', 'string', 'max:128'],
        ];
    }

    /**
     * A bad key is an authentication failure (401), not a permission one (403).
     */
    protected function failedAuthorization(): never
    {
        throw new AuthenticationException;
    }
}
