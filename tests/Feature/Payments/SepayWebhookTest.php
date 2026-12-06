<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class SepayWebhookTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string KEY = 'test-sepay-key';

    protected function setUp(): void
    {
        parent::setUp();

        config(['payments.sepay.webhook_api_key' => self::KEY, 'payments.bank.account_number' => '96247TKC0001']);
    }

    public function test_stores_an_incoming_transfer_once_even_when_replayed(): void
    {
        $payload = $this->payload();

        $this->sendWebhook($payload)->assertOk()->assertExactJson(['success' => true])->assertHeader('X-Request-ID');
        $this->sendWebhook($payload)->assertOk()->assertExactJson(['success' => true]);

        $this->assertDatabaseCount('payment_transactions', 1);
        $this->assertDatabaseHas('payment_transactions', [
            'provider' => 'sepay',
            'provider_transaction_id' => '92704',
            'transfer_type' => 'in',
            'amount_vnd' => 69000,
            'content' => 'TKC7H2K9QXM chuyen tien',
            'bank_reference' => 'FT26344123456',
            'sub_account' => '96247TKC0001',
            // 14:05:12 Vietnam time is 07:05:12 UTC.
            'transaction_date' => '2026-12-10 07:05:12+00',
            // No order carries this reference here; matching itself is covered by PaymentWebhookTest.
            'match_status' => 'unmatched',
        ]);
    }

    public function test_flags_transfers_to_another_account_and_keeps_outgoing_ones_unmatched(): void
    {
        $this->sendWebhook($this->payload(['id' => 1, 'subAccount' => null]))->assertOk();
        $this->sendWebhook($this->payload(['id' => 2, 'transferType' => 'out', 'subAccount' => null]))->assertOk();
        $this->sendWebhook($this->payload(['id' => 3, 'accountNumber' => '96247TKC0001', 'subAccount' => null]))->assertOk();

        $this->assertDatabaseHas('payment_transactions', ['provider_transaction_id' => '1', 'match_status' => 'recipient_mismatch']);
        $this->assertDatabaseHas('payment_transactions', ['provider_transaction_id' => '2', 'match_status' => null]);
        $this->assertDatabaseHas('payment_transactions', ['provider_transaction_id' => '3', 'match_status' => 'unmatched']);
    }

    public function test_rejects_a_missing_or_wrong_key_and_a_malformed_payload(): void
    {
        $this->postJson('/api/v1/payments/sepay/webhook', $this->payload())
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');
        $this->sendWebhook($this->payload(), 'Apikey wrong')->assertUnauthorized();
        $this->sendWebhook($this->payload(), 'Bearer '.self::KEY)->assertUnauthorized();

        config(['payments.sepay.webhook_api_key' => null]);
        $this->sendWebhook($this->payload(), 'Apikey ')->assertUnauthorized();
        config(['payments.sepay.webhook_api_key' => self::KEY]);

        $this->sendWebhook($this->payload(['transferAmount' => 'abc', 'transactionDate' => '10/12/2026']))
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonValidationErrors(['transferAmount', 'transactionDate'], 'error.fields');

        $this->assertDatabaseCount('payment_transactions', 0);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'id' => 92704,
            'gateway' => 'BIDV',
            'transactionDate' => '2026-12-10 14:05:12',
            'accountNumber' => '8810123456789',
            'subAccount' => '96247TKC0001',
            'code' => null,
            'content' => 'TKC7H2K9QXM chuyen tien',
            'transferType' => 'in',
            'transferAmount' => 69000,
            'accumulated' => 1269000,
            'referenceCode' => 'FT26344123456',
            'description' => 'BankAPINotify TKC7H2K9QXM chuyen tien',
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sendWebhook(array $payload, string $authorization = 'Apikey '.self::KEY): TestResponse
    {
        return $this->postJson('/api/v1/payments/sepay/webhook', $payload, ['Authorization' => $authorization]);
    }
}
