<?php

namespace Tests\Unit\Lightning;

use App\Services\Lightning\LndRestClient;
use App\Services\Lightning\LndInvoiceNotFoundException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class LndRestClientTest extends TestCase
{
    private string $macaroonPath;
    private string $tlsCertPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->macaroonPath = tempnam(sys_get_temp_dir(), 'afrik-macaroon-');
        $this->tlsCertPath = tempnam(sys_get_temp_dir(), 'afrik-lnd-cert-');
        file_put_contents($this->macaroonPath, "test-macaroon-bytes");
        file_put_contents($this->tlsCertPath, "test-certificate");

        config([
            'bitcoin.lightning.enabled' => true,
            'bitcoin.lightning.rest_host' => '127.0.0.1',
            'bitcoin.lightning.rest_port' => 8080,
            'bitcoin.lightning.macaroon_path' => $this->macaroonPath,
            'bitcoin.lightning.tls_cert_path' => $this->tlsCertPath,
            'bitcoin.lightning.timeout' => 10,
        ]);
    }

    protected function tearDown(): void
    {
        @unlink($this->macaroonPath);
        @unlink($this->tlsCertPath);
        parent::tearDown();
    }

    public function test_it_refuses_requests_when_lightning_is_disabled(): void
    {
        config(['bitcoin.lightning.enabled' => false]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Lightning integration is disabled.');

        (new LndRestClient())->getInfo();
    }

    public function test_it_refuses_non_local_rest_hosts(): void
    {
        config(['bitcoin.lightning.rest_host' => '192.0.2.10']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('localhost');

        (new LndRestClient())->getInfo();
    }

    public function test_it_requests_lnd_info_with_macaroon_authentication(): void
    {
        Http::fake([
            'https://127.0.0.1:8080/v1/getinfo' => Http::response([
                'identity_pubkey' => 'test-node',
                'synced_to_chain' => true,
            ]),
        ]);

        $result = (new LndRestClient())->getInfo();

        $this->assertSame('test-node', $result['identity_pubkey']);
        Http::assertSent(function ($request): bool {
            return $request->url() === 'https://127.0.0.1:8080/v1/getinfo'
                && $request->hasHeader(
                    'Grpc-Metadata-macaroon',
                    bin2hex('test-macaroon-bytes')
                );
        });
    }


    public function test_it_exposes_read_only_wallet_and_channel_operation_endpoints(): void
    {
        Http::fake([
            'https://127.0.0.1:8080/v1/balance/block' => Http::response(['confirmed_balance' => '5000', 'unconfirmed_balance' => '10']),
            'https://127.0.0.1:8080/v1/balance/channels' => Http::response(['balance' => '3000', 'pending_open_balance' => '200']),
            'https://127.0.0.1:8080/v1/channels' => Http::response(['channels' => [['active' => true]]]),
            'https://127.0.0.1:8080/v1/channels/pending' => Http::response(['pending_open_channels' => []]),
        ]);

        $client = new LndRestClient();
        $this->assertSame('5000', $client->getWalletBalance()['confirmed_balance']);
        $this->assertSame('3000', $client->getChannelBalance()['balance']);
        $this->assertCount(1, $client->listChannels()['channels']);
        $this->assertSame([], $client->getPendingChannels()['pending_open_channels']);

        foreach ([
            '/v1/balance/block', '/v1/balance/channels', '/v1/channels', '/v1/channels/pending',
        ] as $path) {
            Http::assertSent(fn ($request) => $request->method() === 'GET'
                && parse_url($request->url(), PHP_URL_PATH) === $path
                && $request->hasHeader('Grpc-Metadata-macaroon', bin2hex('test-macaroon-bytes')));
        }
    }

    public function test_it_looks_up_invoice_using_hex_payment_hash_path_parameter(): void
    {
        $paymentHash = str_repeat('ab', 32);
        Http::fake([
            'https://127.0.0.1:8080/v1/invoice/' . $paymentHash => Http::response([
                'state' => 'SETTLED',
                'r_hash' => base64_encode(hex2bin($paymentHash)),
                'amt_paid_msat' => '1000000',
            ]),
        ]);

        $invoice = (new LndRestClient())->lookupInvoice($paymentHash);

        $this->assertSame('SETTLED', $invoice['state']);
        Http::assertSent(fn ($request): bool =>
            $request->url() === 'https://127.0.0.1:8080/v1/invoice/' . $paymentHash
        );
    }


    public function test_it_decodes_a_bolt11_invoice_using_the_lnd_rest_path_parameter(): void
    {
        $invoice = 'lnbc10n1exampleinvoice';
        Http::fake([
            'https://127.0.0.1:8080/v1/payreq/' . rawurlencode($invoice) => Http::response([
                'payment_hash' => str_repeat('a', 64),
                'num_msat' => '1000',
                'timestamp' => '1790000000',
                'expiry' => '3600',
            ]),
        ]);

        $decoded = (new LndRestClient())->decodePaymentRequest($invoice);

        $this->assertSame(str_repeat('a', 64), $decoded['payment_hash']);
        Http::assertSent(fn ($request): bool =>
            $request->method() === 'GET'
            && $request->url() === 'https://127.0.0.1:8080/v1/payreq/' . rawurlencode($invoice)
        );
    }

    public function test_it_estimates_route_fee_for_a_payment_request(): void
    {
        Http::fake([
            'https://127.0.0.1:8080/v2/router/route/estimatefee' => Http::response([
                'routing_fee_msat' => '2500',
                'time_lock_delay' => '40',
                'failure_reason' => 'FAILURE_REASON_NONE',
            ]),
        ]);

        $estimate = (new LndRestClient())->estimatePaymentFee('lnbc-valid-estimate-invoice', 12);

        $this->assertSame('2500', $estimate['routing_fee_msat']);
        Http::assertSent(fn ($request): bool =>
            $request->method() === 'POST'
            && $request->url() === 'https://127.0.0.1:8080/v2/router/route/estimatefee'
            && $request['payment_request'] === 'lnbc-valid-estimate-invoice'
            && (int) $request['timeout'] === 12
        );
    }

    public function test_it_parses_the_final_update_from_the_lnd_send_payment_stream(): void
    {
        Http::fake([
            'https://127.0.0.1:8080/v2/router/send' => Http::response(
                "{\"status\":\"IN_FLIGHT\"}\n{\"status\":\"SUCCEEDED\",\"value_sat\":\"1000\",\"fee_sat\":\"2\"}\n"
            ),
        ]);

        $result = (new LndRestClient())->sendPayment('lnbc-valid-test-invoice', 10, 30);

        $this->assertSame('SUCCEEDED', $result['status']);
        $this->assertSame('2', $result['fee_sat']);
        Http::assertSent(fn ($request): bool =>
            $request->url() === 'https://127.0.0.1:8080/v2/router/send'
            && $request['payment_request'] === 'lnbc-valid-test-invoice'
            && (int) $request['fee_limit_sat'] === 10
        );
    }

    public function test_it_parses_the_final_update_from_the_lnd_track_payment_stream(): void
    {
        $paymentHash = str_repeat('ab', 32);
        $encodedHash = rtrim(strtr(base64_encode(hex2bin($paymentHash)), '+/', '-_'), '=');
        Http::fake([
            'https://127.0.0.1:8080/v2/router/track/' . $encodedHash . '*' => Http::response(
                "{\"status\":\"IN_FLIGHT\"}\n{\"status\":\"FAILED\"}\n"
            ),
        ]);

        $result = (new LndRestClient())->trackPayment($paymentHash);
        $this->assertSame('FAILED', $result['status']);
    }

    public function test_it_rejects_invalid_invoice_amount_and_expiry(): void
    {
        $this->expectException(RuntimeException::class);
        (new LndRestClient())->createInvoice(0, 'AFRIK test', 300);
    }

    public function test_it_rejects_invalid_payment_hash(): void
    {
        $this->expectException(RuntimeException::class);
        (new LndRestClient())->lookupInvoice('not-a-payment-hash');
    }

    public function test_it_creates_an_invoice_with_the_preimage_supplied_by_afrik(): void
    {
        $preimage = random_bytes(32);
        Http::fake([
            'https://127.0.0.1:8080/v1/invoices' => Http::response([
                'r_hash' => base64_encode(hash('sha256', $preimage, true)),
                'payment_request' => 'lntb-preimage-invoice',
            ]),
        ]);

        $invoice = (new LndRestClient())->createInvoiceWithPreimage(1234, 'AFRIK receive', 3600, $preimage);

        $this->assertSame('lntb-preimage-invoice', $invoice['payment_request']);
        Http::assertSent(fn ($request): bool =>
            $request->url() === 'https://127.0.0.1:8080/v1/invoices'
            && $request['r_preimage'] === base64_encode($preimage)
            && $request['value'] === '1234'
        );
    }

    public function test_invoice_lookup_returns_a_typed_not_found_for_http_404(): void
    {
        Http::fake(['https://127.0.0.1:8080/v1/invoice/*' => Http::response([], 404)]);

        $this->expectException(LndInvoiceNotFoundException::class);
        (new LndRestClient())->lookupInvoice(str_repeat('ab', 32));
    }
}
