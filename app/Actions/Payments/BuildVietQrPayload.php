<?php

declare(strict_types=1);

namespace App\Actions\Payments;

/**
 * The EMVCo / NAPAS VietQR string a banking app scans to prefill bank, account, amount and transfer content.
 */
final class BuildVietQrPayload
{
    public static function build(string $bankBin, string $accountNumber, int $amountVnd, string $purpose): string
    {
        $payload = self::field('00', '01')
            .self::field('01', '12') // 12 = dynamic QR: single use, carries the amount.
            .self::field('38', self::field('00', 'A000000727')
                .self::field('01', self::field('00', $bankBin).self::field('01', $accountNumber))
                .self::field('02', 'QRIBFTTA'))
            .self::field('53', '704')
            .self::field('54', (string) $amountVnd)
            .self::field('58', 'VN')
            .self::field('62', self::field('08', $purpose))
            .'6304';

        return $payload.self::crc16($payload);
    }

    private static function field(string $id, string $value): string
    {
        return $id.str_pad((string) strlen($value), 2, '0', STR_PAD_LEFT).$value;
    }

    /** CRC-16/CCITT-FALSE (poly 0x1021, init 0xFFFF) as EMVCo requires. */
    private static function crc16(string $data): string
    {
        $crc = 0xFFFF;

        foreach (str_split($data) as $character) {
            $crc ^= ord($character) << 8;

            for ($bit = 0; $bit < 8; $bit++) {
                $crc = ($crc & 0x8000) !== 0 ? (($crc << 1) ^ 0x1021) & 0xFFFF : ($crc << 1) & 0xFFFF;
            }
        }

        return sprintf('%04X', $crc);
    }
}
