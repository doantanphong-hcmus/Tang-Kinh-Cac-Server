<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Exceptions\IsbnLookupFailed;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

final class IsbnLookupRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Readers may type or scan "978-0-306-40615-7"; only the bare digits are checked and used.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('isbn'))) {
            $this->merge(['isbn' => strtoupper((string) preg_replace('/[\s-]+/', '', $this->input('isbn')))]);
        }
    }

    /**
     * ISBN-10, or ISBN-13 with the 978/979 book prefix, with a valid check digit.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'isbn' => [
                'bail',
                'required',
                'string',
                'regex:/^([0-9]{9}[0-9X]|97[89][0-9]{10})$/',
                function (string $attribute, string $isbn, Closure $fail): void {
                    if (! self::hasValidCheckDigit($isbn)) {
                        $fail('The ISBN check digit is wrong.');
                    }
                },
            ],
        ];
    }

    /**
     * The spec has one error code for a missing or invalid ISBN, without field details.
     */
    protected function failedValidation(Validator $validator): never
    {
        throw IsbnLookupFailed::invalidIsbn();
    }

    private static function hasValidCheckDigit(string $isbn): bool
    {
        $sum = 0;

        if (strlen($isbn) === 10) {
            foreach (str_split($isbn) as $index => $character) {
                $sum += (10 - $index) * ($character === 'X' ? 10 : (int) $character);
            }

            return $sum % 11 === 0;
        }

        foreach (str_split($isbn) as $index => $digit) {
            $sum += (int) $digit * ($index % 2 === 0 ? 1 : 3);
        }

        return $sum % 10 === 0;
    }
}
