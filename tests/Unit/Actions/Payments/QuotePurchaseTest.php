<?php

declare(strict_types=1);

namespace Tests\Unit\Actions\Payments;

use App\Actions\Payments\QuotePurchase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QuotePurchaseTest extends TestCase
{
    #[DataProvider('roundingExamples')]
    public function test_vip_discount_is_floored_to_whole_vnd(int $listPrice, int $expectedDiscount): void
    {
        $this->assertSame($expectedDiscount, QuotePurchase::percentDiscount($listPrice, 10));
    }

    /**
     * @return array<string, array{int, int}>
     */
    public static function roundingExamples(): array
    {
        return [
            'plan D3 example' => [49000, 4900],
            'premium sample price' => [59000, 5900],
            'fraction is dropped, never rounded up' => [49999, 4999],
            'tiny price gets no discount' => [9, 0],
        ];
    }
}
