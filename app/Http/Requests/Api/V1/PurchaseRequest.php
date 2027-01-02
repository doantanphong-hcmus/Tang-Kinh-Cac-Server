<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class PurchaseRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The client says only what to buy; every amount comes from the server.
     * request_id is generated once per tap and resent on retry, so a retry never charges twice.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'product_type' => ['required', 'in:book,vip_package'],
            'book_id' => ['required_if:product_type,book', 'integer', 'min:1'],
            'package_code' => ['required_if:product_type,vip_package', 'string', 'max:32'],
            'promo_code' => ['nullable', 'string'],
            'request_id' => ['required', 'uuid'],
        ];
    }
}
