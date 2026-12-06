<?php

declare(strict_types=1);

namespace Tests\Unit\Actions\Payments;

use App\Actions\Payments\BuildVietQrPayload;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BuildVietQrPayloadTest extends TestCase
{
    #[DataProvider('knownGoodPayloads')]
    public function test_matches_known_good_vietqr_payloads(int $amountVnd, string $purpose, string $expected): void
    {
        $this->assertSame($expected, BuildVietQrPayload::build('970416', '257678859', $amountVnd, $purpose));
    }

    /**
     * Published examples from github.com/xuannghia/vietnam-qr-pay; CRCs re-checked with Python binascii.crc_hqx.
     *
     * @return array<string, array{int, string, string}>
     */
    public static function knownGoodPayloads(): array
    {
        return [
            'ACB 10,000 VND' => [10000, 'Chuyen tien', '00020101021238530010A0000007270123000697041601092576788590208QRIBFTTA53037045405100005802VN62150811Chuyen tien630453E6'],
            'ACB 999,999 VND' => [999999, 'Cam on nhe', '00020101021238530010A0000007270123000697041601092576788590208QRIBFTTA530370454069999995802VN62140810Cam on nhe6304E786'],
        ];
    }
}
